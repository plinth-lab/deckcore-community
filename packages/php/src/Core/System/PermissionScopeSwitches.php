<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 审批与导出开关联动确认、有效能力和层级范围摘要。
 *
 * @internal 仅由 PermissionManagementService 组合，共享宿主配置、事务连接及受保护字段扩展点。
 */
trait PermissionScopeSwitches
{
    /**
     * 列表内联切换单个权限开关；若涉及父子/审批联动且未确认，返回 needsConfirm 供前端弹窗确认后自动联动保存。
     */
    private function executeTogglePermissionSwitch(array $payload)
    {
        $gateway = $this->requireGateway();
        $subjectKey = trim($this->stringValue($payload, 'subject_key'));
        if ($subjectKey === '') {
            throw new \InvalidArgumentException('缺少账号标识');
        }
        if (isset($this->disabledAccountSet[$subjectKey])) {
            throw new \InvalidArgumentException('停用账号不可修改权限');
        }

        $switchLabels = [
            'export_enabled' => '数据导出',
            'export_allow_ai' => 'AI 取数',
            'export_allow_sql' => 'SQL 视图',
            'export_approver' => '可审批',
            'export_approver_notify' => '审批通知',
        ];
        foreach ($this->capabilityDefinitions() as $cap) {
            $switchLabels['cap_' . $cap['key']] = isset($cap['short']) && $cap['short'] !== ''
                ? (string)$cap['short']
                : (string)$cap['label'];
        }

        $curTags = $gateway->getUserTags($subjectKey);
        $isAdmin = in_array('admin', $curTags, true);
        $isTech = in_array('tech', $curTags, true);
        $curGrant = $gateway->getUserGrant($subjectKey);
        $curNotify = $gateway->isApproverNotifyEnabled($subjectKey);
        $curCaps = $gateway->getUserCapabilities($subjectKey);
        $curEffective = $this->resolveEffectivePermissionSwitches($curTags, $curGrant, $curNotify, $curCaps);

        $field = trim($this->stringValue($payload, '__fd_cell_field', $this->stringValue($payload, 'field')));
        if ($field === '') {
            $changedFields = [];
            foreach (array_keys($switchLabels) as $candidateKey) {
                if (!array_key_exists($candidateKey, $payload)) {
                    continue;
                }
                $candidateVal = DataValue::boolInt($payload[$candidateKey]) === 1 ? 1 : 0;
                $currentVal = !empty($curEffective[$candidateKey]) ? 1 : 0;
                if ($candidateVal !== $currentVal) {
                    $changedFields[] = $candidateKey;
                }
            }
            if (count($changedFields) === 1) {
                $field = $changedFields[0];
            } elseif (count($changedFields) === 0) {
                throw new \InvalidArgumentException('权限开关状态未发生变化，请刷新页面后重试');
            } else {
                throw new \InvalidArgumentException('无法识别本次切换的权限开关，请刷新页面后重试');
            }
        }
        if (!isset($switchLabels[$field])) {
            throw new \InvalidArgumentException('不支持的权限开关字段：' . $field);
        }
        $rawVal = array_key_exists('__fd_cell_value', $payload)
            ? $payload['__fd_cell_value']
            : (array_key_exists($field, $payload) ? $payload[$field] : 0);
        $nextVal = DataValue::boolInt($rawVal) === 1 ? 1 : 0;
        $hasServerConfirmClient = array_key_exists('__fd_confirmed', $payload);
        $confirmed = $hasServerConfirmClient && DataValue::boolInt($payload['__fd_confirmed']) === 1;

        if ($nextVal === 0 && $isAdmin && $field !== 'export_approver_notify') {
            throw new \InvalidArgumentException('该账号拥有「管理员」角色，默认具备「' . $switchLabels[$field]
                . '」权限；如需关闭，请先在编辑中取消管理员角色。');
        }
        if ($nextVal === 0 && $isTech && $field === 'export_allow_sql' && !empty($curEffective['export_enabled'])) {
            throw new \InvalidArgumentException('该账号拥有「后台开发」角色，在开通数据导出时默认具备「SQL 视图」权限；如需关闭，请先取消后台开发角色或关闭「数据导出」。');
        }

        $linkedNotes = [];
        $nextGrant = is_array($curGrant) ? $curGrant : [
            'enabled' => false,
            'allow_ai' => false,
            'allow_sql' => false,
            'can_approve' => false,
            'allowed_columns' => [],
        ];
        $nextNotify = $curNotify;
        $nextCaps = $curCaps;
        $isExportField = strpos($field, 'export_') === 0;

        if ($isExportField) {
            if ($field === 'export_enabled') {
                if ($nextVal === 1) {
                    $nextGrant['enabled'] = true;
                    if ($isTech && empty($curEffective['export_allow_sql'])) {
                        $linkedNotes[] = '生效「SQL 视图」（后台开发角色默认）';
                    }
                } else {
                    if (!empty($curEffective['export_allow_ai'])) {
                        $linkedNotes[] = '关闭「AI 取数」';
                    }
                    if (!empty($curEffective['export_allow_sql'])) {
                        $linkedNotes[] = '关闭「SQL 视图」';
                    }
                    $nextGrant['enabled'] = false;
                    $nextGrant['allow_ai'] = false;
                    $nextGrant['allow_sql'] = false;
                }
            } elseif ($field === 'export_allow_ai') {
                if ($nextVal === 1) {
                    if (empty($curEffective['export_enabled'])) {
                        $linkedNotes[] = '开启「数据导出」';
                        if ($isTech) {
                            $linkedNotes[] = '生效「SQL 视图」（后台开发角色默认）';
                        }
                    }
                    $nextGrant['enabled'] = true;
                    $nextGrant['allow_ai'] = true;
                } else {
                    $nextGrant['allow_ai'] = false;
                }
            } elseif ($field === 'export_allow_sql') {
                if ($nextVal === 1) {
                    if (empty($curEffective['export_enabled'])) {
                        $linkedNotes[] = '开启「数据导出」';
                    }
                    $nextGrant['enabled'] = true;
                    $nextGrant['allow_sql'] = true;
                } else {
                    $nextGrant['allow_sql'] = false;
                }
            } elseif ($field === 'export_approver') {
                if ($nextVal === 1) {
                    $nextGrant['can_approve'] = true;
                } else {
                    if (!$isAdmin && $curNotify) {
                        $linkedNotes[] = '关闭「审批通知」';
                    }
                    $nextGrant['can_approve'] = false;
                    if (!$isAdmin) {
                        $nextNotify = false;
                    }
                }
            } elseif ($field === 'export_approver_notify') {
                if ($nextVal === 1) {
                    if (empty($curEffective['export_approver'])) {
                        $linkedNotes[] = '开启「可审批」';
                        $nextGrant['can_approve'] = true;
                    }
                    $nextNotify = true;
                } else {
                    $nextNotify = false;
                }
            }
        } else {
            $capKey = substr($field, 4);
            $nextCaps[$capKey] = ($nextVal === 1);
        }

        $subjectLabel = $this->stringValue($payload, 'subject_label', $subjectKey);
        $actionVerb = $nextVal === 1 ? '开启' : '关闭';
        if (!empty($linkedNotes) && !$confirmed) {
            if (!$hasServerConfirmClient) {
                throw new \InvalidArgumentException('该操作将自动联动' . implode('、', $linkedNotes) . '，请刷新页面后重试以确认联动变更。');
            }
            return [
                'needsConfirm' => true,
                'confirmTitle' => '权限联动确认',
                'confirmMessage' => '为「' . $subjectLabel . '」' . $actionVerb . '「' . $switchLabels[$field]
                    . '」将自动联动' . implode('、', $linkedNotes) . '，确定继续吗？',
            ];
        }

        $actor = $this->currentActor();
        if ($isExportField) {
            $gateway->saveUserConfig($subjectKey, $curTags, $nextGrant, $actor);
            $gateway->setApproverNotify($subjectKey, $nextNotify, $actor);
        } else {
            $gateway->saveUserCapabilities($subjectKey, $nextCaps, $actor);
        }

        $afterGrant = $gateway->getUserGrant($subjectKey);
        $afterNotify = $gateway->isApproverNotifyEnabled($subjectKey);
        $afterCaps = $gateway->getUserCapabilities($subjectKey);
        $afterEffective = $this->resolveEffectivePermissionSwitches($curTags, $afterGrant, $afterNotify, $afterCaps);

        $this->writePermissionAudit(
            [
            'result' => ['saved' => true, 'action' => 'toggle_switch'],
            'before' => [
                'subject_key' => $subjectKey,
                'field' => $field,
                'switches' => $curEffective,
            ],
            'after' => [
                'subject_key' => $subjectKey,
                'field' => $field,
                'value' => $nextVal,
                'linked' => $linkedNotes,
                'switches' => $afterEffective,
            ],
        ],
            $actor
        );

        $updatedAt = date('Y-m-d H:i:s');
        $rowPatch = $afterEffective;
        $rowPatch['updated_at'] = $updatedAt;

        $successMsg = '已' . $actionVerb . '「' . $switchLabels[$field] . '」';
        if (!empty($linkedNotes)) {
            $successMsg .= '（已联动' . implode('、', $linkedNotes) . '）';
        }

        return [
            'saved' => true,
            'row' => $rowPatch,
            'actionResponse' => [
                'successMessage' => $successMsg,
            ],
        ];
    }

    private function capabilityDefinitions()
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            return [];
        }
        $defs = [];
        foreach ($gateway->availableCapabilities() as $cap) {
            if (!is_array($cap) || empty($cap['key'])) {
                continue;
            }
            $defs[] = [
                'key' => (string)$cap['key'],
                'label' => isset($cap['label']) ? (string)$cap['label'] : (string)$cap['key'],
                'short' => isset($cap['short'])
                    ? (string)$cap['short'] : (isset($cap['label']) ? (string)$cap['label'] : (string)$cap['key']),
            ];
        }
        return $defs;
    }

    private function resolveEffectivePermissionSwitches(array $userTags, $grant, $notifyEnabled, array $caps)
    {
        $grantArr = is_array($grant) ? $grant : [];
        $isAdmin = in_array('admin', $userTags, true);
        $isTech = in_array('tech', $userTags, true);
        $exportEnabled = $isAdmin || !empty($grantArr['enabled']);
        $exportAllowAi = $isAdmin || ($exportEnabled && !empty($grantArr['allow_ai']));
        $exportAllowSql = $isAdmin || ($exportEnabled && ($isTech || !empty($grantArr['allow_sql'])));
        $exportApprover = $isAdmin || !empty($grantArr['can_approve']);
        $exportApproverNotify = $exportApprover && !empty($notifyEnabled);

        $switches = [
            'export_enabled' => $exportEnabled ? 1 : 0,
            'export_allow_ai' => $exportAllowAi ? 1 : 0,
            'export_allow_sql' => $exportAllowSql ? 1 : 0,
            'export_approver' => $exportApprover ? 1 : 0,
            'export_approver_notify' => $exportApproverNotify ? 1 : 0,
        ];
        foreach ($this->capabilityDefinitions() as $cap) {
            $ck = $cap['key'];
            $switches['cap_' . $ck] = ($isAdmin || !empty($caps[$ck])) ? 1 : 0;
        }
        return $switches;
    }

    /**
     * @param array|null $parentFieldMeta
     * @param array|null $childFieldMeta
     * @param array $activeHierarchyTree
     * @return array{kind:string,count:int}
     */
    private function analyzeHierarchyScopeSummary($parentFieldMeta, $childFieldMeta, array $activeHierarchyTree = [])
    {
        $pMode = is_array($parentFieldMeta) && isset($parentFieldMeta['mode'])
            ? (string)$parentFieldMeta['mode'] : 'explicit';
        $pValues = is_array($parentFieldMeta) && isset($parentFieldMeta['values'])
            && is_array($parentFieldMeta['values'])
            ? array_values(array_unique(array_filter(array_map('strval', $parentFieldMeta['values']), 'strlen')))
            : [];
        $pDeny = is_array($parentFieldMeta) && isset($parentFieldMeta['deny']) && is_array($parentFieldMeta['deny'])
            ? array_values(array_unique(array_filter(array_map('strval', $parentFieldMeta['deny']), 'strlen')))
            : [];
        $cMode = is_array($childFieldMeta) && isset($childFieldMeta['mode'])
            ? (string)$childFieldMeta['mode'] : ($childFieldMeta === null ? 'all' : 'explicit');
        $cValues = is_array($childFieldMeta) && isset($childFieldMeta['values']) && is_array($childFieldMeta['values'])
            ? array_values(array_unique(array_filter(array_map('strval', $childFieldMeta['values']), 'strlen')))
            : [];
        $cDeny = is_array($childFieldMeta) && isset($childFieldMeta['deny']) && is_array($childFieldMeta['deny'])
            ? array_values(array_unique(array_filter(array_map('strval', $childFieldMeta['deny']), 'strlen')))
            : [];

        if ($pMode === 'all' && empty($pDeny) && $cMode === 'all' && empty($cDeny)) {
            return ['kind' => 'all', 'count' => count($activeHierarchyTree)];
        }

        if ($cMode === 'explicit') {
            $effectiveChildren = array_values(array_diff($cValues, $cDeny));
            if (!empty($effectiveChildren)) {
                return ['kind' => 'child_explicit', 'count' => count($effectiveChildren)];
            }
            return ['kind' => 'none', 'count' => 0];
        }

        $pDenyMap = array_fill_keys($pDeny, true);
        $cDenyMap = array_fill_keys($cDeny, true);
        $childrenUnderDeniedParents = [];
        $activeParentIds = [];
        $childrenByParent = [];
        foreach ($activeHierarchyTree as $node) {
            if (!is_array($node) || empty($node['id'])) {
                continue;
            }
            $pid = (string)$node['id'];
            $activeParentIds[] = $pid;
            $nodeChildren = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
            $childIds = [];
            foreach ($nodeChildren as $childNode) {
                $cid = isset($childNode['id']) ? trim((string)$childNode['id']) : '';
                if ($cid !== '') {
                    $childIds[] = $cid;
                    if (isset($pDenyMap[$pid])) {
                        $childrenUnderDeniedParents[$cid] = true;
                    }
                }
            }
            $childrenByParent[$pid] = $childIds;
        }

        if ($pMode === 'all') {
            $allowedParents = array_values(array_filter($activeParentIds, function ($pid) use ($pDenyMap) {
                return !isset($pDenyMap[$pid]);
            }));
        } else {
            $allowedParents = array_values(array_diff($pValues, $pDeny));
        }

        if (empty($allowedParents)) {
            return ['kind' => 'none', 'count' => 0];
        }

        $extraDeniedChildren = [];
        foreach ($cDeny as $cid) {
            if (!isset($childrenUnderDeniedParents[$cid])) {
                $extraDeniedChildren[] = $cid;
            }
        }
        if (!empty($extraDeniedChildren)) {
            $effectiveChildSet = [];
            foreach ($allowedParents as $pid) {
                foreach (isset($childrenByParent[$pid]) ? $childrenByParent[$pid] : [] as $cid) {
                    if (!isset($cDenyMap[$cid])) {
                        $effectiveChildSet[$cid] = true;
                    }
                }
            }
            $effectiveChildCount = count($effectiveChildSet);
            return $effectiveChildCount > 0
                ? ['kind' => 'child_explicit', 'count' => $effectiveChildCount]
                : ['kind' => 'none', 'count' => 0];
        }

        return ['kind' => 'parent_full', 'count' => count($allowedParents)];
    }

    /**
     * @param array $matrixFields
     * @param array $activeHierarchyTree
     * @return array<int, array{label:string,type:string}>
     */
    private function buildDataScopeSummaryTags(array $matrixFields, array $activeHierarchyTree = [])
    {
        $tags = [];
        $parentField = isset($this->hierarchyConfig['parentField'])
            ? (string)$this->hierarchyConfig['parentField'] : '';
        $childField = isset($this->hierarchyConfig['childField']) ? (string)$this->hierarchyConfig['childField'] : '';

        if ($parentField !== '' && $childField !== '') {
            $labels = isset($this->hierarchyConfig['summaryLabels'])
                && is_array($this->hierarchyConfig['summaryLabels'])
                ? $this->hierarchyConfig['summaryLabels']
                : [];
            $allLabel = isset($labels['all']) ? (string)$labels['all'] : '全部范围';
            $parentUnit = isset($labels['parentUnit']) ? (string)$labels['parentUnit'] : '个一级项';
            $childUnit = isset($labels['childUnit']) ? (string)$labels['childUnit'] : '个二级项';
            $noneLabel = isset($labels['none']) ? (string)$labels['none'] : '无权限';

            $parentMeta = isset($matrixFields[$parentField]) ? $matrixFields[$parentField] : null;
            $childMeta = isset($matrixFields[$childField]) ? $matrixFields[$childField] : null;
            $summary = $this->analyzeHierarchyScopeSummary($parentMeta, $childMeta, $activeHierarchyTree);
            $kind = $summary['kind'];
            $count = (int)$summary['count'];

            if ($kind === 'all') {
                $tags[] = ['label' => $allLabel, 'type' => 'success'];
            } elseif ($kind === 'parent_full') {
                $tags[] = ['label' => $count . $parentUnit, 'type' => 'primary'];
            } elseif ($kind === 'child_explicit') {
                $tags[] = ['label' => $count . $childUnit, 'type' => 'warning'];
            } else {
                $tags[] = ['label' => $noneLabel, 'type' => 'info'];
            }
        }

        foreach ($this->extraFilterFields as $extraDef) {
            $fieldKey = isset($extraDef['field']) ? (string)$extraDef['field'] : '';
            if ($fieldKey === '') {
                continue;
            }
            $allLabel = isset($extraDef['allLabel']) ? (string)$extraDef['allLabel'] : ('全部' . $fieldKey);
            $restrictedLabel = isset($extraDef['restrictedLabel'])
                ? (string)$extraDef['restrictedLabel'] : ('限定' . $fieldKey);
            $unitLabel = isset($extraDef['unitLabel']) ? (string)$extraDef['unitLabel'] : ('个' . $fieldKey);
            $noneLabel = isset($extraDef['noneLabel']) ? (string)$extraDef['noneLabel'] : ('无' . $fieldKey . '权限');
            $meta = isset($matrixFields[$fieldKey]) ? $matrixFields[$fieldKey] : null;

            if (!is_array($meta)) {
                $tags[] = ['label' => $allLabel, 'type' => 'success'];
            } else {
                $mode = isset($meta['mode']) ? (string)$meta['mode'] : 'explicit';
                $values = isset($meta['values']) && is_array($meta['values'])
                    ? array_values(array_unique(array_filter(array_map('strval', $meta['values']), 'strlen')))
                    : [];
                $deny = isset($meta['deny']) && is_array($meta['deny'])
                    ? array_values(array_unique(array_filter(array_map('strval', $meta['deny']), 'strlen')))
                    : [];
                if ($mode === 'all' && empty($deny)) {
                    $tags[] = ['label' => $allLabel, 'type' => 'success'];
                } elseif ($mode === 'all') {
                    $tags[] = ['label' => $restrictedLabel, 'type' => 'warning'];
                } elseif (!empty($values)) {
                    $effective = array_values(array_diff($values, $deny));
                    $tags[] = !empty($effective)
                        ? ['label' => count($effective) . $unitLabel, 'type' => 'warning']
                        : ['label' => $noneLabel, 'type' => 'info'];
                } else {
                    $tags[] = ['label' => $noneLabel, 'type' => 'info'];
                }
            }
        }

        if (empty($tags)) {
            foreach ($matrixFields as $meta) {
                if (!is_array($meta)) {
                    continue;
                }
                $label = isset($meta['label']) ? (string)$meta['label'] : '';
                $mode = isset($meta['mode']) ? (string)$meta['mode'] : 'explicit';
                $values = isset($meta['values']) && is_array($meta['values']) ? $meta['values'] : [];
                $deny = isset($meta['deny']) && is_array($meta['deny']) ? $meta['deny'] : [];
                if ($mode === 'all' && empty($deny)) {
                    $tags[] = ['label' => $label . '：不限制', 'type' => 'success'];
                } elseif ($mode === 'all') {
                    $tags[] = ['label' => $label . '：限定', 'type' => 'warning'];
                } elseif (!empty($values)) {
                    $tags[] = ['label' => $label . '：' . count($values) . '项', 'type' => 'warning'];
                } else {
                    $tags[] = ['label' => $label . '：无权限', 'type' => 'info'];
                }
            }
        }

        return $tags;
    }
}
