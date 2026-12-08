<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 字段规则评估模块，仅由 FieldConfigRuntime 组合使用。
 *
 * 承接可见性、必填场景、联动选项、自动填充、模板和选项附加值推导。
 * 活跃字段的选择与覆盖优先级也在这里，保证展示、校验与保存遵循同一套规则。
 * 私有方法直接使用门面的配置快照与归一化方法，避免公开内部契约或复制可变状态。
 *
 * @internal
 */
trait FieldConfigRuleEvaluator
{
    private function fieldVisible(array $row, array $data)
    {
        $rules = $this->visibilityRulesFromLinkageRules($row['linkage_rules']);
        if (empty($rules)) {
            return true;
        }
        $visible = false;
        foreach ($rules as $rule) {
            if (!$this->conditionMatches($rule, $data)) {
                continue;
            }
            $visible = $this->truthy($this->value($rule, 'visible', '1'));
        }
        return $visible;
    }

    private function optionsForField(array $row, array $data)
    {
        $options = $this->fixedOptionItemsForApi($this->resolvedOptionConfigForRow($row));
        $rules = $this->optionFilterRulesFromLinkageRules($row['linkage_rules']);
        if (empty($rules) || empty($options)) {
            return $options;
        }
        $allowedValues = [];
        $allowedGroups = [];
        $labels = [];
        $ordered = false;
        foreach ($rules as $rule) {
            if (!$this->conditionMatches($rule, $data)) {
                continue;
            }
            foreach ($this->splitRuleValues($this->value($rule, 'option_values', [])) as $value) {
                $allowedValues[$value] = true;
            }
            foreach ($this->splitRuleValues($this->value($rule, 'option_groups', [])) as $value) {
                $allowedGroups[$value] = true;
            }
            $ordered = $ordered || $this->truthy(strtolower((string) $this->value($rule, 'option_order', '')));
            foreach (preg_split('/\r?\n/', (string) $this->value($rule, 'option_labels', '')) as $line) {
                $separator = strpos($line, '=');
                if ($separator === false || $separator < 1) {
                    continue;
                }
                $value = trim(substr($line, 0, $separator));
                $label = trim(substr($line, $separator + 1));
                if ($value !== '' && $label !== '') {
                    $labels[$value] = $label;
                }
            }
        }
        if (empty($allowedValues) && empty($allowedGroups)) {
            return $options;
        }
        $filtered = $this->filterOptionTree($options, $allowedValues, $allowedGroups);
        return $this->presentOptionTree($filtered, array_flip(array_keys($allowedValues)), $labels, $ordered);
    }

    /** Keep groups in place while applying configured leaf order and labels within each group. */
    private function presentOptionTree(
        array $options,
        array $order,
        array $labels,
        $ordered
    ) {
        $hasGroups = false;
        foreach ($options as &$option) {
            if (!empty($option['children']) && is_array($option['children'])) {
                $hasGroups = true;
                $option['children'] = $this->presentOptionTree($option['children'], $order, $labels, $ordered);
                continue;
            }
            $value = (string) $this->value($option, 'value', '');
            if (array_key_exists($value, $labels)) {
                $option['label'] = $labels[$value];
            }
        }
        unset($option);
        if (!$ordered || $hasGroups) {
            return $options;
        }

        // PHP 7 sorting is not stable, so preserve original order for equally ranked options.
        $indexed = [];
        foreach ($options as $index => $option) {
            $value = (string) $this->value($option, 'value', '');
            $indexed[] = [
                'item' => $option,
                'rank' => isset($order[$value]) ? $order[$value] : PHP_INT_MAX,
                'index' => $index,
            ];
        }
        usort($indexed, function ($left, $right) {
            if ($left['rank'] === $right['rank']) {
                return $left['index'] <=> $right['index'];
            }
            return $left['rank'] <=> $right['rank'];
        });
        return array_column($indexed, 'item');
    }

    private function validateField(array $row, array $data, $scene)
    {
        $errors = [];
        $fieldKey = $row['field_key'];
        foreach ($row['validation_rules'] as $rule) {
            if (!$this->isRequiredRule($rule) || !$this->ruleMatchesOperation($rule, $scene)) {
                continue;
            }
            if (!$this->conditionMatches($rule, $data)) {
                continue;
            }
            if ($this->isEmptyValue($this->value($data, $fieldKey, null))) {
                $errors[] = (string) $this->value($rule, 'message', '必填');
            }
        }
        return $errors;
    }

    private function isRequiredRule($rule)
    {
        return is_array($rule) && (string) $this->value($rule, 'type', 'required') === 'required';
    }

    private function ruleMatchesOperation(array $rule, $operation)
    {
        $requiredType = $this->ruleRequiredType($rule);
        if ($requiredType === 'custom') {
            return false;
        }
        if ($requiredType === 'field') {
            return true;
        }
        return $requiredType === $this->normalizeValidationOperation($operation);
    }

    private function ruleMatchesCustomScene(array $rule, $scene)
    {
        return $this->ruleRequiredType($rule) === 'custom'
            && $this->ruleScene($rule) === $this->normalizeCustomScene($scene);
    }

    private function ruleRequiredType(array $rule)
    {
        $type = trim((string) $this->value($rule, 'required_type', ''));
        if (in_array($type, ['create', 'edit', 'field', 'custom'], true)) {
            return $type;
        }
        $scene = trim((string) $this->value($rule, 'scene', ''));
        if (in_array($scene, ['sdk', 'pack', 'package', 'packaging', '打包前'], true)) {
            return 'custom';
        }
        if ($scene === 'online' || (string) $this->value($rule, 'driver', '') !== '') {
            return 'field';
        }
        if ($scene === 'edit') {
            return 'edit';
        }
        return 'create';
    }

    private function ruleScene(array $rule)
    {
        return $this->normalizeCustomScene($this->value($rule, 'scene', ''));
    }

    private function normalizeValidationOperation($operation)
    {
        $operation = trim((string) $operation);
        if ($operation === 'edit') {
            return 'edit';
        }
        return 'create';
    }

    private function normalizeCustomScene($scene)
    {
        $scene = trim((string) $scene);
        if (in_array($scene, ['pack', 'package', 'packaging', '打包前'], true)) {
            return 'sdk';
        }
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $scene) ? $scene : '';
    }

    private function applyAutoFillRules($tableName, array $data, array $options)
    {
        foreach ($this->jsonChildRowsForTable($tableName) as $row) {
            $fieldKey = $row['field_key'];
            if ($fieldKey === '') {
                continue;
            }
            // A resource can protect submitted or omitted values when the source is unchanged.
            if (
                isset($options['skipAutoFillFields']) && is_array($options['skipAutoFillFields'])
                && in_array($fieldKey, $options['skipAutoFillFields'], true)
            ) {
                continue;
            }
            foreach ($row['auto_fill_rules'] as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $overwrite = (string) $this->value($rule, 'overwrite', 'empty');
                if ($overwrite !== 'always' && !$this->isEmptyValue($this->value($data, $fieldKey, null))) {
                    continue;
                }
                $value = $this->autoFillValue($rule, $data, $options);
                if ($value === null) {
                    continue;
                }
                $data[$fieldKey] = $value;
            }
        }
        return $data;
    }

    private function applyAdditionalFields($tableName, array $data, array $options)
    {
        foreach ($this->jsonChildRowsForTable($tableName) as $row) {
            foreach ($row['additional_fields'] as $field) {
                if (!is_array($field) || !$this->truthy($this->value($field, 'save', 0))) {
                    continue;
                }
                $targetField = $this->safeIdentifier($this->value($field, 'target_field', ''), true);
                $sourceField = $this->safeIdentifier($this->value($field, 'source_field', ''), true);
                $additionalKey = $this->safeIdentifier($this->value($field, 'additional_key', ''), true);
                if ($targetField === '' || $sourceField === '' || $additionalKey === '') {
                    continue;
                }
                $value = $this->additionalValue($sourceField, $additionalKey, $options);
                if ($value !== null) {
                    $data[$targetField] = $value;
                }
            }
        }
        return $data;
    }

    private function autoFillValue(array $rule, array $data, array $options)
    {
        $sourceType = (string) $this->value($rule, 'source_type', 'fixed');
        if ($sourceType === 'fixed') {
            return $this->value($rule, 'value', '');
        }

        $sourceField = $this->safeIdentifier($this->value($rule, 'source_field', ''), true);
        if ($sourceType === 'field') {
            return $sourceField !== '' && array_key_exists($sourceField, $data) ? $data[$sourceField] : null;
        }
        if ($sourceType === 'additional') {
            $additionalKey = $this->safeIdentifier($this->value($rule, 'additional_key', ''), true);
            if ($sourceField === '' || $additionalKey === '') {
                return null;
            }
            $value = $this->additionalValue($sourceField, $additionalKey, $options);
            if ($value !== null) {
                return $value;
            }
            return array_key_exists($sourceField, $data) ? '' : null;
        }
        if ($sourceType === 'template') {
            $template = (string) $this->value($rule, 'template', '');
            return $template === '' ? null : $this->renderTemplate($template, $data);
        }
        return null;
    }

    private function renderTemplate($template, array $data)
    {
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_\.]*)\}/', function ($matches) use ($data) {
            return $this->templateValueText($this->templateFieldValue($data, $matches[1]));
        }, (string) $template);
    }

    private function templateFieldValue(array $data, $field)
    {
        $field = (string) $field;
        if ($field === '') {
            return '';
        }
        if (array_key_exists($field, $data)) {
            return $data[$field];
        }
        if (strpos($field, '.') === false) {
            return '';
        }

        $value = $data;
        foreach (explode('.', $field) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return '';
            }
            $value = $value[$part];
        }
        return $value;
    }

    private function templateValueText($value)
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = $this->templateValueText($item);
            }
            return implode(',', array_values(array_filter($items, 'strlen')));
        }
        if (is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        return (string) $value;
    }

    private function additionalValue($sourceField, $additionalKey, array $options)
    {
        if (empty($options['additionalValues']) || !is_array($options['additionalValues'])) {
            return null;
        }
        if (
            !isset($options['additionalValues'][$sourceField])
            || !is_array($options['additionalValues'][$sourceField])
        ) {
            return null;
        }
        return array_key_exists($additionalKey, $options['additionalValues'][$sourceField])
            ? $options['additionalValues'][$sourceField][$additionalKey]
            : null;
    }

    private function conditionMatches(array $rule, array $data)
    {
        $conditions = $this->value($rule, 'conditions', []);
        if (is_array($conditions) && !empty($conditions)) {
            $logic = strtolower((string) $this->value($rule, 'logic', 'and'));
            $matched = $logic === 'or' ? false : true;
            foreach ($conditions as $condition) {
                if (!is_array($condition)) {
                    continue;
                }
                $itemMatched = $this->singleConditionMatches($condition, $data);
                if ($logic === 'or') {
                    $matched = $matched || $itemMatched;
                    continue;
                }
                $matched = $matched && $itemMatched;
            }
            if (!$matched) {
                return false;
            }
            if ((string) $this->value($rule, 'driver', '') === '') {
                return true;
            }
        }
        return $this->singleConditionMatches($rule, $data);
    }

    private function singleConditionMatches(array $rule, array $data)
    {
        $driver = (string) $this->value($rule, 'driver', '');
        if ($driver === '') {
            $driver = (string) $this->value($rule, 'field', '');
        }
        if ($driver === '') {
            return true;
        }

        $actual = $this->value($data, $driver, null);
        $operator = strtolower(trim((string) $this->value($rule, 'operator', '=')));
        $expectedValues = $this->splitRuleValues(
            array_key_exists('values', $rule) ? $rule['values'] : $this->value($rule, 'value', '')
        );
        if (empty($expectedValues)) {
            $expectedValues = [''];
        }

        if ($operator === 'in') {
            return $this->valueInSet($actual, $expectedValues);
        }
        if ($operator === 'not in') {
            return !$this->valueInSet($actual, $expectedValues);
        }
        if ($operator === '!=' || $operator === '<>') {
            return !$this->valueInSet($actual, $expectedValues);
        }
        return $this->valueInSet($actual, $expectedValues);
    }

    private function optionsWithDerivedAdditionalValues($tableName, array $data, array $options)
    {
        $derived = $this->additionalValuesFromSelectedOptions($tableName, $data);
        if (empty($derived)) {
            return $options;
        }
        if (!isset($options['additionalValues']) || !is_array($options['additionalValues'])) {
            $options['additionalValues'] = [];
        }
        foreach ($derived as $sourceField => $values) {
            if (
                !isset($options['additionalValues'][$sourceField])
                || !is_array($options['additionalValues'][$sourceField])
            ) {
                $options['additionalValues'][$sourceField] = [];
            }
            $options['additionalValues'][$sourceField] = array_merge(
                $values,
                $options['additionalValues'][$sourceField]
            );
        }
        return $options;
    }

    private function additionalValuesFromSelectedOptions($tableName, array $data)
    {
        $values = [];
        foreach ($this->jsonChildRowsForTable($tableName) as $row) {
            $fieldKey = $row['field_key'];
            if ($fieldKey === '' || !array_key_exists($fieldKey, $data)) {
                continue;
            }
            $selectedValues = is_array($data[$fieldKey]) ? $data[$fieldKey] : [$data[$fieldKey]];
            foreach ($this->resolvedOptionConfigForRow($row) as $option) {
                if (!is_array($option) || (string) $this->value($option, 'type', 'fixed') !== 'fixed') {
                    continue;
                }
                if (!isset($option['additional_values']) || !is_array($option['additional_values'])) {
                    continue;
                }
                $optionValue = (string) $this->value($option, 'value', '');
                foreach ($selectedValues as $selectedValue) {
                    if ((string) $selectedValue !== $optionValue) {
                        continue;
                    }
                    if (!isset($values[$fieldKey])) {
                        $values[$fieldKey] = [];
                    }
                    foreach ($option['additional_values'] as $key => $value) {
                        $safeKey = $this->safeIdentifier($key, true);
                        if ($safeKey !== '') {
                            $values[$fieldKey][$safeKey] = $value;
                        }
                    }
                }
            }
        }
        return $values;
    }

    private function valueInSet($actual, array $expectedValues)
    {
        $actualValues = is_array($actual) ? $actual : [$actual];
        foreach ($actualValues as $actualValue) {
            foreach ($expectedValues as $expectedValue) {
                if ((string) $actualValue === (string) $expectedValue) {
                    return true;
                }
            }
        }
        return false;
    }

    private function splitRuleValues($value)
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value), 'strlen'));
        }
        $value = (string) $value;
        if ($value === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n\^,]+/', $value)), 'strlen'));
    }

    private function filterOptionTree(array $options, array $allowedValues, array $allowedGroups = [])
    {
        $filtered = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            if (isset($option['children']) && is_array($option['children'])) {
                $groupValue = (string) $this->value($option, 'value', '');
                if (!empty($allowedGroups) && !isset($allowedGroups[$groupValue])) {
                    continue;
                }
                $children = $this->filterOptionTree($option['children'], $allowedValues, []);
                if (empty($children)) {
                    continue;
                }
                $option['children'] = $children;
                $filtered[] = $option;
                continue;
            }
            $value = (string) $this->value($option, 'value', '');
            if ($value !== '' && (empty($allowedValues) || isset($allowedValues[$value]))) {
                $filtered[] = $option;
            }
        }
        return $filtered;
    }

    private function declaredJsonFields($tableName)
    {
        $jsonFields = [];
        foreach ($this->rows as $row) {
            if ($row['field_kind'] !== 'table_json' || $row['table_name'] !== $tableName || $row['field_key'] === '') {
                continue;
            }
            $jsonFields[$row['table_name'] . '.' . $row['field_key']] = true;
        }
        return $jsonFields;
    }

    private function hasDeclaredParent(array $row, array $jsonFields)
    {
        if (empty($row['parent_json_field'])) {
            return false;
        }
        foreach ($row['parent_json_field'] as $parentJsonField) {
            if (isset($jsonFields[$parentJsonField])) {
                return true;
            }
        }
        return false;
    }

    private function jsonChildRowsForTable($tableName)
    {
        $tableName = (string) $tableName;
        $rows = [];
        foreach ($this->rows as $row) {
            if ($row['field_kind'] === 'json_child' && $row['table_name'] === $tableName) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private function businessRowsForTable($tableName)
    {
        $tableName = (string) $tableName;
        $jsonFields = $this->declaredJsonFields($tableName);
        $rows = [];
        foreach ($this->rows as $row) {
            if ($row['field_kind'] === 'json_child') {
                if ($row['table_name'] !== $tableName || !$this->hasDeclaredParent($row, $jsonFields)) {
                    continue;
                }
            } elseif (in_array($row['field_kind'], ['common', 'table_field'], true)) {
                if ($row['section_key'] === '' || !$this->rowAvailableInTableContext($row, $tableName)) {
                    continue;
                }
            } else {
                continue;
            }

            $fieldKey = $row['field_key'];
            if ($fieldKey === '') {
                continue;
            }
            if (isset($rows[$fieldKey]) && !$this->shouldReplaceRuntimeRow($rows[$fieldKey], $row)) {
                continue;
            }
            $rows[$fieldKey] = $row;
        }
        return array_values($rows);
    }

    private function shouldReplaceRuntimeRow(array $existing, array $candidate)
    {
        if ($existing['field_kind'] === 'common' && $candidate['field_kind'] === 'json_child') {
            return true;
        }
        if ($existing['field_kind'] === 'json_child' && $candidate['field_kind'] === 'common') {
            return false;
        }
        return false;
    }

    private function rowAvailableInTableContext(array $row, $tableName)
    {
        if ((string) $tableName === '') {
            return true;
        }
        if ($row['field_kind'] === 'common' && $row['table_name'] === '') {
            return true;
        }
        return $row['table_name'] === (string) $tableName;
    }

    private function shouldReplaceFormField(array $existing, array $incoming)
    {
        $existingKind = isset($existing['flowdeskFieldConfig']['field_kind'])
            ? (string) $existing['flowdeskFieldConfig']['field_kind']
            : '';
        $incomingKind = isset($incoming['flowdeskFieldConfig']['field_kind'])
            ? (string) $incoming['flowdeskFieldConfig']['field_kind']
            : '';

        if (in_array($existingKind, ['json_child', 'table_field'], true) && $incomingKind === 'common') {
            return false;
        }
        if ($existingKind === 'common' && in_array($incomingKind, ['json_child', 'table_field'], true)) {
            return true;
        }
        return true;
    }

    private function defaultValueFromAutoFillRules(array $rules)
    {
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            if ((string) $this->value($rule, 'source_type', '') !== 'fixed') {
                continue;
            }
            $overwrite = (string) $this->value($rule, 'overwrite', 'empty');
            if (!in_array($overwrite, ['empty', 'always'], true)) {
                continue;
            }
            return $this->value($rule, 'value', '');
        }
        return null;
    }

    private function evaluateFields($tableName, array $data, $scene = 'create')
    {
        $fields = [];
        $errors = [];
        $scene = $this->normalizeValidationOperation($scene);

        foreach ($this->businessRowsForTable($tableName) as $row) {
            $fieldKey = $row['field_key'];
            if ($fieldKey === '') {
                continue;
            }

            $visible = $this->fieldVisible($row, $data);
            $fields[$fieldKey] = [
                'visible' => $visible,
                'options' => $this->optionsForField($row, $data),
                'field_kind' => $row['field_kind'],
                'parent_json_field' => $row['parent_json_field'],
                'storage_containers' => $this->storageContainers($row),
            ];

            if (!$visible) {
                continue;
            }

            $fieldErrors = $this->validateField($row, $data, $scene);
            if (!empty($fieldErrors)) {
                $errors[$fieldKey] = $fieldErrors;
            }
        }

        return [
            'fields' => $fields,
            'errors' => $errors,
        ];
    }

    private function requiredFieldItems($tableName, array $data, $scene)
    {
        $scene = $this->normalizeCustomScene($scene);
        if ($scene === '') {
            return [];
        }
        $fields = [];
        $seen = [];

        foreach ($this->businessRowsForTable($tableName) as $row) {
            $fieldKey = $row['field_key'];
            if ($fieldKey === '' || isset($seen[$fieldKey]) || !$this->fieldVisible($row, $data)) {
                continue;
            }
            foreach ($row['validation_rules'] as $rule) {
                if (
                    !$this->isRequiredRule($rule)
                    || !$this->ruleMatchesCustomScene($rule, $scene)
                    || !$this->conditionMatches($rule, $data)
                ) {
                    continue;
                }
                $fields[] = [
                    'key' => $fieldKey,
                    'field' => $fieldKey,
                    'label' => $row['field_label'] !== '' ? $row['field_label'] : $fieldKey,
                    'message' => (string) $this->value($rule, 'message', '必填'),
                    'scene' => $scene,
                    'filled' => !$this->isEmptyValue($this->value($data, $fieldKey, null)),
                ];
                $seen[$fieldKey] = true;
                break;
            }
        }
        return $fields;
    }

    private function fieldPickerItemPriority(array $item, $tableName)
    {
        $tableName = (string) $tableName;
        $itemTable = isset($item['table_name']) ? (string) $item['table_name'] : '';
        $fieldKind = isset($item['field_kind']) ? (string) $item['field_kind'] : '';
        $source = isset($item['source']) ? (string) $item['source'] : '';

        if ($tableName === '') {
            if ($fieldKind === 'common' && $itemTable === '') {
                return 40;
            }
            if ($source === 'code') {
                return 30;
            }
            return 10;
        }

        if ($itemTable === $tableName && $fieldKind === 'json_child') {
            return 60;
        }
        if ($itemTable === $tableName && $fieldKind === 'common') {
            return 55;
        }
        if ($source === 'code' && $itemTable === $tableName) {
            return 50;
        }
        if ($fieldKind === 'common' && $itemTable === '') {
            return 20;
        }
        return 0;
    }
}
