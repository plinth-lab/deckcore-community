<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a hierarchical select filter without prescribing its option storage. */
class TreeSelect extends BaseFilter
{
    public function options($options) {
        $this->config['options'] = $options;
        return $this;
    }
    public function parent($parentKey) {
        $this->config['parent'] = $parentKey;
        return $this;
    }
    public function multiple() {
        $this->config['multiple'] = true;
        return $this;
    }
    public function filterable() {
        $this->config['filterable'] = true;
        return $this;
    }
    public function checkStrictly() {
        $this->config['checkStrictly'] = true;
        return $this;
    }
    protected function getType() { return 'tree-select'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
