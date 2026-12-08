<?php

namespace Plinth\DeckCore\ThinkPHP8\Http;

use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

/**
 * ThinkPHP 8 HTTP adapter bridging TP8 Request/Response with DeckCore's
 * RequestContext, ResponseSpec, and HttpDispatcher.
 *
 * Uses duck-typing so it stays compatible across ThinkPHP 6 / 8 minor versions
 * and can be verified without requiring ThinkPHP 8 vendor packages at lint time.
 */
class ThinkPHP8HttpAdapter
{
    /**
     * Build a RequestContext from a ThinkPHP 8 \think\Request instance.
     *
     * @param object|null $request
     * @return RequestContext
     */
    public static function fromRequest($request = null)
    {
        if (!is_object($request)) {
            return RequestContext::fromGlobals();
        }

        $method = method_exists($request, 'method') ? strtoupper((string)$request->method()) : 'GET';
        $path = '/';
        if (method_exists($request, 'pathinfo')) {
            $path = '/' . ltrim((string)$request->pathinfo(), '/');
        } elseif (method_exists($request, 'url')) {
            $parsed = parse_url((string)$request->url(), PHP_URL_PATH);
            $path = is_string($parsed) && $parsed !== '' ? $parsed : '/';
        }

        $query = method_exists($request, 'get') ? $request->get() : [];
        $post = method_exists($request, 'post') ? $request->post() : [];
        $headers = method_exists($request, 'header') ? $request->header() : [];
        $cookies = method_exists($request, 'cookie') ? $request->cookie() : [];
        $server = method_exists($request, 'server') ? $request->server() : [];
        $route = method_exists($request, 'route') ? $request->route() : [];
        $rawBody = method_exists($request, 'getInput') ? (string)$request->getInput() : '';
        $files = isset($_FILES) && is_array($_FILES) ? $_FILES : [];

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
            is_array($route) ? $route : []
        );
    }

    /**
     * Convert a DeckCore ResponseSpec into a ThinkPHP 8 \think\Response instance
     * (or a custom response factory class for testing).
     *
     * @param ResponseSpec $spec
     * @param string $responseClass Default '\think\Response'
     * @return mixed
     */
    public static function toResponse(ResponseSpec $spec, $responseClass = '\\think\\Response')
    {
        $type = $spec->type();
        $headers = $spec->headers();
        $status = $spec->status();

        if ($type === ResponseSpec::TYPE_STREAM) {
            $spec->sendSapi();
            return null;
        }

        if (!class_exists($responseClass) || !method_exists($responseClass, 'create')) {
            throw new \RuntimeException('ThinkPHP 8 Response class not available: ' . $responseClass);
        }

        if ($type === ResponseSpec::TYPE_JSON) {
            $resp = $responseClass::create($spec->body(), 'json', $status);
        } elseif ($type === ResponseSpec::TYPE_REDIRECT) {
            $location = isset($headers['Location']) ? (string)$headers['Location'] : '/';
            $resp = $responseClass::create($location, 'redirect', $status);
        } elseif ($type === ResponseSpec::TYPE_FILE) {
            $filePath = $spec->filePath();
            if ($filePath !== '' && is_file($filePath) && is_readable($filePath)) {
                $content = file_get_contents($filePath);
                $headers['Content-Length'] = (string)filesize($filePath);
                $resp = $responseClass::create(is_string($content) ? $content : '', 'html', $status);
            } else {
                $resp = $responseClass::create('', 'html', 404);
            }
        } else {
            $resp = $responseClass::create((string)$spec->body(), 'html', $status);
        }

        if (is_object($resp) && method_exists($resp, 'header') && !empty($headers)) {
            $resp->header($headers);
        }

        return $resp;
    }

    /**
     * Dispatch a ThinkPHP 8 request through a DeckCore HttpDispatcher in one call.
     *
     * @param HttpDispatcher $dispatcher
     * @param object|null $tp8Request
     * @param string $responseClass
     * @return mixed
     */
    public static function dispatch(HttpDispatcher $dispatcher, $tp8Request = null, $responseClass = '\\think\\Response')
    {
        $context = self::fromRequest($tp8Request);
        $spec = $dispatcher->dispatch($context);
        return self::toResponse($spec, $responseClass);
    }
}
