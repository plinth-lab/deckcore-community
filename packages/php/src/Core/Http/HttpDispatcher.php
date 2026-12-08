<?php

namespace Plinth\DeckCore\Core\Http;

/**
 * Lightweight, zero-dependency HTTP route dispatcher.
 *
 * Allows DeckCore feature handlers (such as DataExportHandler) to register
 * their routes once and be mounted identically inside ThinkPHP 5, ThinkPHP 8,
 * Laravel, Slim, Symfony, or standalone PSR-7/SAPI runtimes.
 */
class HttpDispatcher
{
    /** @var array */
    private $routes = [];
    /** @var array */
    private $beforeHooks = [];
    /** @var callable|null */
    private $notFoundHandler = null;

    public function get($pattern, callable $handler)
    {
        return $this->add('GET', $pattern, $handler);
    }

    public function post($pattern, callable $handler)
    {
        return $this->add('POST', $pattern, $handler);
    }

    public function put($pattern, callable $handler)
    {
        return $this->add('PUT', $pattern, $handler);
    }

    public function delete($pattern, callable $handler)
    {
        return $this->add('DELETE', $pattern, $handler);
    }

    public function any($pattern, callable $handler)
    {
        return $this->add('*', $pattern, $handler);
    }

    /**
     * Register a route with optional :param path placeholders.
     *
     * @param string|array $methods HTTP method(s) or '*'
     * @param string $pattern Path pattern e.g. '/data-export/requests/:id'
     * @param callable $handler Receives RequestContext, returns ResponseSpec|array|string
     * @return $this
     */
    public function add($methods, $pattern, callable $handler)
    {
        $methodList = is_array($methods) ? $methods : [$methods];
        $normalizedMethods = [];
        foreach ($methodList as $method) {
            $normalizedMethods[] = strtoupper(trim((string)$method));
        }
        $normalizedPattern = self::normalizePattern((string)$pattern);

        $this->routes[] = [
            'methods' => $normalizedMethods,
            'pattern' => $normalizedPattern,
            'regex' => self::compilePattern($normalizedPattern),
            'handler' => $handler,
        ];

        return $this;
    }

    /**
     * Add a pre-dispatch hook. Returning a ResponseSpec short-circuits dispatch;
     * returning a RequestContext replaces the request passed downstream;
     * returning null continues unchanged.
     *
     * @param callable $hook
     * @return $this
     */
    public function before(callable $hook)
    {
        $this->beforeHooks[] = $hook;
        return $this;
    }

    public function setNotFoundHandler(callable $handler)
    {
        $this->notFoundHandler = $handler;
        return $this;
    }

    /**
     * Return registered route metadata (methods + pattern) for inspection or host route export.
     *
     * @return array
     */
    public function routes()
    {
        $result = [];
        foreach ($this->routes as $route) {
            $result[] = [
                'methods' => $route['methods'],
                'pattern' => $route['pattern'],
            ];
        }
        return $result;
    }

    /**
     * Dispatch a RequestContext to the first matching route and return a ResponseSpec.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function dispatch(RequestContext $request)
    {
        $currentRequest = $request;
        foreach ($this->beforeHooks as $hook) {
            $hookResult = call_user_func($hook, $currentRequest);
            if ($hookResult instanceof ResponseSpec) {
                return $hookResult;
            }
            if ($hookResult instanceof RequestContext) {
                $currentRequest = $hookResult;
            }
        }

        $method = $currentRequest->method();
        $path = self::normalizePattern($currentRequest->path());

        foreach ($this->routes as $route) {
            if (!in_array('*', $route['methods'], true) && !in_array($method, $route['methods'], true)) {
                continue;
            }
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode($value);
                }
            }
            if (!empty($params)) {
                $currentRequest = $currentRequest->withAttributes($params);
            }

            $result = call_user_func($route['handler'], $currentRequest);
            return self::normalizeResponse($result);
        }

        if ($this->notFoundHandler !== null) {
            return self::normalizeResponse(call_user_func($this->notFoundHandler, $currentRequest));
        }

        return ResponseSpec::error('Not Found: ' . $method . ' ' . $path, 404, null, 404);
    }

    private static function normalizePattern($pattern)
    {
        $trimmed = trim($pattern);
        if ($trimmed === '' || $trimmed === '/') {
            return '/';
        }
        return '/' . trim($trimmed, '/');
    }

    private static function compilePattern($pattern)
    {
        if ($pattern === '/') {
            return '#^/$#';
        }
        $segments = explode('/', trim($pattern, '/'));
        $compiled = [];
        foreach ($segments as $segment) {
            if (preg_match('/^:([a-zA-Z_][a-zA-Z0-9_]*)$/', $segment, $m)) {
                $compiled[] = '(?P<' . $m[1] . '>[^/]+)';
            } else {
                $compiled[] = preg_quote($segment, '#');
            }
        }
        return '#^/' . implode('/', $compiled) . '$#';
    }

    private static function normalizeResponse($result)
    {
        if ($result instanceof ResponseSpec) {
            return $result;
        }
        if (is_array($result)) {
            return ResponseSpec::json($result);
        }
        if (is_string($result)) {
            return ResponseSpec::text($result);
        }
        return ResponseSpec::success($result);
    }
}
