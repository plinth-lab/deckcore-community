<?php
namespace Plinth\DeckCore\php\src\Core\Filter;

/** Declares a binary search filter while avoiding PHP's reserved switch keyword. */
class Switch_ extends BaseFilter
{
    protected function getType() { return 'switch'; }
    public static function make($key, $label = null) { return new static($key, $label); }
}
