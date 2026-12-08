<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Response\ResponseEnvelope;

/**
 * Conditional transport for a complete, already-authorized option result.
 *
 * This never caches or resolves options itself: callers must first execute their
 * ordinary permission and data-scope checks. Partial and non-option responses
 * retain their existing transport, so a page of results is never mistaken for a
 * complete selector snapshot.
 */
class OptionVersionEnvelope
{
    const SNAPSHOT_REQUEST_KEY = '__fd_option_snapshot';
    const REQUEST_KEY = '__fd_option_version';
    const RESPONSE_KEY = '__fd_version';

    /**
     * @param array $result Complete result produced by the existing scoped resolver.
     * @param array $params Original request, including the optional client version.
     * @return array|null Envelope, or null when conditional transport is not applicable.
     */
    public static function make(array $result, array $params)
    {
        if (!array_key_exists(self::REQUEST_KEY, $params)
            || (isset($params['cursor']) && (string)$params['cursor'] !== '' && (string)$params['cursor'] !== '0')
            || !isset($result['items']) || !is_array($result['items'])
            || !array_key_exists('hasMore', $result) || $result['hasMore'] !== false
            || array_key_exists(self::RESPONSE_KEY, $result)) {
            return null;
        }
        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return null;
        }
        $version = md5($encoded);
        $previous = is_string($params[self::REQUEST_KEY]) ? $params[self::REQUEST_KEY] : '';
        if (strlen($previous) === 32 && hash_equals($version, $previous)) {
            return (new ResponseEnvelope(2, '未变化', [self::RESPONSE_KEY => $version]))->toArray();
        }
        $result[self::RESPONSE_KEY] = $version;
        return ResponseEnvelope::success($result)->toArray();
    }
}
