-- DeckCore field metadata table used by production resources and reports.
-- Fresh installs use the current scope/category/code contract; existing installs
-- are upgraded by 202610300001 without rewriting the immutable 202608020001 SQL.

CREATE TABLE IF NOT EXISTS `flowdesk_field_config` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `scope_key` varchar(120) NOT NULL DEFAULT '' COMMENT '归属范围',
  `field_category` varchar(30) NOT NULL DEFAULT 'json_child' COMMENT '字段分类',
  `parent_json_field` varchar(240) NOT NULL DEFAULT '' COMMENT '父级表JSON字段',
  `json_field` varchar(120) NOT NULL DEFAULT 'root' COMMENT '所属JSON',
  `section_key` varchar(80) NOT NULL DEFAULT '' COMMENT '表单分组标识',
  `section_title` varchar(120) NOT NULL DEFAULT '' COMMENT '表单分组标题',
  `sort_order` int unsigned NOT NULL DEFAULT 0 COMMENT '表单排序',
  `field_code` varchar(120) NOT NULL COMMENT '字段代码',
  `field_label` varchar(160) NOT NULL DEFAULT '' COMMENT '字段名称',
  `component` varchar(40) NOT NULL DEFAULT 'text' COMMENT '组件',
  `value_type` varchar(40) NOT NULL DEFAULT 'string' COMMENT '值类型',
  `help` varchar(500) NOT NULL DEFAULT '' COMMENT '字段说明',
  `option_config` mediumtext COMMENT '选项配置JSON',
  `linkage_rules` mediumtext COMMENT '联动规则JSON',
  `validation_rules` mediumtext COMMENT '校验规则JSON',
  `auto_fill_rules` mediumtext COMMENT '自动填充规则JSON',
  `additional_fields` mediumtext COMMENT '附加字段JSON',
  `allow_data_scope` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '允许作为数据权限配置',
  `remark` text COMMENT '内部备注',
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scope_field` (`scope_key`, `field_category`, `field_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore字段配置';
