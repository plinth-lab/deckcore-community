<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\AuthContext;
use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Auth\AuthRejectedException;
use Plinth\DeckCore\Core\Auth\AuthLoginPolicyResolver;
use Plinth\DeckCore\Core\Auth\CompositeAuthAdapter;
use Plinth\DeckCore\Core\Auth\OidcAuthAdapter;
use Plinth\DeckCore\Core\Auth\CredentialLoginState;
use Plinth\DeckCore\Core\Auth\TrustedPublicOrigin;
use Plinth\DeckCore\Core\Auth\SessionStoreInterface;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Federation\FederationSpokeClient;
use Plinth\DeckCore\Core\DeckCore;

/**
 * Framework-agnostic HTTP handler for login status, challenge, callback,
 * host login policy, provider callbacks, and federation session exchange.
 */
class AuthHandler
{
    /** @var AuthSessionState */
    private $state;
    /** @var array */
    private $writeGuardOptions;
    /** @var callable|null */
    private $discardCookieHook = null;
    /** @var SessionStoreInterface|null */
    private $sessionStore;
    /** @var AuthLoginPolicyResolver|null */
    private $loginPolicy;
    /** @var string */
    private $loginPath;
    /** @var array */
    private $federationSpoke;

    /** @var string */
    private $feishuAppId;

    /**
     * @param SessionStoreInterface|null $sessionStore Shared host session for cross-request login state.
     * @param AuthLoginPolicyResolver|null $loginPolicy Optional host-specific login capabilities.
     * @param array $options Optional loginPath, federationSpoke and public feishuAppId settings.
     * @return void
     * @throws \InvalidArgumentException When an option has an invalid type or login path.
     */
    public function __construct(
        ?SessionStoreInterface $sessionStore = null,
        ?AuthLoginPolicyResolver $loginPolicy = null,
        array $options = []
    ) {
        foreach (['loginPath', 'feishuAppId'] as $key) {
            if (isset($options[$key]) && !is_string($options[$key])) {
                throw new \InvalidArgumentException($key . ' must be a string');
            }
        }
        $this->loginPath = isset($options['loginPath']) ? $options['loginPath'] : '';
        if ($this->loginPath !== '' && !preg_match('#^/(?!/)[^?\#\x00-\x20]*$#D', $this->loginPath)) {
            throw new \InvalidArgumentException('loginPath must be a local absolute path');
        }
        $spoke = isset($options['federationSpoke']) ? $options['federationSpoke'] : [];
        if (!is_array($spoke)) {
            throw new \InvalidArgumentException('federationSpoke must be an array');
        }
        foreach (['nodeKey', 'sharedSecret'] as $key) {
            if (isset($spoke[$key]) && !is_string($spoke[$key])) {
                throw new \InvalidArgumentException('federationSpoke.' . $key . ' must be a string');
            }
        }
        if (isset($spoke['nonceConsumer']) && !is_callable($spoke['nonceConsumer'])) {
            throw new \InvalidArgumentException('nonceConsumer must be callable');
        }
        if (isset($spoke['spokeClient']) && !($spoke['spokeClient'] instanceof FederationSpokeClient)) {
            throw new \InvalidArgumentException('spokeClient must be a FederationSpokeClient');
        }
        $this->sessionStore = $sessionStore;
        $this->state = new AuthSessionState($sessionStore);
        $this->writeGuardOptions = $options['writeGuardOptions'] ?? [];
        $this->loginPolicy = $loginPolicy;
        $this->federationSpoke = $spoke;
        $this->feishuAppId = isset($options['feishuAppId']) ? $options['feishuAppId'] : '';
    }

    /**
     * Bind an explicit session array by reference (useful for stateless frameworks or tests).
     *
     * @param array $session
     * @return $this
     */
    public function useSessionArray(array &$session)
    {
        $this->state->useSessionArray($session);
        return $this;
    }

    /**
     * @param callable|null $hook
     * @return $this
     */
    public function setDiscardCookieHook(?callable $hook)
    {
        $this->discardCookieHook = $hook;
        return $this;
    }

    /**
     * Register all auth HTTP routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $authPrefix
     * @param string $apiStatusPath
     * @return void
     */
    public function registerRoutes(
        HttpDispatcher $dispatcher,
        $authPrefix = '/flowdesk/auth',
        $apiStatusPath = '/api/flowdesk/auth/status'
    ) {
        $base = rtrim((string) $authPrefix, '/');
        $self = $this;
        $routes = [
            ['GET', (string) $apiStatusPath, 'status'],
            ['GET', '/api/flowdesk/auth/me', 'me'],
            ['GET', $base . '/login', 'login'],
            ['GET', $base . '/callback', 'callback'],
            ['GET', $base . '/bridge', 'bridge'],
            ['GET', $base . '/complete', 'complete'],
            [['GET', 'POST'], $base . '/credentials', 'credentials'],
            [['GET', 'POST'], $base . '/logout', 'logout'],
            ['GET', '/api/flowdesk/auth/methods', 'methods'],
            ['POST', '/api/flowdesk/auth/feishu/in-app', 'feishuInApp'],
            ['POST', '/api/flowdesk/auth/federation/exchange', 'federationExchange'],
        ];
        if ($this->loginPath !== '') {
            $routes[] = ['GET', $this->loginPath, 'entry'];
            $routes[] = ['POST', $this->loginPath, 'credentials'];
        }
        foreach ($routes as $route) {
            list($method, $path, $action) = $route;
            $dispatcher->add($method, $path, function (RequestContext $req) use ($self, $action) {
                return $self->dispatch($action, $req);
            });
        }
    }

    /**
     * @param string $action
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function dispatch($action, RequestContext $request)
    {
        $action = (string) $action;
        $actions = [
            'status', 'login', 'callback', 'bridge', 'complete', 'credentials', 'logout',
            'entry', 'methods', 'feishuInApp', 'federationExchange', 'me',
        ];
        if (in_array($action, $actions, true)) {
            return $this->{$action}($request);
        }
        return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown auth action: ' . $action, 'content' => null], 404);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function status(RequestContext $request)
    {
        try {
            $status = AuthContext::enrich(AuthManager::status());
            if ($this->sessionStore !== null) {
                $status['csrf_token'] = WriteOriginGuard::issueToken($this->sessionStore);
            }
            if (empty($status['authenticated'])) {
                $this->discardSessionCookie();
            }
            return AuthResponseFactory::apiSuccess($status);
        } catch (\Throwable $exception) {
            $this->discardSessionCookie();
            return AuthResponseFactory::providerUnavailable();
        }
    }

    /**
     * Return the current identity and session CSRF token using the status response contract.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function me(RequestContext $request)
    {
        return AuthResponseFactory::identity($this->status($request));
    }

    /**
     * Resolve the public login capabilities without exposing private provider configuration.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function methods(RequestContext $request)
    {
        try {
            $policy = $this->resolvePolicy($request);
            if ($policy === null) {
                return AuthResponseFactory::apiFailure('AUTH_POLICY_UNAVAILABLE', '登录方式尚未配置', 503);
            }
            if ($policy['feishuAllowed'] === true && $this->feishuAppId !== '') {
                $policy['feishuAppId'] = $this->feishuAppId;
            }
            return AuthResponseFactory::apiSuccess($policy);
        } catch (\Throwable $exception) {
            return AuthResponseFactory::apiException($exception);
        }
    }

    /**
     * Choose external redirect, in-app SSO or the policy-controlled password page.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     * @throws \Throwable When policy resolution or session persistence fails.
     */
    public function entry(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        if ($request->isPost()) {
            return $this->credentials($request);
        }
        $policy = $this->resolvePolicy($request);
        if ($policy === null) {
            return $this->credentials($request);
        }
        $provider = $request->query('provider', '');
        if ($provider !== '' || $policy['methods'] === ['external']) {
            return $this->login($request);
        }
        if ($policy['autoTriggerMethod'] !== '' && $request->query('manual') !== '1') {
            $returnUrl = AuthResponseFactory::safeReturnUrl($this->stringInput($request->query('return'), '/flowdesk'));
            return ResponseSpec::redirect(
                '/flowdesk/auth/login?provider=feishu&mode=page&return=' . rawurlencode($returnUrl),
                302,
                ['Cache-Control' => 'no-store']
            );
        }
        return $this->credentials($request);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     * @throws \Throwable When policy resolution or session persistence fails.
     */
    public function login(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $policy = $this->resolvePolicy($request);
        $provider = $request->query('provider', $policy === null ? '' : $policy['defaultMethod']);
        if (!is_string($provider) || !$this->providerAllowed($request, $provider)) {
            return AuthResponseFactory::apiFailure('AUTH_METHOD_FORBIDDEN', '此登录方式不可用', 403);
        }
        $mode = $request->query('mode', $policy === null ? 'popup' : 'page') === 'page' ? 'page' : 'popup';
        $returnUrl = AuthResponseFactory::safeReturnUrl($this->stringInput($request->query('return'), '/flowdesk'));
        $state = $this->state->issueCallbackState($mode, $returnUrl, $provider);
        $callbackUrl = AuthResponseFactory::absoluteUrl(
            '/flowdesk/auth/callback?state=' . rawurlencode($state), $this->publicOrigin($request)
        );
        try {
            $adapter = AuthManager::getAdapter();
            $challenge = $adapter instanceof CompositeAuthAdapter && $provider !== ''
                ? $adapter->challengeFor($this->providerName($provider), $callbackUrl)
                : AuthManager::challenge($callbackUrl);
            $loginUrl = isset($challenge['loginUrl']) && is_string($challenge['loginUrl'])
                ? $challenge['loginUrl'] : '';
            if ($loginUrl === '') {
                return AuthResponseFactory::apiFailure('AUTH_PROVIDER_UNAVAILABLE', '登录服务暂不可用', 503);
            }
            return ResponseSpec::redirect($loginUrl, 302, ['Cache-Control' => 'no-store']);
        } catch (\Throwable $exception) {
            return AuthResponseFactory::apiException($exception);
        }
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     * @throws \Throwable When policy resolution or session persistence fails.
     */
    public function callback(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $state = $this->state->consumeCallbackState($this->stringInput($request->query('state')));
        if (!$state) {
            return $this->authErrorHtmlResponse('登录请求已失效，请重新登录', 401);
        }
        $provider = isset($state['provider']) ? $state['provider'] : '';
        // A callback must obey today's host policy, not the policy at challenge time.
        if (!$this->providerAllowed($request, $provider)) {
            return $this->authErrorHtmlResponse('此登录方式不可用', 403);
        }
        try {
            $adapter = AuthManager::getAdapter();
            $status = $adapter instanceof CompositeAuthAdapter && $provider !== ''
                ? $adapter->completeFor($this->providerName($provider), $request->query())
                : AuthManager::complete($request->query());
        } catch (AuthRejectedException $exception) {
            return $this->authErrorHtmlResponse($exception->getMessage(), 401);
        } catch (\Throwable $exception) {
            return $this->authErrorHtmlResponse('登录服务暂不可用，请稍后重试', 503);
        }
        if (empty($status['authenticated'])) {
            return $this->authErrorHtmlResponse('登录校验失败，请重新登录', 401);
        }
        return $this->completeResponse($state, $request);
    }

    /**
     * Exchange a Feishu JSAPI code using the host-approved provider only.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function feishuInApp(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        try {
            if (!$this->providerAllowed($request, 'feishu_in_app')) {
                return AuthResponseFactory::apiFailure('AUTH_METHOD_FORBIDDEN', '此登录方式不可用', 403);
            }
            $code = $this->bodyInput($request, 'code');
            $redirectUri = $this->bodyInput($request, 'redirectUri', '');
            if (!is_string($code) || trim($code) === '' || !is_string($redirectUri)) {
                return AuthResponseFactory::apiFailure('VALIDATION_FAILED', '请提供有效的授权码和回调地址', 422);
            }
            $adapter = AuthManager::getAdapter();
            if ($adapter instanceof CompositeAuthAdapter) {
                $status = $adapter->completeFeishuInApp($code, $redirectUri);
            } elseif ($adapter instanceof OidcAuthAdapter && method_exists($adapter, 'completeInAppCode')) {
                $status = $adapter->completeInAppCode($code, $redirectUri);
            } else {
                return AuthResponseFactory::apiFailure('AUTH_PROVIDER_UNAVAILABLE', '登录服务暂不可用', 503);
            }
            return AuthResponseFactory::apiSuccess($status, true);
        } catch (\Throwable $exception) {
            return AuthResponseFactory::apiException($exception);
        }
    }

    /**
     * Exchange a signed Hub token for a local Spoke session; no configuration means no access.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function federationExchange(RequestContext $request)
    {
        // This endpoint verifies the signed exchange token and consumes its nonce before creating a session.
        if (($denied = $this->writeDenied($request, ['allowMachineSignature' => true])) !== null) {
            return $denied;
        }
        $spoke = $this->federationSpoke;
        if (empty($spoke['nodeKey']) || empty($spoke['sharedSecret'])) {
            return AuthResponseFactory::apiFailure('FEDERATION_DISABLED', '会话交换未启用', 403);
        }
        $hasNonceGuard = (isset($spoke['nonceConsumer']) && is_callable($spoke['nonceConsumer']))
            || (isset($spoke['spokeClient']) && $spoke['spokeClient'] instanceof FederationSpokeClient)
            || !empty($spoke['allowInMemoryReplay']);
        if (!$hasNonceGuard) {
            return AuthResponseFactory::apiFailure('FEDERATION_REPLAY_STORE_REQUIRED', '联邦会话交换未配置共享防重放存储', 503);
        }
        $adapter = AuthManager::getAdapter();
        if (!($adapter instanceof CompositeAuthAdapter)) {
            return AuthResponseFactory::apiFailure('AUTH_PROVIDER_UNAVAILABLE', '会话交换服务暂不可用', 503);
        }
        $token = $this->bodyInput($request, 'token');
        if ($token === null) {
            $authorization = $request->header('Authorization', '');
            if (is_string($authorization) && preg_match('/^Bearer[ \t]+(\S+)$/iD', $authorization, $match)) {
                $token = $match[1];
            }
        }
        if (!is_string($token) || trim($token) === '') {
            return AuthResponseFactory::apiFailure('VALIDATION_FAILED', '请提供有效的会话令牌', 422);
        }
        try {
            $status = $adapter->exchangeFederationToken(
                $token,
                $spoke['nodeKey'],
                $spoke['sharedSecret'],
                isset($spoke['nonceConsumer']) ? $spoke['nonceConsumer'] : null,
                isset($spoke['spokeClient']) ? $spoke['spokeClient'] : null
            );
            return AuthResponseFactory::apiSuccess($status, true);
        } catch (\Throwable $exception) {
            return AuthResponseFactory::apiException($exception);
        }
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function bridge(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $returnUrl = AuthResponseFactory::safeReturnUrl((string) $request->query('return', '/flowdesk'));
        // With a host policy, the legacy bridge is external-only and cannot select a hidden provider.
        if ($this->loginPolicy !== null && !$this->providerAllowed($request, 'external')) {
            return $this->authErrorHtmlResponse('此登录方式不可用', 403);
        }
        try {
            $adapter = AuthManager::getAdapter();
            $status = $this->loginPolicy !== null && $adapter instanceof CompositeAuthAdapter
                ? $adapter->completeFor('external', $request->query())
                : AuthManager::complete($request->query());
        } catch (AuthRejectedException $exception) {
            $this->discardSessionCookie();
            return ResponseSpec::redirect('/flowdesk/auth/login?mode=page&return=' . rawurlencode($returnUrl));
        } catch (\Throwable $exception) {
            $this->discardSessionCookie();
            return $this->authErrorHtmlResponse('登录服务暂不可用，请稍后重试', 503, $returnUrl);
        }
        if (empty($status['authenticated'])) {
            $this->discardSessionCookie();
            return ResponseSpec::redirect('/flowdesk/auth/login?mode=page&return=' . rawurlencode($returnUrl));
        }
        return ResponseSpec::redirect($returnUrl);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function complete(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $state = $this->state->consumeCallbackState($this->stringInput($request->query('state')));
        if (!$state || empty(AuthManager::status()['authenticated'])) {
            return $this->authErrorHtmlResponse('登录校验失败，请重新登录', 401);
        }
        if (!$this->providerAllowed($request, isset($state['provider']) ? $state['provider'] : '')) {
            return $this->authErrorHtmlResponse('此登录方式不可用', 403);
        }
        return $this->completeResponse($state, $request);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function credentials(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $policy = $this->resolvePolicy($request);
        if (!$this->providerAllowed($request, 'local')) {
            if (!$request->isPost() && $policy !== null && $policy['methods'] === ['external']) {
                return $this->login($request);
            }
            return AuthResponseFactory::apiFailure('AUTH_METHOD_FORBIDDEN', '此登录方式不可用', 403);
        }
        $candidate = $this->stringInput($request->input('return'), '/flowdesk');
        $returnUrl = AuthResponseFactory::safeCredentialReturn($candidate);
        if ($policy !== null && parse_url($candidate, PHP_URL_PATH) !== '/flowdesk/auth/complete') {
            $returnUrl = AuthResponseFactory::safeReturnUrl($candidate);
        }
        $showFeishu = $policy !== null && $policy['feishuAllowed'] === true;
        $title = $policy === null || $policy['title'] === '' ? '登录 DeckCore' : $policy['title'];
        $session = &$this->state->sessionRef();
        $statusCode = 200;
        $error = '';
        if ($request->isPost()) {
            $validToken = CredentialLoginState::consume($session, $this->stringInput($request->post('_token')));
            $this->state->persistState();
            if (!$validToken) {
                $statusCode = 419;
                $error = '登录请求已失效，请重试';
            } else {
                try {
                    $credentials = [
                        'username' => $this->stringInput($request->post('username')),
                        'password' => $this->stringInput($request->post('password')),
                    ];
                    $adapter = AuthManager::getAdapter();
                    $status = $adapter instanceof CompositeAuthAdapter
                        ? $adapter->authenticateFor('local', $credentials)
                        : AuthManager::authenticate($credentials);
                    if (!empty($status['authenticated'])) {
                        return ResponseSpec::redirect($returnUrl, 302, ['Cache-Control' => 'no-store']);
                    }
                    $statusCode = 401;
                    $error = '用户名或密码错误';
                } catch (AuthRejectedException $exception) {
                    $statusCode = 401;
                    $error = '用户名或密码错误';
                } catch (\Throwable $exception) {
                    $statusCode = 503;
                    $error = '登录服务暂不可用，请稍后重试';
                }
            }
        }
        $formToken = CredentialLoginState::issue($session);
        $this->state->persistState();
        return ResponseSpec::html(
            AuthPageRenderer::credentialLoginHtml(
                $returnUrl, $error, $formToken, $showFeishu, $title,
                $this->sessionStore !== null ? WriteOriginGuard::issueToken($this->sessionStore) : ''
            ),
            $statusCode,
            ['Cache-Control' => 'no-store']
        );
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function logout(RequestContext $request)
    {
        if (($denied = $this->writeDenied($request)) !== null) {
            return $denied;
        }
        $status = AuthManager::logout();
        $redirectUrl = isset($status['redirectUrl']) ? (string) $status['redirectUrl'] : '';
        if ($redirectUrl === '') {
            $redirectUrl = '/flowdesk/auth/login?mode=page&return=' . rawurlencode('/flowdesk');
        }
        return ResponseSpec::redirect($redirectUrl);
    }

    /**
     * @param RequestContext $request
     * @return array|null
     */
    private function resolvePolicy(RequestContext $request)
    {
        return $this->loginPolicy === null ? null : $this->loginPolicy->resolve($request);
    }

    /**
     * Treat OIDC as a Feishu alias at this login boundary so it cannot bypass host restrictions.
     *
     * @param RequestContext $request
     * @param string $provider
     * @return bool
     */
    private function providerAllowed(RequestContext $request, $provider)
    {
        if (!in_array($provider, ['', 'local', 'external', 'feishu', 'oidc', 'feishu_in_app'], true)) {
            return false;
        }
        $policy = $this->resolvePolicy($request);
        if ($policy === null) {
            return true;
        }
        // Old states lack a provider binding; reject them once policy enforcement is enabled.
        if ($provider === '') {
            return false;
        }
        if ($provider === 'oidc') {
            return $this->loginPolicy->isMethodAllowed($request, 'oidc');
        }
        $method = $provider === 'feishu_in_app' ? 'feishu' : $provider;
        return !empty($policy[$method . 'Allowed'])
            && $this->loginPolicy->isMethodAllowed($request, $method === 'feishu' ? 'feishu_in_app' : $method);
    }

    /**
     * @param string $provider
     * @return string
     */
    private function providerName($provider)
    {
        return $provider === 'feishu_in_app' ? 'feishu' : $provider;
    }

    /**
     * Read secrets from the request body only; query strings must not transport codes or tokens.
     *
     * @param RequestContext $request
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private function bodyInput(RequestContext $request, $key, $default = null)
    {
        $json = $request->json();
        return array_key_exists($key, $json) ? $json[$key] : $request->post($key, $default);
    }

    /**
     * @param mixed $value
     * @param string $default
     * @return string
     */
    private function stringInput($value, $default = '')
    {
        return is_string($value) ? $value : $default;
    }


    /**
     * @param array $state
     * @param RequestContext $request
     * @return ResponseSpec
     */
    private function completeResponse(array $state, RequestContext $request)
    {
        if (isset($state['mode']) && $state['mode'] === 'page') {
            $return = isset($state['returnUrl']) ? $state['returnUrl'] : '/flowdesk';
            return ResponseSpec::redirect(AuthResponseFactory::safeReturnUrl($return));
        }
        return ResponseSpec::html(AuthPageRenderer::popupCompleteHtml($this->publicOrigin($request)), 200);
    }

    /**
     * @param RequestContext $request
     * @return string
     */
    private function publicOrigin(RequestContext $request)
    {
        $configured = DeckCore::get()->config()->get('auth.publicOrigin', '');
        $server = $request->server();
        if (empty($server) && isset($_SERVER) && is_array($_SERVER)) {
            $server = $_SERVER;
        }
        return TrustedPublicOrigin::resolve($configured, $server);
    }

    /**
     * @return void
     */
    private function discardSessionCookie()
    {
        if ($this->discardCookieHook !== null) {
            call_user_func($this->discardCookieHook);
            return;
        }
        if ($this->state->usesExternalSession()) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Persist one-time state consumption even when provider completion fails.
            session_write_close();
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
    }

    /**
     * @param string $message
     * @param int $status
     * @param string $returnUrl
     * @return ResponseSpec
     */
    private function authErrorHtmlResponse($message, $status = 401, $returnUrl = '/flowdesk')
    {
        $this->discardSessionCookie();
        $safeReturn = AuthResponseFactory::safeReturnUrl($returnUrl);
        $retry = '/flowdesk/auth/login?mode=page&return=' . rawurlencode($safeReturn);
        return ResponseSpec::html(AuthPageRenderer::errorHtml($message, $retry), (int) $status, [
            'Cache-Control' => 'no-store',
        ]);
    }
    /**
     * @param RequestContext $request
     * @param array $endpointOptions Server-owned exceptions for signature-verifying endpoints only.
     * @return ResponseSpec|null A standard failure response, or null when allowed.
     */
    private function writeDenied(RequestContext $request, array $endpointOptions = [])
    {
        try {
            WriteOriginGuard::assertWriteAllowed(
                $request, $this->sessionStore, array_merge($this->writeGuardOptions, $endpointOptions)
            );
            return null;
        } catch (DeckCoreApiException $exception) {
            return AuthResponseFactory::apiException($exception);
        }
    }

}
