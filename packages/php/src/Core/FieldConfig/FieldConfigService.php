<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigRuntime;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置控制器门面。
 *
 * 它只协调字段配置数据源和代码字段引用，具体运行时、选项和元数据能力由
 * `FieldConfigSupport` 或字段配置 Model 提供。
 */
class FieldConfigService
{
    /**
     * 字段配置业务数据源，一般是字段配置 Model。
     *
     * @var mixed
     */
    private $columnsModel;

    /**
     * 代码里声明的表单字段，供联动 driver 选择。
     *
     * @var array
     */
    private $codeFieldsByTable = [];

    /**
     * 初始化字段配置门面。
     *
     * @param mixed $columnsModel 字段配置 Model 或兼容数据源。
     */
    public function __construct($columnsModel = null)
    {
        $this->columnsModel = $columnsModel;
    }

    /**
     * 返回带代码字段引用的新 service 实例。
     *
     * @param array $codeFieldsByTable table => code fields。
     * @return self
     */
    public function withCodeFields(array $codeFieldsByTable)
    {
        $clone = clone $this;
        $clone->codeFieldsByTable = $codeFieldsByTable;
        return $clone;
    }

    /**
     * 返回可选择的表 JSON 字段。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function jsonFields(array $params = [])
    {
        if (!$this->columnsModel) {
            return ['items' => []];
        }

        return $this->columnsModel->jsonFields($params);
    }

    /**
     * 返回已声明字段列表。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function fields(array $params = [])
    {
        // 字段配置范围已经使用 scope_key；table_name 只保留给旧调用方读取，
        // 不能再作为新接口的默认上下文名称向下传递。
        $scopeKey = DataValue::value($params, 'scope_key', DataValue::value($params, 'table_name', ''));
        $includeOptions = (int)DataValue::value($params, 'include_options', 0) === 1;
        $onlyDataScope = DataValue::boolInt(DataValue::value($params, 'allow_data_scope', 0)) === 1
            || DataValue::boolInt(DataValue::value($params, 'data_scope', 0)) === 1;

        if ($onlyDataScope && $this->columnsModel && method_exists($this->columnsModel, 'fieldConfigs')) {
            return [
                'items' => $this->columnsModel->fieldConfigs()->dataScopeFieldItems($scopeKey, $includeOptions),
            ];
        }

        return [
            'items' => $this->runtime($scopeKey)->fieldPickerItems($scopeKey, $includeOptions),
        ];
    }

    /**
     * 返回字段配置选项。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function options(array $params = [])
    {
        if (!$this->columnsModel) {
            return ['items' => []];
        }

        return $this->columnsModel->options($params);
    }

    /**
     * 返回查表选项元数据。
     *
     * @param array $params 查询参数。
     * @return array
     */
    public function optionMeta(array $params = [])
    {
        if (!$this->columnsModel) {
            return ['items' => []];
        }

        return $this->columnsModel->optionMeta($params);
    }

    /**
     * 构建指定表的字段配置运行时。
     *
     * @param string $tableName 业务表名。
     * @return FieldConfigRuntime
     */
    public function runtime($tableName, array $context = [])
    {
        if (!$this->columnsModel) {
            return FieldConfigRuntime::fromRows([], $this->codeFieldsByTable);
        }

        if (method_exists($this->columnsModel, 'fieldConfigs')) {
            return $this->columnsModel->fieldConfigs()->withCodeFields($this->codeFieldsByTable)->runtime($tableName, $context);
        }

        $pageRows = $this->columnsModel->rows(['pageSize' => 500]);

        $rows = isset($pageRows['rows']) && is_array($pageRows['rows']) ? $pageRows['rows'] : [];
        usort($rows, function ($left, $right) {
            $leftSort = (int)DataValue::value($left, 'sort_order', 0);
            $rightSort = (int)DataValue::value($right, 'sort_order', 0);
            if ($leftSort !== $rightSort) {
                return $leftSort - $rightSort;
            }
            return (int)DataValue::value($left, 'id', 0) - (int)DataValue::value($right, 'id', 0);
        });

        $adapter = HostRuntime::config('flowdesk.fieldConfig.linkageRuleAdapter');
        if (!is_callable($adapter)) {
            $adapter = DeckCore::get()->config()->get('fieldConfig.linkageRuleAdapter');
        }
        if (!is_callable($adapter)) {
            $adapter = null;
        }
        return FieldConfigRuntime::fromRows($rows, $this->codeFieldsByTable, $adapter);
    }
}
