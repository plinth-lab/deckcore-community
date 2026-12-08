<?php

namespace Plinth\DeckCore\Core\Auth;

/** Optional adapter capability for username/password-style login forms. */
interface CredentialAuthAdapterInterface
{
    /** Validate submitted credentials and return normalized authentication status. */
    public function authenticate(array $credentials);
}
