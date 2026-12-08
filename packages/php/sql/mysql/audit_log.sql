-- DeckCore global append-only audit log (MySQL 5.6+ default InnoDB 767-byte key budget compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS `flowdesk_audit_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Primary key',
    `node_key` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'default' COMMENT 'Standalone=default, federation=spoke node key',
    `category` VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT 'auth | access | resource | export | system',
    `action` VARCHAR(96) NOT NULL DEFAULT '' COMMENT 'Action identifier (e.g. role.save, subject.revoke)',
    `target_type` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Target entity type',
    `target_id` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' COMMENT 'Case-sensitive target identifier',
    `operator_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' COMMENT 'Case-sensitive operator subject key',
    `operator_ip` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Client IP address',
    `request_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Trace / correlation request ID',
    `http_method` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'HTTP method if triggered via API',
    `http_path` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Normalized request path',
    `result` VARCHAR(24) NOT NULL DEFAULT 'success' COMMENT 'success | denied | failed',
    `summary` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Human-readable event summary',
    `before_json` MEDIUMTEXT COMMENT 'Redacted JSON snapshot before mutation',
    `after_json` MEDIUMTEXT COMMENT 'Redacted JSON snapshot after mutation',
    `diff_json` MEDIUMTEXT COMMENT 'Redacted structured field-level diff JSON',
    `meta_json` MEDIUMTEXT COMMENT 'Redacted additional metadata JSON',
    `crtime` DATETIME NOT NULL COMMENT 'Event timestamp',
    PRIMARY KEY (`id`),
    KEY `idx_fd_audit_node_time` (`node_key`, `crtime`),
    KEY `idx_fd_audit_operator` (`node_key`, `operator_key`, `crtime`),
    KEY `idx_fd_audit_target` (`node_key`, `target_type`, `target_id`(63)),
    KEY `idx_fd_audit_cat_act` (`node_key`, `category`, `action`(63)),
    KEY `idx_fd_audit_req` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='DeckCore global append-only audit log';
