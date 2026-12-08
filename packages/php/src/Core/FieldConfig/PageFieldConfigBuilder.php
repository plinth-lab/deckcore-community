<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Form\Field;

/**
 * 构建页面字段配置的应用规则，避免业务 Controller 依赖隐藏数组 key。
 *
 * 最小用法：`PageFieldConfigBuilder::make()->form('editForm')->declaredFieldsOnly()`。
 * Builder 只描述字段配置如何合并；字段保存、权限和数据范围仍由业务 Model 控制。
 */
class PageFieldConfigBuilder
{
    private $options = [];

    /**
     * 宿主自动提供选项API实际使用的数据范围，用于浏览器快照身份隔离。
     * 业务无需调用；自定义宿主示例：`$config->optionScopeResolver($resolver)`。
     * @param callable $resolver 接收字段key和配置元数据，返回实际scope条件数组。
     * @return $this
     */
    public function optionScopeResolver(callable $resolver)
    {
        $this->options['optionScopeResolver'] = $resolver;
        return $this;
    }

    /** @return self */
    public static function make()
    {
        return new self();
    }

    /** 允许把数据库配置中存在、但代码未声明的字段注入表单。 */
    public function injectConfiguredFields($enabled = true)
    {
        $this->options['injectConfiguredFields'] = (bool)$enabled;
        return $this;
    }

    /** 仅增强代码已声明字段，不自动注入未知数据库字段。 */
    public function declaredFieldsOnly()
    {
        return $this->injectConfiguredFields(false);
    }

    /**
     * 按字段配置顺序排列同一分组内的已声明和注入字段；未配置字段位置不变。
     *
     * 用法：`PageFieldConfigBuilder::make()->form('edit')->sortConfiguredFields()`。
     * 仅当页面的字段配置使用统一排序值时启用，相同排序值保持原相对顺序。
     *
     * @param bool $enabled 是否启用配置字段排序。
     * @return $this
     */
    public function sortConfiguredFields($enabled = true)
    {
        $this->options['sortConfiguredFields'] = (bool)$enabled;
        return $this;
    }

    /**
     * 将代码字段放在指定字段之前，配置字段仍按扩展表单排序。
     * 用法：`$config->form('appForm')->formFieldBefore('appForm', 'app_id', 'is_hw')`。
     * 字段或锚点不存在、重复，或目标字段属于当前功能扩展配置时，保持原状。
     * @param string $formKey 表单标识。
     * @param string $fieldKey 代码字段标识。
     * @param string $anchorKey 锚点字段标识。
     * @return $this
     */
    public function formFieldBefore($formKey, $fieldKey, $anchorKey)
    {
        return $this->relativeFormField($formKey, $fieldKey, $anchorKey, false);
    }

    /**
     * 将代码字段放在指定字段之后；缺失或重复字段保持原状。
     * @param string $formKey 表单标识。
     * @param string $fieldKey 代码字段标识。
     * @param string $anchorKey 锚点字段标识。
     * @return $this
     */
    public function formFieldAfter($formKey, $fieldKey, $anchorKey)
    {
        return $this->relativeFormField($formKey, $fieldKey, $anchorKey, true);
    }

    private function relativeFormField($formKey, $fieldKey, $anchorKey, $after)
    {
        $formKey = $this->requiredText($formKey, '表单标识不能为空');
        $this->options['relativeFormFields'][$formKey][] = [
            'field' => $this->requiredText($fieldKey, '字段标识不能为空'),
            'anchor' => $this->requiredText($anchorKey, '锚点字段标识不能为空'),
            'after' => $after,
        ];
        return $this;
    }

    /**
     * 指定单个表单的布局，不修改共享字段配置或字段行为。
     * 用法：`$config->form('edit')->formLayout('edit', [['key' => 'basic', 'fields' => ['name', 'os']]])`。
     * 仅已存在的分组和唯一字段参与排列；未列出的字段保留，重复配置以首次出现为准。
     *
     * @param string $formKey 目标表单标识，须同时属于 form() 指定的表单。
     * @param array $sections 按顺序排列的分组，每项包含 key 和字段 key 数组 fields。
     * @return $this
     */
    public function formLayout($formKey, array $sections)
    {
        $this->options['formLayouts'][$this->requiredText($formKey, '布局表单标识不能为空')] = $sections;
        return $this;
    }

    /**
     * 指定字段配置作用的表单，可一次声明编辑与详情等多个同表表单。
     *
     * @param string|string[] $formKey 表单标识或非空表单标识列表。
     * @return $this
     */
    public function form($formKey)
    {
        if (is_array($formKey)) {
            $forms = [];
            foreach ($formKey as $key) {
                $forms[] = $this->requiredText($key, '字段配置表单标识不能为空');
            }
            if (!$forms) {
                throw new \InvalidArgumentException('字段配置表单标识不能为空');
            }
            $this->options['form'] = array_values(array_unique($forms));
            return $this;
        }
        $this->options['form'] = $this->requiredText($formKey, '字段配置表单标识不能为空');
        return $this;
    }

    /** 指定没有明确分组的配置字段默认进入哪个表单分组。 */
    public function defaultSection($sectionKey)
    {
        $this->options['defaultSection'] = $this->requiredText($sectionKey, '字段配置默认分组不能为空');
        return $this;
    }

    /** 指定配置字段统一控件宽度。 */
    public function defaultWidth($width)
    {
        $width = (int)$width;
        if ($width < 1) {
            throw new \InvalidArgumentException('字段配置默认宽度必须大于 0');
        }
        $this->options['defaultWidth'] = $width;
        return $this;
    }

    /**
     * 统一声明字段配置在详情模式中不可见的字段。
     *
     * @param string ...$fieldKeys 字段 key。
     * @return $this
     */
    public function detailExcludeFields(...$fieldKeys)
    {
        foreach ($fieldKeys as $fieldKey) {
            $fieldKey = $this->requiredText($fieldKey, '详情排除字段 key 不能为空');
            $this->options['detailExcludeFields'][$fieldKey] = $fieldKey;
        }
        return $this;
    }

    /**
     * 声明详情模式仅展示这些字段。
     *
     * @param string ...$fieldKeys 字段 key。
     * @return $this
     */
    public function detailFields(...$fieldKeys)
    {
        foreach ($fieldKeys as $fieldKey) {
            $fieldKey = $this->requiredText($fieldKey, '详情字段 key 不能为空');
            $this->options['detailFields'][$fieldKey] = $fieldKey;
        }
        return $this;
    }

    /** 指定查表字段的统一选项接口。 */
    public function optionsApi($url)
    {
        $this->options['optionsApi'] = $this->requiredText($url, '字段配置选项接口不能为空');
        return $this;
    }

    /** 指定上传字段的统一上传接口。 */
    public function uploadApi($url)
    {
        $this->options['uploadApi'] = $this->requiredText($url, '字段配置上传接口不能为空');
        return $this;
    }

    /**
     * 禁用一组字段在搜索、表格和表单中的字段配置影响。
     *
     * 组件类型不一致时默认自动失效；这里用于同一类型但业务仍要完全接管的字段。
     *
     * @param string ...$fieldKeys 字段 key。
     * @return $this
     */
    public function disableFieldConfig(...$fieldKeys)
    {
        foreach ($fieldKeys as $fieldKey) {
            $fieldKey = $this->requiredText($fieldKey, '禁用字段配置的字段 key 不能为空');
            $this->options['disabledFieldConfig'][$fieldKey] = $fieldKey;
        }
        return $this;
    }

    /**
     * 对单个配置字段追加业务展示规则。
     *
     * 回调接收 Field，只能调整页面 schema；保存和权限规则不得放入该回调。
     *
     * @param string $fieldKey 字段 key。
     * @param callable $enhancer function (Field $field): void。
     * @return $this
     */
    public function enhanceField($fieldKey, callable $enhancer)
    {
        $fieldKey = $this->requiredText($fieldKey, '增强字段 key 不能为空');
        $this->options['enhanceFields'][$fieldKey] = $enhancer;
        return $this;
    }

    /** @return array 仅供字段配置应用器消费的内部结构。 */
    public function toArray()
    {
        $options = $this->options;
        if (!empty($options['disabledFieldConfig'])) {
            $options['disabledFieldConfig'] = array_values($options['disabledFieldConfig']);
        }
        if (!empty($options['detailExcludeFields'])) {
            $options['detailExcludeFields'] = array_values($options['detailExcludeFields']);
        }
        return $options;
    }

    private function requiredText($value, $message)
    {
        if (is_array($value) || is_object($value)) {
            throw new \InvalidArgumentException($message);
        }
        $value = trim((string)$value);
        if ($value === '') {
            throw new \InvalidArgumentException($message);
        }
        return $value;
    }
}
