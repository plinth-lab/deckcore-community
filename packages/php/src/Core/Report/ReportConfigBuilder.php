<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * Controller、Model 和 HTTP 传输共用的链式报表声明。
 *
 * 最小用法：
 * `ReportConfigBuilder::make($key, $title)->from($table)->dimensions($headers, $defaults)`.
 * 本 Builder 不配置表格分页：FlowReport 始终返回一个完整客户端结果集，dataChunkSize
 * 只控制该结果集的传输分片。
 */
class ReportConfigBuilder
{
    const DEFAULT_DATA_CHUNK_SIZE = 5000;
    const COMPILED_MODEL_CONFIG_MARKER = '__fd_report_config_builder_v1';

    private $config = [];
    private $dataChunkSize = self::DEFAULT_DATA_CHUNK_SIZE;
    private $dataRowLimit = 0;
    private $exportRowLimit = 0;
    private $initialQuery = true;
    private $initialQueryHint = '';
    private $reportCharts = true;
    private $accessPolicy;
    /** @var bool|null Explicit export override kept separate from a custom access policy. */
    private $exportOverride = null;
    /** @var bool Whether accessPolicy() replaced the framework default. */
    private $customAccessPolicy = false;

    private function __construct($key, $title)
    {
        $this->config = [
            'key' => (string)$key,
            'title' => (string)$title,
        ];
        $this->accessPolicy = new AllowAllReportAccessPolicy();
    }

    /**
     * 创建一份报表声明。
     *
     * @param string $key 稳定报表标识。
     * @param string $title 页面标题。
     * @return self
     */
    public static function make($key, $title)
    {
        return new self($key, $title);
    }

    /** 返回页面、Model、导出和水印共用的稳定报表标识。 */
    public function key()
    {
        return $this->config['key'];
    }

    /** 返回页面、导出文件和水印共用的报表标题。 */
    public function title()
    {
        return $this->config['title'];
    }

    /**
     * @param string $table 主表或视图表达式。
     * @return $this
     */
    public function from($table)
    {
        $this->config['table'] = (string)$table;
        return $this;
    }

    /**
     * @param array $joins 已验证的固定 JOIN 片段。
     * @return $this
     */
    public function joins(array $joins)
    {
        $this->config['joins'] = array_values($joins);
        return $this;
    }

    /**
     * 显式限制主日期跨度；不调用时框架不限制日期。
     *
     * @param int $days 最大自然日数。
     * @return $this
     */
    public function maxDateSpanDays($days)
    {
        $days = (int)$days;
        if ($days <= 0) {
            throw new \InvalidArgumentException('DeckCore report max date span must be a positive integer.');
        }
        $this->config['max_date_span_days'] = $days;
        return $this;
    }

    /**
     * 声明可选维度和默认维度。
     *
     * @param array $headers field => label/expr 配置。
     * @param array $defaults 默认维度 key。
     * @return $this
     */
    public function dimensions(array $headers, array $defaults = [])
    {
        $this->config['dimension_header'] = $headers;
        if (!empty($defaults)) {
            $this->config['default_dimensions'] = array_values($defaults);
        }
        return $this;
    }

    /**
     * @param array $fields 默认维度 key。
     * @return $this
     */
    public function defaultDimensions(array $fields)
    {
        $this->config['default_dimensions'] = array_values($fields);
        return $this;
    }

    /**
     * 声明指标组、指标表头和默认指标。
     *
     * @param array $options 指标 key => 文案。
     * @param array $headers 指标展开表头。
     * @param string $default 默认指标 key。
     * @return $this
     */
    public function contents(array $options, array $headers = [], $default = '')
    {
        $this->config['content'] = $options;
        $this->config['content_header'] = $headers;
        if ((string)$default !== '') {
            $this->config['default_content'] = (string)$default;
        }
        return $this;
    }

    /**
     * @param string $content 默认指标 key。
     * @return $this
     */
    public function defaultContent($content)
    {
        $this->config['default_content'] = (string)$content;
        return $this;
    }

    /**
     * @param array $headers 所有指标共用的表头。
     * @return $this
     */
    public function commonHeaders(array $headers)
    {
        $this->config['common_header'] = $headers;
        return $this;
    }

    /**
     * @param array $aliases 搜索/计算字段到 SQL 表达式的映射。
     * @return $this
     */
    public function fieldAliases(array $aliases)
    {
        $this->config['field_aliases'] = $aliases;
        return $this;
    }

    /**
     * @param array $fields 主查询外仍需计算或补数的字段。
     * @return $this
     */
    public function extFields(array $fields)
    {
        $this->config['ext_field'] = $fields;
        return $this;
    }

    /**
     * @param array $fields field => asc/desc，或 field => [value => weight, orderType => asc/desc]；
     *     保留关联顺序。
     * @return $this
     */
    public function sortFields(array $fields)
    {
        $this->config['sort_fields'] = $fields;
        return $this;
    }

    /**
     * @param array $fields 不进入通用 where 的业务控制字段。
     * @return $this
     */
    public function skipWhere(array $fields)
    {
        $this->config['skip_where'] = array_values($fields);
        return $this;
    }

    /**
     * @param array $filters 编译后的搜索字段契约。
     * @return $this
     */
    public function filterSchema(array $filters)
    {
        $this->config['filter_schema'] = array_values($filters);
        return $this;
    }

    /**
     * @param array $policy 查询成本与维度约束。
     * @return $this
     */
    public function queryPolicy(array $policy)
    {
        $this->config['query_policy'] = $policy;
        return $this;
    }

    /**
     * 声明主日期筛选字段 key，避免新表必须沿用旧字段 `_recdate`。
     *
     * @param string $key 主日期筛选 key（如 reg_date / event_date）。
     * @return $this
     */
    public function dateFilterKey($key)
    {
        $key = trim((string)$key);
        if ($key === '') {
            throw new \InvalidArgumentException('DeckCore report date filter key must not be empty.');
        }
        $this->config['date_filter_key'] = $key;
        return $this;
    }

    /**
     * 声明小时透视配置，支持任意物理小时列名（如 hr / reg_hour），无需硬编码 `_hr`。
     *
     * @param bool $enabled 是否启用小时透视。
     * @param string $columnOrExpr 小时列名或完整 SQL 表达式（含 `.` 或 `(` 时按表达式处理）。
     * @param string $dimensionKey 透视内部维度 key，默认 `_hr`。
     * @param int $bucketCount 小时桶数量，默认 24。
     * @return $this
     */
    public function hourPivot($enabled = true, $columnOrExpr = 'hr', $dimensionKey = '_hr', $bucketCount = 24)
    {
        $this->config['hour_pivot'] = (bool)$enabled;
        $columnOrExpr = trim((string)$columnOrExpr);
        if ($columnOrExpr !== '') {
            unset($this->config['hour_pivot_expr'], $this->config['hour_pivot_column']);
            if (strpos($columnOrExpr, '.') !== false || strpos($columnOrExpr, '(') !== false) {
                $this->config['hour_pivot_expr'] = $columnOrExpr;
            } else {
                $this->config['hour_pivot_column'] = $columnOrExpr;
            }
        }
        $dimensionKey = trim((string)$dimensionKey);
        if ($dimensionKey !== '') {
            $this->config['hour_pivot_dimension'] = $dimensionKey;
        }
        $this->config['hour_pivot_bucket_count'] = max(1, (int)$bucketCount);
        return $this;
    }

    /**
     * 注册自定义指标聚合编译器，用于纵表 CASE WHEN、bitmap_union_count 等场景。
     *
     * @param callable $compiler
     *     fn(string $field, string $aliasedField, ReportDefinition $def, array $ctx): string|false|null
     * @return $this
     */
    public function metricCompiler(callable $compiler)
    {
        $this->config['metric_compiler'] = $compiler;
        return $this;
    }

    /**
     * 声明一个附加事实表（多事实表同维度自动合并，如成本表、至今收入表）。
     *
     * @param string $name 附加事实标识（如 cost / now_income）。
     * @param array $spec 事实表配置：from/joins/metrics/fields/dimension_map/where_builder/
     *     extra_where/join_keys/join_mode/conflict/when/transform。
     *     from 和 metrics 都可声明为可调用对象，以在查询时动态生成表表达式或指标。
     * @return $this
     */
    public function secondaryFact($name, array $spec)
    {
        if (!is_string($name) || trim($name) === '') {
            throw new \InvalidArgumentException('DeckCore secondary fact name must be a non-empty string.');
        }
        $name = trim($name);
        $from = array_key_exists('from', $spec) ? $spec['from'] : null;
        if (!is_callable($from) && (!is_string($from) || trim($from) === '')) {
            throw new \InvalidArgumentException(
                'DeckCore secondary fact "' . $name
                . '" requires a non-empty string or callable "from" table expression.'
            );
        }
        $metrics = array_key_exists('metrics', $spec) ? $spec['metrics'] : null;
        if (!is_callable($metrics) && (!is_array($metrics) || count($metrics) === 0)) {
            throw new \InvalidArgumentException(
                'DeckCore secondary fact "' . $name
                . '" requires a non-empty "metrics" array or callable.'
            );
        }
        $enumerations = [
            'join_mode' => ['left', 'outer'],
            'conflict' => ['overwrite', 'keep_main', 'sum'],
            'duplicate_policy' => ['first', 'last', 'sum', 'error'],
        ];
        foreach ($enumerations as $field => $allowed) {
            if (!array_key_exists($field, $spec)) {
                continue;
            }
            $value = $spec[$field];
            $normalized = is_string($value) ? strtolower(trim($value)) : '';
            if (!in_array($normalized, $allowed, true)) {
                throw new \InvalidArgumentException(
                    'DeckCore secondary fact "' . $name . '" has invalid "' . $field . '"; expected one of: '
                    . implode(', ', $allowed) . '.'
                );
            }
            $spec[$field] = $normalized;
        }
        if (!isset($this->config['secondary_facts']) || !is_array($this->config['secondary_facts'])) {
            $this->config['secondary_facts'] = [];
        }
        $this->config['secondary_facts'][$name] = $spec;
        return $this;
    }

    /**
     * 批量声明附加事实表。
     *
     * @param array $facts name => spec 映射。
     * @return $this
     */
    public function secondaryFacts(array $facts)
    {
        foreach ($facts as $name => $spec) {
            if (is_array($spec)) {
                $this->secondaryFact($name, $spec);
            }
        }
        return $this;
    }

    /**
     * @param array $fields DataScope 业务字段到 SQL 字段的映射。
     * @return $this
     */
    public function dataScopeFields(array $fields)
    {
        $this->config['data_scope_fields'] = $fields;
        return $this;
    }

    /**
     * 声明暂未通用化的 Model 扩展值；公共 key 必须使用具名方法。
     *
     * @param string $key 扩展 key。
     * @param mixed $value Model 消费的配置值。
     * @return $this
     */
    public function modelOption($key, $value)
    {
        $key = (string)$key;
        $reserved = [
            'key', 'title', 'table', 'joins', 'default_date', 'date_filter_key', 'max_date_span_days',
            'dimension_header', 'default_dimensions', 'content', 'content_header', 'default_content',
            'common_header', 'field_aliases', 'ext_field', 'sort_fields', 'skip_where', 'filter_schema',
            'query_policy', 'data_scope_fields', 'metric_compiler', 'secondary_facts',
        ];
        if ($key === '' || in_array($key, $reserved, true)) {
            throw new \InvalidArgumentException(
                'DeckCore report reserved config keys cannot be declared through modelOption().'
            );
        }
        $this->config[$key] = $value;
        return $this;
    }

    /**
     * 读取或设置 NDJSON/JSON 传输分片，不分页也不重新查询 Model。
     *
     * @param int|null $rows 为空时读取，正整数时设置。
     * @return int|$this
     */
    public function dataChunkSize($rows = null)
    {
        if ($rows === null) {
            return $this->dataChunkSize;
        }
        $rows = (int)$rows;
        if ($rows <= 0) {
            throw new \InvalidArgumentException('DeckCore report data chunk size must be a positive integer.');
        }
        $this->dataChunkSize = $rows;
        return $this;
    }

    /**
     * 读取或设置业务显式结果上限；零表示框架不截断普通数据。
     *
     * @param int|null $rows 为空时读取，非负整数时设置。
     * @return int|$this
     */
    public function dataRowLimit($rows = null)
    {
        if ($rows === null) {
            return $this->dataRowLimit;
        }
        $this->dataRowLimit = max(0, (int)$rows);
        return $this;
    }

    /**
     * 读取或设置导出行数上限；零表示不限制。
     *
     * @param int|null $rows 为空时读取，非负整数时设置。
     * @return int|$this
     */
    public function exportRowLimit($rows = null)
    {
        if ($rows === null) {
            return $this->exportRowLimit;
        }
        $this->exportRowLimit = max(0, (int)$rows);
        return $this;
    }

    /**
     * 读取或设置页面首次挂载后的自动查询策略。
     *
     * 这是报表页面合同的一部分，不进入 Model 配置；关闭后只跳过首次
     * 自动请求，用户主动查询、刷新标签和直接 HTTP data 请求仍由框架处理。
     *
     * @param bool|null $enabled 为空时读取。
     * @return bool|$this
     */
    public function initialQuery($enabled = null)
    {
        if ($enabled === null) {
            return $this->initialQuery;
        }
        $this->initialQuery = (bool)$enabled;
        return $this;
    }

    /**
     * 配置关闭首次自动查询时展示的查询条件说明。
     *
     * @param string $description 用户执行首次查询前需要了解的条件或步骤。
     * @return $this
     */
    public function initialQueryHint($description = null)
    {
        if ($description === null) {
            return $this->initialQueryHint;
        }
        $this->initialQueryHint = trim((string)$description);
        return $this;
    }

    /**
     * 读取或设置报表图表配置区。
     *
     * 这是 DeckCore 页面能力开关，不是某个 Controller 的页面编排 hook。
     *
     * @param bool|null $enabled 为空时读取。
     * @return bool|$this
     */
    public function reportCharts($enabled = null)
    {
        if ($enabled === null) {
            return $this->reportCharts;
        }
        $this->reportCharts = (bool)$enabled;
        return $this;
    }

    /**
     * 读取或设置导出能力；普通报表默认允许，业务仅在身份能力不同时声明布尔结果。
     *
     * @param bool|null $enabled 为空时读取。
     * @return bool|$this
     */
    public function exportEnabled($enabled = null)
    {
        if ($enabled === null) {
            if ($this->exportOverride !== null) {
                return $this->exportOverride;
            }
            return $this->accessPolicy->exportEnabled();
        }
        $this->exportOverride = (bool)$enabled;
        if ($this->customAccessPolicy) {
            // A business policy may expose more capabilities than export. Keep the object intact and
            // apply this single capability as an explicit override instead of replacing the policy.
            return $this;
        }
        $this->accessPolicy = $enabled
            ? new AllowAllReportAccessPolicy()
            : new DenyReportExportAccessPolicy();
        return $this;
    }

    /**
     * 读取或设置报表访问策略；未设置时使用框架 allow-all 策略。
     *
     * @param ReportAccessPolicyInterface|null $policy 为空时读取。
     * @return ReportAccessPolicyInterface|$this
     */
    public function accessPolicy(?ReportAccessPolicyInterface $policy = null)
    {
        if ($policy !== null) {
            $this->accessPolicy = $policy;
            $this->customAccessPolicy = true;
            // The newly supplied policy is authoritative; a previous convenience toggle must not
            // continue to mask its export decision.
            $this->exportOverride = null;
            return $this;
        }
        return $this->accessPolicy;
    }

    /**
     * @return array 仅包含 Model 配置；传输和访问设置仍由框架持有。
     */
    public function toModelConfig()
    {
        $config = ReportConfig::normalize($this->config);
        $config[self::COMPILED_MODEL_CONFIG_MARKER] = true;
        return $config;
    }
}
