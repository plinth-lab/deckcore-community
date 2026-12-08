<?php

namespace Plinth\DeckCore\ThinkPHP8;

use Plinth\DeckCore\Core\FieldConfig\FieldConfigSupport;
use Plinth\DeckCore\Core\Resource\ResourceDefinition;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * ThinkPHP 8 host runtime bootstrapper.
 *
 * Wires ThinkPHP 8 facades (\think\facade\Config, \think\facade\Db,
 * \think\facade\Cache, \think\facade\Log, \think\facade\App) into DeckCore's
 * framework-agnostic HostRuntime without touching any ThinkPHP 5 classes.
 */
class ThinkPHP8HostBridge
{
    /**
     * Bootstrap DeckCore Core & feature modules inside a ThinkPHP 8 host application.
     *
     * @param array $options Optional overrides:
     *   - rootPath (string)
     *   - appPath (string)
     *   - defaultDbConnection (string)
     *   - defaultControllerBaseClass (string)
     *   - gameTreeResolver (callable)
     *   - configFacade (string class name, default \think\facade\Config)
     *   - dbFacade (string class name, default \think\facade\Db)
     *   - cacheFacade (string class name, default \think\facade\Cache)
     *   - logFacade (string class name, default \think\facade\Log)
     *   - appFacade (string class name, default \think\facade\App)
     * @return void
     */
    public static function boot(array $options = [])
    {
        $configFacade = isset($options['configFacade']) ? (string)$options['configFacade'] : '\\think\\facade\\Config';
        $dbFacade = isset($options['dbFacade']) ? (string)$options['dbFacade'] : '\\think\\facade\\Db';
        $cacheFacade = isset($options['cacheFacade']) ? (string)$options['cacheFacade'] : '\\think\\facade\\Cache';
        $logFacade = isset($options['logFacade']) ? (string)$options['logFacade'] : '\\think\\facade\\Log';
        $appFacade = isset($options['appFacade']) ? (string)$options['appFacade'] : '\\think\\facade\\App';

        $rootPath = isset($options['rootPath']) ? (string)$options['rootPath'] : '';
        if ($rootPath === '' && class_exists($appFacade) && is_callable([$appFacade, 'getRootPath'])) {
            $rootPath = (string)$appFacade::getRootPath();
        }
        $appPath = isset($options['appPath']) ? (string)$options['appPath'] : '';
        if ($appPath === '' && class_exists($appFacade) && is_callable([$appFacade, 'getAppPath'])) {
            $appPath = (string)$appFacade::getAppPath();
        }
        $runtimePath = isset($options['runtimePath']) ? (string)$options['runtimePath'] : '';
        if ($runtimePath === '' && class_exists($appFacade) && is_callable([$appFacade, 'getRuntimePath'])) {
            $runtimePath = (string)$appFacade::getRuntimePath();
        }

        $configResolver = function ($key, $default = null) use ($configFacade) {
            if (!class_exists($configFacade) || !is_callable([$configFacade, 'get'])) {
                return $default;
            }
            $value = $configFacade::get((string)$key, $default);
            return $value !== null ? $value : $default;
        };

        $dbResolver = function ($connection = '') use ($dbFacade) {
            if (!class_exists($dbFacade) || !is_callable([$dbFacade, 'connect'])) {
                return null;
            }
            $name = trim((string)$connection);
            return $name !== '' ? $dbFacade::connect($name) : $dbFacade::connect();
        };

        $cacheGetter = function ($key) use ($cacheFacade) {
            if (!class_exists($cacheFacade) || !is_callable([$cacheFacade, 'get'])) {
                return null;
            }
            return $cacheFacade::get((string)$key);
        };

        $cacheSetter = function ($key, $value, $ttl = 60) use ($cacheFacade) {
            if (!class_exists($cacheFacade) || !is_callable([$cacheFacade, 'set'])) {
                return false;
            }
            return (bool)$cacheFacade::set((string)$key, $value, (int)$ttl);
        };

        $logger = function ($message, $level = 'error') use ($logFacade) {
            if (!class_exists($logFacade) || !is_callable([$logFacade, 'record'])) {
                return;
            }
            $logFacade::record((string)$message, (string)$level);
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
                    throw new \RuntimeException('ThinkPHP 8 database connection is unavailable: ' . (string)$connection);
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
