<?php

namespace Plinth\DeckCore\Core\Search;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 把 DeckCore 搜索 schema 和请求值归一化为框架无关的条件列表。
 */
class SearchConditionBuilder
{
    /**
     * 搜索字段定义，key => definition。
     *
     * @var array
     */
    private $definitions;

    /**
     * @param array $definitions 页面 filters/search schema。
     */
    public function __construct(array $definitions)
    {
        $this->definitions = [];
        foreach ($definitions as $key => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $fieldKey = is_string($key) ? $key : DataValue::string($definition, 'key');
            if ($fieldKey === '') {
                continue;
            }
            $definition['key'] = $fieldKey;
            $this->definitions[$fieldKey] = $definition;
        }
    }

    /**
     * 使用页面 schema 创建 Builder。
     *
     * @param array $definitions 页面 filters/search schema。
     * @return self
     */
    public static function fromSchema(array $definitions)
    {
        return new self($definitions);
    }

    /**
     * 构建搜索条件。
     *
     * 为兼容旧调用，参数为数组时返回数组；参数为 SearchRequestValues 时返回 SearchConditionSet。
     *
     * @param array|SearchRequestValues $params 请求参数。
     * @return array|SearchConditionSet
     */
    public function build($params)
    {
        $returnSet = $params instanceof SearchRequestValues;
        $params = $returnSet ? $params->toArray() : (is_array($params) ? $params : []);

        $conditions = $this->buildConditions($params);
        return $returnSet ? new SearchConditionSet($conditions) : $conditions;
    }

    /**
     * 构建标准条件数组。
     *
     * @param array $params 请求参数。
     * @return array
     */
    private function buildConditions(array $params)
    {
        $structured = $this->structuredConditions($params);
        if (!empty($structured)) {
            return $structured;
        }

        $conditions = [];
        foreach ($this->definitions as $key => $definition) {
            $condition = $this->requestCondition($key, $definition, $params);
            if (!empty($condition)) {
                $conditions[] = $condition;
            }
        }
        return $conditions;
    }

    /**
     * 解析前端发送的结构化条件。
     *
     * @param array $params 请求参数。
     * @return array
     */
    private function structuredConditions(array $params)
    {
        if (!isset($params['__fd_filters']) || $params['__fd_filters'] === '') {
            return [];
        }
        $filters = $params['__fd_filters'];
        if (is_string($filters)) {
            $decoded = json_decode($filters, true);
            $filters = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($filters)) {
            return [];
        }

        $conditions = [];
        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $key = DataValue::string($filter, 'key');
            if (!isset($this->definitions[$key])) {
                continue;
            }
            $definition = $this->definitions[$key];
            $field = $this->fieldName($key, $definition);
            if ($field === '') {
                continue;
            }
            $operator = $this->normalizeOperator(DataValue::string($filter, 'operator', '='), $definition);
            $operator = $this->rangeOperator($operator, $definition);
            if (!empty($filter['negated']) && !$this->operatorAlreadyNegated($operator)) {
                $operator = $this->negateOperator($operator);
            }
            $value = $this->conditionValue($operator, $filter);
            if ($this->isLikeOperator($operator)) {
                $value = $this->structuredLikeValue($operator, $value, $filter);
            }
            $this->assertValueLimit($key, $operator, $value, $definition);
            if (!$this->hasConditionValue($operator, $value)) {
                continue;
            }
            $conditions[] = $this->condition($key, $field, $operator, $value, $definition);
        }

        return $conditions;
    }

    /**
     * 从 DeckCore 同名请求字段生成非结构化条件。
     *
     * @param string $key 搜索字段 key。
     * @param array $definition 字段定义。
     * @param array $params 请求参数。
     * @return array
     */
    private function requestCondition($key, array $definition, array $params)
    {
        $field = $this->fieldName($key, $definition);
        if ($field === '') {
            return [];
        }

        if ($this->isRangeDefinition($definition)) {
            $operator = $this->rangeOperator($this->definitionOperator($definition), $definition);
            if (!in_array($operator, ['between', 'notBetween', 'dateBetween', 'dateNotBetween'], true)) {
                $operator = 'between';
            }
            $values = $this->rangeValues($key, $params);
            if (!$this->hasConditionValue($operator, $values)) {
                return [];
            }
            return $this->condition($key, $field, $operator, $values, $definition);
        }

        if (!array_key_exists($key, $params) || $this->isEmptyValue($params[$key])) {
            return [];
        }

        $values = $this->splitValues($params[$key], $definition);
        if (empty($values)) {
            return [];
        }

        $negated = false;
        $prefix = $this->negationPrefix($definition);
        if ($prefix !== '' && isset($values[0]) && strpos((string)$values[0], $prefix) === 0) {
            $negated = true;
            $values[0] = trim(substr((string)$values[0], strlen($prefix)));
            $values = array_values(array_filter($values, [$this, 'notEmptyString']));
        }

        $operator = $this->definitionOperator($definition);
        if ($operator === 'like') {
            $patterns = [];
            foreach ($values as $value) {
                $patterns[] = $this->likePattern($value, $definition);
            }
            $this->assertValueLimit($key, count($patterns) > 1 ? 'likeOr' : 'like', $patterns, $definition);
            if (count($patterns) > 1) {
                return $this->condition($key, $field, $negated ? 'notLikeOr' : 'likeOr', $patterns, $definition);
            }
            return $this->condition($key, $field, $negated ? 'notLike' : 'like', $patterns[0], $definition);
        }

        if ($operator === 'notLike') {
            $patterns = [];
            foreach ($values as $value) {
                $patterns[] = $this->likePattern($value, $definition);
            }
            $this->assertValueLimit($key, count($patterns) > 1 ? 'notLikeOr' : 'notLike', $patterns, $definition);
            if (count($patterns) > 1) {
                return $this->condition($key, $field, 'notLikeOr', $patterns, $definition);
            }
            return $this->condition($key, $field, 'notLike', $patterns[0], $definition);
        }

        if (count($values) > 1 || $this->isMultiSelectDefinition($definition)) {
            $this->assertValueLimit($key, $negated ? 'notIn' : 'in', $values, $definition);
            return $this->condition($key, $field, $negated ? 'notIn' : 'in', $values, $definition);
        }

        return $this->condition($key, $field, $negated ? '<>' : $operator, $values[0], $definition);
    }

    /**
     * 创建标准条件。
     *
     * @param string $key 搜索 key。
     * @param string $field 查询字段。
     * @param string $operator 操作符。
     * @param mixed $value 条件值。
     * @param array $definition 字段定义。
     * @return array
     */
    private function condition($key, $field, $operator, $value, array $definition)
    {
        if (in_array($operator, ['dateBetween', 'dateNotBetween'], true)) {
            $value = $this->dateRangeBounds($value);
        }
        $condition = [
            'key' => $key,
            'field' => $field,
            'op' => $this->publicOperator($operator),
            'operator' => $operator,
            'value' => $value,
            'type' => DataValue::string($definition, 'type'),
        ];
        if ($this->isLikeOperator($operator)) {
            $condition['likeMode'] = $this->likeModeFromDefinition($definition);
        }
        return $condition;
    }

    /**
     * 获取真实查询字段名。
     *
     * @param string $key 搜索字段 key。
     * @param array $definition 字段定义。
     * @return string
     */
    private function fieldName($key, array $definition)
    {
        $field = DataValue::string($definition, 'field', $key);
        if (strpos($field, '.') !== false) {
            $parts = explode('.', $field);
            foreach ($parts as $part) {
                if (DataValue::safeIdentifier($part) === '') {
                    return '';
                }
            }
            return implode('.', $parts);
        }
        return DataValue::safeIdentifier($field);
    }

    private function conditionValue($operator, array $filter)
    {
        if (in_array($operator, ['in', 'notIn', 'between', 'notBetween', 'dateBetween', 'dateNotBetween', 'likeOr', 'notLikeOr'], true)) {
            if (isset($filter['values']) && is_array($filter['values'])) {
                return $this->cleanValues($filter['values']);
            }
            if (isset($filter['value']) && is_array($filter['value'])) {
                return $this->cleanValues($filter['value']);
            }
            return [];
        }

        if (in_array($operator, ['null', 'notNull'], true)) {
            return null;
        }

        return array_key_exists('value', $filter) ? $filter['value'] : null;
    }

    private function hasConditionValue($operator, $value)
    {
        if (in_array($operator, ['null', 'notNull'], true)) {
            return true;
        }
        if (in_array($operator, ['between', 'notBetween', 'dateBetween', 'dateNotBetween'], true)) {
            return is_array($value) && count($value) >= 2 && ($value[0] !== '' || $value[1] !== '');
        }
        if (is_array($value)) {
            return !empty($value);
        }
        return !$this->isEmptyValue($value);
    }

    private function definitionOperator(array $definition)
    {
        $operator = DataValue::string($definition, 'operator');
        if ($operator !== '') {
            return $this->normalizeOperator($operator, $definition);
        }

        if (isset($definition['match']) && is_array($definition['match'])) {
            $match = DataValue::string($definition['match'], 'operator', 'exact');
            return $this->normalizeOperator($match === 'exact' ? '=' : $match, $definition);
        }

        if ($this->isMultiSelectDefinition($definition)) {
            return 'in';
        }

        return '=';
    }

    /** 日期范围使用结束日次日作为排他上界，避免漏掉结束日期当天的时间戳。 */
    private function rangeOperator($operator, array $definition)
    {
        if (DataValue::string($definition, 'type') !== 'dateRange') {
            return $operator;
        }
        if ($operator === '<>' || $operator === 'notBetween') {
            return 'dateNotBetween';
        }
        return $operator === '=' || $operator === 'between' ? 'dateBetween' : $operator;
    }

    private function dateRangeBounds($value)
    {
        $values = array_values((array)$value);
        $start = isset($values[0]) ? trim((string)$values[0]) : '';
        $end = isset($values[1]) ? trim((string)$values[1]) : '';
        $startBound = $this->resolveGranularityBound($start, false);
        $endBound = $this->resolveGranularityBound($end, true);
        if ($startBound === null || $endBound === null) {
            throw new \InvalidArgumentException('日期范围必须使用 YYYY-MM-DD、YYYY-Www 或 YYYY-MM 格式');
        }
        return [$startBound, $endBound];
    }

    /**
     * Resolve a calendar day (`YYYY-MM-DD`), ISO week (`YYYY-Www`), or month (`YYYY-MM`)
     * into an inclusive start date or an exclusive next-boundary date (`YYYY-MM-DD`).
     *
     * @param string $value
     * @param bool $exclusiveEnd
     * @return string|null
     */
    private function resolveGranularityBound($value, $exclusiveEnd)
    {
        if ($this->validCalendarDate($value)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            return $exclusiveEnd ? $date->modify('+1 day')->format('Y-m-d') : $value;
        }
        if (preg_match('/^(\d{4})-W(\d{1,2})$/', (string)$value, $matches)) {
            $year = (int)$matches[1];
            $week = (int)$matches[2];
            if ($week < 1 || $week > 53) {
                return null;
            }
            $monday = (new \DateTimeImmutable('2000-01-01'))->setISODate($year, $week, 1);
            if ((int)$monday->format('o') !== $year || (int)$monday->format('W') !== $week) {
                return null;
            }
            return $exclusiveEnd ? $monday->modify('+7 days')->format('Y-m-d') : $monday->format('Y-m-d');
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', (string)$value, $matches)) {
            $year = (int)$matches[1];
            $month = (int)$matches[2];
            if ($month < 1 || $month > 12) {
                return null;
            }
            $first = \DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $year, $month));
            return $exclusiveEnd ? $first->modify('+1 month')->format('Y-m-d') : $first->format('Y-m-d');
        }
        return null;
    }

    private function validCalendarDate($value)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$value, $matches)) {
            return false;
        }
        return checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]);
    }

    private function normalizeOperator($operator, array $definition = [])
    {
        $normalized = strtolower(trim((string)$operator));
        $map = [
            'eq' => '=',
            'exact' => '=',
            'neq' => '<>',
            'ne' => '<>',
            '!=' => '<>',
            'notin' => 'notIn',
            'not in' => 'notIn',
            'not_like' => 'notLike',
            'not like' => 'notLike',
            'likeor' => 'likeOr',
            'like or' => 'likeOr',
            'notlikeor' => 'notLikeOr',
            'not like or' => 'notLikeOr',
            'notbetween' => 'notBetween',
            'not between' => 'notBetween',
            'datebetween' => 'dateBetween',
            'date between' => 'dateBetween',
            'datenotbetween' => 'dateNotBetween',
            'date not between' => 'dateNotBetween',
            'isnull' => 'null',
            'is null' => 'null',
            'notnull' => 'notNull',
            'not null' => 'notNull',
            'is not null' => 'notNull',
            'gt' => '>',
            'egt' => '>=',
            'gte' => '>=',
            'lt' => '<',
            'elt' => '<=',
            'lte' => '<=',
            'select' => $this->isMultiSelectDefinition($definition) ? 'in' : '=',
            'multiple' => 'in',
            'multiselect' => 'in',
            'contains' => 'like',
            'notcontains' => 'notLike',
            'not contains' => 'notLike',
            'startswith' => 'like',
            'starts_with' => 'like',
            'starts with' => 'like',
            'endswith' => 'like',
            'ends_with' => 'like',
            'ends with' => 'like',
        ];
        if (isset($map[$normalized])) {
            return $map[$normalized];
        }
        if (in_array($normalized, ['=', '<>', '>', '>=', '<', '<=', 'like', 'in', 'between', 'null'], true)) {
            return $normalized;
        }
        if (in_array($operator, ['notIn', 'notLike', 'likeOr', 'notLikeOr', 'notBetween', 'notNull', 'dateBetween', 'dateNotBetween'], true)) {
            return $operator;
        }
        return '=';
    }

    private function publicOperator($operator)
    {
        $map = [
            '<>' => 'not_equal',
            'notIn' => 'not_in',
            'notLike' => 'not_like',
            'likeOr' => 'like_or',
            'notLikeOr' => 'not_like_or',
            'notBetween' => 'not_between',
            'dateBetween' => 'date_between',
            'dateNotBetween' => 'date_not_between',
            'notNull' => 'not_null',
        ];
        return isset($map[$operator]) ? $map[$operator] : $operator;
    }

    private function isRangeDefinition(array $definition)
    {
        $type = DataValue::string($definition, 'type');
        return in_array($type, ['numberRange', 'dateRange', 'dateTimeRange', 'sliderRange'], true);
    }

    private function rangeValues($key, array $params)
    {
        $values = isset($params[$key]) && is_array($params[$key]) ? $params[$key] : [];
        return array_slice(array_pad($this->cleanValues($values, true), 2, ''), 0, 2);
    }

    private function splitValues($value, array $definition)
    {
        if (is_array($value)) {
            return $this->cleanValues($value);
        }
        $text = trim((string)$value);
        if ($text === '') {
            return [];
        }

        $multi = isset($definition['multi']) && is_array($definition['multi']) ? $definition['multi'] : [];
        if (empty($multi['enabled'])) {
            return [$text];
        }

        $separators = isset($multi['separators']) && is_array($multi['separators']) ? $multi['separators'] : [',', '|', "\n", "\t"];
        $patternParts = [];
        foreach ($separators as $separator) {
            $separator = (string)$separator;
            if ($separator !== '') {
                $patternParts[] = preg_quote($separator, '/');
            }
        }
        $pattern = '/(' . (!empty($patternParts) ? implode('|', $patternParts) : '[,\|\n\t]') . ')/';
        return $this->cleanValues(preg_split($pattern, $text));
    }

    /**
     * 校验多值搜索的数量边界，避免文本框误提交超大 IN/LIKE 条件。
     *
     * @param string $key 搜索字段 key。
     * @param string $operator 操作符。
     * @param mixed $value 条件值。
     * @param array $definition 字段定义。
     * @return void
     */
    private function assertValueLimit($key, $operator, $value, array $definition)
    {
        $count = is_array($value) ? count($value) : 1;
        if ($count <= 1) {
            return;
        }

        $limit = $this->valueLimit($operator, $definition);
        if ($limit > 0 && $count > $limit) {
            throw new \InvalidArgumentException('DeckCore search field "' . $key . '" accepts at most ' . $limit . ' values.');
        }
    }

    /**
     * 获取当前操作符的多值数量限制。
     *
     * @param string $operator 操作符。
     * @param array $definition 字段定义。
     * @return int 0 表示不限制。
     */
    private function valueLimit($operator, array $definition)
    {
        $limits = isset($definition['limits']) && is_array($definition['limits']) ? $definition['limits'] : [];
        if ($this->isLikeOperator($operator)) {
            $limit = isset($limits['maxLikeValues']) ? (int)$limits['maxLikeValues'] : 20;
            return max(0, $limit);
        }
        if (in_array($operator, ['in', 'notIn'], true)) {
            $limit = isset($limits['maxInValues']) ? (int)$limits['maxInValues'] : (isset($limits['maxValues']) ? (int)$limits['maxValues'] : 500);
            return max(0, $limit);
        }
        return isset($limits['maxValues']) ? max(0, (int)$limits['maxValues']) : 0;
    }

    private function cleanValues(array $values, $keepEmpty = false)
    {
        $clean = [];
        foreach ($values as $value) {
            $value = is_scalar($value) ? trim((string)$value) : '';
            if ($value === '' && !$keepEmpty) {
                continue;
            }
            $clean[] = $value;
        }
        return $clean;
    }

    private function negationPrefix(array $definition)
    {
        if (!isset($definition['multi']) || !is_array($definition['multi'])) {
            return '!';
        }
        return DataValue::string($definition['multi'], 'negationPrefix', '!');
    }

    private function likePattern($value, array $definition)
    {
        return $this->likePatternForMode($value, $this->likeModeFromDefinition($definition));
    }

    private function structuredLikeValue($operator, $value, array $filter)
    {
        if (in_array($operator, ['likeOr', 'notLikeOr'], true)) {
            $values = [];
            foreach ($this->cleanValues(is_array($value) ? $value : [$value]) as $item) {
                $values[] = $this->likePatternForMode($item, DataValue::string($filter, 'likeMode', $this->likeModeFromOperator(DataValue::string($filter, 'operator'))));
            }
            return $values;
        }

        $value = is_scalar($value) ? (string)$value : '';
        $rawOperator = DataValue::string($filter, 'operator');
        if (in_array(strtolower($rawOperator), ['like', 'notlike', 'not like'], true) && strpos($value, '%') !== false) {
            return $value;
        }
        return $this->likePatternForMode($value, DataValue::string($filter, 'likeMode', $this->likeModeFromOperator($rawOperator)));
    }

    private function likeModeFromDefinition(array $definition)
    {
        $mode = 'contains';
        if (isset($definition['match']) && is_array($definition['match'])) {
            $mode = DataValue::string($definition['match'], 'likeMode');
            $operator = DataValue::string($definition['match'], 'operator');
            if ($operator !== '' && $mode === '') {
                $mode = $this->likeModeFromOperator($operator);
            }
        }
        $operator = DataValue::string($definition, 'operator');
        if ($operator !== '' && ($mode === '' || $mode === 'contains')) {
            $mode = $this->likeModeFromOperator($operator);
        }
        return $mode === '' ? 'contains' : $mode;
    }

    private function likeModeFromOperator($operator)
    {
        $operator = strtolower(trim((string)$operator));
        if (in_array($operator, ['startswith', 'starts_with', 'starts with'], true)) {
            return 'prefix';
        }
        if (in_array($operator, ['endswith', 'ends_with', 'ends with'], true)) {
            return 'suffix';
        }
        if ($operator === 'manual') {
            return 'manual';
        }
        return 'contains';
    }

    private function likePatternForMode($value, $mode)
    {
        if ($mode === 'prefix') {
            return $value . '%';
        }
        if ($mode === 'suffix') {
            return '%' . $value;
        }
        if ($mode === 'manual') {
            return $value;
        }
        return '%' . $value . '%';
    }

    private function isLikeOperator($operator)
    {
        return in_array($operator, ['like', 'notLike', 'likeOr', 'notLikeOr'], true);
    }

    private function isMultiSelectDefinition(array $definition)
    {
        $type = DataValue::string($definition, 'type');
        return in_array($type, ['multiSelect', 'treeSelect'], true)
            || !empty($definition['multiple']);
    }

    private function negateOperator($operator)
    {
        $map = [
            '=' => '<>',
            '<>' => '=',
            'in' => 'notIn',
            'notIn' => 'in',
            'like' => 'notLike',
            'notLike' => 'like',
            'likeOr' => 'notLikeOr',
            'notLikeOr' => 'likeOr',
            'between' => 'notBetween',
            'notBetween' => 'between',
            'dateBetween' => 'dateNotBetween',
            'dateNotBetween' => 'dateBetween',
            'null' => 'notNull',
            'notNull' => 'null',
        ];
        return isset($map[$operator]) ? $map[$operator] : '<>';
    }

    private function operatorAlreadyNegated($operator)
    {
        return in_array($operator, ['<>', 'notIn', 'notLike', 'notLikeOr', 'notBetween', 'dateNotBetween', 'notNull'], true);
    }

    private function isEmptyValue($value)
    {
        return $value === null || $value === '' || (is_array($value) && count($value) === 0);
    }

    private function notEmptyString($value)
    {
        return trim((string)$value) !== '';
    }
}
