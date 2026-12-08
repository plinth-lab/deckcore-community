<?php

namespace Plinth\DeckCore\Core\DataScope;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/** Database-backed data-scope repository using the framework's parameterized SQL executor. */
class DatabaseDataScopeRepository implements DataScopeRepositoryInterface
{
    private $executor;
    private $tables;

    public function __construct(SqlExecutorInterface $executor, array $tables = [])
    {
        $this->executor = $executor;
        $this->tables = array_replace([
            'featureDataScope' => 'flowdesk_feature_data_scope',
            'dataScopeDimension' => 'flowdesk_data_scope_dimension',
            'dataScopeRule' => 'flowdesk_data_scope_rule',
            'rule' => 'flowdesk_data_scope_rule',
        ], $tables);
        if (isset($tables['scope']) && !isset($tables['dataScopeRule']) && !isset($tables['rule'])) {
            $this->tables['dataScopeRule'] = $tables['scope'];
            $this->tables['rule'] = $tables['scope'];
        }
    }

    public function listDimensions($featureKey)
    {
        $featureKey = (string)$featureKey;
        $sql = 'SELECT fs.*, d.`label`, d.`value_type`, d.`option_dict_key`, d.`resolver_key`'
            . ' FROM `' . $this->table('featureDataScope') . '` fs'
            . ' LEFT JOIN `' . $this->table('dataScopeDimension') . '` d ON d.`dimension_key` = fs.`dimension_key` AND d.`status` = 1'
            . ' WHERE fs.`feature_key` = ' . $this->asciiParameter('feature_key') . ' AND fs.`status` = 1'
            . ' ORDER BY fs.`dimension_key` ASC';

        $dimensions = [];
        foreach ($this->executor->fetchAll($sql, ['feature_key' => $featureKey]) as $row) {
            $dimensions[] = $this->mapDimension($row);
        }

        return $dimensions;
    }

    public function listRules($featureKey, array $subject)
    {
        $featureKey = (string)$featureKey;
        list($subjectWhere, $bindings) = $this->subjectWhere($subject);
        if ($subjectWhere === '') {
            return [];
        }
        $bindings['feature_key'] = $featureKey;
        $sql = 'SELECT * FROM `' . $this->table('dataScopeRule') . '`'
            . ' WHERE `feature_key` = ' . $this->asciiParameter('feature_key')
            . ' AND `status` = 1'
            . ' AND (' . $subjectWhere . ')'
            . ' ORDER BY `priority` DESC, `id` DESC';

        $rules = [];
        foreach ($this->executor->fetchAll($sql, $bindings) as $row) {
            $rules[] = $this->mapRule($row);
        }

        return $rules;
    }

    public function listFieldRules($featureKey, array $fieldKeys, array $subject)
    {
        $featureKey = (string)$featureKey;
        $fieldKeys = array_values(array_unique(array_filter(array_map('strval', $fieldKeys), 'strlen')));
        if ($featureKey === '' || empty($fieldKeys)) {
            return [];
        }

        list($subjectWhere, $bindings) = $this->subjectWhere($subject);
        if ($subjectWhere === '') {
            return [];
        }
        $bindings['feature_key'] = $featureKey;

        // 兼容历史 ASCII 和新版 UTF-8 权限键列；只转换绑定值，索引列保持原样。
        $fieldConditions = [];
        foreach ($fieldKeys as $index => $fieldKey) {
            $key = 'field_key_' . $index;
            $fieldConditions[] = '`field_key` = ' . $this->asciiParameter($key);
            $bindings[$key] = $fieldKey;
        }

        $sql = 'SELECT * FROM `' . $this->table('dataScopeRule') . '`'
            . ' WHERE `feature_key` = ' . $this->asciiParameter('feature_key')
            . ' AND (' . implode(' OR ', $fieldConditions) . ')'
            . ' AND `status` = 1'
            . ' AND (' . $subjectWhere . ')'
            . ' ORDER BY `priority` DESC, `id` DESC';

        $rules = [];
        foreach ($this->executor->fetchAll($sql, $bindings) as $row) {
            $rules[] = $this->mapFieldRule($row);
        }

        return $rules;
    }

    private function mapDimension(array $row)
    {
        return [
            'featureKey' => $this->stringValue($row, 'feature_key'),
            'dimensionKey' => $this->stringValue($row, 'dimension_key'),
            'queryField' => $this->stringValue($row, 'query_field'),
            'queryOperator' => $this->stringValue($row, 'query_operator', 'in'),
            'defaultPolicy' => $this->stringValue($row, 'default_policy', 'none'),
            'required' => (int)$this->value($row, 'required', 0),
            'aucPermissionKey' => $this->stringValue($row, 'auc_permission_key'),
            'label' => $this->stringValue($row, 'label'),
            'valueType' => $this->stringValue($row, 'value_type'),
            'optionDictKey' => $this->stringValue($row, 'option_dict_key'),
            'resolverKey' => $this->stringValue($row, 'resolver_key'),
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

    private function mapRule(array $row)
    {
        return [
            'featureKey' => $this->stringValue($row, 'feature_key'),
            'dimensionKey' => $this->stringValue($row, 'dimension_key'),
            'subjectType' => $this->stringValue($row, 'subject_type'),
            'subjectKey' => $this->stringValue($row, 'subject_key', '*'),
            'valueMode' => $this->stringValue($row, 'value_mode', 'explicit'),
            'values' => $this->jsonValue($row, 'values_json', $this->jsonValue($row, 'value_json', [])),
            'allowValues' => $this->jsonValue($row, 'allow_values_json', []),
            'denyValues' => $this->jsonValue($row, 'deny_values_json', []),
            'effect' => $this->stringValue($row, 'effect', 'allow'),
            'priority' => (int)$this->value($row, 'priority', 0),
            'status' => (int)$this->value($row, 'status', 1),
            'invalidJson' => $this->hasInvalidRuleListJson($row),
        ];
    }

    private function mapFieldRule(array $row)
    {
        return [
            'featureKey' => $this->stringValue($row, 'feature_key'),
            'fieldKey' => $this->stringValue($row, 'field_key', $this->stringValue($row, 'dimension_key')),
            'subjectType' => $this->stringValue($row, 'subject_type'),
            'subjectKey' => $this->stringValue($row, 'subject_key', '*'),
            'valueMode' => $this->stringValue($row, 'value_mode', 'explicit'),
            'values' => $this->jsonValue($row, 'values_json', $this->jsonValue($row, 'value_json', [])),
            'allowValues' => $this->jsonValue($row, 'allow_values_json', []),
            'denyValues' => $this->jsonValue($row, 'deny_values_json', []),
            'effect' => $this->stringValue($row, 'effect', 'allow'),
            'priority' => (int)$this->value($row, 'priority', 0),
            'status' => (int)$this->value($row, 'status', 1),
            'meta' => $this->jsonValue($row, 'meta_json', []),
            'invalidJson' => $this->hasInvalidRuleListJson($row),
        ];
    }

    private function subjectWhere(array $subject)
    {
        $chunks = [];
        $bindings = [
            'subject_all_type' => 'all',
            'subject_all_key' => '*',
        ];

        $chunks[] = '(`subject_type` = ' . $this->asciiParameter('subject_all_type')
            . ' AND `subject_key` = ' . $this->unicodeParameter('subject_all_key') . ')';

        $userKey = $this->subjectKey($subject);
        if ($userKey !== '') {
            $chunks[] = '(`subject_type` = ' . $this->asciiParameter('subject_user_type')
                . ' AND `subject_key` = ' . $this->unicodeParameter('subject_user_key') . ')';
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
            $placeholders[] = '`subject_key` = ' . $this->unicodeParameter($key);
            $bindings[$key] = (string)$subjectKey;
        }

        if ($placeholders) {
            $typeKey = 'subject_' . $type . '_type';
            $bindings[$typeKey] = $type;
            $chunks[] = '(`subject_type` = ' . $this->asciiParameter($typeKey)
                . ' AND (' . implode(' OR ', $placeholders) . '))';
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

    /**
     * Historical identifier columns use ASCII while fresh schemas use UTF-8.
     * Coerce the parameter charset without forcing a collation: an explicit
     * ASCII collation conflicts with UTF-8 columns. The indexed column stays
     * unwrapped so both schema versions retain index-eligible comparisons.
     */
    private function asciiParameter($key)
    {
        return 'CONVERT(:' . $key . ' USING ascii)';
    }

    /**
     * Subject identifiers may be Unicode AUC usernames; never narrow them to ASCII.
     */
    private function unicodeParameter($key)
    {
        return 'CONVERT(:' . $key . ' USING utf8mb4) COLLATE utf8mb4_general_ci';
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

    private function hasInvalidRuleListJson(array $row)
    {
        foreach (['values_json', 'value_json', 'allow_values_json', 'deny_values_json'] as $key) {
            $value = $this->value($row, $key, null);
            if ($value === null || $value === '') {
                continue;
            }
            $text = trim((string)$value);
            $decoded = json_decode($text, true);
            if (json_last_error() !== JSON_ERROR_NONE
                || !is_array($decoded)
                || substr($text, 0, 1) !== '['
                || substr($text, -1) !== ']'
            ) {
                return true;
            }
        }
        return false;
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
