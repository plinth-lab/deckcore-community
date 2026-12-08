<?php

namespace Plinth\DeckCore\Core\Access;

/**
 * DeckCore standalone RBAC + ABAC decision engine.
 *
 * Enforces flat roles (no nested role inheritance), single-layer extra_grants /
 * extra_denies (explicit deny ALWAYS overrides grants & wildcards), and optional
 * legacy_auc fallback for incremental migration.
 */
class AccessDecisionService
{
    /** @var AccessPolicyRepositoryInterface */
    private $repo;
    /** @var AccessCatalog */
    private $catalog;
    /** @var callable|null */
    private $legacyFallbackAuthorizer;

    /**
     * @param AccessPolicyRepositoryInterface $repo
     * @param AccessCatalog $catalog
     * @param callable|null $legacyFallbackAuthorizer Optional fn(string $subjectKey, string $path, string $method): bool
     */
    public function __construct(
        AccessPolicyRepositoryInterface $repo,
        AccessCatalog $catalog,
        ?callable $legacyFallbackAuthorizer = null
    ) {
        $this->repo = $repo;
        $this->catalog = $catalog;
        $this->legacyFallbackAuthorizer = $legacyFallbackAuthorizer;
    }

    /**
     * Evaluate a subject's full effective capabilities and hit sources.
     *
     * @param string $subjectKey
     * @param string $nodeKey
     * @return array{subjectKey:string,nodeKey:string,authMode:string,roles:array,grants:array,denies:array,sources:array,dataScope:array,policyRevision:int}
     */
    public function evaluate($subjectKey, $nodeKey = 'default')
    {
        $subjectKey = trim((string)$subjectKey);
        $binding = $subjectKey !== '' ? $this->repo->findSubjectAccess($subjectKey, $nodeKey) : null;
        if ($binding === null) {
            return [
                'subjectKey' => $subjectKey,
                'nodeKey' => (string)$nodeKey,
                'authMode' => 'flowdesk',
                'roles' => [],
                'grants' => [],
                'denies' => [],
                'sources' => [],
                'dataScope' => [],
                'policyRevision' => 0,
            ];
        }

        $roleMap = [];
        foreach ($this->repo->listRoles($nodeKey) as $role) {
            if ((int)(isset($role['status']) ? $role['status'] : 0) === 1) {
                $roleMap[$role['role_key']] = $role;
            }
        }

        $grants = [];
        $sources = [];
        foreach ($binding['roles'] as $roleKey) {
            if (!isset($roleMap[$roleKey])) {
                continue;
            }
            foreach ($roleMap[$roleKey]['permissions'] as $cap) {
                $grants[$cap] = true;
                $sources[$cap][] = 'role:' . $roleKey;
            }
        }
        // Temporary exceptions expire independently of ordinary role permissions; denies never expire here.
        $expires = isset($binding['data_scope']['extra_grants_expires_at'])
            ? (int) $binding['data_scope']['extra_grants_expires_at'] : 0;
        $extraGrants = $expires > 0 && $expires <= time() ? [] : $binding['extra_grants'];
        foreach ($extraGrants as $cap) {
            $grants[$cap] = true;
            $sources[$cap][] = 'extra_grant';
        }

        $denies = [];
        foreach ($binding['extra_denies'] as $cap) {
            $denies[$cap] = true;
            $sources[$cap][] = 'extra_deny';
        }

        return [
            'subjectKey' => $subjectKey,
            'nodeKey' => (string)$nodeKey,
            'authMode' => (string)$binding['auth_mode'],
            'roles' => $binding['roles'],
            'grants' => array_keys($grants),
            'denies' => array_keys($denies),
            'sources' => $sources,
            'dataScope' => $binding['data_scope'],
            'policyRevision' => (int)$binding['policy_revision'],
        ];
    }

    /**
     * Check whether a subject holds a semantic capability (explicit deny always wins).
     *
     * @param string $subjectKey
     * @param string $capability e.g. 'orders:write'
     * @param string $nodeKey
     * @return bool
     */
    public function can($subjectKey, $capability, $nodeKey = 'default')
    {
        $capability = trim((string)$capability);
        if ($capability === '') {
            return false;
        }
        $eval = $this->evaluate($subjectKey, $nodeKey);
        return self::matchesEvaluation($eval, $capability);
    }

    /**
     * Authorize an HTTP route using the catalog's route-to-capability mapping.
     * Explicit extra_denies ALWAYS take precedence, including in legacy_auc mode.
     *
     * @param string $subjectKey
     * @param string $path
     * @param string $method
     * @param string $nodeKey
     * @return bool
     */
    public function authorizeRoute($subjectKey, $path, $method = 'GET', $nodeKey = 'default')
    {
        $eval = $this->evaluate($subjectKey, $nodeKey);
        $capability = $this->catalog->matchRoute($path, $method);

        // Explicit deny ALWAYS wins before any legacy fallback or grant check.
        if ($capability !== null && self::isExplicitlyDenied($eval, $capability)) {
            return false;
        }
        if ($capability === null && isset($eval['denies']) && is_array($eval['denies']) && in_array('*', $eval['denies'], true)) {
            return false;
        }

        if ($eval['authMode'] === 'legacy_auc') {
            if ($this->legacyFallbackAuthorizer === null) {
                return false;
            }
            return call_user_func($this->legacyFallbackAuthorizer, (string)$subjectKey, (string)$path, strtoupper((string)$method)) === true;
        }

        if ($capability === null) {
            return false;
        }
        return self::matchesEvaluation($eval, $capability);
    }

    /**
     * Filter a menu tree so only pages the subject can :view remain visible.
     *
     * @param string $subjectKey
     * @param array|null $menus Defaults to $this->catalog->menuTree().
     * @param string $nodeKey
     * @return array
     */
    public function filterMenuTree($subjectKey, ?array $menus = null, $nodeKey = 'default')
    {
        $tree = $menus !== null ? $menus : $this->catalog->menuTree();
        $eval = $this->evaluate($subjectKey, $nodeKey);
        return $this->filterNodes($tree, $eval);
    }

    /**
     * Return the subject's data-scope configuration.
     *
     * @param string $subjectKey
     * @param string $nodeKey
     * @return array
     */
    public function dataScope($subjectKey, $nodeKey = 'default')
    {
        $eval = $this->evaluate($subjectKey, $nodeKey);
        return $eval['dataScope'];
    }

    /**
     * Check whether a capability is explicitly denied by evaluation denies.
     *
     * @param array $evaluation Output of evaluate()
     * @param string $capability
     * @return bool
     */
    public static function isExplicitlyDenied(array $evaluation, $capability)
    {
        $denies = isset($evaluation['denies']) && is_array($evaluation['denies']) ? $evaluation['denies'] : [];
        foreach ($denies as $pattern) {
            if (self::patternMatches($pattern, $capability)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pure capability matcher supporting exact match, '*', 'page:*', and '*:action'.
     * Explicit deny ALWAYS overrides any grant or wildcard.
     *
     * @param array $evaluation Output of evaluate()
     * @param string $capability
     * @return bool
     */
    public static function matchesEvaluation(array $evaluation, $capability)
    {
        if (self::isExplicitlyDenied($evaluation, $capability)) {
            return false;
        }
        $grants = isset($evaluation['grants']) && is_array($evaluation['grants']) ? $evaluation['grants'] : [];
        foreach ($grants as $pattern) {
            if (self::patternMatches($pattern, $capability)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Explain which grants/denies matched a given capability.
     *
     * @param array $evaluation
     * @param string $capability
     * @return array{allowed:bool,matchedGrants:array,matchedDenies:array}
     */
    public static function explainCapability(array $evaluation, $capability)
    {
        $sources = isset($evaluation['sources']) && is_array($evaluation['sources']) ? $evaluation['sources'] : [];
        $matchedGrants = [];
        $matchedDenies = [];
        foreach (isset($evaluation['grants']) && is_array($evaluation['grants']) ? $evaluation['grants'] : [] as $p) {
            if (self::patternMatches($p, $capability)) {
                $matchedGrants[] = ['pattern' => $p, 'sources' => isset($sources[$p]) ? $sources[$p] : []];
            }
        }
        foreach (isset($evaluation['denies']) && is_array($evaluation['denies']) ? $evaluation['denies'] : [] as $p) {
            if (self::patternMatches($p, $capability)) {
                $matchedDenies[] = ['pattern' => $p, 'sources' => isset($sources[$p]) ? $sources[$p] : []];
            }
        }
        return [
            'allowed' => empty($matchedDenies) && !empty($matchedGrants),
            'matchedGrants' => $matchedGrants,
            'matchedDenies' => $matchedDenies,
        ];
    }

    private function filterNodes(array $nodes, array $eval)
    {
        $visible = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $children = $this->filterNodes($node['children'], $eval);
                if (!empty($children)) {
                    $node['children'] = $children;
                    $visible[] = $node;
                }
                continue;
            }
            $pageKey = isset($node['pageKey']) && trim((string)$node['pageKey']) !== ''
                ? trim((string)$node['pageKey'])
                : (isset($node['id']) ? trim((string)$node['id']) : '');
            if ($pageKey !== '' && self::matchesEvaluation($eval, $pageKey . ':view')) {
                $visible[] = $node;
            }
        }
        return $visible;
    }

    private static function patternMatches($pattern, $capability)
    {
        $pattern = trim((string)$pattern);
        $capability = trim((string)$capability);
        if ($pattern === '' || $capability === '') {
            return false;
        }
        if ($pattern === '*' || $pattern === $capability) {
            return true;
        }
        $pParts = explode(':', $pattern, 2);
        $cParts = explode(':', $capability, 2);
        if (count($pParts) === 2 && count($cParts) === 2) {
            $pageMatch = ($pParts[0] === '*' || $pParts[0] === $cParts[0]);
            $actMatch = ($pParts[1] === '*' || $pParts[1] === $cParts[1]);
            return $pageMatch && $actMatch;
        }
        return false;
    }
}
