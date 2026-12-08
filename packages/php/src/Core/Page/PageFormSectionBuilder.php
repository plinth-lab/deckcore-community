<?php

namespace Plinth\DeckCore\Core\Page;

use Plinth\DeckCore\Core\Form\Field;

/**
 * 表单分组构建器。
 */
class PageFormSectionBuilder
{
    private $key;
    private $title;
    private $fields = [];

    public function __construct($key, $title)
    {
        $this->key = $key;
        $this->title = $title;
    }

    /** 添加自定义前端组件字段。 */
    public function custom($key, $label, $componentKey, array $componentProps = [])
    {
        return $this->addField(Field::custom($key, $label, $componentKey, $componentProps));
    }

    /** 添加隐藏字段。 */
    public function hidden($key, $label)
    {
        return $this->addField(Field::hidden($key, $label));
    }

    /** 添加文本输入。 */
    public function text($key, $label)
    {
        return $this->addField(Field::text($key, $label));
    }

    /** 添加多行文本。 */
    public function textarea($key, $label)
    {
        return $this->addField(Field::textarea($key, $label));
    }

    /** 添加按需加载 Quill 的富文本字段。 */
    public function richText($key, $label)
    {
        return $this->addField(Field::richText($key, $label));
    }

    /** 添加双模式 JSON 配置字段（表格模式 + JSON 格式化编辑器）。 */
    public function jsonEditor($key, $label)
    {
        return $this->addField(Field::jsonEditor($key, $label));
    }

    /** 添加数字输入。 */
    public function number($key, $label)
    {
        return $this->addField(Field::number($key, $label));
    }

    /** 添加单选下拉。 */
    public function select($key, $label)
    {
        return $this->addField(Field::select($key, $label));
    }

    /** 添加多选下拉。 */
    public function multiSelect($key, $label)
    {
        return $this->addField(Field::select($key, $label)->multiple());
    }

    /** 添加单选按钮组。 */
    public function radio($key, $label)
    {
        return $this->addField(Field::radio($key, $label));
    }

    /** 添加复选框组。 */
    public function checkbox($key, $label)
    {
        return $this->addField(Field::checkbox($key, $label));
    }

    /** 添加开关。 */
    public function switchField($key, $label)
    {
        return $this->addField(Field::switchField($key, $label));
    }

    /**
     * 添加只选择业务日期的输入。
     *
     * 最小用法：`$section->date('scheduled_start_at', '计划开始')`。
     */
    public function date($key, $label)
    {
        return $this->addField(Field::date($key, $label));
    }

    /**
     * 添加只选择月、日的日期输入，值为 `MM-DD`，不引入年份。
     *
     * @param string $key 字段键
     * @param string $label 字段标题
     * @return Field
     */
    public function monthDay($key, $label)
    {
        return $this->addField(Field::monthDay($key, $label));
    }

    /**
     * 添加业务日期范围输入，值为 `[开始日期, 结束日期]`。
     *
     * 最小用法：`$section->dateRange('pay_date', '支付日期')`。
     */
    public function dateRange($key, $label)
    {
        return $this->addField(Field::dateRange($key, $label));
    }

    /**
     * 添加自然月份范围输入，值为 `[开始月份, 结束月份]`。
     *
     * 最小用法：`$section->monthRange('effective_months', '月份范围')`。
     */
    public function monthRange($key, $label)
    {
        return $this->addField(Field::monthRange($key, $label));
    }

    /** 添加日期时间输入。 */
    public function dateTime($key, $label)
    {
        return $this->addField(Field::dateTime($key, $label));
    }

    /** 添加上传字段。 */
    public function upload($key, $label)
    {
        return $this->addField(Field::upload($key, $label));
    }

    /** 添加静态说明字段。 */
    public function staticText($key, $label)
    {
        return $this->addField(Field::staticText($key, $label));
    }

    /** 添加图片上传字段。 */
    public function imageUpload($key, $label)
    {
        return $this->addField(Field::imageUpload($key, $label));
    }

    /** 添加结构化行字段。 */
    public function structuredRows($key, $label)
    {
        return $this->addField(Field::structuredRows($key, $label));
    }

    /** 添加依赖远程数据、提交勾选 value 数组的选择表格。 */
    public function selectionTable($key, $label)
    {
        return $this->addField(Field::selectionTable($key, $label));
    }

    /** 添加字段排序管理器。 */
    public function fieldOrder($key, $label)
    {
        return $this->addField(Field::fieldOrder($key, $label));
    }

    /** 添加字段矩阵。 */
    public function fieldMatrix($key, $label)
    {
        return $this->addField(Field::fieldMatrix($key, $label));
    }

    /**
     * 收集表单字段。
     *
     * @return Field
     */
    private function addField(Field $field)
    {
        $this->fields[] = $field;
        return $field;
    }

    public function toArray()
    {
        $fields = [];
        foreach ($this->fields as $field) {
            $fields[] = $field->toArray();
        }

        return [
            'key' => $this->key,
            'title' => $this->title,
            'fields' => $fields,
        ];
    }
}
