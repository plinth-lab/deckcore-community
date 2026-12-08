<?php

namespace Plinth\DeckCore\Laravel;

use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigSupport;
use Plinth\DeckCore\Core\Resource\ResourceDefinition;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * Laravel 10 / 11 / 12 host runtime bootstrapper.
 *
 * Wires Laravel facades (\Illuminate\Support\Facades\Config, DB, Cache, Log)
 * into DeckCore's framework-agnostic HostRuntime using is_callable() so
 * Laravel's Facade::__callStatic works seamlessly without hard Composer deps.
 */
class LaravelHostBridge
{
    /**
     * Bootstrap DeckCore Core & feature modules inside a Laravel application.
     *
     * @param array $options Optional overrides:
     *   - rootPath (string)
     *   - appPath (string)
     *   - defaultDbConnection (string)
     *   - defaultControllerBaseClass (string)
     *   - gameTreeResolver (callable)
     *   - configFacade (string class name, default \Illuminate\Support\Facades\Config)
     *   - dbFacade (string class name, default \Illuminate\Support\Facades\DB)
     *   - cacheFacade (string class name, default \Illuminate\Support\Facades\Cache)
     *   - logFacade (string class name, default \Illuminate\Support\Facades\Log)
     * @return void
     */
    public static function boot(array $options = [])
    {
        $configFacade = isset($options['configFacade']) ? (string)$options['configFacade'] : '\\Illuminate\\Support\\Facades\\Config';
        $dbFacade = isset($options['dbFacade']) ? (string)$options['dbFacade'] : '\\Illuminate\\Support\\Facades\\DB';
        $cacheFacade = isset($options['cacheFacade']) ? (string)$options['cacheFacade'] : '\\Illuminate\\Support\\Facades\\Cache';
        $logFacade = isset($options['logFacade']) ? (string)$options['logFacade'] : '\\Illuminate\\Support\\Facades\\Log';

        $rootPath = isset($options['rootPath']) ? (string)$options['rootPath'] : '';
        if ($rootPath === '' && function_exists('base_path')) {
            $rootPath = (string)base_path();
        }
        $appPath = isset($options['appPath']) ? (string)$options['appPath'] : '';
        if ($appPath === '' && function_exists('app_path')) {
            $appPath = (string)app_path();
        }
        $runtimePath = isset($options['runtimePath']) ? (string)$options['runtimePath'] : '';
        if ($runtimePath === '' && function_exists('storage_path')) {
            $runtimePath = (string)storage_path('framework/flowdesk');
        }

        $configResolver = function ($key, $default = null) use ($configFacade) {
            if (!class_exists($configFacade) || !is_callable([$configFacade, 'get'])) {
                return $default;
            }
            $value = $configFacade::get((string)$key, $default);
            return $value !== null ? $value : $default;
        };

        $dbResolver = function ($connection = '') use ($dbFacade) {
            if (!class_exists($dbFacade) || !is_callable([$dbFacade, 'connection'])) {
                return null;
            }
            $name = trim((string)$connection);
            $conn = $name !== '' ? $dbFacade::connection($name) : $dbFacade::connection();
            if (is_object($conn) && method_exists($conn, 'getPdo')) {
                $pdo = $conn->getPdo();
                if ($pdo instanceof \PDO) {
                    return new PdoConnection($pdo);
                }
            }
            return $conn;
        };

        $cacheGetter = function ($key) use ($cacheFacade) {
            if (!class_exists($cacheFacade) || !is_callable([$cacheFacade, 'get'])) {
                return null;
            }
            return $cacheFacade::get((string)$key);
        };

        $cacheSetter = function ($key, $value, $ttl = 60) use ($cacheFacade) {
            if (!class_exists($cacheFacade) || !is_callable([$cacheFacade, 'put'])) {
                return false;
            }
            return (bool)$cacheFacade::put((string)$key, $value, (int)$ttl);
        };

        $logger = function ($message, $level = 'error') use ($logFacade) {
            if (!class_exists($logFacade) || !is_callable([$logFacade, 'log'])) {
                return;
            }
            $logFacade::log((string)$level, (string)$message);
        };

        $runtimeOpts = [
            'configResolver' => $configResolver,
            'dbResolver' => $dbResolver,
            'cacheGetter' => $cacheGetter,
            'cacheSetter' => $cacheSetter,
            'logger' => $logger,
        ];
        if ($rootPath !== '') {
            $runtimeOpts['rootPath'] = $rootPath;
        }
        if ($appPath !== '') {
            $runtimeOpts['appPath'] = $appPath;
        }
        if ($runtimePath !== '') {
            $runtimeOpts['runtimePath'] = $runtimePath;
        }
        if (isset($options['defaultDbConnection'])) {
            $runtimeOpts['defaultDbConnection'] = (string)$options['defaultDbConnection'];
        }
        if (isset($options['freshDbResolver']) && is_callable($options['freshDbResolver'])) {
            $runtimeOpts['freshDbResolver'] = $options['freshDbResolver'];
        }
        if (isset($options['gameTreeResolver']) && is_callable($options['gameTreeResolver'])) {
            $runtimeOpts['gameTreeResolver'] = $options['gameTreeResolver'];
        }
        if (isset($options['roleTagsResolver']) && is_callable($options['roleTagsResolver'])) {
            $runtimeOpts['roleTagsResolver'] = $options['roleTagsResolver'];
        }

        HostRuntime::configure($runtimeOpts);
        FieldConfigSupport::configureDefaults([
            'connectionResolver' => function ($connection = '') use ($dbResolver) {
                $conn = call_user_func($dbResolver, (string)$connection);
                if ($conn === null) {
                    throw new \RuntimeException('Laravel database connection is unavailable: ' . (string)$connection);
                }
                return $conn;
            },
            'logger' => $logger,
        ]);

        if (!empty($options['defaultControllerBaseClass'])) {
            ResourceDefinition::setDefaultControllerBaseClass((string)$options['defaultControllerBaseClass']);
        }
    }
}
