<?php

namespace Plinth\DeckCore\php\src\Core;

use Plinth\DeckCore\php\src\Core\Column;
use Plinth\DeckCore\php\src\Core\Filter;
use Plinth\DeckCore\php\src\Core\Action;

/**
 * DeckCore 表格构建器 - 重构版（组件独立架构）
 *
 * 当前业务页面统一从 DeckCore::page()->table() 声明表格；
 * 本类保留为内部实验草稿，不作为新业务示例入口。
 */
class TableBuilder
{
    private $tableName;
    private $columns = [];
    private $filters = [];
    private $actions = [];
    private $bulkActions = [];
    private $paginationConfig = [];
    private $features = [];

    public function __construct($tableName)
    {
        $this->tableName = $tableName;

        // 默认配置
        $this->features = [
            'showSelection' => false,
            'showIndex' => true,
            'showDescription' => true,
            'showWatermark' => true,
            'virtualScroll' => true,
            'height' => 600
        ];

        $this->paginationConfig = [
            'pageSize' => 50,
            'pageSizes' => [20, 50, 100, 200]
        ];
    }

    // ==================== 列定义 ====================

    /**
     * 设置列（接收列对象数组）
     *
     * @param array $columns
     * @return $this
     */
    public function columns($columns)
    {
        foreach ($columns as $column) {
            if (is_object($column) && method_exists($column, 'toArray')) {
                $this->columns[] = $column->toArray();
            }
        }
        return $this;
    }

    /**
     * 添加单列（便捷方法）
     *
     * @param object $column
     * @return $this
     */
    public function column($column)
    {
        if (is_object($column) && method_exists($column, 'toArray')) {
            $this->columns[] = $column->toArray();
        }
        return $this;
    }

    // ==================== 搜索过滤 ====================

    /**
     * 设置搜索过滤器（接收过滤器对象数组）
     *
     * @param array $filters
     * @return $this
     */
    public function filters($filters)
    {
        foreach ($filters as $filter) {
            if (is_object($filter) && method_exists($filter, 'toArray')) {
                $this->filters[] = $filter->toArray();
            }
        }
        return $this;
    }

    /**
     * 添加单个过滤器（便捷方法）
     *
     * @param object $filter
     * @return $this
     */
    public function filter($filter)
    {
        if (is_object($filter) && method_exists($filter, 'toArray')) {
            $this->filters[] = $filter->toArray();
        }
        return $this;
    }

    // ==================== 操作 ====================

    /**
     * 设置行操作（接收操作对象数组）
     *
     * @param array $actions
     * @return $this
     */
    public function actions($actions)
    {
        foreach ($actions as $action) {
            if (is_object($action) && method_exists($action, 'toArray')) {
                $this->actions[] = $action->toArray();
            }
        }
        return $this;
    }

    /**
     * 设置批量操作（接收操作对象数组）
     *
     * @param array $actions
     * @return $this
     */
    public function bulkActions($actions)
    {
        $this->features['showSelection'] = true;
        foreach ($actions as $action) {
            if (is_object($action) && method_exists($action, 'toArray')) {
                $this->bulkActions[] = $action->toArray();
            }
        }
        return $this;
    }

    // ==================== 分页配置 ====================

    /**
     * 设置分页大小
     *
     * @param int $size
     * @return $this
     */
    public function pageSize($size)
    {
        $this->paginationConfig['pageSize'] = $size;
        return $this;
    }

    /**
     * 设置分页选项
     *
     * @param array $sizes
     * @return $this
     */
    public function pageSizes($sizes)
    {
        $this->paginationConfig['pageSizes'] = $sizes;
        return $this;
    }

    // ==================== 功能特性 ====================

    /**
     * 显示多选框
     *
     * @return $this
     */
    public function showSelection()
    {
        $this->features['showSelection'] = true;
        return $this;
    }

    /**
     * 显示序号
     *
     * @param bool $show
     * @return $this
     */
    public function showIndex($show = true)
    {
        $this->features['showIndex'] = $show;
        return $this;
    }

    /**
     * 表格高度
     *
     * @param int $height
     * @return $this
     */
    public function height($height)
    {
        $this->features['height'] = $height;
        return $this;
    }

    /**
     * 显示水印
     *
     * @param bool $show
     * @return $this
     */
    public function showWatermark($show = true)
    {
        $this->features['showWatermark'] = $show;
        return $this;
    }

    /**
     * 虚拟滚动
     *
     * @param bool $enable
     * @return $this
     */
    public function virtualScroll($enable = true)
    {
        $this->features['virtualScroll'] = $enable;
        return $this;
    }

    // ==================== 渲染 ====================

    /**
     * 生成 Schema 配置
     *
     * @return array
     */
    public function toSchema()
    {
        return [
            'type' => 'table',
            'tableName' => $this->tableName,
            'columns' => $this->columns,
            'filters' => $this->filters,
            'actions' => $this->actions,
            'bulkActions' => $this->bulkActions,
            'pagination' => $this->paginationConfig,
            'features' => $this->features
        ];
    }

    /**
     * 渲染为 JSON
     *
     * @return string
     */
    public function render()
    {
        return json_encode($this->toSchema(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * 输出为 Vue 页面
     *
     * @return string
     */
    public function toVue()
    {
        $schema = json_encode($this->toSchema(), JSON_UNESCAPED_UNICODE);
        return <<<VUE
<template>
  <DeckCoreRenderer :schema='$schema' />
</template>

<script setup>
import DeckCoreRenderer from '@/components/DeckCoreRenderer.vue'
</script>
VUE;
    }
}
