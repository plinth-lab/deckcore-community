<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\OptionItems;

/**
 * 字段配置归一化模块，仅由 FieldConfigRuntime 组合使用。
 * 承接配置行、代码字段、选项源、规则格式和控件映射，以及安全取值辅助方法。
 * 选项引用始终读取门面的同一份配置快照；保留递归去环与宿主适配器调用时机，
 * 不缓存归一化结果，以免改变有状态适配器的调用次数或选项解析行为。
 * @internal
 */
trait FieldConfigOptionNormalizer
{
    private function normalizeRow(array $row)
    {
        $fieldKind = $this->fieldKindFromRow($row);
        $scopeKey = $this->stringValue($row, 'scope_key', $this->stringValue($row, 'table_name'));
        $tableName = $fieldKind === 'common' ? '' : ($scopeKey === 'all' ? '' : $scopeKey);
        $fieldKey = $this->stringValue($row, 'field_code', $this->stringValue($row, 'field_key'));
        $parentJsonField = $fieldKind === 'json_child' ? $this->parentJsonFieldFromRow($row, $tableName) : [];
        $jsonField = $this->stringValue($row, 'json_field');
        if ($fieldKind === 'table_json' && $jsonField === '') {
            $jsonField = $fieldKey;
        }
        if ($fieldKind === 'json_child' && $jsonField === '') {
            $jsonField = $this->jsonContainerFromParent(
                isset($parentJsonField[0]) ? $parentJsonField[0] : '',
                $tableName
            );
        }
        if (in_array($fieldKind, ['common', 'table_field'], true) && $jsonField === '') {
            $jsonField = 'root';
        }
        $row['scope_key'] = $scopeKey;
        $row['field_category'] = $fieldKind;
        $row['field_code'] = $fieldKey;
        $row['table_name'] = $tableName;
        $row['field_kind'] = $fieldKind;
        $row['field_key'] = $fieldKey;
        $row['field_label'] = $this->stringValue($row, 'field_label', $fieldKey);
        $row['component'] = $this->stringValue($row, 'component', $fieldKind === 'table_json' ? 'jsonEditor' : 'text');
        $row['value_type'] = $this->stringValue($row, 'value_type', 'string');
        $row['help'] = $this->stringValue($row, 'help');
        /*
         * section_key 是可读的中文分组名，并非字段标识，不能用 safeIdentifier() 清洗；
         * 否则中文会归一化为空，动态字段就会错误地落回默认分组。
         */
        $row['section_key'] = trim($this->stringValue($row, 'section_key'));
        $row['section_title'] = trim($this->stringValue($row, 'section_title', $row['section_key']));
        $row['sort_order'] = (int) $this->value($row, 'sort_order', 0);
        $row['parent_json_field'] = $parentJsonField;
        $row['json_field'] = $jsonField;
        $row['storage_containers'] = isset($row['storage_containers']) ? $row['storage_containers'] : [];
        $row['option_config'] = $this->normalizeOptionConfig(
            $this->decodeJson($this->value($row, 'option_config', []), [])
        );
        $row['linkage_rules'] = $this->normalizeRuleRows(
            $this->decodeJson($this->value($row, 'linkage_rules', []), [])
        );
        if ($this->linkageRuleAdapter !== null) {
            $adapted = call_user_func($this->linkageRuleAdapter, $row, $row['linkage_rules']);
            if (is_array($adapted)) {
                $row['linkage_rules'] = $adapted;
            }
        }
        $row['validation_rules'] = $this->normalizeRuleRows(
            $this->decodeJson($this->value($row, 'validation_rules', []), []),
            true
        );
        $row['auto_fill_rules'] = $this->normalizeRows(
            $this->decodeJson($this->value($row, 'auto_fill_rules', []), [])
        );
        $row['additional_fields'] = $this->normalizeRows(
            $this->decodeJson($this->value($row, 'additional_fields', []), [])
        );
        return $row;
    }

    private function normalizeCodeField(array $field, $tableName)
    {
        $fieldKey = $this->stringValue($field, 'field_key', $this->stringValue($field, 'key'));
        $label = $this->stringValue($field, 'field_label', $this->stringValue($field, 'label', $fieldKey));
        return [
            'table_name' => $tableName,
            'field_key' => $fieldKey,
            'field_label' => $label,
            'component' => $this->stringValue($field, 'component', $this->stringValue($field, 'type', 'text')),
            'options' => isset($field['options']) && is_array($field['options'])
                ? OptionItems::normalize($field['options'])
                : [],
        ];
    }

    private function fieldKindFromRow(array $row)
    {
        $kind = $this->stringValue($row, 'field_category', $this->stringValue($row, 'field_kind'));
        if (in_array($kind, ['common', 'table_field', 'table_json', 'json_child'], true)) {
            return $kind;
        }
        if ($this->stringValue($row, 'scope') === 'global') {
            return 'common';
        }
        $jsonField = $this->stringValue($row, 'json_field', 'root');
        return $jsonField === 'root' ? 'common' : 'json_child';
    }

    private function parentJsonFieldFromRow(array $row, $tableName)
    {
        $parent = $this->listValues($this->value($row, 'parent_json_field', []));
        if (!empty($parent)) {
            return $parent;
        }
        $jsonField = $this->stringValue($row, 'json_field');
        if ($tableName === '' || $jsonField === '' || $jsonField === 'root') {
            return [];
        }
        return [$tableName . '.' . $jsonField];
    }

    private function jsonContainerFromParent($parentJsonField, $tableName = '')
    {
        $parentJsonField = (string) $parentJsonField;
        if ($parentJsonField === '') {
            return '';
        }
        $prefix = $tableName !== '' ? $tableName . '.' : '';
        if ($prefix !== '' && strpos($parentJsonField, $prefix) === 0) {
            return substr($parentJsonField, strlen($prefix));
        }
        $parts = explode('.', $parentJsonField);
        return (string) end($parts);
    }

    private function normalizeOptionConfig(array $items)
    {
        $normalized = [];
        $sourceType = '';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = $this->optionConfigSourceType($this->value($item, 'type', 'fixed'));
            if ($sourceType === '') {
                $sourceType = $type;
            }
            if ($type !== $sourceType) {
                continue;
            }

            $displayOption = $this->normalizeOptionDisplayMode($this->value($item, 'display_option', 'label'));
            $displayGroup = $this->normalizeOptionDisplayMode($this->value($item, 'display_group', 'label'));
            if ($type === 'auc') {
                $roleId = (string) $this->value($item, 'role_id', '');
                if (!preg_match('/^[1-9][0-9]*$/D', $roleId) || (float) $roleId > 2147483647) {
                    return [];
                }
                return [
                    [
                        'type' => 'auc',
                        'role_id' => (int) $roleId,
                        'display_option' => $displayOption,
                    ],
                ];
            }
            if ($type === 'table') {
                $row = $this->optionSourceNormalizer->normalizeTable($item);
                if (!empty($row)) {
                    return $row;
                }
                continue;
            }

            if ($type === 'field') {
                $parts = $this->fieldSourceParts($item);
                $row = [
                    'type' => 'field',
                    'source_table_name' => $parts['table'],
                    'source_field_key' => $parts['field'],
                    'source_field_ref' => $this->fieldSourceRef($parts['table'], $parts['field']),
                ];
                if ($row['source_field_key'] !== '') {
                    return [$row];
                }
                continue;
            }

            $value = (string) $this->value($item, 'value', '');
            if ($value === '') {
                continue;
            }
            $normalized[] = [
                'type' => 'fixed',
                'value' => $value,
                'label' => (string) $this->value($item, 'label', $value),
                'group_value' => (string) $this->value($item, 'group_value', ''),
                'group_label' => (string) $this->value(
                    $item,
                    'group_label',
                    (string) $this->value($item, 'group_value', '')
                ),
                'note' => (string) $this->value($item, 'note', ''),
                'status' => (int) $this->value($item, 'status', 1),
                'display_option' => $displayOption,
                'display_group' => $displayGroup,
                'additional_values' => $this->normalizeAdditionalValues($this->value($item, 'additional_values', [])),
            ];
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
            $key = $this->safeIdentifier($key, true);
            if ($key === '') {
                continue;
            }
            if (is_scalar($item) || $item === null) {
                $values[$key] = (string) $item;
            }
        }
        return $values;
    }

    private function resolvedOptionConfigForRow(array $row, array $seen = [])
    {
        $row = $this->normalizeRow($row);
        $config = $row['option_config'];
        $source = $this->firstFieldOptionSource($config);
        if (empty($source)) {
            return $config;
        }
        $sourceTable = (string) $this->value($source, 'source_table_name', $this->value($source, 'table_name', ''));
        $sourceField = (string) $this->value($source, 'source_field_key', $this->value($source, 'field_key', ''));
        if ($sourceField === '') {
            return [];
        }
        $scope = $sourceTable . ':' . $sourceField;
        if (isset($seen[$scope])) {
            return [];
        }
        $seen[$scope] = true;
        $sourceRow = $this->findOptionSourceRow($sourceTable, $sourceField);
        if (empty($sourceRow)) {
            return [];
        }
        return $this->resolvedOptionConfigForRow($sourceRow, $seen);
    }

    private function firstFieldOptionSource(array $optionConfig)
    {
        foreach ($optionConfig as $item) {
            if (is_array($item) && (string) $this->value($item, 'type', 'fixed') === 'field') {
                return $item;
            }
        }
        return [];
    }

    private function findOptionSourceRow($tableName, $fieldKey)
    {
        $tableName = (string) $tableName;
        $fieldKey = (string) $fieldKey;
        $fallback = [];
        foreach ($this->rows as $row) {
            if ($row['field_key'] !== $fieldKey) {
                continue;
            }
            if ($tableName !== '' && $row['table_name'] === $tableName) {
                return $row;
            }
            if ($row['field_kind'] === 'common' && $row['table_name'] === '') {
                $fallback = $row;
            }
        }
        return $fallback;
    }

    private function optionConfigSourceType($type)
    {
        $type = (string) $type;
        return in_array($type, ['fixed', 'table', 'field', 'auc'], true) ? $type : 'fixed';
    }

    private function fieldSourceParts(array $item)
    {
        $ref = trim((string) $this->value($item, 'source_field_ref', ''));
        if ($ref !== '') {
            $separator = strpos($ref, ':');
            if ($separator !== false) {
                $table = substr($ref, 0, $separator);
                $field = substr($ref, $separator + 1);
                return [
                    'table' => $table === 'common' ? '' : $this->safeIdentifier($table, true),
                    'field' => $this->safeIdentifier($field, true),
                ];
            }
            return [
                'table' => '',
                'field' => $this->safeIdentifier($ref, true),
            ];
        }
        return [
            'table' => $this->safeIdentifier(
                $this->value($item, 'source_table_name', $this->value($item, 'table_name', '')),
                true
            ),
            'field' => $this->safeIdentifier(
                $this->value($item, 'source_field_key', $this->value($item, 'field_key', '')),
                true
            ),
        ];
    }

    private function fieldSourceRef($sourceTable, $sourceField)
    {
        return ((string) $sourceTable === '' ? 'common' : (string) $sourceTable) . ':' . (string) $sourceField;
    }

    private function fixedOptionItemsForApi(array $optionConfig)
    {
        $options = [];
        $groups = [];
        foreach ($optionConfig as $item) {
            if (!is_array($item) || !isset($item['type']) || $item['type'] !== 'fixed') {
                continue;
            }
            if (isset($item['status']) && (int) $item['status'] === 0) {
                continue;
            }
            $value = (string) $this->value($item, 'value', '');
            if ($value === '') {
                continue;
            }
            $label = (string) $this->value($item, 'label', $value);
            $option = [
                'label' => $this->optionDisplayLabel($value, $label, $this->value($item, 'display_option', 'label')),
                'value' => $value,
            ];
            if (
                isset($item['additional_values'])
                && is_array($item['additional_values'])
                && !empty($item['additional_values'])
            ) {
                $option['additional_values'] = $item['additional_values'];
            }
            $groupValue = (string) $this->value($item, 'group_value', '');
            if ($groupValue !== '') {
                $groupLabel = (string) $this->value($item, 'group_label', $groupValue);
                if (!isset($groups[$groupValue])) {
                    $groups[$groupValue] = [
                        'label' => $this->optionDisplayLabel(
                            $groupValue,
                            $groupLabel,
                            $this->value($item, 'display_group', 'label')
                        ),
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

    private function optionSourceForApi(array $optionConfig)
    {
        foreach ($optionConfig as $item) {
            if (is_array($item) && (string) $this->value($item, 'type', '') === 'auc') {
                return [
                    'type' => 'auc',
                    'role_id' => (int) $item['role_id'],
                ];
            }
            if (!is_array($item) || (string) $this->value($item, 'type', 'fixed') !== 'table') {
                continue;
            }

            $normalized = $this->optionSourceNormalizer->normalizeTable($item);
            if (!empty($normalized)) {
                return $normalized[0];
            }
        }
        return [];
    }

    /** 保留安全的静态等值条件，供后端查表选项和前端共享源使用。 */
    private function normalizeTableOptionFilters($filters)
    {
        return $this->optionSourceNormalizer->normalizeFilters($filters);
    }

    private function plainOptionsForApi(array $options)
    {
        $options = OptionItems::normalize($options);
        $items = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            if (isset($option['children']) && is_array($option['children'])) {
                $children = $this->plainOptionsForApi($option['children']);
                $items[] = [
                    'label' => (string) $this->value($option, 'label', $this->value($option, 'value', '')),
                    'value' => (string) $this->value($option, 'value', $this->value($option, 'label', '')),
                    'children' => $children,
                ];
                continue;
            }
            $value = (string) $this->value($option, 'value', '');
            if ($value === '') {
                continue;
            }
            $items[] = [
                'label' => (string) $this->value($option, 'label', $value),
                'value' => $value,
            ];
        }
        return $items;
    }

    private function validationFromRules(array $rules)
    {
        $validation = [];
        $requiredRules = [];
        foreach ($rules as $rule) {
            if (!$this->isRequiredRule($rule)) {
                continue;
            }
            $message = (string) $this->value($rule, 'message', '必填');
            $scene = $this->ruleScene($rule);
            $requiredType = $this->ruleRequiredType($rule);
            $requiredRule = [
                'required_type' => $requiredType,
                'when' => [
                    'logic' => (string) $this->value($rule, 'logic', 'and'),
                    'conditions' => $this->validationRuleConditions($rule),
                ],
                'message' => $message,
            ];
            if ($requiredType === 'custom' && $scene !== '') {
                $requiredRule['scene'] = $scene;
            }
            $requiredRules[] = $requiredRule;
        }
        if (!empty($requiredRules)) {
            $validation['requiredRules'] = $requiredRules;
        }
        return $validation;
    }

    /**
     * 将配置中的单 driver 或多 conditions 统一成前端 requiredRules 使用的条件数组。
     * 多条件必须保留为同一条 AND/OR 规则，不能拆成多条 required rule，否则会改变
     * 旧后台“系统 + 平台同时满足才必填”的语义。
     *
     * @param array $rule 原始或已归一化的必填规则
     * @return array
     */
    private function validationRuleConditions(array $rule)
    {
        $conditions = [];
        $configured = $this->value($rule, 'conditions', []);
        if (is_array($configured)) {
            foreach ($configured as $condition) {
                if (!is_array($condition)) {
                    continue;
                }
                $field = trim((string) $this->value($condition, 'field', $this->value($condition, 'driver', '')));
                if ($field === '') {
                    continue;
                }
                $normalized = [
                    'field' => $field,
                    'operator' => (string) $this->value($condition, 'operator', '='),
                ];
                if (array_key_exists('values', $condition)) {
                    $normalized['values'] = $this->value($condition, 'values', []);
                } else {
                    $normalized['value'] = $this->value($condition, 'value', '');
                }
                $conditions[] = $normalized;
            }
        }
        $driver = trim((string) $this->value($rule, 'driver', ''));
        if ($driver !== '') {
            $condition = [
                'field' => $driver,
                'operator' => (string) $this->value($rule, 'operator', '='),
                'value' => $this->value($rule, 'value', ''),
            ];
            $conditions[] = $condition;
        }
        return $conditions;
    }

    private function optionFilterRulesFromLinkageRules(array $rules)
    {
        $rows = [];
        foreach ($rules as $rule) {
            if (
                !is_array($rule)
                || !isset($rule['option_values'])
                || $rule['option_values'] === ''
                || $rule['option_values'] === []
            ) {
                continue;
            }
            unset($rule['visible']);
            $rows[] = $rule;
        }
        return $rows;
    }

    private function visibilityRulesFromLinkageRules(array $rules)
    {
        $rows = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !array_key_exists('visible', $rule) || (string) $rule['visible'] === '') {
                continue;
            }
            unset($rule['option_values']);
            $rows[] = $rule;
        }
        return $rows;
    }

    private function normalizeRuleRows($items, $validation = false)
    {
        if (!is_array($items)) {
            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach (['value', 'option_values', 'option_groups'] as $field) {
                if (isset($item[$field]) && is_array($item[$field])) {
                    $item[$field] = implode(
                        "\n",
                        array_values(array_filter(array_map('strval', $item[$field]), 'strlen'))
                    );
                }
            }
            if ($validation) {
                $item = $this->normalizeValidationRuleRow($item);
                if (empty($item)) {
                    continue;
                }
            }
            unset($item['required']);
            $rows[] = $item;
        }
        return $rows;
    }

    private function normalizeValidationRuleRow(array $item)
    {
        $item['type'] = 'required';
        if (
            (string) $this->value($item, 'driver', '') === '__fd_required_scene'
            && (string) $this->value($item, 'value', '') === 'sdk'
        ) {
            $item['required_type'] = 'custom';
            $item['scene'] = 'sdk';
            unset($item['driver'], $item['operator'], $item['value']);
        }
        $requiredType = $this->ruleRequiredType($item);
        $item['required_type'] = $requiredType;
        $conditions = $this->validationRuleConditions($item);
        if (!empty($conditions)) {
            $item['logic'] = strtolower((string) $this->value($item, 'logic', 'and')) === 'or' ? 'or' : 'and';
            $item['conditions'] = $conditions;
        } else {
            unset($item['conditions'], $item['logic']);
        }
        if ($requiredType === 'custom') {
            $scene = $this->ruleScene($item);
            if ($scene === '') {
                return [];
            }
            $item['scene'] = $scene;
            unset($item['driver'], $item['operator'], $item['value']);
            return $item;
        }
        if ($requiredType === 'field') {
            if ((string) $this->value($item, 'scene', '') === 'online' && empty($conditions)) {
                $item['driver'] = 'online';
                $item['operator'] = '=';
                $item['value'] = '1';
                $conditions = $this->validationRuleConditions($item);
                $item['conditions'] = $conditions;
            }
            if (empty($conditions)) {
                return [];
            }
            $item['driver'] = trim((string) $this->value($item, 'driver', ''));
            $item['operator'] = isset($item['operator']) && (string) $item['operator'] !== ''
                ? (string) $item['operator']
                : '=';
            unset($item['scene']);
            return $item;
        }
        unset($item['scene'], $item['driver'], $item['operator'], $item['value']);
        return $item;
    }

    private function normalizeRows($items)
    {
        if (!is_array($items)) {
            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $rows[] = $item;
            }
        }
        return $rows;
    }

    private function normalizeOptionDisplayMode($mode)
    {
        $mode = (string) $mode;
        return in_array($mode, ['label', 'value', 'value_label'], true) ? $mode : 'label';
    }

    private function optionDisplayLabel($value, $label, $mode)
    {
        $value = (string) $value;
        $label = $label === '' ? $value : (string) $label;
        $mode = $this->normalizeOptionDisplayMode($mode);
        if ($mode === 'value') {
            return $value;
        }
        if ($mode === 'value_label') {
            return '[' . $value . ']' . $label;
        }
        return $label;
    }

    private function formComponent($component)
    {
        if ((string) $component === 'readonlyText') {
            return 'text';
        }
        $supported = [
            'text',
            'textarea',
            'number',
            'select',
            'multiSelect',
            'radio',
            'checkbox',
            'switch',
            'date',
            'dateRange',
            'time',
            'dateTime',
            'dateTimeRange',
            'upload',
            'imageUpload',
            'richText',
            'staticText',
            'hidden',
            'password',
            'jsonEditor',
            'repeatableGroup',
            'fieldGroup',
            'fieldMatrix',
            'structuredRows',
            'selectionTable',
        ];
        return in_array($component, $supported, true) ? $component : 'text';
    }

    private function safeIdentifier($value, $allowEmpty = false)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $allowEmpty ? '' : '';
        }
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value) ? $value : '';
    }

    private function listValues($value)
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value), 'strlen'));
        }
        $value = trim((string) $value);
        if ($value === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/[,\n]+/', $value)), 'strlen'));
    }

    private function decodeJson($value, array $default)
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $default;
    }

    private function value(array $data, $key, $default = '')
    {
        return isset($data[$key]) && $data[$key] !== '' ? $data[$key] : $default;
    }

    private function stringValue(array $data, $key, $default = '')
    {
        $value = $this->value($data, $key, $default);
        return is_scalar($value) ? (string) $value : $default;
    }

    private function truthy($value)
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    private function isEmptyValue($value)
    {
        if ($value === null) {
            return true;
        }
        if (is_array($value)) {
            return empty($value);
        }
        return trim((string) $value) === '';
    }
}
