<?php

namespace Plinth\DeckCore\Core\Auth;

/** Validates public return origins so login callbacks cannot redirect to untrusted hosts. */
class TrustedPublicOrigin
{
    public static function resolve($configuredOrigin, array $server)
    {
        $configured = self::normalizeOrigin((string)$configuredOrigin);
        if ($configured !== '') {
            return $configured;
        }

        $https = !empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off';
        $scheme = $https ? 'https' : 'http';
        $host = isset($server['SERVER_NAME']) ? trim((string)$server['SERVER_NAME']) : '';
        if (!self::validHost($host)) {
            $host = 'localhost';
        }
        if (strpos($host, ':') !== false && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }
        $port = isset($server['SERVER_PORT']) ? (int)$server['SERVER_PORT'] : 0;
        $portPart = $port > 0 && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))
            ? ':' . $port
            : '';
        return $scheme . '://' . $host . $portPart;
    }

    private static function normalizeOrigin($origin)
    {
        $origin = rtrim(trim((string)$origin), '/');
        if ($origin === '') {
            return '';
        }
        $parts = parse_url($origin);
        if (!is_array($parts)
            || empty($parts['scheme'])
            || !in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)
            || empty($parts['host'])
            || !self::validHost((string)$parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (!empty($parts['path']) && $parts['path'] !== '/')
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('DeckCore auth.publicOrigin 配置无效');
        }
        return strtolower((string)$parts['scheme']) . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }

    private static function validHost($host)
    {
        $host = trim((string)$host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }
        return preg_match('/^(?=.{1,253}$)([A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $host) === 1;
    }
}
