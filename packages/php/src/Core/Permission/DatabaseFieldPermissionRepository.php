<?php

namespace Plinth\DeckCore\Core\Permission;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/** Database implementation of field visibility/edit rules for one authenticated subject. */
class DatabaseFieldPermissionRepository implements FieldPermissionRepositoryInterface
{
    private $executor;
    private $tables;

    public function __construct(SqlExecutorInterface $executor, array $tables = [])
    {
        $this->executor = $executor;
        $this->tables = array_replace([
            'fieldPermissionRule' => 'flowdesk_field_permission_rule',
        ], $tables);
    }

    public function listRules($featureKey, $scopeKey, array $subject)
    {
        list($subjectWhere, $bindings) = $this->subjectWhere($subject);
        if ($subjectWhere === '') {
            return [];
        }

        $bindings['feature_key'] = (string)$featureKey;
        $bindings['scope_key'] = (string)$scopeKey;

        $sql = 'SELECT * FROM `' . $this->table('fieldPermissionRule') . '`'
            . ' WHERE `feature_key` = :feature_key'
            . ' AND `scope_key` = :scope_key'
            . ' AND `status` = 1'
            . ' AND (' . $subjectWhere . ')'
            . ' ORDER BY `priority` DESC, `id` DESC';

        $rules = [];
        foreach ($this->executor->fetchAll($sql, $bindings) as $row) {
            $rules[] = $this->mapRule($row);
        }

        return $rules;
    }

    private function mapRule(array $row)
    {
        return [
            'featureKey' => $this->stringValue($row, 'feature_key'),
            'scopeKey' => $this->stringValue($row, 'scope_key'),
            'fieldKey' => $this->stringValue($row, 'field_key'),
            'subjectType' => $this->stringValue($row, 'subject_type'),
            'subjectKey' => $this->stringValue($row, 'subject_key', '*'),
            'operation' => $this->stringValue($row, 'operation'),
            'effect' => $this->stringValue($row, 'effect', 'allow'),
            'maskStrategy' => $this->stringValue($row, 'mask_strategy', 'none'),
            'condition' => $this->jsonValue($row, 'condition_json', []),
            'priority' => (int)$this->value($row, 'priority', 0),
            'status' => (int)$this->value($row, 'status', 1),
        ];
    }

    private function table($key)
    {
        if (!isset($this->tables[$key]) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $this->tables[$key])) {
            throw new \InvalidArgumentException('Invalid DeckCore table config: ' . $key);
        }

        return $this->tables[$key];
    }

    private function subjectWhere(array $subject)
    {
        $chunks = [];
        $bindings = [
            'subject_all_type' => 'all',
            'subject_all_key' => '*',
        ];

        $chunks[] = '(`subject_type` = :subject_all_type AND `subject_key` = :subject_all_key)';

        $userKey = $this->subjectKey($subject);
        if ($userKey !== '') {
            $chunks[] = '(`subject_type` = :subject_user_type AND `subject_key` = :subject_user_key)';
            $bindings['subject_user_type'] = 'user';
            $bindings['subject_user_key'] = $userKey;
        }

        $this->appendSubjectList($chunks, $bindings, 'role', $this->subjectList($subject, 'roleKeys', 'roleIds'));
        $this->appendSubjectList($chunks, $bindings, 'group', $this->subjectList($subject, 'groupKeys', 'groupIds'));

        return [implode(' OR ', $chunks), $bindings];
    }

    private function appendSubjectList(array &$chunks, array &$bindings, $type, $keys)
    {
        if (!is_array($keys) || !$keys) {
            return;
        }

        $placeholders = [];
        foreach (array_values($keys) as $index => $subjectKey) {
            if ($subjectKey === '' || $subjectKey === null) {
                continue;
            }
            $key = 'subject_' . $type . '_' . $index;
            $placeholders[] = ':' . $key;
            $bindings[$key] = (string)$subjectKey;
        }

        if ($placeholders) {
            $typeKey = 'subject_' . $type . '_type';
            $bindings[$typeKey] = $type;
            $chunks[] = '(`subject_type` = :' . $typeKey . ' AND `subject_key` IN (' . implode(', ', $placeholders) . '))';
        }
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

    private function jsonValue(array $row, $key, $default)
    {
        $value = $this->value($row, $key, null);
        if ($value === null || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
    }

    private function stringValue(array $row, $key, $default = '')
    {
        return (string)$this->value($row, $key, $default);
    }

    private function value(array $row, $key, $default)
    {
        return array_key_exists($key, $row) ? $row[$key] : $default;
    }
}
