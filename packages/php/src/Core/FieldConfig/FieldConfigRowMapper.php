<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/** Converts persisted field rows into editor-facing values without changing stored semantics. */
class FieldConfigRowMapper
{
    private $options;
    private $columnMigration;

    public function __construct(?FieldConfigOptions $options = null)
    {
        $this->options = $options ?: new FieldConfigOptions();
        $this->columnMigration = new FieldConfigColumnMigrationContract();
    }

    public function map(array $row)
    {
        // 运行时统一使用旧的内部键，数据库契约已经改为 scope_key /
        // field_category / field_code；这样页面 schema 和业务服务可以渐进迁移，
        // 但所有新写入只经过新列。
        if ((!isset($row['scope_key']) || (string)$row['scope_key'] === '') && isset($row['table_name'])) {
            $row['scope_key'] = $row['table_name'];
        }
        if ((!isset($row['field_category']) || (string)$row['field_category'] === '') && isset($row['field_kind'])) {
            $row['field_category'] = $row['field_kind'];
        }
        if ((!isset($row['field_code']) || (string)$row['field_code'] === '') && isset($row['field_key'])) {
            $row['field_code'] = $row['field_key'];
        }
        $row['scope_key'] = isset($row['scope_key']) ? (string)$row['scope_key'] : 'all';
        $row['field_category'] = isset($row['field_category']) ? (string)$row['field_category'] : 'common';
        $row['field_code'] = isset($row['field_code']) ? (string)$row['field_code'] : '';
        $row['table_name'] = $row['scope_key'] === 'all' ? '' : $row['scope_key'];
        $row['field_kind'] = $row['field_category'];
        $row['field_key'] = $row['field_code'];
        $optionConfig = $this->options->fromRow($row);
        $linkageRules = DataValue::decodeJson(isset($row['linkage_rules']) ? $row['linkage_rules'] : '', []);
        $validationRules = $this->normalizeValidationRules(DataValue::decodeJson(isset($row['validation_rules']) ? $row['validation_rules'] : '', []));
        $autoFillRules = $this->normalizeAutoFillRules(DataValue::decodeJson(isset($row['auto_fill_rules']) ? $row['auto_fill_rules'] : '', []));
        $additionalFields = $this->normalizeAdditionalFields(DataValue::decodeJson(isset($row['additional_fields']) ? $row['additional_fields'] : '', []));

        $row['field_kind'] = $this->fieldKindFromRow($row);
        $row['field_category'] = $row['field_kind'];
        $row['field_code'] = $row['field_key'];
        if ($row['field_kind'] === 'common') {
            $scope = $row['scope_key'];
            if ($scope === 'all') {
                $row['scope_mode'] = 'all';
                $row['scope_modules'] = [];
                $row['scope_features'] = [];
            } elseif (strpos($scope, 'module:') === 0) {
                $row['scope_mode'] = 'module';
                $row['scope_modules'] = [substr($scope, 7)];
                $row['scope_features'] = [];
            } elseif (strpos($scope, 'feature:') === 0) {
                $row['scope_mode'] = 'feature';
                $row['scope_modules'] = [];
                $row['scope_features'] = [substr($scope, 8)];
            }
        }
        $row['fieldKindLabel'] = $this->fieldKindLabel($row['field_kind']);
        $row['scopeLabel'] = FieldConfigScope::label(isset($row['table_name']) ? $row['table_name'] : '');
        $mergedColumns = $this->columnMigration->read($row);
        $row['parent_json_field'] = $this->parentJsonFieldFromRow($row, $mergedColumns['json_containers']);
        $row['parentJsonLabel'] = empty($row['parent_json_field']) ? '' : implode("\n", $row['parent_json_field']);
        $row['section_key'] = $mergedColumns['group_title'];
        $row['section_title'] = $mergedColumns['group_title'];
        $row['sort_order'] = isset($row['sort_order']) ? (int)$row['sort_order'] : 0;
        $row['remark'] = isset($row['remark']) ? (string)$row['remark'] : '';
        $row['allow_data_scope'] = isset($row['allow_data_scope']) ? DataValue::boolInt($row['allow_data_scope']) : 0;
        $row['storage_containers'] = $this->storageContainersFromParent($row);
        $row['option_config'] = $optionConfig;
        $row['linkage_rules'] = $linkageRules;
        $row['option_filter_rules'] = $this->optionFilterRulesFromLinkageRules($linkageRules);
        $row['field_visibility_rules'] = $this->visibilityRulesFromLinkageRules($linkageRules);
        $row['validation_rules'] = $validationRules;
        $row['auto_fill_rules'] = $autoFillRules;
        $row['additional_fields'] = $additionalFields;
        $row['optionSummary'] = $this->options->summary($optionConfig);
        $row['linkageSummary'] = $this->linkageSummary($linkageRules);
        $row['validationSummary'] = $this->validationSummary($validationRules);
        $row['statusLabel'] = $this->statusLabel(isset($row['status']) ? $row['status'] : null);
        foreach (['scope', 'config_mode', 'required', 'os', 'plat', 'driver_scopes', 'storage_paths', 'processor_refs', 'version_status', 'dry_run_enabled', 'trace_enabled'] as $compatField) {
            unset($row[$compatField]);
        }
        return $row;
    }

    public function fieldKindFromRow(array $row)
    {
        $kind = isset($row['field_category'])
            ? (string)$row['field_category']
            : (isset($row['field_kind']) ? (string)$row['field_kind'] : '');
        if ($kind === 'table_field') {
            return 'table_field';
        }
        if (in_array($kind, ['common', 'table_json', 'json_child'], true)) {
            return $kind;
        }
        if (isset($row['scope']) && $row['scope'] === 'global') {
            return 'common';
        }
        $jsonField = isset($row['json_field']) ? (string)$row['json_field'] : 'root';
        return $jsonField === 'root' ? 'common' : 'json_child';
    }

    private function fieldKindLabel($kind)
    {
        if ($kind === 'table_json') {
            return '表JSON字段';
        }
        if ($kind === 'json_child') {
            return '表JSON所属字段';
        }
        if ($kind === 'table_field') {
            return '表字段';
        }
        return '通用字段';
    }

    private function parentJsonFieldFromRow(array $row, array $mergedContainers = [])
    {
        if (!empty($mergedContainers)) {
            $table = isset($row['table_name']) ? (string)$row['table_name'] : '';
            $parents = [];
            foreach ($mergedContainers as $container) {
                $parents[] = $table !== '' ? $table . '.' . $container : $container;
            }
            return array_values(array_unique($parents));
        }
        $parent = isset($row['parent_json_field']) ? (string)$row['parent_json_field'] : '';
        if ($parent !== '') {
            return $this->splitList($parent);
        }
        if ($this->fieldKindFromRow($row) !== 'json_child') {
            return [];
        }
        $table = isset($row['table_name']) ? (string)$row['table_name'] : '';
        $jsonField = isset($row['json_field']) ? (string)$row['json_field'] : '';
        if ($table === '' || $jsonField === '' || $jsonField === 'root') {
            return [];
        }
        return [$table . '.' . $jsonField];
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

    private function normalizeValidationRules(array $items)
    {
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (DataValue::string($item, 'driver') === '__fd_required_scene' && DataValue::string($item, 'value') === 'sdk') {
                $item['required_type'] = 'custom';
                $item['scene'] = 'sdk';
                unset($item['driver'], $item['operator'], $item['value']);
            }
            $requiredType = DataValue::string($item, 'required_type');
            if (!in_array($requiredType, ['create', 'edit', 'field', 'custom'], true)) {
                $requiredType = $this->requiredTypeFromLegacyRule($item);
            }
            $item['required_type'] = $requiredType;
            if ($requiredType === 'custom') {
                $scene = $this->normalizeCustomScene(DataValue::string($item, 'scene'));
                if ($scene === '') {
                    continue;
                }
                $item['scene'] = $scene;
                unset($item['driver'], $item['operator'], $item['value']);
            } elseif ($requiredType === 'field') {
                if (DataValue::string($item, 'scene') === 'online' && DataValue::string($item, 'driver') === '') {
                    $item['driver'] = 'online';
                    $item['operator'] = '=';
                    $item['value'] = '1';
                }
                unset($item['scene']);
            } else {
                unset($item['scene'], $item['driver'], $item['operator'], $item['value']);
            }
            $normalized[] = $item;
        }
        return $normalized;
    }

    private function requiredTypeFromLegacyRule(array $item)
    {
        $scene = DataValue::string($item, 'scene');
        if (in_array($scene, ['sdk', 'pack', 'package', 'packaging', '打包前'], true)) {
            return 'custom';
        }
        if ($scene === 'online' || DataValue::string($item, 'driver') !== '') {
            return 'field';
        }
        if ($scene === 'edit') {
            return 'edit';
        }
        return 'create';
    }

    private function normalizeCustomScene($scene)
    {
        $scene = trim((string)$scene);
        if (in_array($scene, ['pack', 'package', 'packaging', '打包前'], true)) {
            return 'sdk';
        }
        return DataValue::safeIdentifier($scene, true);
    }

    private function optionFilterRulesFromLinkageRules(array $rules)
    {
        $rows = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !isset($rule['option_values']) || $rule['option_values'] === '' || $rule['option_values'] === []) {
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
            if (!is_array($rule) || !array_key_exists('visible', $rule) || (string)$rule['visible'] === '') {
                continue;
            }
            unset($rule['option_values']);
            $rows[] = $rule;
        }
        return $rows;
    }

    private function storageContainersFromParent(array $row)
    {
        $containers = [];
        $tableName = isset($row['table_name']) ? (string)$row['table_name'] : '';
        foreach (isset($row['parent_json_field']) && is_array($row['parent_json_field']) ? $row['parent_json_field'] : [] as $parentJsonField) {
            $container = $this->jsonContainerFromParent($parentJsonField, $tableName);
            if ($container !== '') {
                $containers[] = $container;
            }
        }
        if (empty($containers) && !empty($row['json_field'])) {
            $containers[] = (string)$row['json_field'];
        }
        if (empty($containers)) {
            $containers[] = 'root';
        }
        return array_values(array_unique($containers));
    }

    private function linkageSummary(array $rules)
    {
        if (empty($rules)) {
            return '<span>通用可选项</span>';
        }
        $lines = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $line = $this->ruleConditionSummary($rule);
            if (isset($rule['option_values']) && (string)$rule['option_values'] !== '') {
                $line .= ' => ' . $this->listSummary($rule['option_values']);
            } elseif (array_key_exists('visible', $rule)) {
                $line .= ((string)$rule['visible'] === '1') ? ' => 显示' : ' => 隐藏';
            }
            $lines[] = $this->html($line);
        }
        return '<span>' . implode('<br>', $lines) . '</span>';
    }

    private function validationSummary(array $rules)
    {
        if (empty($rules)) {
            return '<span>无特殊校验</span>';
        }
        $lines = [];
        foreach ($rules as $rule) {
            $type = isset($rule['type']) ? $rule['type'] : 'required';
            $driver = isset($rule['driver']) ? (string)$rule['driver'] : '';
            $prefix = $driver === '' ? '默认' : $driver . ' ' . (isset($rule['operator']) ? $rule['operator'] : '=') . ' ' . (isset($rule['value']) ? $rule['value'] : '');
            $lines[] = $prefix . ':' . $type;
        }
        return '<span>' . implode('<br>', $lines) . '</span>';
    }

    private function statusLabel($value)
    {
        // 历史字段配置没有 status 列值，必须继续视为启用，避免升级后被整批隐藏。
        if ($value === null || (string)$value === '' || (string)$value === '1') {
            return '正常';
        }
        return '停用';
    }

    private function ruleConditionSummary(array $rule)
    {
        if (!empty($rule['conditions']) && is_array($rule['conditions'])) {
            $parts = [];
            foreach ($rule['conditions'] as $condition) {
                if (is_array($condition)) {
                    $parts[] = $this->conditionSummary($condition);
                }
            }
            $joiner = isset($rule['logic']) && strtolower((string)$rule['logic']) === 'or' ? ' 或 ' : ' 且 ';
            return empty($parts) ? '默认' : implode($joiner, $parts);
        }

        return $this->conditionSummary([
            'field' => isset($rule['driver']) ? $rule['driver'] : '',
            'operator' => isset($rule['operator']) ? $rule['operator'] : '=',
            'value' => isset($rule['value']) ? $rule['value'] : '',
        ]);
    }

    private function conditionSummary(array $condition)
    {
        $field = isset($condition['field']) ? (string)$condition['field'] : '';
        if ($field === '' && isset($condition['driver'])) {
            $field = (string)$condition['driver'];
        }
        if ($field === '') {
            return '默认';
        }
        $operator = isset($condition['operator']) ? (string)$condition['operator'] : '=';
        $value = $this->listSummary(isset($condition['value']) ? $condition['value'] : '');
        if (preg_match('/^[a-z ]+$/i', $operator)) {
            return $field . ' ' . $operator . ' ' . $value;
        }
        return $field . $operator . $value;
    }

    private function listSummary($value)
    {
        if (is_array($value)) {
            $items = array_values(array_filter(array_map('strval', $value), 'strlen'));
        } else {
            $items = preg_split('/[\r\n,]+/', (string)$value);
            $items = array_values(array_filter(array_map('trim', $items), 'strlen'));
        }
        return implode(',', $items);
    }

    private function html($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    private function splitList($value)
    {
        if ($value === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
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
        return (string)end($parts);
    }

}
