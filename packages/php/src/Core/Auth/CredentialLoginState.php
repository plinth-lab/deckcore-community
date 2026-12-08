<?php

namespace Plinth\DeckCore\Core\Auth;

/** Immutable result of a credential-login attempt, including the normalized current subject. */
class CredentialLoginState
{
    const SESSION_KEY = '__flowdesk_credential_login';
    const TTL = 600;

    /** Issue a one-time CSRF token for the built-in credential form. */
    public static function issue(array &$session, $now = null, $token = null)
    {
        $now = $now === null ? time() : (int)$now;
        $token = $token === null ? bin2hex(random_bytes(16)) : (string)$token;
        $session[self::SESSION_KEY] = [
            'hash' => hash('sha256', $token),
            'expiresAt' => $now + self::TTL,
        ];
        return $token;
    }

    /** Consume the credential token once and reject expiry or replay. */
    public static function consume(array &$session, $token, $now = null)
    {
        $now = $now === null ? time() : (int)$now;
        $state = isset($session[self::SESSION_KEY]) && is_array($session[self::SESSION_KEY])
            ? $session[self::SESSION_KEY]
            : [];
        if (empty($state['hash']) || empty($state['expiresAt']) || (int)$state['expiresAt'] < $now) {
            unset($session[self::SESSION_KEY]);
            return false;
        }
        $token = (string)$token;
        if ($token === '' || !hash_equals((string)$state['hash'], hash('sha256', $token))) {
            return false;
        }
        unset($session[self::SESSION_KEY]);
        return true;
    }
}
