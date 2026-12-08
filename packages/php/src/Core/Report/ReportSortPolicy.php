<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * Resolves and normalizes FlowReport default row-sort declarations.
 *
 * This policy is deliberately separate from Core query_policy.sort_fields:
 * the latter is an API whitelist for client-requested sorting, while this
 * policy describes the fallback order applied after a report is mapped.
 */
class ReportSortPolicy
{
    /**
     * Normalize the client sort request shared by data and export paths.
     *
     * The request is intentionally reduced to a field and a direction. Field
     * visibility/sortability is checked later against the compiled report
     * columns; invalid direction values therefore fall back to the report's
     * declared default rules instead of becoming an implicit SQL order.
     *
     * @param array $params Raw report request values.
     * @return array{field:string,order:string}
     */
    public static function request(array $params)
    {
        $field = isset($params['sort_field']) && is_scalar($params['sort_field'])
            ? trim((string)$params['sort_field'])
            : '';
        $order = isset($params['sort_order']) && is_scalar($params['sort_order'])
            ? strtolower(trim((string)$params['sort_order']))
            : '';

        if ($field === '' || !in_array($order, ['asc', 'desc'], true)) {
            return [
                'field' => '',
                'order' => '',
            ];
        }

        return [
            'field' => $field,
            'order' => $order,
        ];
    }

    /**
     * Resolve the report-configured default sort, then the model fallback.
     *
     * @param array $config Normalized ReportConfigBuilder values.
     * @param array $fallback Model-level defaultSort values.
     * @return array Normalized field/order/weights rules in declaration order.
     */
    public static function resolve(array $config, array $fallback = [])
    {
        if (isset($config['sort_fields']) && is_array($config['sort_fields'])) {
            return self::normalize($config['sort_fields']);
        }
        if (isset($config['default_sort']) && is_array($config['default_sort'])) {
            return self::normalize($config['default_sort']);
        }
        return self::normalize($fallback);
    }

    /**
     * Normalize legacy field => direction and weighted enum declarations.
     * Invalid entries are ignored as before; ReportRowSorter still applies
     * the visible-column whitelist and sort semantics.
     *
     * @param array $fields Legacy default sort declarations.
     * @return array[]
     */
    public static function normalize(array $fields)
    {
        $rules = [];
        foreach ($fields as $field => $order) {
            $weights = [];
            if (is_int($field) && is_array($order)) {
                $rule = $order;
                $field = isset($rule['field']) ? $rule['field'] : '';
                $order = isset($rule['order']) ? $rule['order'] : '';
                $weights = isset($rule['weights']) && is_array($rule['weights'])
                    ? $rule['weights']
                    : [];
            } elseif (is_array($order)) {
                $weights = $order;
                $order = isset($weights['orderType']) ? $weights['orderType'] : '';
                unset($weights['orderType']);
            }
            $field = trim((string)$field);
            $order = strtolower(trim((string)$order));
            if ($field === '' || !in_array($order, ['asc', 'desc'], true)) {
                continue;
            }
            $rules[] = [
                'field' => $field,
                'order' => $order,
                'weights' => $weights,
            ];
        }
        return $rules;
    }
}
