<?php

namespace Plinth\DeckCore\Core\Auth;

/** Request-local enrichment for the configured authentication adapter status. */
class AuthContext
{
    /** Add opaque cache/session revisions without exposing the raw account to the browser cache. */
    public static function enrich(array $status, $sessionToken = null)
    {
        if (empty($status['authenticated'])) {
            $status['subjectCacheKey'] = '';
            $status['sessionRevision'] = '';
            return $status;
        }

        $provider = isset($status['provider']) ? (string)$status['provider'] : 'unknown';
        $user = isset($status['user']) && is_array($status['user']) ? $status['user'] : [];
        $identity = self::identity($user);
        if ($identity === '') {
            $status['subjectCacheKey'] = '';
            $status['sessionRevision'] = '';
            return $status;
        }
        $subjectCacheKey = hash('sha256', 'flowdesk-subject|' . $provider . '|' . $identity);
        if ($sessionToken === null) {
            $sessionToken = session_status() === PHP_SESSION_ACTIVE ? session_id() : '';
        }

        $status['subjectCacheKey'] = $subjectCacheKey;
        $status['sessionRevision'] = hash(
            'sha256',
            'flowdesk-session|' . $subjectCacheKey . '|' . (string)$sessionToken
        );
        return $status;
    }

    private static function identity(array $user)
    {
        foreach (['id', 'user_id', 'username', 'user_name'] as $key) {
            if (isset($user[$key]) && $user[$key] !== '') {
                return (string)$user[$key];
            }
        }
        return '';
    }
}
