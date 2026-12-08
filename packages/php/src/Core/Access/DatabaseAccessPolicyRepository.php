<?php

namespace Plinth\DeckCore\Core\Access;

use Plinth\DeckCore\Core\Support\InputGuard;
use Plinth\DeckCore\Core\Database\ConnectionInterface;

/**
 * Database-backed RBAC & subject access repository working on any ConnectionInterface.
 *
 * Guarantees:
 * - Case-sensitive node_key, role_key, and subject_key isolation (even on CI collations).
 * - Strict JSON encoding/decoding (never silently drops denies on corrupt or non-UTF-8 data).
 * - Transactional locked writes with monotonic revision increments and optimistic conflict detection.
 * - Referential protection on deleteRole() to prevent dangling role bindings.
 */
class DatabaseAccessPolicyRepository implements AccessPolicyRepositoryInterface
{
    /** @var ConnectionInterface */
    private $db;
    /** @var string */
    private $roleTable;
    /** @var string */
    private $subjectTable;

    /**
     * Bind role and subject-policy tables to a framework-free connection.
     *
     * @param ConnectionInterface $db
     * @param string $roleTable
     * @param string $subjectTable
     * @return void
     * @throws \InvalidArgumentException When table parameters cannot be normalized.
     */
    public function __construct(
        ConnectionInterface $db,
        $roleTable = 'deckcore_role_policy',
        $subjectTable = 'deckcore_subject_access'
    ) {
        $this->db = $db;
        $roleName = self::requireOptionalString($roleTable, 'roleTable');
        $subjectName = self::requireOptionalString($subjectTable, 'subjectTable');
        $this->roleTable = $roleName !== '' ? $roleName : 'deckcore_role_policy';
        $this->subjectTable = $subjectName !== '' ? $subjectName : 'deckcore_subject_access';
    }

    /**
     * Return the connection so permission writes and their audit records share one transaction.
     *
     * @return ConnectionInterface
     */
    public function connection(): ConnectionInterface
    {
        return $this->db;
    }

    /**
     * List public role records for the exact normalized node.
     *
     * @param mixed $nodeKey
     * @return array<int,array>
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function listRoles($nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $rows = $this->db->table($this->roleTable)
            ->where('node_key', $node)
            ->order('id', 'asc')
            ->select();
        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
            if (!hash_equals($node, $rowNode)) {
                continue;
            }
            $result[] = $this->normalizeRoleRow($row);
        }
        return $result;
    }

    /**
     * Find one role using exact node and role-key comparisons.
     *
     * @param mixed $roleKey
     * @param mixed $nodeKey
     * @return array|null
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function findRole($roleKey, $nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $roleKey = self::requireOptionalString($roleKey, 'role_key');
        if ($roleKey === '') {
            return null;
        }
        $rows = $this->db->table($this->roleTable)
            ->where('node_key', $node)
            ->where('role_key', $roleKey)
            ->select();
        return $this->matchExactRoleRow($rows, $node, $roleKey);
    }

    /**
     * Create or update a role with optional expected_revision control.
     *
     * @param array $role Role fields, permissions and optional expected_revision.
     * @param mixed $nodeKey
     * @return array
     * @throws \InvalidArgumentException When input validation fails.
     * @throws \RuntimeException On concurrent updates or missing expected revisions.
     */
    public function saveRole(array $role, $nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $roleKey = self::requireOptionalString(array_key_exists('role_key', $role) ? $role['role_key'] : '', 'role_key');
        if ($roleKey === '' || preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $roleKey) !== 1) {
            throw new \InvalidArgumentException('无效的角色标识 role_key');
        }
        $hasPermissions = array_key_exists('permissions', $role);
        $permissions = $hasPermissions ? self::requireStringList($role['permissions'], 'permissions') : [];
        $hasRoleName = array_key_exists('role_name', $role);
        $roleName = $hasRoleName ? self::requireOptionalString($role['role_name'], 'role_name') : null;
        if ($roleName !== null && strlen($roleName) > 120) {
            throw new \InvalidArgumentException('role_name 长度不能超过 120 字节');
        }
        $hasDescription = array_key_exists('description', $role);
        $description = $hasDescription ? self::requireOptionalString($role['description'], 'description') : null;
        if ($description !== null && strlen($description) > 255) {
            throw new \InvalidArgumentException('description 长度不能超过 255 字节');
        }
        $hasStatus = array_key_exists('status', $role);
        $status = $hasStatus ? self::parseStatus($role['status']) : null;
        $updatedBy = array_key_exists('updated_by', $role) ? self::requireOptionalString($role['updated_by'], 'updated_by') : '';
        if (strlen($updatedBy) > 120) {
            throw new \InvalidArgumentException('updated_by 长度不能超过 120 字节');
        }
        $expectedRevision = array_key_exists('expected_revision', $role) && $role['expected_revision'] !== null && $role['expected_revision'] !== ''
            ? self::parsePositiveInt($role['expected_revision'], 'expected_revision')
            : null;

        $permissionsJson = self::encodeJsonStrict($permissions, 'permissions');
        $now = date('Y-m-d H:i:s');

        $attempts = 0;
        while (true) {
            $attempts++;
            try {
                return $this->db->transaction(function () use (
                    $node,
                    $roleKey,
                    $roleName,
                    $description,
                    $hasPermissions,
                    $permissionsJson,
                    $status,
                    $updatedBy,
                    $expectedRevision,
                    $now
                ) {
                    $rows = $this->db->table($this->roleTable)
                        ->where('node_key', $node)
                        ->where('role_key', $roleKey)
                        ->lock(true)
                        ->select();
                    $existing = $this->matchExactRoleRow($rows, $node, $roleKey);

                    if ($existing !== null) {
                        $currentRev = (int) $existing['revision'];
                        if ($expectedRevision !== null && $currentRev !== $expectedRevision) {
                            throw new \RuntimeException('角色策略版本冲突，请刷新后重试');
                        }
                        $nextRev = $currentRev + 1;
                        $finalPermJson = $hasPermissions
                            ? $permissionsJson
                            : self::encodeJsonStrict($existing['permissions'], 'permissions');
                        $affected = $this->db->table($this->roleTable)
                            ->where('id', $existing['id'])
                            ->where('revision', $currentRev)
                            ->update([
                                'role_name' => $roleName !== null ? $roleName : $existing['role_name'],
                                'description' => $description !== null ? $description : $existing['description'],
                                'permissions_json' => $finalPermJson,
                                'status' => $status !== null ? $status : $existing['status'],
                                'revision' => $nextRev,
                                'updated_by' => $updatedBy,
                                'uptime' => $now,
                            ]);
                        if ($affected !== 1) {
                            throw new \RuntimeException('角色策略并发更新冲突，请重试');
                        }
                        $reloaded = $this->findRole($roleKey, $node);
                        if ($reloaded === null) {
                            throw new \RuntimeException('角色策略更新后读取失败');
                        }
                        return $reloaded;
                    }

                    if ($expectedRevision !== null) {
                        throw new \RuntimeException('目标角色不存在，无法按 expected_revision 更新');
                    }

                    $record = [
                        'node_key' => $node,
                        'role_key' => $roleKey,
                        'role_name' => ($roleName !== null && $roleName !== '') ? $roleName : $roleKey,
                        'description' => $description !== null ? $description : '',
                        'permissions_json' => $permissionsJson,
                        'status' => $status !== null ? $status : 1,
                        'revision' => 1,
                        'updated_by' => $updatedBy,
                        'crtime' => $now,
                        'uptime' => $now,
                    ];
                    $id = $this->db->table($this->roleTable)->insertGetId($record);
                    $record['id'] = $id;
                    return $this->normalizeRoleRow($record);
                });
            } catch (\Throwable $e) {
                if ($attempts < 2 && $expectedRevision === null && self::isDuplicateKeyException($e)) {
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * Delete a role after checking active subject references.
     *
     * @param mixed $roleKey
     * @param mixed $nodeKey
     * @return bool
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function deleteRole($roleKey, $nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $roleKey = self::requireOptionalString($roleKey, 'role_key');
        if ($roleKey === '') {
            return false;
        }
        return $this->db->transaction(function () use ($node, $roleKey) {
            $rows = $this->db->table($this->roleTable)
                ->where('node_key', $node)
                ->where('role_key', $roleKey)
                ->lock(true)
                ->select();
            $existing = $this->matchExactRoleRow($rows, $node, $roleKey);
            if ($existing === null) {
                return false;
            }

            // Prevent dangling bindings: reject deletion if any subject in this node still references this role.
            $subjectRows = $this->db->table($this->subjectTable)
                ->where('node_key', $node)
                ->lock(true)
                ->select();
            foreach (is_array($subjectRows) ? $subjectRows : [] as $sRow) {
                if (!is_array($sRow)) {
                    continue;
                }
                $sNode = isset($sRow['node_key']) ? (string) $sRow['node_key'] : '';
                if (!hash_equals($node, $sNode)) {
                    continue;
                }
                $normalized = $this->normalizeSubjectRow($sRow);
                if (in_array($roleKey, $normalized['roles'], true)) {
                    throw new \InvalidArgumentException('角色仍被账号绑定，请先解除绑定后再删除: ' . $roleKey);
                }
            }

            $affected = $this->db->table($this->roleTable)
                ->where('id', $existing['id'])
                ->delete();
            return $affected > 0;
        });
    }

    /**
     * Find the policy for one exact subject and node.
     *
     * @param mixed $subjectKey
     * @param mixed $nodeKey
     * @return array|null
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function findSubjectAccess($subjectKey, $nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $subjectKey = self::requireOptionalString($subjectKey, 'subject_key');
        if ($subjectKey === '') {
            return null;
        }
        $rows = $this->db->table($this->subjectTable)
            ->where('node_key', $node)
            ->where('subject_key', $subjectKey)
            ->select();
        return $this->matchExactSubjectRow($rows, $node, $subjectKey);
    }

    /**
     * List subject-policy records for the exact normalized node.
     *
     * @param mixed $nodeKey
     * @return array<int,array>
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function listSubjectAccess($nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $rows = $this->db->table($this->subjectTable)
            ->where('node_key', $node)
            ->order('id', 'asc')
            ->select();
        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
            if (!hash_equals($node, $rowNode)) {
                continue;
            }
            $result[] = $this->normalizeSubjectRow($row);
        }
        return $result;
    }

    /**
     * Save role bindings, grants, denies and data scope with revision control.
     *
     * @param mixed $subjectKey
     * @param array $policy May include expected_policy_revision.
     * @param mixed $nodeKey
     * @return array
     * @throws \InvalidArgumentException When input validation fails.
     * @throws \RuntimeException On concurrent updates or missing expected revisions.
     */
    public function saveSubjectAccess($subjectKey, array $policy, $nodeKey = 'default')
    {
        $node = $this->normalizeNode($nodeKey);
        $subjectKey = self::requireOptionalString($subjectKey, 'subject_key');
        if ($subjectKey === '' || strlen($subjectKey) > 120) {
            throw new \InvalidArgumentException('无效的账号标识 subject_key');
        }

        $authMode = 'flowdesk';
        if (array_key_exists('auth_mode', $policy) && $policy['auth_mode'] !== null && $policy['auth_mode'] !== '') {
            $rawMode = self::requireOptionalString($policy['auth_mode'], 'auth_mode');
            if (!in_array($rawMode, ['flowdesk', 'legacy_auc'], true)) {
                throw new \InvalidArgumentException('无效的 auth_mode，仅支持 flowdesk 或 legacy_auc');
            }
            $authMode = $rawMode;
        }

        $roles = array_key_exists('roles', $policy) ? self::requireStringList($policy['roles'], 'roles') : [];
        $grants = array_key_exists('extra_grants', $policy) ? self::requireStringList($policy['extra_grants'], 'extra_grants') : [];
        $denies = array_key_exists('extra_denies', $policy) ? self::requireStringList($policy['extra_denies'], 'extra_denies') : [];
        if (array_key_exists('data_scope', $policy) && !is_array($policy['data_scope'])) {
            throw new \InvalidArgumentException('data_scope 必须为数组对象');
        }
        $dataScope = array_key_exists('data_scope', $policy) ? $policy['data_scope'] : [];
        $updatedBy = array_key_exists('updated_by', $policy) ? self::requireOptionalString($policy['updated_by'], 'updated_by') : '';
        if (strlen($updatedBy) > 120) {
            throw new \InvalidArgumentException('updated_by 长度不能超过 120 字节');
        }
        $expectedRevision = array_key_exists('expected_policy_revision', $policy)
            && $policy['expected_policy_revision'] !== null
            && $policy['expected_policy_revision'] !== ''
            ? self::parsePositiveInt($policy['expected_policy_revision'], 'expected_policy_revision')
            : null;

        $rolesJson = self::encodeJsonStrict($roles, 'roles');
        $grantsJson = self::encodeJsonStrict($grants, 'extra_grants');
        $deniesJson = self::encodeJsonStrict($denies, 'extra_denies');
        $scopeJson = self::encodeJsonStrict($dataScope, 'data_scope');
        $now = date('Y-m-d H:i:s');

        $attempts = 0;
        while (true) {
            $attempts++;
            try {
                return $this->db->transaction(function () use (
                    $node,
                    $subjectKey,
                    $authMode,
                    $rolesJson,
                    $grantsJson,
                    $deniesJson,
                    $scopeJson,
                    $updatedBy,
                    $expectedRevision,
                    $now
                ) {
                    $rows = $this->db->table($this->subjectTable)
                        ->where('node_key', $node)
                        ->where('subject_key', $subjectKey)
                        ->lock(true)
                        ->select();
                    $existing = $this->matchExactSubjectRow($rows, $node, $subjectKey);

                    if ($existing !== null) {
                        $currentRev = (int) $existing['policy_revision'];
                        if ($expectedRevision !== null && $currentRev !== $expectedRevision) {
                            throw new \RuntimeException('账号策略版本冲突，请刷新后重试');
                        }
                        $nextRev = $currentRev + 1;
                        $affected = $this->db->table($this->subjectTable)
                            ->where('id', $existing['id'])
                            ->where('policy_revision', $currentRev)
                            ->update([
                                'auth_mode' => $authMode,
                                'roles_json' => $rolesJson,
                                'extra_grants_json' => $grantsJson,
                                'extra_denies_json' => $deniesJson,
                                'data_scope_json' => $scopeJson,
                                'policy_revision' => $nextRev,
                                'updated_by' => $updatedBy,
                                'uptime' => $now,
                            ]);
                        if ($affected !== 1) {
                            throw new \RuntimeException('账号策略并发更新冲突，请重试');
                        }
                        $reloaded = $this->findSubjectAccess($subjectKey, $node);
                        if ($reloaded === null) {
                            throw new \RuntimeException('账号策略更新后读取失败');
                        }
                        return $reloaded;
                    }

                    if ($expectedRevision !== null) {
                        throw new \RuntimeException('目标账号策略不存在，无法按 expected_policy_revision 更新');
                    }

                    $record = [
                        'node_key' => $node,
                        'subject_key' => $subjectKey,
                        'auth_mode' => $authMode,
                        'roles_json' => $rolesJson,
                        'extra_grants_json' => $grantsJson,
                        'extra_denies_json' => $deniesJson,
                        'data_scope_json' => $scopeJson,
                        'policy_revision' => 1,
                        'updated_by' => $updatedBy,
                        'crtime' => $now,
                        'uptime' => $now,
                    ];
                    $id = $this->db->table($this->subjectTable)->insertGetId($record);
                    $record['id'] = $id;
                    return $this->normalizeSubjectRow($record);
                });
            } catch (\Throwable $e) {
                if ($attempts < 2 && $expectedRevision === null && self::isDuplicateKeyException($e)) {
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * Revoke an existing subject policy while retaining its audit identity.
     *
     * @param mixed $subjectKey
     * @param mixed $nodeKey
     * @param mixed $updatedBy
     * @return bool
     * @throws \InvalidArgumentException When input validation fails.
     * @throws \RuntimeException On a concurrent revocation.
     */
    public function revokeSubjectAccess($subjectKey, $nodeKey = 'default', $updatedBy = '')
    {
        $node = $this->normalizeNode($nodeKey);
        $subjectKey = self::requireOptionalString($subjectKey, 'subject_key');
        if ($subjectKey === '') {
            return false;
        }
        $operator = self::requireOptionalString($updatedBy, 'updated_by');
        $now = date('Y-m-d H:i:s');

        return $this->db->transaction(function () use ($node, $subjectKey, $operator, $now) {
            $rows = $this->db->table($this->subjectTable)
                ->where('node_key', $node)
                ->where('subject_key', $subjectKey)
                ->lock(true)
                ->select();
            $existing = $this->matchExactSubjectRow($rows, $node, $subjectKey);
            if ($existing === null) {
                return false;
            }
            $currentRev = (int) $existing['policy_revision'];
            $affected = $this->db->table($this->subjectTable)
                ->where('id', $existing['id'])
                ->where('policy_revision', $currentRev)
                ->update([
                    'auth_mode' => 'flowdesk',
                    'roles_json' => '[]',
                    'extra_grants_json' => '[]',
                    'extra_denies_json' => '[]',
                    'data_scope_json' => '[]',
                    'policy_revision' => $currentRev + 1,
                    'updated_by' => $operator,
                    'uptime' => $now,
                ]);
            if ($affected !== 1) {
                throw new \RuntimeException('撤权操作发生并发冲突，请重试');
            }
            return true;
        });
    }

    private function normalizeNode($nodeKey)
    {
        return InputGuard::normalizeNodeKey($nodeKey);
    }

    private function matchExactRoleRow($rows, $node, $roleKey)
    {
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
            $rowRole = isset($row['role_key']) ? (string) $row['role_key'] : '';
            if (hash_equals($node, $rowNode) && hash_equals($roleKey, $rowRole)) {
                return $this->normalizeRoleRow($row);
            }
        }
        return null;
    }

    private function matchExactSubjectRow($rows, $node, $subjectKey)
    {
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
            $rowSubject = isset($row['subject_key']) ? (string) $row['subject_key'] : '';
            if (hash_equals($node, $rowNode) && hash_equals($subjectKey, $rowSubject)) {
                return $this->normalizeSubjectRow($row);
            }
        }
        return null;
    }

    private function normalizeRoleRow(array $row)
    {
        return [
            'id' => isset($row['id']) ? (int) $row['id'] : 0,
            'node_key' => isset($row['node_key']) ? (string) $row['node_key'] : 'default',
            'role_key' => isset($row['role_key']) ? (string) $row['role_key'] : '',
            'role_name' => isset($row['role_name']) ? (string) $row['role_name'] : '',
            'description' => isset($row['description']) ? (string) $row['description'] : '',
            'permissions' => self::decodeJsonArray(isset($row['permissions_json']) ? $row['permissions_json'] : '[]', 'permissions_json'),
            'status' => isset($row['status']) ? (int) $row['status'] : 0,
            'revision' => isset($row['revision']) ? (int) $row['revision'] : 1,
            'updated_by' => isset($row['updated_by']) ? (string) $row['updated_by'] : '',
            'uptime' => isset($row['uptime']) ? (string) $row['uptime'] : '',
        ];
    }

    private function normalizeSubjectRow(array $row)
    {
        return [
            'id' => isset($row['id']) ? (int) $row['id'] : 0,
            'node_key' => isset($row['node_key']) ? (string) $row['node_key'] : 'default',
            'subject_key' => isset($row['subject_key']) ? (string) $row['subject_key'] : '',
            'auth_mode' => isset($row['auth_mode']) ? (string) $row['auth_mode'] : 'flowdesk',
            'roles' => self::decodeJsonArray(isset($row['roles_json']) ? $row['roles_json'] : '[]', 'roles_json'),
            'extra_grants' => self::decodeJsonArray(isset($row['extra_grants_json']) ? $row['extra_grants_json'] : '[]', 'extra_grants_json'),
            'extra_denies' => self::decodeJsonArray(isset($row['extra_denies_json']) ? $row['extra_denies_json'] : '[]', 'extra_denies_json'),
            'data_scope' => self::decodeJsonObject(isset($row['data_scope_json']) ? $row['data_scope_json'] : '{}', 'data_scope_json'),
            'policy_revision' => isset($row['policy_revision']) ? (int) $row['policy_revision'] : 1,
            'updated_by' => isset($row['updated_by']) ? (string) $row['updated_by'] : '',
            'uptime' => isset($row['uptime']) ? (string) $row['uptime'] : '',
        ];
    }

    private static function encodeJsonStrict($value, $fieldName)
    {
        return InputGuard::encodeJsonStrict($value, $fieldName);
    }

    private static function decodeJsonArray($raw, $fieldName)
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [];
        }
        if (!is_string($raw)) {
            throw new \RuntimeException('策略存储字段 ' . $fieldName . ' 类型异常，已拒绝加载');
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new \RuntimeException('策略存储字段 ' . $fieldName . ' JSON 损坏，已拒绝加载');
        }
        return self::normalizeStringList($decoded, $fieldName);
    }

    private static function decodeJsonObject($raw, $fieldName)
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [];
        }
        if (!is_string($raw)) {
            throw new \RuntimeException('策略存储字段 ' . $fieldName . ' 类型异常，已拒绝加载');
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new \RuntimeException('策略存储字段 ' . $fieldName . ' JSON 损坏，已拒绝加载');
        }
        return $decoded;
    }

    private static function requireOptionalString($value, $fieldName)
    {
        return InputGuard::requireOptionalString($value, $fieldName);
    }

    private static function requireStringList($value, $fieldName)
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须为字符串数组');
        }
        return self::normalizeStringList($value, $fieldName);
    }

    private static function normalizeStringList(array $values, $fieldName)
    {
        $out = [];
        foreach ($values as $v) {
            if (!is_string($v) && !is_int($v) && !is_float($v)) {
                throw new \InvalidArgumentException('参数 ' . $fieldName . ' 包含非字符串元素');
            }
            $s = trim((string) $v);
            if ($s !== '' && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        return $out;
    }

    private static function parseStatus($value)
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value;
        }
        if (is_string($value) && ($value === '0' || $value === '1')) {
            return (int) $value;
        }
        throw new \InvalidArgumentException('参数 status 仅支持 0 或 1');
    }

    private static function parsePositiveInt($value, $fieldName)
    {
        // Preserve Access's historical trimming and saturating integer cast.
        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        try {
            return InputGuard::parsePositiveInt($value, $fieldName);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须为正整数');
        }
    }

    private static function isDuplicateKeyException(\Throwable $e)
    {
        return InputGuard::isDuplicateKeyException($e);
    }
}
