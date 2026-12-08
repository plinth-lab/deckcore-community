<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Host authentication contract used by DeckCore.
 *
 * Adapters own login state and route authorization; DeckCore only normalizes their result.
 */
interface AuthAdapterInterface
{
    /** Return the normalized current login status without redirecting. */
    public function status();

    /** Return a provider challenge containing the external login URL. */
    public function challenge($returnUrl);

    /** Validate the provider callback and establish the host session. */
    public function complete(array $callback);

    /** Authorize one TP5-style route and HTTP method. */
    public function authorize($path, $method = 'GET');
}
