<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Maps the authenticated subject into the account identity used by data-scope rules. */
interface DataScopeSubjectMapperInterface
{
    /** Returns the subject identity used to resolve data-scope rules. */
    public function mapSubject(array $subject);
}
