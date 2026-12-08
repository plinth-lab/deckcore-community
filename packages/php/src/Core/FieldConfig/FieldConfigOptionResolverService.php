<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置 option source 定位与递归解析服务。
 *
 * 该服务只处理已经映射的字段配置行和 option_config 结构，不访问数据库；
 * 行提供器由 TP5 facade 注入，从而保留字段配置表和宿主查询边界。
 */
class FieldConfigOptionResolverService
{
    /** @var FieldConfigOptions */
    private $options;

    /** @var callable */
    private $rowsProvider;

    /**
     * @param FieldConfigOptions $options option_config 解析器。
     * @param callable $rowsProvider 返回已映射字段配置行。
     */
    public function __construct(FieldConfigOptions $options, callable $rowsProvider)
    {
        $this->options = $options;
        $this->rowsProvider = $rowsProvider;
    }

    /**
     * 查找字段选项配置；表专属字段优先，通用字段按 feature/module/common 降级。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段标识。
     * @param array $context feature_key、module。
     * @return array
     */
    public function findField($tableName, $fieldKey, array $context = [])
    {
        $tableName = (string)$tableName;
        $fieldKey = (string)$fieldKey;
        $fallback = null;
        $fallbackRank = -1;
        $featureKey = isset($context['feature_key']) ? trim((string)$context['feature_key']) : '';
        $module = isset($context['module']) ? trim((string)$context['module']) : '';

        foreach (call_user_func($this->rowsProvider) as $row) {
            if (!is_array($row) || DataValue::string($row, 'field_key') !== $fieldKey) {
                continue;
            }
            $rowTable = DataValue::string($row, 'table_name');
            $fieldKind = DataValue::string($row, 'field_kind');
            if ($tableName !== '' && $rowTable === $tableName) {
                return $row;
            }
            if ($fieldKind !== 'common') {
                continue;
            }
            $rank = $this->commonScopeRank(DataValue::string($row, 'scope_key'), $featureKey, $module);
            if ($rank >= 0 && $rank > $fallbackRank) {
                $fallback = $row;
                $fallbackRank = $rank;
            }
        }

        return $fallback === null ? [] : $fallback;
    }

    /**
     * 从字段配置行解析 option_config。
     *
     * @param array $row 字段配置行。
     * @return array
     */
    public function fromRow(array $row)
    {
        return isset($row['option_config']) && is_array($row['option_config'])
            ? $row['option_config']
            : $this->options->fromRow($row);
    }

    /**
     * 解析 field source 指向的字段配置，防止同名业务字段覆盖通用字段选项。
     *
     * @param array $row 当前字段配置行。
     * @param array $seen 已访问的 source 标识。
     * @param array $context feature_key、module。
     * @return array
     */
    public function resolveFromRow(array $row, array $seen = [], array $context = [])
    {
        $config = $this->fromRow($row);
        $fieldSources = $this->options->fieldSources($config);
        if (empty($fieldSources)) {
            return $config;
        }

        $source = $fieldSources[0];
        $sourceTable = DataValue::string($source, 'source_table_name', DataValue::string($source, 'table_name'));
        $sourceField = DataValue::string($source, 'source_field_key', DataValue::string($source, 'field_key'));
        if ($sourceField === '') {
            return [];
        }

        $scope = $sourceTable . ':' . $sourceField;
        if (isset($seen[$scope])) {
            return [];
        }
        $seen[$scope] = true;

        $sourceRow = $this->findField($sourceTable, $sourceField, $context);
        if (empty($sourceRow)) {
            return [];
        }
        return $this->resolveFromRow($sourceRow, $seen, $context);
    }

    private function commonScopeRank($scope, $featureKey, $module)
    {
        if ($scope === '' || $scope === 'all') {
            return 1;
        }
        if ($module !== '' && $scope === 'module:' . $module) {
            return 2;
        }
        if ($featureKey !== '' && $scope === 'feature:' . $featureKey) {
            return 3;
        }
        return -1;
    }
}
