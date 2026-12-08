-- DeckCore Demo 表和初始化数据。
-- 这些表用于 ThinkPHP5 demo，小型项目可直接使用，也可按业务迁移成正式表。

CREATE TABLE IF NOT EXISTS `flowdesk_mother_app` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `mother_id` varchar(40) NOT NULL COMMENT '母应用ID',
  `mother_name` varchar(120) NOT NULL DEFAULT '' COMMENT '母应用名',
  `proportion` varchar(20) NOT NULL DEFAULT '1' COMMENT '分成',
  `center_api_region` varchar(20) NOT NULL DEFAULT '' COMMENT '中心节点',
  `type` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '母应用类型',
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mother_id` (`mother_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore Demo 母游戏';

CREATE TABLE IF NOT EXISTS `flow_app` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `app_id` varchar(40) NOT NULL COMMENT '子游戏ID',
  `app_name` varchar(160) NOT NULL DEFAULT '' COMMENT '应用名',
  `mother_id` varchar(40) NOT NULL DEFAULT '' COMMENT '母应用ID',
  `os` varchar(20) NOT NULL DEFAULT '' COMMENT '系统',
  `plat` varchar(40) NOT NULL DEFAULT '' COMMENT '平台',
  `is_hw` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '业务类型',
  `online` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '上线状态',
  `market` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '投放状态',
  `package` varchar(180) NOT NULL DEFAULT '' COMMENT '包名或bundle id',
  `ios_appid` varchar(60) NOT NULL DEFAULT '' COMMENT '苹果itunesID',
  `and_sign` text COMMENT '安卓apk签名',
  `game_jc` varchar(80) NOT NULL DEFAULT '' COMMENT '应用简称',
  `tishen_account` varchar(80) NOT NULL DEFAULT '' COMMENT '提审账号',
  `receiving_account` varchar(80) NOT NULL DEFAULT '' COMMENT '收款账号',
  `ad_receiving_account` varchar(80) NOT NULL DEFAULT '' COMMENT '广告变现收款账号',
  `plat_app_name` varchar(160) NOT NULL DEFAULT '' COMMENT '平台游戏名',
  `uapp_id` varchar(40) NOT NULL DEFAULT '' COMMENT '用户app_id',
  `products` mediumtext COMMENT '支付商品配置JSON',
  `pkg_config` mediumtext COMMENT '包配置JSON',
  `hw_channel_config` mediumtext COMMENT '海外渠道配置JSON',
  `channel_config` mediumtext COMMENT '渠道配置JSON',
  `config` mediumtext COMMENT '扩展配置JSON',
  `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT NULL COMMENT '创建时间',
  `updated_at` datetime DEFAULT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_app_id` (`app_id`),
  KEY `idx_mother_id` (`mother_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore Demo 子游戏';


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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='DeckCore Demo 字段配置';

INSERT INTO `flowdesk_mother_app`
(`mother_id`, `mother_name`, `proportion`, `center_api_region`, `type`, `status`, `created_at`, `updated_at`)
VALUES
('f1200011', '英雄冒险团', '1', 'sg', 1, 1, NOW(), '2026-06-26 18:20:00'),
('f1200012', '星际远征', '0.8', 'us', 2, 1, NOW(), '2026-06-25 09:30:00')
ON DUPLICATE KEY UPDATE
  `mother_name` = VALUES(`mother_name`),
  `proportion` = VALUES(`proportion`),
  `center_api_region` = VALUES(`center_api_region`),
  `type` = VALUES(`type`),
  `status` = VALUES(`status`),
  `updated_at` = VALUES(`updated_at`);

INSERT INTO `flow_app`
(`app_id`, `app_name`, `mother_id`, `os`, `plat`, `is_hw`, `online`, `market`, `package`, `ios_appid`, `and_sign`, `game_jc`, `tishen_account`, `receiving_account`, `ad_receiving_account`, `plat_app_name`, `uapp_id`, `products`, `pkg_config`, `hw_channel_config`, `channel_config`, `config`, `status`, `created_at`, `updated_at`)
VALUES
('f2001001', '英雄冒险团 iOS', 'f1200011', 'ios', 'firebase', 1, 1, 1, 'com.flowdesk.hero.ios', '1234567890', '', 'heroios', 'main', 'default', 'ad-a', 'Hero Adventure', 'f2001001', '{"hero.pack.1":{"price":"9.99","type":1,"currency":"USD","name":"新手礼包","desc":"首充礼包","rebate":"0.1","game_ids":"1001\\n1002","extra":"JP;JPY;120\\nKR;KRW;1500"},"hero.sub.month":{"price":"19.99","type":2,"currency":"USD","name":"月卡","goods_num":"30","game_ids":"2001","extra":"US;USD;19.99"}}', '{"tishen_account":"main","pay_type":"1","should_pay":1,"app_param1":"^guest,gg^sg^1^1^1^sg^0"}', '{"tishen_account":"main","main_currency":"USD","notify_url":"https://sg-pay.flowdesk.test/sdk/api/appleRefund"}', '{"AppName":"Hero Adventure","AppID":"tt-hero-001"}', '{"login_type":{"label":"登录类型","value":"ap"},"region_price":{"label":"国家价格","value":"JP;JPY;120\\nKR;KRW;1500"}}', 1, NOW(), '2026-06-26 20:10:00'),
('f2001002', '英雄冒险团 Android', 'f1200011', 'android', 'amazon', 1, 0, 2, 'com.flowdesk.hero.android', '', 'AA:BB:CC\nDD:EE:FF', 'heroand', 'jinshi', 'backup', 'ad-b', 'Hero Adventure Android', 'f2001001', '{"hero.android.pack.1":{"price":"4.99","type":1,"currency":"USD","name":"安卓补给","ratio":"1.2","game_ids":"3001"}}', '{"tishen_account":"jinshi","pay_type":"0","should_pay":1,"app_param1":"^guest^sg^1^1^0^sg^0"}', '{"tishen_account":"jinshi","main_currency":"USD"}', '{"kuaishou_AppName":"Hero Android"}', '{"login_type":{"label":"登录类型","value":"guest"},"pay_switch":{"label":"支付开关","value":"1"}}', 1, NOW(), '2026-06-24 11:45:00')
ON DUPLICATE KEY UPDATE
  `app_name` = VALUES(`app_name`),
  `mother_id` = VALUES(`mother_id`),
  `os` = VALUES(`os`),
  `plat` = VALUES(`plat`),
  `is_hw` = VALUES(`is_hw`),
  `online` = VALUES(`online`),
  `market` = VALUES(`market`),
  `package` = VALUES(`package`),
  `ios_appid` = VALUES(`ios_appid`),
  `and_sign` = VALUES(`and_sign`),
  `game_jc` = VALUES(`game_jc`),
  `tishen_account` = VALUES(`tishen_account`),
  `receiving_account` = VALUES(`receiving_account`),
  `ad_receiving_account` = VALUES(`ad_receiving_account`),
  `plat_app_name` = VALUES(`plat_app_name`),
  `uapp_id` = VALUES(`uapp_id`),
  `products` = VALUES(`products`),
  `pkg_config` = VALUES(`pkg_config`),
  `hw_channel_config` = VALUES(`hw_channel_config`),
  `channel_config` = VALUES(`channel_config`),
  `config` = VALUES(`config`),
  `status` = VALUES(`status`),
  `updated_at` = VALUES(`updated_at`);


INSERT INTO `flowdesk_field_config`
(`field_category`, `scope_key`, `parent_json_field`, `json_field`, `section_key`, `section_title`, `sort_order`, `field_code`, `field_label`, `component`, `value_type`, `help`, `option_config`, `linkage_rules`, `validation_rules`, `auto_fill_rules`, `additional_fields`, `allow_data_scope`, `status`, `created_at`, `updated_at`)
VALUES
('table_json', 'flow_app', '', 'pkg_config', '', '', 0, 'pkg_config', '包配置JSON', 'jsonEditor', 'json', '声明 flow_app.pkg_config 这个 JSON 容器，供表JSON所属字段引用。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-06-27 20:00:00'),
('table_json', 'flow_app', '', 'hw_channel_config', '', '', 0, 'hw_channel_config', '海外渠道配置JSON', 'jsonEditor', 'json', '声明 flow_app.hw_channel_config 这个 JSON 容器，供表JSON所属字段引用。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-06-27 20:00:00'),
('json_child', 'flow_app', 'flow_app.pkg_config,flow_app.hw_channel_config', 'pkg_config', 'channelConfig', '渠道配置', 10, 'tishen_account', '提审账号', 'radio', 'string', '用于子游戏列表渠道配置，按任意 driver 展示可选项。', '[{"type":"fixed","value":"main","label":"主账号","group_value":"common","group_label":"通用","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"jinshi","label":"金石账号","group_value":"review","group_label":"提审","status":1,"display_option":"label","display_group":"label"}]', '[{"driver":"os","operator":"=","value":"ios","option_values":"main\\njinshi","visible":"1"}]', '[{"type":"required","driver":"online","operator":"=","value":"1","message":"上线前需选择提审账号"}]', '[{"source_type":"field","value":"","source_field":"receiving_account","additional_key":"","overwrite":"empty"}]', '[{"source_field":"tishen_account","additional_key":"domain","target_field":"tishen_account_domain","label":"账号域名","save":0}]', 0, 1, NOW(), '2026-06-27 19:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'channelConfig', '渠道配置', 20, 'pay_type', '支付方式', 'select', 'number', '子游戏上线配置使用；服务端支付会联动支付参数必填。', '[{"type":"fixed","value":"0","label":"客户端支付","group_value":"pay","group_label":"支付","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"1","label":"服务端支付","group_value":"pay","group_label":"支付","status":1,"display_option":"label","display_group":"label"}]', '[{"driver":"online","operator":"=","value":"1","option_values":"0\\n1","visible":"1"}]', '[{"type":"required","message":"请选择支付方式"},{"type":"required","driver":"online","operator":"=","value":"1","message":"上线前需确认支付方式"}]', '[]', '[]', 0, 1, NOW(), '2026-06-27 19:28:00'),
('common', 'all', '', 'root', 'channelConfig', '渠道配置', 30, 'receiving_account', '收款账号', 'radio', 'string', '多个业务表复用的账号可选项。', '[{"type":"fixed","value":"default","label":"默认收款账号","group_value":"receipt","group_label":"收款","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"backup","label":"备用收款账号","group_value":"receipt","group_label":"收款","status":1,"display_option":"label","display_group":"label"}]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-06-27 19:26:00'),
('common', 'all', '', 'root', '', '', 0, 'app_id', '子游戏', 'select', 'string', '从子游戏表读取选项，可作为账号数据权限配置字段。', '[{"type":"table","connection":"db_deckcore","table_name":"flow_app","value_field":"app_id","label_field":"app_name","group_field":"mother_id","group_label_field":"mother_id","group_label_table":"flowdesk_mother_app","group_label_value_field":"mother_id","group_label_label_field":"mother_name","order_field":"mother_id","order_dir":"desc","value_order_dir":"desc","status_field":"status","status_value":"1","display_option":"value_label","display_group":"value_label"}]', '[]', '[]', '[]', '[]', 1, 1, NOW(), '2026-06-30 17:10:00'),
('common', 'all', '', 'root', '', '', 0, 'mother_id', '母应用', 'select', 'string', '从母游戏表读取选项。', '[{"type":"table","connection":"db_deckcore","table_name":"flowdesk_mother_app","value_field":"mother_id","label_field":"mother_name","group_field":"","group_label_field":"","order_field":"mother_id","order_dir":"desc","status_field":"status","status_value":"1","display_option":"value_label","display_group":"label","additional_fields":["center_api_region"]}]', '[]', '[]', '[]', '[]', 1, 1, NOW(), '2026-06-28 13:30:00'),
('common', 'all', '', 'root', '', '', 0, 'media_source', '媒体', 'multiSelect', 'string', '从广告配置读取媒体选项，可作为账号数据权限配置字段。', '[{"type":"table","connection":"db_starrocks1","table_name":"config_hwflow_af_adconfig","value_field":"media_source","label_field":"media_source","order_field":"media_source","distinct_values":1,"extra_options":[{"label":"yyydata","value":"yyydata"},{"label":"Huawei","value":"Huawei"},{"label":"传音手机","value":"传音手机"}],"display_option":"label","display_group":"label","cache_enabled":1,"cache_ttl":3600}]', '[]', '[]', '[]', '[]', 1, 1, NOW(), '2026-07-13 03:00:00'),
('common', 'all', '', 'root', '', '', 0, 'os', '系统', 'select', 'string', '子游戏系统选项。', '[{"type":"fixed","value":"android","label":"Android","group_value":"mobile","group_label":"移动端","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"ios","label":"iOS","group_value":"mobile","group_label":"移动端","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"win","label":"Win","group_value":"pc","group_label":"PC端","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"h5","label":"H5","group_value":"h5","group_label":"H5","status":1,"display_option":"label","display_group":"label"}]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-13 03:00:00'),
('common', 'all', '', 'root', 'platformConfig', '平台配置', 10, 'plat', '平台', 'radio', 'string', '子游戏渠道平台选项。', '[{"type":"fixed","value":"firebase","label":"Firebase","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"huawei","label":"Huawei","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"amazon","label":"Amazon","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"catappult","label":"Catappult","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"xiaomi","label":"Xiaomi","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"rustore","label":"Rustore","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"nowgg","label":"NowGG","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"apkself","label":"官网包","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"onestore","label":"OneStore","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"samsung","label":"Samsung","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"dmm","label":"DMM","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"taptap","label":"TapTap","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"vgamepop","label":"VGAMEPOP","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"qoo","label":"Qoo","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"mumu","label":"Mumu","group_value":"android","group_label":"Android","status":1},{"type":"fixed","value":"microsoft","label":"Microsoft","group_value":"win","group_label":"Win","status":1},{"type":"fixed","value":"steam","label":"Steam","group_value":"win","group_label":"Win","status":1},{"type":"fixed","value":"toss","label":"Toss","group_value":"h5","group_label":"H5","status":1},{"type":"fixed","value":"tiktok","label":"TikTok","group_value":"h5","group_label":"H5","status":1}]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-13 03:00:00'),
('table_field', 'flow_app', '', 'root', 'platformConfig', '平台配置', 11, 'firebase_json_file', 'firebase|华为 客户端参数文件[打包前必传]', 'upload', 'string', '由上传文件读取并写入 Firebase/Huawei 客户端配置。', '[]', '[{"driver":"plat","operator":"=","value":"firebase","visible":"1"},{"driver":"plat","operator":"=","value":"huawei","visible":"1"},{"driver":"plat","operator":"=","value":"amazon","visible":"1"}]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-03 19:10:00'),
('table_field', 'flow_app', '', 'root', 'platformConfig', '平台配置', 12, 'firebase_service_json_file', 'firebase服务端参数文件[上线前必传]', 'upload', 'string', '由上传文件读取并写入 Firebase 服务端配置。', '[]', '[{"driver":"plat","operator":"=","value":"firebase","visible":"1"},{"driver":"plat","operator":"=","value":"amazon","visible":"1"}]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-03 19:10:00'),
('table_field', 'flow_app', '', 'root', 'platformConfig', '平台配置', 13, 'amazon_auth_key_file', '亚马逊AppstoreAuthenticationKey.pem', 'upload', 'string', '由上传文件读取并写入 Amazon 认证 Key。', '[]', '[{"driver":"plat","operator":"=","value":"amazon","visible":"1"}]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-03 19:10:00'),
('table_field', 'flow_app', '', 'root', 'platformConfig', '平台配置', 14, 'toss_mtls_key_file', 'Toss应用mTLS.key', 'upload', 'string', 'Toss mTLS key 文件。', '[]', '[{"driver":"plat","operator":"=","value":"toss","visible":"1"}]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-03 19:10:00'),
('table_field', 'flow_app', '', 'root', 'platformConfig', '平台配置', 15, 'toss_mtls_cert_file', 'Toss应用mTLS.crt', 'upload', 'string', 'Toss mTLS crt 文件。', '[]', '[{"driver":"plat","operator":"=","value":"toss","visible":"1"}]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-03 19:10:00'),
('common', 'all', '', 'root', 'mediaConfig', '媒体配置', 10, 'ad_receiving_account', '广告变现收款', 'select', 'string', '广告变现收款账号选项。', '[{"type":"fixed","value":"ad-a","label":"广告账号 A","group_value":"ad","group_label":"广告","status":1,"display_option":"label","display_group":"label"},{"type":"fixed","value":"ad-b","label":"广告账号 B","group_value":"ad","group_label":"广告","status":1,"display_option":"label","display_group":"label"}]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-06-29 10:00:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'channelConfig', '渠道配置', 40, 'release_areas', '发布地区', 'textarea', 'string', '多地区按行填写，保存为半角逗号分隔。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.hw_channel_config', 'hw_channel_config', 'sdkConfig', 'SDK配置', 10, 'login_mode', '登录模式', 'radio', 'string', '旧 app_param1 第 4 位语义字段。', '[{"type":"fixed","value":"0","label":"[0]客户端登录","status":1},{"type":"fixed","value":"1","label":"[1]服务端登录-研发UI或首个静默","status":1},{"type":"fixed","value":"2","label":"[2]服务端登录-SDK UI","status":1},{"type":"fixed","value":"3","label":"[3]服务端登录-SDK UI-初次静默","status":1}]', '[]', '[]', '[{"source_type":"fixed","value":"0","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config,flow_app.hw_channel_config', 'pkg_config', 'sdkConfig', 'SDK配置', 20, 'login_plats', '登录平台', 'multiSelect', 'array', '旧 app_param1 第 1 位语义字段；平台到登录方式由 FlowApp 构建表单时注入，不用选项分组。', '[{"type":"fixed","value":"guest","label":"[guest]游客","status":1},{"type":"fixed","value":"dmm","label":"[dmm]DMM","status":1},{"type":"fixed","value":"gg","label":"[gg]Google","status":1},{"type":"fixed","value":"account","label":"[account]账号密码","status":1},{"type":"fixed","value":"transfer","label":"[transfer]引继码","status":1},{"type":"fixed","value":"fb","label":"[fb]Facebook","status":1},{"type":"fixed","value":"ap","label":"[ap]Apple","status":1},{"type":"fixed","value":"vk","label":"[vk]俄罗斯VKontakte","status":1},{"type":"fixed","value":"huawei","label":"[huawei]Huawei","status":1},{"type":"fixed","value":"toss","label":"[toss]TOSS","status":1},{"type":"fixed","value":"tiktok","label":"[tiktok]TIKTOK","status":1}]', '[]', '[{"type":"required","message":"请选择登录平台"}]', '[{"source_type":"fixed","value":"guest","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-03 18:25:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'sdkConfig', 'SDK配置', 30, 'rank_enabled', '开启排行榜', 'radio', 'string', '旧 app_param1 排行榜开关。', '[{"type":"fixed","value":"1","label":"是","status":1},{"type":"fixed","value":"0","label":"否","status":1}]', '[]', '[]', '[{"source_type":"fixed","value":"0","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'sdkConfig', 'SDK配置', 40, 'server_notify', '服务端支付回调', 'switch', 'string', '旧 app_param1 服务端回调开关。', '[]', '[]', '[]', '[{"source_type":"fixed","value":"0","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.hw_channel_config', 'hw_channel_config', 'sdkConfig', 'SDK配置', 50, 'app_api_region', '应用API地区', 'select', 'string', '旧 app_param1 应用 API 地区。', '[{"type":"fixed","value":"sg","label":"新加坡","status":1},{"type":"fixed","value":"us","label":"美国","status":1},{"type":"fixed","value":"jp","label":"日本","status":1}]', '[]', '[]', '[{"source_type":"additional","source_field":"mother_id","additional_key":"center_api_region","overwrite":"always"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'sdkConfig', 'SDK配置', 60, 'charge_fail_callback', '充值失败回调', 'switch', 'string', '旧 app_param1 充值失败回调开关。', '[]', '[]', '[]', '[{"source_type":"fixed","value":"0","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.hw_channel_config', 'hw_channel_config', 'sdkConfig', 'SDK配置', 65, 'center_api_region', '母应用中心节点', 'readonlyText', 'string', '保存时从所选母应用读取。', '[]', '[]', '[]', '[{"source_type":"additional","source_field":"mother_id","additional_key":"center_api_region","overwrite":"always"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config,flow_app.hw_channel_config', 'pkg_config', 'sdkConfig', 'SDK配置', 70, 'app_param1', 'app_param1', 'readonlyText', 'string', '格式：^{登录平台}^{母应用中心节点}^{是否开启排行榜}^{登录模式}^{是否服务端支付回调}^{单app中心节点}^{充值失败回调}', '[]', '[]', '[]', '[{"source_type":"template","template":"^{login_plats}^{center_api_region}^{rank_enabled}^{login_mode}^{server_notify}^{app_api_region}^{charge_fail_callback}","overwrite":"always"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'platformConfig', '平台配置', 20, 'firebase_json', 'Firebase客户端配置', 'hidden', 'string', '由上传文件读取。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'platformConfig', '平台配置', 30, 'firebase_service_json', 'Firebase服务端配置', 'hidden', 'string', '由上传文件读取。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'platformConfig', '平台配置', 40, 'amazon_auth_key', 'Amazon认证Key', 'hidden', 'string', '由上传文件读取。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.hw_channel_config', 'hw_channel_config', 'platformConfig', '平台配置', 50, 'firebase_project_id', 'project_id', 'readonlyText', 'string', '上传客户端文件自动解析，服务端校验登录用', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'platformConfig', '平台配置', 60, 'firebase_app_id', '(firebase|huawei)_app_id', 'readonlyText', 'string', '上传文件自动解析，firebase事件上报用', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 20, 'applovin_account', 'Applovin账号', 'select', 'string', '选择后由保存管线补齐 SDK/API Key。', '[{"type":"fixed","value":"jinshigames","label":"jinshigames","status":1},{"type":"fixed","value":"xgch","label":"香港初海","status":1},{"type":"fixed","value":"hkhudong","label":"香港互动","status":1},{"type":"fixed","value":"outside","label":"外部H","status":1}]', '[]', '[]', '[{"source_type":"fixed","value":"jinshigames","overwrite":"empty"}]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 30, 'applovin_sdk_key', 'Applovin SDK Key', 'staticText', 'string', '由 Applovin 账号派生。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 40, 'applovin_api_key', 'Applovin API Key', 'staticText', 'string', '由 Applovin 账号派生。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 50, 'appsflyer_appid', 'AppsFlyer AppID', 'text', 'string', '媒体归因配置。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 60, 'appsflyer_devkey', 'AppsFlyer DevKey', 'text', 'string', '媒体归因配置，保存时生成签名字段。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00'),
('json_child', 'flow_app', 'flow_app.pkg_config', 'pkg_config', 'mediaConfig', '媒体配置', 70, 'solar_app_key', 'Solar App Key', 'text', 'string', '媒体归因配置，保存时生成签名字段。', '[]', '[]', '[]', '[]', '[]', 0, 1, NOW(), '2026-07-02 16:30:00')
ON DUPLICATE KEY UPDATE
  `field_category` = VALUES(`field_category`),
  `parent_json_field` = VALUES(`parent_json_field`),
  `json_field` = VALUES(`json_field`),
  `section_key` = VALUES(`section_key`),
  `section_title` = VALUES(`section_title`),
  `sort_order` = VALUES(`sort_order`),
  `field_label` = VALUES(`field_label`),
  `component` = VALUES(`component`),
  `value_type` = VALUES(`value_type`),
  `help` = VALUES(`help`),
  `option_config` = VALUES(`option_config`),
  `linkage_rules` = VALUES(`linkage_rules`),
  `validation_rules` = VALUES(`validation_rules`),
  `auto_fill_rules` = VALUES(`auto_fill_rules`),
  `additional_fields` = VALUES(`additional_fields`),
  `allow_data_scope` = VALUES(`allow_data_scope`),
  `status` = VALUES(`status`),
  `updated_at` = VALUES(`updated_at`);
