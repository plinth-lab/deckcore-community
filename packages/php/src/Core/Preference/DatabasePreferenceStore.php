<?php

namespace Plinth\DeckCore\Core\Preference;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/** Persists table preferences in the DeckCore information table with scoped upserts. */
class DatabasePreferenceStore implements PreferenceStoreInterface
{
    private $executor;
    private $table;
    private $maxScopesPerUser;

    public function __construct(SqlExecutorInterface $executor, $table = 'flowdesk_table_preference', $maxScopesPerUser = 200)
    {
        $this->executor = $executor;
        $this->table = $table;
        $this->maxScopesPerUser = max(1, (int)$maxScopesPerUser);
    }

    public function get(array $scope)
    {
        $sql = 'SELECT `payload_json`, `revision`, `updated_at` FROM `' . $this->table . '`'
            . ' WHERE `auc_username` = :auc_username'
            . ' AND `page_key` = :page_key'
            . ' AND `table_key` = :table_key'
            . ' AND `preference_type` = :preference_type'
            . ' LIMIT 1';

        $row = $this->executor->fetchOne($sql, $this->bindings($scope));
        if (!$row || empty($row['payload_json'])) {
            return [];
        }

        $payload = json_decode($row['payload_json'], true);
        if (!is_array($payload)) {
            return [];
        }

        $payload['_meta'] = [
            'revision' => isset($row['revision']) ? (int)$row['revision'] : 1,
            'updatedAt' => isset($row['updated_at']) ? $row['updated_at'] : '',
        ];

        return $payload;
    }

    public function save(array $scope, array $payload, $expectedRevision = null)
    {
        $bindings = $this->bindings($scope);
        $bindings['payload_json'] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($expectedRevision === null) {
            $expectedRevision = 0;
        }

        if ((int)$expectedRevision === 0) {
            $sql = 'INSERT IGNORE INTO `' . $this->table . '`'
                . ' (`auc_username`, `page_key`, `table_key`, `preference_type`, `payload_json`, `revision`, `created_at`, `updated_at`)'
                . ' VALUES (:auc_username, :page_key, :table_key, :preference_type, :payload_json, 1, NOW(), NOW())';
            $this->acquireScopeQuotaLock($scope);
            try {
                $this->assertScopeQuota($scope);
                $affected = $this->executor->execute($sql, $bindings);
            } finally {
                $this->releaseScopeQuotaLock($scope);
            }
        } else {
            $bindings['expected_revision'] = (int)$expectedRevision;
            $sql = 'UPDATE `' . $this->table . '` SET'
                . ' `payload_json` = :payload_json,'
                . ' `revision` = `revision` + 1,'
                . ' `updated_at` = NOW()'
                . ' WHERE `auc_username` = :auc_username'
                . ' AND `page_key` = :page_key'
                . ' AND `table_key` = :table_key'
                . ' AND `preference_type` = :preference_type'
                . ' AND `revision` = :expected_revision';
            $affected = $this->executor->execute($sql, $bindings);
        }
        if ((int)$affected !== 1) {
            throw new PreferenceRevisionConflictException('DeckCore preference revision conflict.');
        }
        return $this->get($scope);
    }

    /** Bound authenticated storage growth even when a client invents valid-looking page keys. */
    private function assertScopeQuota(array $scope)
    {
        $row = $this->executor->fetchOne(
            'SELECT COUNT(*) AS `preference_count` FROM `' . $this->table . '` WHERE `auc_username` = :auc_username',
            ['auc_username' => $this->aucUsername($scope)]
        );
        $count = is_array($row) && isset($row['preference_count']) ? (int)$row['preference_count'] : 0;
        if ($count >= $this->maxScopesPerUser) {
            throw new \RuntimeException('DeckCore preference scope limit exceeded.');
        }
    }

    /** Serialize count-plus-insert quota allocation across PHP workers for one authenticated account. */
    private function acquireScopeQuotaLock(array $scope)
    {
        $row = $this->executor->fetchOne(
            'SELECT GET_LOCK(:quota_lock_name, :quota_lock_timeout) AS `lock_acquired`',
            [
                'quota_lock_name' => $this->scopeQuotaLockName($scope),
                'quota_lock_timeout' => 5,
            ]
        );
        if (!is_array($row) || !isset($row['lock_acquired']) || (int)$row['lock_acquired'] !== 1) {
            throw new \RuntimeException('DeckCore preference quota lock unavailable.');
        }
    }

    private function releaseScopeQuotaLock(array $scope)
    {
        $this->executor->fetchOne(
            'SELECT RELEASE_LOCK(:quota_lock_name) AS `lock_released`',
            ['quota_lock_name' => $this->scopeQuotaLockName($scope)]
        );
    }

    private function scopeQuotaLockName(array $scope)
    {
        return 'fd-pref:' . sha1($this->aucUsername($scope));
    }

    public function reset(array $scope)
    {
        $sql = 'DELETE FROM `' . $this->table . '`'
            . ' WHERE `auc_username` = :auc_username'
            . ' AND `page_key` = :page_key'
            . ' AND `table_key` = :table_key'
            . ' AND `preference_type` = :preference_type';

        $this->executor->execute($sql, $this->bindings($scope));
    }

    private function bindings(array $scope)
    {
        return [
            'auc_username' => $this->aucUsername($scope),
            'page_key' => (string)$scope['pageKey'],
            'table_key' => isset($scope['tableKey']) ? (string)$scope['tableKey'] : 'main',
            'preference_type' => (string)$scope['type'],
        ];
    }

    private function aucUsername(array $scope)
    {
        foreach (['aucUsername', 'subjectKey', 'userName'] as $key) {
            if (isset($scope[$key]) && $scope[$key] !== '') {
                return (string)$scope[$key];
            }
        }
        if (isset($scope['userId']) && $scope['userId'] !== '') {
            return (string)$scope['userId'];
        }

        return '';
    }
}
