<?php

namespace Plinth\DeckCore\php\src\Core\Column;

/**
 * 文本列
 */
class Text extends BaseColumn
{
    /**
     * 格式化器
     */
    public function formatter($formatter)
    {
        $this->config['formatter'] = $formatter;
        return $this;
    }

    /**
     * 显示省略号
     */
    public function ellipsis()
    {
        $this->config['showOverflowTooltip'] = true;
        return $this;
    }

    protected function getType()
    {
        return 'text';
    }

    public static function make($prop, $label = null)
    {
        return new static($prop, $label ?? $prop);
    }
}
