<?php

namespace Plinth\DeckCore\Core\Service;

use Plinth\DeckCore\Core\DataScope\DataScopeResolver;
use Plinth\DeckCore\Core\DataScope\ScopeResolution;
use Plinth\DeckCore\Core\Storage\SchemaRepositoryInterface;
use Plinth\DeckCore\Core\Cache\CacheManagerInterface;

/** Resolves complete field-option snapshots through metadata and optional cache providers. */
class OptionResolver
{
    private $schemaRepo;
    private $dataScopeResolver;
    private $db;
    private $cache;

    public function __construct(
        SchemaRepositoryInterface $schemaRepo,
        DataScopeResolver $dataScopeResolver,
        $db = null,
        ?CacheManagerInterface $cache = null
    ) {
        $this->schemaRepo = $schemaRepo;
        $this->dataScopeResolver = $dataScopeResolver;
        $this->db = $db;
        $this->cache = $cache;
    }

    /**
     * 解析字段选项（核心方法）
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param string $fieldKey   字段键
     * @param array  $context    上下文（用于级联）
     * @param array  $subject    权限主体
     * @return array 选项数组 [['value' => 1, 'label' => '选项1'], ...]
     */
    public function resolveOptions(
        string $featureKey,
        string $scopeKey,
        string $fieldKey,
        array $context = [],
        array $subject = []
    ): array {
        // 1. 获取字段配置
        $config = $this->getFieldConfig($featureKey, $scopeKey, $fieldKey);

        if (empty($config)) {
            return [];
        }

        // 2. 获取原始选项
        $options = $this->getRawOptions($config);

        // 3. 应用分组过滤（级联）
        if (isset($config['groupBy'])) {
            $options = $this->filterByGroup($options, $config, $context);
        }

        // 4. 应用权限过滤
        if (!empty($subject)) {
            $scopeResolutions = $this->resolveFieldScopes($featureKey, [$fieldKey], $subject);
            $resolution = isset($scopeResolutions[$fieldKey])
                ? $scopeResolutions[$fieldKey]
                : ScopeResolution::empty('field');
            $options = $this->filterByDataScopeResolution($options, $resolution);
        }

        return array_values($options);
    }

    /**
     * 批量解析多个字段选项（优化版，避免 N+1 问题）
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param array  $fieldKeys  字段键数组
     * @param array  $context    上下文
     * @param array  $subject    权限主体
     * @return array ['field1' => [...], 'field2' => [...]]
     */
    public function batchResolveOptions(
        string $featureKey,
        string $scopeKey,
        array $fieldKeys,
        array $context = [],
        array $subject = []
    ): array {
        // 批量获取字段配置
        $configs = $this->batchGetFieldConfigs($featureKey, $scopeKey, $fieldKeys);
        $scopeResolutions = !empty($subject) && !empty($fieldKeys)
            ? $this->resolveFieldScopes($featureKey, $fieldKeys, $subject)
            : [];

        // 按类型分组（优化查询）
        $dynamicFields = [];
        $result = [];

        foreach ($fieldKeys as $fieldKey) {
            if (!isset($configs[$fieldKey])) {
                $result[$fieldKey] = [];
                continue;
            }

            $config = $configs[$fieldKey];
            $type = isset($config['type']) ? $config['type'] : 'fixed';

            if ($type === 'dynamic') {
                $dynamicFields[$fieldKey] = $config;
            } else {
                $options = $this->getRawOptions($config);
                if (isset($config['groupBy'])) {
                    $options = $this->filterByGroup($options, $config, $context);
                }
                if (!empty($subject)) {
                    $options = $this->filterByDataScopeResolution(
                        $options,
                        isset($scopeResolutions[$fieldKey]) ? $scopeResolutions[$fieldKey] : ScopeResolution::empty('field')
                    );
                }
                $result[$fieldKey] = array_values($options);
            }
        }

        // 批量查询动态选项（优化：一次查询多张表）
        if (!empty($dynamicFields)) {
            $dynamicResults = $this->batchQueryDynamicOptions(
                $dynamicFields,
                $context,
                $subject,
                $featureKey,
                $scopeResolutions
            );
            $result = array_merge($result, $dynamicResults);
        }

        return $result;
    }

    /**
     * 批量获取字段配置
     */
    private function batchGetFieldConfigs(string $featureKey, string $scopeKey, array $fieldKeys): array
    {
        // 获取整个 Schema
        $schema = $this->schemaRepo->findByKey($featureKey);

        if (empty($schema) || empty($schema['option_json'])) {
            return [];
        }

        $optionConfig = json_decode($schema['option_json'], true);
        if (!is_array($optionConfig)) {
            return [];
        }

        // 提取需要的字段配置
        $configs = [];
        foreach ($fieldKeys as $fieldKey) {
            if (isset($optionConfig[$fieldKey])) {
                $configs[$fieldKey] = $optionConfig[$fieldKey];
            }
        }

        return $configs;
    }

    /**
     * 批量查询动态选项（优化：按表分组查询）
     */
    private function batchQueryDynamicOptions(
        array $dynamicFields,
        array $context,
        array $subject,
        string $featureKey,
        array $scopeResolutions = []
    ): array {
        $result = [];

        // 按 sourceTable 分组
        $fieldsByTable = [];
        foreach ($dynamicFields as $fieldKey => $config) {
            $table = $config['sourceTable'];
            $fieldsByTable[$table][] = ['fieldKey' => $fieldKey, 'config' => $config];
        }

        // 按表批量查询
        foreach ($fieldsByTable as $table => $fields) {
            $tableResult = $this->queryTableOptionsForMultipleFields($table, $fields);

            // 分配结果到各个字段
            foreach ($fields as $field) {
                $fieldKey = $field['fieldKey'];
                $config = $field['config'];

                $options = isset($tableResult[$fieldKey]) ? $tableResult[$fieldKey] : [];

                // 应用分组过滤
                if (isset($config['groupBy'])) {
                    $options = $this->filterByGroup($options, $config, $context);
                }

                // 应用权限过滤
                if (!empty($subject)) {
                    $options = $this->filterByDataScopeResolution(
                        $options,
                        isset($scopeResolutions[$fieldKey]) ? $scopeResolutions[$fieldKey] : ScopeResolution::empty('field')
                    );
                }

                $result[$fieldKey] = array_values($options);
            }
        }

        return $result;
    }

    /**
     * 从单表查询多个字段的选项（一次查询）
     */
    private function queryTableOptionsForMultipleFields(string $table, array $fields): array
    {
        if (empty($fields) || !$this->db) {
            return [];
        }

        $table = $this->safeIdentifier($table, 'sourceTable');

        // 构建联合查询（优化：一次查询获取所有字段）
        $selectParts = [];
        $fieldMapping = [];
        foreach ($fields as $index => $field) {
            $config = $field['config'];
            $fieldKey = $field['fieldKey'];

            foreach (['sourceTable', 'keyField', 'valueField'] as $requiredField) {
                if (empty($config[$requiredField])) {
                    throw new \InvalidArgumentException('Dynamic option config missing required field: ' . $requiredField);
                }
            }
            if ($this->safeIdentifier($config['sourceTable'], 'sourceTable') !== $table) {
                throw new \InvalidArgumentException('Dynamic option sourceTable group mismatch');
            }
            if (!empty($config['whereClause'])) {
                throw new \InvalidArgumentException('Dynamic option whereClause must use a filtered database view');
            }

            $keyField = $this->safeIdentifier($config['keyField'], 'keyField');
            $valueField = $this->safeIdentifier($config['valueField'], 'valueField');
            $alias = "field{$index}";

            // 为每个字段创建别名
            $selectParts[] = "{$keyField} as {$alias}_value";
            $selectParts[] = "{$valueField} as {$alias}_label";

            if (isset($config['groupBy']['parentField'])) {
                $parentField = $this->safeIdentifier($config['groupBy']['parentField'], 'groupBy.parentField');
                $selectParts[] = "{$parentField} as {$alias}_parent";
            }

            $fieldMapping[$alias] = $fieldKey;
        }

        // 去重
        $selectParts = array_unique($selectParts);

        $orderByClause = '';
        foreach ($fields as $field) {
            if (!empty($field['config']['orderBy']) && is_string($field['config']['orderBy'])) {
                $candidate = trim((string)$field['config']['orderBy']);
                if ($candidate !== '' && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\s+(ASC|DESC))?$/i', $candidate)) {
                    $orderByClause = ' ORDER BY ' . $candidate;
                    break;
                }
            }
        }

        $sql = "SELECT " . implode(', ', $selectParts) . " FROM {$table}" . $orderByClause;

        // 执行查询
        $rows = $this->db->query($sql);

        // 按字段分组结果
        $result = [];
        foreach ($fieldMapping as $alias => $fieldKey) {
            $result[$fieldKey] = [];
        }

        foreach ($rows as $row) {
            foreach ($fieldMapping as $alias => $fieldKey) {
                $option = [
                    'value' => $row["{$alias}_value"],
                    'label' => $row["{$alias}_label"],
                ];

                if (isset($row["{$alias}_parent"])) {
                    $option['parentValue'] = $row["{$alias}_parent"];
                }

                $result[$fieldKey][] = $option;
            }
        }

        return $result;
    }

    /**
     * 获取字段配置
     */
    private function getFieldConfig(string $featureKey, string $scopeKey, string $fieldKey): array
    {
        // 从 schema_config 读取配置
        $schema = $this->schemaRepo->findByKey($featureKey);

        if (empty($schema)) {
            return [];
        }

        // 解析 option_json
        $optionJson = isset($schema['option_json']) ? $schema['option_json'] : '';
        if (empty($optionJson)) {
            return [];
        }

        $optionConfig = json_decode($optionJson, true);
        if (!is_array($optionConfig)) {
            return [];
        }

        return isset($optionConfig[$fieldKey]) ? $optionConfig[$fieldKey] : [];
    }

    /**
     * 获取原始选项
     */
    private function getRawOptions(array $config): array
    {
        $type = isset($config['type']) ? $config['type'] : 'fixed';

        switch ($type) {
            case 'fixed':
                return $this->getFixedOptions($config);
            case 'dynamic':
                return $this->getDynamicOptions($config);
            case 'dict':
                return $this->getDictOptions($config);
            default:
                return [];
        }
    }

    /**
     * 获取固定选项
     */
    private function getFixedOptions(array $config): array
    {
        if (!isset($config['items']) || !is_array($config['items'])) {
            return [];
        }

        return $config['items'];
    }

    /**
     * 获取动态选项（从数据库查询）
     */
    private function getDynamicOptions(array $config): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection not configured for dynamic options');
        }

        // 验证必填字段
        $required = ['sourceTable', 'keyField', 'valueField'];
        foreach ($required as $field) {
            if (empty($config[$field])) {
                throw new \InvalidArgumentException("Dynamic option config missing required field: {$field}");
            }
        }

        // 检查是否启用缓存
        $cacheEnabled = isset($config['cacheEnabled']) && $config['cacheEnabled'];
        $cacheTTL = isset($config['cacheTTL']) ? (int)$config['cacheTTL'] : 300;

        if ($cacheEnabled && $this->cache) {
            // 使用缓存
            // v2 snapshots are exhaustive; never reuse the historical 500/1000-row cache entries.
            $cacheKey = $this->buildCacheKey('dynamic_options_v2', $config);

            return $this->cache->tags(['options', 'dynamic'])->remember(
                $cacheKey,
                $cacheTTL,
                function () use ($config) {
                    return $this->queryDynamicOptions($config);
                }
            );
        }

        // 直接查询
        return $this->queryDynamicOptions($config);
    }

    /**
     * 实际执行动态选项查询
     */
    private function queryDynamicOptions(array $config): array
    {
        $sourceTable = $this->safeIdentifier($config['sourceTable'], 'sourceTable');
        $keyField = $this->safeIdentifier($config['keyField'], 'keyField');
        $valueField = $this->safeIdentifier($config['valueField'], 'valueField');

        // 构建查询
        $sql = "SELECT {$keyField} as value, {$valueField} as label";

        // 如果有分组配置，查询父级字段
        if (isset($config['groupBy']['parentField'])) {
            $parentField = $this->safeIdentifier($config['groupBy']['parentField'], 'groupBy.parentField');
            $sql .= ", {$parentField} as parentValue";
        }

        $sql .= " FROM {$sourceTable}";

        if (!empty($config['whereClause'])) {
            throw new \InvalidArgumentException('Dynamic option whereClause must use a filtered database view');
        }

        if (!empty($config['orderBy'])) {
            $sql .= ' ORDER BY ' . $this->safeOrderBy($config['orderBy']);
        }

        return (array)$this->db->query($sql);
    }

    /** Metadata SQL only accepts identifiers, never expressions or user-provided clauses. */
    private function safeIdentifier($value, $field)
    {
        $value = trim((string)$value);
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?$/', $value) !== 1) {
            throw new \InvalidArgumentException('Invalid dynamic option identifier: ' . (string)$field);
        }
        return $value;
    }

    /** ORDER BY is limited to comma-separated identifiers with optional ASC/DESC direction. */
    private function safeOrderBy($value)
    {
        $parts = [];
        foreach (explode(',', (string)$value) as $item) {
            $item = trim($item);
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?)(?:\s+(ASC|DESC))?$/i', $item, $matches) !== 1) {
                throw new \InvalidArgumentException('Invalid dynamic option orderBy');
            }
            $parts[] = $matches[1] . (isset($matches[2]) ? ' ' . strtoupper($matches[2]) : '');
        }
        return implode(', ', $parts);
    }

    /**
     * 构建缓存键
     */
    private function buildCacheKey(string $prefix, array $config): string
    {
        $parentField = isset($config['groupBy']['parentField'])
            ? $this->safeIdentifier($config['groupBy']['parentField'], 'groupBy.parentField')
            : '';
        $orderBy = !empty($config['orderBy']) ? $this->safeOrderBy($config['orderBy']) : '';
        $parts = [
            $prefix,
            $this->safeIdentifier(isset($config['sourceTable']) ? $config['sourceTable'] : '', 'sourceTable'),
            $this->safeIdentifier(isset($config['keyField']) ? $config['keyField'] : '', 'keyField'),
            $this->safeIdentifier(isset($config['valueField']) ? $config['valueField'] : '', 'valueField'),
            $parentField,
            $orderBy,
        ];

        return implode(':', $parts);
    }

    /**
     * 获取字典选项
     */
    private function getDictOptions(array $config): array
    {
        if (empty($config['dictKey'])) {
            throw new \InvalidArgumentException('Dict option config missing dictKey');
        }

        throw new \RuntimeException('Dictionary option provider is not configured');
    }

    /**
     * 应用分组过滤（级联）
     */
    private function filterByGroup(array $options, array $config, array $context): array
    {
        if (!isset($config['groupBy']['dependsOn'])) {
            return $options;
        }

        $dependsOn = $config['groupBy']['dependsOn'];

        // 检查上下文中是否有依赖字段的值
        if (!isset($context[$dependsOn])) {
            // 如果没有父级值，根据 cascadeMode 决定行为
            $cascadeMode = isset($config['groupBy']['cascadeMode'])
                ? $config['groupBy']['cascadeMode']
                : 'filter';

            if ($cascadeMode === 'filter') {
                // 返回空数组（不显示任何选项）
                return [];
            }

            // cascadeMode = 'reset' 或其他，返回全部选项
            return $options;
        }

        $parentValue = $context[$dependsOn];

        // 过滤出 parentValue 匹配的选项
        return array_filter($options, function ($option) use ($parentValue) {
            if (!isset($option['parentValue'])) {
                return false;
            }

            // 支持字符串和数值比较
            return (string)$option['parentValue'] === (string)$parentValue;
        });
    }

    /**
     * Resolve all option fields through the shared field-level data-scope contract.
     *
     * @return array<string, ScopeResolution>
     */
    private function resolveFieldScopes(string $featureKey, array $fieldKeys, array $subject): array
    {
        $queryFields = [];
        foreach ($fieldKeys as $fieldKey) {
            $queryFields[(string)$fieldKey] = (string)$fieldKey;
        }

        $resolved = $this->dataScopeResolver->resolveFields($featureKey, $queryFields, $subject);
        $scopes = [];
        $fields = isset($resolved['fields']) && is_array($resolved['fields'])
            ? $resolved['fields']
            : [];
        foreach ($fields as $fieldKey => $field) {
            if (isset($field['resolution']) && $field['resolution'] instanceof ScopeResolution) {
                $scopes[$fieldKey] = $field['resolution'];
            }
        }

        return $scopes;
    }

    /** Filter option values without reinterpreting legacy resolver modes. */
    private function filterByDataScopeResolution(array $options, ScopeResolution $resolution): array
    {
        if ($resolution->isUnrestricted()) {
            return $options;
        }

        if ($resolution->isEmpty()) {
            return [];
        }

        $allowedValues = array_map('strval', $resolution->values());
        $excludedValues = array_map('strval', $resolution->excludedValues());
        if ($resolution->operator() === 'notIn') {
            return array_values(array_filter($options, function ($option) use ($excludedValues) {
                return !in_array((string)$option['value'], $excludedValues, true);
            }));
        }

        return array_values(array_filter($options, function ($option) use ($allowedValues) {
            $value = (string)$option['value'];
            return in_array($value, $allowedValues, true);
        }));
    }
}
