<?php

namespace Plinth\DeckCore\Core\Auth;

use Plinth\DeckCore\Core\Federation\FederationSpokeClient;

/**
 * Coordinates provider sessions and node-bound federation sessions without host dependencies.
 * Federation authorization is an explicit host capability and always fails closed by default.
 */
class CompositeAuthAdapter implements AuthAdapterInterface, CredentialAuthAdapterInterface, LogoutAuthAdapterInterface
{
    public const SESSION_PROVIDER_KEY = '_flowdesk_composite_auth_provider';
    public const SESSION_FEDERATION_KEY = '_flowdesk_federation_auth_user';

    /** @var array<string,AuthAdapterInterface> */
    private $providers = [];

    /** @var SessionStoreInterface */
    private $session;

    /** @var string */
    private $defaultProvider = '';

    /** @var UserRepositoryInterface|null */
    private $users;

    /** @var callable|null Receives (user, path, method, scope, nodeKey); must return exactly true. */
    private $federationAuthorizer;

    /**
     * @param array<string,AuthAdapterInterface> $providers Named authentication providers.
     * @param SessionStoreInterface|null $session Shared session storage.
     * @param string $defaultProvider Preferred provider; falls back to the first registration.
     * @param UserRepositoryInterface|null $users Optional directory for federation revocation checks.
     * @param callable|null $federationAuthorizer Receives (user, path, method, scope, nodeKey).
     * @return void
     * @throws \InvalidArgumentException When a provider name or adapter is invalid.
     */
    public function __construct(
        array $providers = [],
        ?SessionStoreInterface $session = null,
        $defaultProvider = '',
        ?UserRepositoryInterface $users = null,
        ?callable $federationAuthorizer = null
    ) {
        $this->session = $session !== null ? $session : new PhpSessionStore();
        $this->users = $users;
        $this->federationAuthorizer = $federationAuthorizer;
        foreach ($providers as $name => $adapter) {
            if (!$adapter instanceof AuthAdapterInterface) {
                throw new \InvalidArgumentException('Providers must implement AuthAdapterInterface');
            }
            $this->registerProvider($name, $adapter);
        }
        if ($this->hasProvider($defaultProvider)) {
            $this->defaultProvider = $defaultProvider;
        }
    }

    /**
     * @param string $name Non-empty provider name; federation is reserved.
     * @param AuthAdapterInterface $adapter Authentication implementation.
     * @return $this
     * @throws \InvalidArgumentException When the name is invalid or reserved.
     */
    public function registerProvider($name, AuthAdapterInterface $adapter)
    {
        if (!is_string($name) || trim($name) !== $name || $name === '' || $name === 'federation') {
            throw new \InvalidArgumentException('Invalid or reserved authentication provider name');
        }
        $this->providers[$name] = $adapter;
        if ($this->defaultProvider === '') {
            $this->defaultProvider = $name;
        }
        return $this;
    }

    /**
     * @param string $name Provider name.
     * @return AuthAdapterInterface|null Registered provider, if any.
     */
    public function provider($name)
    {
        return is_string($name) && isset($this->providers[$name]) ? $this->providers[$name] : null;
    }

    /**
     * @param string $name Provider name.
     * @return bool Whether the name is registered.
     */
    public function hasProvider($name)
    {
        return $this->provider($name) !== null;
    }

    /** @return string[] Registered names in insertion order. */
    public function availableProviders()
    {
        return array_keys($this->providers);
    }

    /** @return SessionStoreInterface Shared session storage. */
    public function sessionStore()
    {
        return $this->session;
    }

    /**
     * @return array Current normalized authentication status.
     * @throws \Throwable When an underlying provider or repository fails.
     */
    public function status()
    {
        $active = $this->session->get(self::SESSION_PROVIDER_KEY);
        if ($active === 'federation') {
            // Revocation must not silently switch identity to an older provider session.
            return $this->federationStatus();
        }
        $names = $this->availableProviders();
        if ($this->hasProvider($active)) {
            array_unshift($names, $this->defaultProvider);
            array_unshift($names, $active);
        } elseif ($this->defaultProvider !== '') {
            array_unshift($names, $this->defaultProvider);
        }
        foreach (array_unique($names) as $name) {
            $result = $this->providers[$name]->status();
            if (!empty($result['authenticated'])) {
                return $this->activate($name, $result);
            }
        }
        return $this->unauthenticated();
    }

    /**
     * @param string $returnUrl Callback or return URL.
     * @return array Provider login challenge.
     * @throws AuthRejectedException When no default provider exists.
     */
    public function challenge($returnUrl)
    {
        return $this->challengeFor($this->defaultProvider, $returnUrl);
    }

    /**
     * @param string $providerName Registered provider name.
     * @param string $returnUrl Callback or return URL.
     * @return array Provider login challenge.
     * @throws AuthRejectedException When the provider is unavailable.
     */
    public function challengeFor($providerName, $returnUrl)
    {
        return $this->requireProvider($providerName)->challenge($returnUrl);
    }

    /**
     * @param array $callback Provider response, optionally carrying _provider.
     * @return array Authentication result.
     * @throws AuthRejectedException When provider completion is rejected.
     */
    public function complete(array $callback)
    {
        return $this->completeFor($callback['_provider'] ?? $this->defaultProvider, $callback);
    }

    /**
     * @param string $providerName Registered provider name.
     * @param array $callback Provider response.
     * @return array Authentication result.
     * @throws AuthRejectedException When provider completion is rejected.
     */
    public function completeFor($providerName, array $callback)
    {
        return $this->activate($providerName, $this->requireProvider($providerName)->complete($callback));
    }

    /**
     * @param array $credentials Submitted credentials.
     * @return array Authentication result from local or the first credential-capable provider.
     * @throws AuthRejectedException When no credential-capable provider is registered.
     */
    public function authenticate(array $credentials)
    {
        if ($this->provider('local') instanceof CredentialAuthAdapterInterface) {
            return $this->authenticateFor('local', $credentials);
        }
        foreach ($this->providers as $name => $provider) {
            if ($provider instanceof CredentialAuthAdapterInterface) {
                return $this->authenticateFor($name, $credentials);
            }
        }
        throw new AuthRejectedException('No credential authentication provider is available');
    }

    /**
     * @param string $providerName Registered credential provider name.
     * @param array $credentials Submitted credentials.
     * @return array Authentication result.
     * @throws AuthRejectedException When the provider cannot authenticate credentials.
     */
    public function authenticateFor($providerName, array $credentials)
    {
        $provider = $this->requireProvider($providerName);
        if (!$provider instanceof CredentialAuthAdapterInterface) {
            throw new AuthRejectedException('Provider does not support credential authentication');
        }
        return $this->activate($providerName, $provider->authenticate($credentials));
    }

    /**
     * @param string $code Container authorization code.
     * @param string $redirectUri Optional token exchange callback URI.
     * @return array Authentication result.
     * @throws AuthRejectedException When no compatible Feishu provider exists or the code is rejected.
     */
    public function completeFeishuInApp($code, $redirectUri = '')
    {
        foreach (['feishu_in_app', 'feishu'] as $name) {
            $provider = $this->provider($name);
            if ($provider !== null && is_callable([$provider, 'completeInAppCode'])) {
                return $this->activate($name, $provider->completeInAppCode($code, $redirectUri));
            }
        }
        throw new AuthRejectedException('No Feishu in-app authentication provider is available');
    }

    /**
     * Verify a node-bound token and consume its nonce before establishing a session.
     *
     * @param string $token Signed Hub token.
     * @param string $expectedNodeKey Expected destination node.
     * @param string $sharedSecret Node-specific verification secret.
     * @param callable|null $nonceConsumer Atomic (nonce, claims) consumer for shared worker deployments.
     * @param FederationSpokeClient|null $spokeClient Optional verifier with host replay storage.
     * @return array Normalized federation authentication status.
     * @throws AuthRejectedException When verification fails or a matching local account is disabled.
     */
    public function exchangeFederationToken(
        $token,
        $expectedNodeKey,
        $sharedSecret,
        ?callable $nonceConsumer = null,
        ?FederationSpokeClient $spokeClient = null
    ) {
        $client = $spokeClient !== null ? $spokeClient : new FederationSpokeClient(null, $nonceConsumer);
        try {
            $claims = $client->verifyHubToken($token, $expectedNodeKey, $sharedSecret, $nonceConsumer);
        } catch (\InvalidArgumentException $error) {
            throw new AuthRejectedException($error->getMessage(), 0, $error);
        }
        $stored = [
            'subjectKey' => $claims['subject_key'],
            'username' => $claims['subject_key'],
            'node_key' => $claims['node_key'],
            'scope' => $claims['scope'],
            'exp' => $claims['exp'],
            'issuer_hub' => $claims['issuer_hub'] ?? '',
            'authenticated_at' => time(),
        ];
        if ($stored['exp'] <= time()) {
            throw new AuthRejectedException('Federation token has expired');
        }
        $this->federationUser($stored);
        $this->session->regenerateId();
        $this->session->set(self::SESSION_FEDERATION_KEY, $stored);
        $this->session->set(self::SESSION_PROVIDER_KEY, 'federation');
        return $this->federationStatus();
    }

    /**
     * @param string $path Requested route.
     * @param string $method HTTP method.
     * @return bool Whether the active identity may access the route.
     * @throws \Throwable When the provider, repository or host authorizer fails.
     */
    public function authorize($path, $method = 'GET')
    {
        $result = $this->status();
        if (empty($result['authenticated'])) {
            return false;
        }
        $active = $this->session->get(self::SESSION_PROVIDER_KEY);
        if ($active === 'federation') {
            return $this->federationAuthorizer !== null && call_user_func(
                $this->federationAuthorizer,
                $result['user'],
                (string) $path,
                strtoupper((string) $method),
                $result['scope'],
                $result['nodeKey']
            ) === true;
        }
        $provider = $this->provider($active);
        return $provider !== null && $provider->authorize($path, $method) === true;
    }

    /**
     * @param string $returnUrl Optional fallback destination after logout.
     * @return array Logout acknowledgement and provider logout URL.
     * @throws \Throwable When the active provider cannot terminate its session.
     */
    public function logout($returnUrl = '')
    {
        $active = $this->session->get(self::SESSION_PROVIDER_KEY);
        $provider = $this->provider($active);
        $this->session->remove(self::SESSION_PROVIDER_KEY);
        $this->session->remove(self::SESSION_FEDERATION_KEY);
        $url = (string) $returnUrl;
        // Fallback discovery must not resurrect a previous local/SSO session after logout.
        $candidates = $provider !== null ? array_merge([$provider], array_values($this->providers))
            : array_values($this->providers);
        $visited = [];
        $failure = null;
        foreach ($candidates as $candidate) {
            $identity = spl_object_hash($candidate);
            if (!$candidate instanceof LogoutAuthAdapterInterface || isset($visited[$identity])) {
                continue;
            }
            $visited[$identity] = true;
            try {
                $result = $candidate->logout();
                if ($candidate === $provider) {
                    $url = (string) ($result['logoutUrl'] ?? $result['redirectUrl'] ?? $url);
                }
            } catch (\Throwable $error) {
                // Still clear other providers if one remote logout fails; never report false success.
                $failure = $failure !== null ? $failure : $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        return ['ok' => true, 'logoutUrl' => $url, 'redirectUrl' => $url];
    }

    /**
     * @param string $name Provider name.
     * @return AuthAdapterInterface Registered adapter.
     * @throws AuthRejectedException When the provider is not registered.
     */
    private function requireProvider($name)
    {
        $provider = $this->provider($name);
        if ($provider === null) {
            throw new AuthRejectedException('Authentication provider is not registered');
        }
        return $provider;
    }

    /**
     * @param string $name Successful provider name.
     * @param array $result Provider status.
     * @return array Provider status with the active authentication mode.
     */
    private function activate($name, array $result)
    {
        if (!empty($result['authenticated'])) {
            $this->session->set(self::SESSION_PROVIDER_KEY, $name);
            $this->session->remove(self::SESSION_FEDERATION_KEY);
            $result['authMode'] = $name;
        }
        return $result;
    }

    /** @return array Normalized unauthenticated status. */
    private function unauthenticated()
    {
        return [
            'authenticated' => false,
            'provider' => $this->defaultProvider,
            'user' => null,
            'availableProviders' => $this->availableProviders(),
        ];
    }

    /**
     * @return array Federation status after expiry and local account checks.
     * @throws \Throwable When the local directory cannot be read.
     */
    private function federationStatus()
    {
        $stored = $this->session->get(self::SESSION_FEDERATION_KEY);
        if (!is_array($stored)
            || !isset($stored['subjectKey'], $stored['username'], $stored['node_key'], $stored['scope'])
            || !is_string($stored['subjectKey']) || trim($stored['subjectKey']) === ''
            || !is_string($stored['username']) || trim($stored['username']) === ''
            || !is_string($stored['node_key']) || trim($stored['node_key']) === ''
            || !is_array($stored['scope'])
            || (array_key_exists('exp', $stored) && (!is_int($stored['exp']) || $stored['exp'] <= time()))) {
            $this->session->remove(self::SESSION_FEDERATION_KEY);
            return $this->unauthenticated();
        }
        try {
            $user = $this->federationUser($stored);
        } catch (AuthRejectedException $error) {
            $this->session->remove(self::SESSION_FEDERATION_KEY);
            return $this->unauthenticated();
        }
        return [
            'authenticated' => true,
            'provider' => 'federation',
            'authMode' => 'federation',
            'user' => $user,
            'scope' => $stored['scope'],
            'nodeKey' => $stored['node_key'],
        ];
    }

    /**
     * @param array $stored Verified federation session fields.
     * @return array Identity with optional current local profile; never local password hashes.
     * @throws AuthRejectedException When a matching local account is disabled.
     */
    private function federationUser(array $stored)
    {
        $user = [
            'subjectKey' => $stored['subjectKey'],
            'username' => $stored['username'],
            'user_name' => $stored['username'],
        ];
        if ($this->users !== null) {
            $local = $this->users->findByUsername($stored['username']);
            if ($local !== null) {
                if ((int) ($local['status'] ?? 0) !== 1) {
                    throw new AuthRejectedException('Local federation account is disabled');
                }
                unset($local['password_hash'], $local['password']);
                // The verified subject remains authoritative even if the local profile has identity fields.
                $user = array_merge($local, $user);
            }
        }
        return $user;
    }
}
