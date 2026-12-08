<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Deterministic in-memory data-scope repository for demos and isolated verification. */
class InMemoryDataScopeRepository implements DataScopeRepositoryInterface
{
    private $dimensions = [];
    private $featureScopes = [];
    private $rules = [];

    public static function fromArray(array $data)
    {
        return new self($data);
    }

    public function __construct(array $data = [])
    {
        $this->dimensions = isset($data['dimensions']) && is_array($data['dimensions']) ? $data['dimensions'] : [];
        $this->featureScopes = isset($data['featureScopes']) && is_array($data['featureScopes']) ? $data['featureScopes'] : [];
        $this->rules = isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
    }

    public function listDimensions($featureKey)
    {
        $dimensionMap = $this->dimensionMap();
        $matched = [];

        foreach ($this->featureScopes as $scope) {
            if (!$this->active($scope) || $this->stringValue($scope, 'featureKey') !== (string)$featureKey) {
                continue;
            }
            $dimensionKey = $this->stringValue($scope, 'dimensionKey');
            $dimension = isset($dimensionMap[$dimensionKey]) ? $dimensionMap[$dimensionKey] : [];
            $matched[] = array_replace($dimension, $scope);
        }

        usort($matched, [$this, 'compareByDimensionKey']);
        return $matched;
    }

    public function listRules($featureKey, array $subject)
    {
        $subjectKeys = $this->subjectKeys($subject);
        $matched = [];

        foreach ($this->rules as $rule) {
            if (!$this->active($rule) || $this->stringValue($rule, 'featureKey') !== (string)$featureKey) {
                continue;
            }
            $subjectKey = $this->stringValue($rule, 'subjectType') . ':' . $this->ruleSubjectKey($rule);
            if (!isset($subjectKeys[$subjectKey])) {
                continue;
            }
            $matched[] = $rule;
        }

        usort($matched, [$this, 'compareRules']);
        return $matched;
    }

    public function listFieldRules($featureKey, array $fieldKeys, array $subject)
    {
        $fieldMap = array_fill_keys(array_map('strval', $fieldKeys), true);
        $subjectKeys = $this->subjectKeys($subject);
        $matched = [];

        foreach ($this->rules as $rule) {
            if (!$this->active($rule) || $this->stringValue($rule, 'featureKey') !== (string)$featureKey) {
                continue;
            }
            $fieldKey = $this->fieldKey($rule);
            if ($fieldKey === '' || !isset($fieldMap[$fieldKey])) {
                continue;
            }
            $subjectKey = $this->stringValue($rule, 'subjectType') . ':' . $this->ruleSubjectKey($rule);
            if (!isset($subjectKeys[$subjectKey])) {
                continue;
            }
            $matched[] = $rule;
        }

        usort($matched, [$this, 'compareRules']);
        return $matched;
    }

    private function dimensionMap()
    {
        $map = [];
        foreach ($this->dimensions as $dimension) {
            if (!$this->active($dimension)) {
                continue;
            }
            $map[$this->stringValue($dimension, 'dimensionKey')] = $dimension;
        }

        return $map;
    }

    private function subjectKeys(array $subject)
    {
        $keys = ['all:*' => true];
        $userKey = $this->subjectKey($subject);
        if ($userKey !== '') {
            $keys['user:' . $userKey] = true;
        }
        foreach ($this->subjectList($subject, 'roleKeys', 'roleIds') as $roleKey) {
            $keys['role:' . $roleKey] = true;
        }
        foreach ($this->subjectList($subject, 'groupKeys', 'groupIds') as $groupKey) {
            $keys['group:' . $groupKey] = true;
        }

        return $keys;
    }

    private function compareByDimensionKey(array $left, array $right)
    {
        return strcmp($this->stringValue($left, 'dimensionKey'), $this->stringValue($right, 'dimensionKey'));
    }

    private function compareRules(array $left, array $right)
    {
        return (int)$this->value($right, 'priority', 0) - (int)$this->value($left, 'priority', 0);
    }

    private function active(array $row)
    {
        return !isset($row['status']) || (int)$row['status'] === 1;
    }

    private function stringValue(array $row, $key)
    {
        return (string)$this->value($row, $key, '');
    }

    private function ruleSubjectKey(array $rule)
    {
        if (isset($rule['subjectKey']) && $rule['subjectKey'] !== '') {
            return (string)$rule['subjectKey'];
        }
        if ($this->stringValue($rule, 'subjectType') === 'all') {
            return '*';
        }
        if (isset($rule['subjectId']) && $rule['subjectId'] !== '') {
            return (string)$rule['subjectId'];
        }

        return '';
    }

    private function fieldKey(array $rule)
    {
        foreach (['fieldKey', 'field_key', 'dimensionKey', 'dimension_key'] as $key) {
            if (isset($rule[$key]) && $rule[$key] !== '') {
                return (string)$rule[$key];
            }
        }
        return '';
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

    private function subjectList(array $subject, $primaryKey, $fallbackKey)
    {
        $values = [];
        if (isset($subject[$primaryKey]) && is_array($subject[$primaryKey])) {
            $values = array_merge($values, $subject[$primaryKey]);
        }
        if (isset($subject[$fallbackKey]) && is_array($subject[$fallbackKey])) {
            $values = array_merge($values, $subject[$fallbackKey]);
        }

        return array_values(array_unique(array_map('strval', $values)));
    }

    private function value(array $row, $key, $default)
    {
        return array_key_exists($key, $row) ? $row[$key] : $default;
    }
}
