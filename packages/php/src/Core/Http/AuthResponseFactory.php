<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\AuthRejectedException;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;

/** Build consistent no-store authentication API responses without provider or session side effects. */
final class AuthResponseFactory
{
    /**
     * @param array $status
     * @param bool $requireAuthentication Whether this is a session exchange rather than capabilities.
     * @return ResponseSpec
     */
    public static function apiSuccess(array $status, $requireAuthentication = false)
    {
        if ($requireAuthentication && empty($status['authenticated'])) {
            return self::apiFailure('AUTH_REJECTED', '登录校验失败', 401);
        }
        return ResponseSpec::json(ResponseEnvelope::success($status)->toArray(), 200, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param string $code
     * @param string $message
     * @param int $status
     * @return ResponseSpec
     */
    public static function apiFailure($code, $message, $status)
    {
        return ResponseSpec::json(ResponseEnvelope::failure($code, $message)->toArray(), $status, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param \Throwable $exception
     * @return ResponseSpec
     */
    public static function apiException(\Throwable $exception)
    {
        if ($exception instanceof DeckCoreApiException) {
            $status = $exception->httpStatus();
            $status = in_array($status, [401, 403, 422], true) ? $status : 503;
            return ResponseSpec::json(ResponseEnvelope::failure(
                $exception->errorCode(),
                $exception->getMessage(),
                $exception->details(),
                $exception->retryable()
            )->toArray(), $status, ['Cache-Control' => 'no-store']);
        }
        if ($exception instanceof AuthRejectedException) {
            return self::apiFailure('AUTH_REJECTED', '登录校验失败', 401);
        }
        if ($exception instanceof \InvalidArgumentException) {
            return self::apiFailure('VALIDATION_FAILED', '登录参数无效', 422);
        }
        return self::apiFailure('AUTH_PROVIDER_UNAVAILABLE', '登录服务暂不可用', 503);
    }

    /**
     * Preserve retryability for a failed identity-provider status probe.
     *
     * @return ResponseSpec
     */
    public static function providerUnavailable()
    {
        return ResponseSpec::json(
            ResponseEnvelope::failure('AUTH_PROVIDER_UNAVAILABLE', '登录服务暂不可用', [], true)->toArray(),
            503,
            ['Cache-Control' => 'no-store']
        );
    }

    /**
     * @param string $url
     * @return string
     */
    public static function safeReturnUrl($url)
    {
        $parts = parse_url((string) $url);
        $path = isset($parts['path']) ? (string) $parts['path'] : '/flowdesk';
        if ($path !== '/flowdesk' && strpos($path, '/flowdesk/') !== 0) {
            return '/flowdesk';
        }
        return $path . (!empty($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * @param string $url
     * @return string
     */
    public static function safeCredentialReturn($url)
    {
        $parts = parse_url((string) $url);
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        if ($path !== '/flowdesk/auth/complete') {
            return '/flowdesk';
        }
        return $path . (!empty($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Expose identity data while retaining the existing content envelope for older clients.
     *
     * @param ResponseSpec $response
     * @return ResponseSpec
     */
    public static function identity(ResponseSpec $response)
    {
        $body = $response->body();
        $body['data'] = $body['content'] ?? ($body['data'] ?? []);
        return ResponseSpec::json($body, $response->status(), $response->headers());
    }

    /**
     * Build a callback URL from an already validated public origin and a local handler path.
     *
     * @param string $path
     * @param string $origin
     * @return string
     */
    public static function absoluteUrl($path, $origin)
    {
        return $origin . '/' . ltrim((string) $path, '/');
    }
}
