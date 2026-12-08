<?php

namespace Plinth\DeckCore\php\src\Core;

use Plinth\DeckCore\php\src\Core\Field;

/**
 * DeckCore 表单构建器 - 重构版（组件独立架构）
 *
 * 当前业务页面统一从 DeckCore::page()->form() 声明表单；
 * 本类保留为内部实验草稿，不作为新业务示例入口。
 */
class FormBuilderV2
{
    private $tableName;
    private $fields = [];
    private $sections = [];
    private $features = [];
    private $currentSection = null;

    public function __construct($tableName)
    {
        $this->tableName = $tableName;
        $this->features = [
            'compareOnSave' => false,
            'realtimeValidation' => false
        ];
    }

    // ==================== 字段定义 ====================

    /**
     * 设置字段（接收字段对象数组）
     *
     * @param array $fields
     * @return $this
     */
    public function fields($fields)
    {
        foreach ($fields as $field) {
            if (is_object($field) && method_exists($field, 'toArray')) {
                $fieldData = $field->toArray();
                if ($this->currentSection) {
                    $fieldData['section'] = $this->currentSection;
                }
                $this->fields[] = $fieldData;
            }
        }
        return $this;
    }

    /**
     * 添加单个字段（便捷方法）
     *
     * @param object $field
     * @return $this
     */
    public function field($field)
    {
        if (is_object($field) && method_exists($field, 'toArray')) {
            $fieldData = $field->toArray();
            if ($this->currentSection) {
                $fieldData['section'] = $this->currentSection;
            }
            $this->fields[] = $fieldData;
        }
        return $this;
    }

    // ==================== 分组 ====================

    /**
     * 定义表单分组
     *
     * @param string $title
     * @return $this
     */
    public function section($title)
    {
        $this->currentSection = $title;
        if (!in_array($title, $this->sections)) {
            $this->sections[] = $title;
        }
        return $this;
    }

    // ==================== 功能特性 ====================

    /**
     * 保存前对比
     *
     * @return $this
     */
    public function compareOnSave()
    {
        $this->features['compareOnSave'] = true;
        return $this;
    }

    /**
     * 实时校验
     *
     * @return $this
     */
    public function realtimeValidation()
    {
        $this->features['realtimeValidation'] = true;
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
            'type' => 'form',
            'tableName' => $this->tableName,
            'fields' => $this->fields,
            'sections' => $this->sections,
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
