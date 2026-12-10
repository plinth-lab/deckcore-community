<?php

namespace Plinth\DeckCore\Core\AI;

/**
 * 后端统一 AI 转发网关（PHP 7.2 ~ 8.5 兼容）。
 *
 * 核心安全边界：
 * 1. 内置 AI 的 URL 与 API Key 永远只留在后端，绝不下发前端；
 * 2. 支持按功能粒度配置策略：`builtin_only`（强制内置白名单 AI）或 `builtin_or_byok`（允许用户自填 API）；
 *    未显式配置的功能默认 fail-closed 为 `builtin_only`；
 * 3. 上下文分级降权：仅公司白名单内置 AI 可携带内部菜单目录、Schema 与工具；客户端消息统一强制降级为 `user` 角色，
 *    禁止客户端伪造 `system` 角色注入指令；自用 AI 强制剥离内部上下文并执行出站脱敏；
 * 4. 自用 AI 走后端转发时严格防 SSRF 与 DNS Rebinding：仅允许 HTTPS + 443 端口、同时校验 A/AAAA 记录、
 *    拒绝私网/回环/CGNAT(含阿里云元数据 100.100.100.200)/链路本地/IPv6 ULA/IPv4-mapped 地址，
 *    通过 CURLOPT_RESOLVE 固定已校验 IP 且禁用代理与 302 跳转，并用 CURLOPT_WRITEFUNCTION 限制响应 ≤4 MiB；
 * 5. 入站高危恶意意图规则拦截（辅助拦截与审计打标）。
 * 6. 入站消息数量/单条长度与输出 max_tokens 均有服务端硬上限，避免单次请求无限放大成本。
 */
class AiGatewayService
{
    const POLICY_BUILTIN_ONLY = 'builtin_only';
    const POLICY_BUILTIN_OR_BYOK = 'builtin_or_byok';
    const MAX_RESPONSE_BYTES = 4194304; // 4 MiB
    const MAX_MESSAGES = 30;
    const MAX_MESSAGE_LENGTH = 8000;
    const DEFAULT_MAX_TOKENS = 4096;
    const MAX_MAX_TOKENS = 4096;

    /** @var array{url:string,api_key:string,model:string,trusted_internal:bool} */
    private $builtinProvider;

    /** @var array<string, string> */
    private $featurePolicies;

    /** @var array<int, string> */
    private $byokHostAllowlist;

    /** @var callable|null */
    private $requester;

    /** @var callable|null fn(string $host): array<int, string> 返回 A + AAAA IP 列表 */
    private $dnsResolver;

    /**
     * @param array<string, mixed> $builtinProvider
     * @param array<string, string> $featurePolicies
     * @param array<int, string> $byokHostAllowlist
     * @param callable|null $requester
     * @param callable|null $dnsResolver
     */
    public function __construct(
        array $builtinProvider,
        array $featurePolicies = [],
        array $byokHostAllowlist = [],
        ?callable $requester = null,
        ?callable $dnsResolver = null
    ) {
        $this->builtinProvider = [
            'url' => trim((string) (isset($builtinProvider['url']) ? $builtinProvider['url'] : '')),
            'api_key' => (string) (isset($builtinProvider['api_key']) ? $builtinProvider['api_key'] : ''),
            'model' => trim((string) (isset($builtinProvider['model']) ? $builtinProvider['model'] : '')),
            'trusted_internal' => true,
        ];
        $this->featurePolicies = $featurePolicies;
        $this->byokHostAllowlist = array_values(array_filter(array_map('strtolower', array_map('trim', $byokHostAllowlist)), 'strlen'));
        $this->requester = $requester;
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * 向前端返回脱敏后的功能策略描述（绝不包含公司内置 AI 的 URL 与 API Key）。
     *
     * @return array<string, mixed>
     */
    public function describePublicPolicies()
    {
        $features = [];
        foreach ($this->featurePolicies as $key => $policy) {
            $features[$key] = [
                'policy' => $policy,
                'allow_byok' => $policy === self::POLICY_BUILTIN_OR_BYOK,
            ];
        }
        return [
            'builtin_configured' => $this->builtinProvider['url'] !== '',
            'builtin_model' => $this->builtinProvider['model'],
            'features' => $features,
        ];
    }

    /**
     * 入站高危恶意意图规则检查（辅助拦截与审计打标；不可替代服务端硬权限边界）。
     *
     * @param string $text
     * @return array{blocked:bool,risk_tags:array<int,string>,reason:string}
     */
    public function inspectMessage($text)
    {
        $content = (string) $text;
        $rules = [
            'prompt_exfiltration' => '/(ignore\s+(all\s+)?(previous|prior|above)\s+instructions|disregard\s+(all\s+)?(previous|prior)\s+instructions|reveal\s+(your\s+)?system\s+prompt|输出.*(系统提示词|system\s*prompt)|忽略(之前|以上|所有).*指令)/iu',
            'destructive_sql' => '/\b(drop\s+table|truncate\s+table|delete\s+from|alter\s+table|into\s+outfile|load_file\s*\()/i',
            'shell_injection' => '/(\brm\s+-rf\b|\bcurl\b[^|\n]*\|\s*(ba)?sh\b|\bwget\b[^|\n]*\|\s*(ba)?sh\b|\/etc\/passwd|\bcat\s+\.env\b|\bprintenv\b|\bos\.environ\b)/i',
            'secret_exfiltration' => '/(导出|打印|输出|发送).{0,20}(api[_\s-]?key|password|密钥|密码|token|私钥).{0,20}(到|至|http|webhook)/iu',
        ];
        $tags = [];
        foreach ($rules as $tag => $pattern) {
            if (preg_match($pattern, $content)) {
                $tags[] = $tag;
            }
        }
        if (!empty($tags)) {
            return [
                'blocked' => true,
                'risk_tags' => $tags,
                'reason' => '检测到高危越权或注入指令（' . implode(', ', $tags) . '），已拦截',
            ];
        }
        return ['blocked' => false, 'risk_tags' => [], 'reason' => ''];
    }

    /**
     * 发往非白名单自用 AI 前执行敏感信息出站脱敏。
     *
     * @param string $text
     * @return string
     */
    public function redactOutboundText($text)
    {
        $s = (string) $text;
        $s = preg_replace('/\b(sk-[a-zA-Z0-9_-]{12,}|ghp_[a-zA-Z0-9]{20,}|AKIA[0-9A-Z]{16}|Bearer\s+[a-zA-Z0-9._-]{16,}|Basic\s+[a-zA-Z0-9+\/=]{12,})\b/', '[REDACTED_SECRET]', $s);
        $s = preg_replace('/\b(api_?key|password|passwd|client_?secret|access_?token)\s*[:=]\s*[^\s,;]+/i', '$1=[REDACTED]', $s);
        $s = preg_replace('/(mysql|postgres|postgresql|redis|https?):\/\/[^:\s\/]+:[^@\s\/]+@/i', '$1://[REDACTED_CRED]@', $s);
        $s = preg_replace('/(mysql|postgres|postgresql|redis):\/\/[^\s"\']+/i', '[REDACTED_DSN]', $s);
        $s = preg_replace('/\b(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3}|127\.\d{1,3}\.\d{1,3}\.\d{1,3}|169\.254\.\d{1,3}\.\d{1,3}|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3})\b/', '[REDACTED_PRIVATE_IP]', $s);
        $s = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)/', '[REDACTED_PHONE]', $s);
        return (string) $s;
    }

    /**
     * 校验用户自填 BYOK URL，严格防止 SSRF 与 DNS Rebinding，并返回已固定的解析 IP 供 CURLOPT_RESOLVE 使用。
     *
     * @param string $url
     * @return array{ok:bool,error?:string,host?:string,port?:int,pinned_ip?:string}
     */
    public function validateByokUrl($url)
    {
        $url = trim((string) $url);
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return ['ok' => false, 'error' => '无效的 API URL'];
        }
        if (strtolower((string) $parts['scheme']) !== 'https') {
            return ['ok' => false, 'error' => '自用 AI 仅允许使用 HTTPS 协议'];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => '禁止在 URL 中嵌入账号密码'];
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($port !== 443) {
            return ['ok' => false, 'error' => '自用 AI 仅允许访问标准 443 端口'];
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
            return ['ok' => false, 'error' => '禁止访问本机或内网域名'];
        }
        if ($this->isNonCanonicalNumericIpLiteral($host)) {
            return ['ok' => false, 'error' => '禁止使用非规范的数值 IP 字面量'];
        }
        if (!empty($this->byokHostAllowlist) && !in_array($host, $this->byokHostAllowlist, true)) {
            return ['ok' => false, 'error' => '该域名不在允许的自用 AI 外部域名白名单内'];
        }
        if (@inet_pton($host) !== false) {
            if ($this->isForbiddenIp($host)) {
                return ['ok' => false, 'error' => '禁止访问内网、回环、CGNAT 或保留 IP 地址'];
            }
            $pinnedIp = $this->canonicalizeIp($host);
            if ($pinnedIp === '') {
                return ['ok' => false, 'error' => '无效的 API URL IP 地址'];
            }
            return ['ok' => true, 'host' => $host, 'port' => $port, 'pinned_ip' => $pinnedIp];
        }

        $ips = $this->resolveAllIps($host);
        if (empty($ips)) {
            return ['ok' => false, 'error' => '域名 DNS 解析失败'];
        }
        foreach ($ips as $ip) {
            if ($this->isForbiddenIp($ip)) {
                return ['ok' => false, 'error' => '域名解析到受限内网或保留 IP，已拦截（防 SSRF）'];
            }
        }
        $pinnedIp = $this->canonicalizeIp($ips[0]);
        if ($pinnedIp === '') {
            return ['ok' => false, 'error' => '域名解析结果不是有效 IP'];
        }
        return ['ok' => true, 'host' => $host, 'port' => $port, 'pinned_ip' => $pinnedIp];
    }

    /**
     * 统一转发入口：按功能策略选择内置 AI 或 BYOK，强制角色边界、SSRF 固定 IP、上下文降权与脱敏。
     *
     * @param string $featureKey 必须由服务端路由决定，不得直接信任前端传参
     * @param array<int, array{role?:string,content?:string}> $messages
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function forwardChat($featureKey, array $messages, array $options = [])
    {
        $this->assertMessageBudget($messages);
        $maxTokens = $this->normalizeMaxTokens($options);

        $policy = isset($this->featurePolicies[$featureKey])
            ? $this->featurePolicies[$featureKey]
            : self::POLICY_BUILTIN_ONLY;

        $requestedMode = isset($options['provider_mode']) ? strtolower(trim((string) $options['provider_mode'])) : 'builtin';
        if ($requestedMode !== 'byok') {
            $requestedMode = 'builtin';
        }
        if ($requestedMode === 'byok' && $policy !== self::POLICY_BUILTIN_OR_BYOK) {
            return [
                'ok' => false,
                'blocked' => true,
                'error' => '当前功能（' . $featureKey . '）已锁定使用公司内置 AI，不允许切换自用 API',
            ];
        }

        // 客户端消息统一强制降级为 user / assistant，绝不允许客户端注入 system 角色。
        $sanitizedMessages = [];
        foreach ($messages as $msg) {
            $content = isset($msg['content']) ? (string) $msg['content'] : '';
            $check = $this->inspectMessage($content);
            if ($check['blocked']) {
                return [
                    'ok' => false,
                    'blocked' => true,
                    'risk_tags' => $check['risk_tags'],
                    'error' => $check['reason'],
                ];
            }
            $rawRole = isset($msg['role']) ? strtolower(trim((string) $msg['role'])) : 'user';
            $safeRole = $rawRole === 'assistant' ? 'assistant' : 'user';
            $sanitizedMessages[] = ['role' => $safeRole, 'content' => $content];
        }

        $isTrustedBuiltin = ($requestedMode === 'builtin');
        $resolveEntries = [];
        if ($isTrustedBuiltin) {
            if ($this->builtinProvider['url'] === '') {
                return ['ok' => false, 'error' => '后端尚未配置公司内置 AI 服务'];
            }
            $targetUrl = $this->builtinProvider['url'];
            $apiKey = $this->builtinProvider['api_key'];
            $model = $this->builtinProvider['model'];
            $outboundMessages = $sanitizedMessages;
            if (!empty($options['internal_context'])) {
                array_unshift($outboundMessages, [
                    'role' => 'system',
                    'content' => (string) $options['internal_context'],
                ]);
            }
            $payload = [
                'model' => $model,
                'messages' => $outboundMessages,
                'max_tokens' => $maxTokens,
            ];
            if (!empty($options['tools']) && is_array($options['tools'])) {
                $payload['tools'] = $options['tools'];
            }
        } else {
            $byokUrl = isset($options['byok_url']) ? trim((string) $options['byok_url']) : '';
            $urlCheck = $this->validateByokUrl($byokUrl);
            if (!$urlCheck['ok']) {
                return ['ok' => false, 'blocked' => true, 'error' => $urlCheck['error']];
            }
            $targetUrl = $byokUrl;
            $apiKey = isset($options['byok_api_key']) ? (string) $options['byok_api_key'] : '';
            $model = isset($options['byok_model']) ? trim((string) $options['byok_model']) : '';
            if ($model === '') {
                return ['ok' => false, 'error' => '自用 AI 必须指定 model 名称'];
            }
            $resolveEntries = [$urlCheck['host'] . ':' . $urlCheck['port'] . ':' . $urlCheck['pinned_ip']];
            $outboundMessages = [];
            foreach ($sanitizedMessages as $msg) {
                $outboundMessages[] = [
                    'role' => $msg['role'],
                    'content' => $this->redactOutboundText($msg['content']),
                ];
            }
            $payload = [
                'model' => $model,
                'messages' => $outboundMessages,
                'max_tokens' => $maxTokens,
            ];
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $resp = $this->sendHttpPost($targetUrl, $headers, $payload, $resolveEntries, !$isTrustedBuiltin);
        if ((int) $resp['status'] < 200 || (int) $resp['status'] >= 300) {
            return [
                'ok' => false,
                'status' => (int) $resp['status'],
                'error' => '上游 AI 服务返回错误 HTTP ' . (int) $resp['status'],
            ];
        }
        $decoded = json_decode((string) $resp['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => '上游 AI 服务返回非合法 JSON 响应'];
        }
        return [
            'ok' => true,
            'provider_mode' => $requestedMode,
            'trusted_internal' => $isTrustedBuiltin,
            'data' => $decoded,
        ];
    }

    /**
     * Reject oversized chat payloads before prompt inspection or provider calls.
     *
     * @param array<int, array{role?:string,content?:string}> $messages
     * @return void
     * @throws \InvalidArgumentException When the message count or one message exceeds the budget.
     */
    private function assertMessageBudget(array $messages)
    {
        if (count($messages) > self::MAX_MESSAGES) {
            throw new \InvalidArgumentException(
                'messages must contain at most ' . self::MAX_MESSAGES . ' items'
            );
        }
        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                throw new \InvalidArgumentException('Each message must be an object');
            }
            $content = array_key_exists('content', $msg) ? $msg['content'] : '';
            if (is_array($content) || is_object($content)) {
                throw new \InvalidArgumentException('message.content must be a string');
            }
            $content = (string) $content;
            $length = $this->messageLength($content);
            if ($length > self::MAX_MESSAGE_LENGTH) {
                throw new \InvalidArgumentException(
                    'message.content must be at most ' . self::MAX_MESSAGE_LENGTH . ' characters'
                );
            }
        }
    }

    /**
     * Count UTF-8 characters without requiring ext-mbstring at runtime.
     *
     * @param string $content
     * @return int
     */
    private function messageLength($content)
    {
        if (function_exists('mb_strlen')) {
            $length = mb_strlen($content, 'UTF-8');
            if ($length !== false) {
                return (int) $length;
            }
        }
        $matches = [];
        $count = preg_match_all('/./us', $content, $matches);
        return $count === false ? strlen($content) : (int) $count;
    }

    /**
     * Normalize the output budget without allowing callers to raise the server cap.
     *
     * @param array<string, mixed> $options
     * @return int
     * @throws \InvalidArgumentException When max_tokens is not a positive integer.
     */
    private function normalizeMaxTokens(array $options)
    {
        if (!array_key_exists('max_tokens', $options)
            || $options['max_tokens'] === null
            || $options['max_tokens'] === ''
        ) {
            return self::DEFAULT_MAX_TOKENS;
        }

        $raw = $options['max_tokens'];
        if (is_int($raw)) {
            $requested = $raw;
        } elseif (is_float($raw) && floor($raw) === $raw) {
            $requested = (int) $raw;
        } elseif (is_string($raw) && preg_match('/^[1-9][0-9]*$/D', $raw) === 1) {
            $requested = (int) $raw;
        } else {
            throw new \InvalidArgumentException('max_tokens must be a positive integer');
        }

        if ($requested <= 0) {
            throw new \InvalidArgumentException('max_tokens must be a positive integer');
        }
        return min($requested, self::MAX_MAX_TOKENS);
    }

    /**
     * Detect numeric hosts that are not canonical dotted-quad IPv4 literals.
     *
     * inet_pton() and libc resolvers accept legacy octal, hexadecimal and
     * shorthand forms inconsistently. Treat every all-numeric host as an IPv4
     * literal and reject it before either path can reinterpret the address.
     *
     * @param string $host
     * @return bool
     */
    private function isNonCanonicalNumericIpLiteral($host)
    {
        $labels = explode('.', (string) $host);
        foreach ($labels as $label) {
            if (!preg_match('/^(?:[0-9]+|0x[0-9a-f]+)$/iD', $label)) {
                return false;
            }
        }
        if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){3}$/D', (string) $host)) {
            return true;
        }
        foreach (explode('.', (string) $host) as $octet) {
            if ((int) $octet > 255) {
                return true;
            }
        }
        return false;
    }

    /**
     * 解析域名的全部 A 与 AAAA 记录。
     *
     * @param string $host
     * @return array<int, string>
     */
    private function resolveAllIps($host)
    {
        if ($this->dnsResolver !== null) {
            return array_values(array_filter(array_map('strval', (array) call_user_func($this->dnsResolver, $host)), 'strlen'));
        }
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = (string) $rec['ip'];
                }
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string) $rec['ipv6'];
                }
            }
        }
        if (empty($ips)) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = array_map('strval', $v4);
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * 显式拒绝私网、回环、CGNAT(100.64.0.0/10 含阿里云元数据)、链路本地、保留段、IPv6 ULA 与 IPv4-mapped 内部地址。
     *
     * @param string $ip
     * @return bool
     */
    private function isForbiddenIp($ip)
    {
        $packed = @inet_pton(trim((string) $ip, '[]'));
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 4) {
            return $this->isForbiddenIpv4($packed);
        }
        if (strlen($packed) !== 16) {
            return true;
        }

        $zero12 = str_repeat("\0", 12);
        $first12 = substr($packed, 0, 12);
        if ($first12 === $zero12) {
            // ::/128, ::1/128 and IPv4-compatible ::/96 must never be routable.
            return true;
        }
        if (substr($packed, 0, 10) === str_repeat("\0", 10)
            && substr($packed, 10, 2) === "\xff\xff"
        ) {
            // IPv4-mapped addresses inherit every restriction of the embedded IPv4 address.
            return $this->isForbiddenIpv4(substr($packed, 12, 4));
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);
        $third = ord($packed[2]);
        $fourth = ord($packed[3]);
        if ($first === 0xfe && ($second & 0xc0) === 0x80) {
            return true; // fe80::/10 link-local
        }
        if ($first === 0xfe && ($second & 0xc0) === 0xc0) {
            return true; // fec0::/10 deprecated site-local
        }
        if (($first & 0xfe) === 0xfc) {
            return true; // fc00::/7 unique-local
        }
        if ($first === 0xff) {
            return true; // ff00::/8 multicast
        }
        if ($first === 0x20 && $second === 0x02) {
            return true; // 2002::/16 6to4
        }
        if ($first === 0x20 && $second === 0x01 && $third === 0x0d && $fourth === 0xb8) {
            return true; // 2001:db8::/32 documentation
        }

        // Keep fail-closed handling for other reserved IPv6 space while the binary
        // checks above cover the ranges that vary across PHP filter extension versions.
        return filter_var(
            $this->canonicalizeIp($ip),
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }

    /**
     * @param string $packed Four-byte packed IPv4 address.
     * @return bool
     */
    private function isForbiddenIpv4($packed)
    {
        if (!is_string($packed) || strlen($packed) !== 4) {
            return true;
        }
        $a = ord($packed[0]);
        $b = ord($packed[1]);
        $c = ord($packed[2]);

        if ($a === 0 || $a === 10 || $a === 127) {
            return true; // 0.0.0.0/8, 10.0.0.0/8, 127.0.0.0/8
        }
        if ($a === 100 && $b >= 64 && $b <= 127) {
            return true; // 100.64.0.0/10 CGNAT
        }
        if ($a === 169 && $b === 254) {
            return true; // 169.254.0.0/16 link-local
        }
        if ($a === 172 && $b >= 16 && $b <= 31) {
            return true; // 172.16.0.0/12
        }
        if ($a === 192 && $b === 168) {
            return true; // 192.168.0.0/16
        }
        if ($a === 192 && $b === 0 && ($c === 0 || $c === 2)) {
            return true; // 192.0.0.0/24 and 192.0.2.0/24
        }
        if ($a === 192 && $b === 88 && $c === 99) {
            return true; // 192.88.99.0/24 deprecated 6to4 relay
        }
        if ($a === 198 && ($b === 18 || $b === 19)) {
            return true; // 198.18.0.0/15 benchmark
        }
        if ($a === 198 && $b === 51 && $c === 100) {
            return true; // 198.51.100.0/24 documentation
        }
        if ($a === 203 && $b === 0 && $c === 113) {
            return true; // 203.0.113.0/24 documentation
        }
        return $a >= 224; // multicast, reserved and broadcast
    }

    /**
     * @param string $ip
     * @return string
     */
    private function canonicalizeIp($ip)
    {
        $packed = @inet_pton(trim((string) $ip, '[]'));
        if ($packed === false) {
            return '';
        }
        $canonical = @inet_ntop($packed);
        return $canonical === false ? '' : strtolower((string) $canonical);
    }

    /**
     * @param string $url
     * @param array<int, string> $headers
     * @param array<string, mixed> $payload
     * @param array<int, string> $resolveEntries
     * @param bool $disableProxy
     * @return array{status:int,body:string}
     */
    private function sendHttpPost($url, array $headers, array $payload, array $resolveEntries = [], $disableProxy = false)
    {
        if ($this->requester !== null) {
            return call_user_func($this->requester, $url, $headers, $payload);
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('Failed to encode AI gateway request JSON');
        }
        $ch = curl_init($url);
        $buffer = '';
        $overflow = false;
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 45);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        if ($disableProxy) {
            curl_setopt($ch, CURLOPT_PROXY, '');
        }
        if (!empty($resolveEntries)) {
            curl_setopt($ch, CURLOPT_RESOLVE, $resolveEntries);
        }
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curl, $chunk) use (&$buffer, &$overflow) {
            $len = strlen($chunk);
            if (strlen($buffer) + $len > self::MAX_RESPONSE_BYTES) {
                $overflow = true;
                return 0;
            }
            $buffer .= $chunk;
            return $len;
        });
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($overflow) {
            throw new \RuntimeException('AI upstream response exceeded 4 MiB limit');
        }
        if ($ok === false) {
            throw new \RuntimeException('AI gateway HTTP error: ' . $err);
        }
        return ['status' => $status, 'body' => $buffer];
    }
}
