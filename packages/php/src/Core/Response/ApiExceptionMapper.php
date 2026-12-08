<?php

namespace Plinth\DeckCore\Core\Response;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Report\ReportExportLimitExceeded;
use Plinth\DeckCore\Core\Validation\ValidationException;

/**
 * Maps framework exceptions to one stable HTTP/error-envelope contract.
 */
class ApiExceptionMapper
{
    /** Converts server exceptions without leaking implementation details to the browser. */
    public static function map(\Throwable $exception, array $options = [])
    {
        if ($exception instanceof DeckCoreApiException) {
            return [
                'status' => $exception->httpStatus(),
                'body' => ResponseEnvelope::failure(
                    $exception->errorCode(),
                    $exception->getMessage(),
                    $exception->details(),
                    $exception->retryable(),
                    self::traceId($options)
                )->toArray(),
            ];
        }
        if ($exception instanceof ValidationException) {
            return [
                'status' => 422,
                'body' => ResponseEnvelope::failure(
                    'VALIDATION_FAILED',
                    $exception->getMessage(),
                    ['fields' => $exception->getErrors()],
                    false,
                    self::traceId($options)
                )->toArray(),
            ];
        }
        if ($exception instanceof ReportExportLimitExceeded) {
            $body = ResponseEnvelope::error($exception->getMessage(), [], self::traceId($options))->toArray();
            $body['content'] = ['limit' => $exception->limit()];
            return [
                'status' => 422,
                'body' => $body,
            ];
        }
        if ($exception instanceof \InvalidArgumentException) {
            return [
                'status' => 422,
                'body' => ResponseEnvelope::failure('VALIDATION_FAILED', $exception->getMessage(), [], false, self::traceId($options))->toArray(),
            ];
        }
        if (self::isTimeout($exception)) {
            return [
                'status' => 504,
                'body' => ResponseEnvelope::failure(
                    'QUERY_TIMEOUT',
                    isset($options['timeoutMessage']) ? (string)$options['timeoutMessage'] : '查询超时，请缩小筛选范围后重试',
                    [],
                    true,
                    self::traceId($options)
                )->toArray(),
            ];
        }
        return [
            'status' => 500,
            'body' => ResponseEnvelope::failure(
                isset($options['fallbackCode']) ? (string)$options['fallbackCode'] : 'REQUEST_FAILED',
                isset($options['fallbackMessage']) ? (string)$options['fallbackMessage'] : '请求处理失败，请稍后重试',
                [],
                true,
                self::traceId($options)
            )->toArray(),
        ];
    }

    private static function traceId(array $options)
    {
        return isset($options['traceId']) ? trim((string)$options['traceId']) : '';
    }

    private static function isTimeout(\Throwable $exception)
    {
        $message = strtolower($exception->getMessage());
        return strpos($message, 'query timeout') !== false
            || strpos($message, 'query_timeout') !== false
            || strpos($message, 'timed out') !== false
            || strpos($message, 'timeout') !== false;
    }
}
