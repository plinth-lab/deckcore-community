<?php

namespace Plinth\DeckCore\Core\Access;

use Plinth\DeckCore\Core\Resource\ResourceDefinition;

/**
 * Code-first menu & semantic capability catalog.
 *
 * Compiles ResourceDefinition objects or plain page descriptors into:
 *   1) A hierarchical menu tree (no manual URL entry in external admin tables),
 *   2) Semantic page capabilities (view / write / export + custom actions),
 *   3) Deterministic route-to-capability matching for HTTP authorization,
 *   4) A stable SHA-256 catalogHash() for Hub-Spoke federation sync.
 */
class AccessCatalog
{
    /** @var array<string, array> */
    private $pages = [];
    /** @var array */
    private $routeRules = [];
    /** @var array<string,array> */
    private $capabilityGroups = [];

    /**
     * Register API capabilities without creating navigation pages or routes.
     *
     * @param string $groupKey
     * @param string $title
     * @param array $capabilities Fully qualified capability strings, e.g. users:manage.
     * @return $this
     * @throws \InvalidArgumentException When the group or a capability is invalid.
     */
    public function registerCapabilityGroup($groupKey, $title, array $capabilities)
    {
        if (!is_string($groupKey) || trim($groupKey) === '' || !is_string($title)) {
            throw new \InvalidArgumentException('Capability group requires a key and title.');
        }
        $normalized = [];
        foreach ($capabilities as $capability) {
            if (!is_string($capability) || trim($capability) === '') {
                throw new \InvalidArgumentException('Capability must be a non-empty string.');
            }
            $normalized[] = trim($capability);
        }
        $key = trim($groupKey);
        $this->capabilityGroups[$key] = [
            'groupKey' => $key,
            'title' => trim($title) !== '' ? trim($title) : $key,
            'capabilities' => array_values(array_unique($normalized)),
        ];
        return $this;
    }

    /** @return array Capability-only groups in registration order. */
    public function capabilityGroups()
    {
        return array_values($this->capabilityGroups);
    }

    /**
     * Register a ResourceDefinition into the catalog.
     *
     * @param ResourceDefinition $definition
     * @param array $extraCapabilities Optional extra capability names (e.g. ['approve', 'refund'])
     * @return $this
     */
    public function addResource(ResourceDefinition $definition, array $extraCapabilities = [])
    {
        $menu = $definition->menu();
        $pageKey = isset($menu['id']) && trim((string) $menu['id']) !== ''
            ? trim((string) $menu['id'])
            : $definition->featureKey();
        $apiBase = $definition->apiBase();
        return $this->addPage([
            'pageKey' => $pageKey,
            'title' => isset($menu['label']) ? (string) $menu['label'] : $pageKey,
            'groupId' => isset($menu['groupId']) ? (string) $menu['groupId'] : 'default',
            'groupName' => isset($menu['groupName']) ? (string) $menu['groupName'] : '系统管理',
            'groupIcon' => isset($menu['groupIcon']) ? (string) $menu['groupIcon'] : 'folder',
            'icon' => isset($menu['icon']) ? (string) $menu['icon'] : 'file',
            'path' => isset($menu['path']) ? (string) $menu['path'] : '',
            'schemaApi' => isset($menu['schemaApi']) ? (string) $menu['schemaApi'] : ($apiBase !== '' ? $apiBase
                . '/schema' : ''),
            'apiPrefix' => $apiBase,
            'capabilities' => array_values(array_unique(array_merge(['view', 'write', 'export'], $extraCapabilities))),
        ]);
    }

    /**
     * Register a plain page descriptor into the catalog.
     *
     * @param array $page Keys: pageKey (required), title, groupId, groupName, path, schemaApi, apiPrefix,
     * capabilities, dataDimensions
     * @return $this
     */
    public function addPage(array $page)
    {
        $pageKey = isset($page['pageKey']) ? trim((string) $page['pageKey']) : '';
        if ($pageKey === '') {
            throw new \InvalidArgumentException('AccessCatalog page requires non-empty pageKey.');
        }
        $capabilities = isset($page['capabilities']) && is_array($page['capabilities']) && !empty($page['capabilities'])
            ? array_values(array_unique(array_map('strval', $page['capabilities'])))
            : ['view', 'write', 'export'];

        $apiPrefix = isset($page['apiPrefix']) ? rtrim(trim((string) $page['apiPrefix']), '/') : '';
        $entryPath = isset($page['path']) ? '/' . trim((string) $page['path'], '/') : '';
        if ($entryPath === '/') {
            $entryPath = '';
        }

        $normalized = [
            'pageKey' => $pageKey,
            'title' => isset($page['title']) && trim((string) $page['title']) !== '' ? trim(
                (string) $page['title']) : $pageKey,
            'groupId' => isset($page['groupId']) && trim((string) $page['groupId']) !== '' ? trim(
                (string) $page['groupId']) : 'default',
            'groupName' => isset($page['groupName']) && trim((string) $page['groupName']) !== '' ? trim(
                (string) $page['groupName']) : '系统管理',
            'groupIcon' => isset($page['groupIcon']) ? (string) $page['groupIcon'] : 'folder',
            'icon' => isset($page['icon']) ? (string) $page['icon'] : 'file',
            'path' => $entryPath,
            'schemaApi' => isset($page['schemaApi']) ? (string) $page['schemaApi'] : ($apiPrefix !== ''
                ? $apiPrefix . '/schema' : ''),
            'apiPrefix' => $apiPrefix,
            'capabilities' => $capabilities,
            'dataDimensions' => isset($page['dataDimensions']) && is_array($page['dataDimensions']) ? array_values(
                $page['dataDimensions']) : [],
        ];

        $this->pages[$pageKey] = $normalized;
        $this->removePageStandardRoutes($pageKey);
        $this->registerStandardPageRoutes($normalized);
        return $this;
    }

    /**
     * Register an explicit route-to-capability rule (e.g. POST /api/flowdesk/orders/refund => orders:refund).
     * Later registrations for the same method + path replace earlier rules so callers can tighten routes.
     *
     * @param string|array $methods HTTP method(s) or '*'
     * @param string $path Exact path or prefix ending with '/*'
     * @param string $capability Semantic capability string e.g. 'orders:write'
     * @return $this
     */
    public function addRouteRule($methods, $path, $capability)
    {
        return $this->addRouteRuleInternal($methods, $path, $capability, null);
    }

    /**
     * Resolve an incoming HTTP path + method to its required semantic capability, or null if unmatched.
     *
     * @param string $path
     * @param string $method
     * @return string|null
     */
    public function matchRoute($path, $method = 'GET')
    {
        $parsedPath = parse_url((string) $path, PHP_URL_PATH);
        $normPath = '/' . ltrim(trim($parsedPath !== null && $parsedPath !== false ? (string) $parsedPath : ''), '/');
        $normMethod = strtoupper(trim((string) $method) ?: 'GET');

        // Exact matches first (prefer specific method over '*', later registration wins on tie)
        $exactMatch = null;
        $exactSpecific = false;
        foreach ($this->routeRules as $rule) {
            if (substr($rule['path'], -2) === '/*' || $rule['path'] !== $normPath) {
                continue;
            }
            $isMethodExact = in_array($normMethod, $rule['methods'], true);
            $isWildcardMethod = in_array('*', $rule['methods'], true);
            if (!$isMethodExact && !$isWildcardMethod) {
                continue;
            }
            if ($isMethodExact || !$exactSpecific) {
                $exactMatch = $rule['capability'];
                $exactSpecific = $isMethodExact;
            }
        }
        if ($exactMatch !== null) {
            return $exactMatch;
        }

        // Wildcard prefix matches: longest (most specific) prefix wins; specific method beats '*'
        $bestMatch = null;
        $bestLen = -1;
        $bestSpecific = false;
        foreach ($this->routeRules as $rule) {
            if (substr($rule['path'], -2) !== '/*') {
                continue;
            }
            $isMethodExact = in_array($normMethod, $rule['methods'], true);
            $isWildcardMethod = in_array('*', $rule['methods'], true);
            if (!$isMethodExact && !$isWildcardMethod) {
                continue;
            }
            $prefix = substr($rule['path'], 0, -1);
            if (strpos($normPath, $prefix) !== 0) {
                continue;
            }
            $len = strlen($prefix);
            if ($len > $bestLen || ($len === $bestLen && ($isMethodExact || !$bestSpecific))) {
                $bestLen = $len;
                $bestMatch = $rule['capability'];
                $bestSpecific = $isMethodExact;
            }
        }
        return $bestMatch;
    }

    /** @return array<string, array> */
    public function pages()
    {
        return $this->pages;
    }

    /** @return array Grouped menu tree compatible with AdminRuntime. */
    public function menuTree()
    {
        $groups = [];
        foreach ($this->pages as $page) {
            $gid = $page['groupId'];
            if (!isset($groups[$gid])) {
                $groups[$gid] = [
                    'id' => $gid,
                    'label' => $page['groupName'],
                    'icon' => $page['groupIcon'],
                    'children' => [],
                ];
            }
            $groups[$gid]['children'][] = [
                'id' => $page['pageKey'],
                'pageKey' => $page['pageKey'],
                'label' => $page['title'],
                'icon' => $page['icon'],
                'path' => $page['path'],
                'schemaApi' => $page['schemaApi'],
            ];
        }
        return array_values($groups);
    }

    /** @return array Serializable catalog payload for UI & Hub-Spoke federation reporting. */
    public function toArray()
    {
        return [
            'pages' => array_values($this->pages),
            'menus' => $this->menuTree(),
            'capabilityGroups' => $this->capabilityGroups(),
            'hash' => $this->catalogHash(),
        ];
    }

    /** @return string Deterministic SHA-256 hash of pages and route rules. */
    public function catalogHash()
    {
        $payload = ['pages' => array_values($this->pages), 'routes' => $this->routeRules];
        if (!empty($this->capabilityGroups)) {
            $payload['capabilityGroups'] = $this->capabilityGroups();
        }
        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array $page
     * @return void
     */
    private function registerStandardPageRoutes(array $page)
    {
        $key = $page['pageKey'];
        if ($page['path'] !== '') {
            $this->addRouteRuleInternal('GET', $page['path'], $key . ':view', $key);
        }
        if ($page['schemaApi'] !== '') {
            $this->addRouteRuleInternal('GET', $page['schemaApi'], $key . ':view', $key);
        }
        $prefix = $page['apiPrefix'];
        if ($prefix === '') {
            return;
        }
        // Read endpoints follow :view
        foreach (['/schema', '/data', '/record', '/fieldOptions', '/options', '/appOptions'] as $readSuffix) {
            $this->addRouteRuleInternal(['GET', 'POST'], $prefix . $readSuffix, $key . ':view', $key);
        }
        // Export follows :export
        $this->addRouteRuleInternal(['GET', 'POST'], $prefix . '/export', $key . ':export', $key);
        // Write endpoints follow :write
        foreach (['/save', '/deleteRow', '/inlineEdit', '/uploadField', '/batch'] as $writeSuffix) {
            $this->addRouteRuleInternal(['POST', 'PUT', 'DELETE'], $prefix . $writeSuffix, $key . ':write', $key);
        }
    }

    /**
     * @param string $pageKey
     * @return void
     */
    private function removePageStandardRoutes($pageKey)
    {
        $kept = [];
        foreach ($this->routeRules as $rule) {
            if (isset($rule['ownerPageKey']) && $rule['ownerPageKey'] === $pageKey) {
                continue;
            }
            $kept[] = $rule;
        }
        $this->routeRules = $kept;
    }

    /**
     * @param string|array $methods
     * @param string $path
     * @param string $capability
     * @param string|null $ownerPageKey
     * @return $this
     */
    private function addRouteRuleInternal($methods, $path, $capability, $ownerPageKey = null)
    {
        $methodList = is_array($methods) ? $methods : [$methods];
        $normMethods = [];
        foreach ($methodList as $m) {
            if (!is_string($m) && !is_int($m) && !is_float($m)) {
                throw new \InvalidArgumentException('AccessCatalog route method must be a scalar string.');
            }
            $upper = strtoupper(trim((string) $m));
            if ($upper !== '' && !in_array($upper, $normMethods, true)) {
                $normMethods[] = $upper;
            }
        }
        if (empty($normMethods)) {
            throw new \InvalidArgumentException('AccessCatalog route rule requires at least one HTTP method.');
        }
        if (!is_string($path) && !is_int($path) && !is_float($path)) {
            throw new \InvalidArgumentException('AccessCatalog route path must be a scalar string.');
        }
        if (!is_string($capability) && !is_int($capability) && !is_float($capability)) {
            throw new \InvalidArgumentException('AccessCatalog route capability must be a scalar string.');
        }
        $normPath = '/' . ltrim(trim((string) $path), '/');
        $normCap = trim((string) $capability);
        if ($normCap === '') {
            throw new \InvalidArgumentException('AccessCatalog route capability must be non-empty.');
        }

        // Remove overlapping method+path entries from existing rules so the latest registration cleanly overrides them.
        $updated = [];
        foreach ($this->routeRules as $existing) {
            if ($existing['path'] === $normPath) {
                $remainingMethods = [];
                foreach ($existing['methods'] as $em) {
                    if (!in_array($em, $normMethods, true)) {
                        $remainingMethods[] = $em;
                    }
                }
                if (empty($remainingMethods)) {
                    continue;
                }
                $existing['methods'] = $remainingMethods;
            }
            $updated[] = $existing;
        }
        $updated[] = [
            'methods' => $normMethods,
            'path' => $normPath,
            'capability' => $normCap,
            'ownerPageKey' => $ownerPageKey,
        ];
        $this->routeRules = $updated;
        return $this;
    }
}
