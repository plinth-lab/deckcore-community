<?php

namespace Plinth\DeckCore\php\src\Core\Filter;

/**
 * 搜索过滤器基类
 */
abstract class BaseFilter
{
    protected $key;
    protected $label;
    protected $config = [];

    public function __construct($key, $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? $key;
    }

    public function label($label)
    {
        $this->label = $label;
        return $this;
    }

    public function placeholder($text)
    {
        $this->config['placeholder'] = $text;
        return $this;
    }

    public function default($value)
    {
        $this->config['default'] = $value;
        return $this;
    }

    public function width($width)
    {
        $this->config['width'] = $width;
        return $this;
    }

    public function clearable($clearable = true)
    {
        $this->config['clearable'] = $clearable;
        return $this;
    }

    public function toArray()
    {
        return array_merge([
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->getType()
        ], $this->config);
    }

    abstract protected function getType();
}
