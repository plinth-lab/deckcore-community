<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * Resolves the shared export-column contract used by reports and resources.
 *
 * The resolver only handles client column shape, order and cell format. The
 * caller remains responsible for the server-side available-column set and
 * any field/data permission filtering.
 */
class ReportExportColumns
{
    /**
     * Decode the browser's requested export columns without trusting them as
     * an available-column declaration.
     *
     * @param mixed $requestedColumns JSON text or an array of column objects.
     * @param bool $excludePrivate Whether keys beginning with `_` are private.
     * @return array
     */
    public static function requested($requestedColumns)
    {
        if (is_string($requestedColumns)) {
            $decoded = json_decode($requestedColumns, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($requestedColumns) ? $requestedColumns : [];
    }

    /**
     * Select available columns in the order requested by the client.
     * Unknown requested columns are ignored; an empty valid request falls back
     * to the server-declared available order. Report callers may declare
     * underscore-prefixed or action-like columns, so resource-only filtering
     * belongs in normalize().
     *
     * @param array $availableColumns Server-declared columns.
     * @param mixed $requestedColumns JSON text or an array of column objects.
     * @return array
     */
    public static function select(array $availableColumns, $requestedColumns, $excludePrivate = false)
    {
        $availableByKey = [];
        foreach ($availableColumns as $column) {
            if (!is_array($column) || !isset($column['key'])) {
                continue;
            }
            $key = (string)$column['key'];
            if ($key === '' || ($excludePrivate && $key[0] === '_')) {
                continue;
            }
            $availableByKey[$key] = self::normalizeColumn($column);
        }

        $columns = [];
        foreach (self::requested($requestedColumns) as $requested) {
            $key = is_array($requested) && isset($requested['key'])
                ? (string)$requested['key'] : '';
            if ($key !== '' && isset($availableByKey[$key])) {
                $columns[] = $availableByKey[$key];
            }
        }
        return empty($columns) ? array_values($availableByKey) : $columns;
    }

    /**
     * Normalize columns supplied by a resource export request. Resources may
     * not have a precompiled report schema, so their caller must still apply
     * field permissions after this method returns.
     *
     * @param array $columns Client-provided column descriptors.
     * @return array
     */
    public static function normalize(array $columns)
    {
        $normalized = [];
        foreach ($columns as $column) {
            if (!is_array($column)) {
                continue;
            }
            $key = isset($column['key']) ? (string)$column['key'] : '';
            $type = isset($column['type']) ? (string)$column['type'] : '';
            if (!self::isExportableKey($key, $type)) {
                continue;
            }
            $normalized[] = self::normalizeColumn($column);
        }
        return $normalized;
    }

    /**
     * @param array $column Column descriptor.
     * @param string $type Column type fallback.
     * @return string
     */
    public static function format(array $column, $type = '')
    {
        $format = isset($column['export']['format']) ? (string)$column['export']['format'] : '';
        if (in_array($format, ['text', 'plainText', 'number', 'money', 'dateTime'], true)) {
            return $format;
        }
        if (in_array((string)$type, ['number', 'dateTime'], true)) {
            return (string)$type;
        }
        return (string)$type === 'money' ? 'money' : 'text';
    }

    private static function normalizeColumn(array $column)
    {
        $key = isset($column['key']) ? (string)$column['key'] : '';
        $type = isset($column['type']) ? (string)$column['type'] : '';
        $column['key'] = $key;
        $column['title'] = isset($column['title']) && (string)$column['title'] !== ''
            ? (string)$column['title'] : $key;
        $column['type'] = $type;
        $column['format'] = self::format($column, $type);
        return $column;
    }

    private static function isExportableKey($key, $type)
    {
        return $key !== '' && $key[0] !== '_' && (string)$type !== 'actions';
    }
}
