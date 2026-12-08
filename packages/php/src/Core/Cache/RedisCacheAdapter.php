<?php

namespace Plinth\DeckCore\Core\Cache;

/** Adapts the project's Redis client to DeckCore cache and tag invalidation semantics. */
class RedisCacheAdapter
{
    private $redis;

    public function __construct($redis)
    {
        $this->redis = $redis;
    }

    /** Return a decoded cache value or null when the key is absent/invalid. */
    public function get($key)
    {
        $value = $this->redis->get($key);
        if ($value === false || $value === null || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** Store a JSON-safe cache value with a mandatory finite TTL. */
    public function set($key, $value, $ttl)
    {
        $ttl = (int)$ttl;
        if ($ttl <= 0) {
            return false;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return false;
        }
        $result = $this->redis->set($key, $encoded, ['ex' => $ttl]);
        return $result !== false;
    }

    /**
     * 缓存缺失时合并同来源回源；持有者查询并写回，竞争者短暂等待快照。
     *
     * Redis连接故障允许实时降级；正常Redis上的竞争超时不再重复查库。
     * 租约限制为30秒，超过租约的慢查询及Redis完全不可用不保证跨进程去重。
     * 查询失败继续抛出，不缓存空数组；释放时核对随机令牌，不能删掉他人租约。
     *
     * @param string $key 完整快照键。
     * @param int $ttl 快照有效秒数。
     * @param callable $loader 返回完整未授权投影快照，权限过滤由调用方随后执行。
     * @return array
     */
    public function remember($key, $ttl, callable $loader)
    {
        $lockKey = $key . ':loading';
        $token = bin2hex(random_bytes(16));
        $deadline = microtime(true) + 2;
        do {
            try {
                $cached = $this->get($key);
                if (is_array($cached)) {
                    return $cached;
                }
                $owned = $this->redis->set($lockKey, $token, ['nx', 'ex' => 30]);
            } catch (\Exception $exception) {
                return call_user_func($loader);
            }
            if ($owned) {
                try {
                    // 双重检查避免首次GET与取得租约之间已被其他请求填充。
                    try {
                        $cached = $this->get($key);
                    } catch (\Exception $exception) {
                        $cached = null;
                    }
                    if (is_array($cached)) {
                        return $cached;
                    }
                    $items = call_user_func($loader);
                    try {
                        $this->set($key, $items, $ttl);
                    } catch (\Exception $exception) {
                        // 当前请求仍可使用结果；后续请求能否复用取决于Redis恢复。
                    }
                    return $items;
                } finally {
                    try {
                        $this->redis->eval(
                            'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) else return 0 end',
                            [$lockKey, $token],
                            1
                        );
                    } catch (\Exception $exception) {
                        // 释放失败由有限租约回收，不覆盖已经取得的查询结果或异常。
                    }
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        throw new \Plinth\DeckCore\Core\Exception\DeckCoreApiException(
            'OPTION_SNAPSHOT_BUSY', '选项正在更新，请稍后重试', 503, [], true
        );
    }

    /** Return a tag-aware facade used to invalidate related option caches. */
    public function tags(array $tags)
    {
        return new self($this->redis);
    }
}
