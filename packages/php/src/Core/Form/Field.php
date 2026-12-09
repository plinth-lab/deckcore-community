<?php

namespace Plinth\DeckCore\Core\Form;

use Plinth\DeckCore\Core\Support\OptionItems;

/**
 * 表单字段 fluent schema。
 * 静态方法选择组件类型，实例方法只追加校验、联动、权限和选项元数据，不执行保存。
 */
class Field
{
    private $schema = [];

    public static function supportedTypes()
    {
        return [
            'text',
            'textarea',
            'number',
            'select',
            'multiSelect',
            'radio',
            'checkbox',
            'switch',
            'date',
            'monthDay',
            'dateRange',
            'monthRange',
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
            'fieldOrder',
            'custom',
        ];
    }

    /** 创建自定义 Vue 组件表单字段（需在前端 customFieldRegistry 注册）。 */
    public static function custom($key, $label, $componentKey, array $componentProps = [])
    {
        $field = new self('custom', $key, $label);
        $field->schema['componentKey'] = (string)$componentKey;
        if (!empty($componentProps)) {
            $field->schema['componentProps'] = $componentProps;
        }
        return $field;
    }

    public static function make($type, $key, $label)
    {
        return new self($type, $key, $label);
    }

    /** 从持久化字段配置恢复 Builder，并兼容旧 multiSelect/treeSelect 类型。 */
    public static function fromArray(array $schema)
    {
        if (isset($schema['type']) && in_array($schema['type'], ['multiSelect', 'treeSelect'], true)) {
            $schema['type'] = 'select';
            $schema['multiple'] = true;
        }
        $field = new self(
            isset($schema['type']) ? (string)$schema['type'] : 'text',
            isset($schema['key']) ? (string)$schema['key'] : '',
            isset($schema['label']) ? (string)$schema['label'] : ''
        );
        $field->schema = $schema;
        return $field;
    }

    public static function text($key, $label)
    {
        return self::make('text', $key, $label);
    }

    public static function textarea($key, $label)
    {
        return self::make('textarea', $key, $label);
    }

    public static function number($key, $label)
    {
        return self::make('number', $key, $label);
    }

    public static function select($key, $label)
    {
        return self::make('select', $key, $label);
    }

    public static function multiSelect($key, $label)
    {
        return self::make('select', $key, $label)->multiple();
    }

    public static function radio($key, $label)
    {
        return self::make('radio', $key, $label);
    }

    public static function checkbox($key, $label)
    {
        return self::make('checkbox', $key, $label);
    }

    public static function switchField($key, $label)
    {
        return self::make('switch', $key, $label);
    }

    public static function date($key, $label)
    {
        return self::make('date', $key, $label);
    }

    /** 创建只选择月、日的生日字段，值为 `MM-DD`。 */
    public static function monthDay($key, $label)
    {
        return self::make('monthDay', $key, $label);
    }

    public static function dateRange($key, $label)
    {
        return self::make('dateRange', $key, $label);
    }

    /** 创建只选择自然月份范围的表单字段，值为 `[YYYY-MM, YYYY-MM]`。 */
    public static function monthRange($key, $label)
    {
        return self::make('monthRange', $key, $label);
    }

    public static function time($key, $label)
    {
        return self::make('time', $key, $label);
    }

    public static function dateTime($key, $label)
    {
        return self::make('dateTime', $key, $label);
    }

    public static function dateTimeRange($key, $label)
    {
        return self::make('dateTimeRange', $key, $label);
    }

    public static function upload($key, $label)
    {
        return self::make('upload', $key, $label);
    }

    public static function imageUpload($key, $label)
    {
        return self::make('imageUpload', $key, $label);
    }

    public static function richText($key, $label)
    {
        return self::make('richText', $key, $label);
    }

    public static function staticText($key, $label)
    {
        return self::make('staticText', $key, $label)->submit(false);
    }

    public static function hidden($key, $label)
    {
        return self::make('hidden', $key, $label);
    }

    public static function password($key, $label)
    {
        return self::make('password', $key, $label);
    }

    public static function jsonEditor($key, $label)
    {
        return self::make('jsonEditor', $key, $label);
    }

    public static function repeatableGroup($key, $label)
    {
        return self::make('repeatableGroup', $key, $label);
    }

    public static function fieldGroup($key, $label)
    {
        return self::make('fieldGroup', $key, $label);
    }

    public static function fieldMatrix($key, $label)
    {
        return self::make('fieldMatrix', $key, $label);
    }

    public static function structuredRows($key, $label)
    {
        return self::make('structuredRows', $key, $label);
    }

    /** 创建从远程选项加载行、提交所选 value 数组的表单选择表格。 */
    public static function selectionTable($key, $label)
    {
        return self::make('selectionTable', $key, $label);
    }

    public static function fieldOrder($key, $label)
    {
        return self::make('fieldOrder', $key, $label);
    }

    public function __construct($type, $key, $label)
    {
        if (!in_array($type, self::supportedTypes(), true)) {
            throw new \InvalidArgumentException('Unsupported DeckCore form field type: ' . $type);
        }

        $this->schema = [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'width' => 350,
        ];
    }

    public function required($required = true, $message = '')
    {
        if (is_string($required)) {
            $message = $required;
            $required = true;
        }
        $this->schema['validation']['required'] = (bool)$required;
        if ((string)$message !== '') {
            $this->schema['validation']['requiredMessage'] = (string)$message;
        }
        return $this;
    }

    /** 声明条件必填；字段隐藏时前端和服务端都不应执行必填校验。 */
    public function requiredWhen(array $conditions, $message = '必填', $logic = 'and')
    {
        $args = func_get_args();
        if ($this->isRequiredRuleTuple($conditions) && (count($args) === 1 || !is_array($message))) {
            $rule = $conditions;
            if (count($args) > 1 && !is_array($message) && (string)$message !== '') {
                $rule[2] = $message;
            }
            if (count($args) > 2) {
                $rule[3] = $logic;
            }
            $this->schema['validation']['requiredWhen'] = $this->buildRequiredRuleFromTuple($rule);
            $this->schema['validation']['requiredRules'] = [
                $this->schema['validation']['requiredWhen'],
            ];
            return $this;
        }
        if ($this->isRequiredRuleTuple($conditions) && count($args) > 1 && is_array($message)) {
            $this->schema['validation']['requiredRules'] = array_map([$this, 'buildRequiredRuleFromTuple'], $args);
            return $this;
        }

        $this->schema['validation']['requiredWhen'] = [
            'when' => $this->buildRuleGroup($conditions, $logic),
            'message' => $message,
        ];
        $this->schema['validation']['requiredRules'] = [
            $this->schema['validation']['requiredWhen'],
        ];
        return $this;
    }

    public function maxLength($maxLength)
    {
        $this->schema['validation']['maxLength'] = (int)$maxLength;
        return $this;
    }

    public function defaultValue($value)
    {
        $this->schema['defaultValue'] = $value;
        return $this;
    }

    /** 声明数字输入的最小步长；未声明时保留组件默认步长。 */
    public function step($step)
    {
        if (!is_numeric($step) || (float)$step <= 0) {
            throw new \InvalidArgumentException('Field step must be a positive number.');
        }
        $this->schema['step'] = $step;
        return $this;
    }

    public function noEmpty($noEmpty = true)
    {
        $this->schema['noEmpty'] = (bool)$noEmpty;
        return $this;
    }

    public function virtualThreshold($threshold)
    {
        $this->schema['virtualThreshold'] = (int)$threshold;
        return $this;
    }

    public function multiple($multiple = true)
    {
        $this->schema['multiple'] = (bool)$multiple;
        return $this;
    }

    public function optionPanelMaxWidth($width)
    {
        $this->schema['optionPanel'] = [
            'maxWidth' => max(120, (int)$width),
        ];
        return $this;
    }

    public function optionPinning($enabled = true, $limit = 10)
    {
        $this->schema['optionPinning'] = [
            'enabled' => (bool)$enabled,
            'limit' => max(1, (int)$limit),
        ];
        return $this;
    }

    /**
     * 声明表单选择器下拉选项的前端排序策略（默认不重排，保持数据源顺序）。
     *
     * 最小用法：`$section->select('mother_id', '母游戏')->optionSort('value_desc')`。
     *
     * @param string $mode 支持 `none`、`value_asc`、`value_desc`、`label_asc`、`label_desc`。
     * @return self
     */
    public function optionSort($mode = 'value_desc')
    {
        $allowed = ['none', 'value_asc', 'value_desc', 'label_asc', 'label_desc'];
        $normalized = strtolower(trim((string)$mode));
        $this->schema['optionSort'] = in_array($normalized, $allowed, true) ? $normalized : 'none';
        return $this;
    }

    public function placeholder($placeholder)
    {
        $this->schema['placeholder'] = $placeholder;
        return $this;
    }

    public function help($help)
    {
        $this->schema['help'] = $help;
        return $this;
    }

    public function note($note)
    {
        $this->schema['note'] = $note;
        return $this;
    }

    public function operationNote($operation, $note)
    {
        $operation = (string)$operation;
        if ($operation === '') {
            return $this;
        }
        if (!isset($this->schema['operationNotes']) || !is_array($this->schema['operationNotes'])) {
            $this->schema['operationNotes'] = [];
        }
        $this->schema['operationNotes'][$operation] = (string)$note;
        return $this;
    }

    public function operationFormLink($operation, $formId, $title, $rowKeyField = '', array $fields = [], $tabId = '', $linkText = '')
    {
        $operation = (string)$operation;
        $formId = (string)$formId;
        $title = (string)$title;
        if ($operation === '' || $formId === '' || $title === '') {
            return $this;
        }

        $params = [
            'form' => $formId,
            'title' => $title,
        ];
        if ((string)$tabId !== '') {
            $params = ['tab' => (string)$tabId] + $params;
        }
        if ((string)$rowKeyField !== '') {
            $params['rowKeyField'] = (string)$rowKeyField;
        }
        if (!empty($fields)) {
            $params['fields'] = implode(',', array_values(array_filter(array_map('strval', $fields), 'strlen')));
        }

        $query = [];
        foreach ($params as $key => $value) {
            if ($key === 'fields') {
                $query[] = rawurlencode($key) . '=' . implode(',', array_map('rawurlencode', explode(',', $value)));
                continue;
            }
            $query[] = rawurlencode($key) . '=' . rawurlencode($value);
        }
        $text = (string)$linkText !== '' ? (string)$linkText : '打开' . $title . '表单';
        return $this->operationNote($operation, $title . '维护入口：[[flowdesk://form?' . implode('&', $query) . '|' . $text . ']]');
    }

    public function editFormLink($formId, $title, $rowKeyField = '', array $fields = [], $tabId = '', $linkText = '')
    {
        return $this->operationFormLink('edit', $formId, $title, $rowKeyField, $fields, $tabId, $linkText);
    }

    public function width($width)
    {
        $this->schema['width'] = (int)$width;
        return $this;
    }

    public function height($height)
    {
        $this->schema['height'] = max(80, (int)$height);
        return $this;
    }

    /**
     * 允许多选标签换行并随内容增高；未启用字段继续保持单行折叠。
     *
     * @param bool $enabled 是否启用自动增高。
     * @return $this
     */
    public function autoHeight($enabled = true)
    {
        $this->schema['autoHeight'] = (bool)$enabled;
        return $this;
    }

    /** 声明字段可见性联动，conditions 使用统一字段条件结构。 */
    public function visibleWhen(array $conditions, $logic = 'and')
    {
        $this->schema['visibleWhen'] = $this->buildRuleGroup($conditions, $logic);
        return $this;
    }

    public function visibleWhenAll(array $conditions)
    {
        return $this->visibleWhen($conditions, 'and');
    }

    public function visibleWhenAny(array $conditions)
    {
        return $this->visibleWhen($conditions, 'or');
    }

    public function clearWhenHidden($clear = true)
    {
        $this->schema['clearWhenHidden'] = (bool)$clear;
        return $this;
    }

    public function detailVisible($visible = true)
    {
        $this->schema['detailVisible'] = (bool)$visible;
        return $this;
    }

    public function unit($unit)
    {
        $this->schema['unit'] = $unit;
        return $this;
    }

    public function readonly($readonly = true)
    {
        $this->schema['readonly'] = (bool)$readonly;
        return $this;
    }

    /** 声明字段是否进入表单提交载荷；结果展示等内存态字段应显式关闭。 */
    public function submit($enabled = true)
    {
        $this->schema['submit'] = (bool)$enabled;
        return $this;
    }

    /** 声明当前字段提供纯前端复制按钮，不改变字段值或提交语义。 */
    public function copyable($enabled = true)
    {
        $this->schema['copyable'] = (bool)$enabled;
        return $this;
    }

    public function readonlyInput($enabled = true)
    {
        $this->schema['readonlyInput'] = (bool)$enabled;
        return $this;
    }

    public function disabled($disabled = true)
    {
        $this->schema['disabled'] = (bool)$disabled;
        return $this;
    }

    public function operationDisabled($operation, $disabled = true)
    {
        $operation = (string)$operation;
        if ($operation === '') {
            return $this;
        }
        if (!isset($this->schema['operationDisabled']) || !is_array($this->schema['operationDisabled'])) {
            $this->schema['operationDisabled'] = [];
        }
        $this->schema['operationDisabled'][$operation] = (bool)$disabled;
        return $this;
    }

    public function disabledOnEdit($disabled = true)
    {
        return $this->operationDisabled('edit', $disabled);
    }

    /**
     * 声明编辑态显示模式；默认仍是编辑组件，传 `label` 时显示映射文案。
     */
    public function edit($mode = 'component')
    {
        if (!in_array((string)$mode, ['component', 'label'], true)) {
            throw new \InvalidArgumentException('DeckCore form edit mode must be component or label.');
        }
        $this->schema['editMode'] = (string)$mode;
        return $this;
    }

    public function operationVisible($operation, $visible = true)
    {
        $operation = (string)$operation;
        if ($operation === '') {
            return $this;
        }
        if (!isset($this->schema['operationVisible']) || !is_array($this->schema['operationVisible'])) {
            $this->schema['operationVisible'] = [];
        }
        $this->schema['operationVisible'][$operation] = (bool)$visible;
        return $this;
    }

    public function visibleOnEdit($visible = true)
    {
        return $this->operationVisible('edit', $visible);
    }

    /** 分别声明字段查看和编辑权限；编辑权限为空时沿用查看权限。 */
    public function permission($viewPermission, $editPermission = '')
    {
        $this->schema['permissions'] = [
            'view' => $viewPermission,
            'edit' => $editPermission,
        ];
        return $this;
    }

    /**
     * 控制当前字段是否合并字段配置。
     *
     * 最小用法：`$section->text('app_id', 'app_id')->fieldConfig(false)`。
     * 默认允许合并；传 false 表示该字段由业务组件完全接管。
     */
    public function fieldConfig($enabled = true)
    {
        $this->schema['fieldConfig'] = (bool)$enabled;
        return $this;
    }

    /**
     * 跟随来源字段从表单声明的受控接口预览当前字段；保存端仍须重新验证。
     * 用法：`$section->text('app_secret', '密钥')->serverAutoFill('mother_id')`。
     * @param string $sourceField 发生变化时触发派生的表单字段。
     * @return $this
     */
    public function serverAutoFill($sourceField)
    {
        $sourceField = trim((string)$sourceField);
        if ($sourceField === '') {
            throw new \InvalidArgumentException('DeckCore server autofill source must not be empty.');
        }
        if (!isset($this->schema['flowdeskFieldConfig']['auto_fill_rules'])) {
            $this->schema['flowdeskFieldConfig']['auto_fill_rules'] = [];
        }
        $this->schema['flowdeskFieldConfig']['auto_fill_rules'][] = [
            'source_type' => 'server', 'source_field' => $sourceField,
        ];
        return $this;
    }

    public function options(array $options)
    {
        $this->schema['options']['items'] = OptionItems::normalize($options);
        return $this;
    }

    public function lockOptions($locked = true)
    {
        if (!isset($this->schema['options'])) {
            $this->schema['options'] = [];
        }
        $this->schema['options']['locked'] = (bool)$locked;
        return $this;
    }

    public function optionFilterRules(array $rules)
    {
        if (!isset($this->schema['flowdeskFieldConfig'])) {
            $this->schema['flowdeskFieldConfig'] = [];
        }
        $this->schema['flowdeskFieldConfig']['option_filter_rules'] = array_values($rules);
        return $this;
    }

    public function optionFilterRule(array $rule)
    {
        if (!isset($this->schema['flowdeskFieldConfig'])) {
            $this->schema['flowdeskFieldConfig'] = [];
        }
        if (!isset($this->schema['flowdeskFieldConfig']['option_filter_rules']) || !is_array($this->schema['flowdeskFieldConfig']['option_filter_rules'])) {
            $this->schema['flowdeskFieldConfig']['option_filter_rules'] = [];
        }
        $this->schema['flowdeskFieldConfig']['option_filter_rules'][] = $rule;
        return $this;
    }

    public function optionFilterWhenAll(array $conditions, $optionValues, $optionGroups = [])
    {
        return $this->optionFilterWhen($conditions, $optionValues, $optionGroups, 'and');
    }

    public function optionFilterWhenAny(array $conditions, $optionValues, $optionGroups = [])
    {
        return $this->optionFilterWhen($conditions, $optionValues, $optionGroups, 'or');
    }

    public function optionFilterWhen(array $conditions, $optionValues, $optionGroups = [], $logic = 'and')
    {
        $rule = [
            'logic' => $logic === 'or' ? 'or' : 'and',
            'conditions' => array_values($conditions),
            'option_values' => $this->ruleListText($optionValues),
        ];
        $groupText = $this->ruleListText($optionGroups);
        if ($groupText !== '') {
            $rule['option_groups'] = $groupText;
        }
        return $this->optionFilterRule($rule);
    }

    public function optionsApi($api)
    {
        $this->schema['options']['api'] = $api;
        $this->schema['optionsApi'] = $api;
        return $this;
    }

    public function optionsDict($dictKey)
    {
        if (!isset($this->schema['options'])) {
            $this->schema['options'] = [];
        }
        $this->schema['options']['dict'] = $dictKey;
        return $this;
    }

    /** 声明选项依赖字段；配合 remoteOnDependencyChange() 重新加载远程选项。 */
    public function dependsOn($fieldKey)
    {
        if (!isset($this->schema['options'])) {
            $this->schema['options'] = [];
        }
        if (!isset($this->schema['options']['dependsOn'])) {
            $this->schema['options']['dependsOn'] = [];
        }
        $this->schema['options']['dependsOn'][] = $fieldKey;
        return $this;
    }

    public function reloadOptionsWhen($fieldKey)
    {
        return $this->dependsOn($fieldKey)->remoteOnDependencyChange();
    }

    public function remoteOnDependencyChange($enabled = true)
    {
        if (!isset($this->schema['options'])) {
            $this->schema['options'] = [];
        }
        $this->schema['options']['remoteOnDependencyChange'] = (bool)$enabled;
        return $this;
    }

    public function treeDefaultExpandedKeys(array $keys)
    {
        if (!isset($this->schema['tree']) || !is_array($this->schema['tree'])) {
            $this->schema['tree'] = [];
        }
        $this->schema['tree']['defaultExpandedKeys'] = array_values($keys);
        return $this;
    }

    public function treeDefaultExpandAll($enabled = true)
    {
        if (!isset($this->schema['tree']) || !is_array($this->schema['tree'])) {
            $this->schema['tree'] = [];
        }
        $this->schema['tree']['defaultExpandAll'] = (bool)$enabled;
        return $this;
    }

    public function orderApi($api)
    {
        $this->schema['orderApi'] = (string)$api;
        return $this;
    }

    public function uploadApi($api)
    {
        $this->schema['uploadApi'] = (string)$api;
        return $this;
    }

    /**
     * 声明新上传文件解析所依赖的表单字段；依赖变化时重新解析，历史文件不会自动重算。
     *
     * @param string ...$fieldKeys 影响上传解析结果的字段标识。
     * @return $this
     */
    public function uploadDependsOn(...$fieldKeys)
    {
        $this->schema['uploadDependsOn'] = array_values(array_unique(array_filter(array_map('strval', $fieldKeys), 'strlen')));
        return $this;
    }

    /**
     * 限定上传预览请求的 values 字段；未调用时保留完整表单兼容旧接口。
     * 文件仍通过独立的 file 参数发送，例如 uploadRequestFields('os', 'package')。
     *
     * @param string ...$fieldKeys 解析接口需要的表单字段标识，空列表表示不发送表单值。
     * @return $this
     */
    public function uploadRequestFields(...$fieldKeys)
    {
        $this->schema['uploadRequestFields'] = array_values(array_unique(array_filter(array_map('strval', $fieldKeys), 'strlen')));
        return $this;
    }

    public function valueJsonPath($jsonPath)
    {
        $this->schema['valueJsonPath'] = $jsonPath;
        return $this;
    }

    public function definitionJsonPath($jsonPath)
    {
        $this->schema['definitionJsonPath'] = $jsonPath;
        return $this;
    }

    public function allowAddColumns($allow)
    {
        $this->schema['allowAddColumns'] = (bool)$allow;
        return $this;
    }

    public function rows($fields, array $options = [])
    {
        if (is_callable($fields)) {
            $builder = new StructuredRowsBuilder();
            call_user_func($fields, $builder);
            $fields = $builder->toArray();
        }
        if (!is_array($fields)) {
            $fields = [];
        }
        $fields = $this->normalizeStructuredFields($fields);
        $existing = isset($this->schema['structuredRows']) && is_array($this->schema['structuredRows'])
            ? $this->schema['structuredRows']
            : [];
        $this->schema['structuredRows'] = array_merge([
            'format' => 'csv',
            'storage' => 'jsonRecord',
            'fields' => array_values($fields),
        ], $existing, $options);
        $this->schema['structuredRows']['fields'] = array_values($fields);
        return $this;
    }

    /**
     * 设置结构化表格无内容时的默认占位行数（前端默认 3 行）。
     *
     * @param int $count 非负整数，0 表示无内容时不自动补占位行。
     * @return $this
     */
    public function emptyRows($count)
    {
        $normalized = max(0, (int)$count);
        if (!isset($this->schema['structuredRows']) || !is_array($this->schema['structuredRows'])) {
            $this->schema['structuredRows'] = [
                'format' => 'csv',
                'storage' => 'jsonRecord',
                'fields' => [],
            ];
        }
        $this->schema['structuredRows']['emptyRows'] = $normalized;
        return $this;
    }

    /**
     * 声明选择表格列；行由 options/optionsApi 提供，展示值读取 option.additional_values。
     *
     * @param callable|array $columns 接收 SelectionTableBuilder 的回调，或列 Schema 数组。
     * @param array $options 可选 rowKey、valueField、maxHeight 配置。
     * @return $this
     */
    public function columns($columns, array $options = [])
    {
        if (is_callable($columns)) {
            $builder = new SelectionTableBuilder();
            call_user_func($columns, $builder);
            $columns = $builder->toArray();
        }
        if (!is_array($columns)) {
            $columns = [];
        }
        $this->schema['selectionTable'] = array_merge([
            'columns' => array_values($columns),
            'rowKey' => 'value',
            'valueField' => 'value',
            'maxHeight' => 320,
        ], $options);
        $this->schema['selectionTable']['columns'] = array_values($columns);
        return $this;
    }

    /** Preserve the supplied structured rows and disable add, remove, CSV and reorder controls. */
    public function fixedRows($fixed = true)
    {
        if (!isset($this->schema['structuredRows']) || !is_array($this->schema['structuredRows'])) {
            $this->schema['structuredRows'] = [];
        }
        $this->schema['structuredRows']['fixedRows'] = (bool)$fixed;
        return $this;
    }

    public function toArray()
    {
        return $this->schema;
    }

    private function buildRuleGroup(array $conditions, $logic)
    {
        return [
            'logic' => $logic === 'or' ? 'or' : 'and',
            'conditions' => array_values($conditions),
        ];
    }

    private function ruleListText($value)
    {
        if (is_array($value)) {
            return implode("\n", array_values(array_filter(array_map('strval', $value), 'strlen')));
        }
        return (string)$value;
    }

    private function normalizeStructuredFields(array $fields)
    {
        $normalized = [];
        foreach ($fields as $field) {
            if (is_array($field) && isset($field['options']) && is_array($field['options'])) {
                $field['options'] = OptionItems::normalize($field['options']);
            }
            $normalized[] = $field;
        }
        return $normalized;
    }

    private function isRequiredRuleTuple(array $rule)
    {
        return isset($rule[0]) && array_key_exists(1, $rule);
    }

    private function buildRequiredRuleFromTuple(array $rule)
    {
        return [
            'when' => $this->buildRuleGroup([[
                'field' => $rule[0],
                'operator' => isset($rule[3]) ? $rule[3] : '=',
                'value' => $rule[1],
            ]], 'and'),
            'message' => isset($rule[2]) ? $rule[2] : '必填',
        ];
    }
}
