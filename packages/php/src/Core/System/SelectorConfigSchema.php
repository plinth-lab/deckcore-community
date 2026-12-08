<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\FieldConfig\FieldConfigFormSchema;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigScope;
use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Page\PageActionBuilder;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;
use Plinth\DeckCore\Core\Page\PageFormBuilder;
use Plinth\DeckCore\Core\Page\PageFormSectionBuilder;
use Plinth\DeckCore\Core\Page\PageTableBuilder;
use Plinth\DeckCore\Core\Resource\ResourceDefinition;

/**
 * 选择器配置页的纯资源声明与 PageSchema 构建器。
 */
class SelectorConfigSchema
{
    /**
     * @param string $controllerClass
     * @return ResourceDefinition
     */
    public static function resourceDefinition($controllerClass)
    {
        return ResourceDefinition::make('flowdesk-columns', '选择器配置', '', 'columns', 'flowdesk-system', '系统配置', 'layui-icon-set')
            ->featureModule('系统配置')
            ->featureInUse(true)
            ->permissionExempt()
            ->resourcePath('system', 'field_config')
            ->permissionPath('/flowdesk/system/field_config/index')
            ->controller((string)$controllerClass)
            ->crudRoutes(true)
            ->get('jsonFields')
            ->get('fields')
            ->get('options')
            ->get('optionMeta')
            ->get('featureOptions')
            ->get('order');
    }

    /**
     * @param ResourceDefinition $definition
     * @param string $defaultOrderScopeKey
     * @return \Plinth\DeckCore\Core\Page\PageSchema
     */
    public static function pageSchema(ResourceDefinition $definition, $defaultOrderScopeKey = '')
    {
        $defaultOrderScopeKey = trim((string)$defaultOrderScopeKey);
        return $definition->withCrudApis(DeckCore::page('flowdesk.config.selectors', 'DeckCore选择器配置'), true)
            ->metadataApi('jsonFields', '/api/flowdesk/admin/columns/jsonFields')
            ->metadataApi('fields', '/api/flowdesk/admin/columns/fields')
            ->metadataApi('options', '/api/flowdesk/admin/columns/options')
            ->metadataApi('optionMeta', '/api/flowdesk/admin/columns/optionMeta')
            ->filters(function (PageFilterBuilder $filter) {
                $filter->text('scope_key')
                    ->label('字段归属', FieldConfigScope::help())
                    ->hint('all / 表名 / module:模块 / feature:功能')
                    ->width(220)
                    ->exact();
                $filter->text('field_code')->hint('字段标识')->width(150)->exact()->multi();
                $filter->text('field_label')->hint('字段名称')->width(150)->fuzzy('contains');
                $filter->select('field_category')->hint('通用/表字段/JSON')->options(FieldConfigFormSchema::fieldKindOptions())->width(160);
                $filter->select('component')->hint('选择器组件')->options(FieldConfigFormSchema::selectorComponentOptions())->width(160);
                $filter->select('status')->hint('状态')->options(FieldConfigFormSchema::statusOptions())->width(130)->breakAfter();
            })
            ->table('id', function (PageTableBuilder $table) {
                $table->pageSize(50)->pageSizes([20, 50, 100])->selection('none');
                $table->cellCopy()->multiline(true, true)->freezeColumns(1)->reorderColumns();
                $table->text('id', 'ID')->fixedLeft();
                $table->text('scopeLabel', '字段归属')->help(FieldConfigScope::help());
                $table->text('fieldKindLabel', '字段类型');
                $table->text('field_code', '字段标识');
                $table->text('field_label', '字段名称');
                $table->text('component', '选择器组件');
                $table->detail('option_config', '可选项');
                $table->detail('linkage_rules', '联动规则');
                $table->detail('validation_rules', '校验');
                $table->text('remark', '备注');
                $table->tag('statusLabel', '状态');
                $table->text('updated_at', '更新时间');
                $table->actions(['editFieldConfig', 'openFieldConfigDetail'])->fixedRight();
            })
            ->actions(function (PageActionBuilder $action) {
                $action->create('addFieldConfig', '新增字段配置')->form('fieldConfigForm');
                $action->export();
                $action->edit('editFieldConfig', '编辑')->form('fieldConfigForm');
                $action->detail('openFieldConfigDetail', '详情');
            })
            ->form('fieldConfigForm', 'DeckCore选择器配置', function (PageFormBuilder $form) {
                FieldConfigFormSchema::configureSelector($form);
            })
            ->form('fieldOrderForm', '字段排序调整', function (PageFormBuilder $form) use ($defaultOrderScopeKey) {
                $form->modal()->width(980)->section('order', '排序范围', function (PageFormSectionBuilder $section) use ($defaultOrderScopeKey) {
                    $section->hidden('__fd_action', '动作')->defaultValue('reorderFieldConfig');
                    $scopeField = $section->select('scope_key', '表名')
                        ->optionsApi('/api/flowdesk/admin/columns/optionMeta?kind=tables')
                        ->required()
                        ->width(520);
                    if ($defaultOrderScopeKey !== '') {
                        $scopeField->defaultValue($defaultOrderScopeKey);
                    }
                    $section->fieldOrder('field_order', '字段顺序')
                        ->orderApi('/api/flowdesk/admin/columns/order')
                        ->dependsOn('scope_key')
                        ->width(840);
                    $section->number('sort_start', '起始排序')->defaultValue(10)->width(180);
                    $section->number('sort_step', '排序步长')->defaultValue(10)->width(180);
                });
            })
            ->permission('addFieldConfig', true)
            ->permission('editFieldConfig', true)
            ->permission('openFieldConfigDetail', true)
            ->columnPrefs()
            ->tablePreferences()
            ->cellCopy()
            ->watermark('DeckCore 选择器配置')
            ->description('只维护单选、单选按钮、多选和复选框的选项、联动与校验；扩展表单字段由各应用独立的扩展表单配置入口维护。')
            ->tableHeight(620);
    }
}
