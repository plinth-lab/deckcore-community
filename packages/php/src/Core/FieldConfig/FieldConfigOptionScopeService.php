<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 查表选项的 Subject DataScope 过滤服务。
 *
 * 该服务只处理已经生成的选项树和 scope 条件；数据库查询、权限条件解析
 * 和缓存生命周期仍由 FieldConfigSupport 负责。
 */
class FieldConfigOptionScopeService
{
    /**
     * 在 cursor 切片前递归过滤完整选项快照。
     *
     * @return array
     */
    public function filterItems(array $items, array $conditions, $fieldKey = '', array $supportedScopeFields = [], array $inheritedScope = [])
    {
        if (!$conditions) {
            return $items;
        }
        foreach ($conditions as $condition) {
            if (is_array($condition) && isset($condition['operator']) && (string)$condition['operator'] === 'denyAll') {
                return [];
            }
        }

        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $scope = $inheritedScope;
            if (isset($item['__scope']) && is_array($item['__scope'])) {
                foreach ($item['__scope'] as $key => $value) {
                    $scope[(string)$key] = (string)$value;
                }
            }
            foreach ($item as $key => $value) {
                if (is_array($value) && isset($value['value']) && (string)$value['value'] !== '') {
                    $scope[(string)$key] = (string)$value['value'];
                }
            }
            $hasChildren = isset($item['children']) && is_array($item['children']);
            if (!$hasChildren && $fieldKey !== '' && isset($item['value']) && (string)$item['value'] !== '') {
                $scope[(string)$fieldKey] = (string)$item['value'];
            }
            if ($hasChildren) {
                $item['children'] = $this->filterItems(
                    $item['children'],
                    $conditions,
                    $fieldKey,
                    $supportedScopeFields,
                    $scope
                );
                if (!$item['children']) {
                    continue;
                }
            } elseif (!$this->matches($scope, $conditions, $supportedScopeFields)) {
                continue;
            }
            $filtered[] = $item;
        }
        return $filtered;
    }

    /** @return bool */
    public function matches(array $scope, array $conditions, array $supportedScopeFields = [])
    {
        $supported = array_fill_keys($this->normalizedFields($supportedScopeFields), true);
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $field = $this->conditionField($condition);
            if ($field === '' || ($supported && !isset($supported[$field]))) {
                continue;
            }
            if (!array_key_exists($field, $scope)) {
                return false;
            }
            $operator = isset($condition['operator']) ? strtolower(str_replace('_', '', (string)$condition['operator'])) : 'in';
            $values = isset($condition['value']) ? $condition['value'] : (isset($condition['values']) ? $condition['values'] : []);
            $values = array_map('strval', is_array($values) ? $values : [$values]);
            $contains = in_array((string)$scope[$field], $values, true);
            if (in_array($operator, ['notin', 'neq', '!='], true)) {
                if ($contains) {
                    return false;
                }
                continue;
            }
            if (!$contains) {
                return false;
            }
        }
        return true;
    }

    /** Prefer stable DataScope dimension keys over report-specific SQL aliases. */
    public function conditionField(array $condition)
    {
        $key = isset($condition['key']) ? (string)$condition['key'] : '';
        if (strpos($key, '__fd_scope_') === 0) {
            return substr($key, strlen('__fd_scope_'));
        }
        $field = isset($condition['field']) ? trim((string)$condition['field'], " `\t\n\r\0\x0B") : '';
        if (strpos($field, '.') !== false) {
            $parts = explode('.', $field);
            $field = trim((string)end($parts), '`');
        }
        return $field;
    }

    /** @return array */
    public function sourceFields(array $source, $fieldKey)
    {
        return $this->normalizedFields(array_merge(
            [(string)$fieldKey, isset($source['value_field']) ? $source['value_field'] : '', isset($source['group_field']) ? $source['group_field'] : ''],
            isset($source['additional_fields']) && is_array($source['additional_fields']) ? $source['additional_fields'] : []
        ));
    }

    /** @return array */
    public function normalizedFields(array $fields)
    {
        $normalized = [];
        foreach ($fields as $field) {
            $field = DataValue::safeIdentifier((string)$field);
            if ($field !== '') {
                $normalized[$field] = true;
            }
        }
        return array_keys($normalized);
    }

    /** @return array */
    public function withoutMetadata(array $items)
    {
        foreach ($items as &$item) {
            if (!is_array($item)) {
                continue;
            }
            unset($item['__scope']);
            if (isset($item['children']) && is_array($item['children'])) {
                $item['children'] = $this->withoutMetadata($item['children']);
            }
        }
        unset($item);
        return $items;
    }
}
