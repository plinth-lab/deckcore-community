-- DeckCore 基础表。
-- 低频框架配置放入 flowdesk_schema_config，权限和偏好保留独立表。

CREATE TABLE IF NOT EXISTS `flowdesk_schema_config` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `config_key` varchar(160) NOT NULL COMMENT '配置唯一键，建议使用功能键或功能键加配置范围',
  `config_type` varchar(32) NOT NULL DEFAULT 'feature' COMMENT '配置类型：feature、field_scope、form_template等',
  `feature_key` varchar(160) NOT NULL DEFAULT '' COMMENT '功能键，例如vip.user.index',
  `scope_key` varchar(120) NOT NULL DEFAULT '' COMMENT '配置范围键，例如vip.user.profile',
  `owner_module` varchar(64) NOT NULL DEFAULT '' COMMENT '所属业务模块',
  `entity_key` varchar(120) NOT NULL DEFAULT '' COMMENT '业务对象键',
  `business_table` varchar(120) NOT NULL DEFAULT '' COMMENT '关联业务表名',
  `row_key` varchar(80) NOT NULL DEFAULT 'id' COMMENT '业务行主键字段',
  `target_type` varchar(32) NOT NULL DEFAULT 'json' COMMENT '配置目标类型：json、column、resolver等',
  `target_column` varchar(120) NOT NULL DEFAULT '' COMMENT '配置目标字段',
  `json_root` varchar(255) NOT NULL DEFAULT '' COMMENT 'JSON配置根路径',
  `page_json` mediumtext COMMENT '页面标题、接口、操作按钮、水印等配置',
  `table_json` mediumtext COMMENT '表格列、冻结、多行、排序、选择、分页等配置',
  `filter_json` mediumtext COMMENT '筛选项和搜索缓存配置',
  `form_json` mediumtext COMMENT '表单、字段组、批量创建、差异确认等配置',
  `field_json` mediumtext COMMENT '字段定义、字段来源、字段校验、字段展示规则',
  `option_json` mediumtext COMMENT '平台、系统、账号、VIP等级等选项字典',
  `linkage_json` mediumtext COMMENT '平台系统、游戏区服等选项联动配置',
  `data_scope_json` mediumtext COMMENT '行数据权限维度定义',
  `import_export_json` mediumtext COMMENT '导入模板、导出字段、长数字文本化等配置',
  `permission_json` mediumtext COMMENT '配置维护权限和默认字段权限',
  `extension_json` mediumtext COMMENT '扩展配置',
  `schema_revision` int unsigned NOT NULL DEFAULT 1 COMMENT '配置版本号',
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态：1启用，0停用',
  `remark` varchar(500) NOT NULL DEFAULT '' COMMENT '备注',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_key` (`config_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore框架配置表';

CREATE TABLE IF NOT EXISTS `flowdesk_table_preference` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `auc_username` varchar(120) NOT NULL COMMENT 'AUC用户名',
  `page_key` varchar(160) NOT NULL COMMENT '页面键',
  `table_key` varchar(120) NOT NULL DEFAULT 'main' COMMENT '表格键',
  `preference_type` varchar(64) NOT NULL COMMENT '偏好类型',
  `payload_json` mediumtext COMMENT '偏好内容JSON',
  `revision` int unsigned NOT NULL DEFAULT 1 COMMENT '版本号',
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态：1启用，0停用',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_page_table_type` (`auc_username`, `page_key`, `table_key`, `preference_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore表格偏好缓存表';







CREATE TABLE IF NOT EXISTS `flowdesk_field_permission_rule` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `feature_key` varchar(160) NOT NULL,
  `scope_key` varchar(160) NOT NULL,
  `field_key` varchar(160) NOT NULL DEFAULT '*',
  `subject_type` varchar(32) NOT NULL,
  `subject_key` varchar(160) NOT NULL DEFAULT '*',
  `operation` varchar(32) NOT NULL,
  `effect` varchar(16) NOT NULL DEFAULT 'allow',
  `mask_strategy` varchar(40) NOT NULL DEFAULT 'none',
  `condition_json` mediumtext,
  `priority` int NOT NULL DEFAULT 0,
  `status` tinyint unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_field_permission_lookup` (`feature_key`, `scope_key`, `subject_type`, `subject_key`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore字段权限规则';

CREATE TABLE IF NOT EXISTS `flowdesk_data_scope_dimension` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `dimension_key` varchar(120) NOT NULL,
  `label` varchar(160) NOT NULL DEFAULT '',
  `value_type` varchar(32) NOT NULL DEFAULT 'string',
  `option_dict_key` varchar(160) NOT NULL DEFAULT '',
  `resolver_key` varchar(160) NOT NULL DEFAULT '',
  `status` tinyint unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dimension_key` (`dimension_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore数据范围维度';

CREATE TABLE IF NOT EXISTS `flowdesk_feature_data_scope` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `feature_key` varchar(160) NOT NULL,
  `dimension_key` varchar(120) NOT NULL,
  `query_field` varchar(255) NOT NULL,
  `query_operator` varchar(24) NOT NULL DEFAULT 'in',
  `default_policy` varchar(24) NOT NULL DEFAULT 'none',
  `required` tinyint unsigned NOT NULL DEFAULT 0,
  `auc_permission_key` varchar(160) NOT NULL DEFAULT '',
  `status` tinyint unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_feature_dimension` (`feature_key`, `dimension_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore功能数据范围';

CREATE TABLE IF NOT EXISTS `flowdesk_data_scope_rule` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `feature_key` varchar(160) NOT NULL DEFAULT '' COMMENT '功能键；字段级规则必须按功能隔离',
  `dimension_key` varchar(120) NOT NULL DEFAULT '' COMMENT '数据范围维度键',
  `subject_type` varchar(32) NOT NULL COMMENT '授权对象类型：all、user、role、group',
  `subject_key` varchar(160) NOT NULL COMMENT '授权对象键，user类型使用AUC用户名',
  `field_key` varchar(120) NOT NULL DEFAULT '' COMMENT '字段级权限键，例如 app_id',
  `value_mode` varchar(24) NOT NULL DEFAULT 'explicit' COMMENT 'explicit、all',
  `values_json` mediumtext COMMENT '允许的值列表JSON数组，如 ["a1001","a1002"]',
  `allow_values_json` mediumtext COMMENT '显式允许值',
  `deny_values_json` mediumtext COMMENT '显式拒绝值',
  `effect` varchar(16) NOT NULL DEFAULT 'allow',
  `priority` int NOT NULL DEFAULT 0,
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态：1启用，0停用',
  `meta_json` mediumtext COMMENT '扩展信息JSON',
  `created_by` varchar(120) NOT NULL DEFAULT '' COMMENT '创建人',
  `updated_by` varchar(120) NOT NULL DEFAULT '' COMMENT '更新人',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_data_scope_rule` (`feature_key`, `dimension_key`, `field_key`, `subject_type`, `subject_key`),
  KEY `idx_data_scope_lookup` (`feature_key`, `subject_type`, `subject_key`, `status`),
  KEY `idx_data_scope_field` (`feature_key`, `field_key`, `subject_type`, `subject_key`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore数据权限规则表';
