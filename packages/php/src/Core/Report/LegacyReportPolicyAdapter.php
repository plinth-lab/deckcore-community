<?php

namespace Plinth\DeckCore\Core\Report;

use InvalidArgumentException;
use Plinth\DeckCore\Core\Report\QueryPolicyCompiler;
use Plinth\DeckCore\Core\Report\ReportBlueprintCompiler;

/**
 * 将现有 Controller 报表数组适配为 Core 编译器契约。
 *
 * legacy content 是动态指标组；具体 N 日字段仍由 ReportEngine 展开，
 * 本适配器只在查询前校验可选维度、指标组与结构化筛选操作。
 */
class LegacyReportPolicyAdapter
{
    const COMMON_METRIC = '__fd_common';

    public function compile(array $config, array $normal, array $params)
    {
        $filters = $this->filters($config);
        $queryPolicy = isset($config['query_policy']) && is_array($config['query_policy'])
            ? $config['query_policy']
            : [];
        if (ReportFilterSchema::isAuthoritative($config) && !array_key_exists('filter_fields', $queryPolicy)) {
            // 页面 schema 是筛选授权来源；显式空数组也必须阻止维度被 Core 编译器自动开放。
            $queryPolicy['filter_fields'] = array_keys($filters);
        }
        $definition = [
            'key' => isset($config['key']) && $config['key'] !== '' ? (string)$config['key'] : 'flowdesk.report',
            'source' => isset($config['table']) ? (string)$config['table'] : '',
            'dimensions' => $this->dimensions($config),
            'filters' => $filters,
            'metrics' => $this->metrics($config),
            'defaults' => [
                'dimensions' => isset($config['default_dimensions']) ? $config['default_dimensions'] : [],
                'metrics' => [$this->requestedMetricGroup($config, [])],
            ],
            'query_policy' => $queryPolicy,
        ];

        $blueprint = (new ReportBlueprintCompiler())->compile($definition);
        $queryPolicy = (new QueryPolicyCompiler())->compile($blueprint, [
            'dimensions' => isset($normal['dimension']) ? $normal['dimension'] : [],
            'metrics' => [$this->requestedMetricGroup($config, $normal)],
            'filters' => $this->requestedFilters($normal, $config, $params),
        ]);

        return [
            'blueprint' => $blueprint,
            'query_policy' => $queryPolicy,
            'execution_normal' => $this->executionNormal($normal, $queryPolicy, $config),
        ];
    }

    private function executionNormal(array $normal, array $queryPolicy, array $config)
    {
        $execution = [
            'dimension' => isset($queryPolicy['dimensions']) ? $queryPolicy['dimensions'] : [],
            'content' => isset($queryPolicy['metrics'][0]) ? (string)$queryPolicy['metrics'][0] : '',
            'page' => isset($normal['page']) ? $normal['page'] : 1,
            'pageSize' => isset($normal['pageSize']) ? $normal['pageSize'] : 50,
        ];
        $compiledFilters = [];
        $filterFields = $this->filters($config);
        foreach (isset($queryPolicy['filters']) && is_array($queryPolicy['filters']) ? $queryPolicy['filters'] : [] as $filter) {
            if (!is_array($filter) || empty($filter['field'])) {
                continue;
            }
            $field = (string)$filter['field'];
            $operator = isset($filter['operator']) ? (string)$filter['operator'] : 'eq';
            if ($this->legacyValueOperator($operator)) {
                $execution[$field] = isset($filter['value']) ? $filter['value'] : null;
                continue;
            }
            $compiledFilters[] = [
                'field' => isset($filterFields[$field]) ? $filterFields[$field] : ReportWhereBuilder::aliasField($field, $config),
                'operator' => $operator,
                'value' => isset($filter['value']) ? $filter['value'] : null,
            ];
        }
        if ($compiledFilters) {
            $execution[ReportWhereBuilder::COMPILED_FILTERS_KEY] = $compiledFilters;
        }

        $controlKeys = array_fill_keys(array_merge(
            isset($config['skip_where']) && is_array($config['skip_where']) ? $config['skip_where'] : [],
            array_keys($this->disabledFilterKeys($config))
        ), true);
        foreach ($controlKeys as $key => $_enabled) {
            if (array_key_exists($key, $normal)) {
                $execution[$key] = $normal[$key];
            }
        }
        return $execution;
    }

    private function legacyValueOperator($operator)
    {
        return in_array((string)$operator, ['eq', 'in', 'between'], true);
    }

    private function dimensions(array $config)
    {
        $dimensions = [];
        foreach (isset($config['dimension_header']) && is_array($config['dimension_header'])
            ? $config['dimension_header']
            : [] as $key => $definition) {
            $select = is_array($definition) && isset($definition['expr']) && $definition['expr'] !== ''
                ? (string)$definition['expr']
                : ReportWhereBuilder::aliasField($key, $config);
            $filter = is_array($definition) && isset($definition['filter']) && $definition['filter'] !== ''
                ? (string)$definition['filter']
                : ReportWhereBuilder::aliasField($key, $config);
            $label = is_array($definition)
                ? (isset($definition['label']) ? (string)$definition['label'] : (string)$key)
                : (string)$definition;
            $dimensions[$key] = [
                'label' => $label,
                'select' => $select,
                'filter' => $filter,
            ];
        }
        return $dimensions;
    }

    private function filters(array $config)
    {
        $filters = [];
        if (!ReportFilterSchema::isAuthoritative($config)) {
            foreach (isset($config['field_aliases']) && is_array($config['field_aliases'])
                ? $config['field_aliases']
                : [] as $key => $_alias) {
                if ($this->validKey($key)) {
                    $filters[$key] = ReportWhereBuilder::aliasField($key, $config);
                }
            }
        }

        foreach ($this->filterSchema($config) as $definition) {
            if (!is_array($definition) || empty($definition['key']) || $this->queryDisabled($definition)) {
                continue;
            }
            $key = (string)$definition['key'];
            if (!$this->validKey($key)) {
                throw new InvalidArgumentException('report filter key "' . $key . '" is invalid');
            }
            $field = !empty($definition['field']) ? (string)$definition['field'] : $key;
            $filters[$key] = ReportWhereBuilder::aliasField($field, $config);
        }

        $policyFilters = isset($config['query_policy']['filter_fields']) && is_array($config['query_policy']['filter_fields'])
            ? $config['query_policy']['filter_fields']
            : [];
        foreach ($policyFilters as $key => $definition) {
            if (is_int($key)) {
                $key = (string)$definition;
                $definition = [];
            }
            $key = (string)$key;
            if (!$this->validKey($key)) {
                throw new InvalidArgumentException('report filter key "' . $key . '" is invalid');
            }
            $definition = is_array($definition) ? $definition : [];
            $field = isset($definition['field']) && $definition['field'] !== ''
                ? (string)$definition['field']
                : (isset($filters[$key]) ? $filters[$key] : ReportWhereBuilder::aliasField($key, $config));
            $filters[$key] = $field;
        }
        return $filters;
    }

    private function metrics(array $config)
    {
        $metrics = [];
        foreach (isset($config['content']) && is_array($config['content']) ? $config['content'] : [] as $key => $label) {
            $metrics[$key] = [
                'label' => (string)$label,
                'field' => (string)$key,
            ];
        }
        if (empty($metrics)) {
            $metrics[self::COMMON_METRIC] = [
                'label' => '公共指标',
                'field' => self::COMMON_METRIC,
            ];
        }
        return $metrics;
    }

    private function requestedMetricGroup(array $config, array $normal)
    {
        if (isset($normal['content']) && $normal['content'] !== '') {
            return (string)$normal['content'];
        }
        if (isset($config['default_content']) && $config['default_content'] !== '') {
            return (string)$config['default_content'];
        }
        return self::COMMON_METRIC;
    }

    private function requestedFilters(array $normal, array $config, array $params)
    {
        $structured = $this->structuredFilters($params, $config);
        $implicit = $this->implicitFilters($normal, $config);
        if ($structured === null) {
            return $implicit;
        }

        $seen = [];
        foreach ($structured as $filter) {
            $seen[$filter['field']] = true;
        }
        foreach ($implicit as $filter) {
            if (!isset($seen[$filter['field']])) {
                $structured[] = $filter;
            }
        }
        return $structured;
    }

    private function implicitFilters(array $normal, array $config)
    {
        $disabled = $this->disabledFilterKeys($config);
        $filterSchema = isset($config['filter_schema']) && is_array($config['filter_schema'])
            ? $config['filter_schema']
            : [];
        $dateFilterKey = isset($config['date_filter_key']) && trim((string)$config['date_filter_key']) !== ''
            ? trim((string)$config['date_filter_key'])
            : '_recdate';
        $filters = [];
        foreach ($normal as $key => $value) {
            if (in_array($key, ['dimension', 'content', 'page', 'pageSize'], true) || isset($disabled[$key])) {
                continue;
            }
            $isRange = $key === $dateFilterKey
                || $key === '_recdate'
                || ReportFilterSchema::isRange($key, $filterSchema);
            $operator = $isRange ? 'between' : (is_array($value) ? 'in' : 'eq');
            $filters[] = [
                'field' => (string)$key,
                'operator' => $operator,
                'value' => $value,
            ];
        }
        return $filters;
    }

    private function structuredFilters(array $params, array $config)
    {
        if (!array_key_exists('__fd_filters', $params) || $params['__fd_filters'] === '') {
            return null;
        }
        $filters = $params['__fd_filters'];
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
        }
        if (!is_array($filters)) {
            throw new InvalidArgumentException('structured report filters must be a valid JSON array');
        }

        $disabled = $this->disabledFilterKeys($config);
        $result = [];
        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                throw new InvalidArgumentException('structured report filter must be an array');
            }
            $key = trim(isset($filter['key']) ? (string)$filter['key'] : '');
            if ($key === '' || isset($disabled[$key])) {
                continue;
            }
            $value = array_key_exists('values', $filter)
                ? $filter['values']
                : (array_key_exists('value', $filter) ? $filter['value'] : null);
            $result[] = [
                'field' => $key,
                'operator' => $this->normalizeOperator(isset($filter['operator']) ? $filter['operator'] : 'eq'),
                'value' => $value,
            ];
        }
        return $result;
    }

    private function normalizeOperator($operator)
    {
        $operator = strtolower(trim((string)$operator));
        $map = [
            '=' => 'eq',
            'exact' => 'eq',
            '!=' => 'neq',
            '<>' => 'neq',
            'notin' => 'not_in',
            'like' => 'contains',
            'likeor' => 'contains',
            'notlike' => 'not_contains',
            'notlikeor' => 'not_contains',
            '>' => 'gt',
            '>=' => 'gte',
            '<' => 'lt',
            '<=' => 'lte',
            'datebetween' => 'between',
            'null' => 'is_null',
            'notnull' => 'not_null',
        ];
        return isset($map[$operator]) ? $map[$operator] : $operator;
    }

    private function filterSchema(array $config)
    {
        return isset($config['filter_schema']) && is_array($config['filter_schema'])
            ? $config['filter_schema']
            : [];
    }

    private function disabledFilterKeys(array $config)
    {
        $disabled = [];
        foreach ($this->filterSchema($config) as $definition) {
            if (is_array($definition) && isset($definition['key']) && $this->queryDisabled($definition)) {
                $disabled[(string)$definition['key']] = true;
            }
        }
        return $disabled;
    }

    private function queryDisabled(array $definition)
    {
        return array_key_exists('query', $definition) && $definition['query'] === false;
    }

    private function validKey($key)
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$key) === 1;
    }
}
