<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Expands business aliases into concrete field values before SQL conditions are built. */
interface DataScopeValueMapperInterface
{
    /** Expands configured business permission values into query-field values. */
    public function mapValues($fieldKey, array $values, array $subject);
}
