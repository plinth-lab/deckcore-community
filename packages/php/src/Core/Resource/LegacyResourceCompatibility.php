<?php

namespace Plinth\DeckCore\Core\Resource;

/**
 * Owns the legacy adminui/AUC metadata that can still be attached to a resource.
 *
 * ResourceDefinition remains the public fluent API, but the formal resource
 * compiler should not know how an old page permission is inherited by a POST
 * route or a submitted capability. Keeping that rule here makes the legacy
 * contract removable without changing standard DeckCore resource compilation.
 */
class LegacyResourceCompatibility
{
    private $permissionPaths = [];
    private $permissionExempt = false;

    /** Add one old AUC page permission path. */
    public function addPermissionPath($path)
    {
        $path = (string)$path;
        if ($path !== '') {
            $this->permissionPaths[] = $path;
        }
        return $this;
    }

    /** Set whether old page permission checks are bypassed for this resource. */
    public function setPermissionExempt($exempt)
    {
        $this->permissionExempt = (bool)$exempt;
        return $this;
    }

    /** Return the old permission paths and exemption flag for menu adapters. */
    public function menuMetadata()
    {
        $metadata = [];
        if ($this->permissionPaths) {
            $metadata['permissionPaths'] = array_values(array_unique($this->permissionPaths));
        }
        if ($this->permissionExempt) {
            $metadata['permissionExempt'] = true;
        }
        return $metadata;
    }

    /**
     * Resolve the old AUC permission for a submitted capability.
     *
     * Explicit action permissions win. Otherwise the first page permission is
     * the migration default; an exempt resource may intentionally leave it
     * empty, while a protected resource must declare one explicitly.
     *
     * @param string $permission Explicit action permission, if any.
     * @return string
     */
    public function resolveSubmittedActionPermission($permission)
    {
        $permission = trim((string)$permission);
        if ($permission !== '') {
            return $permission;
        }
        if ($this->permissionPaths) {
            return trim((string)$this->permissionPaths[0]);
        }
        if ($this->permissionExempt) {
            return '';
        }
        throw new \LogicException(
            'DeckCore submitted action requires an explicit permission or resource permissionPath.'
        );
    }

    /**
     * Compile route and submitted-action permissions for the legacy bridge.
     *
     * @param array $routes Explicit resource routes.
     * @param array $submittedActions Standard submitted capabilities.
     * @param callable $apiResolver Converts an action method to its API path.
     * @return array
     */
    public function routePermissions(array $routes, array $submittedActions, callable $apiResolver)
    {
        $permissions = [];
        foreach ($routes as $route) {
            $permission = !empty($route['permission'])
                ? (string)$route['permission']
                : ($this->permissionPaths && isset($route['method']) && $route['method'] === 'POST'
                    ? (string)$this->permissionPaths[0]
                    : '');
            if ($permission !== '') {
                $permissions['/' . ltrim($route['path'], '/')] = $permission;
            }
        }
        foreach ($submittedActions as $submittedAction) {
            if (!empty($submittedAction['permission'])) {
                $permissions[call_user_func($apiResolver, $submittedAction['method'])]
                    = $submittedAction['permission'];
            }
        }
        return $permissions;
    }
}
