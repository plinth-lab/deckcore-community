<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Framework-agnostic session storage contract for DeckCore authentication adapters.
 *
 * Allows LocalAccountAuthAdapter and OidcAuthAdapter to run identically across
 * native PHP SAPI sessions, Laravel/Symfony session stores, Swoole/Workerman,
 * and isolated unit tests.
 */
interface SessionStoreInterface
{
    /**
     * Read a session value without forcing a new session cookie on read-only probes.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function get($key, $default = null);

    /**
     * Store a value in the session (starting the session if necessary).
     *
     * @param string $key
     * @param mixed $value
     * @return void
     */
    public function set($key, $value);

    /**
     * Remove a single key from the session.
     *
     * @param string $key
     * @return void
     */
    public function remove($key);

    /**
     * Regenerate the session identifier after privilege elevation (login) to prevent fixation.
     *
     * @return void
     */
    public function regenerateId();
}
