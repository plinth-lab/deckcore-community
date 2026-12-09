<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * 只读报表短期结果缓存。
 *
 * 该类只负责缓存已经查询完成、且已按 dataScope 隔离的报表结果，不执行 SQL，
 * 也不改变报表权限语义。支持 PSR-16 形态对象、动作式 callable 存储和进程内内存兜底。
 */
class ReportQueryCache
{
    const DEFAULT_TTL = 45;
    const DEFAULT_MAX_ENTRIES = 256;
    const KEY_PREFIX = 'deckcore.report.result.v1.';

    private $store;
    private $ttl;
    private $clock;
    private $maxEntries;
    private $memory = [];
    private $accessSequence = 0;

    /** 创建缓存；$store 可传 PSR-16 形态对象或动作式 callable，$maxEntries 限制内存条目数。 */
    public function __construct($store = null, $ttl = self::DEFAULT_TTL, $clock = null,
        $maxEntries = self::DEFAULT_MAX_ENTRIES)
    {
        $this->store = $store;
        $ttl = $ttl === null ? self::DEFAULT_TTL : (int)$ttl;
        $this->ttl = $ttl > 0 ? $ttl : self::DEFAULT_TTL;
        $this->clock = is_callable($clock) ? $clock : null;
        $maxEntries = (int)$maxEntries;
        $this->maxEntries = $maxEntries > 0 ? $maxEntries : self::DEFAULT_MAX_ENTRIES;
    }

    /** 未命中时执行 resolver 并回写；refresh 只绕过读取，bypass_cache 同时跳过读写。 */
    public function remember($sql, array $bindings, $dataScope, callable $resolver, array $params = [])
    {
        $bypass = $this->requestFlag($params, 'bypass_cache');
        $refresh = $this->requestFlag($params, 'refresh');
        if (!$bypass && !$refresh) {
            $found = false;
            $cached = $this->get($sql, $bindings, $dataScope, $found);
            if ($found) {
                return $cached;
            }
        }

        $value = call_user_func($resolver);
        if (!$bypass) {
            $this->put($sql, $bindings, $dataScope, $value);
        }
        return $value;
    }

    /** 读取缓存；$found 用于区分未命中与命中了 null 值。 */
    public function get($sql, array $bindings = [], $dataScope = [], &$found = null)
    {
        $found = false;
        return $this->getByKey($this->cacheKey($sql, $bindings, $dataScope), $found);
    }

    /** 写入报表缓存，返回是否完成内存或外部写入。 */
    public function put($sql, array $bindings, $dataScope, $value, $ttl = null)
    {
        return $this->putByKey($this->cacheKey($sql, $bindings, $dataScope), $value, $ttl);
    }

    /** 按 sql、bindings、dataScope 生成稳定键；关联数组键会递归排序。 */
    public function cacheKey($sql, array $bindings = [], $dataScope = [])
    {
        $payload = $this->normalizeValue([
            'sql' => (string)$sql,
            'bindings' => $bindings,
            'data_scope' => $dataScope,
        ]);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = serialize($payload);
        }
        return self::KEY_PREFIX . hash('sha256', $json);
    }

    private function getByKey($key, &$found)
    {
        $found = false;
        $external = $this->readExternal($key);
        if ($external[0]) {
            $found = true;
            return $external[1];
        }
        return $this->readMemory($key, $found);
    }

    private function putByKey($key, $value, $ttl)
    {
        $ttl = $ttl === null ? $this->ttl : (int)$ttl;
        if ($ttl <= 0) {
            unset($this->memory[$key]);
            $this->deleteExternal($key);
            return false;
        }

        $payload = [
            '__deckcore_report_cache' => true,
            'value' => $value,
        ];
        $now = $this->now();
        $this->pruneExpiredMemory($now);
        unset($this->memory[$key]);
        while (count($this->memory) >= $this->maxEntries) {
            $this->evictOldestMemory();
        }
        $this->accessSequence++;
        $this->memory[$key] = [
            'expires' => $now + $ttl,
            'value' => $value,
            'last_access' => $this->accessSequence,
        ];
        $this->writeExternal($key, $payload, $ttl);
        return true;
    }

    private function readExternal($key)
    {
        $miss = new \stdClass();
        try {
            if (is_object($this->store) && method_exists($this->store, 'get')) {
                $value = $this->store->get($key, $miss);
            } elseif (is_callable($this->store)) {
                $value = call_user_func($this->store, 'get', $key, $miss, $this->ttl);
            } else {
                return [false, null];
            }
        } catch (\Throwable $error) {
            return [false, null];
        }
        if ($value === $miss || !is_array($value) || !isset($value['__deckcore_report_cache'])) {
            return [false, null];
        }
        return [true, array_key_exists('value', $value) ? $value['value'] : null];
    }

    private function writeExternal($key, array $payload, $ttl)
    {
        try {
            if (is_object($this->store) && method_exists($this->store, 'set')) {
                return (bool)$this->store->set($key, $payload, $ttl);
            }
            if (is_callable($this->store)) {
                return (bool)call_user_func($this->store, 'set', $key, $payload, $ttl);
            }
        } catch (\Throwable $error) {
            return false;
        }
        return false;
    }

    private function deleteExternal($key)
    {
        try {
            if (is_object($this->store) && method_exists($this->store, 'delete')) {
                return (bool)$this->store->delete($key);
            }
            if (is_callable($this->store)) {
                return (bool)call_user_func($this->store, 'delete', $key, null, $this->ttl);
            }
        } catch (\Throwable $error) {
            return false;
        }
        return true;
    }

    private function readMemory($key, &$found)
    {
        if (!isset($this->memory[$key])) {
            $found = false;
            return null;
        }
        $entry = $this->memory[$key];
        if ($entry['expires'] <= $this->now()) {
            unset($this->memory[$key]);
            $found = false;
            return null;
        }
        $this->accessSequence++;
        $this->memory[$key]['last_access'] = $this->accessSequence;
        $found = true;
        return $entry['value'];
    }

    /** 写入前清理已过期条目，避免失效数据长期占用内存上限。 */
    private function pruneExpiredMemory($now)
    {
        foreach ($this->memory as $key => $entry) {
            if ($entry['expires'] <= $now) {
                unset($this->memory[$key]);
            }
        }
    }

    /** 按最近写入或访问顺序淘汰最旧条目。 */
    private function evictOldestMemory()
    {
        $oldestKey = null;
        $oldestAccess = null;
        foreach ($this->memory as $key => $entry) {
            if ($oldestKey === null || $entry['last_access'] < $oldestAccess) {
                $oldestKey = $key;
                $oldestAccess = $entry['last_access'];
            }
        }
        if ($oldestKey !== null) {
            unset($this->memory[$oldestKey]);
        }
    }

    private function now()
    {
        if ($this->clock !== null) {
            return (float)call_user_func($this->clock);
        }
        return microtime(true);
    }

    private function requestFlag(array $params, $key)
    {
        $value = null;
        if (array_key_exists($key, $params)) {
            $value = $params[$key];
        } elseif (isset($params['options']) && is_array($params['options'])
            && array_key_exists($key, $params['options'])) {
            $value = $params['options'][$key];
        }
        if ($value === null || $value === false || $value === 0 || $value === '0' || $value === '') {
            return false;
        }
        if (is_string($value) && strtolower($value) === 'false') {
            return false;
        }
        return true;
    }

    private function normalizeValue($value)
    {
        if (is_array($value)) {
            if (empty($value)) {
                return [];
            }
            if (array_keys($value) !== range(0, count($value) - 1)) {
                ksort($value, SORT_STRING);
            }
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeValue($item);
            }
            return $normalized;
        }
        if ($value instanceof \JsonSerializable) {
            return $this->normalizeValue($value->jsonSerialize());
        }
        if (is_object($value)) {
            return [
                '__class' => get_class($value),
                '__properties' => $this->normalizeValue((array)$value),
            ];
        }
        if (is_resource($value)) {
            return ['__resource' => get_resource_type($value)];
        }
        return $value;
    }
}
