<?php

namespace Plinth\DeckCore\Core\Auth;

/** Optional adapter capability for explicitly terminating the host login session. */
interface LogoutAuthAdapterInterface
{
    /** Terminate only the sessions owned by the adapter and return the next login URL. */
    public function logout();
}
