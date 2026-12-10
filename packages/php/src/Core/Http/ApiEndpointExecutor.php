<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Response\ApiExceptionMapper;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * Framework-agnostic API endpoint executor returning ResponseSpec.
 *
 * Centralizes exception logging (excluding request payloads), stable error
 * envelope mapping via ApiExceptionMapper, trace IDs, and no-store cache
 * headers for Resource, Report, and custom DeckCore HTTP handlers.
 */
class ApiEndpointExecutor
{
    /** @var callable|null */
    private $exceptionLogger;

    public function __construct(?callable $exceptionLogger = null)
    {
        $this->exceptionLogger = $exceptionLogger;
    }

    /**
     * Execute one endpoint callback and return a ResponseSpec.
     *
     * @param callable $handler Returns array payload or ResponseSpec directly.
     * @param array $options Mapper options and optional logPrefix / traceId / requestUri.
     * @param callable|null $success Optional success ResponseSpec builder receiving array payload.
     * @return ResponseSpec
     */
    public function run(callable $handler, array $options = [], ?callable $success = null)
    {
        try {
            $result = call_user_func($handler);
            if ($result instanceof ResponseSpec) {
                return $result;
            }
            $data = is_array($result) ? $result : [];
            if ($success !== null) {
                $response = call_user_func($success, $data);
                if ($response instanceof ResponseSpec) {
                    return $response;
                }
                return is_array($response) ? self::noStoreJson($response) : self::successJson($data);
            }
            return self::successJson($data);
        } catch (\Throwable $exception) {
            return $this->error($exception, $options);
        }
    }

    /**
     * Map an exception into a no-store error ResponseSpec with X-Request-ID.
     *
     * @param \Throwable $exception
     * @param array $options
     * @return ResponseSpec
     */
    public function error(\Throwable $exception, array $options = [])
    {
        $logPrefix = isset($options['logPrefix']) ? trim((string)$options['logPrefix']) : 'DeckCore API';
        if ($logPrefix === '') {
            $logPrefix = 'DeckCore API';
        }
        $traceId = $this->traceId($options);
        $requestUri = isset($options['requestUri']) ? (string)$options['requestUri'] : '';
        $this->recordException($exception, $logPrefix, $traceId, $requestUri);

        $mappedOptions = $options;
        $mappedOptions['traceId'] = $traceId;
        unset($mappedOptions['logPrefix'], $mappedOptions['requestUri']);
        $mapped = ApiExceptionMapper::map($exception, $mappedOptions);

        return ResponseSpec::json($mapped['body'], $mapped['status'], [
            'Cache-Control' => 'no-store',
            'X-Request-ID' => $traceId,
        ]);
    }

    /**
     * Build a standard no-store DeckCore success JSON ResponseSpec.
     *
     * @param array $data
     * @return ResponseSpec
     */
    public static function successJson(array $data)
    {
        return self::noStoreJson(ResponseEnvelope::success($data)->toArray());
    }

    /**
     * Build a no-store JSON ResponseSpec from a pre-built envelope array.
     *
     * @param array $envelope
     * @param int $status
     * @return ResponseSpec
     */
    public static function noStoreJson(array $envelope, $status = 200)
    {
        return ResponseSpec::json($envelope, (int)$status, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function traceId(array $options)
    {
        if (isset($options['traceId']) && trim((string)$options['traceId']) !== '') {
            return trim((string)$options['traceId']);
        }
        try {
            return 'fd-' . bin2hex(random_bytes(12));
        } catch (\Exception $exception) {
            return 'fd-' . str_replace('.', '', uniqid('', true));
        }
    }

    private function recordException(\Throwable $exception, $prefix, $traceId, $requestUri)
    {
        $level = ($exception instanceof DeckCoreApiException && $exception->errorCode() === 'QUERY_CANCELLED')
            ? 'info'
            : 'error';
        if ($this->exceptionLogger !== null) {
            call_user_func($this->exceptionLogger, $exception, $prefix, $traceId, $level);
            return;
        }
        if ($requestUri === '' && isset($_SERVER['REQUEST_URI'])) {
            $requestUri = (string)$_SERVER['REQUEST_URI'];
        }
        $requestUri = $this->sanitizeRequestUri($requestUri);
        $marker = $traceId !== '' ? ' [' . $traceId . ']' : '';
        $message = '[' . $prefix . ']' . $marker . ' ' . $requestUri . ' | '
            . get_class($exception) . ': ' . $exception->getMessage()
            . ' @ ' . $exception->getFile() . ':' . $exception->getLine() . "\n"
            . $exception->getTraceAsString();
        if (HostRuntime::hasLogger()) {
            HostRuntime::log($message, $level);
            return;
        }
        error_log($message);
    }

    /**
     * Remove URL query and fragment payloads before exception logging.
     *
     * Tokens and signatures frequently appear in query parameters, so preserving individual
     * parameter names would still make it too easy to miss a sensitive alias. Logging only the
     * path is the safe default; raw control characters are also removed to prevent log forging.
     *
     * @param string $requestUri
     * @return string
     */
    private function sanitizeRequestUri($requestUri)
    {
        $requestUri = str_replace(["\r", "\n", "\0"], '', (string)$requestUri);
        $fragmentPosition = strpos($requestUri, '#');
        if ($fragmentPosition !== false) {
            $requestUri = substr($requestUri, 0, $fragmentPosition);
        }
        $queryPosition = strpos($requestUri, '?');
        if ($queryPosition !== false) {
            $requestUri = substr($requestUri, 0, $queryPosition);
        }
        return $requestUri;
    }
}
