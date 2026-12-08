<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a bounded numeric slider used only as a search-schema control. */
class SliderRange extends BaseFilter
{
    public function min($min) {
        $this->config['min'] = $min;
        return $this;
    }
    public function max($max) {
        $this->config['max'] = $max;
        return $this;
    }
    protected function getType() { return 'slider-range'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
