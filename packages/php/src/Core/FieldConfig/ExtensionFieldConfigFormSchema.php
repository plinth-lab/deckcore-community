<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Page\PageFormBuilder;
use Plinth\DeckCore\Core\Page\PageFormSectionBuilder;

/**
 * 构建单功能扩展字段编辑器。
 *
 * 扩展字段不再是全局字段配置页：连接、表、字段归属和功能都由所在功能声明，
 * 操作者只需填写字段本身、JSON 容器、分组和组件行为。
 */
class ExtensionFieldConfigFormSchema
{
    /**
     * 配置扩展字段表单。
     *
     * @param PageFormBuilder $form 表单构建器。
     * @param array $context formExt 声明，包含 jsonFields/groups。
     * @param string $featureKey 当前功能 key（保留参数以兼容既有调用方）。
     * @param string $sourceApi 复用配置选项接口。
     * @param string $recordApi 复用配置详情接口。
     * @return void
     */
    public static function configure(PageFormBuilder $form, array $context, $featureKey, $sourceApi, $recordApi)
    {
        $scopeKey = trim((string)(isset($context['scopeKey']) ? $context['scopeKey'] : ''));
        $form->drawer()->width(860)->diffConfirm();
        $form->reuse('reuse_field', $recordApi, ['id', 'scope_key', 'field_code', 'field_label']);
        $form->section('base', '基础信息', function (PageFormSectionBuilder $section) use ($context, $featureKey, $sourceApi, $scopeKey) {
            $section->hidden('id', 'ID');
            // 单功能扩展表单省略了作用域选择器，但联动规则的 fieldPicker / fieldTemplate / optionValuePicker
            // 均依赖 scope_key 拉取当前业务表的候选字段，这里注入隐藏默认值以保证新建与编辑均可正常联动。
            $section->hidden('scope_key', '作用域')->defaultValue($scopeKey);
            $section->text('field_code', '字段代码')->required()->note('创建后作为扩展字段的保存键。');
            $section->text('field_label', '字段名称')->required();
            $section->checkbox('json_field', '所属JSON字段')
                ->options(self::jsonFieldOptions($context, $featureKey))
                ->defaultValue([])
                ->note('不选保存为业务表字段；多选时同一配置写入多个 JSON 容器。');
            $section->select('section_key', '表单分组')
                ->options(self::groupOptions($context))
                ->defaultValue('')
                ->note('留空为未分组。');
            $section->number('sort_order', '排序')->defaultValue(0)->note('升序展示；0 按创建顺序。');
            $section->select('component', '组件')
                ->options(FieldConfigFormSchema::fieldComponentOptions())
                ->defaultValue('text')
                ->required();
            $section->select('value_type', '值类型')
                ->options(self::valueTypeOptions())
                ->defaultValue('string');
            $section->select('status', '状态')
                ->options(FieldConfigFormSchema::statusOptions())
                ->defaultValue(1)
                ->required();
            $section->textarea('help', '字段说明')->note('显示在 help 图标或表头。');
            $section->textarea('remark', '备注')->note('内部备注。');
            $section->select('reuse_field', '复用配置')
                ->optionsApi($sourceApi)
                ->note('选中后回填配置；清空后只保留字段代码和字段名称。');
        });
        $form->section('rules', '联动与选项', function (PageFormSectionBuilder $section) use ($featureKey) {
            $section->structuredRows('option_config', '选项配置')
                ->rows(FieldConfigFormSchema::optionConfigFields(), array_merge(self::structuredRowsOptions(), [
                    'configFields' => FieldConfigFormSchema::optionConfigConfigFields(),
                ]))
                ->note('固定选项或查表选项；查表不写 SQL。')
                ->width(980);
            $section->structuredRows('option_filter_rules', '选项显示规则')
                ->rows(FieldConfigFormSchema::optionFilterRuleFields(), self::structuredRowsOptions())
                ->note('按条件过滤选项；留空显示全部。')
                ->width(780);
            $section->structuredRows('field_visibility_rules', '字段显示规则')
                ->rows(FieldConfigFormSchema::visibilityRuleFields(), self::structuredRowsOptions())
                ->note('按条件控制显示。')
                ->width(780);
            $section->structuredRows('validation_rules', '校验规则')
                ->rows(FieldConfigFormSchema::validationRuleFields(), self::structuredRowsOptions())
                ->note('按场景和字段条件校验。')
                ->width(780);
            $section->structuredRows('auto_fill_rules', '自动填充')
                ->rows(FieldConfigFormSchema::autoFillRuleFields(), self::structuredRowsOptions())
                ->note('按规则填充当前字段。')
                ->width(780);
            $section->structuredRows('additional_fields', '附加字段')
                ->rows(FieldConfigFormSchema::additionalFieldFields(), self::structuredRowsOptions())
                ->note('生成附加值，可选择保存。')
                ->width(780);
        });
    }

    /**
     * 返回 JSON 容器选项；root 仅在兼容旧数据时内部使用。
     */
    private static function jsonFieldOptions(array $context, $featureKey)
    {
        $items = [];
        foreach (array_values(array_unique(array_map('strval', (array)(isset($context['jsonFields']) ? $context['jsonFields'] : [])))) as $field) {
            if ($field === '') {
                continue;
            }
            $items[] = ['label' => (string)$field, 'value' => (string)$field];
        }
        return $items;
    }

    private static function groupOptions(array $context)
    {
        $items = [['label' => '未分组', 'value' => '']];
        foreach (array_values(array_unique(array_map('strval', (array)(isset($context['groups']) ? $context['groups'] : [])))) as $title) {
            if ($title === '') {
                continue;
            }
            $items[] = ['label' => (string)$title, 'value' => (string)$title];
        }
        return $items;
    }

    private static function valueTypeOptions()
    {
        return [
            'string' => '字符串',
            'number' => '数字',
            'boolean' => '布尔',
            'json' => 'JSON',
        ];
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
}
