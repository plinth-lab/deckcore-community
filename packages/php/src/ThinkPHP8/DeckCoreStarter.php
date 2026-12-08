<?php

namespace Plinth\DeckCore\ThinkPHP8;

use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\ThinkPHP8\Http\ThinkPHP8HttpAdapter;

/**
 * 15-minute turnkey DeckCore Starter for ThinkPHP 8.
 *
 * Boots ThinkPHP8HostBridge, resolves the database connection (PDO or custom
 * ConnectionInterface), wires Auth + RBAC + Migrator + DeckCoreKernel, and
 * provides one-line route registration and request dispatching without touching
 * any ThinkPHP 5 classes.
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
     * Create a ready-to-run DeckCore starter inside ThinkPHP 8.
     *
     * @param array $options Optional keys:
     *   - db (ConnectionInterface|\PDO|object|null): explicit DB connection (supports TP8 Connection::getPdo())
     *   - hostBridge (array): options forwarded to ThinkPHP8HostBridge::boot()
     *   - skipHostBridge (bool): set true if ThinkPHP8HostBridge::boot() was already called
     *   - responseFactory (callable|null): optional custom response factory forwarded to ThinkPHP8HttpAdapter::toResponse()
     *   - plus all DeckCoreStarterKit options (autoMigrate, capabilityConfig, tablePrefix, nodeKey, catalog, etc.)
     * @return self
     */
    public static function create(array $options = [])
    {
        if (empty($options['skipHostBridge'])) {
            $bridgeOpts = isset($options['hostBridge']) && is_array($options['hostBridge'])
                ? $options['hostBridge']
                : [];
            ThinkPHP8HostBridge::boot($bridgeOpts);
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
     * Handle an incoming ThinkPHP 8 Request and return a ThinkPHP 8 Response.
     *
     * @param object $tp8Request
     * @return object
     */
    public function handleThinkPHP8Request($tp8Request)
    {
        $ctx = ThinkPHP8HttpAdapter::fromRequest($tp8Request);
        $spec = $this->kit->handle($ctx);
        return ThinkPHP8HttpAdapter::toResponse($spec, $this->responseFactory);
    }

    /**
     * Register catch-all DeckCore routes onto ThinkPHP 8's Route facade or Route instance (duck-typed).
     * Safely resolves the live Request object for both root and wildcard '<any>' routes.
     *
     * @param object|string $routeFacade Instance or facade class name '\think\facade\Route'
     * @param array $prefixes Route prefixes to forward to DeckCoreKernel
     * @param callable|null $requestResolver Optional custom fn(): object returning the active request
     * @return void
     */
    public function registerRoutes(
        $routeFacade = '\\think\\facade\\Route',
        array $prefixes = ['flowdesk', 'api/flowdesk'],
        ?callable $requestResolver = null
    ) {
        $starter = $this;
        $handler = function ($firstArg = null) use ($starter, $requestResolver) {
            if ($requestResolver !== null) {
                $req = call_user_func($requestResolver);
                if (is_object($req)) {
                    return $starter->handleThinkPHP8Request($req);
                }
            }
            if (is_object($firstArg)) {
                return $starter->handleThinkPHP8Request($firstArg);
            }
            if (class_exists('\\think\\facade\\Request') && is_callable(['\\think\\facade\\Request', 'instance'])) {
                $req = \think\facade\Request::instance();
                if (is_object($req)) {
                    return $starter->handleThinkPHP8Request($req);
                }
            }
            if (function_exists('request')) {
                $req = request();
                if (is_object($req)) {
                    return $starter->handleThinkPHP8Request($req);
                }
            }
            return ThinkPHP8HttpAdapter::toResponse($starter->kit()->handle(RequestContext::fromGlobals()), $starter->responseFactory);
        };

        foreach ($prefixes as $prefix) {
            $clean = trim((string)$prefix, '/');
            if ($clean === '') {
                continue;
            }
            $patterns = [$clean, $clean . '/<any>'];
            foreach ($patterns as $pattern) {
                $rule = is_object($routeFacade)
                    ? $routeFacade->any($pattern, $handler)
                    : $routeFacade::any($pattern, $handler);
                if (strpos($pattern, '<any>') !== false && is_object($rule) && method_exists($rule, 'pattern')) {
                    $rule->pattern(['any' => '.*']);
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
            throw new \InvalidArgumentException('ThinkPHP8 DeckCoreStarter received an invalid explicit "db" option.');
        }
        $candidate = HostRuntime::db(isset($options['connection']) ? (string)$options['connection'] : '');
        if ($candidate instanceof ConnectionInterface) {
            return $candidate;
        }
        if ($candidate instanceof \PDO) {
            return new PdoConnection($candidate);
        }
        if (is_object($candidate) && method_exists($candidate, 'getPdo')) {
            $pdo = $candidate->getPdo();
            if ($pdo instanceof \PDO) {
                return new PdoConnection($pdo);
            }
        }
        throw new \RuntimeException('ThinkPHP8 DeckCoreStarter could not resolve a valid ConnectionInterface.');
    }
}
