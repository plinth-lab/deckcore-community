<?php

namespace Plinth\DeckCore\Core\Filter;

use Plinth\DeckCore\Core\Support\OptionItems;

/**
 * Fluent search-field schema builder.
 *
 * It describes UI and structured-filter semantics only; SQL compilation and permission checks
 * remain server-side concerns.
 */
class Filter
{
    private $schema = [];

    public static function text($key, $label = '')
    {
        return new self($key, $label, 'text');
    }

    public static function select($key, $label = '')
    {
        return new self($key, $label, 'select');
    }

    public static function multiSelect($key, $label = '')
    {
        return (new self($key, $label, 'select'))->multiple();
    }

    public static function checkboxGroup($key, $label = '')
    {
        return (new self($key, $label, 'checkboxGroup'))->selectAll(false);
    }

    public static function treeSelect($key, $label = '')
    {
        return (new self($key, $label, 'select'))->multiple();
    }

    public static function numberRange($key, $label = '')
    {
        return new self($key, $label, 'numberRange');
    }

    public static function dateRange($key, $label = '')
    {
        return new self($key, $label, 'dateRange');
    }

    /**
     * 按周选择日期范围，提交仍为 YYYY-MM-DD，不改变报表维度。
     *
     * 用法：Filter::weekRange('_recdate')->defaultValue(['2026-11-02', '2026-11-08'])。
     * 服务端业务负责将边界归整到周一/周日，权限与查询行为沿用 dateRange。
     * @param string $key 查询字段。
     * @param string $label 显示名称。
     * @return self
     */
    public static function weekRange($key, $label = '')
    {
        $filter = self::dateRange($key, $label);
        $filter->schema['datePicker'] = 'week';
        return $filter->placeholder(['开始周', '结束周']);
    }

    public static function monthRange($key, $label = '')
    {
        return new self($key, $label, 'monthRange');
    }

    public static function dateTimeRange($key, $label = '')
    {
        return new self($key, $label, 'dateTimeRange');
    }

    public static function switchField($key, $label = '')
    {
        return new self($key, $label, 'switch');
    }

    public static function sliderRange($key, $label = '')
    {
        return new self($key, $label, 'sliderRange');
    }

    public function __construct($key, $label, $type)
    {
        $defaultPlaceholder = in_array($type, ['select', 'dateRange', 'monthRange', 'dateTimeRange'], true)
            ? '请选择'
            : '请输入';
        $this->schema = [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'placeholder' => $defaultPlaceholder,
            'defaultValue' => '',
        ];
    }

    public function label($label, $help = '')
    {
        $this->schema['label'] = $label;
        if ($help !== '') {
            $this->schema['help'] = $help;
        }
        return $this;
    }

    public function placeholder($placeholder)
    {
        $this->schema['placeholder'] = $placeholder;
        return $this;
    }

    public function width($width)
    {
        $this->schema['width'] = (int)$width;
        return $this;
    }

    public function span($span)
    {
        $this->schema['span'] = (int)$span;
        $this->schema['colspan'] = (int)$span;
        return $this;
    }

    public function colspan($colspan)
    {
        $this->schema['colspan'] = (int)$colspan;
        return $this;
    }

    public function hint($hint)
    {
        $hint = $this->normalizeHint($hint);
        $this->schema['hint'] = $hint;
        $this->schema['placeholder'] = $hint;
        return $this;
    }

    public function breakAfter($breakAfter = true)
    {
        if (!isset($this->schema['layout'])) {
            $this->schema['layout'] = [];
        }
        $this->schema['layout']['breakAfter'] = (bool)$breakAfter;
        return $this;
    }

    public function help($help)
    {
        $this->schema['help'] = $help;
        return $this;
    }

    /**
     * 给报表日期范围附加日/周/月切换，并映射到已声明的报表维度。
     *
     * 最小用法：`dateRange('_recdate')->reportGranularity('dimension')`，会按
     * `_recdate` 约定自动生成 `_recweek` 与 `recmonth`。新报表可在第四个参数传入
     * 配置或请求参数，通过 `date_filter_key` 声明主日期字段；旧页面仍可通过第二
     * 参数显式传入 day/week/month 映射，保持已有契约兼容。
     * 日期范围仍负责 between 条件，切换只替换 target 维度数组中的时间维度。
     *
     * @param string $target 报表维度筛选字段，通常为 dimension。
     * @param array $dimensions 可选的 day/week/month 到受信维度 key 映射。
     * @param string $default 默认粒度。
     * @param array|string $config 报表配置或请求参数；也接受直接传入日期字段 key。
     * @return $this
     */
    public function reportGranularity($target, array $dimensions = [], $default = 'day', $config = [])
    {
        if ($this->schema['type'] !== 'dateRange') {
            throw new \InvalidArgumentException('Report granularity is only supported by dateRange filters.');
        }
        $target = trim((string)$target);
        $default = (string)$default;
        $labels = ['day' => '日', 'week' => '周', 'month' => '月'];
        if ($target === '' || !isset($labels[$default])) {
            throw new \InvalidArgumentException('Report granularity requires a target and a day/week/month default.');
        }
        if (empty($dimensions)) {
            $dimensions = $this->resolveReportGranularityDimensions($config);
        }
        $items = [];
        $dimensionKeys = [];
        foreach ($labels as $value => $label) {
            $dimensionKey = isset($dimensions[$value]) ? trim((string)$dimensions[$value]) : '';
            if ($dimensionKey === '' || in_array($dimensionKey, $dimensionKeys, true)) {
                throw new \InvalidArgumentException('Report granularity dimension keys must be non-empty and unique.');
            }
            $dimensionKeys[] = $dimensionKey;
            $items[] = ['value' => $value, 'label' => $label, 'dimensionKey' => $dimensionKey];
        }
        $this->schema['reportGranularity'] = [
            'target' => $target,
            'default' => $default,
            'items' => $items,
        ];
        return $this;
    }

    /**
     * 解析自动粒度映射：服务端显式配置优先于请求参数，随后兼容控件 key 与 _recdate。
     *
     * date_filter_key 会进入报表查询字段链路，因此只接受标准 SQL 标识符形态，
     * 防止请求参数注入表达式、引号或日志字段。
     */
    private function resolveReportGranularityDimensions($config)
    {
        if (is_string($config)) {
            $config = ['date_filter_key' => $config];
        }
        if (!is_array($config)) {
            $config = [];
        }
        $sources = [];
        if (isset($config['config']) && is_array($config['config'])) {
            $sources[] = $config['config'];
        }
        $sources[] = $config;
        if (isset($config['params']) && is_array($config['params'])) {
            $sources[] = $config['params'];
        }
        $sources[] = $this->schema;

        $dateKey = '';
        foreach ($sources as $source) {
            foreach (['date_filter_key', 'dateFilterKey', 'report_date_filter_key'] as $key) {
                if (isset($source[$key]) && is_scalar($source[$key]) && trim((string)$source[$key]) !== '') {
                    $dateKey = trim((string)$source[$key]);
                    break 2;
                }
            }
        }
        if ($dateKey === '' && isset($this->schema['field']) && is_scalar($this->schema['field'])
            && trim((string)$this->schema['field']) !== '') {
            $dateKey = trim((string)$this->schema['field']);
        }
        if ($dateKey === '' && isset($this->schema['key']) && is_scalar($this->schema['key'])) {
            $dateKey = trim((string)$this->schema['key']);
        }
        if ($dateKey === '') {
            throw new \InvalidArgumentException('Report granularity requires a date filter key.');
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $dateKey)) {
            throw new \InvalidArgumentException('Report granularity date filter key must be a valid identifier.');
        }
        if ($dateKey === '_recdate') {
            return ['day' => '_recdate', 'week' => '_recweek', 'month' => 'recmonth'];
        }
        $prefix = substr($dateKey, -5) === '_date' ? substr($dateKey, 0, -5) . '_'
            : (substr($dateKey, -4) === 'date' ? substr($dateKey, 0, -4) : $dateKey . '_');
        return ['day' => $dateKey, 'week' => $prefix . 'week', 'month' => $prefix . 'month'];
    }

    /**
     * 控制当前搜索组件是否合并字段配置。
     *
     * 最小用法：`$filter->text('app_id')->fieldConfig(false)`。
     * 组件类型一致时默认合并；代码已声明的属性和选项优先生效。
     */
    public function fieldConfig($enabled = true)
    {
        $this->schema['fieldConfig'] = (bool)$enabled;
        return $this;
    }

    public function options(array $options)
    {
        $this->schema['options'] = ['items' => OptionItems::normalize($options)];
        return $this;
    }

    public function optionsApi($url)
    {
        $this->schema['optionsApi'] = $url;
        return $this;
    }

    /**
     * 独立查库选择器是否使用账号内前端缓存，默认由框架判断。
     * 用法：`$filter->select('app_id')->frontendCacheApi(false)`。
     * 开关不改变权限或服务端Redis缓存；有动态依赖的请求仍使用页面加载流程。
     * @param bool $enabled 是否复用5分钟异步刷新的选项快照。
     * @return $this
     */
    public function frontendCacheApi($enabled = true)
    {
        $this->schema['frontendCacheApi'] = (bool)$enabled;
        return $this;
    }

    public function dependsOn($fieldKey)
    {
        if (!isset($this->schema['dependsOn']) || !is_array($this->schema['dependsOn'])) {
            $this->schema['dependsOn'] = [];
        }
        $fieldKey = (string)$fieldKey;
        if ($fieldKey !== '' && !in_array($fieldKey, $this->schema['dependsOn'], true)) {
            $this->schema['dependsOn'][] = $fieldKey;
        }
        return $this;
    }

    public function remoteOnDependencyChange($enabled = true)
    {
        $this->schema['remoteOnDependencyChange'] = (bool)$enabled;
        return $this;
    }

    /** Delay an exhaustive remote option load until the page's first data request settles. */
    public function deferRemoteOptions($enabled = true)
    {
        $this->schema['deferRemoteOptions'] = (bool)$enabled;
        return $this;
    }

    /** Delay an exhaustive shared lookup until the user opens the control; useful for 100k+ sources. */
    public function remoteOnOpen($enabled = true)
    {
        $this->schema['remoteOnOpen'] = (bool)$enabled;
        return $this;
    }

    public function defaultValue($value)
    {
        $this->schema['defaultValue'] = $value;
        return $this;
    }

    public function operator($operator)
    {
        $this->schema['operator'] = $operator;
        return $this;
    }

    /**
     * 设置真实查询字段；默认使用 key，只有 UI 字段和数据库字段不一致时才需要声明。
     *
     * @param string $field 查询字段名。
     * @return $this
     */
    public function field($field)
    {
        $this->schema['field'] = $field;
        return $this;
    }

    /**
     * 仅作为表单值参与业务逻辑，不进入通用搜索 where。
     *
     * @return $this
     */
    public function unquery($unquery = true)
    {
        $this->schema['query'] = !$unquery;
        return $this;
    }

    public function exact()
    {
        return $this->match('exact');
    }

    public function fuzzy($mode = 'contains')
    {
        return $this->match('like', $mode);
    }

    public function match($operator, $likeMode = '')
    {
        $this->schema['match'] = [
            'operator' => $operator,
            'likeMode' => $likeMode,
        ];
        return $this;
    }

    public function multi($enabled = true, $mode = 'auto')
    {
        $this->schema['multi'] = [
            'enabled' => (bool)$enabled,
            'mode' => $mode,
            'separators' => [',', '|', "\n", "\t"],
            'negationPrefix' => '!',
        ];
        return $this;
    }

    public function min($min)
    {
        $this->schema['min'] = $min;
        return $this;
    }

    public function max($max)
    {
        $this->schema['max'] = $max;
        return $this;
    }

    public function multiple($multiple = true)
    {
        $this->schema['multiple'] = (bool)$multiple;
        return $this;
    }

    /** Checkbox groups omit the synthetic select-all item unless a field explicitly opts in. */
    public function selectAll($enabled = true)
    {
        $this->schema['selectAll'] = (bool)$enabled;
        return $this;
    }

    /**
     * 全选时仍提交所有真实选项值，供必须接收明确查询范围的业务使用。
     *
     * 最小用法：`multiSelect('app_id')->submitAllSelectedValues()`。默认关闭，
     * 普通可选筛选项仍把全选视为无筛选，以避免提交超长参数。
     *
     * @param bool $enabled 是否保留全选值。
     * @return $this
     */
    public function submitAllSelectedValues($enabled = true)
    {
        $this->schema['submitAllSelectedValues'] = (bool)$enabled;
        return $this;
    }

    public function filterable($filterable = true)
    {
        $this->schema['filterable'] = (bool)$filterable;
        return $this;
    }

    public function virtualThreshold($threshold)
    {
        $this->schema['virtualThreshold'] = (int)$threshold;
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
     * 声明选择器下拉选项的前端排序策略（默认不重排，保持数据源顺序）。
     *
     * 最小用法：`$filter->multiSelect('mother_id', '母游戏')->optionSort('value_desc')`。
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

    public function optionSource($mode, $field = '', $chunkSize = 0)
    {
        $this->schema['optionSource'] = ['mode' => (string)$mode];
        if ((string)$field !== '') {
            $this->schema['optionSource']['field'] = (string)$field;
        }
        if ((int)$chunkSize > 0) {
            $this->schema['optionSource']['chunkSize'] = (int)$chunkSize;
        }
        return $this;
    }

    /**
     * Bind this filter to a compressed dictionary-v1 streaming shared lookup source
     * so 100k+ cascading options share one in-memory frontend index across tabs.
     *
     * @param string $sourceKey Shared lookup source key.
     * @param array $levels Ordered hierarchy levels, e.g. `[['fieldKey' => 'product_code', 'level' => 1], ...]`.
     * @param int $chunkSize Rows per streamed dictionary-v1 frame.
     * @param bool $lazyRender Load on dropdown open instead of initial mount.
     * @return self
     */
    public function sharedLookup($sourceKey, array $levels, $chunkSize = 2000, $lazyRender = false)
    {
        $normalizedLevels = [];
        foreach ($levels as $idx => $level) {
            if (is_string($level)) {
                $normalizedLevels[] = [
                    'fieldKey' => $level,
                    'level' => $idx + 1,
                ];
                continue;
            }
            if (is_array($level) && !empty($level['fieldKey'])) {
                $normalizedLevels[] = [
                    'fieldKey' => (string)$level['fieldKey'],
                    'level' => isset($level['level']) ? (int)$level['level'] : ($idx + 1),
                ];
            }
        }
        $this->schema['optionSource'] = [
            'mode' => 'sharedLookup',
            'key' => (string)$sourceKey,
            'fieldKey' => (string)$this->schema['key'],
            'levels' => $normalizedLevels,
            'chunkSize' => max(100, (int)$chunkSize),
            'lazyRender' => (bool)$lazyRender,
        ];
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

    public function toArray()
    {
        return $this->schema;
    }

    private function normalizeHint($hint)
    {
        // 无空格的“选择器/输入法”等是字段名，不能按裸动词截断。
        return preg_replace('/^(?:(?:请输入|请选择)\s*|(?:输入|选择)(?:\s+|$))/u', '', (string)$hint);
    }
}
