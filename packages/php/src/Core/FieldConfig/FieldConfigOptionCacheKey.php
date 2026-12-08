<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\FieldConfig\OptionSourceNormalizer;

/**
 * 生成查表选项快照及过滤条件的稳定 key。
 *
 * 该类只处理已解析的来源配置和过滤值，不访问数据库、缓存或请求上下文，
 * 使 key 协议可以独立测试并由 ThinkPHP facade 复用。
 */
class FieldConfigOptionCacheKey
{
    /**
     * @var OptionSourceNormalizer
     */
    private $normalizer;

    /**
     * @var string
     */
    private $namespace;

    /**
     * @param OptionSourceNormalizer|null $normalizer 过滤条件归一化器。
     * @param string $namespace 可选快照命名空间，用于隔离不同模块对同一来源表的不同查询过滤。
     */
    public function __construct(?OptionSourceNormalizer $normalizer = null, $namespace = '')
    {
        $this->normalizer = $normalizer ?: new OptionSourceNormalizer();
        $this->namespace = trim((string)$namespace);
    }

    /**
     * 生成规范化过滤条件的稳定 key。
     *
     * @param array $filters 原始过滤条件。
     * @return string
     */
    public function filterKey(array $filters)
    {
        $parts = [];
        foreach ($this->normalizer->normalizeFilters($filters) as $filter) {
            $value = isset($filter['value']) ? $filter['value'] : '';
            $operator = isset($filter['operator']) ? (string)$filter['operator'] : 'eq';
            $parts[] = (string)$filter['field'] . ':' . $operator . '='
                . (is_array($value) ? implode(',', $value) : (string)$value);
        }
        sort($parts);
        return implode('&', $parts);
    }

    /**
     * 生成完整 table option 快照 key。
     *
     * 空连接、表名或值字段时返回空字符串，保持旧 facade 的不可缓存语义。
     *
     * @param array $source 查表来源配置。
     * @return string
     */
    public function tableKey(array $source)
    {
        $parts = [
            'flowdesk',
            'field_option_snapshot_v2',
            isset($source['connection']) ? (string)$source['connection'] : '',
            isset($source['table_name']) ? (string)$source['table_name'] : '',
            isset($source['value_field']) ? (string)$source['value_field'] : '',
            isset($source['label_field']) ? (string)$source['label_field'] : '',
            isset($source['group_field']) ? (string)$source['group_field'] : '',
            isset($source['group_label_field']) ? (string)$source['group_label_field'] : '',
            isset($source['group_label_table']) ? (string)$source['group_label_table'] : '',
            isset($source['group_label_value_field']) ? (string)$source['group_label_value_field'] : '',
            isset($source['group_label_label_field']) ? (string)$source['group_label_label_field'] : '',
            isset($source['order_field']) ? (string)$source['order_field'] : '',
            isset($source['order_dir']) ? (string)$source['order_dir'] : 'asc',
            isset($source['value_order_dir']) ? (string)$source['value_order_dir'] : '',
            isset($source['stopped_group_field']) ? (string)$source['stopped_group_field'] : '',
            isset($source['stopped_group_value']) ? (string)$source['stopped_group_value'] : '',
            isset($source['stopped_group_label']) ? (string)$source['stopped_group_label'] : '',
            !empty($source['distinct_values']) ? 'distinct' : 'all_rows',
            isset($source['display_option']) ? (string)$source['display_option'] : 'label',
            isset($source['display_group']) ? (string)$source['display_group'] : 'label',
            isset($source['additional_fields']) && is_array($source['additional_fields']) ? implode(',', $source['additional_fields']) : '',
        ];
        $filterKey = $this->filterKey(isset($source['filters']) && is_array($source['filters']) ? $source['filters'] : []);
        if ($filterKey !== '') {
            $parts[] = $filterKey;
        }
        if ($parts[3] === '' || $parts[4] === '' || $parts[5] === '') {
            return '';
        }
        if ($this->namespace !== '') {
            $parts[] = 'ns=' . $this->namespace;
        }
        return implode(':', $parts);
    }
}
