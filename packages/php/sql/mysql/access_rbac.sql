-- DeckCore standalone & Hub-Spoke RBAC policy tables (MySQL 5.6+ / utf8mb4 compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS `flowdesk_role_policy` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Primary key',
    `node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'default' COMMENT 'Standalone=default, federation=spoke node key (case-sensitive)',
    `role_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'Stable case-sensitive role identifier',
    `role_name` VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Human-readable role title',
    `description` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Optional role description',
    `permissions_json` MEDIUMTEXT COMMENT 'JSON array of semantic capabilities (e.g. page:view/write/export)',
    `status` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=enabled, 0=disabled',
    `revision` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Monotonic policy revision',
    `updated_by` VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Last editor subject key',
    `crtime` DATETIME NOT NULL COMMENT 'Created timestamp',
    `uptime` DATETIME NOT NULL COMMENT 'Updated timestamp',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_flowdesk_role_node_key` (`node_key`, `role_key`),
    KEY `idx_flowdesk_role_status` (`node_key`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='DeckCore RBAC role policy templates';

CREATE TABLE IF NOT EXISTS `flowdesk_subject_access` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Primary key',
    `node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'default' COMMENT 'Standalone=default, federation=spoke node key (case-sensitive)',
    `subject_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'Case-sensitive account/subject identifier',
    `auth_mode` VARCHAR(32) NOT NULL DEFAULT 'flowdesk' COMMENT 'flowdesk | legacy_auc',
    `roles_json` TEXT COMMENT 'JSON array of assigned role_key values',
    `extra_grants_json` TEXT COMMENT 'JSON array of direct capability grants',
    `extra_denies_json` TEXT COMMENT 'JSON array of direct capability denies (always wins over grants)',
    `data_scope_json` MEDIUMTEXT COMMENT 'JSON object of dimension => allowed values or mode spec',
    `policy_revision` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Monotonic subject policy revision',
    `updated_by` VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Last editor subject key',
    `crtime` DATETIME NOT NULL COMMENT 'Created timestamp',
    `uptime` DATETIME NOT NULL COMMENT 'Updated timestamp',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_flowdesk_subject_node` (`node_key`, `subject_key`),
    KEY `idx_flowdesk_subject_mode` (`node_key`, `auth_mode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='DeckCore subject RBAC & data-scope bindings';
