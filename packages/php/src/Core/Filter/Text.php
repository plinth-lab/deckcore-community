<?php

namespace Plinth\DeckCore\php\src\Core\Filter;

/**
 * 文本输入框
 */
class Text extends BaseFilter
{
    protected function getType()
    {
        return 'input';
    }

    public static function make($key, $label = null)
    {
        return new static($key, $label);
    }
}
