<?php

namespace Plinth\DeckCore\php\src\Core\Column;

/**
 * 金额列
 */
class Money extends BaseColumn
{
    public function __construct($prop, $label)
    {
        parent::__construct($prop, $label);
        $this->config['formatter'] = 'currency';
    }

    /**
     * 货币符号
     */
    public function currency($symbol = '¥')
    {
        $this->config['currencySymbol'] = $symbol;
        return $this;
    }

    protected function getType()
    {
        return 'money';
    }

    public static function make($prop, $label = null)
    {
        return new static($prop, $label ?? $prop);
    }
}
