<?php

namespace Plinth\DeckCore\php\src\Core\Column;

/**
 * 状态列
 */
class Status extends BaseColumn
{
    public function __construct($prop, $label)
    {
        parent::__construct($prop, $label);
        $this->config['formatter'] = 'status';
    }

    /**
     * 状态映射
     */
    public function map($statusMap)
    {
        $this->config['statusMap'] = $statusMap;
        return $this;
    }

    /**
     * 显示为标签
     */
    public function tag()
    {
        $this->config['displayType'] = 'tag';
        return $this;
    }

    protected function getType()
    {
        return 'status';
    }

    public static function make($prop, $label = null)
    {
        return new static($prop, $label ?? $prop);
    }
}
