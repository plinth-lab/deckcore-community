<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Page\PageFormBuilder;
use Plinth\DeckCore\Core\Page\PageFormSectionBuilder;

/** Builds the standard field-configuration editor and its dependency-aware notes. */
class FieldConfigFormSchema
{
    public static function configure(PageFormBuilder $form)
    {
        $form->drawer()->width(860);
        self::baseSection($form);
        self::storageSection($form);
        self::linkageSection($form);
        self::generatedSection($form);
    }

    /**
     * Build the selector-only editor used by the field configuration page.
     *
     * Extension field layout and generated-value settings remain owned by each
     * resource's formExt editor; this form only edits selector behavior.
     *
     * @param PageFormBuilder $form Selector configuration form builder.
     * @return void
     */
    public static function configureSelector(PageFormBuilder $form)
    {
        $form->drawer()->width(860);
        $form->section('base', '选择器信息', function (PageFormSectionBuilder $section) {
            $section->hidden('id', 'ID');
            $section->text('field_code', '字段代码')->required()->note('如：item_id。');
            $section->text('field_label', '字段名称')->required();
            $section->select('field_category', '字段类型')->options(self::fieldKindOptions())->defaultValue('common')->required();
            // 通用范围由模式和选择项唯一决定，避免手填 scope_key 被保存逻辑覆盖。
            $section->text('scope_key', '字段范围')->required()
                ->visibleWhen([['field' => 'field_category', 'operator' => '!=', 'value' => 'common']])
                ->note('填写字段所属的真实业务表。');
            $section->radio('scope_mode', '通用范围')->options([
                'all' => '全部',
                'module' => '模块',
                'feature' => '功能',
            ])->defaultValue('all')->visibleWhen(self::selectorCommonConditions());
            $section->multiSelect('scope_modules', '适用模块')
                ->options(FieldConfigScope::moduleOptions())->required()
                ->visibleWhen([
                    ['field' => 'field_category', 'operator' => '=', 'value' => 'common'],
                    ['field' => 'scope_mode', 'operator' => '=', 'value' => 'module'],
                ]);
            $section->multiSelect('scope_features', '适用功能')
                ->optionsApi('/api/flowdesk/admin/columns/featureOptions')->required()
                ->visibleWhen([
                    ['field' => 'field_category', 'operator' => '=', 'value' => 'common'],
                    ['field' => 'scope_mode', 'operator' => '=', 'value' => 'feature'],
                ]);
            $section->multiSelect('parent_json_field', '所属JSON字段')
                ->optionsApi('/api/flowdesk/admin/columns/jsonFields')
                ->dependsOn('scope_key')
                ->visibleWhen([['field' => 'field_category', 'operator' => '=', 'value' => 'json_child']]);
            $section->select('component', '选择器组件')->options(self::selectorComponentOptions())->defaultValue('select')->required();
            $section->select('value_type', '值类型')->options(self::fieldValueTypeOptions())->defaultValue('string')->required();
            $section->select('status', '状态')->options(self::statusOptions())->defaultValue(1)->required();
            $section->textarea('help', '字段说明')->note('显示在 help 图标或表头。');
            $section->textarea('remark', '备注')->note('内部备注。');
        });
        $form->section('selector', '选项与校验', function (PageFormSectionBuilder $section) {
            $section->structuredRows('option_config', '选项配置')
                ->rows(self::optionConfigFields(), array_merge(self::structuredRowsOptions(), [
                    'configFields' => self::optionConfigConfigFields(),
                ]))
                ->note('维护固定选项或受控查表选项；查表不写 SQL。')
                ->width(980);
            $section->structuredRows('option_filter_rules', '选项显示规则')
                ->rows(self::optionFilterRuleFields(), self::structuredRowsOptions())
                ->note('按条件过滤选项；留空显示全部。')
                ->width(780);
            $section->structuredRows('field_visibility_rules', '字段显示规则')
                ->rows(self::visibilityRuleFields(), self::structuredRowsOptions())
                ->note('按条件控制当前选择器是否显示。')
                ->width(780);
            $section->structuredRows('validation_rules', '校验规则')
                ->rows(self::validationRuleFields(), self::structuredRowsOptions())
                ->note('按场景和字段条件校验。')
                ->width(780);
            $section->switchField('allow_data_scope', '允许数据权限')->defaultValue(0)
                ->note('允许该选择器用于账号数据范围配置。');
        });
    }

    private static function selectorCommonConditions()
    {
        return [['field' => 'field_category', 'operator' => '=', 'value' => 'common']];
    }

    public static function statusOptions()
    {
        return [
            1 => '正常',
            0 => '停用',
        ];
    }

    public static function fieldKindOptions()
    {
        return [
            'common' => '通用字段',
            'table_field' => '业务表字段',
            'table_json' => '表JSON字段',
            'json_child' => '表JSON所属字段',
        ];
    }

    private static function baseSection(PageFormBuilder $form)
    {
        $form->section('base', '基础信息', function (PageFormSectionBuilder $section) {
            $section->hidden('id', 'ID');
            $section->text('field_code', '字段代码')->required()->note('如：tishen_account。');
            $section->text('field_label', '字段名称')->required();
            $section->select('field_category', '字段类型')->options(self::fieldKindOptions())->defaultValue('common')->required()->note('通用字段复用选项；业务表字段和 JSON 字段归属于对应真实表。');
            $section->select('scope_key', '字段范围')
                ->optionsApi('/api/flowdesk/admin/columns/optionMeta?kind=tables')
                ->visibleWhen([['field' => 'field_category', 'operator' => '!=', 'value' => 'common']])
                ->note('选择实际业务表；通用字段的适用范围在下方单独选择。');
            $section->radio('scope_mode', '通用范围')
                ->options([
                    'all' => '所有功能',
                    'module' => '指定模块',
                    'feature' => '指定功能',
                ])
                ->defaultValue('all')
                ->visibleWhen([['field' => 'field_category', 'operator' => '=', 'value' => 'common']])
                ->note('同一字段需要不同选项时分别保存配置；相同选项可复用同一范围配置。');
            $section->multiSelect('scope_modules', '适用模块')
                ->options(FieldConfigScope::moduleOptions())
                ->visibleWhen([
                    ['field' => 'field_category', 'operator' => '=', 'value' => 'common'],
                    ['field' => 'scope_mode', 'operator' => '=', 'value' => 'module'],
                ])
                ->note('可多选中文模块，保存时每个模块生成一行。');
            $section->multiSelect('scope_features', '适用功能')
                ->optionsApi('/api/flowdesk/admin/columns/featureOptions')
                ->visibleWhen([
                    ['field' => 'field_category', 'operator' => '=', 'value' => 'common'],
                    ['field' => 'scope_mode', 'operator' => '=', 'value' => 'feature'],
                ])
                ->note('只显示已注册且正在使用的功能，按中文模块分组。保存时每个功能生成一行。');
            $section->multiSelect('parent_json_field', '所属JSON字段')
                ->optionsApi('/api/flowdesk/admin/columns/jsonFields')
                ->dependsOn('scope_key')
                ->visibleWhen([['field' => 'field_category', 'operator' => '=', 'value' => 'json_child']])
                ->note('选择 JSON 容器；首项主写，其余同步。');
            $section->text('section_key', '表单分组')->visibleWhen(self::businessFieldConditions())->note('业务表单分组标识；留空使用默认分组。');
            $section->text('section_title', '分组标题')->visibleWhen(self::businessFieldConditions())->note('留空使用分组标识。');
            $section->number('sort_order', '排序')->defaultValue(0)->visibleWhen(self::businessFieldConditions())->note('升序展示；0 按创建顺序。');
            $section->select('component', '组件')->options(self::fieldComponentOptions())->defaultValue('select')->required()->visibleWhen(self::businessFieldConditions());
            $section->select('value_type', '值类型')->options(self::fieldValueTypeOptions())->defaultValue('string')->visibleWhen(self::businessFieldConditions());
            $section->select('status', '状态')->options(self::statusOptions())->defaultValue(1)->required();
            $section->textarea('help', '字段说明')->note('显示在 help 图标或表头。');
            $section->textarea('remark', '备注')->note('内部备注。');
        });
    }

    private static function storageSection(PageFormBuilder $form)
    {
        $form->section('storage', '存储与治理', function (PageFormSectionBuilder $section) {
            $section->switchField('allow_data_scope', '允许数据权限')
                ->defaultValue(0)
                ->visibleWhen(self::businessFieldConditions())
                ->note('允许该字段用于账号数据范围配置。');
            $section->structuredRows('validation_rules', '校验规则')
                ->rows(self::validationRuleFields(), self::structuredRowsOptions())
                ->note('按场景和字段条件校验。')
                ->width(780)
                ->visibleWhen(self::businessFieldConditions());
        });
    }

    private static function linkageSection(PageFormBuilder $form)
    {
        $form->section('linkage', '联动与选项', function (PageFormSectionBuilder $section) {
            $section->structuredRows('option_config', '选项配置')
                ->rows(self::optionConfigFields(), array_merge(self::structuredRowsOptions(), [
                    'configFields' => self::optionConfigConfigFields(),
                ]))
                ->note('固定选项或查表选项；查表不写 SQL。')
                ->width(980)
                ->visibleWhen(self::businessFieldConditions());
            $section->structuredRows('option_filter_rules', '选项显示规则')
                ->rows(self::optionFilterRuleFields(), self::structuredRowsOptions())
                ->note('按条件过滤选项；留空显示全部。')
                ->width(780)
                ->visibleWhen(self::businessFieldConditions());
            $section->structuredRows('field_visibility_rules', '字段显示规则')
                ->rows(self::visibilityRuleFields(), self::structuredRowsOptions())
                ->note('按条件控制显示。')
                ->width(780)
                ->visibleWhen(self::businessFieldConditions());
        });
    }

    private static function generatedSection(PageFormBuilder $form)
    {
        $form->section('generated', '自动填充与附加字段', function (PageFormSectionBuilder $section) {
            $section->structuredRows('auto_fill_rules', '自动填充')
                ->rows(self::autoFillRuleFields(), self::structuredRowsOptions())
                ->note('按规则填充当前字段。')
                ->width(780)
                ->visibleWhen(self::businessFieldConditions());
            $section->structuredRows('additional_fields', '附加字段')
                ->rows(self::additionalFieldFields(), self::structuredRowsOptions())
                ->note('生成附加值，可选择保存。')
                ->width(780)
                ->visibleWhen(self::businessFieldConditions());
        });
    }

    private static function structuredRowsOptions()
    {
        return [
            'format' => 'csv',
            'storage' => 'rows',
            'defaultMode' => 'card',
            'presentation' => 'card',
            'csvRole' => 'importExport',
        ];
    }

    private static function businessFieldConditions()
    {
        return [[
            'field' => 'field_category',
            'operator' => '!=',
            'value' => 'table_json',
        ]];
    }

    public static function optionConfigFields()
    {
        return [
            ['key' => 'role_id', 'label' => 'AUC 角色 ID', 'type' => 'number', 'required' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'auc'), 'width' => 150],
            ['key' => 'value', 'label' => '选项值', 'required' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'fixed'), 'width' => 150],
            ['key' => 'label', 'label' => '显示名称', 'required' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'fixed'), 'width' => 170],
            ['key' => 'group_value', 'label' => '分组值', 'visibleWhen' => self::rowVisibleWhen('type', 'fixed'), 'width' => 130],
            ['key' => 'group_label', 'label' => '分组名', 'visibleWhen' => self::rowVisibleWhen('type', 'fixed'), 'width' => 150],
            ['key' => 'additional_values', 'label' => '附加字段值', 'type' => 'hidden', 'storageMode' => 'json', 'clearWhenHidden' => false],
            ['key' => 'connection', 'label' => '连接名', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=connections', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 130],
            ['key' => 'table_name', 'label' => '表名', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=tables', 'dependsOn' => ['connection'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 170],
            ['key' => 'value_field', 'label' => '值字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=columns', 'dependsOn' => ['connection', 'table_name'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 135],
            ['key' => 'label_field', 'label' => '显示字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=columns', 'dependsOn' => ['connection', 'table_name'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 135],
            ['key' => 'group_field', 'label' => '分组字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=columns', 'dependsOn' => ['connection', 'table_name'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 135],
            ['key' => 'group_label_field', 'label' => '分组名字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=columns', 'dependsOn' => ['connection', 'table_name'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 145],
            ['key' => 'order_field', 'label' => '排序字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=columns', 'dependsOn' => ['connection', 'table_name'], 'remoteOnDependencyChange' => true, 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 130],
            ['key' => 'order_dir', 'label' => '排序方向', 'type' => 'select', 'options' => ['asc' => '升序', 'desc' => '降序'], 'defaultValue' => 'asc', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 100],
            ['key' => 'distinct_values', 'label' => '值去重', 'type' => 'select', 'options' => self::yesNoOptions(), 'defaultValue' => '0', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 95],
            ['key' => 'additional_fields', 'label' => '附加字段', 'type' => 'text', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 145],
            ['key' => 'chunk_size', 'label' => '每块行数', 'type' => 'number', 'defaultValue' => '5000', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 105],
            ['key' => 'lazy_render', 'label' => '前端懒渲染', 'type' => 'select', 'options' => self::yesNoOptions(), 'defaultValue' => '0', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 110],
            ['key' => 'source_field_ref', 'label' => '源字段', 'type' => 'select', 'optionsApi' => '/api/flowdesk/admin/columns/optionMeta?kind=field_sources', 'visibleWhen' => self::rowVisibleWhen('type', 'field'), 'width' => 240],
            ['key' => 'cache_ttl', 'label' => '缓存秒数', 'defaultValue' => '3600', 'visibleWhen' => self::rowVisibleWhen('type', 'table'), 'width' => 105],
        ];
    }

    private static function optionConfigConfigFields()
    {
        return [
            ['key' => 'type', 'label' => '选项分类', 'type' => 'select', 'options' => self::optionConfigTypeOptions(), 'defaultValue' => 'fixed', 'required' => true, 'width' => 140],
            ['key' => 'display_option', 'label' => '选项显示', 'type' => 'select', 'options' => self::optionDisplayOptions(), 'defaultValue' => 'label', 'width' => 115],
            ['key' => 'display_group', 'label' => '分组显示', 'type' => 'select', 'options' => self::optionDisplayOptions(), 'defaultValue' => 'label', 'width' => 115],
        ];
    }

    public static function validationRuleFields()
    {
        return [
            ['key' => 'type', 'label' => '规则', 'type' => 'select', 'options' => [
                'required' => '必填',
            ], 'defaultValue' => 'required', 'required' => true],
            ['key' => 'required_type', 'label' => '必填类型', 'type' => 'select', 'options' => self::requiredTypeOptions(), 'defaultValue' => 'create', 'required' => true, 'width' => 120],
            ['key' => 'driver', 'label' => '驱动字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('required_type', 'field')],
            ['key' => 'operator', 'label' => '条件', 'type' => 'select', 'options' => self::conditionOperatorOptions(), 'defaultValue' => '=', 'visibleWhen' => self::rowVisibleWhen('required_type', 'field')],
            ['key' => 'value', 'label' => '条件值', 'type' => 'optionValuePicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields?include_options=1', 'dependsOn' => ['scope_key', 'driver'], 'remoteOnDependencyChange' => true, 'multiple' => true, 'freeInput' => true, 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('required_type', 'field')],
            ['key' => 'scene', 'label' => '场景key', 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('required_type', 'custom'), 'width' => 120],
            ['key' => 'message', 'label' => '提示', 'storageMode' => 'text'],
        ];
    }

    private static function requiredTypeOptions()
    {
        return [
            'create' => '创建时',
            'edit' => '编辑时',
            'field' => '字段条件',
            'custom' => '自定义场景',
        ];
    }

    public static function optionFilterRuleFields()
    {
        return [
            ['key' => 'driver', 'label' => '驱动字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'required' => true],
            ['key' => 'operator', 'label' => '条件', 'type' => 'select', 'options' => self::conditionOperatorOptions(), 'defaultValue' => '='],
            ['key' => 'value', 'label' => '条件值', 'type' => 'optionValuePicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields?include_options=1', 'dependsOn' => ['scope_key', 'driver'], 'remoteOnDependencyChange' => true, 'multiple' => true, 'freeInput' => true, 'required' => true, 'storageMode' => 'text'],
            ['key' => 'option_values', 'label' => '可选项值', 'type' => 'optionValuePicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields?include_options=1', 'dependsOn' => ['scope_key', 'field_code'], 'optionSourceField' => 'field_code', 'remoteOnDependencyChange' => true, 'multiple' => true, 'storageMode' => 'text'],
            ['key' => 'option_order', 'label' => '按选项值顺序排列', 'type' => 'select', 'options' => self::yesNoOptions()],
            ['key' => 'option_labels', 'label' => '选项文案覆盖（每行值=文案）', 'type' => 'text', 'multiline' => true],
            ['key' => 'option_groups', 'label' => '可选项分组', 'type' => 'hidden', 'storageMode' => 'text', 'clearWhenHidden' => false],
        ];
    }

    public static function visibilityRuleFields()
    {
        return [
            ['key' => 'driver', 'label' => '驱动字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'required' => true],
            ['key' => 'operator', 'label' => '条件', 'type' => 'select', 'options' => self::conditionOperatorOptions(), 'defaultValue' => '='],
            ['key' => 'value', 'label' => '条件值', 'type' => 'optionValuePicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields?include_options=1', 'dependsOn' => ['scope_key', 'driver'], 'remoteOnDependencyChange' => true, 'multiple' => true, 'freeInput' => true, 'required' => true, 'storageMode' => 'text'],
            ['key' => 'visible', 'label' => '是否显示', 'type' => 'select', 'options' => self::yesNoOptions()],
        ];
    }

    /**
     * 自动填充规则编辑项。来源变化策略用于字段或附加值来源：交互时来源变化
     * 触发一次，保存端仅填充空值，避免覆盖用户随后手动选择的值。
     *
     * @return array
     */
    public static function autoFillRuleFields()
    {
        return [
            ['key' => 'source_type', 'label' => '来源', 'type' => 'select', 'options' => self::autoFillSourceTypeOptions(), 'defaultValue' => 'fixed', 'required' => true, 'width' => 115],
            ['key' => 'value', 'label' => '固定值', 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('source_type', 'fixed'), 'width' => 180],
            ['key' => 'source_field', 'label' => '来源字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhenAny('source_type', ['field', 'additional', 'server']), 'width' => 160],
            ['key' => 'additional_key', 'label' => '附加键', 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('source_type', 'additional'), 'width' => 150],
            ['key' => 'template', 'label' => '模板', 'type' => 'fieldTemplate', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('source_type', 'template'), 'width' => 260],
            ['key' => 'overwrite', 'label' => '覆盖策略', 'type' => 'select', 'options' => [
                'empty' => '空值时填充',
                'always' => '总是覆盖',
                'source_change' => '来源变化时填充',
            ], 'defaultValue' => 'empty', 'visibleWhen' => self::rowVisibleWhenAny('source_type', ['fixed', 'field', 'additional', 'template']), 'width' => 120],
        ];
    }

    public static function additionalFieldFields()
    {
        return [
            ['key' => 'save', 'label' => '是否保存', 'type' => 'select', 'options' => self::yesNoOptions(), 'defaultValue' => '0', 'width' => 100],
            ['key' => 'source_field', 'label' => '来源字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'storageMode' => 'text', 'required' => true, 'width' => 160],
            ['key' => 'additional_key', 'label' => '附加键', 'storageMode' => 'text', 'required' => true, 'width' => 140],
            ['key' => 'label', 'label' => '展示名称', 'storageMode' => 'text', 'width' => 150],
            ['key' => 'target_field', 'label' => '目标字段', 'type' => 'fieldPicker', 'optionsApi' => '/api/flowdesk/admin/columns/fields', 'dependsOn' => ['scope_key'], 'remoteOnDependencyChange' => true, 'storageMode' => 'text', 'visibleWhen' => self::rowVisibleWhen('save', '1'), 'width' => 160],
        ];
    }

    private static function optionConfigTypeOptions()
    {
        return [
            'fixed' => '固定选项',
            'table' => '查表选项',
            'field' => '复用字段选项',
            'auc' => 'AUC 角色账号',
        ];
    }

    private static function optionDisplayOptions()
    {
        return [
            'label' => '只显示名称',
            'value' => '只显示值',
            'value_label' => '值名都显示',
        ];
    }

    private static function conditionOperatorOptions()
    {
        return [
            '=' => '等于',
            '!=' => '不等于',
            'in' => '属于',
            'not in' => '不属于',
        ];
    }

    private static function yesNoOptions()
    {
        return [
            '1' => '是',
            '0' => '否',
        ];
    }

    private static function autoFillSourceTypeOptions()
    {
        return [
            'fixed' => '固定值',
            'field' => '字段值',
            'additional' => '附加字段值',
            'server' => '服务端跟随',
            'template' => '模板',
        ];
    }

    public static function fieldComponentOptions()
    {
        return [
            'text' => '文本',
            'readonlyText' => '只读文本',
            'textarea' => '多行文本',
            'select' => '单选',
            'radio' => '单选按钮',
            'multiSelect' => '多选',
            'checkbox' => '复选框',
            'switch' => '开关',
            'number' => '数字',
            'upload' => '上传',
        ];
    }

    /** @return array<string,string> Components that this page is allowed to edit. */
    public static function selectorComponentOptions()
    {
        return [
            'select' => '单选',
            'radio' => '单选按钮',
            'multiSelect' => '多选',
            'checkbox' => '复选框',
        ];
    }

    private static function fieldValueTypeOptions()
    {
        return [
            'string' => '字符串',
            'number' => '数字',
            'boolean' => '布尔',
            'json' => 'JSON',
        ];
    }

    private static function rowVisibleWhen($field, $value)
    {
        return [
            'logic' => 'and',
            'conditions' => [[
                'field' => $field,
                'operator' => '=',
                'value' => $value,
            ]],
        ];
    }

    private static function rowVisibleWhenAny($field, array $values)
    {
        return [
            'logic' => 'and',
            'conditions' => [[
                'field' => $field,
                'operator' => 'in',
                'values' => array_values($values),
            ]],
        ];
    }
}
