<?php

namespace Plinth\DeckCore\Core\Auth;

/** Coordinates authentication adapters without embedding an AUC- or project-specific login flow. */
class AuthManager
{
    private static $adapter;

    /** Install the host adapter for the current process/request. */
    public static function setAdapter(AuthAdapterInterface $adapter)
    {
        self::$adapter = $adapter;
    }

    /** Return the currently installed adapter, or null if none is set. */
    public static function getAdapter()
    {
        return self::$adapter instanceof AuthAdapterInterface ? self::$adapter : null;
    }

    /** Remove the configured adapter, primarily for isolated tests or host reset. */
    public static function clear()
    {
        self::$adapter = null;
    }

    public static function configured()
    {
        return self::$adapter instanceof AuthAdapterInterface;
    }

    /** Return a normalized unauthenticated result when no adapter is configured. */
    public static function status()
    {
        if (!self::configured()) {
            return ['authenticated' => false, 'provider' => 'unconfigured'];
        }
        $status = self::$adapter->status();
        return is_array($status) ? $status : ['authenticated' => false];
    }

    /** Begin external login without issuing a redirect inside Core. */
    public static function challenge($returnUrl)
    {
        if (!self::configured()) {
            return [];
        }
        $challenge = self::$adapter->challenge((string)$returnUrl);
        return is_array($challenge) ? $challenge : [];
    }

    /** Complete provider login and normalize malformed adapter results. */
    public static function complete(array $callback)
    {
        if (!self::configured()) {
            return ['authenticated' => false, 'provider' => 'unconfigured'];
        }
        $status = self::$adapter->complete($callback);
        return is_array($status) ? $status : ['authenticated' => false];
    }

    /** Fail closed when route authorization is unavailable or not explicitly true. */
    public static function authorize($path, $method = 'GET')
    {
        if (!self::configured()) {
            return false;
        }
        return self::$adapter->authorize((string)$path, (string)$method) === true;
    }

    /** Authenticate only when the adapter declares credential-login capability. */
    public static function authenticate(array $credentials)
    {
        if (!(self::$adapter instanceof CredentialAuthAdapterInterface)) {
            return ['authenticated' => false, 'provider' => 'unconfigured'];
        }
        $status = self::$adapter->authenticate($credentials);
        return is_array($status) ? $status : ['authenticated' => false];
    }

    /** Logout only when the adapter declares logout capability. */
    public static function logout()
    {
        if (!(self::$adapter instanceof LogoutAuthAdapterInterface)) {
            return ['authenticated' => false, 'provider' => self::configured() ? 'unsupported' : 'unconfigured'];
        }
        $status = self::$adapter->logout();
        return is_array($status) ? $status : ['authenticated' => false];
    }
}
