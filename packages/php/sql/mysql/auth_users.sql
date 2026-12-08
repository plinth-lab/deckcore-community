-- DeckCore standalone & SSO account directory (MySQL 5.6+ / utf8mb4 compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS `flowdesk_user` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Primary key',
    `username` VARCHAR(120) NOT NULL COMMENT 'Unique login username',
    `nickname` VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Display name',
    `email` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'Optional email address',
    `password_hash` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'PHP password_hash() value (empty for SSO-only accounts)',
    `status` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=active, 0=disabled',
    `roles_json` TEXT COMMENT 'JSON array of role keys',
    `external_provider` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' COMMENT 'SSO provider key (e.g. oidc, feishu, wecom)',
    `external_subject` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' COMMENT 'Provider-scoped case-sensitive immutable user identifier',
    `meta_json` TEXT COMMENT 'Optional JSON metadata object',
    `last_login_at` DATETIME NULL DEFAULT NULL COMMENT 'Last successful login timestamp',
    `crtime` DATETIME NOT NULL COMMENT 'Created timestamp',
    `uptime` DATETIME NOT NULL COMMENT 'Updated timestamp',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_flowdesk_user_username` (`username`),
    KEY `idx_flowdesk_user_external` (`external_provider`, `external_subject`),
    KEY `idx_flowdesk_user_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='DeckCore standalone & SSO user directory';
