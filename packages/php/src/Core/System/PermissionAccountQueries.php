<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 账号列表、字段目录、筛选与权限摘要读取。
 *
 * @internal 仅由 PermissionManagementService 组合，共享宿主配置、事务连接及受保护字段扩展点。
 */
trait PermissionAccountQueries
{
    /** Lists account permission summaries rather than exposing raw rule rows to operators. */
    private function executeRows(array $params = [])
    {
        $this->purgeDisabledAccountPermissions(false);

        $page = max(1, (int)DataValue::value($params, 'page', 1));
        $pageSize = max(1, (int)DataValue::value($params, 'pageSize', DataValue::value($params, 'limit', 50)));
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);
        $subjectFilter = $this->parseFilterList(isset($params['subject_key']) ? $params['subject_key'] : null, true);
        $roleTagFilter = $this->parseFilterList(isset($params['role_tags']) ? $params['role_tags'] : null);
        $specialPermFilter = $this->parseFilterList(isset($params['special_perms']) ? $params['special_perms'] : null);
        $legacyFieldKey = trim($this->stringValue($params, 'field_key'));

        $parentField = isset($this->hierarchyConfig['parentField'])
            ? (string)$this->hierarchyConfig['parentField'] : '';
        $childField = isset($this->hierarchyConfig['childField']) ? (string)$this->hierarchyConfig['childField'] : '';
        $parentFilter = $parentField !== ''
            ? $this->parseFilterList(isset($params[$parentField]) ? $params[$parentField] : null)
            : [];
        $scopeTypeFilter = trim($this->stringValue($params, $this->hierarchyScopeFilterParam));

        $query = $this->database()->table($this->table());
        $query->where('feature_key', $featureKey);
        $query->where('subject_type', 'user');
        $query->where('status', 1);
        if ($legacyFieldKey !== '') {
            $query->where('field_key', $legacyFieldKey);
        }
        if (method_exists($query, 'order')) {
            $query->order('id', 'desc');
        }
        $rows = DataValue::rowsToArray($query->select());
        $fieldLabels = $this->fieldLabels();
        $grouped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = $this->stringValue($row, 'subject_key');
            if ($key === '' || isset($this->disabledAccountSet[$key])) {
                continue;
            }
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'id' => isset($row['id']) ? (int)$row['id'] : 0,
                    'subject_key' => $key,
                    'field_parts' => [],
                    'value_parts' => [],
                    'matrix_fields' => [],
                    'status' => 1,
                    'updated_at' => $this->stringValue($row, 'updated_at'),
                ];
            }
            $field = $this->stringValue($row, 'field_key');
            $label = isset($fieldLabels[$field]) ? $fieldLabels[$field] : $field;
            $values = $this->decodeRuleValues($row);
            $mode = $this->stringValue($row, 'value_mode', 'explicit');
            $valueLabel = $mode === 'all'
                ? '不限制'
                : implode(', ', array_map('strval', $values));
            $deniedValues = DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), []);
            if ($deniedValues) {
                $valueLabel .= '（排除：' . implode(', ', array_map('strval', $deniedValues)) . '）';
            }
            $grouped[$key]['field_parts'][] = $label;
            $grouped[$key]['value_parts'][] = $label . '：' . ($valueLabel !== '' ? $valueLabel : '无权限');
            $grouped[$key]['matrix_fields'][$field] = [
                'label' => $label,
                'mode' => $mode,
                'values' => array_values(array_map('strval', is_array($values) ? $values : [])),
                'deny' => array_values(array_map('strval', is_array($deniedValues) ? $deniedValues : [])),
            ];
        }

        $accountLabelMap = [];
        foreach ($this->accountProvider->options([]) as $item) {
            $val = isset($item['value']) ? trim((string)$item['value']) : '';
            $lbl = isset($item['label']) ? trim((string)$item['label']) : '';
            if ($val !== '' && $lbl !== '') {
                $accountLabelMap[$val] = $lbl;
            }
        }

        $gateway = $this->gateway();
        $tagLabelMap = [];
        $roleTagStyles = [];
        $activeHierarchyTree = [];
        if ($gateway !== null) {
            foreach ($gateway->availableRoleTags() as $t) {
                if (isset($t['key'])) {
                    $tagLabelMap[(string)$t['key']] = isset($t['label']) ? (string)$t['label'] : (string)$t['key'];
                }
            }
            $roleTagStyles = $gateway->roleTagStyles();
            $activeHierarchyTree = $gateway->loadActiveHierarchyTree();
        }

        $mapped = [];
        foreach ($grouped as $row) {
            $subjectKey = (string)$row['subject_key'];
            $subjectLabel = isset($accountLabelMap[$subjectKey]) ? $accountLabelMap[$subjectKey] : $subjectKey;

            if (!empty($subjectFilter)) {
                $matchedSubject = false;
                foreach ($subjectFilter as $sf) {
                    if ($subjectKey === $sf
                        || (count($subjectFilter) === 1 && stripos($subjectKey, $sf) !== false
                        && !isset($accountLabelMap[$sf]))) {
                        $matchedSubject = true;
                        break;
                    }
                }
                if (!$matchedSubject) {
                    continue;
                }
            }

            $userTags = [];
            $grant = null;
            $notifyEnabled = false;
            $caps = [];
            if ($gateway !== null) {
                $userTags = $gateway->getUserTags($subjectKey);
                $grant = $gateway->getUserGrant($subjectKey);
                $notifyEnabled = $gateway->isApproverNotifyEnabled($subjectKey);
                $caps = $gateway->getUserCapabilities($subjectKey);
            }

            if (!empty($roleTagFilter)) {
                $wantNone = in_array('__none', $roleTagFilter, true);
                $tagCandidates = array_values(array_diff($roleTagFilter, ['__none']));
                $tagHit = ($wantNone && empty($userTags))
                    || (!empty($tagCandidates) && !empty(array_intersect($userTags, $tagCandidates)));
                if (!$tagHit) {
                    continue;
                }
            }

            $parentMeta = ($parentField !== '' && isset($row['matrix_fields'][$parentField]))
                ? $row['matrix_fields'][$parentField] : null;
            $childMeta = ($childField !== '' && isset($row['matrix_fields'][$childField]))
                ? $row['matrix_fields'][$childField] : null;
            if (!empty($parentFilter)) {
                if (!$this->fieldScopeMatchesAny($parentMeta, $parentFilter)) {
                    continue;
                }
            }

            if ($scopeTypeFilter !== '' && $parentField !== '' && $childField !== '') {
                $scopeSummary = $this->analyzeHierarchyScopeSummary($parentMeta, $childMeta, $activeHierarchyTree);
                $scopeKind = $scopeSummary['kind'];
                $matchesKind = ($scopeTypeFilter === 'partial')
                    ? in_array($scopeKind, ['parent_full', 'child_explicit', 'mother_full', 'app_explicit'], true)
                    : ($this->normalizeScopeKind($scopeKind) === $this->normalizeScopeKind($scopeTypeFilter));
                if (!$matchesKind) {
                    continue;
                }
            }

            $extraMatched = true;
            foreach ($this->extraFilterFields as $extraDef) {
                $paramKey = isset($extraDef['param'])
                    ? (string)$extraDef['param'] : (isset($extraDef['field']) ? (string)$extraDef['field'] : '');
                $fieldKey = isset($extraDef['field']) ? (string)$extraDef['field'] : $paramKey;
                if ($paramKey === '' || $fieldKey === '') {
                    continue;
                }
                $extraFilter = $this->parseFilterList(isset($params[$paramKey]) ? $params[$paramKey] : null);
                if (!empty($extraFilter)) {
                    $meta = isset($row['matrix_fields'][$fieldKey]) ? $row['matrix_fields'][$fieldKey] : null;
                    if (!$this->fieldScopeMatchesAny($meta, $extraFilter)) {
                        $extraMatched = false;
                        break;
                    }
                }
            }
            if (!$extraMatched) {
                continue;
            }

            $effectiveSwitches = $this->resolveEffectivePermissionSwitches($userTags, $grant, $notifyEnabled, $caps);
            if (!empty($specialPermFilter)
                && !$this->matchesAnySpecialPermission($specialPermFilter, $effectiveSwitches)) {
                continue;
            }

            $row['subject_label'] = $subjectLabel;
            $badges = [];
            $seenBadgeLabels = [];
            $pushBadge = function ($label, $type = 'info') use (&$badges, &$seenBadgeLabels) {
                $label = trim((string)$label);
                if ($label === '' || isset($seenBadgeLabels[$label])) {
                    return;
                }
                $seenBadgeLabels[$label] = true;
                $badges[] = ['label' => $label, 'type' => $type];
            };
            if ($gateway !== null) {
                foreach ($userTags as $tk) {
                    $pushBadge(
                        isset($tagLabelMap[$tk]) ? $tagLabelMap[$tk] : $tk,
                        isset($roleTagStyles[$tk]) ? $roleTagStyles[$tk] : 'primary'
                    );
                }
            }
            $row['role_tags_label'] = $badges;
            foreach ($effectiveSwitches as $switchKey => $switchVal) {
                $row[$switchKey] = $switchVal;
            }
            $row['field_label'] = $this->buildDataScopeSummaryTags($row['matrix_fields'], $activeHierarchyTree);
            $row['values_label'] = implode("\n", $row['value_parts']);
            $row['status_label'] = '正常';
            $row['status_tag_type'] = 'success';
            $row['values_detail'] = [
                '__fd_detail_type' => 'permission_matrix',
                'subject_key' => $subjectLabel,
                'status_label' => $row['status_label'],
                'updated_at' => $row['updated_at'],
                'fields' => $row['matrix_fields'],
                'summary' => $row['values_label'],
            ];
            unset($row['field_parts'], $row['value_parts'], $row['matrix_fields']);
            $mapped[] = $row;
        }
        $total = count($mapped);
        $mapped = array_slice($mapped, ($page - 1) * $pageSize, $pageSize);

        return [
            'rows' => $mapped,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'pagination' => ['total' => $total, 'page' => $page, 'pageSize' => $pageSize],
        ];
    }

    /** Delegates account options to the project-supplied account provider, optionally grouped by role tag. */
    private function executeAccounts(array $params = [])
    {
        $raw = $this->accountProvider->options($params);
        $items = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (!is_array($item) || !isset($item['value'])) {
                continue;
            }
            $val = trim((string)$item['value']);
            if ($val === '' || isset($this->disabledAccountSet[$val])) {
                continue;
            }
            $items[] = [
                'value' => $val,
                'label' => isset($item['label']) && trim((string)$item['label']) !== ''
                    ? trim((string)$item['label']) : $val,
            ];
        }
        if (DataValue::boolInt(DataValue::value($params, 'grouped', 0)) !== 1) {
            return ['items' => $items];
        }
        $gateway = $this->gateway();
        $tagDefs = $gateway !== null ? $gateway->availableRoleTags() : [];
        $tagOrder = [];
        $tagLabels = [];
        foreach ($tagDefs as $def) {
            $tk = isset($def['key']) ? (string)$def['key'] : '';
            if ($tk !== '') {
                $tagOrder[] = $tk;
                $tagLabels[$tk] = isset($def['label']) ? (string)$def['label'] : $tk;
            }
        }
        $buckets = [];
        foreach ($tagOrder as $tk) {
            $buckets[$tk] = [];
        }
        $buckets['__untagged'] = [];
        foreach ($items as $item) {
            $acc = $item['value'];
            $tags = $gateway !== null ? $gateway->getUserTags($acc) : [];
            $primary = '__untagged';
            foreach ($tagOrder as $tk) {
                if (in_array($tk, $tags, true)) {
                    $primary = $tk;
                    break;
                }
            }
            $buckets[$primary][] = $item;
        }
        $grouped = [];
        foreach ($tagOrder as $tk) {
            if (!empty($buckets[$tk])) {
                $grouped[] = [
                    'label' => $tagLabels[$tk] . '（' . count($buckets[$tk]) . '）',
                    'value' => 'group:' . $tk,
                    'children' => $buckets[$tk],
                ];
            }
        }
        if (!empty($buckets['__untagged'])) {
            $grouped[] = [
                'label' => '未打标签（' . count($buckets['__untagged']) . '）',
                'value' => 'group:__untagged',
                'children' => $buckets['__untagged'],
            ];
        }
        return ['items' => $grouped];
    }

    /** Resolves effective rules for one account, including account mapping. */
    private function executeBySubject(array $params = [])
    {
        $subject = $this->subject($params);
        $fieldKeys = $this->fieldKeys($params);
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);

        return [
            'subject' => $subject,
            'dataScopeRules' => $fieldKeys ? $this->fetchDataScopeRules($featureKey, $fieldKeys, $subject) : [],
        ];
    }

    /** Returns normalized detail rows for the account permission editor. */
    private function executeDetailRows(array $params = [])
    {
        $subjectKey = $this->stringValue($params, 'subject_key', $this->stringValue($params, 'id'));
        if ($subjectKey === '') {
            throw new \InvalidArgumentException('缺少账号');
        }
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);
        return $this->accountPermissionPayload($subjectKey, $featureKey, $this->defaultScopeKey);
    }

    /** Returns configurable dimensions or values linked to the requested dimension. */
    private function executeFields(array $params = [])
    {
        $scopeKey = $this->stringValue(
            $params,
            'scope_key',
            $this->stringValue($params, 'table_name', $this->defaultScopeKey)
        );
        $includeOptions = DataValue::boolInt(DataValue::value($params, 'include_options', 1)) === 1;
        $fieldCode = $this->stringValue(
            $params,
            'field_code',
            $this->stringValue($params, 'field_key', $this->stringValue($params, 'adjust_field_key'))
        );

        $items = ['items'
            => $this->normalizePermissionFieldItems($this->allowedFieldItems($scopeKey, $includeOptions))];
        if ($fieldCode !== '' && $includeOptions) {
            foreach ($items['items'] as $item) {
                if (isset($item['value']) && (string)$item['value'] === $fieldCode) {
                    return ['items' => isset($item['children']) && is_array($item['children'])
                        ? $item['children'] : []];
                }
            }
            return ['items' => []];
        }
        return $items;
    }

    private function normalizePermissionFieldItems(array $items)
    {
        return array_map(function ($item) {
            if (!is_array($item)) {
                return $item;
            }
            $fieldKey = $this->stringValue($item, 'value', $this->stringValue($item, 'field_key'));
            if ($fieldKey !== '') {
                $label = isset($item['label']) ? (string)$item['label'] : $fieldKey;
                $item['label'] = $this->permissionFieldLabel($fieldKey, $label);
            }
            return $item;
        }, $items);
    }

    private function fieldLabels()
    {
        $labels = [];
        $fields = $this->fields(['scope_key' => $this->defaultScopeKey, 'include_options' => 0]);
        foreach (isset($fields['items']) && is_array($fields['items']) ? $fields['items'] : [] as $field) {
            if (isset($field['value'])) {
                $fieldKey = (string)$field['value'];
                $labels[$fieldKey] = $this->permissionFieldLabel(
                    $fieldKey,
                    isset($field['label'])
                    ? (string)$field['label'] : $fieldKey
                );
            }
        }
        return $labels;
    }

    private function permissionFieldLabel($fieldKey, $label)
    {
        $fieldKey = (string)$fieldKey;
        if ($this->fieldLabelResolver !== null) {
            return (string)call_user_func($this->fieldLabelResolver, $fieldKey, (string)$label);
        }
        if (isset($this->fieldLabelsMap[$fieldKey])) {
            return (string)$this->fieldLabelsMap[$fieldKey];
        }
        return (string)$label;
    }

    private function parseFilterList($raw, $stripGroupPrefix = false)
    {
        $values = $this->arrayValue(['v' => $raw], 'v', []);
        if (!$stripGroupPrefix) {
            return $values;
        }
        $clean = [];
        foreach ($values as $v) {
            if (strpos($v, 'group:') === 0) {
                continue;
            }
            $clean[] = $v;
        }
        return array_values(array_unique($clean));
    }

    private function fieldScopeMatchesAny($fieldMeta, array $targets)
    {
        if (empty($targets)) {
            return true;
        }
        if (!is_array($fieldMeta)) {
            return false;
        }
        $mode = isset($fieldMeta['mode']) ? (string)$fieldMeta['mode'] : 'explicit';
        $values = isset($fieldMeta['values']) && is_array($fieldMeta['values'])
            ? array_map('strval', $fieldMeta['values']) : [];
        $deny = isset($fieldMeta['deny']) && is_array($fieldMeta['deny'])
            ? array_map('strval', $fieldMeta['deny']) : [];
        if ($mode === 'all') {
            foreach ($targets as $t) {
                if (!in_array((string)$t, $deny, true)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($targets as $t) {
            if (in_array((string)$t, $values, true) && !in_array((string)$t, $deny, true)) {
                return true;
            }
        }
        return false;
    }

    private function normalizeScopeKind($kind)
    {
        $kind = (string)$kind;
        if ($kind === 'mother_full') {
            return 'parent_full';
        }
        if ($kind === 'app_explicit') {
            return 'child_explicit';
        }
        return $kind;
    }

    private function matchesAnySpecialPermission(array $targets, array $effectiveSwitches)
    {
        $map = [
            'export:enabled' => 'export_enabled',
            'export:allow_ai' => 'export_allow_ai',
            'export:allow_sql' => 'export_allow_sql',
            'export:can_approve' => 'export_approver',
            'export:approver_notify' => 'export_approver_notify',
        ];
        foreach ($this->capabilityDefinitions() as $cap) {
            $ck = $cap['key'];
            $map['cap:' . $ck] = 'cap_' . $ck;
        }
        foreach ($targets as $key) {
            if (isset($map[$key]) && !empty($effectiveSwitches[$map[$key]])) {
                return true;
            }
        }
        return false;
    }
}
