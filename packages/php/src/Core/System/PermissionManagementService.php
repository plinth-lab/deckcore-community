<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\DataScope\DataScopeAccountDefaultScopeProviderInterface;
use Plinth\DeckCore\Core\DataScope\DataScopeAccountProviderInterface;
use Plinth\DeckCore\Core\DataScope\StaticDataScopeAccountProvider;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigSupportInterface;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 框架核心账号数据权限管理服务。
 *
 * 维护基于主体账号的 data_scope_rule 持久化记录、角色标签与功能开关网关，
 * 所有业务维度（如父子维度联动、作用域键、审计存储、字段中文名）均由宿主按配置注入。
 */
class PermissionManagementService
{
    const DEFAULT_FEATURE_KEY = 'flowdesk.default';

    private $database;
    private $accountProvider;
    private $fieldProvider;
    /** @var FieldConfigSupportInterface|null */
    private $fieldConfigSupport;
    /** @var PermissionAccessGatewayInterface|null */
    private $accessGateway;
    /** @var callable|null */
    private $currentActorResolver;
    /** @var callable|null */
    private $currentSubjectResolver;
    /** @var callable|null */
    private $auditWriter;
    /** @var string */
    private $defaultFeatureKey;
    /** @var string */
    private $defaultScopeKey;
    /** @var string */
    private $dataScopeRuleTable;
    /** @var string */
    private $dbConnection;
    /** @var string[] */
    private $supportedFieldKeys;
    /** @var callable|null */
    private $fieldLabelResolver;
    /** @var array<string, string> */
    private $fieldLabelsMap;
    /** @var array */
    private $hierarchyConfig;
    /** @var array */
    private $extraFilterFields;
    /** @var array */
    private $dimensionActions;
    /** @var string */
    private $exportScopeInputKey;
    /** @var string */
    private $hierarchyScopeFilterParam;
    /** @var array<string, bool> */
    private $disabledAccountSet = [];
    /** @var bool */
    private static $purgedDisabledInRequest = false;

    /**
     * @param mixed $database Rule storage connection.
     * @param DataScopeAccountProviderInterface|null $accountProvider Account defaults.
     * @param callable|null $fieldProvider Host catalog ($tableName, $includeOptions).
     * @param array<string> $disabledAccounts Disabled accounts to hide and auto-clear permissions for.
     * @param array $options 宿主可选策略配置：defaultFeatureKey, scopeKey, supportedFieldKeys, fieldLabelResolver,
     *     fieldLabels, fieldConfigSupport, accessGateway, currentActorResolver, currentSubjectResolver, auditWriter,
     *     dataScopeRuleTable, dbConnection, hierarchy, extraFilterFields, dimensionActions, exportScopeInputKey,
     *     hierarchyScopeFilterParam.
     */
    public function __construct(
        $database = null,
        ?DataScopeAccountProviderInterface $accountProvider = null,
        ?callable $fieldProvider = null,
        array $disabledAccounts = [],
        array $options = []
    ) {
        $this->database = $database;
        $this->fieldProvider = $fieldProvider;
        $this->accountProvider = $accountProvider ?: new StaticDataScopeAccountProvider();
        foreach ($disabledAccounts as $acc) {
            $acc = trim((string)$acc);
            if ($acc !== '') {
                $this->disabledAccountSet[$acc] = true;
            }
        }
        $this->fieldConfigSupport = isset($options['fieldConfigSupport']) && $options['fieldConfigSupport'] instanceof FieldConfigSupportInterface
            ? $options['fieldConfigSupport']
            : null;
        $this->accessGateway = isset($options['accessGateway']) && $options['accessGateway'] instanceof PermissionAccessGatewayInterface
            ? $options['accessGateway']
            : null;
        $this->currentActorResolver = isset($options['currentActorResolver']) && is_callable($options['currentActorResolver'])
            ? $options['currentActorResolver']
            : null;
        $this->currentSubjectResolver = isset($options['currentSubjectResolver']) && is_callable($options['currentSubjectResolver'])
            ? $options['currentSubjectResolver']
            : null;
        $this->auditWriter = isset($options['auditWriter']) && is_callable($options['auditWriter'])
            ? $options['auditWriter']
            : null;
        $cfgDefaultFeatureKey = trim((string)HostRuntime::config('flowdesk.permission.defaultFeatureKey', ''));
        $this->defaultFeatureKey = isset($options['defaultFeatureKey']) && trim((string)$options['defaultFeatureKey']) !== ''
            ? trim((string)$options['defaultFeatureKey'])
            : ($cfgDefaultFeatureKey !== '' ? $cfgDefaultFeatureKey : self::DEFAULT_FEATURE_KEY);
        $cfgScopeKey = trim((string)HostRuntime::config('flowdesk.permission.scopeKey', ''));
        $this->defaultScopeKey = isset($options['scopeKey']) && trim((string)$options['scopeKey']) !== ''
            ? trim((string)$options['scopeKey'])
            : ($cfgScopeKey !== '' ? $cfgScopeKey : 'default');
        $this->dataScopeRuleTable = isset($options['dataScopeRuleTable']) && trim((string)$options['dataScopeRuleTable']) !== ''
            ? trim((string)$options['dataScopeRuleTable'])
            : '';
        $this->dbConnection = isset($options['dbConnection']) ? trim((string)$options['dbConnection']) : '';
        $this->supportedFieldKeys = isset($options['supportedFieldKeys']) && is_array($options['supportedFieldKeys'])
            ? array_values(array_filter(array_map('strval', $options['supportedFieldKeys']), 'strlen'))
            : [];
        $this->fieldLabelResolver = isset($options['fieldLabelResolver']) && is_callable($options['fieldLabelResolver'])
            ? $options['fieldLabelResolver']
            : null;
        $this->fieldLabelsMap = isset($options['fieldLabels']) && is_array($options['fieldLabels'])
            ? $options['fieldLabels']
            : [];
        $this->hierarchyConfig = isset($options['hierarchy']) && is_array($options['hierarchy'])
            ? $options['hierarchy']
            : [];
        $this->extraFilterFields = isset($options['extraFilterFields']) && is_array($options['extraFilterFields'])
            ? $options['extraFilterFields']
            : [];
        $this->dimensionActions = isset($options['dimensionActions']) && is_array($options['dimensionActions'])
            ? $options['dimensionActions']
            : [];
        $this->exportScopeInputKey = isset($options['exportScopeInputKey']) && trim((string)$options['exportScopeInputKey']) !== ''
            ? trim((string)$options['exportScopeInputKey'])
            : 'export_scope_ids';
        $this->hierarchyScopeFilterParam = isset($options['hierarchyScopeFilterParam']) && trim((string)$options['hierarchyScopeFilterParam']) !== ''
            ? trim((string)$options['hierarchyScopeFilterParam'])
            : 'scope_type';
    }

    /** Lists account permission summaries rather than exposing raw rule rows to operators. */
    public function rows(array $params = [])
    {
        $this->purgeDisabledAccountPermissions(false);

        $page = max(1, (int)DataValue::value($params, 'page', 1));
        $pageSize = max(1, (int)DataValue::value($params, 'pageSize', DataValue::value($params, 'limit', 50)));
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);
        $subjectFilter = $this->parseFilterList(isset($params['subject_key']) ? $params['subject_key'] : null, true);
        $roleTagFilter = $this->parseFilterList(isset($params['role_tags']) ? $params['role_tags'] : null);
        $specialPermFilter = $this->parseFilterList(isset($params['special_perms']) ? $params['special_perms'] : null);
        $legacyFieldKey = trim($this->stringValue($params, 'field_key'));

        $parentField = isset($this->hierarchyConfig['parentField']) ? (string)$this->hierarchyConfig['parentField'] : '';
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
                    if ($subjectKey === $sf || (count($subjectFilter) === 1 && stripos($subjectKey, $sf) !== false && !isset($accountLabelMap[$sf]))) {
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
                $tagHit = ($wantNone && empty($userTags)) || (!empty($tagCandidates) && !empty(array_intersect($userTags, $tagCandidates)));
                if (!$tagHit) {
                    continue;
                }
            }

            $parentMeta = ($parentField !== '' && isset($row['matrix_fields'][$parentField])) ? $row['matrix_fields'][$parentField] : null;
            $childMeta = ($childField !== '' && isset($row['matrix_fields'][$childField])) ? $row['matrix_fields'][$childField] : null;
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
                $paramKey = isset($extraDef['param']) ? (string)$extraDef['param'] : (isset($extraDef['field']) ? (string)$extraDef['field'] : '');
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
            if (!empty($specialPermFilter) && !$this->matchesAnySpecialPermission($specialPermFilter, $effectiveSwitches)) {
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

    /** Compatibility entry for saving one validated low-level rule row. */
    public function saveRow(array $payload)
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

    /** Resolves effective rules for one account, including account mapping. */
    public function bySubject(array $params = [])
    {
        $subject = $this->subject($params);
        $fieldKeys = $this->fieldKeys($params);
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);

        return [
            'subject' => $subject,
            'dataScopeRules' => $fieldKeys ? $this->fetchDataScopeRules($featureKey, $fieldKeys, $subject) : [],
        ];
    }

    /** Returns configurable dimensions or values linked to the requested dimension. */
    public function fields(array $params = [])
    {
        $scopeKey = $this->stringValue($params, 'scope_key', $this->stringValue($params, 'table_name', $this->defaultScopeKey));
        $includeOptions = DataValue::boolInt(DataValue::value($params, 'include_options', 1)) === 1;
        $fieldCode = $this->stringValue($params, 'field_code', $this->stringValue($params, 'field_key', $this->stringValue($params, 'adjust_field_key')));

        $items = ['items' => $this->normalizePermissionFieldItems($this->allowedFieldItems($scopeKey, $includeOptions))];
        if ($fieldCode !== '' && $includeOptions) {
            foreach ($items['items'] as $item) {
                if (isset($item['value']) && (string)$item['value'] === $fieldCode) {
                    return ['items' => isset($item['children']) && is_array($item['children']) ? $item['children'] : []];
                }
            }
            return ['items' => []];
        }
        return $items;
    }

    /** Delegates account options to the project-supplied account provider, optionally grouped by role tag. */
    public function accounts(array $params = [])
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
                'label' => isset($item['label']) && trim((string)$item['label']) !== '' ? trim((string)$item['label']) : $val,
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

    /** Returns normalized detail rows for the account permission editor. */
    public function detailRows(array $params = [])
    {
        $subjectKey = $this->stringValue($params, 'subject_key', $this->stringValue($params, 'id'));
        if ($subjectKey === '') {
            throw new \InvalidArgumentException('缺少账号');
        }
        $featureKey = $this->stringValue($params, 'feature_key', $this->defaultFeatureKey);
        return $this->accountPermissionPayload($subjectKey, $featureKey, $this->defaultScopeKey);
    }

    /** Creates one account's complete rule set and rejects duplicate initialization. */
    public function createAccountPermission(array $payload)
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $subjectKey = $this->canonicalAccount($this->stringValue($payload, 'subject_key'));
        if ($this->accountHasRules($featureKey, $subjectKey)) {
            throw new \InvalidArgumentException('账号已存在权限配置，请使用编辑');
        }
        return $this->saveAccountPermissionPayload($payload, $subjectKey);
    }

    /** Replaces one account's rule set in a transaction after full validation. */
    public function editAccountPermission(array $payload)
    {
        $subjectKey = $this->canonicalAccount($this->stringValue($payload, 'subject_key'));
        return $this->saveAccountPermissionPayload($payload, $subjectKey);
    }

    /** Batch incremental permission adjustment by action (dimensions/role tags/export access) or legacy single-value mode. */
    public function adjustPermissionAccounts(array $payload)
    {
        $featureKey = $this->stringValue($payload, 'feature_key', $this->defaultFeatureKey);
        $action = $this->stringValue($payload, 'adjust_action');
        if ($action === '') {
            return $this->adjustPermissionAccountsLegacy($payload, $featureKey);
        }

        $subjectKeys = $this->parseFilterList(isset($payload['adjust_subject_keys']) ? $payload['adjust_subject_keys'] : [], true);
        $target = [];
        foreach ($subjectKeys as $subjectKey) {
            $target[] = $this->canonicalAccount($subjectKey);
        }
        $target = array_values(array_unique($target));
        if (empty($target)) {
            throw new \InvalidArgumentException('请至少选择一个目标账号');
        }

        $dimensionMap = $this->dimensionActions;
        $parentField = isset($this->hierarchyConfig['parentField']) ? (string)$this->hierarchyConfig['parentField'] : '';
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
                        $denied = $this->normalizeValues(DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), []));
                        $denied = $op === 'add'
                            ? array_values(array_diff($denied, $values))
                            : array_values(array_unique(array_merge($denied, $values)));
                        $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, 'all', [], $actor, $rowId, $denied);
                    } else {
                        $curValues = $row ? $this->normalizeValues($this->decodeRuleValues($row)) : [];
                        $nextValues = $op === 'add'
                            ? array_values(array_unique(array_merge($curValues, $values)))
                            : array_values(array_diff($curValues, $values));
                        $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, 'explicit', $nextValues, $actor, $rowId);
                    }

                    if (!empty($childValues) && $childField !== '') {
                        $childRow = isset($existingChildRows[$subjectKey]) ? $existingChildRows[$subjectKey] : null;
                        $childMode = $childRow ? $this->stringValue($childRow, 'value_mode', 'explicit') : 'all';
                        $childRowId = $childRow ? (int)DataValue::value($childRow, 'id', 0) : 0;
                        if ($childMode === 'all') {
                            $childDenied = $childRow
                                ? $this->normalizeValues(DataValue::decodeJson(DataValue::value($childRow, 'deny_values_json', []), []))
                                : [];
                            if ($op === 'add' && !empty($childDenied)) {
                                $childDenied = array_values(array_diff($childDenied, $childValues));
                            }
                            $this->upsertPermissionRule($featureKey, $subjectKey, $childField, 'all', [], $actor, $childRowId, $childDenied);
                        } else {
                            $curChildren = $childRow ? $this->normalizeValues($this->decodeRuleValues($childRow)) : [];
                            $nextChildren = $op === 'add'
                                ? array_values(array_unique(array_merge($curChildren, $childValues)))
                                : array_values(array_diff($curChildren, $childValues));
                            $this->upsertPermissionRule($featureKey, $subjectKey, $childField, 'explicit', $nextChildren, $actor, $childRowId);
                        }
                    }

                    if (!empty($affectedParents) && $parentField !== '') {
                        $pRow = isset($existingParentRows[$subjectKey]) ? $existingParentRows[$subjectKey] : null;
                        $pMode = $pRow ? $this->stringValue($pRow, 'value_mode', 'explicit') : 'explicit';
                        $pRowId = $pRow ? (int)DataValue::value($pRow, 'id', 0) : 0;
                        if ($op === 'add') {
                            if ($pMode === 'all') {
                                $pDenied = $this->normalizeValues(DataValue::decodeJson(DataValue::value($pRow, 'deny_values_json', []), []));
                                $nextPDenied = array_values(array_diff($pDenied, $affectedParents));
                                if ($nextPDenied !== $pDenied) {
                                    $this->upsertPermissionRule($featureKey, $subjectKey, $parentField, 'all', [], $actor, $pRowId, $nextPDenied);
                                }
                            } else {
                                $curParents = $pRow ? $this->normalizeValues($this->decodeRuleValues($pRow)) : [];
                                $nextParents = array_values(array_unique(array_merge($curParents, $affectedParents)));
                                if ($nextParents !== $curParents) {
                                    $this->upsertPermissionRule($featureKey, $subjectKey, $parentField, 'explicit', $nextParents, $actor, $pRowId);
                                }
                            }
                        } elseif ($mode !== 'all' && $pMode !== 'all') {
                            $remainingParentMap = $this->parentsByChildValues($nextValues);
                            $remainingParents = array_flip(array_values(array_unique(array_filter(array_values($remainingParentMap), 'strlen'))));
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
                                    $this->upsertPermissionRule($featureKey, $subjectKey, $parentField, 'explicit', $nextParents, $actor, $pRowId);
                                }
                            }
                        }
                    }
                    $changed++;
                }
            } elseif ($action === 'add_role_tags' || $action === 'remove_role_tags') {
                $gateway = $this->requireGateway();
                $deltaTags = $this->normalizeValues(isset($payload['adjust_role_tags']) ? $payload['adjust_role_tags'] : []);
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
                    $this->writePermissionAudit([
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'role_tags' => $curTags, 'approver_notify' => $curNotify],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'role_tags' => $nextTags, 'approver_notify' => $nextNotify],
                    ], $actor);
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
                    $this->writePermissionAudit([
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'export_grant' => $curGrant, 'approver_notify' => $curNotify],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'export_grant' => $nextGrant, 'approver_notify' => $nextNotify],
                    ], $actor);
                    $changed++;
                }
            } elseif ($action === 'grant_capability' || $action === 'revoke_capability') {
                $gateway = $this->requireGateway();
                $allowedCapKeys = array_column($gateway->availableCapabilities(), 'key');
                $selectedCaps = array_values(array_intersect(
                    $this->normalizeValues(isset($payload['adjust_capabilities']) ? $payload['adjust_capabilities'] : []),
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
                    $this->writePermissionAudit([
                        'result' => ['saved' => true, 'action' => 'update'],
                        'before' => ['subject_key' => $subjectKey, 'capabilities' => $curCaps],
                        'after' => ['subject_key' => $subjectKey, 'action' => $action, 'capabilities' => $nextCaps],
                    ], $actor);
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
                $changed[] = $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, 'explicit', $values, $actor);
            }
            foreach ($explicitBySubject as $subjectKey => $row) {
                if (in_array($subjectKey, $target, true)) {
                    continue;
                }
                $values = array_values(array_filter(DataValue::decodeJson(DataValue::value($row, 'values_json', []), []), function ($value) use ($fieldValue) {
                    return (string)$value !== (string)$fieldValue;
                }));
                $changed[] = $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, 'explicit', $values, $actor, (int)DataValue::value($row, 'id', 0));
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

    /** Seeds missing configured accounts while preserving every existing account rule. */
    public function initializeAccountPermissions(array $payload = [])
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
                    $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, $all ? 'all' : 'explicit', $values, $actor, 0, $deniedValues);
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

    /** Validates and writes a compatibility batch without bypassing dimension checks. */
    public function saveBatch(array $payload)
    {
        $subject = $this->subject($payload);
        $dataScopeRules = isset($payload['dataScopeRules']) && is_array($payload['dataScopeRules']) ? $payload['dataScopeRules'] : [];

        $preview = [
            'dataScopeRules' => $this->diffRules($this->table(), ['feature_key', 'subject_type', 'subject_key', 'field_key'], $dataScopeRules, $subject),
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

    protected function allowedFieldItems($tableName = '', $includeOptions = false)
    {
        $scope = trim((string)$tableName) !== '' ? trim((string)$tableName) : $this->defaultScopeKey;
        if ($this->fieldProvider !== null) {
            return call_user_func($this->fieldProvider, $scope, $includeOptions);
        }
        if ($this->fieldConfigSupport === null) {
            return [];
        }
        $items = $this->fieldConfigSupport->fields([
            'scope_key' => $scope,
            'allow_data_scope' => 1,
            'include_options' => $includeOptions ? 1 : 0,
        ]);
        $items = isset($items['items']) && is_array($items['items']) ? $items['items'] : [];
        if (empty($this->supportedFieldKeys)) {
            return $items;
        }
        $supported = array_flip($this->supportedFieldKeys);
        return array_values(array_filter($items, function ($item) use ($supported) {
            if (!is_array($item)) {
                return false;
            }
            $fieldKey = $this->stringValue($item, 'value', $this->stringValue($item, 'field_key'));
            return $fieldKey !== '' && isset($supported[$fieldKey]);
        }));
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
                'values' => $mode === 'all' ? [] : $this->normalizeValues(isset($default['values']) ? $default['values'] : []),
                'denied_values' => $this->normalizeValues(isset($default['deny_values']) ? $default['deny_values'] : []),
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
                $payload[$this->exportScopeInputKey] = isset($grant['allowed_scope_ids']) && is_array($grant['allowed_scope_ids'])
                    ? array_values(array_map('strval', $grant['allowed_scope_ids']))
                    : [];
                $payload['export_allowed_columns'] = isset($grant['allowed_columns']) && is_array($grant['allowed_columns'])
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
            $payload[$this->deniedFieldKey($fieldKey)] = DataValue::decodeJson(DataValue::value($rule, 'deny_values_json', []), []);
        }
        $parentField = isset($this->hierarchyConfig['parentField']) ? (string)$this->hierarchyConfig['parentField'] : '';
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
                    throw new \InvalidArgumentException($this->stringValue($field, 'label', $fieldKey) . ' 不能同时选择不限制和具体权限值');
                }
                $values = $all ? [] : $rawValues;
                $this->assertAllowedRuleValues($fieldKey, $values, $field);
                $this->assertAllowedRuleValues($fieldKey, $deniedValues, $field);
                $saved[] = $this->upsertPermissionRule($featureKey, $subjectKey, $fieldKey, $all ? 'all' : 'explicit', $values, $actor, 0, $deniedValues);
            }
            $gateway = $this->gateway();
            if ($gateway !== null) {
                $tags = $this->normalizeValues(isset($payload['role_tags']) ? $payload['role_tags'] : []);
                $exportEnabled = !empty($payload['export_enabled']) && $payload['export_enabled'] !== '0';
                $exportAllowAi = $exportEnabled && !empty($payload['export_allow_ai']) && $payload['export_allow_ai'] !== '0';
                $exportAllowSql = $exportEnabled && !empty($payload['export_allow_sql']) && $payload['export_allow_sql'] !== '0';
                $exportApprover = !empty($payload['export_approver']) && $payload['export_approver'] !== '0';
                $rawScopeIds = isset($payload[$this->exportScopeInputKey])
                    ? $payload[$this->exportScopeInputKey]
                    : (isset($payload['export_scope_ids']) ? $payload['export_scope_ids'] : []);
                $exportMothers = $this->normalizeValues($rawScopeIds);
                $exportColumns = $this->normalizeValues(isset($payload['export_allowed_columns']) ? $payload['export_allowed_columns'] : []);
                $canApprove = in_array('admin', $tags, true) || $exportApprover;
                $approverNotify = $canApprove && !empty($payload['export_approver_notify']) && $payload['export_approver_notify'] !== '0';
                $capabilities = [];
                foreach ($this->capabilityDefinitions() as $cap) {
                    $ck = $cap['key'];
                    $field = 'cap_' . $ck;
                    $capabilities[$ck] = !empty($payload[$field]) && $payload[$field] !== '0';
                }
                $gateway->saveUserConfig($subjectKey, $tags, [
                    'enabled' => $exportEnabled,
                    'allow_ai' => $exportAllowAi,
                    'allow_sql' => $exportAllowSql,
                    'can_approve' => $exportApprover,
                    'allowed_scope_ids' => $exportMothers,
                    'allowed_columns' => $exportColumns,
                ], $actor, $capabilities);
                $gateway->setApproverNotify($subjectKey, $approverNotify, $actor);
            }
            $database->commit();
            return ['saved' => true, 'subject_key' => $subjectKey, 'rules' => count($saved)];
        } catch (\Throwable $exception) {
            $database->rollback();
            throw $exception;
        }
    }

    private function upsertPermissionRule($featureKey, $subjectKey, $fieldKey, $valueMode, array $values, $actor, $rowId = 0, array $deniedValues = [])
    {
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
        foreach ($this->flattenOptionItems(isset($field['children']) && is_array($field['children']) ? $field['children'] : []) as $item) {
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

    private function accountHasRules($featureKey, $subjectKey)
    {
        return !empty($this->rulesBySubjectAndField($featureKey, $subjectKey));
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

    private function ruleRowsByField($featureKey, $fieldKey)
    {
        $query = $this->database()->table($this->table())
            ->where('feature_key', (string)$featureKey)
            ->where('field_key', (string)$fieldKey)
            ->where('subject_type', 'user')
            ->where('status', 1);
        return DataValue::rowsToArray($query->select());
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
        foreach (DeckCore::get()->dataScope()->queryConditionsForFields($featureKey, $fieldKeys, $subject) as $condition) {
            $rules[] = [
                'feature_key' => (string)$featureKey,
                'subject_type' => 'user',
                'subject_key' => $this->subjectKey($subject),
                'field_key' => $this->fieldKeyFromQueryField($this->stringValue($condition, 'field')),
                'values_json' => isset($condition['values']) && is_array($condition['values']) ? $condition['values'] : [],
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
                'values_json' => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'values_json', $this->valueList($row)), [])),
                'allow_values_json' => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'allow_values_json', []), [])),
                'deny_values_json' => DataValue::jsonText(DataValue::decodeJson(DataValue::value($row, 'deny_values_json', []), [])),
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

    private function fieldLabels()
    {
        $labels = [];
        $fields = $this->fields(['scope_key' => $this->defaultScopeKey, 'include_options' => 0]);
        foreach (isset($fields['items']) && is_array($fields['items']) ? $fields['items'] : [] as $field) {
            if (isset($field['value'])) {
                $fieldKey = (string)$field['value'];
                $labels[$fieldKey] = $this->permissionFieldLabel($fieldKey, isset($field['label']) ? (string)$field['label'] : $fieldKey);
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

    private function subjectMatches(array $row, array $subject)
    {
        $subjectType = $this->stringValue($row, 'subject_type');
        $subjectKey = $this->stringValue($row, 'subject_key');
        if ($subjectType === 'all' && $subjectKey === '*') {
            return true;
        }
        if ($subjectType === 'user' && $subjectKey === $this->subjectKey($subject)) {
            return true;
        }
        $subjectList = [
            'role' => isset($subject['roleKeys']) ? $subject['roleKeys'] : [],
            'group' => isset($subject['groupKeys']) ? $subject['groupKeys'] : [],
        ];
        return isset($subjectList[$subjectType]) && in_array($subjectKey, (array)$subjectList[$subjectType], true);
    }

    private function fieldKeys(array $params)
    {
        $fieldKeys = DataValue::value($params, 'field_keys', []);
        if (!is_array($fieldKeys)) {
            $fieldKeys = array_filter(array_map('trim', explode(',', (string)$fieldKeys)));
        }
        return array_values(array_filter(array_map([$this, 'fieldKeyFromQueryField'], $fieldKeys), 'strlen'));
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

    private function currentSubject()
    {
        if ($this->currentSubjectResolver !== null) {
            $resolved = call_user_func($this->currentSubjectResolver);
            if (is_array($resolved)) {
                $subjectKey = $this->subjectKey($resolved);
                $roleKeys = isset($resolved['roleKeys']) && is_array($resolved['roleKeys'])
                    ? array_values(array_unique(array_filter(array_map('strval', $resolved['roleKeys']), 'strlen')))
                    : [];
                $groupKeys = isset($resolved['groupKeys']) && is_array($resolved['groupKeys'])
                    ? array_values(array_unique(array_filter(array_map('strval', $resolved['groupKeys']), 'strlen')))
                    : [];
                return array_replace($resolved, [
                    'subjectKey' => $subjectKey,
                    'aucUsername' => isset($resolved['aucUsername']) && (string)$resolved['aucUsername'] !== ''
                        ? (string)$resolved['aucUsername']
                        : $subjectKey,
                    'roleKeys' => $roleKeys,
                    'groupKeys' => $groupKeys,
                ]);
            }
        }
        $actor = $this->currentActor();
        $subjectKey = $actor === 'task' ? '' : $actor;
        return [
            'subjectKey' => $subjectKey,
            'aucUsername' => $subjectKey,
            'roleKeys' => [],
            'groupKeys' => [],
        ];
    }

    private function subject(array $params)
    {
        $hasExplicitSubject = $this->stringValue($params, 'subject_key') !== '';
        $current = $hasExplicitSubject
            ? ['subjectKey' => '', 'aucUsername' => '', 'roleKeys' => [], 'groupKeys' => []]
            : $this->currentSubject();
        $subjectKey = $this->stringValue(
            $params,
            'subject_key',
            isset($current['subjectKey']) ? (string)$current['subjectKey'] : ''
        );
        return array_replace($current, [
            'subjectKey' => $subjectKey,
            'aucUsername' => $subjectKey,
            'roleKeys' => $this->arrayValue($params, 'role_keys', isset($current['roleKeys']) ? $current['roleKeys'] : []),
            'groupKeys' => $this->arrayValue($params, 'group_keys', isset($current['groupKeys']) ? $current['groupKeys'] : []),
        ]);
    }

    private function arrayValue(array $data, $key, array $default = [])
    {
        $value = DataValue::value($data, $key, $default);
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return $default;
            }
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = array_map('trim', explode(',', $value));
            }
        } elseif (!is_array($value)) {
            return $default;
        }
        return array_values(array_unique(array_filter(array_map('strval', $value), 'strlen')));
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

    private function decodeRuleValues(array $row)
    {
        $values = DataValue::decodeJson(DataValue::value($row, 'values_json', []), []);
        if (empty($values)) {
            $allowValues = DataValue::decodeJson(DataValue::value($row, 'allow_values_json', []), []);
            if (!empty($allowValues)) {
                $values = $allowValues;
            }
        }
        return is_array($values) ? $values : [];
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
        $values = isset($fieldMeta['values']) && is_array($fieldMeta['values']) ? array_map('strval', $fieldMeta['values']) : [];
        $deny = isset($fieldMeta['deny']) && is_array($fieldMeta['deny']) ? array_map('strval', $fieldMeta['deny']) : [];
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

    /**
     * @param array|null $parentFieldMeta
     * @param array|null $childFieldMeta
     * @param array $activeHierarchyTree
     * @return array{kind:string,count:int}
     */
    private function analyzeHierarchyScopeSummary($parentFieldMeta, $childFieldMeta, array $activeHierarchyTree = [])
    {
        $pMode = is_array($parentFieldMeta) && isset($parentFieldMeta['mode']) ? (string)$parentFieldMeta['mode'] : 'explicit';
        $pValues = is_array($parentFieldMeta) && isset($parentFieldMeta['values']) && is_array($parentFieldMeta['values'])
            ? array_values(array_unique(array_filter(array_map('strval', $parentFieldMeta['values']), 'strlen')))
            : [];
        $pDeny = is_array($parentFieldMeta) && isset($parentFieldMeta['deny']) && is_array($parentFieldMeta['deny'])
            ? array_values(array_unique(array_filter(array_map('strval', $parentFieldMeta['deny']), 'strlen')))
            : [];
        $cMode = is_array($childFieldMeta) && isset($childFieldMeta['mode']) ? (string)$childFieldMeta['mode'] : ($childFieldMeta === null ? 'all' : 'explicit');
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
        $parentField = isset($this->hierarchyConfig['parentField']) ? (string)$this->hierarchyConfig['parentField'] : '';
        $childField = isset($this->hierarchyConfig['childField']) ? (string)$this->hierarchyConfig['childField'] : '';

        if ($parentField !== '' && $childField !== '') {
            $labels = isset($this->hierarchyConfig['summaryLabels']) && is_array($this->hierarchyConfig['summaryLabels'])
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
            $restrictedLabel = isset($extraDef['restrictedLabel']) ? (string)$extraDef['restrictedLabel'] : ('限定' . $fieldKey);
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

    /**
     * 列表内联切换单个权限开关；若涉及父子/审批联动且未确认，返回 needsConfirm 供前端弹窗确认后自动联动保存。
     */
    public function togglePermissionSwitch(array $payload)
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
            throw new \InvalidArgumentException('该账号拥有「管理员」角色，默认具备「' . $switchLabels[$field] . '」权限；如需关闭，请先在编辑中取消管理员角色。');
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
                'confirmMessage' => '为「' . $subjectLabel . '」' . $actionVerb . '「' . $switchLabels[$field] . '」将自动联动' . implode('、', $linkedNotes) . '，确定继续吗？',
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

        $this->writePermissionAudit([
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
        ], $actor);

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
                'short' => isset($cap['short']) ? (string)$cap['short'] : (isset($cap['label']) ? (string)$cap['label'] : (string)$cap['key']),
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

    private function childrenForParentValues(array $parentValues)
    {
        $resolver = isset($this->hierarchyConfig['childrenForParentsResolver']) && is_callable($this->hierarchyConfig['childrenForParentsResolver'])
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
        $resolver = isset($this->hierarchyConfig['parentsForChildrenResolver']) && is_callable($this->hierarchyConfig['parentsForChildrenResolver'])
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

    private function valueList(array $row)
    {
        $value = DataValue::value($row, 'values_json', []);
        return is_array($value) ? $value : [];
    }

    private function stringValue(array $data, $key, $default = '')
    {
        return DataValue::string($data, $key, $default);
    }

    private function subjectKey(array $subject)
    {
        foreach (['subjectKey', 'aucUsername', 'userName'] as $key) {
            if (isset($subject[$key]) && $subject[$key] !== '') {
                return (string)$subject[$key];
            }
        }
        return '';
    }

    private function currentActor()
    {
        if ($this->currentActorResolver !== null) {
            $actor = trim((string)call_user_func($this->currentActorResolver));
            if ($actor !== '') {
                return $actor;
            }
        }
        if ($this->currentSubjectResolver !== null) {
            $resolved = call_user_func($this->currentSubjectResolver);
            if (is_array($resolved)) {
                $actor = trim($this->subjectKey($resolved));
                if ($actor !== '') {
                    return $actor;
                }
            }
        }
        return 'task';
    }

    private function gateway()
    {
        if ($this->accessGateway !== null && $this->accessGateway->isAvailable()) {
            return $this->accessGateway;
        }
        return null;
    }

    private function requireGateway()
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            throw new \RuntimeException('PermissionAccessGateway 不可用');
        }
        return $gateway;
    }

    private function resolveConnectionName()
    {
        foreach ([
            $this->dbConnection,
            HostRuntime::config('flowdesk.connection', ''),
            HostRuntime::config('flowdesk.demo_connection', ''),
            HostRuntime::defaultDbConnection(''),
        ] as $candidate) {
            $name = trim((string)$candidate);
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    private function database()
    {
        if (!$this->database) {
            $db = HostRuntime::db($this->resolveConnectionName());
            if ($db === null) {
                throw new \RuntimeException('DeckCore permission storage database is unavailable.');
            }
            $this->database = $db;
        }
        return $this->database;
    }

    private function table()
    {
        if ($this->dataScopeRuleTable !== '') {
            return $this->dataScopeRuleTable;
        }
        $table = (string)HostRuntime::config('flowdesk.dataScope.tables.dataScopeRule', '');
        return $table !== '' ? $table : 'flowdesk_data_scope_rule';
    }
}
