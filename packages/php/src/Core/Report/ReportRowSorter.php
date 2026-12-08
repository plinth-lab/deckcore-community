<?php

namespace Plinth\DeckCore\Core\Report;

/** Stable in-memory row sorter used after a report query has returned its full result. */
class ReportRowSorter
{
    /**
     * Sort mapped rows by a valid explicit column or configured legacy defaults.
     *
     * @param array $rows Mapped report detail rows.
     * @param array $columns Visible report columns used as the sort whitelist.
     * @param array $params Request parameters containing optional sort_field/order.
     * @param array $defaultSort Ordered field => direction defaults.
     * @return array
     */
    public static function sort(array $rows, array $columns, array $params, array $defaultSort = [])
    {
        $rules = self::requestMultiRules($columns, $params);
        if (empty($rules)) {
            $request = ReportSortPolicy::request($params);
            $field = $request['field'];
            $order = $request['order'];
            $column = self::sortableColumn($columns, $field);
            $rules = $column !== null && in_array($order, ['asc', 'desc'], true)
                ? [self::rule($field, $order, $column)]
                : self::defaultRules($columns, $defaultSort);
        }
        if (empty($rules)) {
            return $rows;
        }

        $decorated = [];
        foreach ($rows as $index => $row) {
            $values = [];
            foreach ($rules as $rule) {
                $values[] = self::sortValue(
                    is_array($row) && array_key_exists($rule['field'], $row) ? $row[$rule['field']] : null,
                    $rule['column'],
                    $rule['weights']
                );
            }
            $decorated[] = ['index' => $index, 'row' => $row, 'values' => $values];
        }

        usort($decorated, function ($left, $right) use ($rules) {
            foreach ($rules as $index => $rule) {
                $leftValue = $left['values'][$index];
                $rightValue = $right['values'][$index];
                $comparison = self::compareValues($leftValue, $rightValue, $rule['empty']);
                $fixedEmptyPosition = $leftValue['empty'] !== $rightValue['empty']
                    && in_array($rule['empty'], ['first', 'last'], true);
                if ($comparison === 0) {
                    continue;
                }
                if ($rule['order'] === 'desc' && !$fixedEmptyPosition) {
                    $comparison *= -1;
                }
                return $comparison;
            }
            return $left['index'] - $right['index'];
        });

        return array_values(array_map(function ($item) {
            return $item['row'];
        }, $decorated));
    }

    /** Parse optional multi-column `sort_rules` (JSON string or array of `{key, order}` entries). */
    private static function requestMultiRules(array $columns, array $params)
    {
        if (!isset($params['sort_rules'])) {
            return [];
        }
        $raw = $params['sort_rules'];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw) || empty($raw)) {
            return [];
        }
        $rules = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $field = isset($entry['key']) ? trim((string)$entry['key']) : (isset($entry['field']) ? trim((string)$entry['field']) : '');
            $order = strtolower(trim((string)($entry['order'] ?? '')));
            if ($field === '' || isset($seen[$field]) || !in_array($order, ['asc', 'desc'], true)) {
                continue;
            }
            $column = self::sortableColumn($columns, $field);
            if ($column === null) {
                continue;
            }
            $seen[$field] = true;
            $rules[] = self::rule($field, $order, $column);
        }
        return $rules;
    }

    private static function defaultRules(array $columns, array $defaultSort)
    {
        $rules = [];
        foreach (ReportSortPolicy::normalize($defaultSort) as $defaultRule) {
            $field = $defaultRule['field'];
            $order = $defaultRule['order'];
            $weights = $defaultRule['weights'];
            $column = self::sortableColumn($columns, $field);
            if ($column !== null) {
                $rules[] = self::rule($field, $order, $column, $weights);
            }
        }
        return $rules;
    }

    private static function rule($field, $order, array $column, array $weights = [])
    {
        $empty = isset($column['sort']['empty']) && in_array($column['sort']['empty'], ['first', 'last', 'natural'], true)
            ? $column['sort']['empty']
            : 'natural';
        return [
            'field' => (string)$field,
            'order' => (string)$order,
            'column' => $column,
            'empty' => $empty,
            'weights' => $weights,
        ];
    }

    private static function sortableColumn(array $columns, $field)
    {
        if ($field === '') {
            return null;
        }
        foreach ($columns as $column) {
            if (!is_array($column) || !isset($column['key']) || (string)$column['key'] !== $field) {
                continue;
            }
            if (!isset($column['sort']) || !is_array($column['sort']) || (isset($column['sort']['enabled']) && !$column['sort']['enabled'])) {
                return null;
            }
            return $column;
        }
        return null;
    }

    private static function sortValue($value, array $column, array $weights = [])
    {
        if (isset($column['type']) && $column['type'] === 'multiline') {
            $value = self::multilineValue($value, $column);
        }
        if ($value === null || $value === '' || $value === '-') {
            return ['empty' => true, 'numeric' => false, 'ranked' => false, 'value' => ''];
        }
        $weightKey = is_scalar($value) ? (string)$value : '';
        if ($weightKey !== '' && array_key_exists($weightKey, $weights)) {
            $weight = $weights[$weightKey];
            return [
                'empty' => false,
                'numeric' => is_int($weight) || is_float($weight) || is_numeric($weight),
                'ranked' => true,
                'value' => is_numeric($weight) ? (float)$weight : (string)$weight,
            ];
        }
        if (is_bool($value)) {
            return ['empty' => false, 'numeric' => true, 'ranked' => false, 'value' => $value ? 1 : 0];
        }
        if (is_int($value) || is_float($value)) {
            return ['empty' => false, 'numeric' => true, 'ranked' => false, 'value' => (float)$value];
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $text = trim(strip_tags((string)$value));
        if ($text === '') {
            return ['empty' => true, 'numeric' => false, 'ranked' => false, 'value' => ''];
        }
        $numeric = str_replace(',', '', $text);
        if (substr($numeric, -1) === '%') {
            $numeric = substr($numeric, 0, -1);
        }
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $numeric)) {
            return ['empty' => false, 'numeric' => true, 'ranked' => false, 'value' => (float)$numeric];
        }
        return ['empty' => false, 'numeric' => false, 'ranked' => false, 'value' => $text];
    }

    private static function multilineValue($value, array $column)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!isset($column['sort']['multiLine']) || $column['sort']['multiLine'] !== 'firstLine') {
            return implode(' ', array_map('strval', $value));
        }
        // Positional metric arrays no longer contain formula keys; the first value
        // still matches the first metricLines label used by firstLine sorting.
        if ($value === array_values($value)) {
            return isset($value[0]) ? $value[0] : null;
        }
        $lines = isset($column['metricLines']) && is_array($column['metricLines']) ? $column['metricLines'] : [];
        foreach ($lines as $key => $_label) {
            if (array_key_exists($key, $value)) {
                return $value[$key];
            }
        }
        foreach ($value as $item) {
            return $item;
        }
        return null;
    }

    private static function compareValues(array $left, array $right, $emptyPolicy)
    {
        if ($left['empty'] || $right['empty']) {
            if ($left['empty'] && $right['empty']) {
                return 0;
            }
            if ($emptyPolicy === 'first') {
                return $left['empty'] ? -1 : 1;
            }
            return $left['empty'] ? 1 : -1;
        }
        if ($left['ranked'] !== $right['ranked']) {
            return $left['ranked'] ? -1 : 1;
        }
        if ($left['numeric'] && $right['numeric']) {
            if ($left['value'] == $right['value']) {
                return 0;
            }
            return $left['value'] < $right['value'] ? -1 : 1;
        }
        return self::compareText((string)$left['value'], (string)$right['value']);
    }

    private static function compareText($left, $right)
    {
        static $initialized = false;
        static $collator = null;

        if (!$initialized) {
            $initialized = true;
            if (class_exists('\\Collator')) {
                $collator = new \Collator('zh_CN');
                $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
            }
        }
        if ($collator !== null) {
            $comparison = $collator->compare($left, $right);
            if ($comparison !== false) {
                return $comparison;
            }
        }
        if (function_exists('iconv')) {
            $leftGbk = @iconv('UTF-8', 'GBK//IGNORE', $left);
            $rightGbk = @iconv('UTF-8', 'GBK//IGNORE', $right);
            if ($leftGbk !== false && $rightGbk !== false) {
                $comparison = strnatcasecmp($leftGbk, $rightGbk);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }
        }
        return strnatcasecmp($left, $right);
    }
}
