<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Production-ready OIDC / OAuth 2.0 (Authorization Code + PKCE S256) SSO adapter.
 *
 * Works out-of-the-box with any standard OIDC Identity Provider (Keycloak, Okta,
 * Auth0, Authing, Azure AD, Google Workspace, GitLab) and includes a Feishu/Lark
 * preset via OidcAuthAdapter::feishu().
 *
 * Optionally binds a UserRepositoryInterface for JIT account provisioning and
 * local active-status revocation checks.
 */
class OidcAuthAdapter implements AuthAdapterInterface, LogoutAuthAdapterInterface
{
    const SESSION_USER_KEY = '_flowdesk_oidc_auth_user';
    const SESSION_TX_KEY = '_flowdesk_oidc_auth_tx';
    const TX_TTL_SECONDS = 600;

    /** @var array */
    private $config;
    /** @var SessionStoreInterface */
    private $session;
    /** @var UserRepositoryInterface|null */
    private $users;
    /** @var callable|null */
    private $authorizer;
    /** @var callable|null */
    private $httpClient;
    /** @var callable */
    private $clock;

    /**
     * @param array $config Required: clientId, authorizationEndpoint, tokenEndpoint.
     *   Optional:
     *   - provider (string, default 'oidc')
     *   - clientSecret (string)
     *   - userinfoEndpoint (string)
     *   - issuer (string, verified against id_token iss when set)
     *   - jwsPublicKey (string PEM public key for RS256 id_token verification)
     *   - allowHs256 (bool, default false; set true to allow HS256 with clientSecret)
     *   - scope (string, default 'openid profile email')
     *   - redirectUri (string, optional fixed redirect_uri override)
     *   - usePkce (bool, default true)
     *   - subjectClaim (string, default 'sub')
     *   - usernameClaim (string, default 'preferred_username')
     *   - nicknameClaim (string, default 'name')
     *   - emailClaim (string, default 'email')
     *   - endSessionEndpoint (string, optional IdP logout URL)
     *   - logoutRedirectUrl (string)
     *   - tokenFormat (string: 'form'|'json', default 'form')
     *   - extraAuthParams (array)
     *   - clockSkewSeconds (int, default 60)
     * @param SessionStoreInterface|null $session
     * @param UserRepositoryInterface|null $users Optional local user directory for JIT provisioning & status checks.
     * @param callable|null $authorizer Optional fn(array $user, string $path, string $method): bool
     * @param callable|null $httpClient Optional fn(string $method, string $url, array $headers, string $body): array{status:int,body:string}
     * @param callable|null $clock Optional fn(): int returning current Unix timestamp.
     */
    public function __construct(
        array $config,
        ?SessionStoreInterface $session = null,
        ?UserRepositoryInterface $users = null,
        ?callable $authorizer = null,
        ?callable $httpClient = null,
        ?callable $clock = null
    ) {
        foreach (['clientId', 'authorizationEndpoint', 'tokenEndpoint'] as $required) {
            if (empty($config[$required]) || trim((string)$config[$required]) === '') {
                throw new \InvalidArgumentException('OidcAuthAdapter requires non-empty config: ' . $required);
            }
        }
        $this->config = array_merge([
            'provider' => 'oidc',
            'clientSecret' => '',
            'userinfoEndpoint' => '',
            'issuer' => '',
            'jwsPublicKey' => '',
            'allowHs256' => false,
            'scope' => 'openid profile email',
            'redirectUri' => '',
            'usePkce' => true,
            'subjectClaim' => 'sub',
            'usernameClaim' => 'preferred_username',
            'nicknameClaim' => 'name',
            'emailClaim' => 'email',
            'endSessionEndpoint' => '',
            'logoutRedirectUrl' => '/flowdesk/auth/login?mode=page&return=%2Fflowdesk',
            'tokenFormat' => 'form',
            'extraAuthParams' => [],
            'clockSkewSeconds' => 60,
        ], $config);
        $this->session = $session !== null ? $session : new PhpSessionStore();
        $this->users = $users;
        $this->authorizer = $authorizer;
        $this->httpClient = $httpClient;
        $this->clock = $clock !== null ? $clock : function () {
            return time();
        };
    }

    /**
     * Convenience preset for Feishu / Lark Open Platform OAuth2 / OIDC SSO.
     *
     * @param array $config Must include clientId (App ID) and clientSecret (App Secret).
     * @param SessionStoreInterface|null $session
     * @param UserRepositoryInterface|null $users
     * @param callable|null $authorizer
     * @param callable|null $httpClient
     * @return self
     */
    public static function feishu(
        array $config,
        ?SessionStoreInterface $session = null,
        ?UserRepositoryInterface $users = null,
        ?callable $authorizer = null,
        ?callable $httpClient = null
    ) {
        $defaults = [
            'provider' => 'feishu',
            'authorizationEndpoint' => 'https://accounts.feishu.cn/open-apis/authen/v1/authorize',
            'tokenEndpoint' => 'https://open.feishu.cn/open-apis/authen/v2/oauth/token',
            'userinfoEndpoint' => 'https://open.feishu.cn/open-apis/authen/v1/user_info',
            'scope' => 'offline_access',
            'tokenFormat' => 'json',
            'subjectClaim' => 'open_id',
            'usernameClaim' => 'email',
            'nicknameClaim' => 'name',
            'emailClaim' => 'email',
        ];
        return new self(array_merge($defaults, $config), $session, $users, $authorizer, $httpClient);
    }

    public function status()
    {
        $stored = $this->session->get($this->userSessionKey());
        if (!is_array($stored) || empty($stored['username'])) {
            return ['authenticated' => false, 'provider' => (string)$this->config['provider']];
        }
        if ($this->users !== null && isset($stored['id']) && $stored['id'] !== '') {
            $fresh = $this->users->findById($stored['id']);
            if ($fresh === null || (int)(isset($fresh['status']) ? $fresh['status'] : 0) !== 1) {
                $this->session->remove($this->userSessionKey());
                return ['authenticated' => false, 'provider' => (string)$this->config['provider']];
            }
            unset($fresh['password_hash']);
            $stored = $fresh;
        }
        return [
            'authenticated' => true,
            'provider' => (string)$this->config['provider'],
            'user' => $stored,
            'logoutUrl' => '/flowdesk/auth/logout',
        ];
    }

    public function challenge($returnUrl)
    {
        list($redirectUri, $state) = $this->extractRedirectAndState((string)$returnUrl);
        if ($state === '') {
            $state = self::randomHex(16);
        }
        $nonce = self::randomHex(16);
        $codeVerifier = !empty($this->config['usePkce']) ? self::randomHex(32) : '';

        $this->session->set($this->txSessionKey(), [
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $redirectUri,
            'issued_at' => (int)call_user_func($this->clock),
        ]);

        $params = [
            'response_type' => 'code',
            'client_id' => (string)$this->config['clientId'],
            'redirect_uri' => $redirectUri,
            'scope' => (string)$this->config['scope'],
            'state' => $state,
            'nonce' => $nonce,
        ];
        if ($codeVerifier !== '') {
            $params['code_challenge'] = self::base64UrlEncode(hash('sha256', $codeVerifier, true));
            $params['code_challenge_method'] = 'S256';
        }
        if (is_array($this->config['extraAuthParams'])) {
            foreach ($this->config['extraAuthParams'] as $k => $v) {
                if ((string)$k !== '' && !array_key_exists((string)$k, $params)) {
                    $params[(string)$k] = (string)$v;
                }
            }
        }

        $sep = strpos((string)$this->config['authorizationEndpoint'], '?') === false ? '?' : '&';
        return [
            'provider' => (string)$this->config['provider'],
            'loginUrl' => (string)$this->config['authorizationEndpoint'] . $sep . http_build_query($params),
        ];
    }

    public function complete(array $callback)
    {
        if (!empty($callback['error'])) {
            $desc = isset($callback['error_description']) && trim((string)$callback['error_description']) !== ''
                ? trim((string)$callback['error_description'])
                : trim((string)$callback['error']);
            throw new AuthRejectedException('SSO 登录被拒绝：' . $desc);
        }

        $code = isset($callback['code']) ? trim((string)$callback['code']) : '';
        $returnedState = isset($callback['state']) ? trim((string)$callback['state']) : '';
        if ($code === '') {
            throw new AuthRejectedException('SSO 回调缺少授权码');
        }

        $tx = $this->session->get($this->txSessionKey());
        $this->session->remove($this->txSessionKey());
        if (!is_array($tx) || empty($tx['state'])) {
            throw new AuthRejectedException('SSO 登录会话已失效，请重新登录');
        }
        $now = (int)call_user_func($this->clock);
        $issuedAt = isset($tx['issued_at']) ? (int)$tx['issued_at'] : 0;
        if ($issuedAt <= 0 || ($now - $issuedAt) > self::TX_TTL_SECONDS) {
            throw new AuthRejectedException('SSO 登录已超时，请重新登录');
        }
        if ($returnedState === '' || !hash_equals((string)$tx['state'], $returnedState)) {
            throw new AuthRejectedException('SSO 状态校验失败，请重新登录');
        }

        $tokenData = $this->exchangeCode($code, (string)$tx['redirect_uri'], (string)(isset($tx['code_verifier']) ? $tx['code_verifier'] : ''));
        return $this->completeTokenLogin($tokenData, (string) ($tx['nonce'] ?? ''), $now);
    }

    /**
     * Complete Feishu/Lark in-app SSO directly from a JSAPI/container authorization code.
     *
     * @param string $code Non-empty authorization code returned by in-app container.
     * @param string $redirectUri Optional redirect_uri if required by IdP token endpoint.
     * @return array Normalized authenticated status array.
     * @throws AuthRejectedException When code is empty, exchange fails, or the local user is disabled.
     */
    public function completeInAppCode($code, $redirectUri = '')
    {
        if (!is_string($code) || trim($code) === '') {
            throw new AuthRejectedException('SSO 容器授权码不能为空');
        }
        if (!is_string($redirectUri)) {
            throw new AuthRejectedException('SSO 容器回调地址无效');
        }
        $effectiveRedirectUri = trim($redirectUri);
        if ($effectiveRedirectUri === '') {
            $effectiveRedirectUri = (string) $this->config['redirectUri'];
        }
        // Container codes have no browser transaction, PKCE verifier or browser nonce.
        try {
            $tokens = $this->exchangeCodeForTokens(trim($code), $effectiveRedirectUri, '');
        } catch (AuthRejectedException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            throw new AuthRejectedException('SSO 容器令牌交换失败', 0, $error);
        }
        $this->completeTokenLogin($tokens, '', (int) call_user_func($this->clock));
        return $this->status();
    }

    /**
     * Share verified identity binding and local revocation checks across both login flows.
     *
     * @param array $tokenData Token endpoint response.
     * @param string $expectedNonce Browser nonce, or empty for container authorization.
     * @param int $now Current Unix timestamp.
     * @return array Normalized authenticated status.
     * @throws AuthRejectedException When identity verification or local account checks fail.
     */
    private function completeTokenLogin(array $tokenData, $expectedNonce, $now)
    {
        $claims = [];
        $idTokenSub = '';
        if (!empty($tokenData['id_token']) && is_string($tokenData['id_token'])) {
            $claims = $this->verifyIdToken($tokenData['id_token'], $expectedNonce, $now);
            $idTokenSub = isset($claims['sub']) ? trim((string)$claims['sub']) : '';
        }

        $accessToken = isset($tokenData['access_token']) ? (string)$tokenData['access_token'] : '';
        if (!empty($this->config['userinfoEndpoint']) && $accessToken !== '') {
            $userinfo = $this->fetchUserinfo($accessToken);
            if (!empty($userinfo)) {
                if ($idTokenSub !== '') {
                    $userinfoSub = isset($userinfo['sub']) ? trim((string)$userinfo['sub']) : '';
                    if ($userinfoSub === '' || !hash_equals($idTokenSub, $userinfoSub)) {
                        throw new AuthRejectedException('OIDC UserInfo sub 与 id_token 不匹配');
                    }
                    // Preserve verified id_token identity claims; only enrich profile fields.
                    unset(
                        $userinfo['sub'],
                        $userinfo['iss'],
                        $userinfo['aud'],
                        $userinfo['exp'],
                        $userinfo['nbf'],
                        $userinfo['nonce']
                    );
                }
                $claims = array_merge($claims, $userinfo);
            }
        }

        $user = $this->resolveUser($claims);
        $this->session->regenerateId();
        $this->session->set($this->userSessionKey(), $user);

        return [
            'authenticated' => true,
            'provider' => (string)$this->config['provider'],
            'user' => $user,
            'logoutUrl' => '/flowdesk/auth/logout',
        ];
    }

    public function logout()
    {
        $this->session->remove($this->userSessionKey());
        $this->session->remove($this->txSessionKey());
        $redirectUrl = (string)$this->config['endSessionEndpoint'] !== ''
            ? (string)$this->config['endSessionEndpoint']
            : (string)$this->config['logoutRedirectUrl'];
        return [
            'authenticated' => false,
            'provider' => (string)$this->config['provider'],
            'redirectUrl' => $redirectUrl,
        ];
    }

    /**
     * Namespace session keys per provider so simultaneous OIDC and Feishu adapters never collide.
     *
     * @return string
     */
    private function userSessionKey()
    {
        $provider = strtolower(trim((string) $this->config['provider']));
        if ($provider === '' || $provider === 'oidc') {
            return self::SESSION_USER_KEY;
        }
        return self::SESSION_USER_KEY . '_' . preg_replace('/[^a-z0-9_-]/', '_', $provider);
    }

    /**
     * @return string
     */
    private function txSessionKey()
    {
        $provider = strtolower(trim((string) $this->config['provider']));
        if ($provider === '' || $provider === 'oidc') {
            return self::SESSION_TX_KEY;
        }
        return self::SESSION_TX_KEY . '_' . preg_replace('/[^a-z0-9_-]/', '_', $provider);
    }

    public function authorize($path, $method = 'GET')
    {
        $status = $this->status();
        if (empty($status['authenticated']) || !isset($status['user']) || !is_array($status['user'])) {
            return false;
        }
        if ($this->authorizer !== null) {
            return call_user_func($this->authorizer, $status['user'], (string)$path, strtoupper((string)$method)) === true;
        }
        return true;
    }

    private function extractRedirectAndState($returnUrl)
    {
        $state = '';
        $parts = parse_url($returnUrl);
        if (is_array($parts) && !empty($parts['query'])) {
            parse_str((string)$parts['query'], $q);
            if (isset($q['state']) && trim((string)$q['state']) !== '') {
                $state = trim((string)$q['state']);
            }
        }
        if ((string)$this->config['redirectUri'] !== '') {
            return [(string)$this->config['redirectUri'], $state];
        }
        if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
            $base = $parts['scheme'] . '://' . $parts['host']
                . (isset($parts['port']) ? ':' . (int)$parts['port'] : '')
                . (isset($parts['path']) ? $parts['path'] : '/flowdesk/auth/callback');
            return [$base, $state];
        }
        return [$returnUrl, $state];
    }

    /**
     * Preserve the existing exchange transport for browser and container code grants.
     *
     * @param string $code Authorization code.
     * @param string $redirectUri Effective callback URI.
     * @param string $codeVerifier Browser PKCE verifier, or empty for container codes.
     * @return array Token endpoint response.
     * @throws AuthRejectedException When the token endpoint rejects the grant.
     */
    private function exchangeCodeForTokens($code, $redirectUri, $codeVerifier)
    {
        return $this->exchangeCode($code, $redirectUri, $codeVerifier);
    }

    private function exchangeCode($code, $redirectUri, $codeVerifier)
    {
        $payload = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => (string)$this->config['clientId'],
        ];
        if ((string)$this->config['clientSecret'] !== '') {
            $payload['client_secret'] = (string)$this->config['clientSecret'];
        }
        if ($codeVerifier !== '') {
            $payload['code_verifier'] = $codeVerifier;
        }

        if ((string)$this->config['tokenFormat'] === 'json') {
            $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
            $body = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];
            $body = http_build_query($payload);
        }

        $resp = $this->httpRequest('POST', (string)$this->config['tokenEndpoint'], $headers, $body);
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new AuthRejectedException('SSO 令牌交换失败 (HTTP ' . $resp['status'] . ')');
        }
        $decoded = json_decode((string)$resp['body'], true);
        if (!is_array($decoded)) {
            throw new AuthRejectedException('SSO 令牌响应格式无效');
        }
        if (isset($decoded['data']) && is_array($decoded['data']) && empty($decoded['access_token']) && empty($decoded['id_token'])) {
            $decoded = $decoded['data'];
        }
        if (empty($decoded['access_token']) && empty($decoded['id_token'])) {
            throw new AuthRejectedException('SSO 令牌响应缺少 access_token/id_token');
        }
        return $decoded;
    }

    private function fetchUserinfo($accessToken)
    {
        $resp = $this->httpRequest('GET', (string)$this->config['userinfoEndpoint'], [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/json',
        ], '');
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new AuthRejectedException('SSO 用户信息获取失败 (HTTP ' . $resp['status'] . ')');
        }
        $decoded = json_decode((string)$resp['body'], true);
        if (!is_array($decoded)) {
            throw new AuthRejectedException('SSO 用户信息响应格式无效');
        }
        // Feishu v1/user_info wraps profile inside data{}
        if (isset($decoded['data']) && is_array($decoded['data']) && isset($decoded['code']) && (int)$decoded['code'] === 0) {
            return $decoded['data'];
        }
        return $decoded;
    }

    private function verifyIdToken($jwt, $expectedNonce, $now)
    {
        $segments = explode('.', (string)$jwt);
        if (count($segments) !== 3) {
            throw new AuthRejectedException('OIDC id_token 格式无效');
        }
        $header = json_decode(self::base64UrlDecode($segments[0]), true);
        $payload = json_decode(self::base64UrlDecode($segments[1]), true);
        $signature = self::base64UrlDecode($segments[2]);
        if (!is_array($header) || !is_array($payload)) {
            throw new AuthRejectedException('OIDC id_token 解码失败');
        }

        $alg = isset($header['alg']) ? strtoupper((string)$header['alg']) : '';
        $signingInput = $segments[0] . '.' . $segments[1];
        $signatureVerified = false;
        if ((string)$this->config['jwsPublicKey'] !== '') {
            if ($alg !== 'RS256') {
                throw new AuthRejectedException('OIDC id_token 签名算法不匹配: ' . $alg);
            }
            $verified = openssl_verify($signingInput, $signature, (string)$this->config['jwsPublicKey'], OPENSSL_ALGO_SHA256);
            if ($verified !== 1) {
                throw new AuthRejectedException('OIDC id_token RS256 验签失败');
            }
            $signatureVerified = true;
        } elseif (!empty($this->config['allowHs256']) && (string)$this->config['clientSecret'] !== '') {
            if ($alg !== 'HS256') {
                throw new AuthRejectedException('OIDC id_token 签名算法不匹配: ' . $alg);
            }
            $expectedSig = hash_hmac('sha256', $signingInput, (string)$this->config['clientSecret'], true);
            if (!hash_equals($expectedSig, $signature)) {
                throw new AuthRejectedException('OIDC id_token HS256 验签失败');
            }
            $signatureVerified = true;
        }
        if (!$signatureVerified) {
            throw new AuthRejectedException('OIDC id_token 未配置有效的签名校验密钥，拒绝接受未验签令牌');
        }

        $skew = max(0, (int)$this->config['clockSkewSeconds']);
        if (!isset($payload['sub']) || !is_string($payload['sub']) || trim($payload['sub']) === '') {
            throw new AuthRejectedException('OIDC id_token 缺少有效的 sub 声明');
        }
        $expectedIssuer = trim((string)$this->config['issuer']);
        if ($expectedIssuer === '') {
            throw new AuthRejectedException('OIDC 必须配置 issuer 以校验 id_token');
        }
        if (!isset($payload['iss']) || !is_string($payload['iss']) || !hash_equals($expectedIssuer, $payload['iss'])) {
            throw new AuthRejectedException('OIDC id_token issuer 不匹配');
        }
        if (!array_key_exists('aud', $payload)) {
            throw new AuthRejectedException('OIDC id_token 缺少 aud 声明');
        }
        $aud = is_array($payload['aud']) ? $payload['aud'] : [(string)$payload['aud']];
        if (!in_array((string)$this->config['clientId'], array_map('strval', $aud), true)) {
            throw new AuthRejectedException('OIDC id_token audience 不匹配');
        }
        if (!isset($payload['exp']) || (!is_int($payload['exp']) && !is_float($payload['exp']) && !(is_string($payload['exp']) && ctype_digit($payload['exp'])))) {
            throw new AuthRejectedException('OIDC id_token 缺少有效的 exp 声明');
        }
        if (((int)$payload['exp'] + $skew) < $now) {
            throw new AuthRejectedException('OIDC id_token 已过期');
        }
        if (array_key_exists('nbf', $payload)) {
            if (!is_int($payload['nbf']) && !is_float($payload['nbf']) && !(is_string($payload['nbf']) && ctype_digit($payload['nbf']))) {
                throw new AuthRejectedException('OIDC id_token nbf 声明格式无效');
            }
            if (((int)$payload['nbf'] - $skew) > $now) {
                throw new AuthRejectedException('OIDC id_token 尚未生效');
            }
        }
        if ($expectedNonce !== '') {
            if (!isset($payload['nonce']) || !is_string($payload['nonce']) || !hash_equals($expectedNonce, $payload['nonce'])) {
                throw new AuthRejectedException('OIDC id_token nonce 校验失败');
            }
        }

        return $payload;
    }

    private function resolveUser(array $claims)
    {
        $subKey = (string)$this->config['subjectClaim'];
        $subject = isset($claims[$subKey]) ? trim((string)$claims[$subKey]) : '';
        if ($subject === '' && isset($claims['sub'])) {
            $subject = trim((string)$claims['sub']);
        }
        if ($subject === '') {
            throw new AuthRejectedException('SSO 响应缺少用户唯一标识');
        }

        $userKey = (string)$this->config['usernameClaim'];
        $nickKey = (string)$this->config['nicknameClaim'];
        $emailKey = (string)$this->config['emailClaim'];

        $email = isset($claims[$emailKey]) ? trim((string)$claims[$emailKey]) : '';
        $username = isset($claims[$userKey]) ? trim((string)$claims[$userKey]) : '';
        if ($username === '' && $email !== '') {
            $username = $email;
        }
        if ($username === '') {
            $username = (string)$this->config['provider'] . '_' . substr(hash('sha256', $subject), 0, 16);
        }
        $nickname = isset($claims[$nickKey]) && trim((string)$claims[$nickKey]) !== ''
            ? trim((string)$claims[$nickKey])
            : $username;

        $profile = [
            'id' => $subject,
            'username' => $username,
            'user_name' => $username,
            'nickname' => $nickname,
            'email' => $email,
            'roles' => isset($claims['roles']) && is_array($claims['roles']) ? array_values($claims['roles']) : [],
        ];

        if ($this->users !== null) {
            $persisted = $this->users->upsertExternalUser((string)$this->config['provider'], $subject, $profile);
            if ((int)(isset($persisted['status']) ? $persisted['status'] : 0) !== 1) {
                throw new AuthRejectedException('当前账号已被禁用，请联系管理员');
            }
            $this->users->touchLastLogin($persisted['id'], date('Y-m-d H:i:s', (int)call_user_func($this->clock)));
            unset($persisted['password_hash']);
            return $persisted;
        }

        return $profile;
    }

    private function httpRequest($method, $url, array $headers, $body)
    {
        if ($this->httpClient !== null) {
            $res = call_user_func($this->httpClient, strtoupper((string)$method), (string)$url, $headers, (string)$body);
            if (!is_array($res) || !isset($res['status'])) {
                throw new \RuntimeException('OidcAuthAdapter httpClient must return [status => int, body => string].');
            }
            return [
                'status' => (int)$res['status'],
                'body' => isset($res['body']) ? (string)$res['body'] : '',
            ];
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP cURL extension is required for OidcAuthAdapter.');
        }
        $ch = curl_init((string)$url);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for OidcAuthAdapter.');
        }
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper((string)$method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        if (strtoupper((string)$method) === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$body);
        }
        $responseBody = curl_exec($ch);
        $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($responseBody === false) {
            throw new \RuntimeException('OIDC HTTP request failed: ' . $error);
        }
        return [
            'status' => $statusCode,
            'body' => (string)$responseBody,
        ];
    }

    private static function randomHex($bytes)
    {
        try {
            return bin2hex(random_bytes((int)$bytes));
        } catch (\Exception $e) {
            return substr(hash('sha256', uniqid((string)mt_rand(), true)), 0, (int)$bytes * 2);
        }
    }

    private static function base64UrlEncode($data)
    {
        return rtrim(strtr(base64_encode((string)$data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode($data)
    {
        $remainder = strlen((string)$data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr((string)$data, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : '';
    }
}
