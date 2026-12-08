<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a numeric range whose lower and upper values may use separate request keys. */
class NumberRange extends BaseFilter
{
    public function minKey($key) {
        $this->config['minKey'] = $key;
        return $this;
    }
    public function maxKey($key) {
        $this->config['maxKey'] = $key;
        return $this;
    }
    protected function getType() { return 'number-range'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
