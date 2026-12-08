<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 字段选项完整快照缓存。
 *
 * 该类只负责请求内快照、外部缓存读写和缓存失败降级，不参与来源查询、
 * cache key 生成或选项树映射。调用方可以用不同的 cache 实例执行一次性
 * 预热，而不会改变宿主 support 的默认缓存依赖。
 */
class FieldConfigOptionSnapshotCache
{
    /**
     * @var array
     */
    private $memory = [];

    /** @var mixed 默认Redis；映射、接口和共享来源不能因漏传参数绕过中心。 */
    private $defaultCache;

    /** @param mixed $defaultCache 宿主注入的Redis适配器；测试可注入内存替身。 */
    public function __construct($defaultCache = null)
    {
        $this->defaultCache = $defaultCache;
    }

    /**
     * 读取或构建一个完整快照。
     *
     * @param string $cacheKey 缓存键。
     * @param array $source 选项来源配置。
     * @param mixed $cache 外部缓存对象。
     * @param callable $loader 未命中时的回源加载器。
     * @param int $defaultTtl 默认 TTL。
     * @return array
     */
    public function snapshot($cacheKey, array $source, $cache, callable $loader, $defaultTtl = 3600)
    {
        $cache = $cache === null ? $this->defaultCache : $cache;
        $cacheKey = (string)$cacheKey;
        if ($cacheKey === '') {
            return $this->load($loader);
        }
        if (array_key_exists($cacheKey, $this->memory)) {
            return $this->memory[$cacheKey];
        }

        $cached = $this->read($cache, $cacheKey);
        if (is_array($cached)) {
            $this->memory[$cacheKey] = $cached;
            return $cached;
        }

        // Redis适配器负责跨请求回源合并；查询异常不写空快照，继续向上报告。
        if (is_object($cache) && method_exists($cache, 'remember')) {
            $items = $cache->remember($cacheKey, $this->ttl($source, $defaultTtl), function () use ($loader) {
                return $this->load($loader);
            });
        } else {
            $items = $this->load($loader);
            $this->write($cache, $cacheKey, $items, $this->ttl($source, $defaultTtl));
        }
        $this->memory[$cacheKey] = $items;
        return $items;
    }

    /**
     * 直接写入预热快照并返回是否写入成功。
     *
     * @param string $cacheKey 缓存键。
     * @param array $items 已归一化选项。
     * @param mixed $cache 外部缓存对象。
     * @param int $ttl TTL。
     * @return bool
     */
    public function store($cacheKey, array $items, $cache, $ttl)
    {
        $cache = $cache === null ? $this->defaultCache : $cache;
        $cacheKey = (string)$cacheKey;
        if ($cacheKey === '') {
            return false;
        }
        $this->memory[$cacheKey] = $items;
        return $this->write($cache, $cacheKey, $items, (int)$ttl);
    }

    /**
     * @param callable $loader
     * @return array
     */
    private function load(callable $loader)
    {
        $items = call_user_func($loader);
        return is_array($items) ? $items : [];
    }

    /**
     * @param mixed $cache
     * @param string $cacheKey
     * @return mixed
     */
    private function read($cache, $cacheKey)
    {
        if (!is_object($cache) || !method_exists($cache, 'get')) {
            return null;
        }
        try {
            return $cache->get($cacheKey);
        } catch (\Exception $exception) {
            return null;
        }
    }

    /**
     * @param mixed $cache
     * @param string $cacheKey
     * @param array $items
     * @param int $ttl
     * @return bool
     */
    private function write($cache, $cacheKey, array $items, $ttl)
    {
        if (!is_object($cache) || !method_exists($cache, 'set')) {
            return false;
        }
        try {
            $writer = method_exists($cache, 'tags') ? $cache->tags(['flowdesk', 'field_options']) : $cache;
            return (bool)$writer->set($cacheKey, $items, $ttl);
        } catch (\Exception $exception) {
            return false;
        }
    }

    /**
     * @param array $source
     * @param int $defaultTtl
     * @return int
     */
    private function ttl(array $source, $defaultTtl)
    {
        $ttl = isset($source['cache_ttl']) ? (int)$source['cache_ttl'] : (int)$defaultTtl;
        return $ttl > 0 ? $ttl : 3600;
    }
}
