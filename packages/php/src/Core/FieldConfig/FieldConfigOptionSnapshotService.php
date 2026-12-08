<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\FieldConfig\OptionSourceNormalizer;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * TP5 普通查表选项快照服务。
 *
 * 该类负责把来源查询、分组标签补充、选项树映射和完整快照缓存组合起来；
 * 不负责 shared lookup、数据范围、搜索或 cursor 分页，避免改变 facade 的
 * 请求协议和宿主权限边界。
 */
class FieldConfigOptionSnapshotService
{
    /** @var mixed */
    private $db;

    /** @var FieldConfigOptionSourceInterface */
    private $source;

    /** @var FieldConfigOptionRowMapper */
    private $rowMapper;

    /** @var FieldConfigOptionCacheKey */
    private $cacheKey;

    /** @var FieldConfigOptionSnapshotCache */
    private $snapshotCache;

    /** @var OptionSourceNormalizer */
    private $normalizer;

    /**
     * @param mixed $db 业务默认数据库连接。
     * @param FieldConfigOptionSourceInterface $source 来源查询适配器。
     * @param FieldConfigOptionRowMapper $rowMapper 选项树行映射器。
     * @param FieldConfigOptionCacheKey $cacheKey 快照 key 生成器。
     * @param FieldConfigOptionSnapshotCache $snapshotCache 快照缓存协议。
     */
    public function __construct(
        $db,
        FieldConfigOptionSourceInterface $source,
        FieldConfigOptionRowMapper $rowMapper,
        FieldConfigOptionCacheKey $cacheKey,
        FieldConfigOptionSnapshotCache $snapshotCache
    ) {
        $this->db = $db;
        $this->source = $source;
        $this->rowMapper = $rowMapper;
        $this->cacheKey = $cacheKey;
        $this->snapshotCache = $snapshotCache;
        $this->normalizer = new OptionSourceNormalizer();
    }

    /**
     * 读取完整查表选项快照；缓存未命中时回源查询并写入缓存。
     *
     * @param array $source 查表来源配置。
     * @param mixed $cache 外部缓存对象。
     * @param int $defaultTtl 默认 TTL。
     * @param array $filters 已归一化来源过滤。
     * @return array
     */
    public function items(array $source, $cache = null, $defaultTtl = 3600, array $filters = [])
    {
        if (empty($filters) && isset($source['filters'])) {
            $filters = $this->normalizer->normalizeFilters($source['filters']);
        }
        $cacheKey = $this->cacheKey->tableKey($source);
        return $this->snapshotCache->snapshot($cacheKey, $source, $cache, function () use ($source, $filters) {
            return $this->uncached($source, $filters);
        }, $defaultTtl);
    }

    /**
     * 查询并映射一份完整查表选项快照，不读写缓存。
     *
     * @param array $source 查表来源配置。
     * @param array $filters 已归一化来源过滤。
     * @return array
     */
    public function uncached(array $source, array $filters = [])
    {
        return $this->mapRows($source, $this->source->rows($source, $filters));
    }

    /**
     * 预热一份快照到指定缓存。
     *
     * @param array $source 查表来源配置。
     * @param mixed $cache 外部缓存对象。
     * @param int $ttl TTL。
     * @param array $filters 已归一化来源过滤。
     * @return bool
     */
    public function store(array $source, $cache, $ttl, array $filters = [])
    {
        $cacheKey = $this->cacheKey->tableKey($source);
        if ($cacheKey === '') {
            return false;
        }
        return $this->snapshotCache->store(
            $cacheKey,
            $this->uncached($source, $filters),
            $cache,
            (int)$ttl
        );
    }

    /** @param array $source 查表来源配置。 @param array $filters 已归一化过滤。 @return array */
    public function rows(array $source, array $filters = [])
    {
        return $this->source->rows($source, $filters);
    }

    /**
     * @param array $source 查表来源配置。
     * @param array $rows 已查询来源行。
     * @return array
     */
    private function mapRows(array $source, array $rows)
    {
        $groupField = DataValue::safeIdentifier(isset($source['group_field']) ? $source['group_field'] : '');
        $groupValues = [];
        if ($groupField !== '') {
            foreach ($rows as $row) {
                if (isset($row[$groupField]) && (string)$row[$groupField] !== '') {
                    $groupValues[(string)$row[$groupField]] = true;
                }
            }
        }
        return $this->rowMapper->map(
            $source,
            $rows,
            $this->groupLabels($source, array_keys($groupValues))
        );
    }

    /**
     * 分组标签查询仍由来源 adapter 处理，保留旧 FlowAdmin 控制库 fallback。
     *
     * @param array $source 查表来源配置。
     * @param array $groupValues 已出现的分组值。
     * @return array
     */
    private function groupLabels(array $source, array $groupValues)
    {
        $table = DataValue::safeIdentifier(isset($source['group_label_table']) ? $source['group_label_table'] : '');
        $valueField = DataValue::safeIdentifier(isset($source['group_label_value_field']) ? $source['group_label_value_field'] : '');
        $labelField = DataValue::safeIdentifier(isset($source['group_label_label_field']) ? $source['group_label_label_field'] : '');
        if ($table === '' || $valueField === '' || $labelField === '' || empty($groupValues)) {
            return [];
        }
        return $this->source->groupLabels($source, $groupValues, $this->db);
    }
}
