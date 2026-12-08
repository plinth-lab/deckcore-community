<?php

namespace Plinth\DeckCore\Core\Cache;

/**
 * 缓存管理器接口
 */
interface CacheManagerInterface
{
    /**
     * 获取缓存值
     *
     * @param string $key 缓存键
     * @return mixed 缓存值，不存在返回 null
     */
    public function get(string $key);

    /**
     * 设置缓存值
     *
     * @param string $key 缓存键
     * @param mixed $value 缓存值
     * @param int $ttl 过期时间（秒）
     * @return bool 是否成功
     */
    public function set(string $key, $value, int $ttl): bool;

    /**
     * 检查缓存是否存在
     *
     * @param string $key 缓存键
     * @return bool
     */
    public function has(string $key): bool;

    /**
     * 删除缓存
     *
     * @param string $key 缓存键
     * @return bool 是否成功
     */
    public function delete(string $key): bool;

    /**
     * 记忆化缓存（如果缓存不存在，执行回调并缓存结果）
     *
     * @param string $key 缓存键
     * @param int $ttl 过期时间（秒）
     * @param callable $callback 回调函数
     * @return mixed 缓存值或回调返回值
     */
    public function remember(string $key, int $ttl, callable $callback);

    /**
     * 设置标签（用于批量清理）
     *
     * @param array $tags 标签数组
     * @return self 支持链式调用
     */
    public function tags(array $tags): self;

    /**
     * 清空当前标签下的所有缓存
     *
     * @return bool 是否成功
     */
    public function flush(): bool;
}
