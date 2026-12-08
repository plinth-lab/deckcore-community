<?php

namespace Plinth\DeckCore\Core\Permission;

/** In-memory field-rule repository used where no persistent operator policy is required. */
class InMemoryFieldPermissionRepository implements FieldPermissionRepositoryInterface
{
    private $rules = [];

    public static function fromArray(array $data)
    {
        return new self($data);
    }

    public function __construct(array $data = [])
    {
        $this->rules = isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
    }

    public function listRules($featureKey, $scopeKey, array $subject)
    {
        $subjectKeys = $this->subjectKeys($subject);
        $matched = [];

        foreach ($this->rules as $rule) {
            if (!$this->active($rule)) {
                continue;
            }
            if ($this->stringValue($rule, 'featureKey') !== (string)$featureKey) {
                continue;
            }
            if ($this->stringValue($rule, 'scopeKey') !== (string)$scopeKey) {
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
