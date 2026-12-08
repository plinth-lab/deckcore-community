<?php

namespace Plinth\DeckCore\Core\DataScope;

use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * 将账号、角色和字段范围规则归并为确定的数据权限结果。
 *
 * 无规则表示该字段不受数据权限限制；只有显式拒绝、非法规则或非空规则
 * 映射失败时才关闭访问。权限规则可通过 sharedFeatureKey 在所有功能间共享，
 * 功能只声明自己实际使用的字段。
 */
class DataScopeResolver
{
    private $repository;
    private $subjectMapper;
    private $valueMapper;
    private $sharedFeatureKey;
    /** @var callable|null */
    private $parentToChildrenResolver;
    /** @var string */
    private $parentField = '';
    /** @var string */
    private $childField = '';
    /** @var array<string, bool> 无规则时必须默认拒绝（fail-closed）的字段键集合 */
    private $failClosedFields = [];

    public function __construct(
        DataScopeRepositoryInterface $repository,
        ?DataScopeSubjectMapperInterface $subjectMapper = null,
        ?DataScopeValueMapperInterface $valueMapper = null,
        $sharedFeatureKey = '',
        ?callable $parentToChildrenResolver = null,
        array $failClosedFields = [],
        array $hierarchy = []
    ) {
        $this->repository = $repository;
        $this->subjectMapper = $subjectMapper;
        $this->valueMapper = $valueMapper;
        $this->sharedFeatureKey = trim((string)$sharedFeatureKey);
        $this->parentToChildrenResolver = $parentToChildrenResolver;
        $hasExplicitHierarchy = !empty($hierarchy);
        if (!$hasExplicitHierarchy && $this->parentToChildrenResolver !== null) {
            $hostHierarchy = HostRuntime::config('flowdesk.dataScope.hierarchy', []);
            if (!is_array($hostHierarchy) || empty($hostHierarchy)) {
                $hostHierarchy = HostRuntime::config('features.dataScope.hierarchy', []);
            }
            if (is_array($hostHierarchy) && !empty($hostHierarchy)) {
                $hierarchy = $hostHierarchy;
            }
        }
        $this->parentField = isset($hierarchy['parentField']) ? trim((string)$hierarchy['parentField']) : '';
        $this->childField = isset($hierarchy['childField']) ? trim((string)$hierarchy['childField']) : '';
        if (($this->parentField === '') !== ($this->childField === '')) {
            throw new \InvalidArgumentException(
                'DataScopeResolver hierarchy configuration requires both parentField and childField.'
            );
        }
        if ($this->parentToChildrenResolver !== null && ($this->parentField === '' || $this->childField === '')) {
            throw new \InvalidArgumentException(
                'DataScopeResolver requires non-empty hierarchy parentField and childField when parentToChildrenResolver is provided.'
            );
        }
        foreach ($failClosedFields as $fieldKey) {
            $key = trim((string)$fieldKey);
            if ($key !== '') {
                $this->failClosedFields[$key] = true;
            }
        }
    }

    private function isFailClosedField($fieldKey)
    {
        $key = trim((string)$fieldKey);
        return $key !== '' && !empty($this->failClosedFields[$key]);
    }

    public function resolveFeature($featureKey, array $subject)
    {
        $subject = $this->mappedSubject($subject);
        return $this->resolveFeatureForSubject($featureKey, $subject);
    }

    private function resolveFeatureForSubject($featureKey, array $subject)
    {
        $scopeFeatureKey = $this->featureScopeKey($featureKey);
        $rulesByDimension = $this->rulesByDimension($this->repository->listRules($scopeFeatureKey, $subject));
        $dimensions = [];

        foreach ($this->repository->listDimensions($scopeFeatureKey) as $dimension) {
            $dimensionKey = $this->stringValue($dimension, 'dimensionKey');
            $rules = isset($rulesByDimension[$dimensionKey]) ? $rulesByDimension[$dimensionKey] : [];
            $dimensions[$dimensionKey] = $this->resolveDimension($dimension, $rules, $subject);
        }

        return [
            'featureKey' => (string)$featureKey,
            'dimensions' => $dimensions,
        ];
    }

    /**
     * Resolve the shared permission namespace while preserving the feature
     * key returned to callers. All report features intentionally read the same
     * rules and only opt into the dimensions they actually query.
     */
    private function featureScopeKey($featureKey)
    {
        return $this->sharedFeatureKey !== '' ? $this->sharedFeatureKey : (string)$featureKey;
    }

    /** 返回可交给 SQL 编译器的维度级条件，不直接拼接 SQL。 */
    public function queryConditions($featureKey, array $subject)
    {
        $subject = $this->mappedSubject($subject);
        $scope = $this->resolvedDimensionsForSubject($featureKey, $subject);
        $conditions = [];

        foreach ($scope['dimensions'] as $dimensionKey => $dimension) {
            $condition = $this->conditionFromResolution(
                $dimensionKey,
                $dimension['queryField'],
                $dimension['resolution']
            );
            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        return $conditions;
    }

    /** 按当前页面实际查询字段解析范围；未配置字段不生成限制条件。 */
    public function queryConditionsForFields($featureKey, array $queryFields, array $subject)
    {
        $resolved = $this->resolveFields($featureKey, $queryFields, $subject);
        $conditions = [];
        foreach ($resolved['fields'] as $fieldKey => $field) {
            $condition = $this->conditionFromResolution(
                $fieldKey,
                $field['queryField'],
                $field['resolution']
            );
            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        return $conditions;
    }

    /**
     * Resolve the same three-state contract used by list, detail, export and option APIs.
     *
     * @return array{featureKey:string,fields:array}
     */
    public function resolveFields($featureKey, array $queryFields, array $subject)
    {
        $subject = $this->mappedSubject($subject);
        $featureKey = trim((string)$featureKey);
        $fields = $this->normalizeQueryFields($queryFields);
        $resolved = ['featureKey' => $featureKey, 'fields' => []];
        if (empty($fields)) {
            return $resolved;
        }

        if ($featureKey === '') {
            foreach ($fields as $fieldKey => $queryField) {
                $resolved['fields'][$fieldKey] = [
                    'fieldKey' => $fieldKey,
                    'queryField' => $queryField,
                    'resolution' => ScopeResolution::empty('feature'),
                ];
            }
            return $resolved;
        }

        $scopeFeatureKey = $this->featureScopeKey($featureKey);
        $fetchFieldKeys = array_keys($fields);
        $hierarchyActive = $this->parentField !== ''
            && $this->childField !== ''
            && $this->parentToChildrenResolver !== null
            && array_key_exists($this->childField, $fields);
        if ($hierarchyActive && !in_array($this->parentField, $fetchFieldKeys, true)) {
            $fetchFieldKeys[] = $this->parentField;
        }
        $rulesByField = $this->rulesByField(
            $this->repository->listFieldRules($scopeFeatureKey, $fetchFieldKeys, $subject)
        );
        $parentScope = null;
        if ($hierarchyActive) {
            $parentScope = $this->resolveField(
                $this->parentField,
                isset($rulesByField[$this->parentField]) ? $rulesByField[$this->parentField] : []
            );
        }
        foreach ($fields as $fieldKey => $queryField) {
            $scope = $this->resolveField($fieldKey, isset($rulesByField[$fieldKey]) ? $rulesByField[$fieldKey] : []);
            $resolution = ($hierarchyActive && (string)$fieldKey === $this->childField && $parentScope !== null)
                ? $this->resolveChildScopeWithParent($scope, $parentScope, $subject)
                : $this->scopeResolution($fieldKey, $scope, $subject);
            $resolved['fields'][$fieldKey] = [
                'fieldKey' => $fieldKey,
                'queryField' => $queryField,
                'resolution' => $resolution,
            ];
        }
        return $resolved;
    }

    /**
     * When the child dimension is unrestricted (`all` / `deny` / `none`) while the parent
     * dimension is restricted, dynamically expand live child values from the parent rule so
     * newly created children under an authorized parent are automatically visible and never leak.
     */
    private function resolveChildScopeWithParent(array $childScope, array $parentScope, array $subject)
    {
        if ($childScope['mode'] === 'failClosed') {
            return ScopeResolution::empty('rule');
        }
        if ($parentScope['mode'] === 'failClosed') {
            return ScopeResolution::empty('parent_scope');
        }
        if ($parentScope['mode'] === 'none') {
            return $this->scopeResolution($this->childField, $childScope, $subject);
        }

        if ($childScope['mode'] === 'explicit') {
            $explicitChildren = $this->mappedValues($this->childField, isset($childScope['values']) ? $childScope['values'] : [], $subject);
            if (empty($explicitChildren)) {
                return ScopeResolution::empty('mapping');
            }
            if ($parentScope['mode'] === 'explicit') {
                $parentIds = $this->mappedValues($this->parentField, isset($parentScope['values']) ? $parentScope['values'] : [], $subject);
                if (empty($parentIds)) {
                    return ScopeResolution::empty('parent_scope');
                }
                $parentChildren = $this->uniqueValues((array)call_user_func($this->parentToChildrenResolver, $parentIds));
                $intersected = array_values(array_intersect($explicitChildren, $parentChildren));
                return $intersected
                    ? ScopeResolution::restricted($intersected, 'in')
                    : ScopeResolution::empty('parent_scope');
            }
            if ($parentScope['mode'] === 'all' || $parentScope['mode'] === 'deny') {
                $deniedParents = $this->mappedValues($this->parentField, isset($parentScope['deniedValues']) ? $parentScope['deniedValues'] : [], $subject);
                if (!empty($deniedParents)) {
                    $derivedDeniedChildren = $this->uniqueValues((array)call_user_func($this->parentToChildrenResolver, $deniedParents));
                    $explicitChildren = $this->withoutValues($explicitChildren, $derivedDeniedChildren);
                }
                return $explicitChildren
                    ? ScopeResolution::restricted($explicitChildren, 'in')
                    : ScopeResolution::empty('parent_scope');
            }
            return ScopeResolution::restricted($explicitChildren, 'in');
        }

        $childDenied = $this->mappedValues($this->childField, isset($childScope['deniedValues']) ? $childScope['deniedValues'] : [], $subject);

        if ($parentScope['mode'] === 'explicit') {
            $parentIds = $this->mappedValues($this->parentField, isset($parentScope['values']) ? $parentScope['values'] : [], $subject);
            if (empty($parentIds)) {
                return ScopeResolution::empty('parent_scope');
            }
            $derivedChildren = $this->uniqueValues((array)call_user_func($this->parentToChildrenResolver, $parentIds));
            $effectiveChildren = $childDenied ? $this->withoutValues($derivedChildren, $childDenied) : $derivedChildren;
            return $effectiveChildren
                ? ScopeResolution::restricted($effectiveChildren, 'in')
                : ScopeResolution::empty('parent_scope');
        }

        if ($parentScope['mode'] === 'all' || $parentScope['mode'] === 'deny') {
            $deniedParents = $this->mappedValues($this->parentField, isset($parentScope['deniedValues']) ? $parentScope['deniedValues'] : [], $subject);
            $derivedDeniedChildren = $deniedParents
                ? $this->uniqueValues((array)call_user_func($this->parentToChildrenResolver, $deniedParents))
                : [];
            $allDenied = $this->uniqueValues(array_merge($childDenied, $derivedDeniedChildren));
            if (empty($allDenied)) {
                return ScopeResolution::unrestricted();
            }
            return ScopeResolution::restricted([], 'notIn', $allDenied);
        }

        return $this->scopeResolution($this->childField, $childScope, $subject);
    }

    private function mappedSubject(array $subject)
    {
        if (!$this->subjectMapper) {
            return $subject;
        }
        $mapped = $this->subjectMapper->mapSubject($subject);
        return is_array($mapped) ? $mapped : [];
    }

    private function mappedValues($fieldKey, array $values, array $subject)
    {
        if (!$this->valueMapper || empty($values)) {
            return $this->uniqueValues($values);
        }
        $mapped = $this->valueMapper->mapValues((string)$fieldKey, $values, $subject);
        return is_array($mapped) ? $this->uniqueValues($mapped) : [];
    }

    private function scopeResolution($fieldKey, array $scope, array $subject)
    {
        if ($scope['mode'] === 'none') {
            return $this->isFailClosedField($fieldKey)
                ? ScopeResolution::empty('no_rule')
                : ScopeResolution::unrestricted();
        }
        if ($scope['mode'] === 'failClosed') {
            return ScopeResolution::empty('rule');
        }
        if ($scope['mode'] === 'all' || $scope['mode'] === 'deny') {
            $denied = $this->mappedValues($fieldKey, $scope['deniedValues'], $subject);
            if ($scope['mode'] === 'all' && empty($scope['deniedValues'])) {
                return ScopeResolution::unrestricted();
            }
            return $denied
                ? ScopeResolution::restricted([], 'notIn', $denied)
                : ScopeResolution::empty('mapping');
        }

        $values = $this->mappedValues($fieldKey, $scope['values'], $subject);
        return $values
            ? ScopeResolution::restricted($values, 'in')
            : ScopeResolution::empty('mapping');
    }

    /**
     * Resolve legacy dimension metadata through the same three-state contract
     * used by field-scoped option and query resolution.
     */
    private function resolvedDimensionsForSubject($featureKey, array $subject)
    {
        $scopeFeatureKey = $this->featureScopeKey($featureKey);
        $rulesByDimension = $this->rulesByDimension($this->repository->listRules($scopeFeatureKey, $subject));
        $dimensions = [];

        foreach ($this->repository->listDimensions($scopeFeatureKey) as $dimension) {
            $dimensionKey = $this->stringValue($dimension, 'dimensionKey');
            $resolved = $this->resolveDimension(
                $dimension,
                isset($rulesByDimension[$dimensionKey]) ? $rulesByDimension[$dimensionKey] : [],
                $subject
            );
            $resolved['queryField'] = $this->stringValue($dimension, 'queryField');
            $resolved['queryOperator'] = $this->stringValue($dimension, 'queryOperator', 'in');
            $resolved['resolution'] = $this->dimensionResolution($dimensionKey, $resolved, $subject);
            $dimensions[$dimensionKey] = $resolved;
        }

        return [
            'featureKey' => (string)$featureKey,
            'dimensions' => $dimensions,
        ];
    }

    private function dimensionResolution($dimensionKey, array $dimension, array $subject)
    {
        if ($dimension['mode'] === 'none') {
            return $this->isFailClosedField($dimensionKey)
                ? ScopeResolution::empty('no_rule')
                : ScopeResolution::unrestricted();
        }
        if ($dimension['mode'] === 'failClosed') {
            return ScopeResolution::empty('rule');
        }
        if ($dimension['mode'] === 'all' || $dimension['mode'] === 'deny') {
            $denied = $this->mappedValues($dimensionKey, $dimension['deniedValues'], $subject);
            if ($dimension['mode'] === 'all' && empty($dimension['deniedValues'])) {
                return ScopeResolution::unrestricted();
            }
            return $denied
                ? ScopeResolution::restricted([], 'notIn', $denied)
                : ScopeResolution::empty('mapping');
        }

        $values = $this->mappedValues($dimensionKey, $dimension['values'], $subject);
        return $values
            ? ScopeResolution::restricted($values, $dimension['queryOperator'])
            : ScopeResolution::empty('mapping');
    }

    private function conditionFromResolution($dimensionKey, $queryField, ScopeResolution $resolution)
    {
        if ($resolution->isUnrestricted()) {
            return null;
        }

        return [
            'dimension' => $dimensionKey,
            'field' => $queryField,
            'operator' => $resolution->isEmpty() ? 'denyAll' : $resolution->operator(),
            'values' => $resolution->isRestricted()
                ? ($resolution->operator() === 'notIn' ? $resolution->excludedValues() : $resolution->values())
                : [],
        ];
    }

    private function resolveDimension(array $dimension, array $rules, array $subject)
    {
        $dimensionKey = $this->stringValue($dimension, 'dimensionKey');
        $base = [
            'dimensionKey' => $dimensionKey,
            'label' => $this->stringValue($dimension, 'label'),
            'queryField' => $this->stringValue($dimension, 'queryField'),
            'queryOperator' => $this->stringValue($dimension, 'queryOperator', 'in'),
            'mode' => 'none',
            'values' => [],
            'deniedValues' => [],
            'required' => (bool)$this->value($dimension, 'required', 0),
        ];

        $merged = $this->mergeRules($rules);
        $allowValues = $merged['allowValues'];
        $denyValues = $merged['denyValues'];
        $allowAll = $merged['allowAll'];

        if ($merged['failClosed']) {
            return array_replace($base, ['mode' => 'failClosed']);
        }

        if ($allowAll) {
            return array_replace($base, [
                'mode' => 'all',
                'values' => [],
                'deniedValues' => $this->uniqueValues($denyValues)
            ]);
        }

        if ($allowValues) {
            return array_replace($base, [
                'mode' => 'explicit',
                'values' => $this->withoutValues($this->uniqueValues($allowValues), $denyValues),
                'deniedValues' => $this->uniqueValues($denyValues)
            ]);
        }

        if ($denyValues) {
            return array_replace($base, [
                'mode' => 'deny',
                'values' => [],
                'deniedValues' => $this->uniqueValues($denyValues),
            ]);
        }

        return $this->defaultDimension($base, $dimension, $subject);
    }

    private function defaultDimension(array $base, array $dimension, array $subject)
    {
        $policy = $this->stringValue($dimension, 'defaultPolicy', 'none');
        if ($policy === 'all') {
            return array_replace($base, ['mode' => 'all', 'values' => []]);
        }

        $subjectKey = $this->subjectKey($subject);
        if ($policy === 'own' && $subjectKey !== '') {
            return array_replace($base, ['mode' => 'own', 'values' => [$subjectKey]]);
        }

        return array_replace($base, ['mode' => 'none', 'values' => []]);
    }

    private function rulesByDimension(array $rules)
    {
        $grouped = [];
        foreach ($rules as $rule) {
            $dimensionKey = $this->stringValue($rule, 'dimensionKey');
            $grouped[$dimensionKey][] = $rule;
        }

        return $grouped;
    }

    private function rulesByField(array $rules)
    {
        $grouped = [];
        foreach ($rules as $rule) {
            $fieldKey = $this->ruleFieldKey($rule);
            if ($fieldKey !== '') {
                $grouped[$fieldKey][] = $rule;
            }
        }

        return $grouped;
    }

    private function resolveField($fieldKey, array $rules)
    {
        $merged = $this->mergeRules($rules);
        $allowValues = $merged['allowValues'];
        $denyValues = $merged['denyValues'];
        $allowAll = $merged['allowAll'];

        if ($merged['failClosed']) {
            return [
                'fieldKey' => $fieldKey,
                'mode' => 'failClosed',
                'values' => [],
                'deniedValues' => [],
            ];
        }

        if ($allowAll) {
            return [
                'fieldKey' => $fieldKey,
                'mode' => 'all',
                'values' => [],
                'deniedValues' => $this->uniqueValues($denyValues),
            ];
        }

        if ($allowValues) {
            return [
                'fieldKey' => $fieldKey,
                'mode' => 'explicit',
                'values' => $this->withoutValues($this->uniqueValues($allowValues), $denyValues),
                'deniedValues' => $this->uniqueValues($denyValues),
            ];
        }

        return [
            'fieldKey' => $fieldKey,
            'mode' => $denyValues ? 'deny' : 'none',
            'values' => [],
            'deniedValues' => $this->uniqueValues($denyValues),
        ];
    }

    /**
     * Merge allow/deny rules while rejecting ambiguous combinations.
     *
     * A deny-all record and malformed effect/mode pairs always fail closed,
     * even when another record would otherwise allow values.
     */
    private function mergeRules(array $rules)
    {
        $merged = [
            'allowValues' => [],
            'denyValues' => [],
            'allowAll' => false,
            'failClosed' => false,
        ];
        $hasRule = false;

        foreach ($rules as $rule) {
            $hasRule = true;
            if (!empty($rule['invalidJson'])) {
                $merged['failClosed'] = true;
                break;
            }
            $mode = strtolower(trim($this->stringValue($rule, 'valueMode', $this->stringValue($rule, 'value_mode', 'explicit'))));
            $effect = strtolower(trim($this->stringValue($rule, 'effect', 'allow')));
            if (!in_array($mode, ['explicit', 'all'], true) || !in_array($effect, ['allow', 'deny'], true)) {
                $merged['failClosed'] = true;
                break;
            }

            $explicitAllow = $this->explicitRuleValues($rule, ['allowValues', 'allow_values', 'allowValuesJson', 'allow_values_json']);
            $explicitDeny = $this->explicitRuleValues($rule, ['denyValues', 'deny_values', 'denyValuesJson', 'deny_values_json']);
            $values = $this->ruleValues($rule);

            if ($effect === 'deny') {
                if ($mode === 'all') {
                    $merged['failClosed'] = true;
                    break;
                }
                if ($explicitAllow) {
                    $merged['failClosed'] = true;
                    break;
                }
                $denied = array_merge($explicitDeny, $values);
                if (!$denied) {
                    $merged['failClosed'] = true;
                    break;
                }
                $merged['denyValues'] = array_merge($merged['denyValues'], $denied);
                continue;
            }

            $merged['denyValues'] = array_merge($merged['denyValues'], $explicitDeny);
            if ($mode === 'all') {
                if ($explicitAllow || $values) {
                    $merged['failClosed'] = true;
                    break;
                }
                $merged['allowAll'] = true;
                continue;
            }
            $merged['allowValues'] = array_merge($merged['allowValues'], $explicitAllow, $values);
        }

        if ($hasRule && !$merged['failClosed']
            && !$merged['allowAll']
            && !$merged['allowValues']
            && !$merged['denyValues']
        ) {
            // An active but empty rule is not equivalent to "no rule". Treat it
            // as malformed so a failed permission export cannot widen access.
            $merged['failClosed'] = true;
        }

        return $merged;
    }

    private function normalizeQueryFields(array $queryFields)
    {
        $fields = [];
        foreach ($queryFields as $key => $value) {
            if (is_string($value)) {
                $queryField = trim($value);
                $fieldKey = is_string($key) && !is_numeric($key) ? (string)$key : $this->fieldKeyFromQueryField($queryField);
            } elseif (is_array($value)) {
                $queryField = $this->stringValue($value, 'queryField', $this->stringValue($value, 'field'));
                $fieldKey = $this->stringValue($value, 'fieldKey', $this->stringValue($value, 'key', $this->fieldKeyFromQueryField($queryField)));
            } else {
                continue;
            }
            if ($fieldKey !== '' && $queryField !== '') {
                $fields[$fieldKey] = $queryField;
            }
        }

        return $fields;
    }

    private function fieldKeyFromQueryField($queryField)
    {
        $queryField = trim(str_replace('`', '', (string)$queryField));
        if ($queryField === '') {
            return '';
        }
        $parts = explode('.', $queryField);
        return trim((string)end($parts));
    }

    private function ruleFieldKey(array $rule)
    {
        foreach (['fieldKey', 'field_key', 'dimensionKey', 'dimension_key'] as $key) {
            if (isset($rule[$key]) && $rule[$key] !== '') {
                return (string)$rule[$key];
            }
        }
        return '';
    }

    private function ruleValues(array $rule)
    {
        if (isset($rule['values']) && is_array($rule['values'])) {
            return array_values($rule['values']);
        }
        if (isset($rule['valueJson'])) {
            $decoded = json_decode($rule['valueJson'], true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        return [];
    }

    private function explicitRuleValues(array $rule, array $keys)
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $rule)) {
                continue;
            }
            $value = $rule[$key];
            if (is_array($value)) {
                return array_values($value);
            }
            if (is_string($value) && $value !== '') {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return array_values($decoded);
                }
            }
        }

        return [];
    }

    private function withoutValues(array $values, array $denied)
    {
        if (!$denied) {
            return array_values($values);
        }

        $deniedMap = array_fill_keys(array_map('strval', $denied), true);
        $filtered = [];
        foreach ($values as $value) {
            if (!isset($deniedMap[(string)$value])) {
                $filtered[] = $value;
            }
        }

        return $filtered;
    }

    private function uniqueValues(array $values)
    {
        $seen = [];
        $unique = [];
        foreach ($values as $value) {
            $key = (string)$value;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $value;
        }

        return $unique;
    }

    private function stringValue(array $row, $key, $default = '')
    {
        return (string)$this->value($row, $key, $default);
    }

    private function subjectKey(array $subject)
    {
        foreach (['subjectKey', 'aucUsername', 'userName'] as $key) {
            if (isset($subject[$key]) && $subject[$key] !== '') {
                return (string)$subject[$key];
            }
        }
        if (isset($subject['userId']) && $subject['userId'] !== '') {
            return (string)$subject['userId'];
        }

        return '';
    }

    private function value(array $row, $key, $default)
    {
        return array_key_exists($key, $row) ? $row[$key] : $default;
    }
}
