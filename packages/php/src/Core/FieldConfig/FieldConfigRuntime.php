<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\OptionItems;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置运行时门面：合并配置行与代码声明，提供表单、选项、校验及 JSON 保存视图。
 *
 * 两个内部 trait 只提供私有实现，共享本实例的配置快照；不新增公开 API 或继承层。
 * 这里只编排运行时步骤，不读取框架状态或执行业务持久化。
 */
class FieldConfigRuntime
{
    use FieldConfigRuleEvaluator;
    use FieldConfigOptionNormalizer;

    /** @var array 已启用、已归一化的配置行，保持输入顺序。 */
    private $rows = [];

    /** @var array<string, array> 按 field_key 分组的配置行索引，避免单字段查找 O(N) 扫描。 */
    private $rowsByFieldKey = [];

    /** @var array<string, array> 按表名缓存的 declaredJsonFields 结果。 */
    private $declaredJsonFieldsCache = [];

    /** @var array 按表名索引的代码字段声明。 */
    private $codeFieldsByTable = [];

    /** @var OptionSourceNormalizer 无框架依赖的选项源解析器。 */
    private $optionSourceNormalizer;

    /** @var callable|null 宿主字段联动规则适配器，可在重复归一化时再次调用。 */
    private $linkageRuleAdapter;

    /**
     * 初始化已启用配置行与代码声明；归一化时保留宿主适配器调用顺序。
     *
     * @param array $rows 已加载的字段配置行。
     * @param array $codeFieldsByTable 按表名索引的代码字段声明。
     * @param callable|null $linkageRuleAdapter 可选宿主适配器，接收配置行与联动规则。
     * @return void
     */
    public function __construct(
        array $rows = [],
        array $codeFieldsByTable = [],
        $linkageRuleAdapter = null
    ) {
        $this->optionSourceNormalizer = new OptionSourceNormalizer();
        $this->linkageRuleAdapter = is_callable($linkageRuleAdapter) ? $linkageRuleAdapter : null;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // 停用配置必须在进入选项、联动、校验、自动填充和保存 payload 前移除，
            // 不能只依赖列表隐藏，否则旧配置仍会影响业务保存。
            if (isset($row['status']) && (string) $row['status'] !== '' && (int) $row['status'] === 0) {
                continue;
            }
            $normalizedRow = $this->normalizeRow($row);
            $this->rows[] = $normalizedRow;
            if ($normalizedRow['field_kind'] !== 'table_json' && $normalizedRow['field_key'] !== '') {
                $this->rowsByFieldKey[$normalizedRow['field_key']][] = $normalizedRow;
            }
        }
        foreach ($codeFieldsByTable as $tableName => $fields) {
            $tableName = (string) $tableName;
            if (!is_array($fields)) {
                continue;
            }
            $this->codeFieldsByTable[$tableName] = [];
            foreach ($fields as $field) {
                if (is_array($field)) {
                    $normalized = $this->normalizeCodeField($field, $tableName);
                    if ($normalized['field_key'] !== '') {
                        $this->codeFieldsByTable[$tableName][] = $normalized;
                    }
                }
            }
        }
    }

    /**
     * 从字段配置行构建独立的运行时实例。
     *
     * @param array $rows 已加载的字段配置行。
     * @param array $codeFieldsByTable 按表名索引的代码字段声明。
     * @param callable|null $linkageRuleAdapter 可选宿主联动规则适配器。
     * @return self
     */
    public static function fromRows(
        array $rows = [],
        array $codeFieldsByTable = [],
        $linkageRuleAdapter = null
    ) {
        return new self($rows, $codeFieldsByTable, $linkageRuleAdapter);
    }

    /**
     * 从页面 schema 提取可由字段配置覆盖的代码字段。
     *
     * @param array $schema 编译后的页面 schema。
     * @param string $tableName 字段所属表名。
     * @return array 按表名索引的代码字段。
     */
    public static function codeFieldsFromPageSchema(array $schema, $tableName)
    {
        $fields = [];
        if (empty($schema['flowdeskCodeFields']) || !is_array($schema['flowdeskCodeFields'])) {
            return [$tableName => []];
        }
        foreach ($schema['flowdeskCodeFields'] as $pageFields) {
            if (!is_array($pageFields)) {
                continue;
            }
            foreach ($pageFields as $field) {
                if (is_array($field)) {
                    $fields[] = $field;
                }
            }
        }
        return [$tableName => $fields];
    }

    /**
     * 批量提取页面代码字段；指定表不存在时仍返回该表的空列表。
     *
     * @param array $schemasByTable 按表名索引的页面 schema。
     * @param string $onlyTableName 可选的单表过滤条件。
     * @return array 按表名索引的代码字段。
     */
    public static function codeFieldsFromPageSchemas(array $schemasByTable, $onlyTableName = '')
    {
        $references = [];
        foreach ($schemasByTable as $tableName => $schema) {
            $tableName = (string) $tableName;
            if ($onlyTableName !== '' && $tableName !== (string) $onlyTableName) {
                continue;
            }
            if (!is_array($schema)) {
                continue;
            }
            $pageReferences = self::codeFieldsFromPageSchema($schema, $tableName);
            if (isset($pageReferences[$tableName])) {
                $references[$tableName] = $pageReferences[$tableName];
            }
        }
        if ($onlyTableName !== '' && !isset($references[(string) $onlyTableName])) {
            $references[(string) $onlyTableName] = [];
        }
        return $references;
    }

    /**
     * 返回可注入表单的字段；JSON 子字段须具有已声明父字段。
     *
     * @param string $tableName 当前表名。
     * @return array 按字段 key 索引的表单定义。
     */
    public function formFieldsForTable($tableName)
    {
        $tableName = (string) $tableName;
        $jsonFields = $this->declaredJsonFields($tableName);
        $fields = [];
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

            $field = $this->formFieldFromRow($row);
            if (!empty($field['key'])) {
                if (isset($fields[$field['key']]) && !$this->shouldReplaceFormField($fields[$field['key']], $field)) {
                    continue;
                }
                $fields[$field['key']] = $field;
            }
        }
        return $fields;
    }

    /**
     * 读取单个字段的表单定义，优先使用当前表的配置。
     *
     * @param string $tableName 当前表名。
     * @param string $fieldKey 字段 key。
     * @return array|null 未找到配置时返回 null。
     */
    public function formFieldForTableField($tableName, $fieldKey)
    {
        $row = $this->fieldConfigRowForTableField($tableName, $fieldKey);
        return $row ? $this->formFieldFromRow($row) : null;
    }

    /**
     * 读取经过联动过滤的固定选项映射；动态查表选项不在此展开。
     *
     * @param string $tableName 当前表名。
     * @param string $fieldKey 字段 key。
     * @param array $data 联动依赖的数据。
     * @return array value 到 label 的映射。
     */
    public function optionMapForField(
        $tableName,
        $fieldKey,
        array $data = []
    ) {
        $row = $this->fieldConfigRowForTableField($tableName, $fieldKey);
        if (!$row) {
            return [];
        }
        $items = $this->optionsForField($row, $data);
        $map = [];
        foreach ($items as $item) {
            if (!is_array($item) || !array_key_exists('value', $item)) {
                continue;
            }
            $value = (string) $item['value'];
            if ($value === '') {
                continue;
            }
            $map[$value] = isset($item['label']) ? (string) $item['label'] : $value;
        }
        return $map;
    }

    /**
     * 读取单个固定选项的展示文案。
     *
     * @param string $tableName 当前表名。
     * @param string $fieldKey 字段 key。
     * @param mixed $value 待匹配的原始值。
     * @param string $default 未命中时的默认文案。
     * @param array $data 联动依赖的数据。
     * @return string
     */
    public function optionLabel(
        $tableName,
        $fieldKey,
        $value,
        $default = '',
        array $data = []
    ) {
        return DataValue::labelFromMap($value, $this->optionMapForField($tableName, $fieldKey, $data), $default);
    }

    private function fieldConfigRowForTableField($tableName, $fieldKey)
    {
        $tableName = (string) $tableName;
        $fieldKey = (string) $fieldKey;
        if ($fieldKey === '' || empty($this->rowsByFieldKey[$fieldKey])) {
            return null;
        }
        if (!array_key_exists($tableName, $this->declaredJsonFieldsCache)) {
            $this->declaredJsonFieldsCache[$tableName] = $this->declaredJsonFields($tableName);
        }
        $jsonFields = $this->declaredJsonFieldsCache[$tableName];
        $matched = null;
        foreach ($this->rowsByFieldKey[$fieldKey] as $row) {
            if (!$this->rowAvailableInTableContext($row, $tableName)) {
                continue;
            }
            if ($row['field_kind'] === 'json_child' && !$this->hasDeclaredParent($row, $jsonFields)) {
                continue;
            }
            if ($row['table_name'] === $tableName) {
                return $row;
            }
            $matched = $row;
        }
        return $matched;
    }

    /**
     * 读取共享查表源的字段层级，按层级升序排列。
     *
     * @param string $tableName 当前表名。
     * @param string $sourceKey 共享源标识。
     * @return array 包含字段、层级及取值列的列表。
     */
    public function sharedLookupLevels($tableName, $sourceKey)
    {
        $levels = [];
        foreach ($this->rows as $row) {
            if (!$this->rowAvailableInTableContext($row, (string) $tableName)) {
                continue;
            }
            $config = $this->resolvedOptionConfigForRow($row);
            foreach ($config as $source) {
                if (
                    !is_array($source)
                    || (string) $this->value($source, 'type', '') !== 'table'
                    || (string) $this->value($source, 'shared_source_key', '') !== (string) $sourceKey
                ) {
                    continue;
                }
                $level = (int) $this->value($source, 'shared_level', 0);
                if ($level < 1 || $row['field_key'] === '') {
                    continue;
                }
                $levels[$row['field_key']] = [
                    'fieldKey' => $row['field_key'],
                    'level' => $level,
                    'valueField' => (string) $this->value($source, 'value_field', ''),
                    'labelField' => (string) $this->value($source, 'label_field', ''),
                ];
            }
        }
        usort($levels, function ($left, $right) {
            return (int) $left['level'] - (int) $right['level'];
        });
        return array_values($levels);
    }

    /**
     * 合并代码与配置字段，按作用域优先级生成字段选择项。
     *
     * @param string $tableName 当前表名，空字符串表示不限表。
     * @param bool $includeOptions 是否附带固定选项子项。
     * @return array 字段选择项列表。
     */
    public function fieldPickerItems($tableName = '', $includeOptions = false)
    {
        $tableName = (string) $tableName;
        $items = [];
        $seen = [];
        foreach ($this->codeFieldsForTable($tableName) as $field) {
            $item = $this->fieldPickerItemFromCodeField($field, $includeOptions);
            $seen[$item['value']] = count($items);
            $items[] = $item;
        }
        foreach ($this->rows as $row) {
            if ($row['field_kind'] === 'table_json' || $row['field_key'] === '') {
                continue;
            }
            if (!$this->rowAvailableInTableContext($row, $tableName)) {
                continue;
            }

            $item = $this->fieldPickerItemFromConfigRow($row, $includeOptions);
            if (isset($seen[$item['value']])) {
                $index = $seen[$item['value']];
                $existing = $items[$index];
                $candidatePriority = $this->fieldPickerItemPriority($item, $tableName);
                $existingPriority = $this->fieldPickerItemPriority($existing, $tableName);
                if ($candidatePriority > $existingPriority) {
                    $items[$index] = $item;
                } elseif ($this->canFieldPickerBorrowOptions($existing, $item)) {
                    if ($includeOptions && !empty($item['children'])) {
                        $items[$index]['children'] = $item['children'];
                    }
                    $items[$index]['config_field_kind'] = $row['field_kind'];
                }
                continue;
            }

            $seen[$item['value']] = count($items);
            $items[] = $item;
        }
        return $items;
    }

    /**
     * 列出已声明的 JSON 容器字段。
     *
     * @param string $tableName 当前表名，空字符串表示不限表。
     * @param string $valueMode container 使用容器名，其余值使用表名与容器名。
     * @return array JSON 字段选择项列表。
     */
    public function jsonFieldItems($tableName = '', $valueMode = 'field')
    {
        $tableName = (string) $tableName;
        $items = [];
        foreach ($this->rows as $row) {
            if ($row['field_kind'] !== 'table_json') {
                continue;
            }
            if ($tableName !== '' && $row['table_name'] !== $tableName) {
                continue;
            }
            if ($row['table_name'] === '' || $row['field_key'] === '') {
                continue;
            }
            $value = $valueMode === 'container' ? $row['field_key'] : $row['table_name'] . '.' . $row['field_key'];
            $items[] = [
                'label' => $value,
                'value' => $value,
                'table_name' => $row['table_name'],
                'field_key' => $row['field_key'],
                'field_kind' => 'table_json',
            ];
        }
        return $items;
    }

    /**
     * 将 JSON 容器中的子字段展开到行数据，保留有效标量的覆盖规则。
     *
     * @param string $tableName 当前表名。
     * @param array $row 包含 JSON 字符串或已解码容器的行。
     * @return array 展开后的行数据。
     */
    public function flattenJsonChildValues($tableName, array $row)
    {
        foreach ($this->jsonChildRowsForTable($tableName) as $field) {
            $fieldKey = $field['field_key'];
            if ($fieldKey === '') {
                continue;
            }
            foreach ($this->storageContainers($field) as $container) {
                if ($container === '' || $container === 'root') {
                    continue;
                }
                if (isset($row[$container]) && is_string($row[$container])) {
                    $row[$container] = $this->decodeJson($row[$container], []);
                }
                if (
                    isset($row[$container])
                    && is_array($row[$container])
                    && array_key_exists($fieldKey, $row[$container])
                ) {
                    $value = $this->normalizeJsonChildValue($field, $row[$container][$fieldKey]);
                    // 空 JSON 容器或错误的 [] 展开值不能覆盖已有的真实标量字段。
                    if (
                        $value === '' && isset($row[$fieldKey]) && is_scalar($row[$fieldKey])
                        && (string) $row[$fieldKey] !== ''
                    ) {
                        continue;
                    }
                    $row[$fieldKey] = $value;
                    break;
                }
            }
        }
        return $row;
    }

    /**
     * 将已提交子字段写入各自容器，并保留既有 JSON 内容。
     *
     * @param string $tableName 当前表名。
     * @param array $data 待写入的字段值。
     * @param array $existing 按容器名索引的既有 JSON 字符串或数组。
     * @return array 按容器名索引的 JSON 数据。
     */
    public function buildJsonPayload(
        $tableName,
        array $data,
        array $existing = []
    ) {
        $payload = [];
        foreach ($existing as $key => $value) {
            $payload[$key] = is_string($value) ? $this->decodeJson($value, []) : (is_array($value) ? $value : []);
        }
        foreach ($this->jsonChildRowsForTable($tableName) as $field) {
            $fieldKey = $field['field_key'];
            if ($fieldKey === '' || !array_key_exists($fieldKey, $data)) {
                continue;
            }
            foreach ($this->storageContainers($field) as $container) {
                if ($container === '' || $container === 'root') {
                    continue;
                }
                if (!isset($payload[$container]) || !is_array($payload[$container])) {
                    $payload[$container] = [];
                }
                $payload[$container][$fieldKey] = $this->normalizeJsonChildValue($field, $data[$fieldKey]);
            }
        }
        return $payload;
    }

    /**
     * 评估当前表的字段可见性、选项及操作必填错误。
     *
     * @param string $tableName 当前表名。
     * @param array $data 参与评估的数据。
     * @param string $scene edit 表示编辑，其余值按创建操作处理。
     * @return array 包含 fields 状态与 errors 的结果。
     */
    public function evaluate(
        $tableName,
        array $data,
        $scene = 'create'
    ) {
        return $this->evaluateFields($tableName, $data, $scene);
    }

    /**
     * 读取自定义场景的可见必填字段，并标记各字段是否已有值。
     *
     * @param string $tableName 当前表名。
     * @param array $data 参与评估的数据。
     * @param string $scene 自定义场景；兼容历史场景别名。
     * @return array 必填字段描述列表。
     */
    public function requiredFieldsForScene(
        $tableName,
        array $data,
        $scene
    ) {
        return $this->requiredFieldItems($tableName, $data, $scene);
    }

    /**
     * 依次推导附加值、自动填充、保存附加字段并校验，生成 JSON payload。
     *
     * @param string $tableName 当前表名。
     * @param array $data 提交值与既有值合并后的数据。
     * @param array $options 可信宿主选项，含 operation、existingJson、additionalValues、skipAutoFillFields。
     * @return array 包含 data、json、errors 与 state 的保存准备结果。
     */
    public function prepareSave(
        $tableName,
        array $data,
        array $options = []
    ) {
        $options = $this->optionsWithDerivedAdditionalValues($tableName, $data, $options);
        $data = $this->applyAutoFillRules($tableName, $data, $options);
        $options = $this->optionsWithDerivedAdditionalValues($tableName, $data, $options);
        $data = $this->applyAdditionalFields($tableName, $data, $options);
        $state = $this->evaluate($tableName, $data, isset($options['operation']) ? $options['operation'] : 'create');
        return [
            'data' => $data,
            'json' => $this->buildJsonPayload(
                $tableName,
                $data,
                isset($options['existingJson']) && is_array($options['existingJson'])
                    ? $options['existingJson']
                    : []
            ),
            'errors' => $state['errors'],
            'state' => $state,
        ];
    }

    /**
     * 归一化并去重字段的存储容器，保留父容器优先的顺序。
     *
     * @param array $field 原始或已归一化的字段配置行。
     * @return array 容器名列表。
     */
    public function storageContainers(array $field)
    {
        $field = $this->normalizeRow($field);
        $containers = [];
        foreach ($field['parent_json_field'] as $parentJsonField) {
            $container = $this->jsonContainerFromParent($parentJsonField, $field['table_name']);
            if ($container !== '') {
                $containers[] = $container;
            }
        }
        foreach (
            $this->listValues(isset($field['storage_containers']) ? $field['storage_containers'] : [])
            as $container
        ) {
            if ($container !== '') {
                $containers[] = $container;
            }
        }
        if (empty($containers) && $field['json_field'] !== '') {
            $containers[] = $field['json_field'];
        }
        return array_values(array_unique($containers));
    }

    /**
     * Normalize a configured JSON child before it crosses the storage boundary.
     * Legacy list responses may hydrate scalar controls with [] or {value,label};
     * only explicitly multi-value controls may retain an array.
     *
     * @param array $field Normalized field metadata.
     * @param mixed $value Runtime value from a row or submitted form.
     * @return mixed
     */
    private function normalizeJsonChildValue(array $field, $value)
    {
        if (is_array($value) && (array_key_exists('value', $value) || array_key_exists('key', $value))) {
            $value = array_key_exists('value', $value) ? $value['value'] : $value['key'];
        }
        if (is_object($value)) {
            $value = (array) $value;
            if (array_key_exists('value', $value) || array_key_exists('key', $value)) {
                $value = array_key_exists('value', $value) ? $value['value'] : $value['key'];
            }
        }
        if (!$this->jsonChildAcceptsArray($field)) {
            if (is_array($value)) {
                return count($value) === 1 && is_scalar(reset($value)) ? reset($value) : '';
            }
            return is_scalar($value) || $value === null ? ($value === null ? '' : $value) : '';
        }
        return is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]);
    }

    /** @param array $field Normalized field metadata. */
    private function jsonChildAcceptsArray(array $field)
    {
        $component = strtolower((string) (isset($field['component']) ? $field['component'] : ''));
        $valueType = strtolower((string) (isset($field['value_type']) ? $field['value_type'] : ''));
        return in_array($component, ['multiselect', 'checkbox', 'selectiontable'], true)
            || in_array($valueType, ['array', 'json', 'list'], true);
    }

    private function formFieldFromRow(array $row)
    {
        $component = $this->formComponent($row['component']);
        $field = [
            'key' => $row['field_key'],
            'label' => $row['field_label'] !== '' ? $row['field_label'] : $row['field_key'],
            'type' => $component,
            // Metadata controls share a baseline width; callers may explicitly opt into a wider field.
            'width' => 350,
            'flowdeskFieldConfig' => [
                'table_name' => $row['table_name'],
                'field_kind' => $row['field_kind'],
                'field_key' => $row['field_key'],
                'section_key' => $row['section_key'],
                'section_title' => $row['section_title'],
                'sort_order' => $row['sort_order'],
                'parent_json_field' => $row['parent_json_field'],
                'json_field' => $row['json_field'],
                'storage_containers' => $this->storageContainers($row),
                'option_config' => $row['option_config'],
                'allow_data_scope' => !empty($row['allow_data_scope']),
                'option_filter_rules' => $this->optionFilterRulesFromLinkageRules($row['linkage_rules']),
                'field_visibility_rules' => $this->visibilityRulesFromLinkageRules($row['linkage_rules']),
                'auto_fill_rules' => $row['auto_fill_rules'],
                'additional_fields' => $row['additional_fields'],
                'option_resolved_static' => !empty($row['option_resolved_static']),
            ],
        ];
        if ((string) $row['component'] === 'readonlyText') {
            $field['readonly'] = true;
        }
        $defaultValue = $this->defaultValueFromAutoFillRules($row['auto_fill_rules']);
        if ($defaultValue !== null) {
            $field['defaultValue'] = $defaultValue;
        }
        if ($row['help'] !== '') {
            $field['note'] = $row['help'];
        }

        $resolvedOptionConfig = $this->resolvedOptionConfigForRow($row);
        $options = !empty($row['option_resolved_static'])
            && isset($row['resolved_option_items'])
            && is_array($row['resolved_option_items'])
            ? OptionItems::normalize($row['resolved_option_items'])
            : $this->fixedOptionItemsForApi($resolvedOptionConfig);
        if (!empty($options)) {
            $field['options'] = [
                'items' => $options,
            ];
        }
        $optionSource = !empty($row['option_resolved_static']) ? [] : $this->optionSourceForApi($resolvedOptionConfig);
        if (!empty($optionSource)) {
            if (!isset($field['options']) || !is_array($field['options'])) {
                $field['options'] = [];
            }
            $field['options']['source'] = $optionSource;
        }

        $validation = $this->validationFromRules($row['validation_rules']);
        if (!empty($validation)) {
            $field['validation'] = $validation;
        }
        return $field;
    }

    private function fieldPickerItemFromCodeField(array $field, $includeOptions)
    {
        $item = [
            'label' => $this->fieldPickerLabel($field['field_label'], $field['field_key']),
            'value' => $field['field_key'],
            'field_key' => $field['field_key'],
            'field_label' => $field['field_label'],
            'table_name' => $field['table_name'],
            'field_kind' => 'code_field',
            'component' => $field['component'],
            'source' => 'code',
            'scope_key' => $this->fieldPickerScopeKey($field['table_name'], 'code_field', $field['field_key'], []),
        ];
        if ($includeOptions) {
            $item['children'] = $this->plainOptionsForApi($field['options']);
        }
        return $item;
    }

    private function fieldPickerItemFromConfigRow(array $row, $includeOptions)
    {
        $item = [
            'label' => $this->fieldPickerLabel($row['field_label'], $row['field_key']),
            'value' => $row['field_key'],
            'field_key' => $row['field_key'],
            'field_label' => $row['field_label'] !== '' ? $row['field_label'] : $row['field_key'],
            'table_name' => $row['table_name'],
            'field_kind' => $row['field_kind'],
            'config_field_kind' => $row['field_kind'],
            'component' => $row['component'],
            'source' => 'config',
            'parent_json_field' => $row['parent_json_field'],
            'json_field' => $row['json_field'],
            'scope_key' => $this->fieldPickerScopeKey(
                $row['table_name'],
                $row['field_kind'],
                $row['field_key'],
                $row['parent_json_field']
            ),
        ];
        if ($includeOptions) {
            $item['children'] = $this->fixedOptionItemsForApi($this->resolvedOptionConfigForRow($row));
        }
        return $item;
    }

    private function canFieldPickerBorrowOptions(array $existing, array $candidate)
    {
        $existingSource = isset($existing['source']) ? (string) $existing['source'] : '';
        $candidateKind = isset($candidate['field_kind']) ? (string) $candidate['field_kind'] : '';
        $candidateTable = isset($candidate['table_name']) ? (string) $candidate['table_name'] : '';
        return $existingSource === 'code' && $candidateKind === 'common' && $candidateTable === '';
    }

    private function fieldPickerScopeKey(
        $tableName,
        $fieldKind,
        $fieldKey,
        array $parentJsonField
    ) {
        return implode('|', [
            (string) $tableName,
            (string) $fieldKind,
            (string) $fieldKey,
            implode(',', $parentJsonField),
        ]);
    }

    private function fieldPickerLabel($label, $key)
    {
        $key = (string) $key;
        $label = (string) $label;
        if ($label === '') {
            $label = $key;
        }
        return $label . '[' . $key . ']';
    }

    private function codeFieldsForTable($tableName)
    {
        return isset($this->codeFieldsByTable[$tableName]) ? $this->codeFieldsByTable[$tableName] : [];
    }
}
