<?php

namespace Plinth\DeckCore\Core\Access;

/**
 * Forward & reverse permission auditor.
 *
 * - Forward (inspectSubject): given one account, show visible menu tree, per-page
 *   capabilities (view/write/export), dataScope, and exact hit sources.
 * - Reverse by capability (findSubjectsWithCapability): given a sensitive page or
 *   action (e.g. 'pay_conf:write'), list every account holding it and why.
 * - Reverse by data scope (findSubjectsWithScopeValue): given a dimension & value
 *   (e.g. 'tenant_id', 't1'), list every account whose dataScope permits it.
 */
class PermissionInspectorService
{
    /** @var AccessPolicyRepositoryInterface */
    private $repo;
    /** @var AccessCatalog */
    private $catalog;
    /** @var AccessDecisionService */
    private $decision;

    /**
     * @param AccessPolicyRepositoryInterface $repo
     * @param AccessCatalog $catalog
     * @param AccessDecisionService $decision
     * @return void
     */
    public function __construct(
        AccessPolicyRepositoryInterface $repo,
        AccessCatalog $catalog,
        AccessDecisionService $decision
    ) {
        $this->repo = $repo;
        $this->catalog = $catalog;
        $this->decision = $decision;
    }

    /**
     * Forward audit: full effective permissions for one subject.
     *
     * @param string $subjectKey
     * @param string $nodeKey
     * @return array
     */
    public function inspectSubject($subjectKey, $nodeKey = 'default')
    {
        $eval = $this->decision->evaluate($subjectKey, $nodeKey);
        $isLegacy = ($eval['authMode'] === 'legacy_auc');
        $pageSummary = [];
        foreach ($this->catalog->pages() as $pageKey => $page) {
            $caps = [];
            $includePage = false;
            foreach ($page['capabilities'] as $action) {
                $fullCap = $pageKey . ':' . $action;
                $explained = AccessDecisionService::explainCapability($eval, $fullCap);
                if (!empty($explained['matchedDenies'])) {
                    $explained['decisionState'] = 'denied';
                    $explained['legacyDelegated'] = false;
                    if ($isLegacy) {
                        $includePage = true;
                    }
                } elseif ($isLegacy) {
                    $explained['decisionState'] = 'legacy_delegated';
                    $explained['legacyDelegated'] = true;
                } elseif ($explained['allowed']) {
                    $explained['decisionState'] = 'allowed';
                    $explained['legacyDelegated'] = false;
                    $includePage = true;
                } else {
                    $explained['decisionState'] = 'denied';
                    $explained['legacyDelegated'] = false;
                }
                $caps[$action] = $explained;
            }
            if ($includePage) {
                $pageSummary[] = [
                    'pageKey' => $pageKey,
                    'title' => $page['title'],
                    'groupId' => $page['groupId'],
                    'groupName' => $page['groupName'],
                    'capabilities' => $caps,
                ];
            }
        }

        $groups = [];
        foreach ($this->catalog->capabilityGroups() as $group) {
            $caps = [];
            foreach ($group['capabilities'] as $capability) {
                $explained = AccessDecisionService::explainCapability($eval, $capability);
                $denied = !empty($explained['matchedDenies']);
                $delegated = $isLegacy && !$denied;
                // Legacy authorization is dynamic; never report a static grant as an effective allow.
                $explained['allowed'] = !$delegated && $explained['allowed'];
                $explained['legacyDelegated'] = $delegated;
                $explained['reason'] = $denied ? 'explicit_deny'
                    : ($delegated ? 'legacy_delegated' : ($explained['allowed'] ? 'matched_grant' : 'no_grant'));
                $caps[$capability] = $explained;
            }
            $group['capabilities'] = $caps;
            $groups[] = $group;
        }

        return [
            'subjectKey' => $eval['subjectKey'],
            'nodeKey' => $eval['nodeKey'],
            'authMode' => $eval['authMode'],
            'auditCoverage' => $isLegacy ? 'legacy_delegated' : 'complete',
            'auditWarning' => $isLegacy
                ? '该账号处于 legacy_auc 回退模式，实际路由授权由旧鉴权回'
                . '调决定（仅 extra_denies 强制生效），RBAC 能力矩阵不包含 le'
                . 'gacy 动态授权结果'
                : '',
            'roles' => $eval['roles'],
            'dataScope' => $eval['dataScope'],
            'policyRevision' => $eval['policyRevision'],
            'visibleMenus' => $this->decision->filterMenuTree($subjectKey, null, $nodeKey),
            'pages' => $pageSummary,
            'capabilityGroups' => $groups,
        ];
    }

    /**
     * Reverse audit: list all subjects that hold a specific capability (e.g. 'orders:export').
     * Note: legacy_auc subjects whose effective access depends on legacy fallback are reported separately
     * via findLegacyDelegatedSubjectsForCapability().
     *
     * @param string $capability
     * @param string $nodeKey
     * @return array
     */
    public function findSubjectsWithCapability($capability, $nodeKey = 'default')
    {
        $capability = trim((string) $capability);
        if ($capability === '') {
            return [];
        }
        $matches = [];
        foreach ($this->repo->listSubjectAccess($nodeKey) as $binding) {
            $subjectKey = (string) $binding['subject_key'];
            $eval = $this->decision->evaluate($subjectKey, $nodeKey);
            if ($eval['authMode'] === 'legacy_auc') {
                continue;
            }
            $explained = AccessDecisionService::explainCapability($eval, $capability);
            if ($explained['allowed']) {
                $matches[] = [
                    'subjectKey' => $subjectKey,
                    'authMode' => $eval['authMode'],
                    'roles' => $eval['roles'],
                    'matchedGrants' => $explained['matchedGrants'],
                ];
            }
        }
        return $matches;
    }

    /**
     * Reverse audit companion: list legacy_auc subjects not explicitly denied for a capability,
     * making audit coverage limits explicit instead of silently reporting them as unauthorized.
     *
     * @param string $capability
     * @param string $nodeKey
     * @return array
     */
    public function findLegacyDelegatedSubjectsForCapability($capability, $nodeKey = 'default')
    {
        $capability = trim((string) $capability);
        if ($capability === '') {
            return [];
        }
        $delegated = [];
        foreach ($this->repo->listSubjectAccess($nodeKey) as $binding) {
            $subjectKey = (string) $binding['subject_key'];
            $eval = $this->decision->evaluate($subjectKey, $nodeKey);
            if ($eval['authMode'] !== 'legacy_auc') {
                continue;
            }
            if (AccessDecisionService::isExplicitlyDenied($eval, $capability)) {
                continue;
            }
            $delegated[] = [
                'subjectKey' => $subjectKey,
                'authMode' => 'legacy_auc',
                'decisionState' => 'legacy_delegated',
                'roles' => $eval['roles'],
            ];
        }
        return $delegated;
    }

    /**
     * Reverse audit: list all subjects whose data_scope grants access to a dimension value.
     *
     * Supports both flat value lists (`['t1', 't2']`, `['*']`) and structured mode specs
     * (`['mode' => 'all']`, `['mode' => 'allow', 'values' => [...]]`, `['mode' => 'deny', 'deny_values' => [...]]`).
     *
     * @param string $dimension
     * @param string $value
     * @param string $nodeKey
     * @return array
     */
    public function findSubjectsWithScopeValue($dimension, $value, $nodeKey = 'default')
    {
        $dimension = trim((string) $dimension);
        $value = trim((string) $value);
        if ($dimension === '' || $value === '') {
            return [];
        }
        $matches = [];
        foreach ($this->repo->listSubjectAccess($nodeKey) as $binding) {
            $scope = isset($binding['data_scope']) && is_array($binding['data_scope']) ? $binding['data_scope'] : [];
            if (!array_key_exists($dimension, $scope)) {
                continue;
            }
            if (self::scopeAllowsValue($scope[$dimension], $value)) {
                $matches[] = [
                    'subjectKey' => (string) $binding['subject_key'],
                    'authMode' => (string) $binding['auth_mode'],
                    'roles' => $binding['roles'],
                    'scopeRule' => $scope[$dimension],
                ];
            }
        }
        return $matches;
    }

    /**
     * @param string $rule
     * @param string $target
     * @return array
     */
    private static function scopeAllowsValue($rule, $target)
    {
        if ($rule === '*' || $rule === true) {
            return true;
        }
        if (!is_array($rule)) {
            return (string) $rule === $target;
        }
        if (isset($rule['mode'])) {
            $mode = strtolower(trim((string) $rule['mode']));
            $denyValues = isset($rule['deny_values']) && is_array($rule['deny_values'])
                ? array_map('strval', $rule['deny_values'])
                : [];
            if (in_array($target, $denyValues, true)) {
                return false;
            }
            if ($mode === 'all' || $mode === 'deny') {
                return true;
            }
            $values = isset($rule['values']) && is_array($rule['values']) ? array_map('strval', $rule['values']) : [];
            return in_array('*', $values, true) || in_array($target, $values, true);
        }
        $list = array_map('strval', $rule);
        return in_array('*', $list, true) || in_array($target, $list, true);
    }
}
