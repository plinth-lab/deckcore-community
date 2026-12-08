<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 预热字段配置查表选项快照。
 *
 * 该服务只编排字段配置行、来源去重、shared/table 分流和缓存写入；
 * 具体来源查询、shared 层级计算、cache key 和缓存协议均由调用方注入，
 * 因而不会把数据库或 shared lookup 宿主状态带入独立服务。
 */
class FieldConfigOptionCachePrewarmService
{
    /** @var FieldConfigOptions */
    private $options;

    /** @var FieldConfigOptionSnapshotCache */
    private $snapshotCache;

    /**
     * @param FieldConfigOptions $options option_config 来源解析器。
     * @param FieldConfigOptionSnapshotCache $snapshotCache 快照缓存协议。
     */
    public function __construct(FieldConfigOptions $options, FieldConfigOptionSnapshotCache $snapshotCache)
    {
        $this->options = $options;
        $this->snapshotCache = $snapshotCache;
    }

    /**
     * 预热选择器配置声明的全部查表来源，包括旧配置中关闭缓存的来源。
     *
     * @param mixed $cache 外部缓存对象。
     * @param array $options 支持 default_ttl、table_name 和 on_failure 回调。
     * @param callable $rowsProvider 返回字段配置行。
     * @param callable $configProvider 从行解析 option_config。
     * @param callable $sharedLevelsProvider 按 table/source key 返回 shared 层级。
     * @param callable $sharedKeyProvider 计算 shared 快照 key。
     * @param callable $tableKeyProvider 计算普通 table 快照 key。
     * @param callable $sharedLoader 查询未缓存 shared 快照。
     * @param callable $tableLoader 查询未缓存普通 table 快照。
     * @return array sources、cached、failed。
     */
    public function prewarm(
        $cache,
        array $options,
        callable $rowsProvider,
        callable $configProvider,
        callable $sharedLevelsProvider,
        callable $sharedKeyProvider,
        callable $tableKeyProvider,
        callable $sharedLoader,
        callable $tableLoader
    ) {
        $summary = ['sources' => 0, 'cached' => 0, 'failed' => 0];
        if (!is_object($cache) || !method_exists($cache, 'set')) {
            return $summary;
        }

        $seen = [];
        foreach (call_user_func($rowsProvider) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tableName = isset($options['table_name']) ? trim((string)$options['table_name']) : '';
            $rowTable = isset($row['table_name']) ? (string)$row['table_name'] : '';
            if ($tableName !== '' && $rowTable !== '' && $rowTable !== $tableName) {
                continue;
            }
            $config = call_user_func($configProvider, $row);
            foreach ($this->options->tableSources(is_array($config) ? $config : []) as $source) {
                $sharedSourceKey = DataValue::string($source, 'shared_source_key');
                $sharedLevels = [];
                if ($sharedSourceKey !== '' && !empty($source['shared_level'])) {
                    $sharedLevels = call_user_func(
                        $sharedLevelsProvider,
                        DataValue::string($row, 'table_name'),
                        $sharedSourceKey
                    );
                    $cacheKey = call_user_func($sharedKeyProvider, $sharedSourceKey, $source, $sharedLevels);
                } else {
                    $cacheKey = call_user_func($tableKeyProvider, $source);
                }
                if ((string)$cacheKey === '' || isset($seen[$cacheKey])) {
                    continue;
                }

                $seen[$cacheKey] = true;
                $summary['sources']++;
                try {
                    $items = !empty($sharedLevels)
                        ? call_user_func($sharedLoader, $source, $sharedLevels)
                        : call_user_func($tableLoader, $source);
                    $ttl = $this->cacheTtl($source, isset($options['default_ttl']) ? (int)$options['default_ttl'] : 3600);
                    if ($this->snapshotCache->store($cacheKey, is_array($items) ? $items : [], $cache, $ttl)) {
                        $summary['cached']++;
                    } else {
                        $summary['failed']++;
                        if (isset($options['on_failure']) && is_callable($options['on_failure'])) {
                            call_user_func($options['on_failure'], $source, null);
                        }
                    }
                } catch (\Exception $exception) {
                    $summary['failed']++;
                    if (isset($options['on_failure']) && is_callable($options['on_failure'])) {
                        call_user_func($options['on_failure'], $source, $exception);
                    }
                }
            }
        }

        return $summary;
    }

    private function cacheTtl(array $source, $defaultTtl)
    {
        $ttl = isset($source['cache_ttl']) ? (int)$source['cache_ttl'] : (int)$defaultTtl;
        return $ttl > 0 ? $ttl : 3600;
    }
}
