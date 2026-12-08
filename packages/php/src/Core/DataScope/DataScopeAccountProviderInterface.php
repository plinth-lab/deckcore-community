<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Supplies selectable permission accounts and optional business-account normalization. */
interface DataScopeAccountProviderInterface
{
    /**
     * @return array Standard DeckCore option items: [['label' => '...', 'value' => '...']]
     */
    public function options(array $params = []);

    /**
     * Returns the account key used by the permission table.
     */
    public function permissionAccount($account);

    /**
     * Throws when the account cannot be used as a permission subject.
     */
    public function assertExists($account);
}
