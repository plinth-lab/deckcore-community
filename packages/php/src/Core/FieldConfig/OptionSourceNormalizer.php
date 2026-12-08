<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 归一化字段配置的选项源。
 *
 * Core 与 ThinkPHP5 都通过这里生成查表源，避免保存端和运行端对过滤器、
 * 分组共享及渐进加载参数采用不同结构。该类只处理配置契约，不执行查询。
 */
class OptionSourceNormalizer
{
    /**
     * 返回受支持的选项源类型，未知值按固定选项处理。
     *
     * @param mixed $type 原始类型。
     * @return string
     */
    public function sourceType($type)
    {
        $type = (string)$type;
        return in_array($type, ['fixed', 'table', 'field', 'auc'], true) ? $type : 'fixed';
    }

    /**
     * 归一化展示模式。
     *
     * @param mixed $mode 原始展示模式。
     * @return string
     */
    public function displayMode($mode)
    {
        $mode = (string)$mode;
        return in_array($mode, ['label', 'value', 'value_label'], true) ? $mode : 'label';
    }

    /**
     * 归一化查表选项源。
     *
     * @param array $item 原始配置。
     * @return array 规范化后的单元素数组；必要字段缺失时返回空数组。
     */
    public function normalizeTable(array $item)
    {
        $row = [
            'type' => 'table',
            'connection' => $this->safeIdentifier(DataValue::value($item, 'connection', ''), true),
            'table_name' => $this->safeIdentifier(DataValue::value($item, 'table_name', '')),
            'value_field' => $this->safeIdentifier(DataValue::value($item, 'value_field', '')),
            'label_field' => $this->safeIdentifier(DataValue::value($item, 'label_field', '')),
            'group_field' => $this->safeIdentifier(DataValue::value($item, 'group_field', '')),
            'group_label_field' => $this->safeIdentifier(DataValue::value($item, 'group_label_field', '')),
            'group_label_table' => $this->safeIdentifier(DataValue::value($item, 'group_label_table', '')),
            'group_label_value_field' => $this->safeIdentifier(DataValue::value($item, 'group_label_value_field', '')),
            'group_label_label_field' => $this->safeIdentifier(DataValue::value($item, 'group_label_label_field', '')),
            'order_field' => $this->safeIdentifier(DataValue::value($item, 'order_field', '')),
            'order_dir' => strtolower((string)DataValue::value($item, 'order_dir', 'asc')) === 'desc' ? 'desc' : 'asc',
            'distinct_values' => DataValue::boolInt(DataValue::value($item, 'distinct_values', 0)),
            'filters' => $this->normalizeFilters($this->rawFilters($item)),
            'extra_options' => $this->normalizeExtraOptions(DataValue::value($item, 'extra_options', [])),
            'display_option' => $this->displayMode(DataValue::value($item, 'display_option', 'label')),
            'display_group' => $this->displayMode(DataValue::value($item, 'display_group', 'label')),
            'cache_enabled' => DataValue::boolInt(DataValue::value($item, 'cache_enabled', 1)),
            'additional_fields' => $this->normalizeIdentifierList(DataValue::value($item, 'additional_fields', [])),
            'shared_source_key' => $this->safeIdentifier(DataValue::value($item, 'shared_source_key', ''), true),
            'shared_level' => max(0, (int)DataValue::value($item, 'shared_level', 0)),
            // 保留渐进渲染契约；本期不因重构删除性能相关字段。
            'chunk_size' => max(100, min(5000, (int)DataValue::value($item, 'chunk_size', 5000))),
            'lazy_render' => DataValue::boolInt(DataValue::value($item, 'lazy_render', 0)),
        ];

        // 保留可选组内排序与停投分组显式配置（区分“未配置”与“显式置空禁用”）。
        if (array_key_exists('value_order_dir', $item)) {
            $row['value_order_dir'] = strtolower((string)$item['value_order_dir']) === 'desc' ? 'desc' : 'asc';
        }
        if (array_key_exists('stopped_group_field', $item)) {
            $row['stopped_group_field'] = $this->safeIdentifier((string)$item['stopped_group_field']);
        }
        if (array_key_exists('stopped_group_value', $item)) {
            $row['stopped_group_value'] = trim((string)$item['stopped_group_value']);
        }
        if (array_key_exists('stopped_group_label', $item)) {
            $row['stopped_group_label'] = trim((string)$item['stopped_group_label']);
        }

        // Older seed/config rows used status_field/status_value as a compact
        // equivalent of one equality filter. Convert it before persistence so
        // the runtime has one filter contract and no status semantics vanish
        // during an editor round-trip.
        $statusField = $this->safeIdentifier(DataValue::value($item, 'status_field', ''));
        $statusValue = DataValue::value($item, 'status_value', null);
        if ($statusField !== '' && $statusValue !== null && $statusValue !== '') {
            $hasStatusFilter = false;
            foreach ($row['filters'] as $filter) {
                if (isset($filter['field']) && $filter['field'] === $statusField) {
                    $hasStatusFilter = true;
                    break;
                }
            }
            if (!$hasStatusFilter) {
                $row['filters'][] = ['field' => $statusField, 'value' => $statusValue];
            }
        }

        $cacheTtl = (int)DataValue::value($item, 'cache_ttl', 0);
        if ($cacheTtl > 0) {
            $row['cache_ttl'] = $cacheTtl;
        }
        if ($row['shared_source_key'] === '' || $row['shared_level'] < 1) {
            unset($row['shared_source_key'], $row['shared_level'], $row['chunk_size']);
        }
        if ($row['table_name'] === '' || $row['value_field'] === '' || $row['label_field'] === '') {
            return [];
        }
        return [$row];
    }

    /**
     * 把旧的关联数组过滤器和新的列表过滤器统一为列表。
     *
     * @param mixed $filters 原始过滤器。
     * @return array
     */
    public function normalizeFilters($filters)
    {
        if (is_string($filters)) {
            $decoded = json_decode($filters, true);
            $filters = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($filters)) {
            return [];
        }

        $normalized = [];
        foreach ($filters as $key => $item) {
            if (is_array($item) && isset($item['field'])) {
                $field = $this->safeIdentifier($item['field']);
                $value = array_key_exists('value', $item) ? $item['value'] : null;
                $operator = isset($item['operator']) ? (string)$item['operator'] : '';
            } else {
                $field = $this->safeIdentifier($key);
                $value = $item;
                $operator = '';
            }
            if ($field === '' || $value === '' || $value === null) {
                continue;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, function ($entry) {
                    return is_scalar($entry) && $entry !== '';
                }));
                if (!$value) {
                    continue;
                }
            } elseif (!is_scalar($value)) {
                continue;
            }
            $operator = in_array($operator, ['eq', 'neq', 'in', 'not_in'], true) ? $operator : '';
            if (is_array($value)) {
                $operator = $operator === 'not_in' || $operator === 'neq' ? 'not_in' : 'in';
            } else {
                $operator = $operator === 'not_in' || $operator === 'neq' ? 'neq' : 'eq';
            }
            $filter = ['field' => $field];
            if (!in_array($operator, ['eq', 'in'], true)) {
                $filter['operator'] = $operator;
            }
            $filter['value'] = $value;
            $normalized[] = $filter;
        }
        return $normalized;
    }

    private function rawFilters(array $item)
    {
        foreach (['filters', 'where', 'filter'] as $key) {
            if (array_key_exists($key, $item)) {
                return $item[$key];
            }
        }
        return [];
    }

    private function normalizeIdentifierList($value)
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,;]+/', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach ($value as $item) {
            $field = $this->safeIdentifier($item);
            if ($field !== '' && !in_array($field, $items, true)) {
                $items[] = $field;
            }
        }
        return $items;
    }

    private function normalizeExtraOptions($items)
    {
        if (is_string($items) && trim($items) !== '') {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($items)) {
            return [];
        }
        $options = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $value = isset($item['value']) ? trim((string)$item['value']) : '';
                $label = isset($item['label']) ? trim((string)$item['label']) : $value;
            } else {
                $value = trim((string)$item);
                $label = $value;
            }
            if ($value !== '') {
                $options[$value] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
            }
        }
        return array_values($options);
    }

    private function safeIdentifier($value, $allowEmpty = false)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return $allowEmpty ? '' : '';
        }
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value) ? $value : '';
    }
}
