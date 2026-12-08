<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 字段配置运行时支持核心契约。
 */
interface FieldConfigSupportInterface
{
    /**
     * 返回带有代码字段引用的新 support 实例。
     *
     * @param array $codeFieldsByTable table => code fields。
     * @return static
     */
    public function withCodeFields(array $codeFieldsByTable);

    /**
     * 返回当前字段配置数据库连接。
     *
     * @return mixed
     */
    public function database();

    /**
     * 构建指定业务表的字段配置运行时。
     *
     * @param string $tableName 业务表名。
     * @param array $context feature_key、module。
     * @return FieldConfigRuntime
     */
    public function runtime($tableName, array $context = []);

    /**
     * 返回当前字段配置上下文的数据工厂。
     *
     * @param string $tableName 默认业务表名。
     * @return FieldConfigDataFactory
     */
    public function dataFactory($tableName = '');

    /**
     * 查询指定业务表可用字段配置行。
     *
     * @param string $tableName 业务表名。
     * @param array $context feature_key、module。
     * @return array
     */
    public function runtimeRows($tableName, array $context = []);

    /**
     * 查询字段配置列表行。
     *
     * @param bool $includeDisabled 是否包含停用行。
     * @return array
     */
    public function allRows($includeDisabled = false);

    /**
     * 映射字段配置数据库原始行为统一结构。
     *
     * @param array $row 原始数据库行。
     * @return array
     */
    public function mapRow(array $row);

    /**
     * 归一化字段配置保存数据并校验扩展字段规则。
     *
     * @param array $data 待保存表单数据。
     * @return array
     */
    public function normalizePayload(array $data);

    /**
     * 规范化并校验待持久化字段配置。
     *
     * @param string $tableName 目标表名。
     * @param array $data 待保存数据。
     * @param array $jsonFields 扩展 JSON 容器列。
     * @param array $options 附加选项。
     * @return array
     */
    public function prepareSave($tableName, array $data, array $jsonFields = [], array $options = []);

    /**
     * 解析单个字段值的显示名称。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段键。
     * @param mixed $value 字段值。
     * @param string $default 默认值。
     * @param array $context 上下文。
     * @return string
     */
    public function optionLabel($tableName, $fieldKey, $value, $default = '', array $context = []);

    /**
     * 返回字段选项 value => label 映射。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段键。
     * @param array $context 上下文。
     * @return array
     */
    public function optionLabelMap($tableName, $fieldKey, array $context = []);

    /**
     * 查询启用的 JSON 容器字段列表。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function jsonFields(array $params = []);

    /**
     * 查询字段配置目录选项。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function fields(array $params = []);

    /**
     * 返回可用于数据范围规则配置的字段清单。
     *
     * @param string $tableName 业务表名。
     * @param bool $includeOptions 是否附加选项。
     * @return array
     */
    public function dataScopeFieldItems($tableName = '', $includeOptions = false);

    /**
     * 查询字段选项列表或流式/整包响应。
     *
     * @param array $params 查询参数。
     * @param array $allowedRuntimeFilterKeys 允许的运行时过滤键。
     * @param array $scopeConditions 数据范围条件。
     * @return mixed
     */
    public function options(array $params = [], array $allowedRuntimeFilterKeys = [], array $scopeConditions = []);

    /**
     * 返回字段选项元数据。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function optionMeta(array $params = []);

    /**
     * 查找用于选项解析的字段配置。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段键。
     * @param array $context 上下文。
     * @return array|null
     */
    public function findFieldForOptions($tableName, $fieldKey, array $context = []);

    /**
     * 从字段行提取原始 option config。
     *
     * @param array $row 字段行。
     * @return array
     */
    public function optionConfigFromRow(array $row);

    /**
     * 递归解析字段 option config。
     *
     * @param array $row 字段行。
     * @param array $seen 循环引用保护集合。
     * @param array $context 上下文。
     * @return array
     */
    public function resolveOptionConfigFromRow(array $row, array $seen = [], array $context = []);

    /**
     * 预热查表选项缓存。
     *
     * @param mixed $cache 缓存对象。
     * @param array $options 预热配置。
     * @return array
     */
    public function prewarmTableOptionCache($cache, array $options = []);

    /**
     * 按配置读取或缓存整张查表选项列表。
     *
     * @param array $source 查表来源配置。
     * @param mixed $cache 缓存对象。
     * @param int $defaultTtl 默认缓存 TTL。
     * @return array
     */
    public function tableOptionItemsCached(array $source, $cache = null, $defaultTtl = 3600);
}
