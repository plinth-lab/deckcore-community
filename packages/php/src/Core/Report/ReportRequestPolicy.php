<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * DeckCore 报表请求的服务端策略。
 *
 * 报表 Controller 只负责声明筛选项和业务配置；默认值、日期范围以及导出前置
 * 条件必须由同一份服务端 schema 解释，避免浏览器参数和 Model 校验各自维护一套规则。
 */
class ReportRequestPolicy
{
    /**
     * Compile request defaults and the authoritative filter schema.
     *
     * @param array $filters Compiled server-side filter declarations.
     * @return array
     */
    public static function filterDefaultParams(array $filters)
    {
        $params = ['__fd_filter_schema' => array_values($filters)];
        foreach ($filters as $filter) {
            if (!is_array($filter) || empty($filter['key']) || !array_key_exists('defaultValue', $filter)) {
                continue;
            }
            $value = $filter['defaultValue'];
            if ($value === '' || $value === null) {
                continue;
            }
            $params[(string)$filter['key']] = $value;
        }
        return $params;
    }

    /**
     * Merge raw request values over server defaults without allowing the client to replace schema metadata.
     *
     * @param array $params Raw HTTP parameters.
     * @param array $schema Compiled page schema.
     * @return array
     */
    public static function mergeParams(array $params, array $schema)
    {
        $filters = isset($schema['filters']) && is_array($schema['filters']) ? $schema['filters'] : [];
        $defaults = self::filterDefaultParams($filters);
        $merged = array_replace($defaults, $params);
        $merged['__fd_filter_schema'] = $defaults['__fd_filter_schema'];
        return $merged;
    }

    /**
     * Enforce the configured primary date span before the report Model runs.
     *
     * @param array $params Request values after server defaults were merged.
     * @param array $schema Compiled page schema.
     * @param array $config Report model configuration.
     * @return void
     */
    public static function validateDateSpan(array $params, array $schema, array $config)
    {
        $filters = isset($schema['filters']) && is_array($schema['filters'])
            ? array_values($schema['filters'])
            : [];
        $config['filter_schema'] = $filters;
        $primaryDateFilter = ReportRequest::primaryDateFilter($config, $params);
        $primaryDateKey = isset($primaryDateFilter['key']) ? (string)$primaryDateFilter['key'] : '';
        $maxDays = isset($config['max_date_span_days']) ? (int)$config['max_date_span_days'] : 0;
        foreach (ReportRequest::dateFilters($config) as $dateFilter) {
            $dateKey = (string)$dateFilter['key'];
            $value = array_key_exists($dateKey, $params) ? $params[$dateKey] : $dateFilter['default'];
            $range = self::dateRange($value);
            if (!$range || $maxDays <= 0 || $dateKey !== $primaryDateKey) {
                continue;
            }
            if (((int)$range[0]->diff($range[1])->days + 1) > $maxDays) {
                throw new DeckCoreApiException(
                    'QUERY_RANGE_TOO_LARGE',
                    '日期范围不能超过' . $maxDays . '天',
                    422,
                    ['field' => $dateKey, 'maxDays' => $maxDays]
                );
            }
        }
    }

    /**
     * Require at least one declared filter before a report export.
     *
     * Structured `__fd_filters` is authoritative when present; this prevents an empty
     * structured payload from falling back to stale raw parameters.
     *
     * @param array $params Request values after server defaults were merged.
     * @param array $schema Compiled page schema.
     * @return void
     */
    public static function validateExportConditions(array $params, array $schema)
    {
        $filters = isset($schema['filters']) && is_array($schema['filters']) ? $schema['filters'] : [];
        $allowedKeys = [];
        foreach ($filters as $filter) {
            if (is_array($filter) && !empty($filter['key'])) {
                $allowedKeys[(string)$filter['key']] = true;
            }
        }

        if (array_key_exists('__fd_filters', $params)) {
            $conditions = $params['__fd_filters'];
            if (is_string($conditions)) {
                $decoded = json_decode($conditions, true);
                $conditions = is_array($decoded) ? $decoded : [];
            }
            foreach (is_array($conditions) ? $conditions : [] as $condition) {
                $key = is_array($condition) && isset($condition['key']) ? (string)$condition['key'] : '';
                if ($key === '' || !isset($allowedKeys[$key])) {
                    continue;
                }
                foreach (['rawValue', 'values', 'value'] as $valueKey) {
                    if (array_key_exists($valueKey, $condition) && self::hasValue($condition[$valueKey])) {
                        return;
                    }
                }
            }
        } else {
            foreach (array_keys($allowedKeys) as $key) {
                if (array_key_exists($key, $params) && self::hasValue($params[$key])) {
                    return;
                }
            }
        }

        throw new DeckCoreApiException(
            'EXPORT_FILTER_REQUIRED',
            '报表导出必须先设置至少一个筛选条件',
            422
        );
    }

    /** @return array<int,\DateTimeImmutable> Empty array means no date filter was supplied. */
    private static function dateRange($value)
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_array($value)) {
            $items = array_values($value);
        } else {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            $items = is_array($decoded) ? array_values($decoded) : explode(',', (string)$value);
        }
        $items = array_values(array_filter($items, function ($item) {
            return is_scalar($item) && trim((string)$item) !== '';
        }));
        if (count($items) !== 2) {
            throw new DeckCoreApiException('QUERY_RANGE_INVALID', '日期范围不正确', 422);
        }
        try {
            $start = new \DateTimeImmutable((string)$items[0]);
            $end = new \DateTimeImmutable((string)$items[1]);
        } catch (\Exception $exception) {
            throw new DeckCoreApiException('QUERY_RANGE_INVALID', '日期范围不正确', 422);
        }
        if ($start > $end) {
            throw new DeckCoreApiException('QUERY_RANGE_INVALID', '日期范围不正确', 422);
        }
        return [$start, $end];
    }

    private static function hasValue($value)
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return false;
            }
            $first = substr($value, 0, 1);
            if ($first === '[' || $first === '{') {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return self::hasValue($decoded);
                }
            }
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasValue($item)) {
                    return true;
                }
            }
            return false;
        }
        return $value !== null;
    }
}
