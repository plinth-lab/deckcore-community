<?php

namespace Plinth\DeckCore\Core\Workflow;

/**
 * Validates the pure result descriptor produced after a business write commits.
 *
 * The descriptor deliberately contains no persistence, transaction or audit
 * behavior. Hosts may attach their own error semantics around this contract.
 */
class CompletedAction
{
    /**
     * Validate and return the descriptor without changing its payload.
     *
     * @param mixed $descriptor Result returned by a committed business writer.
     * @return array
     * @throws \InvalidArgumentException When the committed result is incomplete.
     */
    public static function assert($descriptor)
    {
        if (!is_array($descriptor)
            || !array_key_exists('result', $descriptor)
            || !isset($descriptor['target'])
            || !is_array(isset($descriptor['change']) ? $descriptor['change'] : null)) {
            throw new \InvalidArgumentException('completed action descriptor is incomplete');
        }

        return $descriptor;
    }
}
