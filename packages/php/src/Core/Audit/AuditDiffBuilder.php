<?php

namespace Plinth\DeckCore\Core\Audit;

/**
 * Computes redacted, field-level diffs between before and after state snapshots.
 *
 * Compares full non-sensitive values before applying display truncation so changes
 * beyond the truncation threshold are still detected without leaking secrets.
 */
class AuditDiffBuilder
{
    /** @var AuditRedactor */
    private $redactor;

    public function __construct(?AuditRedactor $redactor = null)
    {
        $this->redactor = $redactor !== null ? $redactor : new AuditRedactor();
    }

    /**
     * Build a structured diff map from two state arrays.
     *
     * @param array|null $before
     * @param array|null $after
     * @return array<string, array{type:string,before:mixed,after:mixed}>
     */
    public function diff(?array $before, ?array $after)
    {
        // Redact secrets without truncating normal values so tail changes are detected accurately
        $fullBefore = $before !== null ? $this->redactor->redact($before, false) : [];
        $fullAfter = $after !== null ? $this->redactor->redact($after, false) : [];
        if (!is_array($fullBefore)) {
            $fullBefore = [];
        }
        if (!is_array($fullAfter)) {
            $fullAfter = [];
        }

        $keys = array_values(array_unique(array_merge(array_keys($fullBefore), array_keys($fullAfter))));
        $changes = [];
        foreach ($keys as $key) {
            $hasBefore = array_key_exists($key, $fullBefore);
            $hasAfter = array_key_exists($key, $fullAfter);
            $bVal = $hasBefore ? $fullBefore[$key] : null;
            $aVal = $hasAfter ? $fullAfter[$key] : null;

            if (!$hasBefore && $hasAfter) {
                $changes[(string)$key] = [
                    'type' => 'added',
                    'before' => null,
                    'after' => $this->redactor->redact($aVal, true),
                ];
            } elseif ($hasBefore && !$hasAfter) {
                $changes[(string)$key] = [
                    'type' => 'removed',
                    'before' => $this->redactor->redact($bVal, true),
                    'after' => null,
                ];
            } elseif ($bVal !== $aVal) {
                $changes[(string)$key] = [
                    'type' => 'changed',
                    'before' => $this->redactor->redact($bVal, true),
                    'after' => $this->redactor->redact($aVal, true),
                ];
            }
        }
        return $changes;
    }
}
