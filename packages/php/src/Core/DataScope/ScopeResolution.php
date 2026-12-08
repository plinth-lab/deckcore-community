<?php

namespace Plinth\DeckCore\Core\DataScope;

/**
 * Stable field-level data-scope result shared by list, detail, export and option flows.
 *
 * The resolver keeps SQL compilation as an adapter concern. Callers can therefore
 * distinguish an unrestricted field from an explicitly restricted field and from
 * a failed/empty permission result without interpreting legacy resolver modes.
 */
class ScopeResolution
{
    const UNRESTRICTED = 'unrestricted';
    const RESTRICTED = 'restricted';
    const EMPTY = 'empty';

    private $state;
    private $values;
    private $operator;
    private $excludedValues;
    private $reason;

    private function __construct($state, array $values = [], $operator = 'in', array $excludedValues = [], $reason = '')
    {
        $this->state = (string)$state;
        $this->values = array_values($values);
        $this->operator = (string)$operator;
        $this->excludedValues = array_values($excludedValues);
        $this->reason = (string)$reason;
    }

    public static function unrestricted()
    {
        return new self(self::UNRESTRICTED);
    }

    public static function restricted(array $values, $operator = 'in', array $excludedValues = [])
    {
        return new self(self::RESTRICTED, $values, $operator, $excludedValues);
    }

    public static function empty($reason = '')
    {
        return new self(self::EMPTY, [], 'denyAll', [], $reason);
    }

    public function state()
    {
        return $this->state;
    }

    public function isUnrestricted()
    {
        return $this->state === self::UNRESTRICTED;
    }

    public function isRestricted()
    {
        return $this->state === self::RESTRICTED;
    }

    public function isEmpty()
    {
        return $this->state === self::EMPTY;
    }

    public function values()
    {
        return $this->values;
    }

    public function operator()
    {
        return $this->operator;
    }

    public function excludedValues()
    {
        return $this->excludedValues;
    }

    public function reason()
    {
        return $this->reason;
    }

    /** @return array Stable transport representation for non-object consumers. */
    public function toArray()
    {
        return [
            'state' => $this->state,
            'values' => $this->values,
            'operator' => $this->operator,
            'excludedValues' => $this->excludedValues,
            'reason' => $this->reason,
        ];
    }
}
