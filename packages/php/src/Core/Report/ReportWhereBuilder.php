<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * 将报表标准参数和结构化搜索条件编译为参数化 where 片段。
 * 字段名只能来自服务端 schema/config，用户值始终进入 bindings，不能拼入 SQL。
 */
class ReportWhereBuilder
{
    const COMPILED_FILTERS_KEY = '__fd_compiled_report_filters';

    public static function build(array $normal, array $config, array &$bindings)
    {
        $compiledFilters = isset($normal[self::COMPILED_FILTERS_KEY]) && is_array($normal[self::COMPILED_FILTERS_KEY])
            ? $normal[self::COMPILED_FILTERS_KEY]
            : [];
        $skip = array_flip(array_merge(
            ['dimension', 'content', 'page', 'pageSize', self::COMPILED_FILTERS_KEY],
            isset($config['skip_where']) && is_array($config['skip_where']) ? $config['skip_where'] : []
        ));
        $filterSchema = isset($config['filter_schema']) && is_array($config['filter_schema'])
            ? $config['filter_schema']
            : [];
        $dateFilterKey = isset($config['date_filter_key']) && trim((string)$config['date_filter_key']) !== ''
            ? trim((string)$config['date_filter_key'])
            : '_recdate';
        $where = [];
        foreach ($normal as $field => $value) {
            if (isset($skip[$field]) || ReportFilterSchema::isQueryDisabled($field, $filterSchema)) {
                continue;
            }
            $queryField = ReportFilterSchema::queryField($field, $filterSchema);
            if (is_array($value) && count($value) >= 2
                && ($field === $dateFilterKey || $field === '_recdate' || ReportFilterSchema::isRange($field, $filterSchema))) {
                $where[] = self::aliasField($queryField, $config) . ' between ' . self::sqlString($value[0], $bindings) . ' and ' . self::sqlString($value[1], $bindings);
                continue;
            }
            if (is_array($value)) {
                if (!empty($value)) {
                    $where[] = self::aliasField($queryField, $config) . ' in ' . self::sqlIn($value, $bindings);
                }
                continue;
            }
            if ($value !== '') {
                $where[] = self::aliasField($queryField, $config) . ' = ' . self::sqlString($value, $bindings);
            }
        }
        foreach ($compiledFilters as $filter) {
            $compiled = self::compiledFilter($filter, $bindings);
            if ($compiled !== '') {
                $where[] = $compiled;
            }
        }
        return $where;
    }

    private static function compiledFilter($filter, array &$bindings)
    {
        if (!is_array($filter) || empty($filter['field'])) {
            return '';
        }
        $field = (string)$filter['field'];
        $operator = isset($filter['operator']) ? (string)$filter['operator'] : '';
        $value = array_key_exists('value', $filter) ? $filter['value'] : null;
        if ($operator === 'is_null') {
            return $field . ' is null';
        }
        if ($operator === 'not_null') {
            return $field . ' is not null';
        }
        if ($operator === 'not_in') {
            $values = self::filterValues($value);
            return $values ? $field . ' not in ' . self::sqlIn($values, $bindings) : '';
        }
        if ($operator === 'contains' || $operator === 'not_contains') {
            $values = self::filterValues($value);
            if (!$values) {
                return '';
            }
            $parts = [];
            foreach ($values as $item) {
                if (!is_scalar($item)) {
                    continue;
                }
                $pattern = (string)$item;
                if ($pattern === '') {
                    continue;
                }
                if (strpos($pattern, '%') === false && strpos($pattern, '_') === false) {
                    $pattern = '%' . $pattern . '%';
                }
                $parts[] = $field . ($operator === 'contains' ? ' like ' : ' not like ')
                    . self::sqlString($pattern, $bindings);
            }
            if (!$parts) {
                return '';
            }
            if (count($parts) === 1) {
                return $parts[0];
            }
            return '(' . implode($operator === 'contains' ? ' or ' : ' and ', $parts) . ')';
        }
        $operators = [
            'neq' => '<>',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
        ];
        if (!isset($operators[$operator])) {
            return '';
        }
        return $field . ' ' . $operators[$operator] . ' ' . self::sqlString($value, $bindings);
    }

    private static function filterValues($value)
    {
        $values = is_array($value) ? $value : [$value];
        return array_values(array_filter($values, function ($item) {
            return $item !== '' && $item !== null;
        }));
    }

    /** 解析 raw 搜索字段别名；显式表达式优先，避免展示 label 覆盖筛选语义。 */
    public static function aliasField($field, array $config)
    {
        $field = (string)$field;
        if (strpos($field, '.') !== false || strpos($field, '(') !== false) {
            return $field;
        }
        $aliases = isset($config['field_aliases'][$field]) ? $config['field_aliases'][$field] : [];
        if (is_string($aliases) && $aliases !== '') {
            return $aliases;
        }
        if (is_array($aliases) && isset($aliases[0]) && $aliases[0] !== '') {
            return $aliases[0] . '.' . $field;
        }
        return $field;
    }

    /** 为 IN 条件逐项追加绑定值，返回与绑定顺序一致的占位符列表。 */
    public static function sqlIn(array $values, array &$bindings)
    {
        $quoted = [];
        foreach ($values as $value) {
            $quoted[] = self::sqlString($value, $bindings);
        }
        return '(' . implode(',', $quoted) . ')';
    }

    /** 把标量追加到 SQL 绑定数组并返回占位符，业务值不直接拼入 SQL。 */
    public static function sqlString($value, array &$bindings)
    {
        $bindings[] = $value;
        return '?';
    }
}
