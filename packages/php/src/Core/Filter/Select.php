<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a select filter; option loading is resolved by the host options endpoint. */
class Select extends BaseFilter
{
    public function options($options) {
        $this->config['options'] = $options;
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
    protected function getType() { return 'select'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
