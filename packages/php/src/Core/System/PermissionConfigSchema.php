<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Page\PageActionBuilder;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;
use Plinth\DeckCore\Core\Page\PageFormBuilder;
use Plinth\DeckCore\Core\Page\PageFormSectionBuilder;
use Plinth\DeckCore\Core\Page\PageSchema;
use Plinth\DeckCore\Core\Page\PageTableBuilder;
use Plinth\DeckCore\Core\Resource\ResourceDefinition;

/**
 * 权限配置页面的纯资源声明与 PageSchema 构建器。
 */
class PermissionConfigSchema
{
    /**
     * @param string $controllerClass
     * @return ResourceDefinition
     */
    public static function resourceDefinition($controllerClass)
    {
        return ResourceDefinition::make('flowdesk-permission', '权限配置', '', 'permission', 'flowdesk-system', '系统配置', 'layui-icon-set')
            ->featureModule('系统配置')
            ->featureInUse(true)
            ->permissionExempt()
            ->resourcePath('system', 'permission')
            ->permissionPath('/flowdesk/system/permission/index')
            ->controller((string)$controllerClass)
            ->crudRoutes(false)
            ->get('bySubject')
            ->get('fields')
            ->get('accounts')
            ->get('gameTree')
            ->post('dryRun')
            ->post('saveBatch')
            ->post('createAccountPermission')
            ->post('editAccountPermission')
            ->post('togglePermissionSwitch')
            ->post('adjustPermissionAccounts')
            ->post('initializeAccountPermissions');
    }

    /**
     * @return array
     */
    public static function resourceSubmittedActions()
    {
        return [
            ['method' => 'createAccountPermission', 'permission' => '/admin/flowdesk_permission/post'],
            ['method' => 'editAccountPermission', 'permission' => '/admin/flowdesk_permission/post'],
            ['method' => 'togglePermissionSwitch', 'permission' => '/admin/flowdesk_permission/post'],
            ['method' => 'adjustPermissionAccounts', 'permission' => '/admin/flowdesk_permission/adjust'],
            ['method' => 'initializeAccountPermissions', 'permission' => '/admin/flowdesk_permission/init'],
        ];
    }

    /**
     * 构建账号权限管理页面 PageSchema。
     *
     * @param ResourceDefinition $definition
     * @param array $config 支持 scopeKey、featureKey、fields、dimensions、roleTags、capabilities、exportColumns 等配置。
     * @return PageSchema
     */
    public static function pageSchema(ResourceDefinition $definition, array $config = [])
    {
        $scopeKey = isset($config['scopeKey']) ? (string)$config['scopeKey'] : 'default';
        $featureKey = isset($config['featureKey']) ? (string)$config['featureKey'] : 'flowdesk.default';
        $fields = isset($config['fields']) && is_array($config['fields']) ? $config['fields'] : [];
        $dimensions = isset($config['dimensions']) && is_array($config['dimensions']) ? $config['dimensions'] : [];
        $roleTags = isset($config['roleTags']) && is_array($config['roleTags']) ? $config['roleTags'] : [];
        $capabilities = isset($config['capabilities']) && is_array($config['capabilities']) ? $config['capabilities'] : [];
        $exportColumns = isset($config['exportColumns']) && is_array($config['exportColumns']) ? $config['exportColumns'] : [];
        $labelResolver = isset($config['fieldLabelResolver']) && is_callable($config['fieldLabelResolver'])
            ? $config['fieldLabelResolver']
            : function ($fieldKey, $label) {
                return (string)$label;
            };

        $roleTagFilterOptions = self::roleTagFilterOptions($roleTags);
        $specialPermissionFilterOptions = self::specialPermissionFilterOptions($capabilities);
        $adjustActionOptions = self::adjustActionOptions($dimensions);
        $adjustExportCapOptions = self::adjustExportCapOptions();
        $adjustCapabilityOptions = self::adjustCapabilityOptions($capabilities);
        $tableSwitchCols = self::capabilityTableColumns($capabilities);
        $filterDefs = isset($dimensions['filters']) && is_array($dimensions['filters']) ? $dimensions['filters'] : [];
        $hierarchyPair = isset($dimensions['hierarchyPair']) && is_array($dimensions['hierarchyPair']) ? $dimensions['hierarchyPair'] : null;
        $adjustDimFields = isset($dimensions['adjustFields']) && is_array($dimensions['adjustFields']) ? $dimensions['adjustFields'] : [];
        $exportScopeField = isset($dimensions['exportScope']) && is_array($dimensions['exportScope']) ? $dimensions['exportScope'] : null;

        return $definition->withCrudApis(DeckCore::page('flowdesk.config.permission', 'DeckCore权限配置'))
            ->metadataApi('fields', '/api/flowdesk/admin/permission/fields')
            ->metadataApi('accounts', '/api/flowdesk/admin/permission/accounts')
            ->filters(function (PageFilterBuilder $filter) use (
                $scopeKey,
                $roleTagFilterOptions,
                $specialPermissionFilterOptions,
                $filterDefs
            ) {
                $filter->multiSelect('subject_key')
                    ->hint('账号')
                    ->optionsApi('/api/flowdesk/admin/permission/accounts?grouped=1')
                    ->width(220);
                $filter->multiSelect('role_tags')
                    ->hint('角色标签')
                    ->options($roleTagFilterOptions)
                    ->width(180);
                if (!empty($filterDefs)) {
                    foreach ($filterDefs as $def) {
                        $type = isset($def['type']) ? (string)$def['type'] : 'fieldOptions';
                        if ($type === 'specialPerms') {
                            $filter->multiSelect(isset($def['field']) ? (string)$def['field'] : 'special_perms')
                                ->hint(isset($def['hint']) ? (string)$def['hint'] : '导出/特殊权限')
                                ->options($specialPermissionFilterOptions)
                                ->width(isset($def['width']) ? (int)$def['width'] : 190);
                        } elseif ($type === 'scopeType') {
                            $filter->singleSelect(isset($def['field']) ? (string)$def['field'] : 'scope_type')
                                ->hint(isset($def['hint']) ? (string)$def['hint'] : '范围类型')
                                ->options(isset($def['options']) && is_array($def['options']) ? $def['options'] : [])
                                ->width(isset($def['width']) ? (int)$def['width'] : 150);
                        } else {
                            $fieldCode = isset($def['field']) ? (string)$def['field'] : '';
                            if ($fieldCode === '') {
                                continue;
                            }
                            $filter->multiSelect($fieldCode)
                                ->hint(isset($def['hint']) ? (string)$def['hint'] : $fieldCode)
                                ->optionsApi('/api/flowdesk/admin/permission/fields?scope_key=' . rawurlencode($scopeKey) . '&include_options=1&field_code=' . rawurlencode($fieldCode))
                                ->width(isset($def['width']) ? (int)$def['width'] : 180);
                        }
                    }
                } else {
                    $filter->multiSelect('special_perms')
                        ->hint('导出/特殊权限')
                        ->options($specialPermissionFilterOptions)
                        ->width(190);
                }
            })
            ->table('subject_key', function (PageTableBuilder $table) use ($tableSwitchCols) {
                $switchOpts = [0 => '关', 1 => '开'];
                $table->pageSize(50)->pageSizes([20, 50, 100])->selection('none');
                $table->cellCopy()->freezeColumns(2)->reorderColumns();
                $table->text('id', 'ID')->fixedLeft();
                $table->text('subject_label', '账号')->fixedLeft();
                $table->tag('role_tags_label', '角色标签')->tagMaxVisible(0);
                $table->tag('field_label', '数据范围')->tagMaxVisible(0);
                $table->detail('values_detail', '权限详情')->width(92);
                $table->text('export_enabled', '数据导出')->switchAction('togglePermissionSwitch', 'export_enabled', $switchOpts)->width(78);
                $table->text('export_allow_ai', 'AI 取数')->switchAction('togglePermissionSwitch', 'export_allow_ai', $switchOpts)->width(78);
                $table->text('export_allow_sql', 'SQL 视图')->switchAction('togglePermissionSwitch', 'export_allow_sql', $switchOpts)->width(80);
                $table->text('export_approver', '可审批')->switchAction('togglePermissionSwitch', 'export_approver', $switchOpts)->width(74);
                $table->text('export_approver_notify', '审批通知')->switchAction('togglePermissionSwitch', 'export_approver_notify', $switchOpts)->width(82);
                foreach ($tableSwitchCols as $col) {
                    $table->text($col['field'], $col['label'])
                        ->switchAction('togglePermissionSwitch', $col['field'], $switchOpts)
                        ->width($col['width']);
                }
                $table->text('updated_at', '更新时间');
                $table->actions(['editAccountPermission'])->fixedRight();
            })
            ->actions(function (PageActionBuilder $action) {
                $action->create('createAccountPermission', '创建权限')
                    ->form('accountPermissionForm')
                    ->submit('createAccountPermission', '/admin/flowdesk_permission/post');
                $action->edit('editAccountPermission', '编辑')
                    ->form('accountPermissionForm')
                    ->submit('editAccountPermission', '/admin/flowdesk_permission/post');
                $action->row('togglePermissionSwitch', '切换权限')
                    ->api('/api/flowdesk/admin/permission/togglePermissionSwitch')
                    ->defaults(['__fd_confirm_mode' => 'server'])
                    ->reload(false);
                $action->toolbar('adjustPermissionAccounts', '调整权限')
                    ->form('adjustPermissionForm')
                    ->submit('adjustPermissionAccounts', '/admin/flowdesk_permission/adjust');
                $action->toolbar('initializeAccountPermissions', '初始化账号权限')
                    ->form('initializePermissionForm')
                    ->submit('initializeAccountPermissions', '/admin/flowdesk_permission/init')
                    ->confirm('初始化账号权限', '默认跳过已有权限账号，只补齐未初始化账号。');
            })
            ->form('accountPermissionForm', '账号数据权限', function (PageFormBuilder $form) use (
                $scopeKey,
                $featureKey,
                $fields,
                $roleTags,
                $capabilities,
                $exportColumns,
                $labelResolver,
                $hierarchyPair,
                $exportScopeField
            ) {
                $form->drawer()->width(980)->diffConfirm();
                $form->section('base', '账号与角色', function (PageFormSectionBuilder $section) use ($featureKey, $roleTags) {
                    $section->hidden('feature_key', '功能键')->defaultValue($featureKey);
                    $section->select('subject_key', '账号')
                        ->optionsApi('/api/flowdesk/admin/permission/accounts')
                        ->placeholder('请选择账号')
                        ->required()
                        ->disabledOnEdit()
                        ->edit('label');
                    $section->checkbox('role_tags', '角色标签')
                        ->options($roleTags);
                });

                $fieldKeys = array_map(function ($f) {
                    return isset($f['value']) ? (string)$f['value'] : (isset($f['field_key']) ? (string)$f['field_key'] : '');
                }, $fields);

                $skipFields = [];
                if ($hierarchyPair !== null) {
                    $parentField = isset($hierarchyPair['parentField']) ? (string)$hierarchyPair['parentField'] : '';
                    $childField = isset($hierarchyPair['childField']) ? (string)$hierarchyPair['childField'] : '';
                    if ($parentField !== '' && $childField !== ''
                        && in_array($parentField, $fieldKeys, true)
                        && in_array($childField, $fieldKeys, true)
                    ) {
                        $skipFields[$parentField] = true;
                        $skipFields[$childField] = true;
                        $parentLabel = isset($hierarchyPair['parentLabel']) ? (string)$hierarchyPair['parentLabel'] : $parentField;
                        $childLabel = isset($hierarchyPair['childLabel']) ? (string)$hierarchyPair['childLabel'] : $childField;
                        $sectionKey = isset($hierarchyPair['sectionKey']) ? (string)$hierarchyPair['sectionKey'] : 'scope_hierarchy';
                        $sectionTitle = isset($hierarchyPair['sectionTitle']) ? (string)$hierarchyPair['sectionTitle'] : '层级权限';
                        $customField = isset($hierarchyPair['customField']) ? (string)$hierarchyPair['customField'] : '__hierarchy_matrix';
                        $customLabel = isset($hierarchyPair['customLabel']) ? (string)$hierarchyPair['customLabel'] : '权限范围';
                        $customRenderer = isset($hierarchyPair['customRenderer']) ? (string)$hierarchyPair['customRenderer'] : 'game-permission-matrix';
                        $form->section($sectionKey, $sectionTitle, function (PageFormSectionBuilder $section) use (
                            $parentField,
                            $parentLabel,
                            $childField,
                            $childLabel,
                            $customField,
                            $customLabel,
                            $customRenderer
                        ) {
                            $section->hidden('scope_all__' . $parentField, $parentLabel . '不限制');
                            $section->hidden('scope_values__' . $parentField, $parentLabel);
                            $section->hidden('scope_denied__' . $parentField, '排除' . $parentLabel);
                            $section->hidden('scope_all__' . $childField, $childLabel . '不限制');
                            $section->hidden('scope_values__' . $childField, $childLabel);
                            $section->hidden('scope_denied__' . $childField, '排除' . $childLabel);
                            $section->custom($customField, $customLabel, $customRenderer);
                        });
                    }
                }

                foreach ($fields as $field) {
                    $fieldKey = isset($field['value']) ? (string)$field['value'] : (isset($field['field_key']) ? (string)$field['field_key'] : '');
                    if ($fieldKey === '' || isset($skipFields[$fieldKey])) {
                        continue;
                    }
                    $rawLabel = isset($field['label']) ? (string)$field['label'] : $fieldKey;
                    $label = (string)call_user_func($labelResolver, $fieldKey, $rawLabel);
                    $form->section('scope_' . $fieldKey, $label, function (PageFormSectionBuilder $section) use ($fieldKey, $label, $scopeKey) {
                        $section->switchField('scope_all__' . $fieldKey, $label . '不限制')
                            ->note('开启后表示拥有该字段全部权限；如需排除个别值，请在下方选择。');
                        $section->multiSelect('scope_values__' . $fieldKey, $label)
                            ->optionsApi('/api/flowdesk/admin/permission/fields?scope_key=' . rawurlencode($scopeKey) . '&include_options=1&field_code=' . rawurlencode($fieldKey))
                            ->placeholder('请选择' . $label)
                            ->visibleWhen([[
                                'field' => 'scope_all__' . $fieldKey,
                                'operator' => 'notIn',
                                'value' => '1',
                            ]])
                            ->clearWhenHidden()
                            ->optionPanelMaxWidth(400)
                            ->virtualThreshold(120);
                        $section->multiSelect('scope_denied__' . $fieldKey, '排除' . $label)
                            ->optionsApi('/api/flowdesk/admin/permission/fields?scope_key=' . rawurlencode($scopeKey) . '&include_options=1&field_code=' . rawurlencode($fieldKey))
                            ->placeholder('请选择排除的' . $label)
                            ->visibleWhen([[
                                'field' => 'scope_all__' . $fieldKey,
                                'operator' => 'in',
                                'value' => '1',
                            ]])
                            ->clearWhenHidden()
                            ->note('不限制范围中排除这些值。')
                            ->optionPanelMaxWidth(400)
                            ->virtualThreshold(120);
                    });
                }

                $form->section('data_export_access', '数据导出权限', function (PageFormSectionBuilder $section) use ($scopeKey, $exportColumns, $exportScopeField) {
                    $section->switchField('export_enabled', '开通数据导出')
                        ->note('关闭时该账号打开「数据导出」仅能看到权限开通申请页；「管理员」角色默认已开通。');
                    $section->switchField('export_allow_ai', '允许 AI 自由取数')
                        ->visibleWhen([['field' => 'export_enabled', 'operator' => 'in', 'value' => '1']])
                        ->note('开启后可使用 AI 对话生成自定义取数 SQL 并导出。');
                    $section->switchField('export_allow_sql', '允许查看/调整 SQL')
                        ->visibleWhen([['field' => 'export_enabled', 'operator' => 'in', 'value' => '1']])
                        ->note('开启后可在数据导出中查看并微调 SQL；「管理员」「后台开发」默认具备该能力。');
                    if ($exportScopeField !== null && !empty($exportScopeField['name']) && !empty($exportScopeField['sourceField'])) {
                        $section->multiSelect((string)$exportScopeField['name'], (string)$exportScopeField['label'])
                            ->optionsApi('/api/flowdesk/admin/permission/fields?scope_key=' . rawurlencode($scopeKey) . '&include_options=1&field_code=' . rawurlencode((string)$exportScopeField['sourceField']))
                            ->placeholder(isset($exportScopeField['placeholder']) ? (string)$exportScopeField['placeholder'] : '')
                            ->visibleWhen([['field' => 'export_enabled', 'operator' => 'in', 'value' => '1']])
                            ->note(isset($exportScopeField['note']) ? (string)$exportScopeField['note'] : '')
                            ->optionPanelMaxWidth(400)
                            ->virtualThreshold(120);
                    }
                    $section->multiSelect('export_allowed_columns', '导出字段白名单')
                        ->options($exportColumns)
                        ->placeholder('留空则允许全部标准维度与指标字段')
                        ->visibleWhen([['field' => 'export_enabled', 'operator' => 'in', 'value' => '1']])
                        ->note('可选：限制该账号允许导出的字段，留空表示不限制字段。');
                    $section->switchField('export_approver', '可审批导出申请')
                        ->note('开启后可审批其他账号的数据导出权限申请；「管理员」角色默认具备审批权限。');
                    $section->switchField('export_approver_notify', '接收审批通知')
                        ->visibleWhenAny([
                            ['field' => 'role_tags', 'operator' => 'in', 'value' => 'admin'],
                            ['field' => 'export_approver', 'operator' => 'in', 'value' => '1'],
                        ])
                        ->clearWhenHidden()
                        ->note('仅具备审批权限时可配置；开启后才会收到新导出权限申请的站内/飞书提醒，不会默认推给所有管理员。');
                });

                if (!empty($capabilities)) {
                    $form->section('sensitive_capabilities', '敏感操作与指标权限', function (PageFormSectionBuilder $section) use ($capabilities) {
                        foreach ($capabilities as $cap) {
                            $key = isset($cap['key']) ? trim((string)$cap['key']) : '';
                            if ($key === '') {
                                continue;
                            }
                            $label = isset($cap['label']) ? (string)$cap['label'] : $key;
                            $desc = isset($cap['desc']) && trim((string)$cap['desc']) !== ''
                                ? trim((string)$cap['desc'])
                                : ('开启后具备' . $label . '；「管理员」默认具备。');
                            $section->switchField('cap_' . $key, $label)->note($desc);
                        }
                    });
                }
            })
            ->form('adjustPermissionForm', '批量调整权限', function (PageFormBuilder $form) use (
                $scopeKey,
                $featureKey,
                $roleTags,
                $adjustActionOptions,
                $adjustExportCapOptions,
                $adjustCapabilityOptions,
                $adjustDimFields
            ) {
                $form->drawer()->width(820)->diffConfirm();
                $form->section('base', '批量调整操作', function (PageFormSectionBuilder $section) use (
                    $scopeKey,
                    $featureKey,
                    $roleTags,
                    $adjustActionOptions,
                    $adjustExportCapOptions,
                    $adjustCapabilityOptions,
                    $adjustDimFields
                ) {
                    $section->hidden('feature_key', '功能键')->defaultValue($featureKey);
                    $section->multiSelect('adjust_subject_keys', '目标账号')
                        ->optionsApi('/api/flowdesk/admin/permission/accounts?grouped=1')
                        ->placeholder('请选择要调整的账号（可多选，按角色标签分组）')
                        ->required()
                        ->note('仅对选中的账号执行增量增减，不会影响未选中的其他账号。')
                        ->optionPanelMaxWidth(420)
                        ->virtualThreshold(120);
                    $section->select('adjust_action', '调整行为')
                        ->options($adjustActionOptions)
                        ->placeholder('请选择调整行为')
                        ->required();
                    foreach ($adjustDimFields as $dim) {
                        $input = isset($dim['input']) ? (string)$dim['input'] : '';
                        $fieldCode = isset($dim['field']) ? (string)$dim['field'] : '';
                        $actions = isset($dim['actions']) ? (string)$dim['actions'] : '';
                        if ($input === '' || $fieldCode === '' || $actions === '') {
                            continue;
                        }
                        $label = isset($dim['label']) ? (string)$dim['label'] : $fieldCode;
                        $section->multiSelect($input, $label)
                            ->optionsApi('/api/flowdesk/admin/permission/fields?scope_key=' . rawurlencode($scopeKey) . '&include_options=1&field_code=' . rawurlencode($fieldCode))
                            ->placeholder('请选择要增加或移除的' . $label)
                            ->visibleWhen([['field' => 'adjust_action', 'operator' => 'in', 'value' => $actions]])
                            ->clearWhenHidden()
                            ->optionPanelMaxWidth(420)
                            ->virtualThreshold(120);
                    }
                    $section->checkbox('adjust_role_tags', '角色标签')
                        ->options($roleTags)
                        ->visibleWhen([['field' => 'adjust_action', 'operator' => 'in', 'value' => 'add_role_tags,remove_role_tags']])
                        ->clearWhenHidden();
                    $section->checkbox('adjust_export_caps', '导出权限项')
                        ->options($adjustExportCapOptions)
                        ->visibleWhen([['field' => 'adjust_action', 'operator' => 'in', 'value' => 'grant_export,revoke_export']])
                        ->clearWhenHidden()
                        ->note('开通 AI 自由取数 / SQL 视图时会自动开通数据导出；关闭数据导出时同步关闭子能力；接收审批通知仅对管理员或可审批账号生效。');
                    if (!empty($adjustCapabilityOptions)) {
                        $section->checkbox('adjust_capabilities', '敏感权限项')
                            ->options($adjustCapabilityOptions)
                            ->visibleWhen([['field' => 'adjust_action', 'operator' => 'in', 'value' => 'grant_capability,revoke_capability']])
                            ->clearWhenHidden();
                    }
                });
            })
            ->form('initializePermissionForm', '初始化账号权限', function (PageFormBuilder $form) use ($featureKey) {
                $form->drawer()->width(680);
                $form->section('base', '初始化设置', function (PageFormSectionBuilder $section) use ($featureKey) {
                    $section->hidden('feature_key', '功能键')->defaultValue($featureKey);
                    $section->switchField('overwrite', '覆盖已有账号')
                        ->note('默认不覆盖已有权限；勾选后会按宿主配置重写账号权限。');
                });
            })
            ->permission('createAccountPermission', true)
            ->permission('editAccountPermission', true)
            ->permission('togglePermissionSwitch', true)
            ->permission('adjustPermissionAccounts', true)
            ->permission('initializeAccountPermissions', true)
            ->columnPrefs()
            ->tablePreferences()
            ->cellCopy()
            ->watermark('DeckCore 权限配置')
            ->description('维护账号对业务字段的数据范围；规则只保存到 flowdesk_data_scope_rule。')
            ->tableHeight(620);
    }

    private static function roleTagFilterOptions(array $roleTags)
    {
        $options = [];
        foreach ($roleTags as $item) {
            if (!is_array($item) || !isset($item['value'])) {
                continue;
            }
            $options[] = [
                'label' => isset($item['label']) ? (string)$item['label'] : (string)$item['value'],
                'value' => (string)$item['value'],
            ];
        }
        $options[] = ['label' => '未打标签', 'value' => '__none'];
        return $options;
    }

    private static function specialPermissionFilterOptions(array $capabilities)
    {
        $options = [
            ['label' => '开通数据导出', 'value' => 'export:enabled'],
            ['label' => '允许 AI 自由取数', 'value' => 'export:allow_ai'],
            ['label' => '允许查看/调整 SQL', 'value' => 'export:allow_sql'],
            ['label' => '可审批导出申请', 'value' => 'export:can_approve'],
            ['label' => '接收审批通知', 'value' => 'export:approver_notify'],
        ];
        foreach ($capabilities as $cap) {
            $key = isset($cap['key']) ? trim((string)$cap['key']) : '';
            if ($key === '') {
                continue;
            }
            $options[] = [
                'label' => isset($cap['label']) ? (string)$cap['label'] : $key,
                'value' => 'cap:' . $key,
            ];
        }
        return $options;
    }

    private static function adjustActionOptions(array $dimensions)
    {
        $options = [];
        foreach (isset($dimensions['adjustActions']) && is_array($dimensions['adjustActions']) ? $dimensions['adjustActions'] : [] as $item) {
            if (is_array($item) && isset($item['value'], $item['label'])) {
                $options[] = [
                    'label' => (string)$item['label'],
                    'value' => (string)$item['value'],
                ];
            }
        }
        $options[] = ['label' => '增加角色标签', 'value' => 'add_role_tags'];
        $options[] = ['label' => '移除角色标签', 'value' => 'remove_role_tags'];
        $options[] = ['label' => '开通导出权限', 'value' => 'grant_export'];
        $options[] = ['label' => '关闭导出权限', 'value' => 'revoke_export'];
        $options[] = ['label' => '开通敏感权限', 'value' => 'grant_capability'];
        $options[] = ['label' => '关闭敏感权限', 'value' => 'revoke_capability'];
        return $options;
    }

    private static function adjustExportCapOptions()
    {
        return [
            ['label' => '开通数据导出', 'value' => 'enabled'],
            ['label' => '允许 AI 自由取数', 'value' => 'allow_ai'],
            ['label' => '允许查看/调整 SQL', 'value' => 'allow_sql'],
            ['label' => '可审批导出申请', 'value' => 'can_approve'],
            ['label' => '接收审批通知', 'value' => 'approver_notify'],
        ];
    }

    private static function adjustCapabilityOptions(array $capabilities)
    {
        $options = [];
        foreach ($capabilities as $cap) {
            $key = isset($cap['key']) ? trim((string)$cap['key']) : '';
            if ($key === '') {
                continue;
            }
            $options[] = [
                'label' => isset($cap['label']) ? (string)$cap['label'] : $key,
                'value' => $key,
            ];
        }
        return $options;
    }

    private static function capabilityTableColumns(array $capabilities)
    {
        $cols = [];
        foreach ($capabilities as $cap) {
            $key = isset($cap['key']) ? trim((string)$cap['key']) : '';
            if ($key === '') {
                continue;
            }
            $label = isset($cap['short']) && trim((string)$cap['short']) !== ''
                ? trim((string)$cap['short'])
                : (isset($cap['label']) ? (string)$cap['label'] : $key);
            $width = mb_strlen($label, 'UTF-8') >= 5 ? 92 : 82;
            $cols[] = [
                'field' => 'cap_' . $key,
                'label' => $label,
                'width' => $width,
            ];
        }
        return $cols;
    }
}
