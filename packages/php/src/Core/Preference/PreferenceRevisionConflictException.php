<?php

namespace Plinth\DeckCore\Core\Preference;

/** Raised when a stale preference write loses an optimistic-concurrency race. */
class PreferenceRevisionConflictException extends \RuntimeException
{
}
