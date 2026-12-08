<?php

namespace Plinth\DeckCore\Core\Http;

/**
 * Composable, framework-agnostic HTTP kernel for mounting DeckCore feature
 * handlers and business route registrars onto one HttpDispatcher.
 *
 * Works identically behind ThinkPHP 5, ThinkPHP 8, Laravel, PSR-7 (Slim /
 * Symfony / Mezzio), or standalone PHP SAPI.
 */
class DeckCoreKernel
{
    /** @var HttpDispatcher */
    private $dispatcher;

    public function __construct(?HttpDispatcher $dispatcher = null)
    {
        $this->dispatcher = $dispatcher !== null ? $dispatcher : new HttpDispatcher();
    }

    /**
     * Mount a feature handler (any object with registerRoutes(HttpDispatcher, ...))
     * or a route registrar callable(HttpDispatcher).
     *
     * @param object|callable $handler
     * @param string $prefix Optional route prefix override
     * @return $this
     */
    public function mount($handler, $prefix = '')
    {
        if (is_callable($handler)) {
            call_user_func($handler, $this->dispatcher);
            return $this;
        }
        if (is_object($handler) && method_exists($handler, 'registerRoutes')) {
            if ($prefix !== '') {
                $handler->registerRoutes($this->dispatcher, (string)$prefix);
            } else {
                $handler->registerRoutes($this->dispatcher);
            }
            return $this;
        }
        throw new \InvalidArgumentException('DeckCoreKernel::mount() requires a callable or an object implementing registerRoutes().');
    }

    /** Register a pre-dispatch middleware/hook on the underlying dispatcher. */
    public function before(callable $hook)
    {
        $this->dispatcher->before($hook);
        return $this;
    }

    /**
     * Mount the standard DeckCore host endpoints (Host shell/bootstrap/share,
     * Auth lifecycle, Preferences, Query Cancellation, and optional Schema API)
     * in one call for any framework adapter (TP8, Laravel, PSR-7, standalone).
     *
     * @param array $options Optional overrides:
     *   - host (HostHandler|false)
     *   - auth (AuthHandler|false)
     *   - preference (PreferenceHandler|false)
     *   - queryCancellation (QueryCancellationHandler|false)
     *   - schema (SchemaHandler|null)
     * @return $this
     */
    public function mountStandardHost(array $options = [])
    {
        $auth = array_key_exists('auth', $options) ? $options['auth'] : new AuthHandler();
        if ($auth instanceof AuthHandler) {
            $this->mount($auth);
        }

        $preference = array_key_exists('preference', $options) ? $options['preference'] : new PreferenceHandler();
        if ($preference instanceof PreferenceHandler) {
            $this->mount($preference);
        }

        $queryCancel = array_key_exists('queryCancellation', $options) ? $options['queryCancellation'] : new QueryCancellationHandler();
        if ($queryCancel instanceof QueryCancellationHandler) {
            $this->mount($queryCancel);
        }

        if (isset($options['schema']) && $options['schema'] instanceof SchemaHandler) {
            $this->mount($options['schema']);
        }

        // Mount HostHandler last because it registers the wildcard /flowdesk/:module/:resource/:entry route.
        $host = array_key_exists('host', $options) ? $options['host'] : new HostHandler();
        if ($host instanceof HostHandler) {
            $this->mount($host);
        }

        return $this;
    }

    public function dispatcher()
    {
        return $this->dispatcher;
    }

    public function routes()
    {
        return $this->dispatcher->routes();
    }

    public function handle(RequestContext $request)
    {
        return $this->dispatcher->dispatch($request);
    }
}
