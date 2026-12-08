<?php

namespace Plinth\DeckCore\Core\Auth;

use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Support\InputGuard;

/**
 * Database-backed user directory working on any DeckCore ConnectionInterface
 * (PdoConnection for MySQL/SQLite/PostgreSQL or ThinkPHP5ConnectionAdapter).
 */
class DatabaseUserRepository implements UserRepositoryInterface
{
    /** @var ConnectionInterface */
    private $db;
    /** @var string */
    private $table;

    /**
     * @param ConnectionInterface $db
     * @param string $table
     * @return void
     */
    public function __construct(ConnectionInterface $db, $table = 'deckcore_user')
    {
        $this->db = $db;
        $this->table = trim((string) $table) !== '' ? trim((string) $table) : 'deckcore_user';
    }

    /**
     * @param string $username
     * @return array|null
     */
    public function findByUsername($username)
    {
        $username = trim((string) $username);
        if ($username === '') {
            return null;
        }
        $row = $this->db->table($this->table)->where('username', $username)->find();
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    /**
     * @param int|string $id
     * @return array|null
     */
    public function findById($id)
    {
        if ($id === '' || $id === null) {
            return null;
        }
        $row = $this->db->table($this->table)->where('id', $id)->find();
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    /**
     * @param string $provider
     * @param string $subject
     * @return array|null
     */
    public function findByExternalIdentity($provider, $subject)
    {
        $provider = trim((string) $provider);
        $subject = trim((string) $subject);
        if ($provider === '' || $subject === '') {
            return null;
        }
        $rows = $this->db->table($this->table)
            ->where('external_provider', $provider)
            ->where('external_subject', $subject)
            ->select();
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowProvider = isset($row['external_provider']) ? (string) $row['external_provider'] : '';
            $rowSubject = isset($row['external_subject']) ? (string) $row['external_subject'] : '';
            if (hash_equals($provider, $rowProvider) && hash_equals($subject, $rowSubject)) {
                return $this->normalizeRow($row);
            }
        }
        return null;
    }

    /**
     * @param array $data
     * @return array
     */
    public function createUser(array $data)
    {
        $username = trim(isset($data['username']) ? (string) $data['username'] : '');
        if ($username === '') {
            throw new \InvalidArgumentException('DeckCore user username must not be empty.');
        }
        $now = date('Y-m-d H:i:s');
        $passwordHash = isset($data['password_hash']) ? (string) $data['password_hash'] : '';
        if ($passwordHash === '' && isset($data['password']) && (string) $data['password'] !== '') {
            $passwordHash = (string) password_hash((string) $data['password'], PASSWORD_DEFAULT);
        }
        $roles = isset($data['roles']) && is_array($data['roles']) ? array_values($data['roles']) : [];
        $meta = isset($data['meta']) && is_array($data['meta']) ? $data['meta'] : [];

        $record = [
            'username' => $username,
            'nickname' => trim(isset($data['nickname']) && (string) $data['nickname'] !== ''
                ? (string) $data['nickname'] : $username),
            'email' => trim(isset($data['email']) ? (string) $data['email'] : ''),
            'password_hash' => $passwordHash,
            'status' => array_key_exists('status', $data) ? ((int) $data['status'] === 1 ? 1 : 0) : 1,
            'roles_json' => json_encode($roles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'external_provider' => trim(isset($data['external_provider']) ? (string) $data['external_provider'] : ''),
            'external_subject' => trim(isset($data['external_subject']) ? (string) $data['external_subject'] : ''),
            'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'last_login_at' => null,
            'crtime' => $now,
            'uptime' => $now,
        ];

        $id = $this->db->table($this->table)->insertGetId($record);
        $record['id'] = $id;
        return $this->normalizeRow($record);
    }

    /**
     * @param int|string $id
     * @param string $passwordHash
     * @return void
     */
    public function updatePasswordHash($id, $passwordHash)
    {
        $this->db->table($this->table)->where('id', $id)->update([
            'password_hash' => (string) $passwordHash,
            'uptime' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param int|string $id
     * @param bool $active
     * @return void
     */
    public function setStatus($id, $active)
    {
        $this->db->table($this->table)->where('id', $id)->update([
            'status' => $active ? 1 : 0,
            'uptime' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param int|string $id
     * @param string $timestamp
     * @return void
     */
    public function touchLastLogin($id, $timestamp)
    {
        $this->db->table($this->table)->where('id', $id)->update([
            'last_login_at' => (string) $timestamp,
            'uptime' => (string) $timestamp,
        ]);
    }

    /**
     * @param string $provider
     * @param string $subject
     * @param array $profile
     * @return array
     */
    public function upsertExternalUser($provider, $subject, array $profile = [])
    {
        $provider = trim((string) $provider);
        $subject = trim((string) $subject);
        if ($provider === '' || $subject === '') {
            throw new \InvalidArgumentException('External SSO identity requires non-empty provider and subject.');
        }

        $existing = $this->findByExternalIdentity($provider, $subject);
        if ($existing !== null) {
            $updates = ['uptime' => date('Y-m-d H:i:s')];
            if (isset($profile['nickname']) && trim((string) $profile['nickname']) !== '') {
                $updates['nickname'] = trim((string) $profile['nickname']);
            }
            if (isset($profile['email']) && trim((string) $profile['email']) !== '') {
                $updates['email'] = trim((string) $profile['email']);
            }
            $this->db->table($this->table)->where('id', $existing['id'])->update($updates);
            return $this->findById($existing['id']) ?: $existing;
        }

        $candidateUsername = trim(isset($profile['username']) ? (string) $profile['username'] : '');
        if ($candidateUsername === '') {
            $candidateUsername = $provider . '_' . substr(hash('sha256', $subject), 0, 16);
        }
        if ($this->findByUsername($candidateUsername) !== null) {
            $candidateUsername = substr($candidateUsername, 0, 96) . '_' . substr(hash('sha256', $provider . '|'
                . $subject), 0, 8);
        }

        return $this->createUser([
            'username' => $candidateUsername,
            'nickname' => isset($profile['nickname']) ? (string) $profile['nickname'] : $candidateUsername,
            'email' => isset($profile['email']) ? (string) $profile['email'] : '',
            'password_hash' => '',
            'status' => 1,
            'roles' => isset($profile['roles']) && is_array($profile['roles']) ? $profile['roles'] : [],
            'external_provider' => $provider,
            'external_subject' => $subject,
            'meta' => isset($profile['meta']) && is_array($profile['meta']) ? $profile['meta'] : [],
        ]);
    }

    /**
     * @param array $filters
     * @return array{items:array,total:int,page:int,pageSize:int}
     * @throws \InvalidArgumentException When filters are invalid.
     */
    public function listUsers(array $filters = [])
    {
        $page = isset($filters['page']) ? InputGuard::parsePositiveInt($filters['page'], 'page', 1000000) : 1;
        $size = isset($filters['pageSize'])
            ? min(100, InputGuard::parsePositiveInt($filters['pageSize'], 'pageSize', PHP_INT_MAX)) : 20;
        $keyword = isset($filters['keyword']) ? InputGuard::requireOptionalString($filters['keyword'], 'keyword') : '';
        if (strlen($keyword) > 480 || preg_match('//u', $keyword) !== 1) {
            throw new \InvalidArgumentException('Invalid user keyword.');
        }
        $status = null;
        if (isset($filters['status']) && $filters['status'] !== '') {
            if (!in_array($filters['status'], [0, 1, '0', '1'], true)) {
                throw new \InvalidArgumentException('Status must be 0 or 1.');
            }
            $status = (int) $filters['status'];
        }
        $query = function () use ($keyword, $status) {
            $qb = $this->db->table($this->table);
            if ($status !== null) {
                $qb->where('status', $status);
            }
            if ($keyword !== '') {
                // An explicit portable escape character also works with SQLite and NO_BACKSLASH_ESCAPES.
                $like = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_', '\\' => '!\\']) . '%';
                $qb->whereRaw(
                    "(username LIKE ? ESCAPE '!' OR nickname LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!')",
                    [$like, $like, $like]
                );
            }
            return $qb;
        };
        $total = (int) $query()->count();
        $rows = $query()->order('id', 'asc')->limit(($page - 1) * $size, $size)->select();
        $items = [];
        foreach ($rows as $row) {
            $user = $this->normalizeRow($row);
            unset($user['password_hash']);
            $items[] = $user;
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pageSize' => $size];
    }

    /**
     * @param int|string $userId
     * @param array $profile
     * @return array
     * @throws DeckCoreApiException When the user does not exist.
     * @throws \InvalidArgumentException When profile fields are invalid.
     */
    public function updateProfile($userId, array $profile)
    {
        $this->requireUser($userId);
        $updates = ['uptime' => date('Y-m-d H:i:s')];
        foreach (['nickname', 'email'] as $field) {
            if (array_key_exists($field, $profile)) {
                $updates[$field] = InputGuard::requireOptionalString($profile[$field], $field);
            }
        }
        foreach (['roles', 'meta'] as $field) {
            if (array_key_exists($field, $profile)) {
                if (!is_array($profile[$field])) {
                    throw new \InvalidArgumentException($field . ' must be an array.');
                }
                $value = $field === 'roles' ? array_values($profile[$field]) : $profile[$field];
                $updates[$field . '_json'] = InputGuard::encodeJsonStrict($value, $field);
            }
        }
        $this->db->table($this->table)->where('id', $userId)->update($updates);
        $user = $this->requireUser($userId);
        unset($user['password_hash']);
        return $user;
    }

    /**
     * @param int|string $userId
     * @param string $currentPassword
     * @param string $newPassword
     * @return bool
     * @throws DeckCoreApiException When the account or current credential is invalid.
     * @throws \InvalidArgumentException When the new password is invalid.
     */
    public function changePassword($userId, $currentPassword, $newPassword)
    {
        $user = $this->requireUser($userId);
        if (!is_string($currentPassword) || !password_verify($currentPassword, $user['password_hash'])) {
            throw new DeckCoreApiException('INVALID_CREDENTIALS', '当前密码错误', 403);
        }
        $hash = $this->hashNewPassword($newPassword);
        // Compare-and-swap prevents a concurrent admin reset from being overwritten with an old credential.
        $changed = $this->db->table($this->table)->where('id', $userId)
            ->where('password_hash', $user['password_hash'])
            ->update(['password_hash' => $hash, 'uptime' => date('Y-m-d H:i:s')]);
        if (!$changed) {
            throw new DeckCoreApiException('INVALID_CREDENTIALS', '密码已变更，请重新登录', 403);
        }
        return true;
    }

    /**
     * @param int|string $userId
     * @param string $newPassword
     * @return bool
     * @throws DeckCoreApiException When the user does not exist.
     * @throws \InvalidArgumentException When the new password is invalid.
     */
    public function resetPassword($userId, $newPassword)
    {
        $this->requireUser($userId);
        $this->updatePasswordHash($userId, $this->hashNewPassword($newPassword));
        return true;
    }

    /**
     * @param int|string $userId
     * @return array
     * @throws DeckCoreApiException When the user does not exist.
     */
    private function requireUser($userId)
    {
        $user = $this->findById($userId);
        if ($user === null) {
            throw new DeckCoreApiException('NOT_FOUND', '账号不存在', 404);
        }
        return $user;
    }

    /**
     * @param string $password
     * @return string
     * @throws \InvalidArgumentException When the password is invalid.
     * @throws \RuntimeException When hashing fails.
     */
    private function hashNewPassword($password)
    {
        if (!is_string($password) || trim($password) === '' || strlen($password) < 6
            || strpos($password, "\0") !== false
        ) {
            throw new \InvalidArgumentException('新密码至少需要 6 个字符且不能包含空字节');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed.');
        }
        return $hash;
    }

    /**
     * @param array $row
     * @return array
     */
    private function normalizeRow(array $row)
    {
        $roles = [];
        if (isset($row['roles_json']) && is_string($row['roles_json']) && trim($row['roles_json']) !== '') {
            $decoded = json_decode($row['roles_json'], true);
            if (is_array($decoded)) {
                $roles = array_values($decoded);
            }
        }
        $meta = [];
        if (isset($row['meta_json']) && is_string($row['meta_json']) && trim($row['meta_json']) !== '') {
            $decodedMeta = json_decode($row['meta_json'], true);
            if (is_array($decodedMeta)) {
                $meta = $decodedMeta;
            }
        }
        return [
            'id' => isset($row['id']) ? $row['id'] : '',
            'username' => isset($row['username']) ? (string) $row['username'] : '',
            'user_name' => isset($row['username']) ? (string) $row['username'] : '',
            'nickname' => isset($row['nickname']) && (string) $row['nickname'] !== '' ? (string) $row['nickname']
                : (isset($row['username']) ? (string) $row['username'] : ''),
            'email' => isset($row['email']) ? (string) $row['email'] : '',
            'password_hash' => isset($row['password_hash']) ? (string) $row['password_hash'] : '',
            'status' => isset($row['status']) ? (int) $row['status'] : 0,
            'roles' => $roles,
            'external_provider' => isset($row['external_provider']) ? (string) $row['external_provider'] : '',
            'external_subject' => isset($row['external_subject']) ? (string) $row['external_subject'] : '',
            'meta' => $meta,
            'last_login_at' => isset($row['last_login_at']) ? $row['last_login_at'] : null,
        ];
    }
}
