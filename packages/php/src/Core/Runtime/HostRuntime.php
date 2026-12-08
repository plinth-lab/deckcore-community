<?php

namespace Plinth\DeckCore\Core\Runtime;

/**
 * Framework-agnostic host runtime bridge for DeckCore core & feature modules.
 *
 * Host adapters (ThinkPHP 5, ThinkPHP 8, Laravel, Webman, CLI, tests) register
 * path, config, database, cache, and optional business-tree resolvers here once
 * during bootstrap so Core / DataExport / DocCenter / Notification / Task stay
 * completely free of host framework globals and static facades.
 */
class HostRuntime
{
    /** @var string */
    private static $rootPath = '';
    /** @var string */
    private static $appPath = '';
    /** @var string */
    private static $runtimePath = '';
    /** @var string */
    private static $defaultDbConnection = '';
    /** @var callable|null */
    private static $configResolver = null;
    /** @var callable|null */
    private static $dbResolver = null;
    /** @var callable|null */
    private static $freshDbResolver = null;
    /** @var callable|null */
    private static $cacheGetter = null;
    /** @var callable|null */
    private static $cacheSetter = null;
    /** @var callable|null */
    private static $gameTreeResolver = null;
    /** @var callable|null */
    private static $roleTagsResolver = null;
    /** @var callable|null */
    private static $logger = null;

    public static function configure(array $options)
    {
        if (array_key_exists('rootPath', $options)) {
            self::setRootPath((string)$options['rootPath']);
        }
        if (array_key_exists('appPath', $options)) {
            self::setAppPath((string)$options['appPath']);
        }
        if (array_key_exists('runtimePath', $options)) {
            self::setRuntimePath((string)$options['runtimePath']);
        }
        if (array_key_exists('defaultDbConnection', $options)) {
            self::setDefaultDbConnection((string)$options['defaultDbConnection']);
        }
        if (isset($options['configResolver']) && is_callable($options['configResolver'])) {
            self::setConfigResolver($options['configResolver']);
        }
        if (isset($options['dbResolver']) && is_callable($options['dbResolver'])) {
            self::setDbResolver($options['dbResolver']);
        }
        if (isset($options['freshDbResolver']) && is_callable($options['freshDbResolver'])) {
            self::setFreshDbResolver($options['freshDbResolver']);
        }
        if (isset($options['cacheGetter']) && is_callable($options['cacheGetter'])) {
            self::$cacheGetter = $options['cacheGetter'];
        }
        if (isset($options['cacheSetter']) && is_callable($options['cacheSetter'])) {
            self::$cacheSetter = $options['cacheSetter'];
        }
        if (isset($options['gameTreeResolver']) && is_callable($options['gameTreeResolver'])) {
            self::setGameTreeResolver($options['gameTreeResolver']);
        }
        if (isset($options['roleTagsResolver']) && is_callable($options['roleTagsResolver'])) {
            self::setRoleTagsResolver($options['roleTagsResolver']);
        }
        if (isset($options['logger']) && is_callable($options['logger'])) {
            self::$logger = $options['logger'];
        }
    }

    public static function reset()
    {
        self::$rootPath = '';
        self::$appPath = '';
        self::$runtimePath = '';
        self::$defaultDbConnection = '';
        self::$configResolver = null;
        self::$dbResolver = null;
        self::$freshDbResolver = null;
        self::$cacheGetter = null;
        self::$cacheSetter = null;
        self::$gameTreeResolver = null;
        self::$roleTagsResolver = null;
        self::$logger = null;
    }

    public static function setRootPath($path)
    {
        self::$rootPath = rtrim((string)$path, '/\\');
    }

    public static function rootPath($fallback = '')
    {
        if (self::$rootPath !== '') {
            return self::$rootPath;
        }
        if ($fallback !== '') {
            return rtrim((string)$fallback, '/\\');
        }
        return dirname(__DIR__, 7);
    }

    public static function setAppPath($path)
    {
        self::$appPath = rtrim((string)$path, '/\\');
    }

    public static function appPath($fallback = '')
    {
        if (self::$appPath !== '') {
            return self::$appPath;
        }
        if ($fallback !== '') {
            return rtrim((string)$fallback, '/\\');
        }
        return self::rootPath() . DIRECTORY_SEPARATOR . 'application';
    }

    public static function setRuntimePath($path)
    {
        self::$runtimePath = rtrim((string)$path, '/\\');
    }

    public static function runtimePath($fallback = '')
    {
        if (self::$runtimePath !== '') {
            return self::$runtimePath;
        }
        if ($fallback !== '') {
            return rtrim((string)$fallback, '/\\');
        }
        return self::rootPath() . DIRECTORY_SEPARATOR . 'runtime';
    }

    public static function setDefaultDbConnection($connection)
    {
        self::$defaultDbConnection = trim((string)$connection);
    }

    public static function defaultDbConnection($fallback = '')
    {
        return self::$defaultDbConnection !== '' ? self::$defaultDbConnection : trim((string)$fallback);
    }

    public static function setConfigResolver(callable $resolver)
    {
        self::$configResolver = $resolver;
    }

    public static function config($key, $default = null)
    {
        if (self::$configResolver !== null) {
            try {
                $value = call_user_func(self::$configResolver, (string)$key, $default);
                return $value !== null ? $value : $default;
            } catch (\Throwable $e) {
                return $default;
            }
        }
        return $default;
    }

    public static function setDbResolver(callable $resolver)
    {
        self::$dbResolver = $resolver;
    }

    public static function hasDbResolver()
    {
        return self::$dbResolver !== null;
    }

    /**
     * Resolve a database connection handle from the host adapter.
     *
     * @param string $connection Optional named connection; empty string uses host default.
     * @return mixed|null
     */
    public static function db($connection = '')
    {
        if (self::$dbResolver === null) {
            return null;
        }
        try {
            return call_user_func(self::$dbResolver, (string)$connection);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function setFreshDbResolver(callable $resolver)
    {
        self::$freshDbResolver = $resolver;
    }

    /**
     * Resolve an independent/fresh database connection (e.g. for KILL QUERY).
     * Falls back to the regular dbResolver when no fresh resolver is registered.
     *
     * @param string $connection
     * @return mixed|null
     */
    public static function freshDb($connection = '')
    {
        if (self::$freshDbResolver !== null) {
            try {
                return call_user_func(self::$freshDbResolver, (string)$connection);
            } catch (\Throwable $e) {
                return null;
            }
        }
        return self::db($connection);
    }

    public static function setCacheResolvers(callable $getter, callable $setter)
    {
        self::$cacheGetter = $getter;
        self::$cacheSetter = $setter;
    }

    public static function cacheGet($key, $default = null)
    {
        if (self::$cacheGetter === null) {
            return $default;
        }
        try {
            $value = call_user_func(self::$cacheGetter, (string)$key);
            return $value !== null && $value !== false ? $value : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public static function cacheSet($key, $value, $ttl = 60)
    {
        if (self::$cacheSetter === null) {
            return false;
        }
        try {
            return (bool)call_user_func(self::$cacheSetter, (string)$key, $value, (int)$ttl);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function setGameTreeResolver(callable $resolver)
    {
        self::$gameTreeResolver = $resolver;
    }

    /**
     * Load optional host-supplied active game/app hierarchy for export permission UI.
     *
     * @return array|null Null when no host resolver is registered.
     */
    public static function resolveGameTree()
    {
        if (self::$gameTreeResolver === null) {
            return null;
        }
        try {
            $result = call_user_func(self::$gameTreeResolver);
            return is_array($result) ? $result : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function setRoleTagsResolver(callable $resolver)
    {
        self::$roleTagsResolver = $resolver;
    }

    /**
     * Load optional host-supplied role tags (e.g. admin/tech) for an account.
     *
     * @param string $username
     * @return array
     */
    public static function resolveRoleTags($username)
    {
        $username = trim((string)$username);
        if ($username === '' || self::$roleTagsResolver === null) {
            return [];
        }
        try {
            $result = call_user_func(self::$roleTagsResolver, $username);
            return is_array($result) ? array_values($result) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function hasLogger()
    {
        return self::$logger !== null;
    }

    /**
     * Record a runtime diagnostic message via host logger when registered.
     *
     * @param string $message
     * @param string $level
     * @return void
     */
    public static function log($message, $level = 'error')
    {
        if (self::$logger === null) {
            return;
        }
        try {
            call_user_func(self::$logger, (string)$message, (string)$level);
        } catch (\Throwable $e) {
            // Never let logging failures break core runtime guards.
        }
    }
}
