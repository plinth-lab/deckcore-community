<?php

namespace Plinth\DeckCore\Core\Report;

use InvalidArgumentException;

/** Validates the portable report blueprint and projects it into runtime configuration. */
class ReportBlueprintCompiler
{
    public function compile(array $definition)
    {
        $key = trim(isset($definition['key']) ? (string)$definition['key'] : '');
        $source = trim(isset($definition['source']) ? (string)$definition['source'] : '');
        if ($key === '') {
            throw new InvalidArgumentException('report key is required');
        }
        if ($source === '') {
            throw new InvalidArgumentException('report source is required for "' . $key . '"');
        }

        $dimensions = $this->compileDimensions(isset($definition['dimensions']) ? $definition['dimensions'] : []);
        $filters = $this->compileFilters(
            isset($definition['filters']) ? $definition['filters'] : [],
            $dimensions
        );
        $metrics = $this->compileMetrics(isset($definition['metrics']) ? $definition['metrics'] : []);
        $this->validateMetricDependencies($metrics);

        $defaults = isset($definition['defaults']) && is_array($definition['defaults'])
            ? $definition['defaults']
            : [];
        $defaults = [
            'dimensions' => $this->normalizeKeys(isset($defaults['dimensions']) ? $defaults['dimensions'] : []),
            'metrics' => $this->normalizeKeys(isset($defaults['metrics']) ? $defaults['metrics'] : []),
        ];
        $this->validateKnownKeys($defaults['dimensions'], $dimensions, 'default dimension');
        $this->validateKnownKeys($defaults['metrics'], $metrics, 'default metric');

        $policy = $this->compilePolicy(
            isset($definition['query_policy']) && is_array($definition['query_policy'])
                ? $definition['query_policy']
                : [],
            $dimensions,
            $metrics,
            $filters,
            $defaults
        );

        return [
            'key' => $key,
            'source' => $source,
            'dimensions' => $dimensions,
            'filters' => $filters,
            'metrics' => $metrics,
            'defaults' => $defaults,
            'query_policy' => $policy,
        ];
    }

    private function compileFilters($definitions, array $dimensions)
    {
        if (!is_array($definitions)) {
            throw new InvalidArgumentException('report filters must be an array');
        }

        $compiled = [];
        foreach ($dimensions as $key => $dimension) {
            $compiled[$key] = [
                'key' => $key,
                'field' => $dimension['filter'],
                'operators' => $this->supportedFilterOperators(),
            ];
        }
        foreach ($definitions as $key => $definition) {
            $key = $this->assertKey($key, 'filter');
            if (is_string($definition)) {
                $field = trim($definition);
                $operators = $this->supportedFilterOperators();
            } elseif (is_array($definition)) {
                $field = trim(isset($definition['field']) ? (string)$definition['field'] : '');
                $operators = array_key_exists('operators', $definition)
                    ? array_map('strtolower', $this->normalizeKeys($definition['operators']))
                    : $this->supportedFilterOperators();
            } else {
                throw new InvalidArgumentException('filter "' . $key . '" must be a field string or configuration array');
            }
            if ($field === '') {
                throw new InvalidArgumentException('filter "' . $key . '" field is required');
            }
            if (!$operators) {
                throw new InvalidArgumentException('filter "' . $key . '" must allow at least one operator');
            }
            foreach ($operators as $operator) {
                if (!in_array($operator, $this->supportedFilterOperators(), true)) {
                    throw new InvalidArgumentException('filter "' . $key . '" uses unsupported operator "' . $operator . '"');
                }
            }
            $compiled[$key] = [
                'key' => $key,
                'field' => $field,
                'operators' => $operators,
            ];
        }
        return $compiled;
    }

    private function compileDimensions($definitions)
    {
        if (!is_array($definitions) || !$definitions) {
            throw new InvalidArgumentException('report dimensions must not be empty');
        }

        $compiled = [];
        foreach ($definitions as $key => $definition) {
            $key = $this->assertKey($key, 'dimension');
            if (is_string($definition)) {
                $select = trim($definition);
                $label = $key;
                $filter = $select;
            } elseif (is_array($definition)) {
                $select = trim(isset($definition['select']) ? (string)$definition['select'] : '');
                $label = isset($definition['label']) && $definition['label'] !== ''
                    ? (string)$definition['label']
                    : $key;
                $filter = trim(isset($definition['filter']) ? (string)$definition['filter'] : $select);
            } else {
                throw new InvalidArgumentException('dimension "' . $key . '" must be a field string or configuration array');
            }
            if ($select === '') {
                throw new InvalidArgumentException('dimension "' . $key . '" select field is required');
            }
            if ($filter === '') {
                throw new InvalidArgumentException('dimension "' . $key . '" filter field is required');
            }
            $compiled[$key] = [
                'key' => $key,
                'label' => $label,
                'select' => $select,
                'filter' => $filter,
            ];
        }
        return $compiled;
    }

    private function compileMetrics($definitions)
    {
        if (!is_array($definitions) || !$definitions) {
            throw new InvalidArgumentException('report metrics must not be empty');
        }

        $compiled = [];
        foreach ($definitions as $key => $definition) {
            $key = $this->assertKey($key, 'metric');
            if (is_string($definition)) {
                $definition = ['field' => $definition];
            }
            if (!is_array($definition)) {
                throw new InvalidArgumentException('metric "' . $key . '" must be a field string or configuration array');
            }

            $field = trim(isset($definition['field']) ? (string)$definition['field'] : '');
            $expression = trim(isset($definition['expression']) ? (string)$definition['expression'] : '');
            if (($field === '') === ($expression === '')) {
                throw new InvalidArgumentException('metric "' . $key . '" must define exactly one field or expression');
            }
            $label = isset($definition['label']) && $definition['label'] !== ''
                ? (string)$definition['label']
                : $key;
            $format = isset($definition['format']) && $definition['format'] !== ''
                ? (string)$definition['format']
                : 'number';

            if ($field !== '') {
                $aggregate = strtolower(trim(isset($definition['aggregate']) ? (string)$definition['aggregate'] : 'sum'));
                if (!in_array($aggregate, ['sum', 'avg', 'min', 'max', 'count'], true)) {
                    throw new InvalidArgumentException('metric "' . $key . '" uses unsupported aggregate "' . $aggregate . '"');
                }
                $compiled[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'kind' => 'aggregate',
                    'field' => $field,
                    'aggregate' => $aggregate,
                    'expression' => null,
                    'dependencies' => [],
                    'format' => $format,
                ];
                continue;
            }

            $dependencies = ReportMath::references($expression);
            if (array_key_exists('dependencies', $definition)) {
                $dependencies = $this->normalizeKeys(array_merge(
                    $dependencies,
                    $this->normalizeKeys($definition['dependencies'])
                ));
            }
            $compiled[$key] = [
                'key' => $key,
                'label' => $label,
                'kind' => 'formula',
                'field' => null,
                'aggregate' => null,
                'expression' => $expression,
                'dependencies' => $dependencies,
                'format' => $format,
            ];
        }
        return $compiled;
    }

    private function validateMetricDependencies(array $metrics)
    {
        foreach ($metrics as $metric) {
            foreach ($metric['dependencies'] as $dependency) {
                if (!isset($metrics[$dependency])) {
                    throw new InvalidArgumentException(
                        'metric "' . $metric['key'] . '" has unknown metric dependency "' . $dependency . '"'
                    );
                }
            }
        }

        $states = [];
        foreach (array_keys($metrics) as $key) {
            $this->visitMetric($key, $metrics, $states, []);
        }
    }

    private function visitMetric($key, array $metrics, array &$states, array $path)
    {
        if (isset($states[$key]) && $states[$key] === 2) {
            return;
        }
        if (isset($states[$key]) && $states[$key] === 1) {
            $path[] = $key;
            throw new InvalidArgumentException('cyclic metric dependency: ' . implode(' -> ', $path));
        }
        $states[$key] = 1;
        $path[] = $key;
        foreach ($metrics[$key]['dependencies'] as $dependency) {
            $this->visitMetric($dependency, $metrics, $states, $path);
        }
        $states[$key] = 2;
    }

    private function compilePolicy(array $policy, array $dimensions, array $metrics, array $availableFilters, array $defaults)
    {
        $allowedDimensions = array_key_exists('allowed_dimensions', $policy)
            ? $this->normalizeKeys($policy['allowed_dimensions'])
            : array_keys($dimensions);
        $allowedMetrics = array_key_exists('allowed_metrics', $policy)
            ? $this->normalizeKeys($policy['allowed_metrics'])
            : array_keys($metrics);
        $sortFields = array_key_exists('sort_fields', $policy)
            ? $this->normalizeKeys($policy['sort_fields'])
            : array_merge(array_keys($dimensions), array_keys($metrics));

        $this->validateKnownKeys($allowedDimensions, $dimensions, 'query policy references unknown dimension');
        $this->validateKnownKeys($allowedMetrics, $metrics, 'query policy references unknown metric');
        $this->validateKnownUnionKeys($sortFields, $dimensions, $metrics, 'query policy references unknown sort field');

        $filterDefinitions = isset($policy['filter_fields']) ? $policy['filter_fields'] : $availableFilters;
        if (!is_array($filterDefinitions)) {
            throw new InvalidArgumentException('query policy filter_fields must be an array');
        }
        $filters = [];
        foreach ($filterDefinitions as $field => $config) {
            if (is_int($field)) {
                $field = (string)$config;
                $config = [];
            }
            $field = trim((string)$field);
            if (!isset($availableFilters[$field])) {
                throw new InvalidArgumentException('query policy references unknown filter field "' . $field . '"');
            }
            if (!is_array($config)) {
                throw new InvalidArgumentException('query policy filter "' . $field . '" must be an array');
            }
            $operators = array_key_exists('operators', $config)
                ? array_map('strtolower', $this->normalizeKeys($config['operators']))
                : $availableFilters[$field]['operators'];
            if (!$operators) {
                throw new InvalidArgumentException('query policy filter "' . $field . '" must allow at least one operator');
            }
            foreach ($operators as $operator) {
                if (!in_array($operator, $availableFilters[$field]['operators'], true)) {
                    throw new InvalidArgumentException(
                        'query policy filter "' . $field . '" cannot enable unsupported operator "' . $operator . '"'
                    );
                }
            }
            $filters[$field] = [
                'field' => $field,
                'source' => $availableFilters[$field]['field'],
                'operators' => $operators,
            ];
        }

        foreach ($defaults['dimensions'] as $field) {
            if (!in_array($field, $allowedDimensions, true)) {
                throw new InvalidArgumentException('default dimension "' . $field . '" is not allowed by query policy');
            }
        }
        foreach ($defaults['metrics'] as $field) {
            if (!in_array($field, $allowedMetrics, true)) {
                throw new InvalidArgumentException('default metric "' . $field . '" is not allowed by query policy');
            }
        }

        $maxDimensions = isset($policy['max_dimensions']) ? (int)$policy['max_dimensions'] : 0;
        $maxRows = isset($policy['max_rows']) ? (int)$policy['max_rows'] : 0;
        if ($maxDimensions < 0 || $maxRows < 0) {
            throw new InvalidArgumentException('query policy limits must not be negative');
        }

        return [
            'allowed_dimensions' => $allowedDimensions,
            'allowed_metrics' => $allowedMetrics,
            'filter_fields' => $filters,
            'sort_fields' => $sortFields,
            'max_dimensions' => $maxDimensions,
            'max_rows' => $maxRows,
        ];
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

    private function validateKnownKeys(array $keys, array $known, $description)
    {
        foreach ($keys as $key) {
            if (!isset($known[$key])) {
                throw new InvalidArgumentException($description . ' "' . $key . '"');
            }
        }
    }

    private function validateKnownUnionKeys(array $keys, array $first, array $second, $description)
    {
        foreach ($keys as $key) {
            if (!isset($first[$key]) && !isset($second[$key])) {
                throw new InvalidArgumentException($description . ' "' . $key . '"');
            }
        }
    }

    private function assertKey($key, $type)
    {
        $key = trim((string)$key);
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            throw new InvalidArgumentException($type . ' key "' . $key . '" is invalid');
        }
        return $key;
    }

    private function supportedFilterOperators()
    {
        return [
            'eq',
            'neq',
            'in',
            'not_in',
            'contains',
            'not_contains',
            'gt',
            'gte',
            'lt',
            'lte',
            'between',
            'is_null',
            'not_null',
        ];
    }
}
