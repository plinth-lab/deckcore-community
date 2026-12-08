<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Built-in schema definitions and migration-ledger primitives, free of frameworks.
 *
 * SQL ordering and bytes for migrations 001 through 006 are immutable: applied
 * databases rely on the migrator's SHA-256 checksum for drift detection.
 * Batch bookkeeping lives here; selection, drift checks and transaction policy
 * remain the responsibility of DeckCoreMigrator.
 */
class BuiltinMigrations
{
    /**
     * Register the seven built-in migrations in their original execution order.
     *
     * @param DeckCoreMigrator $migrator Target registry; custom keys remain intact.
     * @return void
     */
    public static function registerAll(DeckCoreMigrator $migrator)
    {
        $providers = [
            '001_auth_users' => 'authUsers',
            '002_access_rbac' => 'accessRbac',
            '003_foundation' => 'foundation',
            '004_module_runtime' => 'moduleRuntime',
            '005_audit_log' => 'auditLog',
            '006_federation' => 'federation',
            '007_bi_analytics' => 'biAnalytics',
            '008_tenant_isolation' => 'tenantIsolation',
        ];
        foreach ($providers as $key => $method) {
            $migrator->registerMigration($key, function (
                DatabaseCapabilities $caps,
                SqlDialect $dialect,
                $prefix
            ) use ($method) {
                return self::$method($caps, $dialect, $prefix);
            });
        }
    }

    /**
     * Build the immutable SQL statements for 001_auth_users.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function authUsers(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $t = $p . 'user';
        $idxExt = self::safeIndexName($p, 'idx_fd_user_ext');
        $idxSt = self::safeIndexName($p, 'idx_fd_user_status');
        $ukUser = self::safeIndexName($p, 'uk_fd_user_name');
        if ($caps->isPostgres()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"username" VARCHAR(120) NOT NULL UNIQUE, '
                . '"nickname" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"email" VARCHAR(191) NOT NULL DEFAULT \'\', '
                . '"password_hash" VARCHAR(255) NOT NULL DEFAULT \'\', '
                . '"status" SMALLINT NOT NULL DEFAULT 1, '
                . '"roles_json" TEXT, '
                . '"external_provider" VARCHAR(64) NOT NULL DEFAULT \'\', '
                . '"external_subject" VARCHAR(191) NOT NULL DEFAULT \'\', '
                . '"meta_json" TEXT, '
                . '"last_login_at" TIMESTAMP NULL DEFAULT NULL, '
                . '"crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxExt . '" ON "' . $t . '" ("external_provider", "external_subject")',
                'CREATE INDEX IF NOT EXISTS "' . $idxSt . '" ON "' . $t . '" ("status")',
            ];
        }
        if ($caps->isSqlite()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"username" TEXT NOT NULL UNIQUE, '
                . '"nickname" TEXT NOT NULL DEFAULT \'\', '
                . '"email" TEXT NOT NULL DEFAULT \'\', '
                . '"password_hash" TEXT NOT NULL DEFAULT \'\', '
                . '"status" INTEGER NOT NULL DEFAULT 1, '
                . '"roles_json" TEXT, '
                . '"external_provider" TEXT NOT NULL DEFAULT \'\', '
                . '"external_subject" TEXT NOT NULL DEFAULT \'\', '
                . '"meta_json" TEXT, '
                . '"last_login_at" TEXT NULL DEFAULT NULL, '
                . '"crtime" TEXT NOT NULL, '
                . '"uptime" TEXT NOT NULL'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxExt . '" ON "' . $t . '" ("external_provider", "external_subject")',
                'CREATE INDEX IF NOT EXISTS "' . $idxSt . '" ON "' . $t . '" ("status")',
            ];
        }
        // Keep secondary index <= 767 bytes on MySQL 5.6 default InnoDB (64 + 127 = 191 chars = 764 bytes)
        $narrow767 = ((int) $caps->get('innodb_index_max_bytes', 767)) <= 767;
        $extIndexDef = $narrow767
            ? 'KEY `' . $idxExt . '` (`external_provider`(64), `external_subject`(127))'
            : 'KEY `' . $idxExt . '` (`external_provider`, `external_subject`)';
        return [
            'CREATE TABLE IF NOT EXISTS `' . $t . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`username` VARCHAR(120) NOT NULL, '
            . '`nickname` VARCHAR(120) NOT NULL DEFAULT \'\', '
            . '`email` VARCHAR(191) NOT NULL DEFAULT \'\', '
            . '`password_hash` VARCHAR(255) NOT NULL DEFAULT \'\', '
            . '`status` TINYINT(1) NOT NULL DEFAULT 1, '
            . '`roles_json` TEXT, '
            . '`external_provider` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', '
            . '`external_subject` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', '
            . '`meta_json` TEXT, '
            . '`last_login_at` DATETIME NULL DEFAULT NULL, '
            . '`crtime` DATETIME NOT NULL, '
            . '`uptime` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukUser . '` (`username`), '
            . $extIndexDef . ', '
            . 'KEY `' . $idxSt . '` (`status`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Build the immutable SQL statements for 002_access_rbac.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function accessRbac(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $roleTable = $p . 'role_policy';
        $subTable = $p . 'subject_access';
        $ukRole = self::safeIndexName($p, 'uk_fd_role_node');
        $idxRole = self::safeIndexName($p, 'idx_fd_role_st');
        $ukSub = self::safeIndexName($p, 'uk_fd_sub_node');
        $idxSub = self::safeIndexName($p, 'idx_fd_sub_mode');
        if ($caps->isPostgres()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $roleTable . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"node_key" VARCHAR(64) NOT NULL DEFAULT \'default\', '
                . '"role_key" VARCHAR(64) NOT NULL, '
                . '"role_name" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"description" VARCHAR(255) NOT NULL DEFAULT \'\', '
                . '"permissions_json" TEXT, '
                . '"status" SMALLINT NOT NULL DEFAULT 1, '
                . '"revision" INTEGER NOT NULL DEFAULT 1, '
                . '"updated_by" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . 'UNIQUE ("node_key", "role_key")'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxRole . '" ON "' . $roleTable . '" ("node_key", "status")',
                'CREATE TABLE IF NOT EXISTS "' . $subTable . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"node_key" VARCHAR(64) NOT NULL DEFAULT \'default\', '
                . '"subject_key" VARCHAR(120) NOT NULL, '
                . '"auth_mode" VARCHAR(32) NOT NULL DEFAULT \'flowdesk\', '
                . '"roles_json" TEXT, '
                . '"extra_grants_json" TEXT, '
                . '"extra_denies_json" TEXT, '
                . '"data_scope_json" TEXT, '
                . '"policy_revision" INTEGER NOT NULL DEFAULT 1, '
                . '"updated_by" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . 'UNIQUE ("node_key", "subject_key")'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxSub . '" ON "' . $subTable . '" ("node_key", "auth_mode")',
            ];
        }
        if ($caps->isSqlite()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $roleTable . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"node_key" TEXT NOT NULL DEFAULT \'default\', '
                . '"role_key" TEXT NOT NULL, '
                . '"role_name" TEXT NOT NULL DEFAULT \'\', '
                . '"description" TEXT NOT NULL DEFAULT \'\', '
                . '"permissions_json" TEXT, '
                . '"status" INTEGER NOT NULL DEFAULT 1, '
                . '"revision" INTEGER NOT NULL DEFAULT 1, '
                . '"updated_by" TEXT NOT NULL DEFAULT \'\', '
                . '"crtime" TEXT NOT NULL, '
                . '"uptime" TEXT NOT NULL, '
                . 'UNIQUE ("node_key", "role_key")'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxRole . '" ON "' . $roleTable . '" ("node_key", "status")',
                'CREATE TABLE IF NOT EXISTS "' . $subTable . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"node_key" TEXT NOT NULL DEFAULT \'default\', '
                . '"subject_key" TEXT NOT NULL, '
                . '"auth_mode" TEXT NOT NULL DEFAULT \'flowdesk\', '
                . '"roles_json" TEXT, '
                . '"extra_grants_json" TEXT, '
                . '"extra_denies_json" TEXT, '
                . '"data_scope_json" TEXT, '
                . '"policy_revision" INTEGER NOT NULL DEFAULT 1, '
                . '"updated_by" TEXT NOT NULL DEFAULT \'\', '
                . '"crtime" TEXT NOT NULL, '
                . '"uptime" TEXT NOT NULL, '
                . 'UNIQUE ("node_key", "subject_key")'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxSub . '" ON "' . $subTable . '" ("node_key", "auth_mode")',
            ];
        }
        // Both composite unique keys are <= 767 bytes (512 bytes & 736 bytes)
        return [
            'CREATE TABLE IF NOT EXISTS `' . $roleTable . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'default\', '
            . '`role_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`role_name` VARCHAR(120) NOT NULL DEFAULT \'\', '
            . '`description` VARCHAR(255) NOT NULL DEFAULT \'\', '
            . '`permissions_json` MEDIUMTEXT, '
            . '`status` TINYINT(1) NOT NULL DEFAULT 1, '
            . '`revision` INT UNSIGNED NOT NULL DEFAULT 1, '
            . '`updated_by` VARCHAR(120) NOT NULL DEFAULT \'\', '
            . '`crtime` DATETIME NOT NULL, '
            . '`uptime` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukRole . '` (`node_key`, `role_key`), '
            . 'KEY `' . $idxRole . '` (`node_key`, `status`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS `' . $subTable . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'default\', '
            . '`subject_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`auth_mode` VARCHAR(32) NOT NULL DEFAULT \'flowdesk\', '
            . '`roles_json` TEXT, '
            . '`extra_grants_json` TEXT, '
            . '`extra_denies_json` TEXT, '
            . '`data_scope_json` MEDIUMTEXT, '
            . '`policy_revision` INT UNSIGNED NOT NULL DEFAULT 1, '
            . '`updated_by` VARCHAR(120) NOT NULL DEFAULT \'\', '
            . '`crtime` DATETIME NOT NULL, '
            . '`uptime` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukSub . '` (`node_key`, `subject_key`), '
            . 'KEY `' . $idxSub . '` (`node_key`, `auth_mode`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Build the immutable SQL statements for 003_foundation.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function foundation(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $pref = $p . 'table_preference';
        $cfg = $p . 'schema_config';
        $ukCfg = self::safeIndexName($p, 'uk_fd_cfg_key');
        $ukPref = self::safeIndexName($p, 'uk_fd_pref_key');
        if ($caps->isPostgres()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $cfg . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"config_key" VARCHAR(160) NOT NULL UNIQUE, '
                . '"config_type" VARCHAR(32) NOT NULL DEFAULT \'feature\', '
                . '"feature_key" VARCHAR(160) NOT NULL DEFAULT \'\', '
                . '"scope_key" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"page_json" TEXT, "table_json" TEXT, "filter_json" TEXT, "form_json" TEXT, "field_json" TEXT, '
                . '"schema_revision" INTEGER NOT NULL DEFAULT 1, '
                . '"status" SMALLINT NOT NULL DEFAULT 1, '
                . '"created_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"updated_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP'
                . ')',
                'CREATE TABLE IF NOT EXISTS "' . $pref . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"auc_username" VARCHAR(120) NOT NULL, '
                . '"page_key" VARCHAR(160) NOT NULL, '
                . '"table_key" VARCHAR(120) NOT NULL DEFAULT \'main\', '
                . '"preference_type" VARCHAR(64) NOT NULL, '
                . '"payload_json" TEXT, '
                . '"revision" INTEGER NOT NULL DEFAULT 1, '
                . '"status" SMALLINT NOT NULL DEFAULT 1, '
                . '"created_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"updated_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, '
                . 'UNIQUE ("auc_username", "page_key", "table_key", "preference_type")'
                . ')',
            ];
        }
        if ($caps->isSqlite()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $cfg . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"config_key" TEXT NOT NULL UNIQUE, '
                . '"config_type" TEXT NOT NULL DEFAULT \'feature\', '
                . '"feature_key" TEXT NOT NULL DEFAULT \'\', '
                . '"scope_key" TEXT NOT NULL DEFAULT \'\', '
                . '"page_json" TEXT, "table_json" TEXT, "filter_json" TEXT, "form_json" TEXT, "field_json" TEXT, '
                . '"schema_revision" INTEGER NOT NULL DEFAULT 1, '
                . '"status" INTEGER NOT NULL DEFAULT 1, '
                . '"created_at" TEXT NULL, '
                . '"updated_at" TEXT NULL'
                . ')',
                'CREATE TABLE IF NOT EXISTS "' . $pref . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"auc_username" TEXT NOT NULL, '
                . '"page_key" TEXT NOT NULL, '
                . '"table_key" TEXT NOT NULL DEFAULT \'main\', '
                . '"preference_type" TEXT NOT NULL, '
                . '"payload_json" TEXT, '
                . '"revision" INTEGER NOT NULL DEFAULT 1, '
                . '"status" INTEGER NOT NULL DEFAULT 1, '
                . '"created_at" TEXT NULL, '
                . '"updated_at" TEXT NULL, '
                . 'UNIQUE ("auc_username", "page_key", "table_key", "preference_type")'
                . ')',
            ];
        }
        // On MySQL 5.6 without large_prefix (767-byte key budget), keep composite unique key <= 191 chars (64+64+32+31 = 764 bytes)
        $narrow767 = ((int) $caps->get('innodb_index_max_bytes', 767)) <= 767;
        $uLen = $narrow767 ? 64 : 120;
        $pLen = $narrow767 ? 64 : 160;
        $tLen = $narrow767 ? 32 : 120;
        $ptLen = $narrow767 ? 31 : 64;
        return [
            'CREATE TABLE IF NOT EXISTS `' . $cfg . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`config_key` VARCHAR(160) NOT NULL, '
            . '`config_type` VARCHAR(32) NOT NULL DEFAULT \'feature\', '
            . '`feature_key` VARCHAR(160) NOT NULL DEFAULT \'\', '
            . '`scope_key` VARCHAR(120) NOT NULL DEFAULT \'\', '
            . '`page_json` MEDIUMTEXT, `table_json` MEDIUMTEXT, `filter_json` MEDIUMTEXT, `form_json` MEDIUMTEXT, `field_json` MEDIUMTEXT, '
            . '`schema_revision` INT UNSIGNED NOT NULL DEFAULT 1, '
            . '`status` TINYINT UNSIGNED NOT NULL DEFAULT 1, '
            . '`created_at` DATETIME DEFAULT NULL, '
            . '`updated_at` DATETIME DEFAULT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukCfg . '` (`config_key`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS `' . $pref . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`auc_username` VARCHAR(' . $uLen . ') NOT NULL, '
            . '`page_key` VARCHAR(' . $pLen . ') NOT NULL, '
            . '`table_key` VARCHAR(' . $tLen . ') NOT NULL DEFAULT \'main\', '
            . '`preference_type` VARCHAR(' . $ptLen . ') NOT NULL, '
            . '`payload_json` MEDIUMTEXT, '
            . '`revision` INT UNSIGNED NOT NULL DEFAULT 1, '
            . '`status` TINYINT UNSIGNED NOT NULL DEFAULT 1, '
            . '`created_at` DATETIME DEFAULT NULL, '
            . '`updated_at` DATETIME DEFAULT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukPref . '` (`auc_username`, `page_key`, `table_key`, `preference_type`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Build the immutable SQL statements for 004_module_runtime.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function moduleRuntime(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $audit = $p . 'module_action_audit';
        $idem = $p . 'module_action_idempotency';
        $idxAuditMod = self::safeIndexName($p, 'idx_fd_audit_mod');
        $idxAuditOp = self::safeIndexName($p, 'idx_fd_audit_op');
        $ukIdem = self::safeIndexName($p, 'uk_fd_idem_req');
        $idxIdemSt = self::safeIndexName($p, 'idx_fd_idem_st');
        if ($caps->isPostgres()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $audit . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"module_key" VARCHAR(160) NOT NULL, '
                . '"action_key" VARCHAR(120) NOT NULL, '
                . '"operation_key" VARCHAR(160) NOT NULL, '
                . '"result" VARCHAR(24) NOT NULL, '
                . '"operator_key" VARCHAR(160) NOT NULL DEFAULT \'\', '
                . '"request_id" VARCHAR(160) NOT NULL DEFAULT \'\', '
                . '"detail_json" TEXT, '
                . '"created_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxAuditMod . '" ON "' . $audit . '" ("module_key", "action_key", "created_at")',
                'CREATE TABLE IF NOT EXISTS "' . $idem . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"scope_key" VARCHAR(191) NOT NULL, '
                . '"request_key" VARCHAR(191) NOT NULL, '
                . '"status" VARCHAR(24) NOT NULL DEFAULT \'processing\', '
                . '"result_json" TEXT, '
                . '"created_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, '
                . '"updated_at" TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, '
                . 'UNIQUE ("scope_key", "request_key")'
                . ')',
            ];
        }
        if ($caps->isSqlite()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $audit . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"module_key" TEXT NOT NULL, '
                . '"action_key" TEXT NOT NULL, '
                . '"operation_key" TEXT NOT NULL, '
                . '"result" TEXT NOT NULL, '
                . '"operator_key" TEXT NOT NULL DEFAULT \'\', '
                . '"request_id" TEXT NOT NULL DEFAULT \'\', '
                . '"detail_json" TEXT, '
                . '"created_at" TEXT NULL'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxAuditMod . '" ON "' . $audit . '" ("module_key", "action_key", "created_at")',
                'CREATE TABLE IF NOT EXISTS "' . $idem . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"scope_key" TEXT NOT NULL, '
                . '"request_key" TEXT NOT NULL, '
                . '"status" TEXT NOT NULL DEFAULT \'processing\', '
                . '"result_json" TEXT, '
                . '"created_at" TEXT NULL, '
                . '"updated_at" TEXT NULL, '
                . 'UNIQUE ("scope_key", "request_key")'
                . ')',
            ];
        }
        $narrow767 = ((int) $caps->get('innodb_index_max_bytes', 767)) <= 767;
        $auditModIdx = $narrow767
            ? 'KEY `' . $idxAuditMod . '` (`module_key`(96), `action_key`(90), `created_at`)'
            : 'KEY `' . $idxAuditMod . '` (`module_key`, `action_key`, `created_at`)';
        $idemKeyLen = $narrow767 ? 95 : 191;
        return [
            'CREATE TABLE IF NOT EXISTS `' . $audit . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`module_key` VARCHAR(160) NOT NULL, '
            . '`action_key` VARCHAR(120) NOT NULL, '
            . '`operation_key` VARCHAR(160) NOT NULL, '
            . '`result` VARCHAR(24) NOT NULL, '
            . '`operator_key` VARCHAR(160) NOT NULL DEFAULT \'\', '
            . '`request_id` VARCHAR(160) NOT NULL DEFAULT \'\', '
            . '`detail_json` MEDIUMTEXT, '
            . '`created_at` DATETIME DEFAULT NULL, '
            . 'PRIMARY KEY (`id`), '
            . $auditModIdx . ', '
            . 'KEY `' . $idxAuditOp . '` (`operator_key`, `created_at`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS `' . $idem . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`scope_key` VARCHAR(' . $idemKeyLen . ') NOT NULL, '
            . '`request_key` VARCHAR(' . $idemKeyLen . ') NOT NULL, '
            . '`status` VARCHAR(24) NOT NULL DEFAULT \'processing\', '
            . '`result_json` MEDIUMTEXT, '
            . '`created_at` DATETIME DEFAULT NULL, '
            . '`updated_at` DATETIME DEFAULT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $ukIdem . '` (`scope_key`, `request_key`), '
            . 'KEY `' . $idxIdemSt . '` (`status`, `updated_at`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Build the immutable SQL statements for 005_audit_log.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function auditLog(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $t = $p . 'audit_log';
        $idxNodeTime = self::safeIndexName($p, 'idx_fd_audit_nt');
        $idxOp = self::safeIndexName($p, 'idx_fd_audit_op');
        $idxTarget = self::safeIndexName($p, 'idx_fd_audit_tgt');
        $idxCatAct = self::safeIndexName($p, 'idx_fd_audit_ca');
        $idxReq = self::safeIndexName($p, 'idx_fd_audit_req');
        if ($caps->isPostgres()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"node_key" VARCHAR(64) NOT NULL DEFAULT \'default\', '
                . '"category" VARCHAR(64) NOT NULL DEFAULT \'system\', '
                . '"action" VARCHAR(96) NOT NULL DEFAULT \'\', '
                . '"target_type" VARCHAR(64) NOT NULL DEFAULT \'\', '
                . '"target_id" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"operator_key" VARCHAR(120) NOT NULL DEFAULT \'\', '
                . '"operator_ip" VARCHAR(64) NOT NULL DEFAULT \'\', '
                . '"request_id" VARCHAR(64) NOT NULL DEFAULT \'\', '
                . '"http_method" VARCHAR(16) NOT NULL DEFAULT \'\', '
                . '"http_path" VARCHAR(255) NOT NULL DEFAULT \'\', '
                . '"result" VARCHAR(24) NOT NULL DEFAULT \'success\', '
                . '"summary" VARCHAR(255) NOT NULL DEFAULT \'\', '
                . '"before_json" TEXT, '
                . '"after_json" TEXT, '
                . '"diff_json" TEXT, '
                . '"meta_json" TEXT, '
                . '"crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxNodeTime . '" ON "' . $t . '" ("node_key", "crtime")',
                'CREATE INDEX IF NOT EXISTS "' . $idxOp . '" ON "' . $t . '" ("node_key", "operator_key", "crtime")',
                'CREATE INDEX IF NOT EXISTS "' . $idxTarget . '" ON "' . $t . '" ("node_key", "target_type", "target_id")',
                'CREATE INDEX IF NOT EXISTS "' . $idxCatAct . '" ON "' . $t . '" ("node_key", "category", "action")',
                'CREATE INDEX IF NOT EXISTS "' . $idxReq . '" ON "' . $t . '" ("request_id")',
            ];
        }
        if ($caps->isSqlite()) {
            return [
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"node_key" TEXT NOT NULL DEFAULT \'default\', '
                . '"category" TEXT NOT NULL DEFAULT \'system\', '
                . '"action" TEXT NOT NULL DEFAULT \'\', '
                . '"target_type" TEXT NOT NULL DEFAULT \'\', '
                . '"target_id" TEXT NOT NULL DEFAULT \'\', '
                . '"operator_key" TEXT NOT NULL DEFAULT \'\', '
                . '"operator_ip" TEXT NOT NULL DEFAULT \'\', '
                . '"request_id" TEXT NOT NULL DEFAULT \'\', '
                . '"http_method" TEXT NOT NULL DEFAULT \'\', '
                . '"http_path" TEXT NOT NULL DEFAULT \'\', '
                . '"result" TEXT NOT NULL DEFAULT \'success\', '
                . '"summary" TEXT NOT NULL DEFAULT \'\', '
                . '"before_json" TEXT, '
                . '"after_json" TEXT, '
                . '"diff_json" TEXT, '
                . '"meta_json" TEXT, '
                . '"crtime" TEXT NOT NULL'
                . ')',
                'CREATE INDEX IF NOT EXISTS "' . $idxNodeTime . '" ON "' . $t . '" ("node_key", "crtime")',
                'CREATE INDEX IF NOT EXISTS "' . $idxOp . '" ON "' . $t . '" ("node_key", "operator_key", "crtime")',
                'CREATE INDEX IF NOT EXISTS "' . $idxTarget . '" ON "' . $t . '" ("node_key", "target_type", "target_id")',
                'CREATE INDEX IF NOT EXISTS "' . $idxCatAct . '" ON "' . $t . '" ("node_key", "category", "action")',
                'CREATE INDEX IF NOT EXISTS "' . $idxReq . '" ON "' . $t . '" ("request_id")',
            ];
        }
        $narrow767 = ((int) $caps->get('innodb_index_max_bytes', 767)) <= 767;
        $targetIdx = $narrow767
            ? 'KEY `' . $idxTarget . '` (`node_key`, `target_type`, `target_id`(63))'
            : 'KEY `' . $idxTarget . '` (`node_key`, `target_type`, `target_id`)';
        $catActIdx = $narrow767
            ? 'KEY `' . $idxCatAct . '` (`node_key`, `category`, `action`(63))'
            : 'KEY `' . $idxCatAct . '` (`node_key`, `category`, `action`)';
        return [
            'CREATE TABLE IF NOT EXISTS `' . $t . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'default\', '
            . '`category` VARCHAR(64) NOT NULL DEFAULT \'system\', '
            . '`action` VARCHAR(96) NOT NULL DEFAULT \'\', '
            . '`target_type` VARCHAR(64) NOT NULL DEFAULT \'\', '
            . '`target_id` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', '
            . '`operator_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', '
            . '`operator_ip` VARCHAR(64) NOT NULL DEFAULT \'\', '
            . '`request_id` VARCHAR(64) NOT NULL DEFAULT \'\', '
            . '`http_method` VARCHAR(16) NOT NULL DEFAULT \'\', '
            . '`http_path` VARCHAR(255) NOT NULL DEFAULT \'\', '
            . '`result` VARCHAR(24) NOT NULL DEFAULT \'success\', '
            . '`summary` VARCHAR(255) NOT NULL DEFAULT \'\', '
            . '`before_json` MEDIUMTEXT, '
            . '`after_json` MEDIUMTEXT, '
            . '`diff_json` MEDIUMTEXT, '
            . '`meta_json` MEDIUMTEXT, '
            . '`crtime` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'KEY `' . $idxNodeTime . '` (`node_key`, `crtime`), '
            . 'KEY `' . $idxOp . '` (`node_key`, `operator_key`, `crtime`), '
            . $targetIdx . ', '
            . $catActIdx . ', '
            . 'KEY `' . $idxReq . '` (`request_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * Build the immutable SQL statements for 006_federation.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Ordered SQL statements; bytes are checksum-sensitive.
     */
    private static function federation(
        DatabaseCapabilities $caps,
        SqlDialect $dialect,
        $p
    ) {
        $names = [
            'flowdesk_federation_node' => $p . 'federation_node',
            'uk_fd_fed_node' => self::safeIndexName($p, 'uk_fd_fed_node'),
            'idx_fd_fed_status' => self::safeIndexName($p, 'idx_fd_fed_status'),
            'idx_fd_fed_health' => self::safeIndexName($p, 'idx_fd_fed_health'),
        ];
        if ($caps->isPostgres()) {
            $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS "flowdesk_federation_node" (
    "id" BIGSERIAL PRIMARY KEY,
    "node_key" VARCHAR(64) COLLATE "C" NOT NULL,
    "node_name" VARCHAR(120) NOT NULL DEFAULT '',
    "base_url" VARCHAR(255) NOT NULL,
    "shared_secret" VARCHAR(255) NOT NULL DEFAULT '',
    "catalog_hash" VARCHAR(64) NOT NULL DEFAULT '',
    "catalog_json" TEXT NULL,
    "status" SMALLINT NOT NULL DEFAULT 1,
    "health_status" VARCHAR(24) NOT NULL DEFAULT 'unknown',
    "last_heartbeat_at" TIMESTAMP NULL,
    "revision" INT NOT NULL DEFAULT 1,
    "updated_by" VARCHAR(120) NOT NULL DEFAULT '',
    "crtime" TIMESTAMP NULL,
    "uptime" TIMESTAMP NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS "uk_fd_fed_node" ON "flowdesk_federation_node" ("node_key");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_status" ON "flowdesk_federation_node" ("status");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_health" ON "flowdesk_federation_node" ("health_status");
SQL;
            return array_values(array_filter(array_map('trim', explode(';', strtr($sql, $names)))));
        }
        if ($caps->isSqlite()) {
            $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS "flowdesk_federation_node" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "node_key" VARCHAR(64) COLLATE BINARY NOT NULL,
    "node_name" VARCHAR(120) NOT NULL DEFAULT '',
    "base_url" VARCHAR(255) NOT NULL,
    "shared_secret" VARCHAR(255) NOT NULL DEFAULT '',
    "catalog_hash" VARCHAR(64) NOT NULL DEFAULT '',
    "catalog_json" TEXT NULL,
    "status" INTEGER NOT NULL DEFAULT 1,
    "health_status" VARCHAR(24) NOT NULL DEFAULT 'unknown',
    "last_heartbeat_at" TEXT NULL,
    "revision" INT NOT NULL DEFAULT 1,
    "updated_by" VARCHAR(120) NOT NULL DEFAULT '',
    "crtime" TEXT NULL,
    "uptime" TEXT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS "uk_fd_fed_node" ON "flowdesk_federation_node" ("node_key");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_status" ON "flowdesk_federation_node" ("status");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_health" ON "flowdesk_federation_node" ("health_status");
SQL;
            return array_values(array_filter(array_map('trim', explode(';', strtr($sql, $names)))));
        }
        $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS `flowdesk_federation_node` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `node_name` VARCHAR(120) NOT NULL DEFAULT '',
    `base_url` VARCHAR(255) NOT NULL,
    `shared_secret` VARCHAR(255) NOT NULL DEFAULT '',
    `catalog_hash` VARCHAR(64) NOT NULL DEFAULT '',
    `catalog_json` MEDIUMTEXT NULL,
    `status` TINYINT(1) NOT NULL DEFAULT 1,
    `health_status` VARCHAR(24) NOT NULL DEFAULT 'unknown',
    `last_heartbeat_at` DATETIME NULL,
    `revision` INT NOT NULL DEFAULT 1,
    `updated_by` VARCHAR(120) NOT NULL DEFAULT '',
    `crtime` DATETIME NULL,
    `uptime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_fd_fed_node` (`node_key`),
    KEY `idx_fd_fed_status` (`status`),
    KEY `idx_fd_fed_health` (`health_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;
        return array_values(array_filter(array_map('trim', explode(';', strtr($sql, $names)))));
    }

    /**
     * Build portable BI storage; compound keys occupy 736 bytes on MySQL 5.6.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Idempotent table and index statements.
     */
    private static function biAnalytics(DatabaseCapabilities $caps, SqlDialect $dialect, $p)
    {
        $mysql = $caps->isMySqlFamily();
        $postgres = $caps->isPostgres();
        $quote = $mysql ? chr(96) : '"';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY'
            : ($postgres ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');
        $collation = $mysql ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'
            : ($postgres ? ' COLLATE "C"' : ' COLLATE BINARY');
        $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
        $time = $mysql ? 'DATETIME' : ($postgres ? 'TIMESTAMP' : 'TEXT');
        $status = $mysql ? 'TINYINT(1)' : ($postgres ? 'SMALLINT' : 'INTEGER');
        $node = 'VARCHAR(64)' . $collation . " NOT NULL DEFAULT 'default'";
        $key = 'VARCHAR(120)' . $collation . ' NOT NULL';
        $title = "VARCHAR(160) NOT NULL DEFAULT ''";
        $actor = "VARCHAR(120) NOT NULL DEFAULT ''";
        $tables = [
            'bi_dataset' => [
                'id' => $id,
                'node_key' => $node,
                'dataset_key' => $key,
                'title' => $title,
                'source_name' => "VARCHAR(128) NOT NULL DEFAULT ''",
                'schema_json' => $text . ' NULL',
                'revision' => 'INT NOT NULL DEFAULT 1',
                'status' => $status . ' NOT NULL DEFAULT 1',
                'updated_by' => $actor,
                'crtime' => $time . ' NULL',
                'uptime' => $time . ' NULL',
            ],
            'bi_dashboard' => [
                'id' => $id,
                'node_key' => $node,
                'dashboard_key' => $key,
                'title' => $title,
                'description' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'layout_json' => $text . ' NULL',
                'widgets_json' => $text . ' NULL',
                'filters_json' => $text . ' NULL',
                'owner_key' => $actor,
                'visibility' => "VARCHAR(24) NOT NULL DEFAULT 'private'",
                'revision' => 'INT NOT NULL DEFAULT 1',
                'status' => $status . ' NOT NULL DEFAULT 1',
                'updated_by' => $actor,
                'crtime' => $time . ' NULL',
                'uptime' => $time . ' NULL',
            ],
            'bi_share' => [
                'id' => $id,
                'node_key' => $node,
                'share_token_hash' => 'VARCHAR(64)' . $collation . ' NOT NULL',
                'dashboard_key' => $key,
                'title' => $title,
                'allowed_params_json' => $text . ' NULL',
                'expires_at' => $time . ' NULL',
                'revoked_at' => $time . ' NULL',
                'created_by' => $actor,
                'crtime' => $time . ' NULL',
            ],
        ];
        $indexes = [
            'bi_dataset' => [
                [
                    'uk_fd_bi_ds',
                    true,
                    ['node_key', 'dataset_key'],
                ],
                [
                    'idx_fd_bi_ds_st',
                    false,
                    ['node_key', 'status'],
                ],
            ],
            'bi_dashboard' => [
                [
                    'uk_fd_bi_db',
                    true,
                    ['node_key', 'dashboard_key'],
                ],
                [
                    'idx_fd_bi_db_st',
                    false,
                    ['node_key', 'status', 'uptime'],
                ],
            ],
            'bi_share' => [
                [
                    'uk_fd_bi_sh_tok',
                    true,
                    ['share_token_hash'],
                ],
                [
                    'idx_fd_bi_sh_db',
                    false,
                    ['node_key', 'dashboard_key'],
                ],
            ],
        ];
        $statements = [];
        foreach ($tables as $table => $columns) {
            $definitions = [];
            foreach ($columns as $name => $type) {
                $definitions[] = $quote . $name . $quote . ' ' . $type;
            }
            $indexStatements = [];
            foreach ($indexes[$table] as $index) {
                $name = $quote . self::safeIndexName($p, $index[0]) . $quote;
                $fields = $quote . implode($quote . ', ' . $quote, $index[2]) . $quote;
                if ($mysql) {
                    $definitions[] = ($index[1] ? 'UNIQUE KEY ' : 'KEY ') . $name . ' (' . $fields . ')';
                } else {
                    $indexStatements[] = 'CREATE ' . ($index[1] ? 'UNIQUE ' : '')
                        . 'INDEX IF NOT EXISTS ' . $name . ' ON ' . $quote . $p . $table . $quote
                        . ' (' . $fields . ')';
                }
            }
            $statements[] = 'CREATE TABLE IF NOT EXISTS ' . $quote . $p . $table . $quote
                . " (\n" . implode(",\n", $definitions) . "\n)"
                . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '');
            $statements = array_merge($statements, $indexStatements);
        }
        return $statements;
    }

    /**
     * Ensure the built-in migration ledger exists for the selected dialect.
     *
     * @param ConnectionInterface $db
     * @param DatabaseCapabilities $caps
     * @param string $prefix Validated table prefix.
     * @param string $table Validated migration ledger identifier.
     * @return void
     * @throws \Throwable When the connection cannot create the ledger.
     */
    public static function ensureTrackingTable(
        ConnectionInterface $db,
        DatabaseCapabilities $caps,
        $prefix,
        $table
    ) {
        $t = $table;
        $idx = self::safeIndexName($prefix, 'uniq_fd_mig_key');
        if ($caps->isPostgres()) {
            $db->execute(
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" BIGSERIAL PRIMARY KEY, '
                . '"migration_key" VARCHAR(120) NOT NULL UNIQUE, '
                . '"checksum" VARCHAR(64) NOT NULL, '
                . '"engine" VARCHAR(32) NOT NULL DEFAULT \'\', '
                . '"batch" INTEGER NOT NULL DEFAULT 1, '
                . '"executed_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
                . ')'
            );
            return;
        }
        if ($caps->isSqlite()) {
            $db->execute(
                'CREATE TABLE IF NOT EXISTS "' . $t . '" ('
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"migration_key" TEXT NOT NULL UNIQUE, '
                . '"checksum" TEXT NOT NULL, '
                . '"engine" TEXT NOT NULL DEFAULT \'\', '
                . '"batch" INTEGER NOT NULL DEFAULT 1, '
                . '"executed_at" TEXT NOT NULL'
                . ')'
            );
            return;
        }
        // MySQL 5.6+ / MariaDB (120 * 4 = 480 bytes <= 767)
        $db->execute(
            'CREATE TABLE IF NOT EXISTS `' . $t . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`migration_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, '
            . '`checksum` VARCHAR(64) NOT NULL, '
            . '`engine` VARCHAR(32) NOT NULL DEFAULT \'\', '
            . '`batch` INT UNSIGNED NOT NULL DEFAULT 1, '
            . '`executed_at` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `' . $idx . '` (`migration_key`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Record one successfully executed migration.
     *
     * @param ConnectionInterface $db
     * @param string $table
     * @param DatabaseCapabilities $caps
     * @param string $key
     * @param string $checksum
     * @param int $batch
     * @param string $now
     * @return void
     */
    public static function recordMigration(
        ConnectionInterface $db,
        $table,
        DatabaseCapabilities $caps,
        $key,
        $checksum,
        $batch,
        $now
    ) {
        $db->table($table)->insert([
            'migration_key' => $key,
            'checksum' => $checksum,
            'engine' => $caps->engine(),
            'batch' => $batch,
            'executed_at' => $now,
        ]);
    }

    /**
     * Read executed migrations keyed by their stable identifier.
     *
     * @param ConnectionInterface $db
     * @param string $table
     * @return array<string,array>
     */
    public static function loadExecutedMap(
        ConnectionInterface $db,
        $table
    ) {
        $rows = $db->table($table)->order('id', 'asc')->select();
        $map = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['migration_key'])) {
                $map[(string) $row['migration_key']] = $row;
            }
        }
        return $map;
    }

    /**
     * Compute the next ledger batch without relying on engine-specific SQL.
     *
     * @param array<string,array> $executed
     * @return int
     */
    public static function nextBatchNumber(array $executed)
    {
        $max = 0;
        foreach ($executed as $row) {
            $b = isset($row['batch']) ? (int) $row['batch'] : 0;
            if ($b > $max) {
                $max = $b;
            }
        }
        return $max + 1;
    }

    /**
     * Build an index identifier within MySQL and PostgreSQL identifier limits.
     *
     * @param string $prefix
     * @param string $baseName
     * @return string
     */
    public static function safeIndexName(
        $prefix,
        $baseName
    ) {
        $full = $prefix . $baseName;
        if (strlen($full) <= 60) {
            return $full;
        }
        $hash = substr(sha1($full), 0, 8);
        return substr($full, 0, 51) . '_' . $hash;
    }

    /**
     * Build tenant storage with binary identities and MySQL 5.6 safe indexes.
     *
     * @param DatabaseCapabilities $caps
     * @param SqlDialect $dialect
     * @param string $p Validated table prefix.
     * @return array<int,string> Idempotent table and index statements.
     */
    private static function tenantIsolation(DatabaseCapabilities $caps, SqlDialect $dialect, $p)
    {
        $mysql = $caps->isMySqlFamily();
        $postgres = $caps->isPostgres();
        $quote = $mysql ? chr(96) : '"';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY'
            : ($postgres ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');
        $binary = $mysql ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'
            : ($postgres ? ' COLLATE "C"' : ' COLLATE BINARY');
        $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
        $time = $mysql ? 'DATETIME' : ($postgres ? 'TIMESTAMP' : 'TEXT');
        $status = ($mysql ? 'TINYINT(1)' : ($postgres ? 'SMALLINT' : 'INTEGER')) . ' NOT NULL DEFAULT 1';
        $tenantId = 'VARCHAR(48)' . $binary . ' NOT NULL';
        $actor = "VARCHAR(120) NOT NULL DEFAULT ''";
        $tables = [
            'tenant' => [
                'id' => $id,
                'tenant_id' => $tenantId,
                'name' => "VARCHAR(160) NOT NULL DEFAULT ''",
                'status' => $status,
                'plan_code' => "VARCHAR(64) NOT NULL DEFAULT 'standard'",
                'domains_json' => $text . ' NULL',
                'quotas_json' => $text . ' NULL',
                'settings_json' => $text . ' NULL',
                'revision' => 'INT NOT NULL DEFAULT 1',
                'updated_by' => $actor,
                'crtime' => $time . ' NULL',
                'uptime' => $time . ' NULL',
            ],
            'tenant_member' => [
                'id' => $id,
                'tenant_id' => $tenantId,
                'subject_key' => 'VARCHAR(120)' . $binary . ' NOT NULL',
                'role_key' => "VARCHAR(64) NOT NULL DEFAULT 'member'",
                'status' => $status,
                'updated_by' => $actor,
                'crtime' => $time . ' NULL',
                'uptime' => $time . ' NULL',
            ],
        ];
        // The largest compound identity is (48 + 120) * 4 = 672 bytes, below 767.
        $indexes = [
            'tenant' => [
                ['uk_fd_ten_id', true, ['tenant_id']],
                ['idx_fd_ten_st', false, ['status', 'uptime']],
            ],
            'tenant_member' => [
                ['uk_fd_tm_pair', true, ['tenant_id', 'subject_key']],
                ['idx_fd_tm_sub', false, ['subject_key', 'status']],
            ],
        ];
        $statements = [];
        foreach ($tables as $table => $columns) {
            $definitions = [];
            foreach ($columns as $name => $type) {
                $definitions[] = $quote . $name . $quote . ' ' . $type;
            }
            $indexStatements = [];
            foreach ($indexes[$table] as $index) {
                $name = $quote . self::safeIndexName($p, $index[0]) . $quote;
                $fields = $quote . implode($quote . ', ' . $quote, $index[2]) . $quote;
                if ($mysql) {
                    $definitions[] = ($index[1] ? 'UNIQUE KEY ' : 'KEY ') . $name . ' (' . $fields . ')';
                } else {
                    $indexStatements[] = 'CREATE ' . ($index[1] ? 'UNIQUE ' : '')
                        . 'INDEX IF NOT EXISTS ' . $name . ' ON ' . $quote . $p . $table . $quote
                        . ' (' . $fields . ')';
                }
            }
            $statements[] = 'CREATE TABLE IF NOT EXISTS ' . $quote . $p . $table . $quote
                . " (\n" . implode(",\n", $definitions) . "\n)"
                . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '');
            $statements = array_merge($statements, $indexStatements);
        }
        return $statements;
    }
}
