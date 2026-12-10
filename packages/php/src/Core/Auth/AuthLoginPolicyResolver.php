<?php

namespace Plinth\DeckCore\Core\Auth;

use Plinth\DeckCore\Core\Http\RequestContext;

/**
 * Resolves ordered login methods from host policies without application dependencies.
 * Exact hosts take precedence over the longest matching wildcard suffix.
 */
class AuthLoginPolicyResolver
{
    /** @var string[] */
    private $defaultMethods;

    /** @var array<string,array> */
    private $hostPolicies = [];

    /** @var string */
    private $feishuUserAgentPattern;

    /**
     * @param array $config Default methods, host policies and Feishu user agent pattern.
     * @return void
     * @throws \InvalidArgumentException When a configured policy or pattern is invalid.
     */
    public function __construct(array $config = [])
    {
        $this->defaultMethods = $this->validateMethods($config['defaultMethods'] ?? ['local']);
        $this->feishuUserAgentPattern = $config['feishuUserAgentPattern'] ?? '/\b(Lark|Feishu)\//i';
        if (!is_string($this->feishuUserAgentPattern) || $this->feishuUserAgentPattern === '') {
            throw new \InvalidArgumentException('Invalid Feishu user agent pattern');
        }
        try {
            $validPattern = @preg_match($this->feishuUserAgentPattern, '');
        } catch (\ErrorException $error) {
            throw new \InvalidArgumentException('Invalid Feishu user agent pattern', 0, $error);
        }
        if ($validPattern === false) {
            throw new \InvalidArgumentException('Invalid Feishu user agent pattern');
        }
        $policies = $config['hostPolicies'] ?? [];
        if (!is_array($policies)) {
            throw new \InvalidArgumentException('hostPolicies must be an array');
        }
        foreach ($policies as $pattern => $rule) {
            $wildcard = strpos((string) $pattern, '*.') === 0;
            $host = self::normalizeHost($wildcard ? substr($pattern, 2) : $pattern);
            if ($host === '' || strpos($host, '*') !== false || !is_array($rule)) {
                throw new \InvalidArgumentException('Invalid host login policy');
            }
            $rule['methods'] = $this->validateMethods($rule['methods'] ?? $this->defaultMethods);
            if (isset($rule['feishuInAppAuto']) && !is_bool($rule['feishuInAppAuto'])) {
                throw new \InvalidArgumentException('feishuInAppAuto must be boolean');
            }
            if (isset($rule['title']) && !is_string($rule['title'])) {
                throw new \InvalidArgumentException('Login title must be a string');
            }
            $this->hostPolicies[($wildcard ? '*.' : '') . $host] = $rule;
        }
    }

    /**
     * @param RequestContext $request Request with Host and User-Agent headers.
     * @return array Resolved host, methods, capabilities and automatic login decision.
     */
    public function resolve(RequestContext $request)
    {
        // Forwarded headers are deliberately ignored; proxy trust belongs to the host integration.
        $rawHost = $request->header('host', $request->server('HTTP_HOST', ''));
        if ($rawHost === '') {
            $origin = TrustedPublicOrigin::resolve('', $request->server());
            $rawHost = parse_url($origin, PHP_URL_HOST);
        }
        $host = self::normalizeHost($rawHost);
        $rule = $this->hostPolicies[$host] ?? null;
        if ($rule === null) {
            $longestSuffix = 0;
            foreach ($this->hostPolicies as $pattern => $candidate) {
                if (strpos($pattern, '*.') !== 0) {
                    continue;
                }
                $suffix = substr($pattern, 1);
                $length = strlen($suffix);
                if (strlen($host) > $length && substr($host, -$length) === $suffix && $length > $longestSuffix) {
                    $rule = $candidate;
                    $longestSuffix = $length;
                }
            }
        }
        $rule = $rule ?? [];
        $methods = $rule['methods'] ?? $this->defaultMethods;
        $feishuAllowed = in_array('feishu', $methods, true) || in_array('feishu_in_app', $methods, true);
        $inFeishuApp = preg_match($this->feishuUserAgentPattern, (string) $request->header('user-agent', '')) === 1;
        $auto = $feishuAllowed && $inFeishuApp && ($rule['feishuInAppAuto'] ?? true)
            ? 'feishu_in_app'
            : '';

        return [
            'host' => $host,
            'inFeishuApp' => $inFeishuApp,
            'methods' => $methods,
            'defaultMethod' => $auto !== '' ? $auto : ($methods[0] ?? ''),
            'autoTriggerMethod' => $auto,
            'feishuAllowed' => $feishuAllowed,
            'localAllowed' => in_array('local', $methods, true),
            'externalAllowed' => in_array('external', $methods, true),
            'title' => $rule['title'] ?? '',
        ];
    }

    /**
     * @param RequestContext $request Current request.
     * @param string $method Login method identifier.
     * @return bool Whether the host policy permits the method.
     */
    public function isMethodAllowed(RequestContext $request, $method)
    {
        $policy = $this->resolve($request);
        return $method === 'feishu_in_app'
            ? $policy['feishuAllowed']
            : in_array($method, $policy['methods'], true);
    }

    /**
     * @param string $rawHost Host header, optionally including a port or IPv6 brackets.
     * @return string Lowercase host without port or brackets; empty for malformed input.
     */
    public static function normalizeHost($rawHost)
    {
        if (!is_string($rawHost)) {
            return '';
        }
        $host = strtolower(trim($rawHost));
        if ($host === '' || preg_match('/[\s\/@?#\\\\]/', $host) === 1) {
            return '';
        }
        if ($host[0] === '[') {
            if (preg_match('/^\[([^\]]+)\](?::[0-9]{1,5})?$/D', $host, $matches) !== 1) {
                return '';
            }
            return filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? $matches[1] : '';
        }
        if (substr_count($host, ':') > 1) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? $host : '';
        }
        $host = preg_replace('/:[0-9]{1,5}$/D', '', $host);
        $host = rtrim($host, '.');
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        return preg_match('/^(?=.{1,253}$)' . $label . '(?:\.' . $label . ')*$/D', $host) === 1
            ? $host
            : '';
    }

    /**
     * @param mixed $methods Ordered configured method list.
     * @return string[] Validated unique methods in configuration order.
     * @throws \InvalidArgumentException When the list contains unsupported values.
     */
    private function validateMethods($methods)
    {
        if (!is_array($methods)) {
            throw new \InvalidArgumentException('Login methods must be an array');
        }
        $supported = ['external', 'local', 'feishu', 'feishu_in_app', 'oidc', 'wecom', 'dingtalk'];
        foreach ($methods as $method) {
            if (!is_string($method) || !in_array($method, $supported, true)) {
                throw new \InvalidArgumentException('Unsupported login method');
            }
        }
        return array_values(array_unique($methods));
    }
}
