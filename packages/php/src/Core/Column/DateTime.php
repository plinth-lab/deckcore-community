<?php

namespace Plinth\DeckCore\php\src\Core\Column;

/**
 * 日期时间列
 */
class DateTime extends BaseColumn
{
    public function __construct($prop, $label)
    {
        parent::__construct($prop, $label);
        $this->config['formatter'] = 'datetime';
    }

    /**
     * 日期时间格式
     */
    public function format($format = 'YYYY-MM-DD HH:mm:ss')
    {
        $this->config['dateFormat'] = $format;
        return $this;
    }

    protected function getType()
    {
        return 'datetime';
    }

    public static function make($prop, $label = null)
    {
        return new static($prop, $label ?? $prop);
    }
}
