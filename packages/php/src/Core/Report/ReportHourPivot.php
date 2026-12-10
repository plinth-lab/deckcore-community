<?php

namespace Plinth\DeckCore\Core\Report;

/** Pivots hour-keyed metrics into structured cells without re-querying the database. */
class ReportHourPivot
{
    public static function enabled(array $config)
    {
        return !empty($config['hour_pivot']);
    }

    /**
     * 解析小时透视维度 key：优先使用显式配置 `hour_pivot_dimension`，否则自动识别 `reg_hour`，兜底 `_hr`。
     *
     * @param array $config
     * @return string
     */
    public static function hourDimensionKey(array $config)
    {
        if (isset($config['hour_pivot_dimension']) && trim((string)$config['hour_pivot_dimension']) !== '') {
            return trim((string)$config['hour_pivot_dimension']);
        }
        $dimHeaders = isset($config['dimension_header']) && is_array($config['dimension_header'])
            ? $config['dimension_header']
            : [];
        if (isset($dimHeaders['reg_hour']) && !isset($dimHeaders['_hr'])) {
            return 'reg_hour';
        }
        return '_hr';
    }

    /**
     * 解析小时物理列表达式：优先 `hour_pivot_expr`，其次 `hour_pivot_column`，兜底 `<metricAlias>.hr`。
     *
     * @param array $config
     * @param string $metricAlias
     * @return string
     */
    public static function hourSourceExpr(array $config, $metricAlias = 'a')
    {
        if (isset($config['hour_pivot_expr']) && trim((string)$config['hour_pivot_expr']) !== '') {
            return trim((string)$config['hour_pivot_expr']);
        }
        if (isset($config['hour_pivot_column']) && trim((string)$config['hour_pivot_column']) !== '') {
            $col = trim((string)$config['hour_pivot_column']);
            return strpos($col, '.') !== false ? $col : ($metricAlias . '.' . $col);
        }
        return $metricAlias . '.hr';
    }

    public static function configure(array $config, $metricAlias = 'a')
    {
        if (!self::enabled($config)) {
            return $config;
        }

        $hourKey = self::hourDimensionKey($config);
        $hourExpr = self::hourSourceExpr($config, $metricAlias);
        if (!isset($config['dimension_header'][$hourKey])) {
            $config['dimension_header'] = array_merge([
                $hourKey => ['label' => '小时', 'expr' => $hourExpr],
            ], $config['dimension_header']);
        }
        $config['default_dimensions'] = array_values(array_unique(array_merge([$hourKey], isset($config['default_dimensions']) ? $config['default_dimensions'] : [])));
        if (!isset($config['field_aliases']) || !is_array($config['field_aliases'])) {
            $config['field_aliases'] = [];
        }
        foreach (self::hourMetricFields($config) as $field => $baseField) {
            if (self::configuredAlias(isset($config['field_aliases'][$field]) ? $config['field_aliases'][$field] : null, $field) !== '') {
                continue;
            }
            $baseAlias = self::configuredAlias(
                isset($config['field_aliases'][$baseField]) ? $config['field_aliases'][$baseField] : null,
                $baseField
            );
            $config['field_aliases'][$field] = $baseAlias !== ''
                ? $baseAlias
                : $metricAlias . '.' . $baseField;
        }
        return $config;
    }

    public static function normalizeParams(array $normal, array $config)
    {
        $hourKey = self::hourDimensionKey($config);
        if (self::enabled($config) && !in_array($hourKey, $normal['dimension'], true)) {
            array_unshift($normal['dimension'], $hourKey);
        }
        return $normal;
    }

    public static function visibleColumns(array $columns, array $config)
    {
        if (!self::enabled($config)) {
            return $columns;
        }
        $hourKey = self::hourDimensionKey($config);
        $visible = [];
        foreach ($columns as $column) {
            if (!isset($column['key']) || $column['key'] !== $hourKey) {
                $visible[] = $column;
            }
        }
        return $visible;
    }

    public static function pivotRows(array $rows, array $context)
    {
        $config = isset($context['config']) && is_array($context['config']) ? $context['config'] : [];
        if (!self::enabled($config)) {
            return $rows;
        }

        $hourKey = self::hourDimensionKey($config);
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hour = isset($row[$hourKey]) ? (int)$row[$hourKey] : 0;
            $keyParts = [];
            $groupKeys = [];
            foreach ($context['plan']['dimensions'] as $dimension) {
                if ($dimension === $hourKey) {
                    continue;
                }
                $groupKeys[(string)$dimension] = true;
                $keyParts[$dimension] = isset($row[$dimension]) ? $row[$dimension] : '';
            }
            $key = md5(json_encode($keyParts));
            if (!isset($result[$key])) {
                $result[$key] = $keyParts;
            }
            foreach ($row as $field => $value) {
                if (preg_match('/^(.+)_hr(\d+)$/', (string)$field, $matches)) {
                    if ((int)$matches[2] === $hour) {
                        $result[$key][$field] = $value;
                    }
                    continue;
                }
                if ($field === $hourKey) {
                    continue;
                }
                // Dimension values identify the group; numeric dimensions must never be
                // accumulated as metrics when hourly source rows share the same key.
                if (isset($groupKeys[(string)$field])) {
                    continue;
                }
                if (!isset($result[$key][$field])) {
                    $result[$key][$field] = $value;
                } elseif (is_numeric($value)) {
                    $result[$key][$field] += (float)$value;
                }
            }
        }
        return array_values($result);
    }

    public static function hideHourValue(array $rows, array $config)
    {
        if (!self::enabled($config)) {
            return $rows;
        }
        $hourKey = self::hourDimensionKey($config);
        foreach ($rows as &$row) {
            unset($row[$hourKey]);
        }
        unset($row);
        return $rows;
    }

    private static function hourMetricFields(array $config)
    {
        $fields = [];
        foreach (ReportFieldAliases::metricReferences($config) as $field) {
            if (preg_match('/^(.+)_hr\d+$/', $field, $matches)) {
                $fields[$field] = $matches[1];
                continue;
            }
            if (preg_match('/^(.+)_hrN$/', $field, $matches)) {
                $bucketCount = isset($config['hour_pivot_bucket_count'])
                    ? max(1, (int)$config['hour_pivot_bucket_count'])
                    : 24;
                for ($hour = 0; $hour < $bucketCount; $hour++) {
                    $fields[$matches[1] . '_hr' . $hour] = $matches[1];
                }
            }
        }
        return $fields;
    }

    private static function configuredAlias($alias, $field)
    {
        if (is_string($alias) && trim($alias) !== '') {
            return trim($alias);
        }
        if (!is_array($alias)) {
            return '';
        }
        if (isset($alias['expr']) && trim((string)$alias['expr']) !== '') {
            return trim((string)$alias['expr']);
        }
        if (isset($alias[0]) && trim((string)$alias[0]) !== '') {
            return trim((string)$alias[0]) . '.' . $field;
        }
        return '';
    }
}
