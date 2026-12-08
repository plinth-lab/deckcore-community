CREATE TABLE IF NOT EXISTS `flowdesk_module_action_audit` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `module_key` varchar(160) NOT NULL,
  `action_key` varchar(120) NOT NULL,
  `operation_key` varchar(160) NOT NULL,
  `result` varchar(24) NOT NULL,
  `operator_key` varchar(160) NOT NULL DEFAULT '',
  `request_id` varchar(160) NOT NULL DEFAULT '',
  `detail_json` mediumtext,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_module_action_audit` (`module_key`, `action_key`, `created_at`),
  KEY `idx_module_action_operator` (`operator_key`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore业务动作审计';

CREATE TABLE IF NOT EXISTS `flowdesk_module_action_idempotency` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(191) NOT NULL,
  `request_key` varchar(191) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'processing',
  `result_json` mediumtext,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_module_action_request` (`scope_key`, `request_key`),
  KEY `idx_module_action_status` (`status`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore业务动作幂等状态';
