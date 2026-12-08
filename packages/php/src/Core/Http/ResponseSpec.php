<?php

namespace Plinth\DeckCore\Core\Http;

/**
 * Framework-agnostic HTTP response descriptor.
 *
 * Handlers return ResponseSpec instead of calling framework-specific json(),
 * download(), redirect(), or echo/exit directly. Framework adapters translate
 * ResponseSpec into native responses (TP5, TP8, Laravel, PSR-7, SAPI).
 */
class ResponseSpec
{
    const TYPE_JSON = 'json';
    const TYPE_HTML = 'html';
    const TYPE_TEXT = 'text';
    const TYPE_RAW = 'raw';
    const TYPE_REDIRECT = 'redirect';
    const TYPE_FILE = 'file';
    const TYPE_STREAM = 'stream';

    /** @var string */
    private $type;
    /** @var int */
    private $status;
    /** @var array */
    private $headers;
    /** @var mixed */
    private $body;
    /** @var string */
    private $filePath;
    /** @var string */
    private $downloadName;
    /** @var callable|null */
    private $streamCallback;

    public function __construct(
        $type = self::TYPE_JSON,
        $body = null,
        $status = 200,
        array $headers = [],
        $filePath = '',
        $downloadName = '',
        ?callable $streamCallback = null
    ) {
        $this->type = (string)$type;
        $this->body = $body;
        $this->status = (int)$status;
        $this->headers = $headers;
        $this->filePath = (string)$filePath;
        $this->downloadName = (string)$downloadName;
        $this->streamCallback = $streamCallback;
    }

    public static function json($payload, $status = 200, array $headers = [])
    {
        $headers = array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers);
        return new self(self::TYPE_JSON, $payload, $status, $headers);
    }

    /**
     * Standard DeckCore success JSON envelope: ['code' => 0, 'msg' => $msg, 'data' => $data].
     *
     * @param mixed $data
     * @param string $msg
     * @param int $status
     * @return self
     */
    public static function success($data = null, $msg = 'ok', $status = 200)
    {
        return self::json([
            'code' => 0,
            'msg' => (string)$msg,
            'data' => $data,
        ], $status);
    }

    /**
     * Standard DeckCore error JSON envelope: ['code' => $code, 'msg' => $msg, 'data' => $data].
     *
     * @param string $msg
     * @param int $code
     * @param mixed $data
     * @param int $status
     * @return self
     */
    public static function error($msg, $code = 1, $data = null, $status = 200)
    {
        return self::json([
            'code' => (int)$code,
            'msg' => (string)$msg,
            'data' => $data,
        ], $status);
    }

    public static function html($html, $status = 200, array $headers = [])
    {
        $headers = array_merge(['Content-Type' => 'text/html; charset=utf-8'], $headers);
        return new self(self::TYPE_HTML, (string)$html, $status, $headers);
    }

    public static function text($text, $status = 200, array $headers = [])
    {
        $headers = array_merge(['Content-Type' => 'text/plain; charset=utf-8'], $headers);
        return new self(self::TYPE_TEXT, (string)$text, $status, $headers);
    }

    public static function raw($body, $status = 200, array $headers = [])
    {
        return new self(self::TYPE_RAW, (string)$body, $status, $headers);
    }

    public static function redirect($location, $status = 302, array $headers = [])
    {
        $headers['Location'] = (string)$location;
        return new self(self::TYPE_REDIRECT, '', $status, $headers);
    }

    public static function download($filePath, $downloadName = '', $contentType = 'application/octet-stream', array $headers = [])
    {
        $filePath = (string)$filePath;
        $downloadName = $downloadName !== '' ? (string)$downloadName : basename($filePath);
        $headers = array_merge([
            'Content-Type' => (string)$contentType,
            'Content-Disposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n"], '', $downloadName) . '"',
        ], $headers);
        return new self(self::TYPE_FILE, null, 200, $headers, $filePath, $downloadName);
    }

    public static function stream(callable $callback, $status = 200, array $headers = [])
    {
        return new self(self::TYPE_STREAM, null, $status, $headers, '', '', $callback);
    }

    public function type()
    {
        return $this->type;
    }

    public function status()
    {
        return $this->status;
    }

    public function headers()
    {
        return $this->headers;
    }

    public function body()
    {
        return $this->body;
    }

    public function filePath()
    {
        return $this->filePath;
    }

    public function downloadName()
    {
        return $this->downloadName;
    }

    public function streamCallback()
    {
        return $this->streamCallback;
    }

    public function isJson()
    {
        return $this->type === self::TYPE_JSON;
    }

    public function withStatus($status)
    {
        $clone = clone $this;
        $clone->status = (int)$status;
        return $clone;
    }

    public function withHeader($name, $value)
    {
        $clone = clone $this;
        $clone->headers[(string)$name] = (string)$value;
        return $clone;
    }

    /**
     * Render body as raw string (JSON-encodes json responses, reads file for file responses).
     *
     * @return string
     */
    public function renderBody()
    {
        if ($this->type === self::TYPE_JSON) {
            $encoded = json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : '{}';
        }
        if ($this->type === self::TYPE_FILE) {
            if ($this->filePath !== '' && is_file($this->filePath) && is_readable($this->filePath)) {
                $content = file_get_contents($this->filePath);
                return is_string($content) ? $content : '';
            }
            return '';
        }
        return (string)$this->body;
    }

    /**
     * Emit this response directly over native PHP SAPI (standalone PHP without a framework).
     *
     * @return void
     */
    public function sendSapi()
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if ($this->type === self::TYPE_STREAM && $this->streamCallback !== null) {
            call_user_func($this->streamCallback);
            return;
        }
        if ($this->type === self::TYPE_FILE) {
            if ($this->filePath !== '' && is_file($this->filePath) && is_readable($this->filePath)) {
                if (!headers_sent()) {
                    header('Content-Length: ' . filesize($this->filePath));
                }
                readfile($this->filePath);
            }
            return;
        }
        echo $this->renderBody();
    }
}
