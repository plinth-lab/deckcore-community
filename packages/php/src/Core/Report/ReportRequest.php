<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Support\DataValue;

/** 从单次报表请求解析维度、指标、筛选和排序，只保留服务端声明的业务字段。 */
class ReportRequest
{
    public static function normalize(array $params, array $config)
    {
        $normal = [];
        $allowedFilterKeys = self::allowedFilterKeys($config);
        $dateFilter = self::primaryDateFilter($config, $params);
        if (!empty($dateFilter['key'])) {
            $normal[$dateFilter['key']] = ReportValue::rangeValue(DataValue::value(
                $params,
                $dateFilter['key'],
                $dateFilter['default']
            ));
        }
        $defaultDimensions = self::filterDefaultValue($config, 'dimension', $config['default_dimensions']);
        $defaultContent = self::filterDefaultValue($config, 'content', $config['default_content']);
        $normal['dimension'] = ReportValue::listFrom($params, 'dimension', $defaultDimensions);
        if (empty($normal['dimension'])) {
            $normal['dimension'] = ReportValue::listValue($defaultDimensions);
        }
        $normal['content'] = ReportValue::firstFrom($params, 'content', $defaultContent);
        $normal['page'] = max(1, (int)DataValue::value($params, 'page', 1));
        $normal['pageSize'] = max(1, (int)DataValue::value($params, 'pageSize', DataValue::value($params, 'limit', 50)));

        foreach ($params as $key => $value) {
            if (isset($normal[$key]) || strpos((string)$key, '__fd_') === 0 || in_array($key, ['limit', 'sort_field', 'sort_order'], true)) {
                continue;
            }
            if ($allowedFilterKeys !== null && !isset($allowedFilterKeys[(string)$key])) {
                continue;
            }
            if (is_array($value)) {
                $list = ReportValue::listValue($value);
                if (!empty($list)) {
                    $normal[$key] = $list;
                }
            } elseif ($value !== '' && $value !== null) {
                $normal[$key] = trim((string)$value);
            }
        }

        return $normal;
    }

    /**
     * 从服务端搜索 schema 解析主日期轴；请求中有值的日期优先，其次使用有默认值的日期。
     *
     * @param array $config 含 filter_schema 的已编译报表配置。
     * @param array $params 当前请求值。
     * @return array 包含 key/default；没有日期筛选时返回空数组。
     */
    public static function primaryDateFilter(array $config, array $params = [])
    {
        $fallback = [];
        foreach (self::dateFilters($config) as $candidate) {
            if (array_key_exists($candidate['key'], $params)
                && !empty(ReportValue::rangeValue($params[$candidate['key']]))) {
                return $candidate;
            }
            if (!empty(ReportValue::rangeValue($candidate['default']))) {
                return $candidate;
            }
            if (empty($fallback)) {
                $fallback = $candidate;
            }
        }
        if (!empty($fallback)) {
            return $fallback;
        }
        return [];
    }

    /** 返回服务端声明的全部日期范围，避免畸形辅助日期绕过统一校验。 */
    public static function dateFilters(array $config)
    {
        $filters = [];
        foreach (isset($config['filter_schema']) && is_array($config['filter_schema']) ? $config['filter_schema'] : [] as $filter) {
            if (!is_array($filter) || empty($filter['key']) || empty($filter['type'])
                || !in_array($filter['type'], ['dateRange', 'monthRange', 'dateTimeRange'], true)) {
                continue;
            }
            $filters[] = [
                'key' => (string)$filter['key'],
                'default' => array_key_exists('defaultValue', $filter) ? $filter['defaultValue'] : [],
            ];
        }
        return $filters;
    }

    private static function filterDefaultValue(array $config, $key, $fallback)
    {
        foreach (isset($config['filter_schema']) && is_array($config['filter_schema']) ? $config['filter_schema'] : [] as $filter) {
            if (is_array($filter) && isset($filter['key']) && (string)$filter['key'] === (string)$key
                && array_key_exists('defaultValue', $filter)) {
                return $filter['defaultValue'];
            }
        }
        return $fallback;
    }

    /** HTTP 入口注入服务端 schema 后，只接受业务实际声明的筛选字段。 */
    private static function allowedFilterKeys(array $config)
    {
        if (!ReportFilterSchema::isAuthoritative($config)) {
            return null;
        }
        $keys = [];
        foreach (isset($config['filter_schema']) && is_array($config['filter_schema']) ? $config['filter_schema'] : [] as $filter) {
            if (is_array($filter) && isset($filter['key']) && (string)$filter['key'] !== '') {
                $keys[(string)$filter['key']] = true;
            }
        }
        return $keys;
    }
}
