<?php

namespace Plinth\DeckCore\Core\Report;

/** Pivots hour-keyed metrics into structured cells without re-querying the database. */
class ReportHourPivot
{
    public static function enabled(array $config)
    {
        return !empty($config['hour_pivot']);
    }

    public static function configure(array $config, $metricAlias = 'a')
    {
        if (!self::enabled($config)) {
            return $config;
        }

        if (!isset($config['dimension_header']['_hr'])) {
            $config['dimension_header'] = array_merge([
                '_hr' => ['label' => '小时', 'expr' => $metricAlias . '.hr'],
            ], $config['dimension_header']);
        }
        $config['default_dimensions'] = array_values(array_unique(array_merge(['_hr'], isset($config['default_dimensions']) ? $config['default_dimensions'] : [])));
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
        if (self::enabled($config) && !in_array('_hr', $normal['dimension'], true)) {
            array_unshift($normal['dimension'], '_hr');
        }
        return $normal;
    }

    public static function visibleColumns(array $columns, array $config)
    {
        if (!self::enabled($config)) {
            return $columns;
        }
        $visible = [];
        foreach ($columns as $column) {
            if (!isset($column['key']) || $column['key'] !== '_hr') {
                $visible[] = $column;
            }
        }
        return $visible;
    }

    public static function pivotRows(array $rows, array $context)
    {
        if (!self::enabled(isset($context['config']) ? $context['config'] : [])) {
            return $rows;
        }

        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hour = isset($row['_hr']) ? (int)$row['_hr'] : 0;
            $keyParts = [];
            foreach ($context['plan']['dimensions'] as $dimension) {
                if ($dimension === '_hr') {
                    continue;
                }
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
                if ($field === '_hr') {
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
        foreach ($rows as &$row) {
            unset($row['_hr']);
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
