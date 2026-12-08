<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;

/**
 * 编排报表字段选项的通用运行时。
 *
 * 报表业务只提供筛选声明、字段配置适配器和必要的本地选项回调；字段
 * 白名单、依赖参数、数据范围 fail-closed 以及树形选项 label 展开由此处统一处理。
 */
class ReportFieldOptionsRuntime
{
    private $config;
    private $configureFilters;
    private $sourceAliases;
    private $localOptions;
    private $scopeKey;
    private $support;
    private $context;
    private $scopeConditions;

    /**
     * @param ReportConfigBuilder $config 已解析的报表配置。
     * @param callable $configureFilters 报表筛选声明回调。
     * @param array $options 业务适配项和字段配置依赖。
     */
    public function __construct($config, callable $configureFilters, array $options)
    {
        if (!$config instanceof ReportConfigBuilder) {
            throw new \InvalidArgumentException('DeckCore report field options runtime requires ReportConfigBuilder.');
        }
        $this->config = $config;
        $this->configureFilters = $configureFilters;
        $this->sourceAliases = isset($options['sourceAliases']) && is_array($options['sourceAliases'])
            ? $options['sourceAliases'] : [];
        $this->localOptions = isset($options['localOptions']) && is_callable($options['localOptions'])
            ? $options['localOptions'] : function () { return null; };
        $this->scopeKey = isset($options['scopeKey']) ? (string)$options['scopeKey'] : '';
        $this->support = isset($options['support']) ? $options['support'] : null;
        $this->context = isset($options['context']) && is_array($options['context'])
            ? $options['context'] : [];
        $this->scopeConditions = isset($options['scopeConditions']) && is_callable($options['scopeConditions'])
            ? $options['scopeConditions'] : function () {
                return [['field' => '', 'operator' => 'denyAll', 'value' => []]];
            };
    }

    /**
     * Resolve one request using only server-owned field and dependency declarations.
     *
     * @param array $params Raw request parameters. Client table/scope keys are ignored.
     * @return array|mixed
     */
    public function resolve(array $params)
    {
        $this->requireSupport();
        $fieldCode = isset($params['field_code'])
            ? trim((string)$params['field_code'])
            : (isset($params['field_key']) ? trim((string)$params['field_key']) : '');
        $localResult = $fieldCode === '' ? null : call_user_func($this->localOptions, $fieldCode);
        if (is_array($localResult)) {
            return $localResult;
        }

        $declaredFieldCode = isset($this->sourceAliases[$fieldCode])
            ? (string)$this->sourceAliases[$fieldCode]
            : $fieldCode;
        $filters = $this->filterDefinitions();
        if ($fieldCode === ''
            || (!isset($filters[$declaredFieldCode]) && !isset($this->columnKeys()[$declaredFieldCode]))) {
            throw new DeckCoreApiException(
                'FIELD_OPTION_FORBIDDEN',
                '当前报表未声明该选项字段',
                403,
                ['field' => $fieldCode],
                false
            );
        }

        $params['scope_key'] = $this->scopeKey;
        $params['field_code'] = $fieldCode;
        unset($params['table_name'], $params['field_key']);
        $field = $this->support->findFieldForOptions($params['scope_key'], $fieldCode, $this->context);
        $params['__fd_context'] = $this->context;
        $conditions = [];
        if (!empty($field['allow_data_scope'])) {
            $conditions = call_user_func($this->scopeConditions, $params);
            if (!is_array($conditions)) {
                $conditions = [['field' => '', 'operator' => 'denyAll', 'value' => []]];
            }
        }

        return $this->support->options($params, $this->runtimeFilterKeys($declaredFieldCode), $conditions);
    }

    /**
     * 返回schema缓存身份所需的实际选项权限条件，复用端点的scope提供者。
     * @param string $fieldCode 配置字段key。
     * @param array $metadata 已合并字段元数据。
     * @return array 当前账号范围；失败时沿用denyAll边界。
     */
    public function optionScopeIdentity($fieldCode, array $metadata)
    {
        if (empty($metadata['allow_data_scope'])) {
            return [];
        }
        $conditions = call_user_func($this->scopeConditions, [
            'scope_key' => $this->scopeKey, 'field_code' => (string)$fieldCode,
            '__fd_context' => $this->context,
        ]);
        return is_array($conditions) ? $conditions : [['field' => '', 'operator' => 'denyAll', 'value' => []]];
    }

    /**
     * 返回选项字段的 value => label 映射，支持任意层级的树形选项。
     *
     * @param string $fieldCode 字段配置键。
     * @param string $scopeKey 覆盖字段配置作用域；为空时使用当前作用域。
     * @return array<string,string>
     */
    public function labels($fieldCode, $scopeKey = '')
    {
        $this->requireSupport();
        $scopeKey = (string)$scopeKey !== '' ? (string)$scopeKey : $this->scopeKey;
        $result = $this->support->options([
            'scope_key' => $scopeKey,
            'field_code' => (string)$fieldCode,
            '__fd_context' => $this->context,
        ]);
        $labels = [];
        $this->collectLabels(
            isset($result['items']) && is_array($result['items']) ? $result['items'] : [],
            $labels
        );
        return $labels;
    }

    /**
     * 返回远程依赖字段，仅来自服务端筛选声明且只保留合法字段名。
     *
     * @param string $fieldCode 当前选项字段。
     * @return array<int,string>
     */
    public function runtimeFilterKeys($fieldCode)
    {
        $fieldCode = (string)$fieldCode;
        if ($fieldCode === '') {
            return [];
        }
        $filters = $this->filterDefinitions();
        if (!isset($filters[$fieldCode])) {
            return [];
        }
        $filter = $filters[$fieldCode];
        if (empty($filter['remoteOnDependencyChange']) || empty($filter['dependsOn'])
            || !is_array($filter['dependsOn'])) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('strval', $filter['dependsOn']), function ($key) {
            return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1;
        })));
    }

    /** @return array<string,array> Server-compiled filter declarations keyed by field code. */
    public function filterDefinitions()
    {
        $builder = new PageFilterBuilder();
        call_user_func($this->configureFilters, $builder);
        $filters = [];
        foreach ($builder->toArray() as $filter) {
            if (is_array($filter) && !empty($filter['key'])) {
                $filters[(string)$filter['key']] = $filter;
            }
        }
        return $filters;
    }

    /** @return array<string,bool> Server-declared report dimensions. */
    public function columnKeys()
    {
        $config = $this->config->toModelConfig();
        $dimensions = isset($config['dimension_header']) && is_array($config['dimension_header'])
            ? $config['dimension_header'] : [];
        return array_fill_keys(array_map('strval', array_keys($dimensions)), true);
    }

    /** @return void */
    private function requireSupport()
    {
        if (!is_object($this->support) || !is_callable([$this->support, 'findFieldForOptions'])
            || !is_callable([$this->support, 'options'])) {
            throw new \InvalidArgumentException('DeckCore report field options runtime requires a field configuration adapter.');
        }
    }

    /** @param array $items @param array $labels */
    private function collectLabels(array $items, array &$labels)
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['children']) && is_array($item['children'])) {
                $this->collectLabels($item['children'], $labels);
                continue;
            }
            if (isset($item['value']) && (string)$item['value'] !== '') {
                $labels[(string)$item['value']] = isset($item['label']) && (string)$item['label'] !== ''
                    ? (string)$item['label'] : (string)$item['value'];
            }
        }
    }
}
