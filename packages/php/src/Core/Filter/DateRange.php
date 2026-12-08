<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a calendar-date interval filter with no implicit timezone conversion. */
class DateRange extends BaseFilter
{
    public function editable() {
        $this->config['editable'] = true;
        return $this;
    }
    public function format($format = 'YYYY-MM-DD') {
        $this->config['format'] = $format;
        return $this;
    }
    public function startKey($key) {
        $this->config['startKey'] = $key;
        return $this;
    }
    public function endKey($key) {
        $this->config['endKey'] = $key;
        return $this;
    }
    protected function getType() { return 'date-range'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
