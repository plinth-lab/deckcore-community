<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\SessionStoreInterface;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/** Package-level browser origin and optional session CSRF protection for management writes. */
final class WriteOriginGuard
{
    /** @var string */
    private const SESSION_KEY = 'flowdesk.csrf_token';

    /**
     * Reject conflicting browser evidence before considering stateless machine credentials.
     *
     * @param RequestContext $request
     * @param SessionStoreInterface|null $session
     * @param array $options trustedOrigins, requireCsrfToken, enforceFormCsrf, authenticatedMachine,
     *     allowMachineSignature (only for endpoints that verify signatures and reject failures themselves).
     * @return void
     * @throws DeckCoreApiException When origin or token validation fails.
     */
    public static function assertWriteAllowed(
        RequestContext $request,
        ?SessionStoreInterface $session = null,
        array $options = []
    ) {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        if (strtolower(trim($request->header('sec-fetch-site', ''))) === 'cross-site') {
            throw DeckCoreApiException::forbidden('Cross-site write request rejected.', 'CSRF_ORIGIN_MISMATCH');
        }
        $origin = trim($request->header('origin', ''));
        $referer = trim($request->header('referer', ''));
        $sameSource = false;
        if ($origin !== '') {
            $sameSource = self::assertSource($request, $origin, $options, false);
        } elseif ($referer !== '') {
            $sameSource = self::assertSource($request, $referer, $options, true);
        }
        $tokens = self::providedTokens($request);
        $validToken = $session !== null && self::validateToken($request, $session);
        // Supplying a bad token must never be hidden by a Bearer or federation header.
        if ($tokens && !$validToken) {
            throw DeckCoreApiException::forbidden('Invalid or missing CSRF token.', 'CSRF_TOKEN_INVALID');
        }
        // Only trusted server code may assert authentication or opt a signature-verifying endpoint in.
        // Browser origin checks above still apply; caller-supplied credential headers grant no exemption.
        if (($options['authenticatedMachine'] ?? false) === true
            || ($options['allowMachineSignature'] ?? false) === true
        ) {
            return;
        }
        if (($options['requireCsrfToken'] ?? false) === true && !$validToken) {
            throw DeckCoreApiException::forbidden('Invalid or missing CSRF token.', 'CSRF_TOKEN_INVALID');
        }
        $contentType = strtolower(trim(explode(';', $request->header('content-type', ''))[0]));
        $simpleForm = in_array($contentType, [
            'application/x-www-form-urlencoded', 'multipart/form-data', 'text/plain',
        ], true);
        if ($simpleForm && (PHP_SAPI !== 'cli' || !empty($options['enforceFormCsrf']))
            && !$sameSource && !$validToken
            && strcasecmp(trim($request->header('x-requested-with', '')), 'XMLHttpRequest') !== 0
        ) {
            throw DeckCoreApiException::forbidden('Invalid or missing CSRF token.', 'CSRF_TOKEN_INVALID');
        }
    }

    /**
     * Issue a stable, cryptographically random token for the current session.
     *
     * @param SessionStoreInterface $session
     * @return string
     * @throws \Throwable When randomness or session persistence fails.
     */
    public static function issueToken(SessionStoreInterface $session)
    {
        $token = $session->get(self::SESSION_KEY);
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            $token = bin2hex(random_bytes(32));
            $session->set(self::SESSION_KEY, $token);
        }
        return $token;
    }

    /**
     * Validate every supplied token channel; conflicting headers/body fail closed.
     *
     * @param RequestContext $request
     * @param SessionStoreInterface $session
     * @return bool
     */
    public static function validateToken(RequestContext $request, SessionStoreInterface $session)
    {
        $expected = $session->get(self::SESSION_KEY);
        $tokens = self::providedTokens($request);
        if (!is_string($expected) || $expected === '' || !$tokens) {
            return false;
        }
        foreach ($tokens as $token) {
            if (!is_string($token) || !hash_equals($expected, $token)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param RequestContext $request
     * @return array
     */
    private static function providedTokens(RequestContext $request)
    {
        $tokens = [];
        foreach (array_unique(['x-deckcore-csrf-token', 'x-csrf-token', 'x-flowdesk-csrf-token']) as $header) {
            if ($request->header($header) !== null) {
                $tokens[] = $request->header($header);
            }
        }
        $body = array_merge($request->post(), $request->json());
        if (array_key_exists('_csrf', $body)) {
            $tokens[] = $body['_csrf'];
        }
        return $tokens;
    }

    /**
     * Compare normalized authorities, including IPv6 and explicit/default ports.
     *
     * @param RequestContext $request
     * @param string $source
     * @param array $options
     * @param bool $referer
     * @return bool
     * @throws DeckCoreApiException When browser source evidence conflicts or is malformed.
     */
    private static function assertSource(RequestContext $request, $source, array $options, $referer)
    {
        $parts = parse_url($source);
        $valid = is_array($parts) && isset($parts['host'], $parts['scheme'])
            && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']);
        $host = $request->header('host', $_SERVER['HTTP_HOST'] ?? '');
        $scheme = self::targetScheme($request, $options);
        $target = parse_url(($scheme !== '' ? $scheme : 'http') . '://' . $host);
        $same = $valid && is_array($target) && isset($target['host'])
            && ($scheme === '' || strtolower($parts['scheme']) === $scheme)
            && strtolower($parts['host']) === strtolower($target['host'])
            && ($parts['port'] ?? self::defaultPort($parts['scheme']))
                === ($target['port'] ?? self::defaultPort($scheme !== '' ? $scheme : $parts['scheme']));
        $trusted = false;
        foreach (($options['trustedOrigins'] ?? []) as $allowed) {
            $entry = is_string($allowed) ? parse_url($allowed) : false;
            if ($valid && is_array($entry) && isset($entry['scheme'], $entry['host'])
                && strtolower($entry['scheme']) === strtolower($parts['scheme'])
                && strtolower($entry['host']) === strtolower($parts['host'])
                && ($entry['port'] ?? self::defaultPort($entry['scheme']))
                    === ($parts['port'] ?? self::defaultPort($parts['scheme']))
            ) {
                $trusted = true;
            }
        }
        if (!$valid || (!$same && !$trusted)) {
            $message = $referer ? 'Cross-origin referer rejected.' : 'Cross-origin write request rejected.';
            throw DeckCoreApiException::forbidden($message, 'CSRF_ORIGIN_MISMATCH');
        }
        return $same || $trusted;
    }

    /**
     * Resolve effective protocol, honoring reverse-proxy X-Forwarded-Proto when enabled (default true for TLS-terminated proxies).
     *
     * @param RequestContext $request
     * @param array $options
     * @return string Empty for synthetic requests without server protocol metadata.
     */
    private static function targetScheme(RequestContext $request, array $options = [])
    {
        $server = $request->server();
        if (!$server) {
            $server = $_SERVER;
        }
        $trustProxy = !array_key_exists('trustProxyProto', $options) || (bool) $options['trustProxyProto'];
        if ($trustProxy) {
            $xfp = strtolower(trim((string) $request->header('x-forwarded-proto', $server['HTTP_X_FORWARDED_PROTO'] ?? '')));
            if ($xfp !== '') {
                $first = trim(explode(',', $xfp)[0]);
                if ($first === 'https' || $first === 'http') {
                    return $first;
                }
            }
        }
        if (isset($server['HTTPS'])) {
            $https = strtolower((string) $server['HTTPS']);
            return $https !== '' && $https !== 'off' && $https !== '0' ? 'https' : 'http';
        }
        if (isset($server['REQUEST_SCHEME']) && in_array($server['REQUEST_SCHEME'], ['http', 'https'], true)) {
            return $server['REQUEST_SCHEME'];
        }
        if (isset($server['SERVER_PORT'])) {
            return (int) $server['SERVER_PORT'] === 443 ? 'https' : 'http';
        }
        return '';
    }

    /**
     * @param string $scheme
     * @return int
     */
    private static function defaultPort($scheme)
    {
        return strtolower($scheme) === 'https' ? 443 : 80;
    }
}
