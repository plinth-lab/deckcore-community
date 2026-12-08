<?php

namespace Plinth\DeckCore\Laravel;

use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Laravel\Http\LaravelHttpAdapter;

/**
 * 15-minute turnkey DeckCore Starter for Laravel 10 / 11 / 12.
 *
 * Boots LaravelHostBridge, resolves the database connection (PDO or custom
 * ConnectionInterface), wires Auth + RBAC + Migrator + DeckCoreKernel, and
 * provides one-line route registration and request dispatching without hard
 * Composer dependencies on illuminate/*.
 */
class DeckCoreStarter
{
    /** @var DeckCoreStarterKit */
    private $kit;
    /** @var callable|null */
    private $responseFactory;

    private function __construct(DeckCoreStarterKit $kit, ?callable $responseFactory = null)
    {
        $this->kit = $kit;
        $this->responseFactory = $responseFactory;
    }

    /**
     * Create a ready-to-run DeckCore starter inside Laravel.
     *
     * @param array $options Optional keys:
     *   - db (ConnectionInterface|\PDO|null): explicit DB connection (if omitted, resolves via LaravelHostBridge / HostRuntime)
     *   - hostBridge (array): options forwarded to LaravelHostBridge::boot()
     *   - skipHostBridge (bool): set true if LaravelHostBridge::boot() was already called
     *   - responseFactory (callable|null): optional custom response factory forwarded to LaravelHttpAdapter::toResponse()
     *   - plus all DeckCoreStarterKit options (autoMigrate, capabilityConfig, tablePrefix, nodeKey, catalog, etc.)
     * @return self
     */
    public static function create(array $options = [])
    {
        if (empty($options['skipHostBridge'])) {
            $bridgeOpts = isset($options['hostBridge']) && is_array($options['hostBridge'])
                ? $options['hostBridge']
                : [];
            LaravelHostBridge::boot($bridgeOpts);
        }

        $conn = self::resolveConnection($options);
        $respFactory = isset($options['responseFactory']) && is_callable($options['responseFactory'])
            ? $options['responseFactory']
            : null;
        return new self(new DeckCoreStarterKit($conn, $options), $respFactory);
    }

    /** @return DeckCoreStarterKit */
    public function kit()
    {
        return $this->kit;
    }

    /** @return array */
    public function migrate(array $only = [])
    {
        return $this->kit->migrate($only);
    }

    /** @return array */
    public function bootstrapAdmin($username, $password, array $profile = [])
    {
        return $this->kit->bootstrapAdmin($username, $password, $profile);
    }

    /**
     * Handle an incoming Illuminate\Http\Request (or Symfony Request) and return a Laravel/Symfony Response.
     *
     * @param object $laravelRequest
     * @return object
     */
    public function handleLaravelRequest($laravelRequest)
    {
        $ctx = LaravelHttpAdapter::fromRequest($laravelRequest);
        $spec = $this->kit->handle($ctx);
        return LaravelHttpAdapter::toResponse($spec, $this->responseFactory);
    }

    /**
     * Register catch-all DeckCore routes onto Laravel's Router or Route facade (duck-typed).
     * Safely resolves the live Request object for both root and wildcard '{any}' routes.
     *
     * @param object|string $router Instance of \Illuminate\Routing\Router or facade class name '\Illuminate\Support\Facades\Route'
     * @param array $prefixes Route prefixes to forward to DeckCoreKernel
     * @param callable|null $requestResolver Optional custom fn(): object returning the active request
     * @return void
     */
    public function registerRoutes(
        $router = '\\Illuminate\\Support\\Facades\\Route',
        array $prefixes = ['/flowdesk', '/api/flowdesk'],
        ?callable $requestResolver = null
    ) {
        $starter = $this;
        $handler = function ($firstArg = null) use ($starter, $requestResolver) {
            if ($requestResolver !== null) {
                $req = call_user_func($requestResolver);
                if (is_object($req)) {
                    return $starter->handleLaravelRequest($req);
                }
            }
            if (is_object($firstArg)) {
                return $starter->handleLaravelRequest($firstArg);
            }
            if (function_exists('request')) {
                $req = request();
                if (is_object($req)) {
                    return $starter->handleLaravelRequest($req);
                }
            }
            if (class_exists('\\Illuminate\\Support\\Facades\\Request') && is_callable(['\\Illuminate\\Support\\Facades\\Request', 'instance'])) {
                $req = \Illuminate\Support\Facades\Request::instance();
                if (is_object($req)) {
                    return $starter->handleLaravelRequest($req);
                }
            }
            return LaravelHttpAdapter::toResponse($starter->kit()->handle(RequestContext::fromGlobals()), $starter->responseFactory);
        };

        foreach ($prefixes as $prefix) {
            $clean = trim((string)$prefix, '/');
            if ($clean === '') {
                continue;
            }
            $patterns = ['/' . $clean, '/' . $clean . '/{any}'];
            foreach ($patterns as $pattern) {
                $route = is_object($router)
                    ? $router->any($pattern, $handler)
                    : $router::any($pattern, $handler);
                if (strpos($pattern, '{any}') !== false && is_object($route) && method_exists($route, 'where')) {
                    $route->where('any', '.*');
                }
            }
        }
    }

    private static function resolveConnection(array $options)
    {
        if (array_key_exists('db', $options) && $options['db'] !== null) {
            $explicit = $options['db'];
            if ($explicit instanceof ConnectionInterface) {
                return $explicit;
            }
            if ($explicit instanceof \PDO) {
                return new PdoConnection($explicit);
            }
            if (is_object($explicit) && method_exists($explicit, 'getPdo')) {
                $pdo = $explicit->getPdo();
                if ($pdo instanceof \PDO) {
                    return new PdoConnection($pdo);
                }
            }
            throw new \InvalidArgumentException('Laravel DeckCoreStarter received an invalid explicit "db" option.');
        }
        $connName = isset($options['connection']) ? (string)$options['connection'] : '';
        $resolved = HostRuntime::db($connName);
        if ($resolved instanceof ConnectionInterface) {
            return $resolved;
        }
        if ($resolved instanceof \PDO) {
            return new PdoConnection($resolved);
        }
        throw new \RuntimeException('Laravel DeckCoreStarter could not resolve a valid ConnectionInterface.');
    }
}
