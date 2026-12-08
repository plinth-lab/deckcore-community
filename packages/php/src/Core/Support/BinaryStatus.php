<?php

namespace Plinth\DeckCore\Core\Support;

/**
 * Normalizes a binary status value without depending on a host framework.
 *
 * The contract accepts the boolean and integer/string representations already
 * used by FlowAdmin, while rejecting PHP's other loose truthy/falsy values.
 */
class BinaryStatus
{
    /**
     * Validate and normalize a required binary status value.
     *
     * @param mixed $value Boolean or 0/1 representation.
     * @param string $label Host-facing field label used in the error message.
     * @return int 0 or 1.
     * @throws \InvalidArgumentException When the value is not binary.
     */
    public static function required($value, $label = '状态')
    {
        if ($value === true || $value === 1 || $value === '1') {
            return 1;
        }
        if ($value === false || $value === 0 || $value === '0') {
            return 0;
        }
        throw new \InvalidArgumentException((string)$label . '不正确');
    }
}
