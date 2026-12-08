<?php

namespace Plinth\DeckCore\Core\Report;

use InvalidArgumentException;

/** Compiles bounded-query, export-limit and timeout policy from a report blueprint. */
class QueryPolicyCompiler
{
    public function compile(array $blueprint, array $request = [])
    {
        $policy = isset($blueprint['query_policy']) && is_array($blueprint['query_policy'])
            ? $blueprint['query_policy']
            : [];
        $defaults = isset($blueprint['defaults']) && is_array($blueprint['defaults'])
            ? $blueprint['defaults']
            : [];

        $dimensions = $this->requestedKeys(
            isset($request['dimensions']) ? $request['dimensions'] : [],
            isset($defaults['dimensions']) ? $defaults['dimensions'] : []
        );
        $metrics = $this->requestedKeys(
            isset($request['metrics']) ? $request['metrics'] : [],
            isset($defaults['metrics']) ? $defaults['metrics'] : []
        );

        $this->assertAllowed($dimensions, isset($policy['allowed_dimensions']) ? $policy['allowed_dimensions'] : [], 'dimension');
        $this->assertAllowed($metrics, isset($policy['allowed_metrics']) ? $policy['allowed_metrics'] : [], 'metric');
        $maxDimensions = isset($policy['max_dimensions']) ? (int)$policy['max_dimensions'] : 0;
        if ($maxDimensions > 0 && count($dimensions) > $maxDimensions) {
            throw new InvalidArgumentException('query requests more than ' . $maxDimensions . ' dimensions');
        }

        $metricPlan = $this->metricPlan($metrics, isset($blueprint['metrics']) ? $blueprint['metrics'] : []);

        return [
            'dimensions' => $dimensions,
            'metrics' => $metrics,
            'source_metrics' => $metricPlan['source'],
            'computed_metrics' => $metricPlan['computed'],
            'filters' => $this->normalizeFilters(
                isset($request['filters']) ? $request['filters'] : [],
                isset($policy['filter_fields']) ? $policy['filter_fields'] : []
            ),
            'sort' => $this->normalizeSort(
                isset($request['sort']) ? $request['sort'] : [],
                isset($policy['sort_fields']) ? $policy['sort_fields'] : []
            ),
            'limit' => $this->normalizeLimit(
                isset($request['limit']) ? $request['limit'] : null,
                isset($policy['max_rows']) ? (int)$policy['max_rows'] : 0
            ),
        ];
    }

    private function requestedKeys($requested, $defaults)
    {
        $keys = $this->normalizeKeys($requested);
        return $keys ? $keys : $this->normalizeKeys($defaults);
    }

    private function assertAllowed(array $requested, array $allowed, $type)
    {
        foreach ($requested as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException($type . ' "' . $key . '" is not allowed by report query policy');
            }
        }
    }

    private function metricPlan(array $selected, array $definitions)
    {
        $source = [];
        $computed = [];
        $sourceSeen = [];
        $computedSeen = [];
        foreach ($selected as $key) {
            $this->collectMetric($key, $definitions, $source, $computed, $sourceSeen, $computedSeen);
        }
        return ['source' => $source, 'computed' => $computed];
    }

    private function collectMetric($key, array $definitions, array &$source, array &$computed, array &$sourceSeen, array &$computedSeen)
    {
        if (!isset($definitions[$key])) {
            throw new InvalidArgumentException('metric "' . $key . '" is missing from compiled report blueprint');
        }
        $metric = $definitions[$key];
        if (isset($metric['kind']) && $metric['kind'] === 'formula') {
            foreach (isset($metric['dependencies']) ? $metric['dependencies'] : [] as $dependency) {
                $this->collectMetric($dependency, $definitions, $source, $computed, $sourceSeen, $computedSeen);
            }
            if (!isset($computedSeen[$key])) {
                $computedSeen[$key] = true;
                $computed[] = $key;
            }
            return;
        }
        if (!isset($sourceSeen[$key])) {
            $sourceSeen[$key] = true;
            $source[] = $key;
        }
    }

    private function normalizeFilters($filters, array $allowed)
    {
        if (!is_array($filters) || !$filters) {
            return [];
        }
        $clauses = [];
        if ($this->isList($filters)) {
            $clauses = $filters;
        } else {
            foreach ($filters as $field => $value) {
                if (is_array($value) && array_key_exists('operator', $value)) {
                    $clauses[] = [
                        'field' => $field,
                        'operator' => $value['operator'],
                        'value' => isset($value['value']) ? $value['value'] : null,
                    ];
                } else {
                    $clauses[] = ['field' => $field, 'operator' => 'eq', 'value' => $value];
                }
            }
        }

        $normalized = [];
        foreach ($clauses as $clause) {
            if (!is_array($clause)) {
                throw new InvalidArgumentException('filter clause must be an array');
            }
            $field = trim(isset($clause['field']) ? (string)$clause['field'] : '');
            if (!isset($allowed[$field])) {
                throw new InvalidArgumentException('filter "' . $field . '" is not allowed by report query policy');
            }
            $operator = strtolower(trim(isset($clause['operator']) ? (string)$clause['operator'] : 'eq'));
            if (!in_array($operator, $allowed[$field]['operators'], true)) {
                throw new InvalidArgumentException('operator "' . $operator . '" is not allowed for filter "' . $field . '"');
            }
            $normalized[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => isset($clause['value']) ? $clause['value'] : null,
            ];
        }
        return $normalized;
    }

    private function normalizeSort($sort, array $allowed)
    {
        if (!is_array($sort) || !$sort) {
            return [];
        }
        $items = $this->isList($sort) ? $sort : [$sort];
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('sort clause must be an array');
            }
            $field = trim(isset($item['field']) ? (string)$item['field'] : '');
            if (!in_array($field, $allowed, true)) {
                throw new InvalidArgumentException('sort field "' . $field . '" is not allowed by report query policy');
            }
            $direction = strtolower(trim(isset($item['direction']) ? (string)$item['direction'] : 'asc'));
            if (!in_array($direction, ['asc', 'desc'], true)) {
                throw new InvalidArgumentException('sort direction must be asc or desc');
            }
            $normalized[] = ['field' => $field, 'direction' => $direction];
        }
        return $normalized;
    }

    private function normalizeLimit($requested, $maxRows)
    {
        if ($requested === null || $requested === '') {
            return null;
        }
        $limit = (int)$requested;
        if ($limit <= 0) {
            throw new InvalidArgumentException('query limit must be greater than zero');
        }
        return $maxRows > 0 ? min($limit, $maxRows) : $limit;
    }

    private function normalizeKeys($value)
    {
        $values = is_array($value) ? $value : [$value];
        $result = [];
        $seen = [];
        foreach ($values as $item) {
            $item = trim((string)$item);
            if ($item === '' || isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $result[] = $item;
        }
        return $result;
    }

    private function isList(array $value)
    {
        $index = 0;
        foreach ($value as $key => $_item) {
            if ($key !== $index) {
                return false;
            }
            $index++;
        }
        return true;
    }
}
