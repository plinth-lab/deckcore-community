<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 组装可用于数据权限配置的字段目录。
 *
 * 该服务只处理已经映射的字段配置行；字段读取和选项读取由调用方注入，
 * 这样数据权限目录不会直接持有数据库连接，也不会复制选项解析流程。
 */
class FieldConfigDataScopeFieldService
{
    /**
     * 返回允许作为数据权限配置的字段。
     *
     * @param string $tableName 业务作用域，空字符串表示全部可用字段。
     * @param bool $includeOptions 是否附带字段选项。
     * @param callable $rowsProvider 返回已映射字段配置行。
     * @param callable $optionsProvider 按 scope_key 和 field_code 返回选项结果。
     * @return array
     */
    public function items($tableName, $includeOptions, callable $rowsProvider, callable $optionsProvider)
    {
        $items = [];
        $seen = [];
        foreach (call_user_func($rowsProvider) as $row) {
            if ((int)DataValue::value($row, 'allow_data_scope', 0) !== 1) {
                continue;
            }

            $fieldKey = DataValue::string($row, 'field_key');
            if ($fieldKey === '' || isset($seen[$fieldKey])) {
                continue;
            }

            $rowTable = DataValue::string($row, 'table_name');
            $fieldKind = DataValue::string($row, 'field_kind');
            if ($fieldKind === 'table_json') {
                continue;
            }
            if ($tableName !== '' && $rowTable !== '' && $rowTable !== $tableName) {
                continue;
            }

            $item = [
                'label' => DataValue::string($row, 'field_label', $fieldKey),
                'value' => $fieldKey,
                'field_code' => $fieldKey,
                'scope_key' => $rowTable === '' ? 'all' : $rowTable,
                'field_category' => $fieldKind,
                'allow_data_scope' => 1,
            ];
            if ($includeOptions) {
                $scopeKey = $rowTable !== '' ? $rowTable : (string)$tableName;
                $options = call_user_func($optionsProvider, $scopeKey, $fieldKey);
                $item['children'] = isset($options['items']) && is_array($options['items'])
                    ? $options['items']
                    : [];
            }

            $seen[$fieldKey] = true;
            $items[] = $item;
        }

        return $items;
    }
}
