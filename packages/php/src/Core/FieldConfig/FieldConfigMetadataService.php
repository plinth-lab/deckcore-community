<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置页 metadata 组装器。
 *
 * 该服务只负责把连接、表、列和字段来源组装成配置页选项；实际数据访问和
 * 字段配置行解析由调用方通过回调提供，从而避免 metadata service 持有数据库
 * 连接或复制 FieldConfigSupport 的缓存生命周期。
 */
class FieldConfigMetadataService
{
    private $options;

    public function __construct(?FieldConfigOptions $options = null)
    {
        $this->options = $options ?: new FieldConfigOptions();
    }

    /**
     * 组装 JSON 容器字段目录；调用方负责查询和缺表策略。
     *
     * @param array $params 支持 scope_key、历史 table_name、value_mode 和 include_root。
     * @param callable $rowsProvider 按作用域返回已映射行。
     * @return array 包含 items 的目录结果。
     */
    public function jsonFields(array $params, callable $rowsProvider)
    {
        $tableName = DataValue::string($params, 'scope_key', DataValue::string($params, 'table_name'));
        $valueMode = DataValue::string($params, 'value_mode', 'field');
        $items = [];
        foreach (call_user_func($rowsProvider, $tableName) as $mapped) {
            if ((isset($mapped['field_kind']) ? (string)$mapped['field_kind'] : '') !== 'table_json') {
                continue;
            }
            if ($tableName !== '' && (isset($mapped['table_name']) ? (string)$mapped['table_name'] : '') !== $tableName) {
                continue;
            }
            $table = isset($mapped['table_name']) ? (string)$mapped['table_name'] : '';
            $field = isset($mapped['field_key']) ? (string)$mapped['field_key'] : '';
            if ($table === '' || $field === '') {
                continue;
            }
            $value = $valueMode === 'container' ? $field : $table . '.' . $field;
            $items[] = [
                'label' => $value,
                'value' => $value,
                'scope_key' => $table,
                'field_code' => $field,
                'field_category' => 'table_json',
            ];
        }
        if (DataValue::boolInt(DataValue::value($params, 'include_root', 0)) === 1) {
            array_unshift($items, [
                'label' => '普通字段(root)',
                'value' => 'root',
                'scope_key' => $tableName === '' ? 'all' : $tableName,
                'field_code' => 'root',
                'field_category' => 'common',
            ]);
        }
        return ['items' => $items];
    }

    /**
     * 返回配置页需要的连接、表、列或 field source metadata。
     *
     * @param array $params kind=connections|tables|columns|field_sources。
     * @param callable $rowsProvider 返回已映射字段配置行。
     * @param callable $configProvider 从行取得选项配置。
     * @param callable $connectionsProvider 返回连接名列表。
     * @param callable $tablesProvider 按连接返回表名列表。
     * @param callable $columnsProvider 按表和连接返回列名列表。
     * @return array
     */
    public function optionMeta(
        array $params,
        callable $rowsProvider,
        callable $configProvider,
        callable $connectionsProvider,
        callable $tablesProvider,
        callable $columnsProvider
    ) {
        $kind = DataValue::string($params, 'kind', 'connections');
        if ($kind === 'connections') {
            $items = [];
            foreach (call_user_func($connectionsProvider) as $connection) {
                $items[] = [
                    'label' => $connection === '' ? '默认连接' : $connection,
                    'value' => $connection,
                    'type' => 'mysql',
                ];
            }
            return ['items' => $items];
        }

        if ($kind === 'tables') {
            $items = [];
            $connection = DataValue::string($params, 'connection');
            foreach (call_user_func($tablesProvider, $connection) as $table) {
                $items[] = ['label' => $table, 'value' => $table];
            }
            return ['items' => $items];
        }

        if ($kind === 'columns') {
            $tableName = DataValue::safeIdentifier(DataValue::string($params, 'table_name'), true);
            if ($tableName === '') {
                return ['items' => []];
            }
            $items = [];
            $connection = DataValue::string($params, 'connection');
            foreach (call_user_func($columnsProvider, $tableName, $connection) as $column) {
                $items[] = ['label' => $column, 'value' => $column];
            }
            return ['items' => $items];
        }

        if ($kind === 'field_sources') {
            return ['items' => $this->fieldSourceItems($rowsProvider, $configProvider)];
        }

        return ['items' => []];
    }

    private function fieldSourceItems(callable $rowsProvider, callable $configProvider)
    {
        $groups = [];
        $seen = [];
        foreach (call_user_func($rowsProvider) as $row) {
            $fieldKind = DataValue::string($row, 'field_kind');
            $fieldKey = DataValue::string($row, 'field_key');
            if ($fieldKind === 'table_json' || $fieldKey === '') {
                continue;
            }

            $optionConfig = call_user_func($configProvider, $row);
            if (empty($optionConfig) || !empty($this->options->fieldSources($optionConfig))) {
                continue;
            }

            $tableName = DataValue::string($row, 'table_name');
            $groupValue = $tableName === '' ? 'common' : $tableName;
            $groupLabel = $tableName === '' ? '通用字段' : $tableName;
            $dedupeKey = $groupValue . ':' . $fieldKey;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            if (!isset($groups[$groupValue])) {
                $groups[$groupValue] = [
                    'label' => $groupLabel,
                    'value' => $groupValue,
                    'children' => [],
                ];
            }
            $label = DataValue::string($row, 'field_label', $fieldKey);
            $groups[$groupValue]['children'][] = [
                'label' => $label . '[' . $fieldKey . ']',
                'value' => $groupValue . ':' . $fieldKey,
                'scope_key' => $tableName === '' ? 'all' : $tableName,
                'field_code' => $fieldKey,
                'field_category' => $fieldKind,
            ];
        }
        return array_values($groups);
    }
}
