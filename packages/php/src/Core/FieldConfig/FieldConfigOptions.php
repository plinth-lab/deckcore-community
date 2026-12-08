<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;
use Plinth\DeckCore\Core\FieldConfig\OptionSourceNormalizer;

/** Parses, validates and renders fixed/table/API option-source configurations. */
class FieldConfigOptions
{
    /** @var OptionSourceNormalizer */
    private $sourceNormalizer;

    public function __construct()
    {
        $this->sourceNormalizer = new OptionSourceNormalizer();
    }

    public function fromRow(array $row)
    {
        return $this->normalize(DataValue::decodeJson(isset($row['option_config']) ? $row['option_config'] : '', []));
    }

    public function normalize(array $items)
    {
        return $this->normalizeItemsByMode($items, false);
    }

    public function normalizeForSave(array $items)
    {
        return $this->normalizeItemsByMode($items, true);
    }

    private function normalizeItemsByMode(array $items, $strict)
    {
        $normalized = [];
        $sourceType = '';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = $this->optionSourceType(isset($item['type']) ? $item['type'] : 'fixed');
            if ($sourceType === '') {
                $sourceType = $type;
            }
            if ($type !== $sourceType) {
                continue;
            }
            if ($type === 'auc') {
                $roleId = isset($item['role_id']) ? trim((string)$item['role_id']) : '';
                if (!preg_match('/^[1-9][0-9]*$/D', $roleId) || (float)$roleId > 2147483647) {
                    if ($strict) throw new \InvalidArgumentException('AUC 角色 ID 必须为正整数');
                    return [];
                }
                return [['type' => 'auc', 'role_id' => (int)$roleId,
                    'display_option' => $this->displayMode(isset($item['display_option']) ? $item['display_option'] : 'label')]];
            }
            if ($type === 'table') {
                return $this->normalizeTableSource($item);
            }
            if ($type === 'field') {
                return $this->normalizeFieldSource($item, true, $strict);
            }
            $fixed = $this->normalizeFixedItem($item);
            if (!empty($fixed)) {
                $normalized[] = $fixed;
            }
        }

        if ($strict) {
            $this->assertUniqueFixedValues($normalized);
        } else {
            $normalized = $this->deduplicateFixedValues($normalized);
        }
        return $normalized;
    }

    public function fixedItems(array $config)
    {
        $items = [];
        foreach ($config as $item) {
            if (is_array($item) && isset($item['type']) && $item['type'] === 'fixed') {
                $items[] = $item;
            }
        }
        return $items;
    }

    public function tableSources(array $config)
    {
        $items = [];
        foreach ($config as $item) {
            if (is_array($item) && isset($item['type']) && $item['type'] === 'table') {
                $items[] = $item;
            }
        }
        return $items;
    }

    public function fieldSources(array $config)
    {
        $items = [];
        foreach ($config as $item) {
            if (is_array($item) && isset($item['type']) && $item['type'] === 'field') {
                $items[] = $item;
            }
        }
        return $items;
    }

    public function apiItems(array $items)
    {
        $options = [];
        $groups = [];
        foreach ($this->normalizeItems($items) as $item) {
            if (isset($item['status']) && (int)$item['status'] === 0) {
                continue;
            }
            $value = (string)$item['value'];
            $label = isset($item['label']) && (string)$item['label'] !== '' ? (string)$item['label'] : $value;
            $displayOption = $this->displayMode(isset($item['display_option']) ? $item['display_option'] : 'label');
            $displayGroup = $this->displayMode(isset($item['display_group']) ? $item['display_group'] : 'label');
            $option = [
                'label' => $this->displayLabel($value, $label, $displayOption),
                'value' => $value,
            ];
            if (isset($item['additional_values']) && is_array($item['additional_values']) && !empty($item['additional_values'])) {
                $option['additional_values'] = $item['additional_values'];
            }
            $groupValue = isset($item['group_value']) ? (string)$item['group_value'] : (isset($item['group']) ? (string)$item['group'] : '');
            if ($groupValue !== '') {
                $groupLabel = isset($item['group_label']) && (string)$item['group_label'] !== '' ? (string)$item['group_label'] : $groupValue;
                if (!isset($groups[$groupValue])) {
                    $groups[$groupValue] = [
                        'label' => $this->displayLabel($groupValue, $groupLabel, $displayGroup),
                        'value' => $groupValue,
                        'children' => [],
                    ];
                }
                $groups[$groupValue]['children'][] = $option;
                continue;
            }
            $options[] = $option;
        }
        return array_merge(array_values($groups), $options);
    }

    public function apiItemsFromKeyValueTree($items)
    {
        if (is_string($items)) {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($items)) {
            return [];
        }
        return $this->apiItemsFromTreeLevel($items);
    }

    public function summary(array $items)
    {
        if (empty($items)) {
            return '<span></span>';
        }
        $lines = [];
        foreach ($items as $item) {
            if (isset($item['type']) && $item['type'] === 'auc') {
                $lines[] = 'AUC 角色 ' . (int)$item['role_id'];
                continue;
            }
            if (isset($item['type']) && $item['type'] === 'table') {
                $lines[] = '查表 ' . (isset($item['table_name']) ? $item['table_name'] : '') . ' ' . (isset($item['value_field']) ? $item['value_field'] : '') . '=>' . (isset($item['label_field']) ? $item['label_field'] : '');
                continue;
            }
            if (isset($item['type']) && $item['type'] === 'field') {
                $sourceTable = isset($item['source_table_name']) ? (string)$item['source_table_name'] : (isset($item['table_name']) ? (string)$item['table_name'] : '');
                $sourceField = isset($item['source_field_key']) ? (string)$item['source_field_key'] : (isset($item['field_key']) ? (string)$item['field_key'] : '');
                $lines[] = '复用字段 ' . ($sourceTable === '' ? '通用' : $sourceTable) . '.' . $sourceField;
                continue;
            }
            $group = isset($item['group_value']) && $item['group_value'] !== '' ? '[' . $item['group_value'] . '] ' : '';
            $lines[] = $group . (isset($item['value']) ? $item['value'] : '') . ' ' . (isset($item['label']) ? $item['label'] : '');
        }
        return '<span>' . implode('<br>', $lines) . '</span>';
    }

    public function displayMode($mode)
    {
        $mode = (string)$mode;
        return in_array($mode, ['label', 'value', 'value_label'], true) ? $mode : 'label';
    }

    public function displayLabel($value, $label, $mode)
    {
        $value = (string)$value;
        $label = $label === '' ? $value : (string)$label;
        if ($mode === 'value') {
            return $value;
        }
        if ($mode === 'value_label') {
            return '[' . $value . ']' . $label;
        }
        return $label;
    }

    private function normalizeTableSource(array $item)
    {
        return $this->sourceNormalizer->normalizeTable($item);
    }

    /** 查表过滤只接受安全字段名和标量值，禁止把 SQL 片段写进字段配置。 */
    private function normalizeTableFilters($filters)
    {
        if (is_string($filters)) {
            $decoded = json_decode($filters, true);
            $filters = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($filters)) {
            return [];
        }

        $normalized = [];
        foreach ($filters as $key => $item) {
            if (is_array($item) && isset($item['field'])) {
                $field = DataValue::safeIdentifier($item['field']);
                $value = array_key_exists('value', $item) ? $item['value'] : null;
                $operator = isset($item['operator']) ? (string)$item['operator'] : '';
            } else {
                $field = DataValue::safeIdentifier($key);
                $value = $item;
                $operator = '';
            }
            if ($field === '' || $value === '' || $value === null) {
                continue;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, function ($entry) {
                    return is_scalar($entry) && $entry !== '';
                }));
                if (!$value) {
                    continue;
                }
            } elseif (!is_scalar($value)) {
                continue;
            }
            $operator = in_array($operator, ['eq', 'neq', 'in', 'not_in'], true) ? $operator : '';
            if (is_array($value)) {
                $operator = $operator === 'not_in' || $operator === 'neq' ? 'not_in' : 'in';
            } else {
                $operator = $operator === 'not_in' || $operator === 'neq' ? 'neq' : 'eq';
            }
            $filter = ['field' => $field];
            if (!in_array($operator, ['eq', 'in'], true)) {
                $filter['operator'] = $operator;
            }
            $filter['value'] = $value;
            $normalized[] = $filter;
        }
        return $normalized;
    }

    private function normalizeFieldSource(array $item, $includeRef = true, $strict = false)
    {
        $parts = $this->fieldSourceParts($item);
        if ($parts['invalid'] || $parts['field'] === '') {
            if ($strict) {
                throw new FieldConfigValidationException([
                    'option_config' => '复用字段来源必须使用合法的源字段标识符',
                ]);
            }
            return [];
        }
        $row = [
            'type' => 'field',
            'source_table_name' => $parts['table'],
            'source_field_key' => $parts['field'],
        ];
        if ($row['source_field_key'] === '') {
            return [];
        }
        if ($includeRef) {
            $row['source_field_ref'] = $this->fieldSourceRef($row['source_table_name'], $row['source_field_key']);
        }
        return [$row];
    }

    private function fieldSourceParts(array $item)
    {
        $ref = isset($item['source_field_ref']) ? trim((string)$item['source_field_ref']) : '';
        if ($ref !== '') {
            $separator = strpos($ref, ':');
            if ($separator !== false) {
                $tableToken = substr($ref, 0, $separator);
                $fieldToken = substr($ref, $separator + 1);
                return [
                    'table' => $tableToken === 'common' ? '' : DataValue::safeIdentifier($tableToken, true),
                    'field' => DataValue::safeIdentifier($fieldToken, true),
                    'invalid' => DataValue::safeIdentifier($tableToken, true) === '' && $tableToken !== 'common'
                        || DataValue::safeIdentifier($fieldToken, true) === '',
                ];
            }
            return [
                'table' => '',
                'field' => DataValue::safeIdentifier($ref, true),
                'invalid' => DataValue::safeIdentifier($ref, true) === '',
            ];
        }
        $table = isset($item['source_table_name']) ? $item['source_table_name'] : (isset($item['table_name']) ? $item['table_name'] : '');
        $field = isset($item['source_field_key']) ? $item['source_field_key'] : (isset($item['field_key']) ? $item['field_key'] : '');
        $safeTable = DataValue::safeIdentifier($table, true);
        $safeField = DataValue::safeIdentifier($field, true);
        return [
            'table' => $safeTable,
            'field' => $safeField,
            'invalid' => ($safeTable === '' && trim((string)$table) !== '')
                || ($safeField === '' && trim((string)$field) !== ''),
        ];
    }

    private function fieldSourceRef($sourceTable, $sourceField)
    {
        return ($sourceTable === '' ? 'common' : (string)$sourceTable) . ':' . (string)$sourceField;
    }

    private function optionSourceType($type)
    {
        $type = (string)$type;
        return in_array($type, ['fixed', 'table', 'field', 'auc'], true) ? $type : 'fixed';
    }

    private function normalizeIdentifierList($value)
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,;]+/', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach ($value as $item) {
            $field = DataValue::safeIdentifier($item);
            if ($field !== '' && !in_array($field, $items, true)) {
                $items[] = $field;
            }
        }
        return $items;
    }

    private function apiItemsFromTreeLevel(array $items)
    {
        $options = [];
        foreach ($items as $key => $value) {
            if (is_array($value)) {
                $children = $this->apiItemsFromTreeLevel($value);
                if (empty($children)) {
                    continue;
                }
                $groupValue = is_int($key) ? $this->firstScalarValue($value, (string)$key) : (string)$key;
                $options[] = [
                    'label' => $groupValue,
                    'value' => $groupValue,
                    'children' => $children,
                ];
                continue;
            }
            $optionValue = is_int($key) ? (string)$value : (string)$key;
            if ($optionValue === '') {
                continue;
            }
            $label = (string)$value;
            $options[] = [
                'label' => $label === '' ? $optionValue : $label,
                'value' => $optionValue,
            ];
        }
        return $options;
    }

    private function firstScalarValue(array $items, $default)
    {
        foreach ($items as $value) {
            if (is_scalar($value) && (string)$value !== '') {
                return (string)$value;
            }
        }
        return $default;
    }

    private function normalizeFixedItem(array $item)
    {
        $value = isset($item['value']) ? (string)$item['value'] : '';
        if ($value === '') {
            return [];
        }
        return [
            'type' => 'fixed',
            'value' => $value,
            'label' => isset($item['label']) && (string)$item['label'] !== '' ? (string)$item['label'] : $value,
            'group_value' => isset($item['group_value']) ? (string)$item['group_value'] : '',
            'group_label' => isset($item['group_label']) && (string)$item['group_label'] !== '' ? (string)$item['group_label'] : (isset($item['group_value']) ? (string)$item['group_value'] : ''),
            'note' => isset($item['note']) ? (string)$item['note'] : '',
            'status' => isset($item['status']) ? (int)$item['status'] : 1,
            'display_option' => $this->displayMode(isset($item['display_option']) ? $item['display_option'] : 'label'),
            'display_group' => $this->displayMode(isset($item['display_group']) ? $item['display_group'] : 'label'),
            'additional_values' => $this->normalizeAdditionalValues(isset($item['additional_values']) ? $item['additional_values'] : []),
        ];
    }

    private function normalizeItems(array $items)
    {
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $fixed = $this->normalizeFixedItem($item);
            if (!empty($fixed)) {
                $normalized[] = $fixed;
            }
        }
        return $normalized;
    }

    private function assertUniqueFixedValues(array $items)
    {
        $seen = [];
        $duplicates = [];
        foreach ($items as $item) {
            if (!isset($item['type']) || $item['type'] !== 'fixed') {
                continue;
            }
            $value = isset($item['value']) ? (string)$item['value'] : '';
            if ($value === '') {
                continue;
            }
            if (isset($seen[$value])) {
                $duplicates[$value] = true;
                continue;
            }
            $seen[$value] = true;
        }
        if (!empty($duplicates)) {
            throw new FieldConfigValidationException([
                'option_config' => '固定选项值重复：' . implode('、', array_keys($duplicates)),
            ]);
        }
    }

    private function deduplicateFixedValues(array $items)
    {
        $seen = [];
        $normalized = [];
        foreach ($items as $item) {
            if (!isset($item['type']) || $item['type'] !== 'fixed') {
                $normalized[] = $item;
                continue;
            }
            $value = isset($item['value']) ? (string)$item['value'] : '';
            if ($value !== '' && isset($seen[$value])) {
                continue;
            }
            if ($value !== '') {
                $seen[$value] = true;
            }
            $normalized[] = $item;
        }
        return $normalized;
    }

    private function normalizeAdditionalValues($value)
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }
        $values = [];
        foreach ($value as $key => $item) {
            $key = DataValue::safeIdentifier($key, true);
            if ($key === '') {
                continue;
            }
            if (is_scalar($item) || $item === null) {
                $values[$key] = (string)$item;
            }
        }
        return $values;
    }

    private function normalizeExtraOptions($items)
    {
        if (is_string($items) && trim($items) !== '') {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($items)) {
            return [];
        }
        $options = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $value = isset($item['value']) ? trim((string)$item['value']) : '';
                $label = isset($item['label']) ? trim((string)$item['label']) : $value;
            } else {
                $value = trim((string)$item);
                $label = $value;
            }
            if ($value !== '') {
                $options[$value] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
            }
        }
        return array_values($options);
    }

}
