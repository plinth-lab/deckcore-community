<?php

namespace Plinth\DeckCore\Core\Access;

/**
 * Persistence contract for DeckCore RBAC roles and subject access bindings.
 */
interface AccessPolicyRepositoryInterface
{
    /** @return array List of role policy records for a node. */
    public function listRoles($nodeKey = 'default');

    /** @return array|null Single role policy record or null. */
    public function findRole($roleKey, $nodeKey = 'default');

    /**
     * Create or update a role policy and return the persisted record (with incremented revision).
     *
     * @param array $role Keys: role_key, role_name, description, permissions (array), status, updated_by
     * @param string $nodeKey
     * @return array
     */
    public function saveRole(array $role, $nodeKey = 'default');

    /** @return bool */
    public function deleteRole($roleKey, $nodeKey = 'default');

    /** @return array|null Single subject access binding or null. */
    public function findSubjectAccess($subjectKey, $nodeKey = 'default');

    /** @return array List of all subject access bindings for a node. */
    public function listSubjectAccess($nodeKey = 'default');

    /**
     * Create or update a subject's RBAC & data-scope binding.
     *
     * @param string $subjectKey
     * @param array $policy Keys: auth_mode, roles, extra_grants, extra_denies, data_scope, updated_by
     * @param string $nodeKey
     * @return array
     */
    public function saveSubjectAccess($subjectKey, array $policy, $nodeKey = 'default');

    /**
     * Revoke all roles, grants, and data scopes for a subject (offboarding / one-click revoke).
     *
     * @param string $subjectKey
     * @param string $nodeKey
     * @param string $updatedBy
     * @return bool
     */
    public function revokeSubjectAccess($subjectKey, $nodeKey = 'default', $updatedBy = '');
}
