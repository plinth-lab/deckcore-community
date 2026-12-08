<?php

namespace Plinth\DeckCore\php\src\Core\Column;

/**
 * 表格列基类
 */
abstract class BaseColumn
{
    protected $prop;
    protected $label;
    protected $config = [];

    public function __construct($prop, $label)
    {
        $this->prop = $prop;
        $this->label = $label;
    }

    /**
     * 列宽
     */
    public function width($width)
    {
        $this->config['width'] = $width;
        return $this;
    }

    /**
     * 最小列宽
     */
    public function minWidth($width)
    {
        $this->config['minWidth'] = $width;
        return $this;
    }

    /**
     * 固定列
     */
    public function fixed($position = 'left')
    {
        $this->config['fixed'] = $position;
        return $this;
    }

    /**
     * 可排序
     */
    public function sortable($custom = true)
    {
        $this->config['sortable'] = $custom ? 'custom' : true;
        return $this;
    }

    /**
     * 对齐方式
     */
    public function align($align = 'left')
    {
        $this->config['align'] = $align;
        return $this;
    }

    /**
     * 表头提示
     */
    public function headerTip($tip)
    {
        $this->config['headerTip'] = $tip;
        return $this;
    }

    /**
     * 自定义渲染插槽
     */
    public function slot($slotName)
    {
        $this->config['slotName'] = $slotName;
        return $this;
    }

    /**
     * 转为数组
     */
    public function toArray()
    {
        return array_merge([
            'prop' => $this->prop,
            'label' => $this->label,
            'type' => $this->getType()
        ], $this->config);
    }

    /**
     * 获取列类型
     */
    abstract protected function getType();
}
