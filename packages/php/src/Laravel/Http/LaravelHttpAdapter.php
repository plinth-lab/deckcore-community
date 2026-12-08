<?php

namespace Plinth\DeckCore\Laravel\Http;

use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

/**
 * Laravel / Symfony HttpFoundation duck-typed HTTP adapter.
 *
 * Bridges Illuminate\Http\Request / Response (and Symfony HttpFoundation)
 * with DeckCore's RequestContext, ResponseSpec, and HttpDispatcher without
 * requiring illuminate/http as a hard Composer dependency.
 */
class LaravelHttpAdapter
{
    /**
     * Build a RequestContext from a Laravel Illuminate\Http\Request (or Symfony Request).
     *
     * @param object|null $request
     * @return RequestContext
     */
    public static function fromRequest($request = null)
    {
        if (!is_object($request)) {
            return RequestContext::fromGlobals();
        }

        $method = method_exists($request, 'method')
            ? strtoupper((string)$request->method())
            : (method_exists($request, 'getMethod') ? strtoupper((string)$request->getMethod()) : 'GET');

        $path = '/';
        if (method_exists($request, 'path')) {
            $path = '/' . ltrim((string)$request->path(), '/');
        } elseif (method_exists($request, 'getPathInfo')) {
            $path = '/' . ltrim((string)$request->getPathInfo(), '/');
        }

        $query = [];
        if (method_exists($request, 'query')) {
            $rawQuery = $request->query();
            $query = is_array($rawQuery) ? $rawQuery : [];
        } elseif (isset($request->query) && is_object($request->query) && method_exists($request->query, 'all')) {
            $rawQuery = $request->query->all();
            $query = is_array($rawQuery) ? $rawQuery : [];
        }

        $post = [];
        if (method_exists($request, 'post')) {
            $rawPost = $request->post();
            $post = is_array($rawPost) ? $rawPost : [];
        } elseif (isset($request->request) && is_object($request->request) && method_exists($request->request, 'all')) {
            $rawPost = $request->request->all();
            $post = is_array($rawPost) ? $rawPost : [];
        }

        $headers = [];
        if (isset($request->headers) && is_object($request->headers) && method_exists($request->headers, 'all')) {
            $headers = $request->headers->all();
        } elseif (method_exists($request, 'header')) {
            $rawHeaders = $request->header();
            if (is_array($rawHeaders)) {
                $headers = $rawHeaders;
            }
        }

        $cookies = [];
        if (isset($request->cookies) && is_object($request->cookies) && method_exists($request->cookies, 'all')) {
            $cookies = $request->cookies->all();
        } elseif (method_exists($request, 'cookie')) {
            $rawCookies = $request->cookie();
            if (is_array($rawCookies)) {
                $cookies = $rawCookies;
            }
        }

        $files = [];
        if (method_exists($request, 'allFiles')) {
            $rawFiles = $request->allFiles();
            if (is_array($rawFiles)) {
                $files = $rawFiles;
            }
        } elseif (isset($request->files) && is_object($request->files) && method_exists($request->files, 'all')) {
            $rawFiles = $request->files->all();
            if (is_array($rawFiles)) {
                $files = $rawFiles;
            }
        } elseif (isset($_FILES) && is_array($_FILES)) {
            $files = $_FILES;
        }

        $rawBody = method_exists($request, 'getContent') ? (string)$request->getContent() : '';

        $server = [];
        if (isset($request->server) && is_object($request->server) && method_exists($request->server, 'all')) {
            $server = $request->server->all();
        }

        $attributes = [];
        if (isset($request->attributes) && is_object($request->attributes) && method_exists($request->attributes, 'all')) {
            $rawAttrs = $request->attributes->all();
            if (is_array($rawAttrs)) {
                $attributes = $rawAttrs;
            }
        }
        if (method_exists($request, 'route')) {
            $route = $request->route();
            if (is_object($route) && method_exists($route, 'parameters')) {
                $params = $route->parameters();
                if (is_array($params)) {
                    $attributes = array_merge($attributes, $params);
                }
            }
        }

        return new RequestContext(
            $method,
            $path,
            is_array($query) ? $query : [],
            is_array($post) ? $post : [],
            is_array($headers) ? $headers : [],
            is_array($cookies) ? $cookies : [],
            $files,
            $rawBody,
            is_array($server) ? $server : [],
            $attributes
        );
    }

    /**
     * Convert a DeckCore ResponseSpec into a Laravel Response / JsonResponse / RedirectResponse,
     * or invoke a custom response factory callable($body, $status, $headers, $type).
     *
     * @param ResponseSpec $spec
     * @param callable|null $responseFactory Optional factory for custom stacks or unit tests
     * @return mixed
     */
    public static function toResponse(ResponseSpec $spec, ?callable $responseFactory = null)
    {
        $type = $spec->type();
        $status = $spec->status();
        $headers = $spec->headers();

        if ($type === ResponseSpec::TYPE_STREAM) {
            if ($responseFactory !== null) {
                return call_user_func($responseFactory, $spec->streamCallback(), $status, $headers, $type);
            }
            if (class_exists('\\Symfony\\Component\\HttpFoundation\\StreamedResponse')) {
                $cls = '\\Symfony\\Component\\HttpFoundation\\StreamedResponse';
                return new $cls($spec->streamCallback(), $status, $headers);
            }
            throw new \RuntimeException('Symfony\\Component\\HttpFoundation\\StreamedResponse is not installed; provide a responseFactory callable.');
        }

        if ($type === ResponseSpec::TYPE_FILE) {
            $filePath = $spec->filePath();
            if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
                if ($responseFactory !== null) {
                    return call_user_func($responseFactory, '', 404, $headers, $type);
                }
                return self::buildIlluminateResponse('', 404, $headers, ResponseSpec::TYPE_RAW);
            }
            $headers['Content-Length'] = (string)filesize($filePath);
            $content = (string)file_get_contents($filePath);
            if ($responseFactory !== null) {
                return call_user_func($responseFactory, $content, $status, $headers, $type);
            }
            return self::buildIlluminateResponse($content, $status, $headers, ResponseSpec::TYPE_RAW);
        }

        $body = $type === ResponseSpec::TYPE_JSON ? $spec->body() : (string)$spec->body();
        if ($responseFactory !== null) {
            return call_user_func($responseFactory, $body, $status, $headers, $type);
        }

        return self::buildIlluminateResponse($body, $status, $headers, $type);
    }

    /**
     * Dispatch a Laravel request through a DeckCore HttpDispatcher in one call.
     *
     * @param HttpDispatcher $dispatcher
     * @param object|null $laravelRequest
     * @param callable|null $responseFactory
     * @return mixed
     */
    public static function dispatch(HttpDispatcher $dispatcher, $laravelRequest = null, ?callable $responseFactory = null)
    {
        $context = self::fromRequest($laravelRequest);
        $spec = $dispatcher->dispatch($context);
        return self::toResponse($spec, $responseFactory);
    }

    private static function buildIlluminateResponse($body, $status, array $headers, $type)
    {
        if ($type === ResponseSpec::TYPE_JSON && class_exists('\\Illuminate\\Http\\JsonResponse')) {
            $cls = '\\Illuminate\\Http\\JsonResponse';
            return new $cls($body, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($type === ResponseSpec::TYPE_REDIRECT && class_exists('\\Illuminate\\Http\\RedirectResponse')) {
            $cls = '\\Illuminate\\Http\\RedirectResponse';
            $location = isset($headers['Location']) ? (string)$headers['Location'] : '/';
            return new $cls($location, $status, $headers);
        }
        if (class_exists('\\Illuminate\\Http\\Response')) {
            $cls = '\\Illuminate\\Http\\Response';
            $raw = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return new $cls((string)$raw, $status, $headers);
        }
        throw new \RuntimeException('Illuminate\\Http\\Response is not installed; provide a responseFactory callable.');
    }
}
