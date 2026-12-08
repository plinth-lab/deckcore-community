<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Production-ready standalone username/password authentication adapter.
 *
 * Uses UserRepositoryInterface (bcrypt/argon2 password_verify + automatic rehash),
 * live account status revalidation on status(), session fixation protection, and
 * pluggable route authorization (ready for Core\Access\AccessDecisionService).
 */
class LocalAccountAuthAdapter implements
    AuthAdapterInterface,
    CredentialAuthAdapterInterface,
    LogoutAuthAdapterInterface
{
    const SESSION_KEY = '_flowdesk_local_auth_user_id';
    const PROVIDER = 'local_account';

    /** @var UserRepositoryInterface */
    private $users;
    /** @var SessionStoreInterface */
    private $session;
    /** @var callable|null */
    private $authorizer;
    /** @var string */
    private $credentialsPath;
    /** @var string */
    private $logoutRedirectUrl;
    /** @var string|int */
    private $passwordAlgo;
    /** @var array */
    private $passwordOptions;
    /** @var string|null */
    private $dummyHash = null;

    /**
     * @param UserRepositoryInterface $users
     * @param SessionStoreInterface|null $session Defaults to PhpSessionStore.
     * @param callable|null $authorizer Optional fn(array $user, string $path, string $method): bool
     * @param array $options Optional keys: credentialsPath, logoutRedirectUrl, passwordAlgo, passwordOptions
     * @return void
     */
    public function __construct(
        UserRepositoryInterface $users,
        ?SessionStoreInterface $session = null,
        ?callable $authorizer = null,
        array $options = []
    ) {
        $this->users = $users;
        $this->session = $session !== null ? $session : new PhpSessionStore();
        $this->authorizer = $authorizer;
        $this->credentialsPath = isset($options['credentialsPath']) && trim((string) $options['credentialsPath']) !== ''
            ? (string) $options['credentialsPath']
            : '/flowdesk/auth/credentials';
        $logoutRedirect = isset($options['logoutRedirectUrl']) ? trim((string) $options['logoutRedirectUrl']) : '';
        $this->logoutRedirectUrl = $logoutRedirect !== ''
            ? (string) $options['logoutRedirectUrl']
            : '/flowdesk/auth/login?mode=page&return=%2Fflowdesk';
        $this->passwordAlgo = array_key_exists('passwordAlgo', $options) ? $options['passwordAlgo'] : PASSWORD_DEFAULT;
        $this->passwordOptions = isset($options['passwordOptions']) && is_array($options['passwordOptions'])
            ? $options['passwordOptions']
            : [];
    }

    /**
     * @return array
     */
    public function status()
    {
        $session = $this->session->get(self::SESSION_KEY);
        $userId = is_array($session) && isset($session['userId']) ? $session['userId'] : null;
        if ($userId === null || $userId === '') {
            if ($session !== null) {
                $this->session->remove(self::SESSION_KEY);
            }
            return ['authenticated' => false, 'provider' => self::PROVIDER];
        }
        $user = $this->users->findById($userId);
        // Recheck the stored hash on every request so resets revoke every previously issued session.
        $fingerprint = $user !== null && isset($user['password_hash'])
            ? hash('sha256', (string) $user['password_hash']) : '';
        if ($user === null || (int) (isset($user['status']) ? $user['status'] : 0) !== 1
            || !isset($session['cred_fp']) || !is_string($session['cred_fp'])
            || !hash_equals($session['cred_fp'], $fingerprint)
            || (int) ($session['session_revision'] ?? 0) !== (int) ($user['meta']['session_revision'] ?? 0)
            || (!empty($user['meta']['temporary_password_expires_at'])
                && $user['meta']['temporary_password_expires_at'] < time())
        ) {
            $this->session->remove(self::SESSION_KEY);
            return ['authenticated' => false, 'provider' => self::PROVIDER];
        }
        return [
            'authenticated' => true,
            'provider' => self::PROVIDER,
            'user' => $this->publicUser($user),
            'logoutUrl' => '/flowdesk/auth/logout',
        ];
    }

    /**
     * @param string $returnUrl
     * @return array
     */
    public function challenge($returnUrl)
    {
        $query = http_build_query([
            'return' => '/flowdesk/auth/complete',
        ]);
        $parsed = parse_url((string) $returnUrl);
        if (is_array($parsed) && !empty($parsed['query'])) {
            parse_str((string) $parsed['query'], $params);
            if (isset($params['state']) && trim((string) $params['state']) !== '') {
                $query = http_build_query([
                    'return' => '/flowdesk/auth/complete?state=' . rawurlencode((string) $params['state']),
                ]);
            }
        }
        return [
            'provider' => self::PROVIDER,
            'loginUrl' => $this->credentialsPath . '?' . $query,
        ];
    }

    /**
     * @param array $callback
     * @return array
     */
    public function complete(array $callback)
    {
        return $this->status();
    }

    /**
     * @param array $credentials
     * @return array
     */
    public function authenticate(array $credentials)
    {
        $username = trim(isset($credentials['username']) ? (string) $credentials['username'] : '');
        $password = isset($credentials['password']) ? (string) $credentials['password'] : '';
        if ($username === '' || $password === '') {
            return ['authenticated' => false, 'provider' => self::PROVIDER];
        }

        $user = $this->users->findByUsername($username);
        $hash = ($user !== null && isset($user['password_hash'])) ? (string) $user['password_hash'] : '';
        $isActive = ($user !== null && (int) (isset($user['status']) ? $user['status'] : 0) === 1);

        // Always execute password_verify against a dummy hash on missing/disabled/SSO-only
        // accounts so response timing does not enumerate usernames or account states.
        if (!$isActive || $hash === '') {
            password_verify($password, $this->dummyHash());
            return ['authenticated' => false, 'provider' => self::PROVIDER];
        }

        if (!password_verify($password, $hash)) {
            return ['authenticated' => false, 'provider' => self::PROVIDER];
        }

        if (!empty($user['meta']['temporary_password_expires_at'])) {
            if ((int) $user['meta']['temporary_password_expires_at'] < time()) {
                return ['authenticated' => false, 'provider' => self::PROVIDER];
            }
            // Consume temporary passwords with a hash CAS; simultaneous logins cannot both win.
            try {
                $this->users->changePassword($user['id'], $password, 'Used9' . bin2hex(random_bytes(32)));
            } catch (\Throwable $e) {
                return ['authenticated' => false, 'provider' => self::PROVIDER];
            }
            $user = $this->users->findById($user['id']);
            $hash = $user['password_hash'];
        } elseif ($this->shouldRehash($hash)) {
            $newHash = password_hash($password, $this->passwordAlgo, $this->passwordOptions);
            if (is_string($newHash) && $newHash !== '') {
                $this->users->updatePasswordHash($user['id'], $newHash);
                $user['password_hash'] = $newHash;
            }
        }

        $this->users->touchLastLogin($user['id'], date('Y-m-d H:i:s'));
        $this->session->regenerateId();
        $this->session->set(self::SESSION_KEY, [
            'userId' => $user['id'],
            'cred_fp' => hash('sha256', (string) $user['password_hash']),
            'session_revision' => (int) ($user['meta']['session_revision'] ?? 0),
        ]);

        return [
            'authenticated' => true,
            'provider' => self::PROVIDER,
            'user' => $this->publicUser($user),
            'logoutUrl' => '/flowdesk/auth/logout',
        ];
    }

    /**
     * @return array
     */
    public function logout()
    {
        $this->session->remove(self::SESSION_KEY);
        return [
            'authenticated' => false,
            'provider' => self::PROVIDER,
            'redirectUrl' => $this->logoutRedirectUrl,
        ];
    }

    /**
     * @param string $path
     * @param string $method
     * @return bool
     */
    public function authorize($path, $method = 'GET')
    {
        $status = $this->status();
        if (empty($status['authenticated']) || !isset($status['user']) || !is_array($status['user'])) {
            return false;
        }
        if ($this->authorizer !== null) {
            return call_user_func($this->authorizer, $status['user'], (string) $path, strtoupper(
                (string) $method)) === true;
        }
        return true;
    }

    /**
     * @param array $user
     * @return array
     */
    private function publicUser(array $user)
    {
        unset($user['password_hash']);
        return $user;
    }

    /**
     * Never silently downgrade an Argon2 credential to bcrypt (which truncates >72 bytes).
     * @param string $hash
     * @return bool
     */
    private function shouldRehash($hash)
    {
        $isExistingArgon = strpos((string) $hash, '$argon2') === 0;
        $targetIsBcrypt = ($this->passwordAlgo === PASSWORD_BCRYPT)
            || ($this->passwordAlgo === PASSWORD_DEFAULT && PASSWORD_DEFAULT === PASSWORD_BCRYPT);
        if ($isExistingArgon && $targetIsBcrypt) {
            return false;
        }
        return password_needs_rehash($hash, $this->passwordAlgo, $this->passwordOptions);
    }

    /**
     * @return string
     */
    private function dummyHash()
    {
        if ($this->dummyHash === null) {
            $computed = password_hash('__flowdesk_dummy_timing_pad__', $this->passwordAlgo, $this->passwordOptions);
            $this->dummyHash = is_string($computed) && $computed !== '' ? $computed
                : '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234';
        }
        return $this->dummyHash;
    }
}
