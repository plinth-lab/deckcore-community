<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/** Normalizes editor payloads into the canonical field-configuration storage shape. */
class FieldConfigPayloadNormalizer
{
    private $options;
    private $columnMigration;

    public function __construct(?FieldConfigOptions $options = null)
    {
        $this->options = $options ?: new FieldConfigOptions();
        $this->columnMigration = new FieldConfigColumnMigrationContract();
    }

    public function normalize(array $data)
    {
        $fieldKind = $this->fieldKindFromData($data);
        $scopeKey = $this->scopeKeyFromData($data, $fieldKind);
        $fieldKey = $this->fieldKeyFromData($data);
        $this->validateIdentity($scopeKey, $fieldKind, $fieldKey);
        $parentJsonFields = $fieldKind === 'json_child' ? $this->parentJsonFieldsFromData($data) : [];
        $migrationData = $this->columnMigration->dualWrite($data, $scopeKey);
        if ($fieldKind === 'json_child' && empty($parentJsonFields)) {
            $parentJsonFields = $this->splitList($migrationData['parent_json_field']);
        }
        $isBusinessField = $fieldKind !== 'table_json';
        $component = $isBusinessField ? DataValue::string($data, 'component', 'text') : 'jsonEditor';
        $this->validateComponent($fieldKind, $component);
        $linkageRules = $isBusinessField ? $this->normalizeFieldConfigLinkageRules($data) : [];

        return [
            'scope_key' => $scopeKey,
            'field_category' => $fieldKind,
            'parent_json_field' => $fieldKind === 'json_child'
                ? $migrationData['parent_json_field']
                : '',
            'json_field' => $this->jsonFieldFromKind($fieldKind, $scopeKey, $fieldKey, $parentJsonFields, $migrationData),
            /*
             * 扩展表单分组是运营配置的中文名称，例如“平台配置”“SDK配置”。
             * 它只用于表单分组和排序，不是 SQL 字段、路由或权限标识，不能按
             * safeIdentifier() 处理，否则中文会被清空，运行时会把字段全部放回
             * 默认分组。
             */
            'section_key' => $isBusinessField ? $migrationData['section_key'] : '',
            'section_title' => $isBusinessField ? $migrationData['section_title'] : '',
            'sort_order' => $isBusinessField ? (int)DataValue::value($data, 'sort_order', 0) : 0,
            'field_code' => $fieldKey,
            'field_label' => DataValue::string($data, 'field_label', $fieldKey),
            'component' => $component,
            'value_type' => $isBusinessField ? DataValue::string($data, 'value_type', 'string') : 'json',
            'help' => DataValue::string($data, 'help'),
            'remark' => DataValue::string($data, 'remark'),
            'allow_data_scope' => $isBusinessField ? DataValue::boolInt(DataValue::value($data, 'allow_data_scope', 0)) : 0,
            'option_config' => DataValue::jsonText($isBusinessField ? $this->options->normalizeForSave($this->normalizeRows(DataValue::value($data, 'option_config', []))) : []),
            'linkage_rules' => DataValue::jsonText($linkageRules),
            'validation_rules' => DataValue::jsonText($isBusinessField ? $this->normalizeRuleRows(DataValue::value($data, 'validation_rules', []), true) : []),
            'auto_fill_rules' => DataValue::jsonText($isBusinessField ? $this->normalizeAutoFillRules($this->normalizeRows(DataValue::value($data, 'auto_fill_rules', []))) : []),
            'additional_fields' => DataValue::jsonText($isBusinessField ? $this->normalizeAdditionalFields($this->normalizeRows(DataValue::value($data, 'additional_fields', []))) : []),
            'status' => (int)DataValue::value($data, 'status', 1),
        ];
    }

    public function fieldKindFromData(array $data)
    {
        $kind = DataValue::string($data, 'field_category', DataValue::string($data, 'field_kind', ''));
        if (in_array($kind, ['common', 'table_field', 'table_json', 'json_child'], true)) {
            return $kind;
        }
        $jsonField = DataValue::string($data, 'json_field', 'root');
        return $jsonField === 'root' ? 'common' : 'json_child';
    }

    private function scopeKeyFromData(array $data, $fieldKind)
    {
        $scopeKey = DataValue::string($data, 'scope_key', DataValue::string($data, 'table_name', ''));
        return $scopeKey === '' && $fieldKind === 'common' ? 'all' : $scopeKey;
    }

    private function fieldKeyFromData(array $data)
    {
        return DataValue::string($data, 'field_code', DataValue::string($data, 'field_key', ''));
    }

    private function validateIdentity($scopeKey, $fieldKind, $fieldKey)
    {
        if ($fieldKey === '') {
            throw new FieldConfigValidationException(['field_code' => '字段代码不能为空']);
        }
        if ($scopeKey === '') {
            throw new FieldConfigValidationException(['scope_key' => '字段范围不能为空']);
        }
        $sharedScope = $scopeKey === 'all'
            || strpos($scopeKey, 'module:') === 0
            || strpos($scopeKey, 'feature:') === 0;
        if ($fieldKind === 'common' && !$sharedScope) {
            throw new FieldConfigValidationException(['scope_key' => '通用字段只能选择所有功能、模块或具体功能范围']);
        }
        if ($fieldKind !== 'common' && $sharedScope) {
            throw new FieldConfigValidationException(['scope_key' => '业务表字段必须选择真实业务表']);
        }
    }

    private function validateComponent($fieldKind, $component)
    {
        if ($fieldKind === 'common'
            && !in_array($component, ['select', 'multiSelect', 'radio', 'checkbox'], true)) {
            throw new FieldConfigValidationException([
                'component' => '通用字段只允许使用单选、多选、单选按钮或复选框组件',
            ]);
        }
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
                    $item[$field] = implode("\n", array_values(array_filter(array_map('strval', $item[$field]), 'strlen')));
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
        if (DataValue::string($item, 'driver') === '__fd_required_scene' && DataValue::string($item, 'value') === 'sdk') {
            $item['required_type'] = 'custom';
            $item['scene'] = 'sdk';
            unset($item['driver'], $item['operator'], $item['value']);
        }
        $requiredType = $this->normalizeRequiredType(DataValue::string($item, 'required_type'));
        if ($requiredType === '') {
            $requiredType = $this->requiredTypeFromLegacyRule($item);
        }
        $item['required_type'] = $requiredType;
        if ($requiredType === 'custom') {
            $scene = $this->normalizeCustomScene(DataValue::string($item, 'scene', ''));
            if ($scene === '') {
                return [];
            }
            $item['scene'] = $scene;
            unset($item['driver'], $item['operator'], $item['value']);
            return $item;
        }
        if ($requiredType === 'field') {
            if (DataValue::string($item, 'scene') === 'online' && DataValue::string($item, 'driver') === '') {
                $item['driver'] = 'online';
                $item['operator'] = '=';
                $item['value'] = '1';
            }
            if (!isset($item['driver']) || trim((string)$item['driver']) === '') {
                return [];
            }
            $item['driver'] = trim((string)$item['driver']);
            $item['operator'] = isset($item['operator']) && (string)$item['operator'] !== '' ? (string)$item['operator'] : '=';
            unset($item['scene']);
            return $item;
        }
        unset($item['scene'], $item['driver'], $item['operator'], $item['value']);
        return $item;
    }

    private function requiredTypeFromLegacyRule(array $item)
    {
        $scene = DataValue::string($item, 'scene');
        if (in_array($scene, ['sdk', 'pack', 'package', 'packaging', '打包前'], true)) {
            return 'custom';
        }
        if ($scene === 'online') {
            if (DataValue::string($item, 'driver') === '') {
                $item['driver'] = 'online';
                $item['operator'] = '=';
                $item['value'] = '1';
            }
            return 'field';
        }
        if ($scene === 'edit') {
            return 'edit';
        }
        if (DataValue::string($item, 'driver') !== '') {
            return 'field';
        }
        return 'create';
    }

    private function normalizeRequiredType($type)
    {
        $type = trim((string)$type);
        return in_array($type, ['create', 'edit', 'field', 'custom'], true) ? $type : '';
    }

    private function normalizeCustomScene($scene)
    {
        $scene = trim((string)$scene);
        if (in_array($scene, ['pack', 'package', 'packaging', '打包前'], true)) {
            return 'sdk';
        }
        return DataValue::safeIdentifier($scene, true);
    }

    private function normalizeAutoFillRules(array $items)
    {
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sourceType = isset($item['source_type']) ? (string)$item['source_type'] : 'fixed';
            if (!in_array($sourceType, ['fixed', 'field', 'additional', 'template', 'server'], true)) {
                continue;
            }
            $row = [
                'source_type' => $sourceType,
                'value' => isset($item['value']) ? (string)$item['value'] : '',
                'source_field' => DataValue::safeIdentifier(isset($item['source_field']) ? $item['source_field'] : '', true),
                'additional_key' => DataValue::safeIdentifier(isset($item['additional_key']) ? $item['additional_key'] : '', true),
                'template' => isset($item['template']) ? (string)$item['template'] : '',
                'overwrite' => isset($item['overwrite']) && in_array((string)$item['overwrite'], ['always', 'source_change'], true) ? (string)$item['overwrite'] : 'empty',
            ];
            if ($row['source_type'] === 'fixed' && $row['value'] === '') {
                continue;
            }
            if (in_array($row['source_type'], ['field', 'server'], true) && $row['source_field'] === '') {
                continue;
            }
            if ($row['source_type'] === 'additional' && ($row['source_field'] === '' || $row['additional_key'] === '')) {
                continue;
            }
            if ($row['source_type'] === 'template' && $row['template'] === '') {
                continue;
            }
            $normalized[] = $row;
        }
        return $normalized;
    }

    private function normalizeAdditionalFields(array $items)
    {
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sourceField = DataValue::safeIdentifier(isset($item['source_field']) ? $item['source_field'] : '', true);
            $additionalKey = DataValue::safeIdentifier(isset($item['additional_key']) ? $item['additional_key'] : '', true);
            if ($sourceField === '' || $additionalKey === '') {
                continue;
            }
            $save = DataValue::boolInt(isset($item['save']) ? $item['save'] : 0);
            $targetField = DataValue::safeIdentifier(isset($item['target_field']) ? $item['target_field'] : '', true);
            if ($save === 1 && $targetField === '') {
                continue;
            }
            $normalized[] = [
                'source_field' => $sourceField,
                'additional_key' => $additionalKey,
                'target_field' => $targetField,
                'label' => isset($item['label']) ? (string)$item['label'] : '',
                'save' => $save,
            ];
        }
        return $normalized;
    }

    private function normalizeFieldConfigLinkageRules(array $data)
    {
        $optionRules = $this->normalizeRuleRows(DataValue::value($data, 'option_filter_rules', []));
        $visibilityRules = $this->normalizeRuleRows(DataValue::value($data, 'field_visibility_rules', []));
        if (
            !array_key_exists('option_filter_rules', $data)
            && !array_key_exists('field_visibility_rules', $data)
            && DataValue::value($data, 'linkage_rules', []) !== []
        ) {
            return $this->normalizeRuleRows(DataValue::value($data, 'linkage_rules', []));
        }

        $rules = [];
        foreach ($optionRules as $rule) {
            if (!isset($rule['option_values']) || $rule['option_values'] === '' || $rule['option_values'] === []) {
                continue;
            }
            unset($rule['visible']);
            $rules[] = $rule;
        }
        foreach ($visibilityRules as $rule) {
            if (!array_key_exists('visible', $rule) || (string)$rule['visible'] === '') {
                continue;
            }
            unset($rule['option_values']);
            $rules[] = $rule;
        }
        return $rules;
    }

    private function jsonFieldFromKind($fieldKind, $tableName, $fieldKey, array $parentJsonFields, array $data)
    {
        if (in_array($fieldKind, ['common', 'table_field'], true)) {
            return 'root';
        }
        if ($fieldKind === 'table_json') {
            return $fieldKey;
        }
        $container = $this->jsonContainerFromParent(isset($parentJsonFields[0]) ? $parentJsonFields[0] : '', $tableName);
        if ($container !== '') {
            return $container;
        }
        return DataValue::string($data, 'json_field', 'root');
    }

    private function parentJsonFieldsFromData(array $data)
    {
        if (array_key_exists('json_containers', $data)) {
            return $this->splitList($this->listText(DataValue::value($data, 'json_containers', [])));
        }
        return $this->splitList($this->listText(DataValue::value($data, 'parent_json_field', [])));
    }

    private function jsonContainerFromParent($parentJsonField, $tableName = '')
    {
        $parentJsonField = (string)$parentJsonField;
        if ($parentJsonField === '') {
            return '';
        }
        $prefix = $tableName !== '' ? $tableName . '.' : '';
        if ($prefix !== '' && strpos($parentJsonField, $prefix) === 0) {
            return substr($parentJsonField, strlen($prefix));
        }
        $parts = explode('.', $parentJsonField);
        return end($parts);
    }

    private function normalizeRows($value)
    {
        if (!is_array($value)) {
            $value = DataValue::decodeJson($value, []);
        }
        $rows = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $rows[] = $item;
            }
        }
        return $rows;
    }

    private function listText($value)
    {
        if (is_array($value)) {
            return implode(',', $value);
        }
        return (string)$value;
    }

    private function splitList($value)
    {
        if ($value === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }

}
