<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 批量增减维度、角色及导出权限，保留旧版单值调整协议。
 *
 * @internal 仅由 PermissionManagementService 组合，共享宿主配置、事务连接及受保护字段扩展点。
 */
trait PermissionAccountAdjustment
{
    /**
     * Batch incremental permission adjustment by action (dimensions/role tags/export access) or legacy single-
     * value mode.
     */
    private function executeAdjustPermissionAccounts(array $payload)
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $action = $this->stringValue($payload, 'adjust_action');
        if ($action === '') {
            return $this->adjustPermissionAccountsLegacy($payload, $featureKey);
        }

        $subjectKeys = $this->parseFilterList(
            isset($payload['adjust_subject_keys'])
            ? $payload['adjust_subject_keys'] : [],
            true
        );
        $target = [];
        foreach ($subjectKeys as $subjectKey) {
            $target[] = $this->canonicalAccount($subjectKey);
        }
        $target = array_values(array_unique($target));
        if (empty($target)) {
            throw new \InvalidArgumentException('请至少选择一个目标账号');
        }

        $dimensionMap = $this->dimensionActions;
        $parentField = isset($this->hierarchyConfig['parentField'])
            ? (string)$this->hierarchyConfig['parentField'] : '';
        $childField = isset($this->hierarchyConfig['childField']) ? (string)$this->hierarchyConfig['childField'] : '';

        $database = $this->database();
        $database->startTrans();
        try {
            $actor = $this->currentActor();
            $changed = 0;

            if (isset($dimensionMap[$action])) {
                $cfg = $dimensionMap[$action];
                $fieldKey = (string)$cfg['field'];
                $op = (string)$cfg['op'];
                $inputKey = (string)$cfg['input'];
                $cfgLabel = isset($cfg['label']) ? (string)$cfg['label'] : $fieldKey;
                $values = $this->normalizeValues(isset($payload[$inputKey]) ? $payload[$inputKey] : []);
                if (empty($values)) {
                    throw new \InvalidArgumentException('请至少选择一个' . $cfgLabel);
                }
                $fieldCatalog = null;
                foreach ($this->allowedFieldItems($this->defaultScopeKey, true) as $item) {
                    $k = $this->stringValue($item, 'value', $this->stringValue($item, 'field_key'));
                    if ($k === $fieldKey) {
                        $fieldCatalog = $item;
                        break;
                    }
                }
                if ($fieldCatalog !== null) {
                    $this->assertAllowedRuleValues($fieldKey, $values, $fieldCatalog);
                }

                $existingRows = [];
                foreach ($this->ruleRowsByField($featureKey, $fieldKey) as $row) {
                    $sk = $this->stringValue($row, 'subject_key');
                    if ($sk !== '') {
                        $existingRows[$sk] = $row;
                    }
                }
                $childValues = ($parentField !== '' && $childField !== '' && $fieldKey === $parentField)
                    ? $this->childrenForParentValues($values)
                    : [];
                $existingChildRows = [];
                if (!empty($childValues)) {
                    foreach ($this->ruleRowsByField($featureKey, $childField) as $row) {
                        $sk = $this->stringValue($row, 'subject_key');
                        if ($sk !== '') {
                            $existingChildRows[$sk] = $row;
                        }
                    }
                }
                $parentByChild = ($parentField !== '' && $childField !== '' && $fieldKey === $childField)
                    ? $this->parentsByChildValues($values)
                    : [];
                $affectedParents = (!empty($parentByChild))
                    ? array_values(array_unique(array_filter(array_values($parentByChild), 'strlen')))
                    : [];
                $existingParentRows = [];
                if (!empty($affectedParents)) {
                    foreach ($this->ruleRowsByField($featureKey, $parentField) as $row) {
                        $sk = $this->stringValue($row, 'subject_key');
                        if ($sk !== '') {
                            $existingParentRows[$sk] = $row;
                        }
                    }
                }

                foreach ($target as $subjectKey) {
                    $row = isset($existingRows[$subjectKey]) ? $existingRows[$subjectKey] : null;
                    $mode = $row ? $this->stringValue($row, 'value_mode', 'explicit') : 'explicit';
                    $rowId = $row ? (int)DataValue::value($row, 'id', 0) : 0;
                    $nextValues = [];

                    if ($mode === 'all') {
                        $denied = $this->normalizeValues(DataValue::decodeJson(
                            DataValue::value(
                                $row,
                                'deny_values_json',
                                []
                            ),
                            []
                        ));
                        $denied = $op === 'add'
                            ? array_values(array_diff($denied, $values))
                            : array_values(array_unique(array_merge($denied, $values)));
                        $this->upsertPermissionRule(
                            $featureKey,
                            $subjectKey,
                            $fieldKey,
                            'all',
                            [],
                            $actor,
                            $rowId,
                            $denied
                        );
                    } else {
                        $curValues = $row ? $this->normalizeValues($this->decodeRuleValues($row)) : [];
                        $nextValues = $op === 'add'
                            ? array_values(array_unique(array_merge($curValues, $values)))
                            : array_values(array_diff($curValues, $values));
                        $this->upsertPermissionRule(
                            $featureKey,
                            $subjectKey,
                            $fieldKey,
                            'explicit',
                            $nextValues,
                            $actor,
                            $rowId
                        );
                    }

                    if (!empty($childValues) && $childField !== '') {
                        $childRow = isset($existingChildRows[$subjectKey]) ? $existingChildRows[$subjectKey] : null;
                        $childMode = $childRow ? $this->stringValue($childRow, 'value_mode', 'explicit') : 'all';
                        $childRowId = $childRow ? (int)DataValue::value($childRow, 'id', 0) : 0;
                        if ($childMode === 'all') {
                            $childDenied = $childRow
                                ? $this->normalizeValues(DataValue::decodeJson(
                                    DataValue::value(
                                        $childRow,
                                        'deny_values_json',
                                        []
                                    ),
                                    []
                                ))
                                : [];
                            if ($op === 'add' && !empty($childDenied)) {
                                $childDenied = array_values(array_diff($childDenied, $childValues));
                            }
                            $this->upsertPermissionRule(
                                $featureKey,
                                $subjectKey,
                                $childField,
                                'all',
                                [],
                                $actor,
                                $childRowId,
                                $childDenied
                            );
                        } else {
                            $curChildren = $childRow ? $this->normalizeValues($this->decodeRuleValues($childRow)) : [];
                            $nextChildren = $op === 'add'
                                ? array_values(array_unique(array_merge($curChildren, $childValues)))
                                : array_values(array_diff($curChildren, $childValues));
                            $this->upsertPermissionRule(
                                $featureKey,
                                $subjectKey,
                                $childField,
                                'explicit',
                                $nextChildren,
                                $actor,
                                $childRowId
                            );
                        }
                    }

                    if (!empty($affectedParents) && $parentField !== '') {
                        $pRow = isset($existingParentRows[$subjectKey]) ? $existingParentRows[$subjectKey] : null;
                        $pMode = $pRow ? $this->stringValue($pRow, 'value_mode', 'explicit') : 'explicit';
                        $pRowId = $pRow ? (int)DataValue::value($pRow, 'id', 0) : 0;
                        if ($op === 'add') {
                            if ($pMode === 'all') {
                                $pDenied = $this->normalizeValues(DataValue::decodeJson(
                                    DataValue::value(
                                        $pRow,
                                        'deny_values_json',
                                        []
                                    ),
                                    []
                                ));
                                $nextPDenied = array_values(array_diff($pDenied, $affectedParents));
                                if ($nextPDenied !== $pDenied) {
                                    $this->upsertPermissionRule(
                                        $featureKey,
                                        $subjectKey,
                                        $parentField,
                                        'all',
                                        [],
                                        $actor,
                                        $pRowId,
                                        $nextPDenied
                                    );
                                }
                            } else {
                                $curParents = $pRow ? $this->normalizeValues($this->decodeRuleValues($pRow)) : [];
                                $nextParents = array_values(array_unique(array_merge($curParents, $affectedParents)));
                                if ($nextParents !== $curParents) {
                                    $this->upsertPermissionRule(
                                        $featureKey,
                                        $subjectKey,
                                        $parentField,
                                        'explicit',
                                        $nextParents,
                                        $actor,
                                        $pRowId
                                    );
                                }
                            }
                        } elseif ($mode !== 'all' && $pMode !== 'all') {
                            $remainingParentMap = $this->parentsByChildValues($nextValues);
                            $remainingParents = array_flip(
                                array_values(array_unique(array_filter(array_values($remainingParentMap), 'strlen')))
                            );
                            $parentsToDrop = [];
                            foreach ($affectedParents as $pid) {
                                if (!isset($remainingParents[$pid])) {
                                    $parentsToDrop[] = $pid;
                                }
                            }
                            if (!empty($parentsToDrop)) {
                                $curParents = $pRow ? $this->normalizeValues($this->decodeRuleValues($pRow)) : [];
                                $nextParents = array_values(array_diff($curParents, $parentsToDrop));
                                if ($nextParents !== $curParents) {
                                    $this->upsertPermissionRule(
                                        $featureKey,
                                        $subjectKey,
                                        $parentField,
                                        'explicit',
                                        $nextParents,
                                        $actor,
                                        $pRowId
                                    );
                                }
                            }
                        }
                    }
                    $changed++;
                }
            } elseif ($action === 'add_role_tags' || $action === 'remove_role_tags') {
                $gateway = $this->requireGateway();
                $deltaTags = $this->normalizeValues(isset($payload['adjust_role_tags'])
                    ? $payload['adjust_role_tags'] : []);
                $allowedKeys = array_column($gateway->availableRoleTags(), 'key');
                $deltaTags = array_values(array_intersect($deltaTags, $allowedKeys));
                if (empty($deltaTags)) {
                    throw new \InvalidArgumentException('请至少选择一个角色标签');
                }
                foreach ($target as $subjectKey) {
                    $curTags = $gateway->getUserTags($subjectKey);
                    $curGrant = $gateway->getUserGrant($subjectKey);
                    $curGrant = is_array($curGrant) ? $curGrant : [];
                    $curNotify = $gateway->isApproverNotifyEnabled($subjectKey);

                    $nextTags = $action === 'add_role_tags'
                        ? array_values(array_unique(array_merge($curTags, $deltaTags)))
                        : array_values(array_diff($curTags, $deltaTags));
                    $canApprove = in_array('admin', $nextTags, true) || !empty($curGrant['can_approve']);
                    $nextNotify = $canApprove ? $curNotify : false;

                    $gateway->saveUserConfig($subjectKey, $nextTags, $curGrant, $actor);
                    if ($nextNotify !== $curNotify) {
                        $gateway->setApproverNotify($subjectKey, $nextNotify, $actor);
                    }
                    $this->writePermissionAudit(
                        [
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'role_tags' => $curTags, 'approver_notify'
                            => $curNotify],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'role_tags'
                            => $nextTags, 'approver_notify' => $nextNotify],
                    ],
                        $actor
                    );
                    $changed++;
                }
            } elseif ($action === 'grant_export' || $action === 'revoke_export') {
                $gateway = $this->requireGateway();
                $allowedCaps = ['enabled', 'allow_ai', 'allow_sql', 'can_approve', 'approver_notify'];
                $caps = array_values(array_intersect(
                    $this->normalizeValues(isset($payload['adjust_export_caps']) ? $payload['adjust_export_caps'] : []),
                    $allowedCaps
                ));
                if (empty($caps)) {
                    throw new \InvalidArgumentException('请至少选择一个导出权限项');
                }
                foreach ($target as $subjectKey) {
                    $curTags = $gateway->getUserTags($subjectKey);
                    $curGrant = $gateway->getUserGrant($subjectKey);
                    $nextGrant = is_array($curGrant) ? $curGrant : [
                        'enabled' => false,
                        'allow_ai' => false,
                        'allow_sql' => false,
                        'can_approve' => false,
                        'allowed_columns' => [],
                    ];
                    $curNotify = $gateway->isApproverNotifyEnabled($subjectKey);
                    $nextNotify = $curNotify;

                    if ($action === 'grant_export') {
                        if (in_array('enabled', $caps, true)) {
                            $nextGrant['enabled'] = true;
                        }
                        if (in_array('allow_ai', $caps, true)) {
                            $nextGrant['enabled'] = true;
                            $nextGrant['allow_ai'] = true;
                        }
                        if (in_array('allow_sql', $caps, true)) {
                            $nextGrant['enabled'] = true;
                            $nextGrant['allow_sql'] = true;
                        }
                        if (in_array('can_approve', $caps, true)) {
                            $nextGrant['can_approve'] = true;
                        }
                        $canApprove = in_array('admin', $curTags, true) || !empty($nextGrant['can_approve']);
                        if (in_array('approver_notify', $caps, true) && $canApprove) {
                            $nextNotify = true;
                        }
                    } else {
                        if (in_array('enabled', $caps, true)) {
                            $nextGrant['enabled'] = false;
                            $nextGrant['allow_ai'] = false;
                            $nextGrant['allow_sql'] = false;
                        }
                        if (in_array('allow_ai', $caps, true)) {
                            $nextGrant['allow_ai'] = false;
                        }
                        if (in_array('allow_sql', $caps, true)) {
                            $nextGrant['allow_sql'] = false;
                        }
                        if (in_array('can_approve', $caps, true)) {
                            $nextGrant['can_approve'] = false;
                        }
                        $canApprove = in_array('admin', $curTags, true) || !empty($nextGrant['can_approve']);
                        if (in_array('approver_notify', $caps, true) || !$canApprove) {
                            $nextNotify = false;
                        }
                    }

                    $gateway->saveUserConfig($subjectKey, $curTags, $nextGrant, $actor);
                    $gateway->setApproverNotify($subjectKey, $nextNotify, $actor);
                    $this->writePermissionAudit(
                        [
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'export_grant' => $curGrant, 'approver_notify'
                            => $curNotify],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'export_grant'
                            => $nextGrant, 'approver_notify' => $nextNotify],
                    ],
                        $actor
                    );
                    $changed++;
                }
            } elseif ($action === 'grant_capability' || $action === 'revoke_capability') {
                $gateway = $this->requireGateway();
                $allowedCapKeys = array_column($gateway->availableCapabilities(), 'key');
                $selectedCaps = array_values(array_intersect(
                    $this->normalizeValues(isset($payload['adjust_capabilities'])
                        ? $payload['adjust_capabilities'] : []),
                    $allowedCapKeys
                ));
                if (empty($selectedCaps)) {
                    throw new \InvalidArgumentException('请至少选择一个敏感权限项');
                }
                foreach ($target as $subjectKey) {
                    $curCaps = $gateway->getUserCapabilities($subjectKey);
                    $nextCaps = $curCaps;
                    foreach ($selectedCaps as $capKey) {
                        $nextCaps[$capKey] = ($action === 'grant_capability');
                    }
                    $gateway->saveUserCapabilities($subjectKey, $nextCaps, $actor);
                    $this->writePermissionAudit(
                        [
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'capabilities' => $curCaps],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'capabilities' => $nextCaps],
                    ],
                        $actor
                    );
                    $changed++;
                }
            } else {
                throw new \InvalidArgumentException('不支持的调整行为：' . $action);
            }

            $database->commit();
            return ['saved' => true, 'changed' => $changed, 'action' => $action];
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }

    private function childrenForParentValues(array $parentValues)
    {
        $resolver = isset($this->hierarchyConfig['childrenForParentsResolver'])
            && is_callable($this->hierarchyConfig['childrenForParentsResolver'])
            ? $this->hierarchyConfig['childrenForParentsResolver']
            : null;
        if ($resolver === null) {
            return [];
        }
        try {
            $result = call_user_func($resolver, $this->normalizeValues($parentValues));
            return is_array($result) ? $this->normalizeValues($result) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return array<string, string> */
    private function parentsByChildValues(array $childValues)
    {
        $resolver = isset($this->hierarchyConfig['parentsForChildrenResolver'])
            && is_callable($this->hierarchyConfig['parentsForChildrenResolver'])
            ? $this->hierarchyConfig['parentsForChildrenResolver']
            : null;
        if ($resolver === null) {
            return [];
        }
        try {
            $result = call_user_func($resolver, $this->normalizeValues($childValues));
            return is_array($result) ? $result : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
