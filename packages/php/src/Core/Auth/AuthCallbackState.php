<?php

namespace Plinth\DeckCore\Core\Auth;

/** Creates and verifies short-lived callback state so login return URLs cannot be forged. */
class AuthCallbackState
{
    const SESSION_KEY = '__flowdesk_auth_return';
    const TTL = 600;
    const MAX_PENDING = 5;

    /** Store a hashed, expiring login state and return the opaque browser token. */
    public static function issue(array &$session, $mode, $returnUrl, $now = null, $state = null)
    {
        $now = $now === null ? time() : (int)$now;
        $state = $state === null ? bin2hex(random_bytes(32)) : (string)$state;
        if (!self::validState($state)) {
            throw new \InvalidArgumentException('无效的登录状态标识');
        }

        $entries = self::activeEntries($session, $now);
        $entries[hash('sha256', $state)] = [
            'mode' => (string)$mode === 'page' ? 'page' : 'popup',
            'returnUrl' => (string)$returnUrl,
            'createdAt' => $now,
        ];
        if (count($entries) > self::MAX_PENDING) {
            $entries = array_slice($entries, -self::MAX_PENDING, null, true);
        }
        $session[self::SESSION_KEY] = $entries;
        return $state;
    }

    /** Consume a state once; missing, expired or replayed values return null. */
    public static function consume(array &$session, $state, $now = null)
    {
        $now = $now === null ? time() : (int)$now;
        $entries = self::activeEntries($session, $now);
        $candidate = hash('sha256', (string)$state);
        $matchedKey = null;
        foreach ($entries as $key => $entry) {
            if (hash_equals((string)$key, $candidate)) {
                $matchedKey = $key;
            }
        }

        if ($matchedKey === null) {
            self::storeEntries($session, $entries);
            return null;
        }

        $entry = $entries[$matchedKey];
        unset($entries[$matchedKey]);
        self::storeEntries($session, $entries);
        return $entry;
    }

    private static function activeEntries(array $session, $now)
    {
        $stored = isset($session[self::SESSION_KEY]) && is_array($session[self::SESSION_KEY])
            ? $session[self::SESSION_KEY]
            : [];
        $entries = [];
        foreach ($stored as $key => $entry) {
            if (!is_array($entry) || empty($entry['createdAt'])) {
                continue;
            }
            $createdAt = (int)$entry['createdAt'];
            if ($createdAt > $now + 60 || $now - $createdAt > self::TTL) {
                continue;
            }
            $entries[(string)$key] = $entry;
        }
        return $entries;
    }

    private static function storeEntries(array &$session, array $entries)
    {
        if ($entries) {
            $session[self::SESSION_KEY] = $entries;
        } else {
            unset($session[self::SESSION_KEY]);
        }
    }

    private static function validState($state)
    {
        return preg_match('/^[A-Za-z0-9_-]{24,128}$/', (string)$state) === 1;
    }
}
