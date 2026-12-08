<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Optional account-provider capability for seeding business-defined default scope values. */
interface DataScopeAccountDefaultScopeProviderInterface
{
    /**
     * @return array fieldKey => true|array. A structured array may contain mode, values and deny_values.
     */
    public function defaultScopeValues($account, array $fieldKeys);
}
