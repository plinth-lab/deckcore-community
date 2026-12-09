<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\DataScope\DataScopeAccountDefaultScopeProviderInterface;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 账号权限编辑与初始化、字段值校验和权限表单序列化。
 *
 * @internal 仅由 PermissionManagementService 组合，共享宿主配置、事务连接及受保护字段扩展点。
 */
trait PermissionAccountEditor
{
    /** Creates one account's complete rule set and rejects duplicate initialization. */
    private function executeCreateAccountPermission(array $payload)
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $subjectKey = $this->canonicalAccount($this->stringValue($payload, 'subject_key'));
        if ($this->accountHasRules($featureKey, $subjectKey)) {
            throw new \InvalidArgumentException('账号已存在权限配置，请使用编辑');
        }
        return $this->saveAccountPermissionPayload($payload, $subjectKey);
    }

    /** Replaces one account's rule set in a transaction after full validation. */
    private function executeEditAccountPermission(array $payload)
    {
        $subjectKey = $this->canonicalAccount($this->stringValue($payload, 'subject_key'));
        return $this->saveAccountPermissionPayload($payload, $subjectKey);
    }

    /** Seeds missing configured accounts while preserving every existing account rule. */
    private function executeInitializeAccountPermissions(array $payload = [])
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $overwrite = DataValue::boolInt(DataValue::value($payload, 'overwrite', 0)) === 1;
        $fields = $this->allowedFieldItems($this->defaultScopeKey, true);
        $fieldKeys = [];
        foreach ($fields as $field) {
            $fieldKey = $this->stringValue($field, 'value', $this->stringValue($field, 'field_key'));
            if ($fieldKey !== '') {
                $fieldKeys[] = $fieldKey;
            }
        }

        $this->purgeDisabledAccountPermissions(true);
        $created = 0;
        $skipped = 0;
        $database = $this->database();
        $database->startTrans();
        try {
            $actor = $this->currentActor();
            $handledSubjects = [];
            foreach ($this->accountProvider->options([]) as $option) {
                if (!isset($option['value'])) {
                    continue;
                }
                $account = (string)$option['value'];
                if (isset($this->disabledAccountSet[$account])) {
                    continue;
                }
                $subjectKey = $this->canonicalAccount($account);
                if (isset($handledSubjects[$subjectKey])) {
                    continue;
                }
                $handledSubjects[$subjectKey] = true;
                if (!$overwrite && $this->accountHasRules($featureKey, $subjectKey)) {
                    $skipped++;
                    continue;
                }
                $defaults = $this->accountProvider instanceof DataScopeAccountDefaultScopeProviderInterface
                    ? $this->accountProvider->defaultScopeValues($account, $fieldKeys)
                    : [];
                foreach ($fields as $field) {
                    $fieldKey = $this->stringValue($field, 'value', $this->stringValue($field, 'field_key'));
                    if ($fieldKey === '') {
                        continue;
                    }
                    $default = array_key_exists($fieldKey, $defaults) ? $defaults[$fieldKey] : [];
                    $scope = $this->normalizeDefaultScope($default);
                    $all = $scope['mode'] === 'all';
                    $values = $scope['values'];
                    $deniedValues = $scope['denied_values'];
                    $this->assertAllowedRuleValues($fieldKey, $values, $field);
                    $this->assertAllowedRuleValues($fieldKey, $deniedValues, $field);
                    $this->upsertPermissionRule(
                        $featureKey,
                        $subjectKey,
                        $fieldKey,
                        $all
                        ? 'all' : 'explicit',
                        $values,
                        $actor,
                        0,
                        $deniedValues
                    );
                }
                $created++;
            }
            $database->commit();
            return [
                'saved' => true,
                'created' => $created,
                'skipped' => $skipped,
                'overwrite' => $overwrite,
            ];
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }

    private function accountPermissionPayload($subjectKey, $featureKey, $tableName)
    {
        // Only field keys are needed to build the edit payload; skip loading full option catalogs.
        $fields = $this->allowedFieldItems($tableName, false);
        $rules = $this->rulesBySubjectAndField($featureKey, $subjectKey);
        $subjectLabel = $subjectKey;
        foreach ($this->accountProvider->options([]) as $item) {
            if (isset($item['value']) && (string)$item['value'] === (string)$subjectKey && !empty($item['label'])) {
                $subjectLabel = (string)$item['label'];
                break;
            }
        }
        $payload = [
            'feature_key' => $featureKey,
            'subject_key' => $subjectKey,
            '__field_labels' => [
                'subject_key' => $subjectLabel,
            ],
            'role_tags' => [],
            'export_enabled' => 0,
            'export_allow_ai' => 0,
            'export_allow_sql' => 0,
            $this->exportScopeInputKey => [],
            'export_allowed_columns' => [],
            'export_approver' => 0,
            'export_approver_notify' => 0,
        ];
        $gateway = $this->gateway();
        foreach ($this->capabilityDefinitions() as $cap) {
            $payload['cap_' . $cap['key']] = 0;
        }
        if ($gateway !== null) {
            $payload['role_tags'] = $gateway->getUserTags($subjectKey);
            $grant = $gateway->getUserGrant($subjectKey);
            if (is_array($grant)) {
                $payload['export_enabled'] = !empty($grant['enabled']) ? 1 : 0;
                $payload['export_allow_ai'] = !empty($grant['allow_ai']) ? 1 : 0;
                $payload['export_allow_sql'] = !empty($grant['allow_sql']) ? 1 : 0;
                $payload['export_approver'] = !empty($grant['can_approve']) ? 1 : 0;
                $payload[$this->exportScopeInputKey] = isset($grant['allowed_scope_ids'])
                    && is_array($grant['allowed_scope_ids'])
                    ? array_values(array_map('strval', $grant['allowed_scope_ids']))
                    : [];
                $payload['export_allowed_columns'] = isset($grant['allowed_columns'])
                    && is_array($grant['allowed_columns'])
                    ? array_values(array_map('strval', $grant['allowed_columns'])) : [];
            }
            $canApprove = in_array('admin', $payload['role_tags'], true) || $payload['export_approver'] === 1;
            $payload['export_approver_notify'] = $canApprove && $gateway->isApproverNotifyEnabled($subjectKey) ? 1 : 0;
            $caps = $gateway->getUserCapabilities($subjectKey);
            foreach ($this->capabilityDefinitions() as $cap) {
                $ck = $cap['key'];
                $payload['cap_' . $ck] = !empty($caps[$ck]) ? 1 : 0;
            }
        }
        foreach ($fields as $field) {
            $fieldKey = $this->stringValue($field, 'value', $this->stringValue($field, 'field_key'));
            if ($fieldKey === '') {
                continue;
            }
            $rule = isset($rules[$fieldKey]) ? $rules[$fieldKey] : [];
            $mode = $this->stringValue($rule, 'value_mode', 'explicit');
            $payload[$this->allFieldKey($fieldKey)] = $mode === 'all' ? ['1'] : [];
            $payload[$this->valuesFieldKey($fieldKey)] = $mode === 'all'
                ? []
                : $this->decodeRuleValues($rule);
            $payload[$this->deniedFieldKey($fieldKey)] = DataValue::decodeJson(
                DataValue::value(
                    $rule,
                    'deny_values_json',
                    []
                ),
                []
            );
        }
        $parentField = isset($this->hierarchyConfig['parentField'])
            ? (string)$this->hierarchyConfig['parentField'] : '';
        $childField = isset($this->hierarchyConfig['childField']) ? (string)$this->hierarchyConfig['childField'] : '';
        if ($parentField !== '' && $childField !== '' && isset($rules[$parentField]) && !isset($rules[$childField])) {
            $parentMode = $this->stringValue($rules[$parentField], 'value_mode', 'explicit');
            $parentIds = $parentMode === 'all' ? [] : $this->decodeRuleValues($rules[$parentField]);
            if ($parentMode === 'all' || !empty($parentIds)) {
                $payload[$this->allFieldKey($childField)] = ['1'];
                $payload[$this->valuesFieldKey($childField)] = [];
                $payload[$this->deniedFieldKey($childField)] = [];
            } else {
                $payload[$this->allFieldKey($childField)] = [];
                $payload[$this->valuesFieldKey($childField)] = [];
                $payload[$this->deniedFieldKey($childField)] = [];
            }
        }
        return $payload;
    }

    private function saveAccountPermissionPayload(array $payload, $subjectKey)
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $fields = $this->allowedFieldItems($this->defaultScopeKey, true);
        $database = $this->database();
        $database->startTrans();
        try {
            $actor = $this->currentActor();
            $saved = [];
            foreach ($fields as $field) {
                $fieldKey = $this->stringValue($field, 'value', $this->stringValue($field, 'field_key'));
                if ($fieldKey === '') {
                    continue;
                }
                $all = $this->fieldAllChecked($payload, $fieldKey);
                $rawValues = $this->arrayValue($payload, $this->valuesFieldKey($fieldKey), []);
                $deniedValues = $all ? $this->arrayValue($payload, $this->deniedFieldKey($fieldKey), []) : [];
                if ($all && $rawValues) {
                    throw new \InvalidArgumentException($this->stringValue($field, 'label', $fieldKey)
                        . ' 不能同时选择不限制和具体权限值');
                }
                $values = $all ? [] : $rawValues;
                $this->assertAllowedRuleValues($fieldKey, $values, $field);
                $this->assertAllowedRuleValues($fieldKey, $deniedValues, $field);
                $saved[] = $this->upsertPermissionRule(
                    $featureKey,
                    $subjectKey,
                    $fieldKey,
                    $all
                    ? 'all' : 'explicit',
                    $values,
                    $actor,
                    0,
                    $deniedValues
                );
            }
            $gateway = $this->gateway();
            if ($gateway !== null) {
                $tags = $this->normalizeValues(isset($payload['role_tags']) ? $payload['role_tags'] : []);
                $exportEnabled = !empty($payload['export_enabled']) && $payload['export_enabled'] !== '0';
                $exportAllowAi = $exportEnabled && !empty($payload['export_allow_ai'])
                    && $payload['export_allow_ai'] !== '0';
                $exportAllowSql = $exportEnabled && !empty($payload['export_allow_sql'])
                    && $payload['export_allow_sql'] !== '0';
                $exportApprover = !empty($payload['export_approver']) && $payload['export_approver'] !== '0';
                $rawScopeIds = isset($payload[$this->exportScopeInputKey])
                    ? $payload[$this->exportScopeInputKey]
                    : (isset($payload['export_scope_ids']) ? $payload['export_scope_ids'] : []);
                $exportMothers = $this->normalizeValues($rawScopeIds);
                $exportColumns = $this->normalizeValues(isset($payload['export_allowed_columns'])
                    ? $payload['export_allowed_columns'] : []);
                $canApprove = in_array('admin', $tags, true) || $exportApprover;
                $approverNotify = $canApprove && !empty($payload['export_approver_notify'])
                    && $payload['export_approver_notify'] !== '0';
                $capabilities = [];
                foreach ($this->capabilityDefinitions() as $cap) {
                    $ck = $cap['key'];
                    $field = 'cap_' . $ck;
                    $capabilities[$ck] = !empty($payload[$field]) && $payload[$field] !== '0';
                }
                $gateway->saveUserConfig(
                    $subjectKey,
                    $tags,
                    [
                        'enabled' => $exportEnabled,
                        'allow_ai' => $exportAllowAi,
                        'allow_sql' => $exportAllowSql,
                        'can_approve' => $exportApprover,
                        'allowed_scope_ids' => $exportMothers,
                        'allowed_columns' => $exportColumns,
                    ],
                    $actor,
                    $capabilities
                );
                $gateway->setApproverNotify($subjectKey, $approverNotify, $actor);
            }
            $database->commit();
            return ['saved' => true, 'subject_key' => $subjectKey, 'rules' => count($saved)];
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }

    private function normalizeDefaultScope($default)
    {
        if ($default === true) {
            return ['mode' => 'all', 'values' => [], 'denied_values' => []];
        }
        if (!is_array($default)) {
            return ['mode' => 'explicit', 'values' => [], 'denied_values' => []];
        }
        if (isset($default['mode']) || isset($default['values']) || isset($default['deny_values'])) {
            $mode = isset($default['mode']) && (string)$default['mode'] === 'all' ? 'all' : 'explicit';
            return [
                'mode' => $mode,
                'values' => $mode === 'all'
                    ? [] : $this->normalizeValues(isset($default['values']) ? $default['values'] : []),
                'denied_values'
                    => $this->normalizeValues(isset($default['deny_values']) ? $default['deny_values'] : []),
            ];
        }
        return ['mode' => 'explicit', 'values' => $this->normalizeValues($default), 'denied_values' => []];
    }

    private function normalizeValues($values)
    {
        if (!is_array($values)) {
            $values = $values === null || $values === '' ? [] : [$values];
        }
        return array_values(array_unique(array_filter(array_map(function ($value) {
            return trim((string)$value);
        }, $values), 'strlen')));
    }

    private function canonicalAccount($account)
    {
        $account = trim((string)$account);
        if (isset($this->disabledAccountSet[$account])) {
            throw new \InvalidArgumentException('该 AUC 账号已停用，不允许配置权限');
        }
        $this->accountProvider->assertExists($account);
        $subjectKey = trim((string)$this->accountProvider->permissionAccount($account));
        if ($subjectKey === '') {
            throw new \InvalidArgumentException('账号映射后的权限主体不能为空');
        }
        if (isset($this->disabledAccountSet[$subjectKey])) {
            throw new \InvalidArgumentException('该 AUC 账号已停用，不允许配置权限');
        }
        return $subjectKey;
    }

    private function fieldAllChecked(array $payload, $fieldKey)
    {
        $value = DataValue::value($payload, $this->allFieldKey($fieldKey), []);
        if (is_array($value)) {
            return in_array('1', array_map('strval', $value), true);
        }
        return in_array(strtolower((string)$value), ['1', 'true', 'on', 'yes'], true);
    }

    private function assertAllowedRuleValues($fieldKey, array $values, array $field)
    {
        $allowed = [];
        foreach ($this->flattenOptionItems(isset($field['children']) && is_array($field['children'])
            ? $field['children'] : []) as $item) {
            if (isset($item['value'])) {
                $allowed[(string)$item['value']] = true;
            }
        }
        if (!$allowed) {
            if ($values) {
                throw new \InvalidArgumentException('权限字段 ' . $fieldKey . ' 没有可选值，不能保存具体权限值');
            }
            return;
        }
        foreach ($values as $value) {
            if (!isset($allowed[(string)$value])) {
                throw new \InvalidArgumentException('权限字段 ' . $fieldKey . ' 包含无效值：' . (string)$value);
            }
        }
    }

    private function assertAllowedFieldValue($fieldKey, $fieldValue, $tableName)
    {
        if ($fieldKey === '' || $fieldValue === '') {
            throw new \InvalidArgumentException('请选择权限字段和值');
        }
        foreach ($this->allowedFieldItems($tableName, true) as $field) {
            $candidate = $this->stringValue($field, 'value', $this->stringValue($field, 'field_key'));
            if ($candidate !== $fieldKey) {
                continue;
            }
            $this->assertAllowedRuleValues($fieldKey, [$fieldValue], $field);
            return;
        }
        throw new \InvalidArgumentException('权限字段不可配置：' . $fieldKey);
    }

    private function flattenOptionItems(array $items)
    {
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $result[] = $item;
            if (isset($item['children']) && is_array($item['children'])) {
                $result = array_merge($result, $this->flattenOptionItems($item['children']));
            }
        }
        return $result;
    }

    private function allFieldKey($fieldKey)
    {
        return 'scope_all__' . (string)$fieldKey;
    }

    private function valuesFieldKey($fieldKey)
    {
        return 'scope_values__' . (string)$fieldKey;
    }

    private function deniedFieldKey($fieldKey)
    {
        return 'scope_denied__' . (string)$fieldKey;
    }

    private function accountHasRules($featureKey, $subjectKey)
    {
        return !empty($this->rulesBySubjectAndField($featureKey, $subjectKey));
    }

    private function ruleRowsByField($featureKey, $fieldKey)
    {
        $query = $this->database()->table($this->table())
            ->where('feature_key', (string)$featureKey)
            ->where('field_key', (string)$fieldKey)
            ->where('subject_type', 'user')
            ->where('status', 1);
        return DataValue::rowsToArray($query->select());
    }

    private function rulesBySubjectAndField($featureKey, $subjectKey)
    {
        $query = $this->database()->table($this->table())
            ->where('feature_key', (string)$featureKey)
            ->where('subject_type', 'user')
            ->where('subject_key', (string)$subjectKey)
            ->where('status', 1);
        $rows = DataValue::rowsToArray($query->select());
        $rules = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $fieldKey = $this->stringValue($row, 'field_key', $this->stringValue($row, 'dimension_key'));
            if ($fieldKey !== '') {
                $rules[$fieldKey] = $row;
            }
        }
        return $rules;
    }
}
