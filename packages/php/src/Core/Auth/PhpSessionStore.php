<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Native PHP $_SESSION implementation of SessionStoreInterface.
 *
 * Avoids starting a brand-new session on unauthenticated read-only get() calls
 * when no session cookie is present, preventing Set-Cookie races on concurrent
 * login popups. Supports throttled sliding renewal so active users under
 * `read_and_close` snapshots never lose their session mid-work.
 */
class PhpSessionStore implements SessionStoreInterface
{
    /** Default session lifetime (24 hours). */
    const DEFAULT_LIFETIME = 86400;

    /** Minimum interval (seconds) between sliding session file/cookie touches. */
    const TOUCH_INTERVAL = 600;

    /** Internal session key tracking the last sliding renewal timestamp. */
    const TOUCH_KEY = '__dc_session_touched_at';

    /** @var bool */
    private $readSnapshotLoaded = false;

    /**
     * Configure PHP session lifetime, dedicated save path, and secure cookie parameters.
     *
     * Using an app-local `$savePath` (e.g. `storage/sessions`) prevents OS timers such as
     * Ubuntu's `phpsessionclean.timer` (default 24 min) from prematurely purging sessions.
     *
     * @param string $sessionName Custom cookie name (e.g. `DC_UA_SESSID`).
     * @param int $lifetimeSeconds Session and cookie lifetime in seconds (default 86400 = 24h).
     * @param string $savePath Optional dedicated directory for session files.
     * @return void
     */
    public static function configure($sessionName = '', $lifetimeSeconds = self::DEFAULT_LIFETIME, $savePath = '')
    {
        if (session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return;
        }
        $lifetime = max(60, (int)$lifetimeSeconds);
        if ((string)$sessionName !== '') {
            session_name((string)$sessionName);
        }
        @ini_set('session.gc_maxlifetime', (string)$lifetime);
        @ini_set('session.cookie_lifetime', (string)$lifetime);

        $savePath = trim((string)$savePath);
        if ($savePath !== '') {
            if (!is_dir($savePath)) {
                @mkdir($savePath, 0700, true);
            }
            if (is_dir($savePath) && is_writable($savePath)) {
                session_save_path($savePath);
                // Re-enable PHP probabilistic GC since OS cleaners do not watch custom paths.
                @ini_set('session.gc_probability', '1');
                @ini_set('session.gc_divisor', '100');
            }
        }

        $isHttps = self::isHttpsRequest();
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path' => '/',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            session_set_cookie_params($lifetime, '/; samesite=Lax', '', $isHttps, true);
        }
    }

    public function get($key, $default = null)
    {
        $key = (string)$key;
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (!$this->hasIncomingSessionCookie()) {
                return $default;
            }
            if (!$this->readSnapshotLoaded) {
                // Read and release the PHP session lock immediately so concurrent API requests
                // under PHP-FPM never serialize behind a long-running query.
                $this->startReadOnlySnapshot();
            }
        }
        return isset($_SESSION) && array_key_exists($key, $_SESSION) ? $_SESSION[$key] : $default;
    }

    public function set($key, $value)
    {
        $this->ensureStarted();
        $_SESSION[(string)$key] = $value;
        $_SESSION[self::TOUCH_KEY] = time();
    }

    public function remove($key)
    {
        $key = (string)$key;
        if (session_status() !== PHP_SESSION_ACTIVE && !$this->hasIncomingSessionCookie()) {
            return;
        }
        $this->ensureStarted();
        unset($_SESSION[$key]);
    }

    public function regenerateId()
    {
        if (headers_sent()) {
            throw new \RuntimeException('Cannot rotate authentication session ID after headers have been sent.');
        }
        $this->ensureStarted();
        if (session_status() !== PHP_SESSION_ACTIVE || !@session_regenerate_id(true)) {
            throw new \RuntimeException('Failed to rotate authentication session ID.');
        }
        $_SESSION[self::TOUCH_KEY] = time();
    }

    private function hasIncomingSessionCookie()
    {
        $name = session_name();
        return $name !== '' && isset($_COOKIE[$name]) && trim((string)$_COOKIE[$name]) !== '';
    }

    private function startReadOnlySnapshot()
    {
        $this->readSnapshotLoaded = true;
        if (headers_sent()) {
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }
            return;
        }
        @session_start(['read_and_close' => true]);
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
            return;
        }
        $this->maybeSlideExpiry();
    }

    /**
     * Periodically refresh session file mtime and cookie Max-Age for active sessions
     * without holding session locks on ordinary read requests.
     */
    private function maybeSlideExpiry()
    {
        if (empty($_SESSION) || headers_sent()) {
            return;
        }
        $now = time();
        $lastTouch = isset($_SESSION[self::TOUCH_KEY]) ? (int)$_SESSION[self::TOUCH_KEY] : 0;
        if ($lastTouch > 0 && ($now - $lastTouch) < self::TOUCH_INTERVAL) {
            return;
        }
        if (@session_start()) {
            $_SESSION[self::TOUCH_KEY] = $now;
            $sid = session_id();
            $name = session_name();
            $params = session_get_cookie_params();
            $lifetime = isset($params['lifetime']) ? (int)$params['lifetime'] : 0;
            @session_write_close();
            if ($sid !== '' && $name !== '' && $lifetime > 0 && !headers_sent()) {
                $expires = $now + $lifetime;
                $path = isset($params['path']) && $params['path'] !== '' ? (string)$params['path'] : '/';
                $domain = isset($params['domain']) ? (string)$params['domain'] : '';
                $secure = !empty($params['secure']);
                $httpOnly = isset($params['httponly']) ? (bool)$params['httponly'] : true;
                if (PHP_VERSION_ID >= 70300) {
                    @setcookie($name, $sid, [
                        'expires' => $expires,
                        'path' => $path,
                        'domain' => $domain,
                        'secure' => $secure,
                        'httponly' => $httpOnly,
                        'samesite' => isset($params['samesite']) && $params['samesite'] !== '' ? (string)$params['samesite'] : 'Lax',
                    ]);
                } else {
                    @setcookie($name, $sid, $expires, $path, $domain, $secure, $httpOnly);
                }
            }
        }
    }

    private function ensureStarted()
    {
        $this->readSnapshotLoaded = false;
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }
            return;
        }
        @session_start();
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
    }

    private static function isHttpsRequest()
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}
