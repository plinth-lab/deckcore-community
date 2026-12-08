<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置数据工厂。
 *
 * 字段配置是独立的数据能力：调用方只提供字段标识、业务表上下文和
 * 联动/权限参数，工厂负责解析配置、取得选项、生成显示文案和行详情。
 * 字段来源和映射由字段配置声明，业务不需要在 Model 中为具体业务字段分别增加方法。
 */
class FieldConfigDataFactory
{
    /** @var FieldConfigSupportInterface */
    private $support;

    /** @var string 默认字段配置作用域，可由 options 的 scope_key 覆盖。 */
    private $scopeKey;

    /** @var array 默认功能范围，用于 common 字段配置选择。 */
    private $context = [];

    /**
     * @param FieldConfigSupportInterface $support 当前数据库和字段配置上下文。
     * @param string $scopeKey 默认字段配置作用域。
     */
    public function __construct(FieldConfigSupportInterface $support, $scopeKey = '', array $context = [])
    {
        $this->support = $support;
        $this->scopeKey = trim((string)$scopeKey);
        $this->context = $context;
    }

    /**
     * 返回绑定固定功能范围的新工厂。
     *
     * @param array $context feature_key/module/scope_key。
     * @return self
     */
    public function withContext(array $context = [])
    {
        $clone = clone $this;
        $clone->context = $context;
        return $clone;
    }

    /**
     * Resolve fixed configured options for a resource-bound field.
     *
     * This uses the resource table runtime without feature or module context;
     * dynamic table and AUC sources are not resolved by this operation.
     * @param string $fieldKey Field identifier.
     * @param array $data Current values used by linkage rules.
     * @return array Value-to-label map; empty when the field has no fixed options.
     * @throws \LogicException When no resource table was bound to the factory.
     */
    public function fixedOptionMap($fieldKey, array $data = [])
    {
        if ($this->scopeKey === '') {
            throw new \LogicException('A resource table is required for fixed option mapping.');
        }
        return $this->support->runtime($this->scopeKey)->optionMapForField(
            $this->scopeKey,
            (string)$fieldKey,
            $data
        );
    }

    /**
     * 返回字段选项。
     *
     * params 支持 scope_key、permission、feature_key、module，以及字段配置来源声明的联动筛选参数。
     *
     * @param string $fieldKey 字段配置中的 field_key。
     * @param array $params 查询、联动和权限参数。
     * @param string|null $permission 显式权限账号；空值使用当前登录主体。
     * @return array items 以及分页来源可能附带的 hasMore/nextCursor。
     */
    public function options($fieldKey, $params = [], $permission = null)
    {
        if (is_object($params) || is_callable($params)) {
            $params = ['query' => $params];
        } elseif (!is_array($params)) {
            throw new \InvalidArgumentException('Field data query must be an array, query object, or closure.');
        }

        $params = $this->context($fieldKey, $params, $permission);
        return $this->support->options($params);
    }

    /**
     * 返回单个字段配置详情。
     *
     * @param string $fieldKey 字段标识。
     * @param array $params 支持 scope_key、feature_key、module。
     * @return array 空数组表示未找到。
     */
    public function field($fieldKey, array $params = [])
    {
        $scopeKey = $this->scopeKey($params);
        $context = $this->contextValues($params);
        $row = $this->support->findFieldForOptions($scopeKey, (string)$fieldKey, $context);
        return is_array($row) ? $row : [];
    }

    /**
     * 返回指定业务表的字段配置详情列表。
     *
     * @param array $params 支持 scope_key、feature_key、module。
     * @return array items 字段配置行。
     */
    public function fields(array $params = [])
    {
        $scopeKey = $this->scopeKey($params);
        $context = $this->contextValues($params);
        $rows = $this->support->runtimeRows($scopeKey, $context);
        return ['items' => array_values($rows)];
    }

    /**
     * 返回当前可见字段中指定业务场景的必填配置。
     * 例如 `$model->fieldData()->requiredFields($data, 'sdk')` 用于打包接口；
     * 不读取登录身份，调用方负责认证与数据范围。
     * @param array $data 已展开 JSON 并映射联动字段的数据。
     * @param string $scene 字段配置中的自定义校验场景。
     * @return array 必填字段描述列表；隐藏字段不返回。
     */
    public function requiredFields(array $data, $scene)
    {
        return $this->support->runtime($this->scopeKey, $this->context)
            ->requiredFieldsForScene($this->scopeKey, $data, $scene);
    }

    /**
     * 返回一个值的显示文案。
     *
     * @param string $fieldKey 字段标识。
     * @param mixed $value 原始值。
     * @param array $params 选项上下文。
     * @param string $default 未命中时返回值。
     * @return string
     */
    public function label($fieldKey, $value, array $params = [], $default = '')
    {
        $params = $this->context($fieldKey, $params, null);
        return $this->support->optionLabel(
            $params['scope_key'],
            (string)$fieldKey,
            $value,
            (string)$default,
            $this->contextValues($params)
        );
    }

    /**
     * 返回多个值的 value => label 映射。
     *
     * @param string $fieldKey 字段标识。
     * @param array $values 原始值列表。
     * @param array $params 选项上下文。
     * @return array
     */
    public function labels($fieldKey, array $values, array $params = [])
    {
        $params = $this->context($fieldKey, $params, null);
        $map = $this->support->optionLabelMap(
            $params['scope_key'],
            (string)$fieldKey,
            $this->contextValues($params)
        );
        $result = [];
        foreach ($values as $value) {
            $key = (string)$value;
            $result[$key] = isset($map[$key]) ? $map[$key] : $key;
        }
        return $result;
    }

    /**
     * 将配置字段的显示文案注入一行数据。
     *
     * 每个有选项配置的字段增加 `${fieldKey}Label`，同时保留统一的
     * `__field_labels` 映射，调用方不需要预先知道字段来源实现。
     *
     * @param array $row 原始行。
     * @param array $params 支持 scope_key、feature_key、module。
     * @return array
     */
    public function row(array $row, array $params = [])
    {
        $params['scope_key'] = $this->scopeKey($params);
        $labels = [];
        foreach ($this->fields($params)['items'] as $field) {
            $fieldKey = DataValue::string($field, 'field_code', DataValue::string($field, 'field_key'));
            if ($fieldKey === '' || !array_key_exists($fieldKey, $row)) {
                continue;
            }
            $label = $this->label($fieldKey, $row[$fieldKey], $params, (string)$row[$fieldKey]);
            if ($label === '' || $label === (string)$row[$fieldKey]) {
                continue;
            }
            $labels[$fieldKey] = $label;
            $labelKey = preg_replace('/[^A-Za-z0-9_]/', '_', $fieldKey) . 'Label';
            if ($labelKey !== 'Label') {
                $row[$labelKey] = $label;
            }
        }
        $row['__field_labels'] = $labels;
        return $row;
    }

    /**
     * 返回详情所需的字段结构和已映射行。
     *
     * @param array $row 原始行。
     * @param array $params 详情上下文。
     * @return array row、fields。
     */
    public function detail(array $row, array $params = [])
    {
        $params['scope_key'] = $this->scopeKey($params);
        return [
            'row' => $this->row($row, $params),
            'fields' => $this->fields($params)['items'],
        ];
    }

    private function context($fieldKey, array $params, $permission)
    {
        $params['field_code'] = (string)$fieldKey;
        $params['scope_key'] = $this->scopeKey($params);
        if ($permission !== null) {
            $params['permission'] = $permission;
        }
        return $params;
    }

    private function scopeKey(array $params)
    {
        return isset($params['scope_key']) && trim((string)$params['scope_key']) !== ''
            ? trim((string)$params['scope_key'])
            : (isset($params['table_name']) && trim((string)$params['table_name']) !== ''
                ? trim((string)$params['table_name'])
                : (isset($this->context['scope_key']) && trim((string)$this->context['scope_key']) !== ''
                    ? trim((string)$this->context['scope_key'])
                    : (isset($this->context['table_name']) && trim((string)$this->context['table_name']) !== ''
                        ? trim((string)$this->context['table_name'])
                        : $this->scopeKey)));
    }

    private function contextValues(array $params)
    {
        $context = $this->context;
        foreach ($params as $key => $value) {
            if (in_array($key, ['field_code', 'scope_key', 'field_key', 'table_name', '__fd_context', 'permission'], true)) {
                continue;
            }
            if (is_scalar($value) || is_array($value)) {
                $context[$key] = $value;
            }
        }
        return $context;
    }
}
