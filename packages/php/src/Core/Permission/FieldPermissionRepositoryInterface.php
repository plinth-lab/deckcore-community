<?php

namespace Plinth\DeckCore\Core\Permission;

/** Reads field-level allow/deny rules; route authorization remains the host adapter's concern. */
interface FieldPermissionRepositoryInterface
{
    public function listRules($featureKey, $scopeKey, array $subject);
}
