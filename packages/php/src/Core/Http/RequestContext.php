<?php

namespace Plinth\DeckCore\Core\Http;

/**
 * Framework-agnostic HTTP request value object.
 *
 * Bridges ThinkPHP 5, ThinkPHP 8, Laravel, PSR-7 (Slim / Symfony / Mezzio),
 * Workerman/Swoole, and unit tests into one uniform request contract.
 */
class RequestContext
{
    /** @var string */
    private $method;
    /** @var string */
    private $path;
    /** @var array */
    private $query;
    /** @var array */
    private $body;
    /** @var array */
    private $headers;
    /** @var array */
    private $cookies;
    /** @var array */
    private $files;
    /** @var string */
    private $rawBody;
    /** @var array */
    private $server;
    /** @var array */
    private $attributes;
    /** @var array|null */
    private $decodedJson = null;
    /** @var bool|null */
    private $hasValidJsonBody = null;

    public function __construct(
        $method = 'GET',
        $path = '/',
        array $query = [],
        array $body = [],
        array $headers = [],
        array $cookies = [],
        array $files = [],
        $rawBody = '',
        array $server = [],
        array $attributes = []
    ) {
        $this->method = strtoupper(trim((string)$method) ?: 'GET');
        $this->path = self::normalizePath((string)$path);
        $this->query = $query;
        $this->body = $body;
        $this->headers = self::normalizeHeaders($headers);
        $this->cookies = $cookies;
        $this->files = $files;
        $this->rawBody = (string)$rawBody;
        $this->server = $server;
        $this->attributes = $attributes;
    }

    /**
     * Build a RequestContext from PHP superglobals.
     *
     * @param string|null $rawBody Optional pre-read request body (for testing/replay).
     * @return self
     */
    public static function fromGlobals(?string $rawBody = null)
    {
        $server = isset($_SERVER) && is_array($_SERVER) ? $_SERVER : [];
        $method = isset($server['REQUEST_METHOD']) ? (string)$server['REQUEST_METHOD'] : 'GET';
        $uri = isset($server['REQUEST_URI']) ? (string)$server['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $headers = [];
        foreach ($server as $key => $value) {
            if (strpos((string)$key, 'HTTP_') === 0) {
                $name = strtolower(str_replace('_', '-', substr((string)$key, 5)));
                $headers[$name] = (string)$value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', (string)$key));
                $headers[$name] = (string)$value;
            }
        }

        if ($rawBody === null) {
            $raw = @file_get_contents('php://input');
            $rawBody = is_string($raw) ? $raw : '';
        }

        $query = isset($_GET) && is_array($_GET) ? $_GET : [];
        $body = isset($_POST) && is_array($_POST) ? $_POST : [];
        $cookies = isset($_COOKIE) && is_array($_COOKIE) ? $_COOKIE : [];
        $files = isset($_FILES) && is_array($_FILES) ? $_FILES : [];

        return new self($method, $path, $query, $body, $headers, $cookies, $files, $rawBody, $server, []);
    }

    /**
     * Duck-typed builder from any PSR-7 ServerRequestInterface implementation
     * without requiring psr/http-message as a hard dependency.
     *
     * @param object $psrRequest
     * @return self
     */
    public static function fromPsrRequest($psrRequest)
    {
        if (!is_object($psrRequest)) {
            throw new \InvalidArgumentException('PSR-7 request must be an object.');
        }

        $method = method_exists($psrRequest, 'getMethod') ? (string)$psrRequest->getMethod() : 'GET';
        $path = '/';
        if (method_exists($psrRequest, 'getUri')) {
            $uri = $psrRequest->getUri();
            if (is_object($uri) && method_exists($uri, 'getPath')) {
                $path = (string)$uri->getPath();
            }
        }

        $query = method_exists($psrRequest, 'getQueryParams') ? $psrRequest->getQueryParams() : [];
        $query = is_array($query) ? $query : [];

        $parsedBody = method_exists($psrRequest, 'getParsedBody') ? $psrRequest->getParsedBody() : [];
        $body = is_array($parsedBody) ? $parsedBody : [];

        $headers = [];
        if (method_exists($psrRequest, 'getHeaders')) {
            $rawHeaders = $psrRequest->getHeaders();
            if (is_array($rawHeaders)) {
                foreach ($rawHeaders as $name => $values) {
                    $headers[(string)$name] = is_array($values) ? implode(', ', $values) : (string)$values;
                }
            }
        }

        $cookies = method_exists($psrRequest, 'getCookieParams') ? $psrRequest->getCookieParams() : [];
        $cookies = is_array($cookies) ? $cookies : [];

        $files = method_exists($psrRequest, 'getUploadedFiles') ? $psrRequest->getUploadedFiles() : [];
        $files = is_array($files) ? $files : [];

        $rawBody = '';
        if (method_exists($psrRequest, 'getBody')) {
            $stream = $psrRequest->getBody();
            if (is_object($stream)) {
                $rawBody = (string)$stream;
            } elseif (is_string($stream)) {
                $rawBody = $stream;
            }
        }

        $server = method_exists($psrRequest, 'getServerParams') ? $psrRequest->getServerParams() : [];
        $server = is_array($server) ? $server : [];

        $attributes = method_exists($psrRequest, 'getAttributes') ? $psrRequest->getAttributes() : [];
        $attributes = is_array($attributes) ? $attributes : [];

        return new self($method, $path, $query, $body, $headers, $cookies, $files, $rawBody, $server, $attributes);
    }

    public function method()
    {
        return $this->method;
    }

    public function isMethod($method)
    {
        return $this->method === strtoupper((string)$method);
    }

    public function isPost()
    {
        return $this->method === 'POST';
    }

    public function path()
    {
        return $this->path;
    }

    public function query($key = null, $default = null)
    {
        if ($key === null) {
            return $this->query;
        }
        return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
    }

    public function post($key = null, $default = null)
    {
        if ($key === null) {
            return $this->body;
        }
        return array_key_exists($key, $this->body) ? $this->body[$key] : $default;
    }

    public function rawBody()
    {
        return $this->rawBody;
    }

    /**
     * Decode JSON request body when present (cached per instance).
     *
     * @return array
     */
    public function json()
    {
        if ($this->decodedJson !== null) {
            return $this->decodedJson;
        }
        $trimmed = trim($this->rawBody);
        if ($trimmed === '') {
            $this->hasValidJsonBody = false;
            $this->decodedJson = [];
            return $this->decodedJson;
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            $this->hasValidJsonBody = true;
            $this->decodedJson = $decoded;
        } else {
            $this->hasValidJsonBody = false;
            $this->decodedJson = [];
        }
        return $this->decodedJson;
    }

    /**
     * Returns true when rawBody contained a valid JSON object/array (including empty {} or []).
     *
     * @return bool
     */
    public function hasJsonBody()
    {
        if ($this->hasValidJsonBody === null) {
            $this->json();
        }
        return (bool)$this->hasValidJsonBody;
    }

    /**
     * Merged input map: route attributes < query < body < decoded JSON.
     *
     * @return array
     */
    public function all()
    {
        return array_merge($this->attributes, $this->query, $this->body, $this->json());
    }

    /**
     * Read a single parameter by key across JSON body, POST body, query string, and route params.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function input($key, $default = null)
    {
        $key = (string)$key;
        $json = $this->json();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }
        if (array_key_exists($key, $this->body)) {
            return $this->body[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        if (array_key_exists($key, $this->attributes)) {
            return $this->attributes[$key];
        }
        return $default;
    }

    public function headers()
    {
        return $this->headers;
    }

    public function header($name, $default = null)
    {
        $normalized = strtolower(trim((string)$name));
        return array_key_exists($normalized, $this->headers) ? $this->headers[$normalized] : $default;
    }

    public function cookies()
    {
        return $this->cookies;
    }

    public function cookie($name, $default = null)
    {
        $name = (string)$name;
        return array_key_exists($name, $this->cookies) ? $this->cookies[$name] : $default;
    }

    public function files()
    {
        return $this->files;
    }

    public function file($name)
    {
        $name = (string)$name;
        return array_key_exists($name, $this->files) ? $this->files[$name] : null;
    }

    public function server($key = null, $default = null)
    {
        if ($key === null) {
            return $this->server;
        }
        return array_key_exists($key, $this->server) ? $this->server[$key] : $default;
    }

    public function attributes()
    {
        return $this->attributes;
    }

    public function attribute($key, $default = null)
    {
        $key = (string)$key;
        return array_key_exists($key, $this->attributes) ? $this->attributes[$key] : $default;
    }

    public function withAttribute($key, $value)
    {
        $clone = clone $this;
        $clone->attributes[(string)$key] = $value;
        return $clone;
    }

    public function withAttributes(array $attributes)
    {
        $clone = clone $this;
        $clone->attributes = array_merge($clone->attributes, $attributes);
        return $clone;
    }

    private static function normalizePath($path)
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return '/';
        }
        return '/' . ltrim($trimmed, '/');
    }

    private static function normalizeHeaders(array $headers)
    {
        $result = [];
        foreach ($headers as $key => $value) {
            $normalized = strtolower(trim((string)$key));
            if ($normalized === '') {
                continue;
            }
            $result[$normalized] = is_array($value) ? implode(', ', $value) : (string)$value;
        }
        return $result;
    }
}
