<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 规则持久化、事务批量写入、审计及停用账号清理。
 *
 * @internal 仅由 PermissionManagementService 组合，共享宿主配置、事务连接及受保护字段扩展点。
 */
trait PermissionRuleStorage
{
    /** Compatibility entry for saving one validated low-level rule row. */
    private function executeSaveRow(array $payload)
    {
        $payload['dataScopeRules'] = [[
            'id' => (int)DataValue::value($payload, 'id', 0),
            'feature_key' => $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey),
            'subject_type' => $this->stringValue($payload, 'subject_type', 'user'),
            'subject_key' => $this->stringValue($payload, 'subject_key'),
            'field_key' => $this->stringValue($payload, 'field_key'),
            'values_json' => $this->arrayValue($payload, 'values_json', []),
            'status' => (int)DataValue::value($payload, 'status', 1),
            'meta_json' => DataValue::value($payload, 'meta_json', []),
        ]];
        $payload['dryRun'] = 0;
        return $this->saveBatch($payload);
    }

    /** Validates and writes a compatibility batch without bypassing dimension checks. */
    private function executeSaveBatch(array $payload)
    {
        $subject = $this->subject($payload);
        $dataScopeRules = isset($payload['dataScopeRules']) && is_array($payload['dataScopeRules'])
            ? $payload['dataScopeRules'] : [];

        $preview = [
            'dataScopeRules'
                => $this->diffRules(
                    $this->table(),
                    ['feature_key', 'subject_type', 'subject_key', 'field_key'],
                    $dataScopeRules,
                    $subject
                ),
        ];

        if (DataValue::boolInt(DataValue::value($payload, 'dryRun', 0)) === 1) {
            return [
                'subject' => $subject,
                'preview' => $preview,
                'saved' => false,
            ];
        }

        $database = $this->database();
        $database->startTrans();
        try {
            $result = [
                'subject' => $subject,
                'preview' => $preview,
                'saved' => true,
                'result' => [
                    'dataScopeRules' => $this->upsertDataScopeRules($dataScopeRules, $subject),
                ],
            ];
            $database->commit();
            return $result;
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }

    private function upsertPermissionRule(
        $featureKey,
        $subjectKey,
        $fieldKey,
        $valueMode,
        array $values,
        $actor,
        $rowId = 0,
        array $deniedValues = []
    ) {
        $payload = [
            'feature_key' => (string)$featureKey,
            'dimension_key' => (string)$fieldKey,
            'subject_type' => 'user',
            'subject_key' => (string)$subjectKey,
            'field_key' => (string)$fieldKey,
            'value_mode' => $valueMode === 'all' ? 'all' : 'explicit',
            'values_json' => DataValue::jsonText($valueMode === 'all' ? [] : array_values($values)),
            'allow_values_json' => '[]',
            'deny_values_json' => DataValue::jsonText(array_values($deniedValues)),
            'effect' => 'allow',
            'status' => 1,
            'meta_json' => '{}',
            'created_by' => $actor,
            'updated_by' => $actor,
        ];
        $savedRow = $this->upsertRow(
            $this->table(),
            ['feature_key', 'dimension_key', 'field_key', 'subject_type', 'subject_key'],
            $payload,
            $rowId
        );
        $this->writePermissionAudit($savedRow, $actor);
        return $savedRow['result'];
    }

    private function fetchDataScopeRules($featureKey, array $fieldKeys, array $subject)
    {
        try {
            return $this->fetchDataScopeRulesFromRepository($featureKey, $fieldKeys, $subject);
        } catch (\Exception $exception) {
            return $this->fetchDataScopeRulesFromDb($featureKey, $fieldKeys, $subject);
        }
    }

    private function fetchDataScopeRulesFromRepository($featureKey, array $fieldKeys, array $subject)
    {
        $rules = [];
        foreach (DeckCore::get()->dataScope()->queryConditionsForFields(
            $featureKey,
            $fieldKeys,
            $subject
        ) as $condition) {
            $rules[] = [
                'feature_key' => (string)$featureKey,
                'subject_type' => 'user',
                'subject_key' => $this->subjectKey($subject),
                'field_key' => $this->fieldKeyFromQueryField($this->stringValue($condition, 'field')),
                'values_json' => isset($condition['values']) && is_array($condition['values'])
                    ? $condition['values'] : [],
                'meta_json' => [],
                'status' => 1,
            ];
        }
        return $rules;
    }

    private function fetchDataScopeRulesFromDb($featureKey, array $fieldKeys, array $subject)
    {
        $placeholders = [];
        $bindings = ['feature_key' => (string)$featureKey];
        foreach (array_values($fieldKeys) as $index => $fieldKey) {
            $name = 'field_key_' . $index;
            $placeholders[] = ':' . $name;
            $bindings[$name] = $fieldKey;
        }

        $sql = 'SELECT * FROM `' . $this->table() . '`'
            . ' WHERE `feature_key` = :feature_key'
            . ' AND `field_key` IN (' . implode(', ', $placeholders) . ')'
            . ' AND `status` = 1'
            . ' ORDER BY `id` DESC';
        $rows = $this->database()->query($sql, $bindings);

        $rules = [];
        foreach ($rows as $row) {
            if ($this->subjectMatches($row, $subject)) {
                $rules[] = $this->mapDataScopeRule($row);
            }
        }
        return $rules;
    }

    private function upsertDataScopeRules(array $rows, array $subject)
    {
        $saved = [];
        $actor = $this->currentActor();
        foreach ($rows as $row) {
            $payload = [
                'feature_key' => $this->stringValue($row, 'feature_key', $this->defaultFeatureKey),
                'dimension_key' => $this->stringValue($row, 'dimension_key', $this->stringValue($row, 'field_key')),
                'subject_type' => $this->stringValue($row, 'subject_type', 'user'),
                'subject_key' => $this->stringValue($row, 'subject_key', $this->subjectKey($subject)),
                'field_key' => $this->stringValue($row, 'field_key'),
                'value_mode' => $this->stringValue($row, 'value_mode', 'explicit') === 'all' ? 'all' : 'explicit',
                'values_json'
                    => DataValue::jsonText(DataValue::decodeJson(
                        DataValue::value(
                            $row,
                            'values_json',
                            $this->valueList($row)
                        ),
                        []
                    )),
                'allow_values_json'
                    => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'allow_values_json', []), [])),
                'deny_values_json'
                    => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), [])),
                'effect' => $this->stringValue($row, 'effect', 'allow'),
                'priority' => (int)DataValue::value($row, 'priority', 0),
                'status' => (int)DataValue::value($row, 'status', 1),
                'meta_json' => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'meta_json', []), [])),
                'created_by' => $actor,
                'updated_by' => $actor,
            ];
            $savedRow = $this->upsertRow(
                $this->table(),
                ['feature_key', 'dimension_key', 'field_key', 'subject_type', 'subject_key'],
                $payload,
                (int)DataValue::value($row, 'id', 0)
            );
            $this->writePermissionAudit($savedRow, $actor);
            $saved[] = $savedRow['result'];
        }
        return $saved;
    }

    private function upsertRow($table, array $keyFields, array $payload, $rowId = 0)
    {
        $existing = $this->database()->table($table);
        if ($rowId > 0) {
            $existing->where('id', $rowId);
        } else {
            foreach ($keyFields as $field) {
                $existing->where($field, isset($payload[$field]) ? $payload[$field] : '');
            }
        }
        $found = $existing->find();
        $before = is_array($found) ? $found : DataValue::rowsToArray($found);
        if ($rowId > 0 && empty($before)) {
            throw new \InvalidArgumentException('待编辑的权限规则不存在，请刷新后重试');
        }
        if ($before) {
            $query = $this->database()->table($table);
            if (isset($before['id'])) {
                $query->where('id', $before['id']);
            } else {
                foreach ($keyFields as $field) {
                    $query->where($field, isset($before[$field]) ? $before[$field] : '');
                }
            }
            $updatePayload = $payload;
            unset($updatePayload['created_by']);
            $query->update($updatePayload);
            return [
                'result' => ['saved' => true, 'action' => 'update', 'table' => $table],
                'before' => $before,
                'after' => array_merge($before, $updatePayload),
            ];
        }

        $this->database()->table($table)->insert($payload);
        return [
            'result' => ['saved' => true, 'action' => 'insert', 'table' => $table],
            'before' => [],
            'after' => $payload,
        ];
    }

    private function writePermissionAudit(array $savedRow, $actor)
    {
        if ($this->auditWriter !== null) {
            call_user_func($this->auditWriter, $savedRow, (string)$actor, $this->database());
        }
    }

    private function diffRules($table, array $keyFields, array $rows, array $subject)
    {
        $diff = [];
        foreach ($rows as $row) {
            $diff[] = [
                'table' => $table,
                'key' => $this->keyFromRow($keyFields, $row, $subject),
                'row' => $row,
            ];
        }
        return $diff;
    }

    private function keyFromRow(array $keyFields, array $row, array $subject)
    {
        $parts = [];
        foreach ($keyFields as $key) {
            if ($key === 'subject_key' && !isset($row[$key])) {
                $parts[] = $this->subjectKey($subject);
                continue;
            }
            $parts[] = $this->stringValue($row, $key);
        }
        return implode(':', $parts);
    }

    private function mapDataScopeRule(array $row)
    {
        return [
            'feature_key' => $this->stringValue($row, 'feature_key', $this->defaultFeatureKey),
            'subject_type' => $this->stringValue($row, 'subject_type'),
            'subject_key' => $this->stringValue($row, 'subject_key'),
            'field_key' => $this->stringValue($row, 'field_key'),
            'values_json' => DataValue::decodeJson(DataValue::value($row, 'values_json', []), []),
            'deny_values_json' => DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), []),
            'meta_json' => DataValue::decodeJson(DataValue::value($row, 'meta_json', []), []),
            'status' => (int)DataValue::value($row, 'status', 1),
        ];
    }

    /** Clears all active DeckCore data-scope and access rules for disabled accounts. */
    private function purgeDisabledAccountPermissions($force = false)
    {
        if (empty($this->disabledAccountSet)) {
            return;
        }
        if (!$force && self::$purgedDisabledInRequest) {
            return;
        }
        self::$purgedDisabledInRequest = true;
        $disabledList = array_keys($this->disabledAccountSet);
        try {
            $activeRows = DataValue::rowsToArray(
                $this->database()->table($this->table())
                    ->where('subject_type', 'user')
                    ->where('subject_key', 'in', $disabledList)
                    ->where('status', 1)
                    ->field('subject_key')
                    ->select()
            );
            if (empty($activeRows)) {
                return;
            }
            $subjectsToClear = [];
            foreach ($activeRows as $r) {
                $sk = isset($r['subject_key']) ? trim((string)$r['subject_key']) : '';
                if ($sk !== '') {
                    $subjectsToClear[$sk] = true;
                }
            }
            $subjects = array_keys($subjectsToClear);
            if (empty($subjects)) {
                return;
            }
            $actor = $this->currentActor();
            $this->database()->table($this->table())
                ->where('subject_type', 'user')
                ->where('subject_key', 'in', $subjects)
                ->where('feature_key', '<>', 'flowdesk.account.access')
                ->update([
                    'value_mode' => 'explicit',
                    'values_json' => '[]',
                    'allow_values_json' => '[]',
                    'deny_values_json' => '[]',
                    'status' => 0,
                    'updated_by' => $actor,
                ]);
            $gateway = $this->gateway();
            if ($gateway !== null) {
                foreach ($subjects as $sk) {
                    $gateway->clearAccountAccess($sk, $actor);
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal: disabled accounts are still excluded from list/options even if DB cleanup fails.
        }
    }

    private function valueList(array $row)
    {
        $value = DataValue::value($row, 'values_json', []);
        return is_array($value) ? $value : [];
    }

    /** Legacy single-field-value overwrite mode kept for backward compatibility. */
    private function adjustPermissionAccountsLegacy(array $payload, $featureKey)
    {
        $fieldKey = $this->stringValue($payload, 'adjust_field_key');
        $fieldValue = $this->stringValue($payload, 'adjust_field_value');
        $subjectKeys = $this->arrayValue($payload, 'adjust_subject_keys', []);
        $this->assertAllowedFieldValue($fieldKey, $fieldValue, $this->defaultScopeKey);

        $target = [];
        foreach ($subjectKeys as $subjectKey) {
            $target[] = $this->canonicalAccount($subjectKey);
        }
        $target = array_values(array_unique($target));

        $database = $this->database();
        $database->startTrans();
        try {
            $actor = $this->currentActor();
            $rows = $this->ruleRowsByField($featureKey, $fieldKey);
            $explicitBySubject = [];
            $allModeSubjects = [];
            foreach ($rows as $row) {
                $subjectKey = $this->stringValue($row, 'subject_key');
                $mode = $this->stringValue($row, 'value_mode', 'explicit');
                if ($subjectKey === '') {
                    continue;
                }
                if ($mode === 'all') {
                    $allModeSubjects[$subjectKey] = $row;
                    continue;
                }
                $values = DataValue::decodeJson(DataValue::value($row, 'values_json', []), []);
                if (in_array($fieldValue, array_map('strval', $values), true)) {
                    $explicitBySubject[$subjectKey] = $row;
                }
            }

            $changed = [];
            foreach ($target as $subjectKey) {
                if (isset($allModeSubjects[$subjectKey])) {
                    $row = $allModeSubjects[$subjectKey];
                    $deniedValues = array_values(array_filter(
                        DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), []),
                        function ($value) use ($fieldValue) {
                            return (string)$value !== (string)$fieldValue;
                        }
                    ));
                    $changed[] = $this->upsertPermissionRule(
                        $featureKey,
                        $subjectKey,
                        $fieldKey,
                        'all',
                        [],
                        $actor,
                        (int)DataValue::value($row, 'id', 0),
                        $deniedValues
                    );
                    continue;
                }
                $row = isset($explicitBySubject[$subjectKey]) ? $explicitBySubject[$subjectKey] : null;
                $values = $row ? DataValue::decodeJson(DataValue::value($row, 'values_json', []), []) : [];
                if (!in_array($fieldValue, array_map('strval', $values), true)) {
                    $values[] = $fieldValue;
                }
                $changed[] = $this->upsertPermissionRule(
                    $featureKey,
                    $subjectKey,
                    $fieldKey,
                    'explicit',
                    $values,
                    $actor
                );
            }
            foreach ($explicitBySubject as $subjectKey => $row) {
                if (in_array($subjectKey, $target, true)) {
                    continue;
                }
                $values = array_values(array_filter(DataValue::decodeJson(
                    DataValue::value($row, 'values_json', []),
                    []
                ), function ($value) use ($fieldValue) {
                    return (string)$value !== (string)$fieldValue;
                }));
                $changed[] = $this->upsertPermissionRule(
                    $featureKey,
                    $subjectKey,
                    $fieldKey,
                    'explicit',
                    $values,
                    $actor,
                    (int)DataValue::value($row, 'id', 0)
                );
            }
            foreach ($allModeSubjects as $subjectKey => $row) {
                if (in_array($subjectKey, $target, true)) {
                    continue;
                }
                $deniedValues = DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), []);
                if (!in_array($fieldValue, array_map('strval', $deniedValues), true)) {
                    $deniedValues[] = $fieldValue;
                }
                $changed[] = $this->upsertPermissionRule(
                    $featureKey,
                    $subjectKey,
                    $fieldKey,
                    'all',
                    [],
                    $actor,
                    (int)DataValue::value($row, 'id', 0),
                    $deniedValues
                );
            }
            $database->commit();
            return ['saved' => true, 'changed' => count($changed)];
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }
}
