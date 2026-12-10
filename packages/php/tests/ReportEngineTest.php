<?php

/**
 * DeckCore 报表引擎真实行为测试。
 *
 * 不依赖 PHPUnit，直接执行：php packages/php/tests/ReportEngineTest.php。
 * 覆盖指标编译、小时透视、日期粒度、附加事实合并与短期结果缓存。
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$packageRoot = dirname(__DIR__);
spl_autoload_register(function ($class) use ($packageRoot) {
    $prefix = 'Plinth\\DeckCore\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = $packageRoot . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

/** 最小测试断言器，保留真实失败信息。 */
class ReportEngineTestHarness
{
    public $checks = 0;

    public function same($expected, $actual, $message)
    {
        $this->checks++;
        if ($expected !== $actual) {
            throw new \RuntimeException(
                $message . '; expected=' . var_export($expected, true)
                . ' actual=' . var_export($actual, true)
            );
        }
    }

    public function trueValue($condition, $message)
    {
        $this->checks++;
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public function contains($needle, $haystack, $message)
    {
        $this->checks++;
        if (strpos((string)$haystack, (string)$needle) === false) {
            throw new \RuntimeException($message . '; missing=' . $needle);
        }
    }

    public function throws($callback, $message)
    {
        $this->checks++;
        try {
            call_user_func($callback);
        } catch (\Throwable $error) {
            return;
        }
        throw new \RuntimeException($message);
    }

    public function throwsInstance($callback, $className, $message)
    {
        $this->checks++;
        try {
            call_user_func($callback);
        } catch (\Throwable $error) {
            if (!($error instanceof $className)) {
                throw new \RuntimeException($message . '; actual=' . get_class($error));
            }
            return $error;
        }
        throw new \RuntimeException($message . '; no exception thrown');
    }
}

/** PSR-16 形态的测试存储，仅验证 get/set/delete 契约。 */
class ReportEngineTestPsr16Store
{
    private $values = [];
    public $keys = [];

    public function get($key, $default = null)
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->keys[] = $key;
        $this->values[$key] = $value;
        return true;
    }

    public function delete($key)
    {
        unset($this->values[$key]);
        return true;
    }
}

/** 真实 reportRows() 契约替身，可返回附加汇总、合计与摘要数据。 */
class ReportEngineTestReportModel
{
    public $calls = 0;
    public $lastParams = [];
    private $columns;
    private $rows;
    private $extras;

    public function __construct(array $columns, array $rows, array $extras = [])
    {
        $this->columns = $columns;
        $this->rows = $rows;
        $this->extras = $extras;
    }

    public function reportRows(array $params)
    {
        $this->calls++;
        $this->lastParams = $params;
        return array_merge([
            'columns' => $this->columns,
            'rows' => $this->rows,
        ], $this->extras);
    }
}

function reportGranularityMap(array $schema)
{
    $map = [];
    foreach ($schema['reportGranularity']['items'] as $item) {
        $map[$item['value']] = $item['dimensionKey'];
    }
    return $map;
}

try {
    $test = new ReportEngineTestHarness();

    // metricCompiler：自定义 SQL、显式跳过与默认聚合回退必须同时成立。
    $metricDefinition = \Plinth\DeckCore\Core\Report\ReportDefinition::make('summary', '汇总')
        ->from('events')
        ->commonHeaders(['amount' => '金额', 'hidden' => '隐藏'])
        ->metricCompiler(function ($field, $aliased, $definition, $context) {
            if ($field === 'amount') {
                return 'sum(case when kind = 1 then ' . $aliased . ' else 0 end)';
            }
            if ($field === 'hidden') {
                return false;
            }
            return null;
        });
    $test->same(
        'sum(case when kind = 1 then amount else 0 end) as amount',
        $metricDefinition->compileMetricSql('amount'),
        'metricCompiler 应补全指标别名'
    );
    $test->same(
        null,
        $metricDefinition->compileMetricSql('hidden'),
        'metricCompiler 返回 false 时应跳过主表指标'
    );
    $test->same(
        'sum(plain) plain',
        $metricDefinition->compileMetricSql('plain'),
        'metricCompiler 返回 null 时应回退默认聚合'
    );
    $metricPlan = (new \Plinth\DeckCore\Core\Report\ReportEngine($metricDefinition))->plan([], []);
    $test->contains(
        'case when kind = 1',
        $metricPlan['metricSqlFields']['amount'],
        'ReportEngine 应使用编译后的指标 SQL'
    );
    $test->trueValue(!isset($metricPlan['metricSqlFields']['hidden']), 'ReportEngine 不应查询被跳过的指标');

    // ReportHourPivot：识别 reg_hour，并正确折叠同一日期下的小时桶。
    $hourConfig = [
        'hour_pivot' => true,
        'dimension_header' => [
            'reg_hour' => ['label' => '小时'],
            'reg_date' => ['label' => '日期'],
        ],
        'default_dimensions' => ['reg_date'],
        'common_header' => ['income_hrN' => '收入'],
        'field_aliases' => [],
    ];
    $test->same(
        'reg_hour',
        \Plinth\DeckCore\Core\Report\ReportHourPivot::hourDimensionKey($hourConfig),
        '应优先识别 reg_hour'
    );
    $configuredHour = \Plinth\DeckCore\Core\Report\ReportHourPivot::configure($hourConfig, 'a');
    $test->same('reg_hour', $configuredHour['default_dimensions'][0], '小时维度应进入默认维度');
    $test->trueValue(isset($configuredHour['field_aliases']['income_hr3']), '应按小时桶展开指标别名');
    $normalizedHourParams = \Plinth\DeckCore\Core\Report\ReportHourPivot::normalizeParams(
        ['dimension' => ['reg_date']],
        $configuredHour
    );
    $test->same(['reg_hour', 'reg_date'], $normalizedHourParams['dimension'], '请求维度应自动补入 reg_hour');
    $pivoted = \Plinth\DeckCore\Core\Report\ReportHourPivot::pivotRows([
        ['reg_date' => '2026-12-01', 'reg_hour' => 3, 'income_hr3' => 10, 'income_hr5' => null],
        ['reg_date' => '2026-12-01', 'reg_hour' => 5, 'income_hr3' => null, 'income_hr5' => 20],
    ], [
        'config' => $configuredHour,
        'plan' => ['dimensions' => ['reg_hour', 'reg_date']],
    ]);
    $test->same(1, count($pivoted), '同一日期的小时行应折叠为一行');
    $test->same(10, $pivoted[0]['income_hr3'], '小时 3 指标应落位');
    $test->same(20, $pivoted[0]['income_hr5'], '小时 5 指标应落位');
    $hiddenHour = \Plinth\DeckCore\Core\Report\ReportHourPivot::hideHourValue($pivoted, $configuredHour);
    $test->trueValue(!isset($hiddenHour[0]['reg_hour']), '输出前应隐藏 reg_hour 内部维度');
    $numericDimensionPivot = \Plinth\DeckCore\Core\Report\ReportHourPivot::pivotRows([
        ['shop_id' => 123, 'reg_date' => '2026-12-01', 'reg_hour' => 2, 'income_hr2' => 5],
        ['shop_id' => 123, 'reg_date' => '2026-12-01', 'reg_hour' => 4, 'income_hr4' => 7],
    ], [
        'config' => $configuredHour,
        'plan' => ['dimensions' => ['reg_hour', 'shop_id', 'reg_date']],
    ]);
    $test->same(1, count($numericDimensionPivot), '数值维度相同的小时行应折叠为一行');
    $test->same(123, $numericDimensionPivot[0]['shop_id'], '数值维度 shop_id 不得被当作指标累加');
    $test->same(5, $numericDimensionPivot[0]['income_hr2'], '数值维度存在时小时指标仍应正确落位');
    $test->same(
        7,
        $numericDimensionPivot[0]['income_hr4'],
        '数值维度存在时后续小时指标仍应正确落位'
    );

    // ReportMath：除零后的 null 必须贯穿后续加减运算，不能复活为零加常数。
    $test->same(
        null,
        \Plinth\DeckCore\Core\Report\ReportMath::calculate('a / b + 1', ['a' => 10, 'b' => 0]),
        '除零结果在后续加法中必须保持 null'
    );

    // Filter dateFilterKey：配置优先、参数可用，并保留旧 _recdate 约定。
    $legacySchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('_recdate')
        ->reportGranularity('dimension')
        ->toArray();
    $test->same(
        ['day' => '_recdate', 'week' => '_recweek', 'month' => 'recmonth'],
        reportGranularityMap($legacySchema),
        '旧 _recdate 粒度映射必须保持兼容'
    );
    $customSchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('reg_date')
        ->reportGranularity('dimension')
        ->toArray();
    $test->same(
        ['day' => 'reg_date', 'week' => 'reg_week', 'month' => 'reg_month'],
        reportGranularityMap($customSchema),
        '自定义日期字段应按命名推导周/月维度'
    );
    $configuredSchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
        ->reportGranularity('dimension', [], 'week', ['date_filter_key' => 'event_date'])
        ->toArray();
    $test->same(
        ['day' => 'event_date', 'week' => 'event_week', 'month' => 'event_month'],
        reportGranularityMap($configuredSchema),
        '显式 date_filter_key 应优先于控件 key'
    );
    $paramSchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
        ->reportGranularity('dimension', [], 'day', ['params' => ['date_filter_key' => 'reg_date']])
        ->toArray();
    $test->same(
        'reg_date',
        reportGranularityMap($paramSchema)['day'],
        '请求参数中的 date_filter_key 应被识别'
    );
    $explicitSchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
        ->reportGranularity('dimension', ['day' => 'd', 'week' => 'w', 'month' => 'm'], 'day', [
            'date_filter_key' => 'event_date',
        ])
        ->toArray();
    $test->same('d', reportGranularityMap($explicitSchema)['day'], '显式维度映射应保持最高优先级');
    $serverPrioritySchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
        ->reportGranularity('dimension', [], 'day', [
            'date_filter_key' => 'event_date',
            'params' => ['date_filter_key' => 'request_date'],
        ])
        ->toArray();
    $test->same(
        'event_date',
        reportGranularityMap($serverPrioritySchema)['day'],
        '服务端 date_filter_key 应优先于请求参数'
    );
    $nestedServerPrioritySchema = \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
        ->reportGranularity('dimension', [], 'day', [
            'config' => ['date_filter_key' => 'event_date'],
            'params' => ['date_filter_key' => 'request_date'],
        ])
        ->toArray();
    $test->same(
        'event_date',
        reportGranularityMap($nestedServerPrioritySchema)['day'],
        '嵌套服务端配置应优先于请求参数'
    );
    $test->throws(function () {
        \Plinth\DeckCore\Core\Filter\Filter::dateRange('created_at')
            ->reportGranularity('dimension', [], 'day', [
                'date_filter_key' => 'event_date; drop table events',
            ]);
    }, 'date_filter_key 必须拒绝非法 SQL 标识符');
    $dateBindings = [];
    $dateWhere = \Plinth\DeckCore\Core\Report\ReportWhereBuilder::build(
        ['event_date' => ['2026-12-01', '2026-12-02']],
        ['date_filter_key' => 'event_date'],
        $dateBindings
    );
    $test->contains('event_date between ? and ?', $dateWhere[0], '报表查询应识别自定义 date_filter_key');
    $test->same(['2026-12-01', '2026-12-02'], $dateBindings, '日期范围应全部进入绑定值');

    // ReportSecondaryFactMerger：transform、outer 与 duplicate_policy 均需真实生效。
    $mergeSpec = [
        'join_keys' => ['reg_date'],
        'join_mode' => 'outer',
        'fields' => ['cost'],
        'defaults' => ['cost' => 0],
        'transform' => function ($row, $context, $params) {
            if (!empty($row['ignored'])) {
                return null;
            }
            $row['cost'] = (float)$row['cost'] * (int)$context['scale'];
            return $row;
        },
    ];
    $merged = \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
        [
            ['reg_date' => '2026-12-01', 'revenue' => 100],
            ['reg_date' => '2026-12-02', 'revenue' => 200],
        ],
        [
            ['reg_date' => '2026-12-01', 'cost' => 10],
            ['reg_date' => '2026-12-02', 'cost' => 20, 'ignored' => 1],
            ['reg_date' => '2026-12-03', 'cost' => 30],
        ],
        ['reg_date'],
        $mergeSpec,
        ['scale' => 2],
        ['tenant' => 't1']
    );
    $test->same(3, count($merged), 'outer 模式应保留仅存在于附加事实的维度行');
    $test->same(20.0, $merged[0]['cost'], 'transform 应按上下文缩放命中事实值');
    $test->same(0, $merged[1]['cost'], '未命中主行应写入默认值');
    $test->same('2026-12-03', $merged[2]['reg_date'], 'outer 行应保留连接维度');
    $test->same(60.0, $merged[2]['cost'], 'outer 行也应经过 transform');

    $duplicateFacts = [
        ['reg_date' => '2026-12-01', 'cost' => 5],
        ['reg_date' => '2026-12-01', 'cost' => 7],
    ];
    $lastMerged = \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
        [['reg_date' => '2026-12-01']],
        $duplicateFacts,
        ['reg_date'],
        ['duplicate_policy' => 'last']
    );
    $firstMerged = \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
        [['reg_date' => '2026-12-01']],
        $duplicateFacts,
        ['reg_date'],
        ['duplicate_policy' => 'first']
    );
    $sumMerged = \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
        [['reg_date' => '2026-12-01']],
        $duplicateFacts,
        ['reg_date'],
        ['duplicate_policy' => 'sum']
    );
    $test->same(7, $lastMerged[0]['cost'], 'duplicate_policy=last 应保留最后一行');
    $test->same(5, $firstMerged[0]['cost'], 'duplicate_policy=first 应保留第一行');
    $test->same(12.0, $sumMerged[0]['cost'], 'duplicate_policy=sum 应累加数值字段');
    $test->throws(function () use ($duplicateFacts) {
        \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
            [['reg_date' => '2026-12-01']],
            $duplicateFacts,
            ['reg_date'],
            ['duplicate_policy' => 'error']
        );
    }, 'duplicate_policy=error 应拒绝重复复合键');

    $nullAndEmptyMerged = \Plinth\DeckCore\Core\Report\ReportSecondaryFactMerger::mergeRows(
        [
            ['reg_date' => '2026-12-01', 'shop_id' => null],
            ['reg_date' => '2026-12-01', 'shop_id' => ''],
        ],
        [
            ['reg_date' => '2026-12-01', 'shop_id' => null, 'cost' => 10],
            ['reg_date' => '2026-12-01', 'shop_id' => '', 'cost' => 20],
        ],
        ['reg_date', 'shop_id']
    );
    $test->same(10, $nullAndEmptyMerged[0]['cost'], 'NULL 复合键必须与空字符串复合键分开匹配');
    $test->same(20, $nullAndEmptyMerged[1]['cost'], '空字符串复合键不得被 NULL 事实覆盖');

    // ReportPageHandler：超过 maxDateSpanDays 时必须在调用 Model 前拒绝。
    $dateFilters = [[
        'key' => 'stat_date',
        'type' => 'dateRange',
        'defaultValue' => [],
    ]];
    $dateSpanSchema = ['key' => 'report.date_span', 'filters' => $dateFilters];
    $dateSpanModel = new ReportEngineTestReportModel([], []);
    $dateSpanConfig = \Plinth\DeckCore\Core\Report\ReportConfigBuilder::make('report.date_span', '日期跨度')
        ->filterSchema($dateFilters)
        ->maxDateSpanDays(2);
    $dateSpanHandler = new \Plinth\DeckCore\Core\Http\ReportPageHandler([
        'schema' => $dateSpanSchema,
        'model' => $dateSpanModel,
        'config' => $dateSpanConfig,
    ], new \Plinth\DeckCore\Core\Http\ApiEndpointExecutor(function () {
        return null;
    }));
    $dateSpanResponse = $dateSpanHandler->data(new \Plinth\DeckCore\Core\Http\RequestContext(
        'GET',
        '/report/data',
        ['stat_date' => ['2026-12-01', '2026-12-04']]
    ));
    $dateSpanBody = $dateSpanResponse->body();
    $test->same(422, $dateSpanResponse->status(), '超过 maxDateSpanDays 应返回 422');
    $test->same(
        'QUERY_RANGE_TOO_LARGE',
        isset($dateSpanBody['error']['code']) ? $dateSpanBody['error']['code'] : null,
        '超过 maxDateSpanDays 应返回稳定错误码'
    );
    $test->same(0, $dateSpanModel->calls, '日期跨度校验失败时不得执行报表查询');

    // ReportEndpointRunner：dataRowLimit 必须在真实结果返回前切片。
    $limitedModel = new ReportEngineTestReportModel([], [
        ['id' => 1],
        ['id' => 2],
        ['id' => 3],
    ]);
    $limitedRunner = new \Plinth\DeckCore\Core\Report\ReportEndpointRunner([], null, 0, 0, 2);
    $limitedResult = $limitedRunner->data($limitedModel, []);
    $test->same(2, count($limitedResult['rows']), 'dataRowLimit 必须真实限制普通返回行数');
    $test->same([1, 2], array_column($limitedResult['rows'], 'id'), 'dataRowLimit 应按结果顺序稳定切片');
    $test->same(1, $limitedModel->calls, 'dataRowLimit 不应重复执行报表查询');

    // ReportPageRuntime：实际行数超过 exportRowLimit 时必须拒绝，不能信任客户端计数。
    $exportLimitModel = new ReportEngineTestReportModel([], [
        ['id' => 1],
        ['id' => 2],
        ['id' => 3],
    ]);
    $exportLimitSchema = ['key' => 'report.export_limit', 'filters' => $dateFilters];
    $exportLimitConfig = \Plinth\DeckCore\Core\Report\ReportConfigBuilder::make('report.export_limit', '导出限额')
        ->filterSchema($dateFilters)
        ->exportRowLimit(2);
    $exportLimitRunner = new \Plinth\DeckCore\Core\Report\ReportEndpointRunner($exportLimitSchema);
    $exportLimitRuntime = new \Plinth\DeckCore\Core\Report\ReportPageRuntime($exportLimitRunner);
    $exportLimitError = $test->throwsInstance(function () use (
        $exportLimitRuntime,
        $exportLimitModel,
        $exportLimitSchema,
        $exportLimitConfig
    ) {
        $exportLimitRuntime->export($exportLimitModel, $exportLimitSchema, [
            'stat_date' => ['2026-12-01', '2026-12-02'],
            '__fd_export_row_count' => 1,
        ], $exportLimitConfig);
    }, \Plinth\DeckCore\Core\Report\ReportExportLimitExceeded::class, '实际导出行数超限必须拒绝');
    $test->same(2, $exportLimitError->limit(), '导出超限错误应携带服务端 exportRowLimit');

    // ReportPageRuntime：独立 FPM 请求实例必须共享 flock 配额账本（仅商业版含 DataMaskingGovernance 时执行）。
    if (class_exists('Plinth\\DeckCore\\Core\\Security\\DataMaskingGovernance')) {
    $quotaLedgerRoot = sys_get_temp_dir()
        . '/deckcore-report-quota-' . bin2hex(random_bytes(8));
    $quotaLedgerDirs = [];
    try {
        \Plinth\DeckCore\Core\Auth\CurrentSubject::setOverride([
            'subjectKey' => 'quota-test-user',
            'userName' => 'quota-test-user',
            'roleKeys' => ['analyst'],
            'tenant_id' => 'quota-tenant',
            'raw' => [],
        ]);
        $quotaGovernance = new \Plinth\DeckCore\Core\Security\DataMaskingGovernance([], [
            'export_limits' => [
                'max_rows_per_export' => 100,
                'max_exports_per_day' => 1,
                'max_rows_per_day' => 100,
            ],
        ]);
        $quotaSchema = ['key' => 'report.export_quota', 'filters' => $dateFilters];
        $quotaConfig = \Plinth\DeckCore\Core\Report\ReportConfigBuilder::make(
            'report.export_quota',
            '导出配额'
        )->filterSchema($dateFilters);
        $quotaRunner = new \Plinth\DeckCore\Core\Report\ReportEndpointRunner($quotaSchema);
        $quotaModel = new ReportEngineTestReportModel([], [['id' => 1]]);
        $quotaParams = ['stat_date' => ['2026-12-01', '2026-12-02']];

        $quotaLedgerDir = $quotaLedgerRoot . '/requests';
        $quotaLedgerDirs[] = $quotaLedgerDir;
        $quotaEvents = [];
        $firstQuotaRuntime = new \Plinth\DeckCore\Core\Report\ReportPageRuntime($quotaRunner);
        $firstQuotaRuntime->setMaskingGovernance($quotaGovernance);
        $firstQuotaRuntime->withQuotaLedgerDir($quotaLedgerDir);
        $firstQuotaRuntime->withExportQuotaRecorder(function (array $event) use (&$quotaEvents) {
            $quotaEvents[] = $event;
        });
        $firstQuotaExport = $firstQuotaRuntime->export(
            $quotaModel,
            $quotaSchema,
            $quotaParams,
            $quotaConfig
        );
        $test->same('excel', $firstQuotaExport['format'], '当日首次导出应在配额内成功');
        $test->same(1, count($quotaEvents), '成功导出必须调用一次配额记录器');
        $test->same(1, $quotaEvents[0]['exports_today'], '配额记录器应收到原子预留后的导出次数');
        $test->same(1, $quotaEvents[0]['rows_today'], '配额记录器应收到原子预留后的导出行数');

        // 新实例模拟另一个 PHP-FPM 请求，仍必须被同一账本拦截。
        $secondQuotaRuntime = new \Plinth\DeckCore\Core\Report\ReportPageRuntime($quotaRunner);
        $secondQuotaRuntime->setMaskingGovernance($quotaGovernance);
        $secondQuotaRuntime->withQuotaLedgerDir($quotaLedgerDir);
        $quotaError = $test->throwsInstance(function () use (
            $secondQuotaRuntime,
            $quotaModel,
            $quotaSchema,
            $quotaParams,
            $quotaConfig
        ) {
            $secondQuotaRuntime->export($quotaModel, $quotaSchema, $quotaParams, $quotaConfig);
        }, \Plinth\DeckCore\Core\Exception\DeckCoreApiException::class,
            '独立 ReportPageRuntime 实例共享账本时第二次导出必须拒绝');
        $test->same(
            'REPORT_EXPORT_QUOTA_EXCEEDED',
            $quotaError->errorCode(),
            '配额拒绝应返回稳定错误码'
        );

        // 导出文件生成失败时必须回滚预留，后续请求仍可使用该配额。
        \Plinth\DeckCore\Core\Auth\CurrentSubject::setOverride([
            'subjectKey' => 'quota-release-user',
            'userName' => 'quota-release-user',
            'roleKeys' => ['analyst'],
            'tenant_id' => 'quota-tenant',
            'raw' => [],
        ]);
        $releaseLedgerDir = $quotaLedgerRoot . '/release';
        $quotaLedgerDirs[] = $releaseLedgerDir;
        $failingQuotaRuntime = new \Plinth\DeckCore\Core\Report\ReportPageRuntime(
            $quotaRunner,
            function () {
                throw new \RuntimeException('injected export generation failure');
            }
        );
        $failingQuotaRuntime->setMaskingGovernance($quotaGovernance);
        $failingQuotaRuntime->withQuotaLedgerDir($releaseLedgerDir);
        $test->throwsInstance(function () use (
            $failingQuotaRuntime,
            $quotaModel,
            $quotaSchema,
            $quotaParams,
            $quotaConfig
        ) {
            $failingQuotaRuntime->export($quotaModel, $quotaSchema, $quotaParams, $quotaConfig);
        }, \RuntimeException::class, '导出生成阶段异常必须向上抛出');

        $recoveryQuotaRuntime = new \Plinth\DeckCore\Core\Report\ReportPageRuntime($quotaRunner);
        $recoveryQuotaRuntime->setMaskingGovernance($quotaGovernance);
        $recoveryQuotaRuntime->withQuotaLedgerDir($releaseLedgerDir);
        $recoveredQuotaExport = $recoveryQuotaRuntime->export(
            $quotaModel,
            $quotaSchema,
            $quotaParams,
            $quotaConfig
        );
        $test->same(
            'excel',
            $recoveredQuotaExport['format'],
            '失败导出释放预留后，下一次导出必须仍可成功'
        );
    } finally {
        \Plinth\DeckCore\Core\Auth\CurrentSubject::clearOverride();
        foreach ($quotaLedgerDirs as $quotaLedgerDir) {
            foreach (glob($quotaLedgerDir . '/*') ?: [] as $ledgerFile) {
                @unlink($ledgerFile);
            }
            @rmdir($quotaLedgerDir);
        }
        @rmdir($quotaLedgerRoot);
    }

    // ReportEndpointRunner：汇总数组也必须沿用 hidden/masked 字段治理。
    $summaryColumns = [
        ['key' => 'name', 'title' => '名称'],
        ['key' => 'phone', 'title' => '手机号'],
        ['key' => 'secret', 'title' => '密钥'],
    ];
    $summaryModel = new ReportEngineTestReportModel(
        $summaryColumns,
        [['name' => '明细', 'phone' => '13800138000', 'secret' => 'row-secret']],
        [
            'sum' => ['name' => '汇总', 'phone' => '13800138000', 'secret' => 'sum-secret'],
            'totals' => [['name' => '合计', 'phone' => '13900139000', 'secret' => 'totals-secret']],
            'summary' => ['name' => '摘要', 'phone' => '13700137000', 'secret' => 'summary-secret'],
        ]
    );
    $summaryGovernance = new \Plinth\DeckCore\Core\Security\DataMaskingGovernance([
        'analyst' => [
            '*' => \Plinth\DeckCore\Core\Security\DataMaskingGovernance::POLICY_VISIBLE,
            'phone' => ['policy' => 'masked', 'strategy' => 'phone'],
            'secret' => \Plinth\DeckCore\Core\Security\DataMaskingGovernance::POLICY_HIDDEN,
        ],
    ]);
    $summaryRunner = new \Plinth\DeckCore\Core\Report\ReportEndpointRunner(['key' => 'report.summary']);
    $summaryRunner->withMaskingGovernance($summaryGovernance, function () {
        return ['analyst'];
    });
    $summaryResult = $summaryRunner->data($summaryModel, []);
    $test->trueValue(!array_key_exists('secret', $summaryResult['sum']), 'sum 汇总不得泄露 hidden 字段');
    $test->same('138****8000', $summaryResult['sum']['phone'], 'sum 汇总必须应用 masked 字段治理');
    $test->trueValue(
        !array_key_exists('secret', $summaryResult['totals'][0]),
        'totals 汇总不得泄露 hidden 字段'
    );
    $test->same('139****9000', $summaryResult['totals'][0]['phone'], 'totals 汇总必须应用 masked 字段治理');
    $test->trueValue(
        !array_key_exists('secret', $summaryResult['summary']),
        'summary 汇总不得泄露 hidden 字段'
    );
    $test->same('137****7000', $summaryResult['summary']['phone'], 'summary 汇总必须应用 masked 字段治理');
    }

    // ReportQueryCache：内存命中、权限隔离、refresh/bypass、PSR-16、callable 与 TTL。
    $cacheCalls = 0;
    $resolver = function () use (&$cacheCalls) {
        $cacheCalls++;
        return ['rows' => [['id' => $cacheCalls]]];
    };
    $cache = new \Plinth\DeckCore\Core\Report\ReportQueryCache(null, 45);
    $sql = 'select * from report_events where tenant_id = ?';
    $firstResult = $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver);
    $secondResult = $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver);
    $test->same(1, $cacheCalls, '相同 SQL、绑定与 dataScope 应命中内存缓存');
    $test->same($firstResult, $secondResult, '缓存命中应返回同一报表结果');
    $cache->remember($sql, ['t1'], ['tenant' => 't2'], $resolver);
    $test->same(2, $cacheCalls, '不同 dataScope 不应共享缓存');
    $refreshed = $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver, ['refresh' => true]);
    $test->same(3, $cacheCalls, 'refresh 应绕过读取并重新查询');
    $afterRefresh = $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver);
    $test->same($refreshed, $afterRefresh, 'refresh 结果应写回缓存');
    $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver, ['bypass_cache' => true]);
    $test->same(4, $cacheCalls, 'bypass_cache 应直接执行 resolver');
    $afterBypass = $cache->remember($sql, ['t1'], ['tenant' => 't1'], $resolver);
    $test->same($refreshed, $afterBypass, 'bypass_cache 不应覆盖旧缓存');
    $test->same(
        $cache->cacheKey($sql, ['t1'], ['tenant' => 't1']),
        $cache->cacheKey($sql, ['t1'], ['tenant' => 't1']),
        '缓存键必须稳定'
    );
    $test->same(
        $cache->cacheKey('select 1', ['a' => 1, 'b' => 2], ['region' => 'cn', 'tenant' => 't1']),
        $cache->cacheKey('select 1', ['b' => 2, 'a' => 1], ['tenant' => 't1', 'region' => 'cn']),
        '关联数组顺序不应改变缓存键'
    );
    $psr16Key = $cache->cacheKey($sql, ['t1'], ['tenant' => 't1']);
    $test->trueValue(
        (bool)preg_match('/^[A-Za-z0-9_.]+$/', $psr16Key),
        'PSR-16 缓存键只能包含字母、数字、下划线和点'
    );
    $test->trueValue(strpos($psr16Key, 'deckcore.report.result.v1.') === 0, 'PSR-16 缓存键应使用点分前缀');
    $test->trueValue(strpos($psr16Key, ':') === false, 'PSR-16 缓存键不得包含冒号');

    $psrStore = new ReportEngineTestPsr16Store();
    $psrWriter = new \Plinth\DeckCore\Core\Report\ReportQueryCache($psrStore, 45);
    $psrWriter->put('select 9', [9], ['tenant' => 't2'], ['ok' => true]);
    $psrReader = new \Plinth\DeckCore\Core\Report\ReportQueryCache($psrStore, 45);
    $psrFound = false;
    $psrValue = $psrReader->get('select 9', [9], ['tenant' => 't2'], $psrFound);
    $test->trueValue($psrFound && $psrValue === ['ok' => true], 'PSR-16 形态存储应可跨实例命中');
    $test->same(1, count($psrStore->keys), 'PSR-16 写入应记录一个缓存键');
    $test->trueValue(
        (bool)preg_match('/^[A-Za-z0-9_.]+$/', $psrStore->keys[0]),
        '实际写入 PSR-16 存储的 key 必须符合规范'
    );

    $callableValues = [];
    $callableStore = function ($action, $key, $value = null, $ttl = null) use (&$callableValues) {
        if ($action === 'get') {
            return array_key_exists($key, $callableValues) ? $callableValues[$key] : null;
        }
        if ($action === 'set') {
            $callableValues[$key] = $value;
            return true;
        }
        if ($action === 'delete') {
            unset($callableValues[$key]);
            return true;
        }
        return false;
    };
    $callableCache = new \Plinth\DeckCore\Core\Report\ReportQueryCache($callableStore, 45);
    $callableCache->put('select 10', [], ['tenant' => 't3'], 'callable-value');
    $callableReader = new \Plinth\DeckCore\Core\Report\ReportQueryCache($callableStore, 45);
    $callableFound = false;
    $callableValue = $callableReader->get('select 10', [], ['tenant' => 't3'], $callableFound);
    $test->trueValue($callableFound && $callableValue === 'callable-value', 'callable 存储应可跨实例命中');

    $now = 1000.0;
    $ttlCache = new \Plinth\DeckCore\Core\Report\ReportQueryCache(null, 30, function () use (&$now) {
        return $now;
    });
    $ttlCache->put('select ttl', [], [], 'alive', 5);
    $ttlFound = false;
    $ttlCache->get('select ttl', [], [], $ttlFound);
    $test->trueValue($ttlFound, 'TTL 内应命中内存缓存');
    $now = 1005.1;
    $ttlCache->get('select ttl', [], [], $ttlFound);
    $test->trueValue(!$ttlFound, 'TTL 过期后应未命中');
    $ttlCache->put('select null', [], [], null, 10);
    $nullFound = false;
    $nullValue = $ttlCache->get('select null', [], [], $nullFound);
    $test->trueValue($nullFound && $nullValue === null, '缓存应能区分命中 null 与未命中');

    $lruNow = 2000.0;
    $lruCache = new \Plinth\DeckCore\Core\Report\ReportQueryCache(null, 60, function () use (&$lruNow) {
        return $lruNow;
    }, 2);
    $lruCache->put('select lru a', [], [], 'a');
    $lruCache->put('select lru b', [], [], 'b');
    $lruFound = false;
    $lruValue = $lruCache->get('select lru a', [], [], $lruFound);
    $test->trueValue($lruFound && $lruValue === 'a', 'LRU 读取应命中最近写入的 A');
    $lruCache->put('select lru c', [], [], 'c');
    $lruFound = false;
    $lruCache->get('select lru b', [], [], $lruFound);
    $test->trueValue(!$lruFound, '超过 maxEntries 时应淘汰最久未访问的 B');
    $lruFound = false;
    $lruValue = $lruCache->get('select lru a', [], [], $lruFound);
    $test->trueValue($lruFound && $lruValue === 'a', '被访问的 A 不应被淘汰');
    $lruFound = false;
    $lruValue = $lruCache->get('select lru c', [], [], $lruFound);
    $test->trueValue($lruFound && $lruValue === 'c', '新写入的 C 应保留在缓存中');

    $cleanupNow = 3000.0;
    $cleanupCache = new \Plinth\DeckCore\Core\Report\ReportQueryCache(null, 60, function () use (&$cleanupNow) {
        return $cleanupNow;
    }, 2);
    $cleanupCache->put('select expired', [], [], 'expired', 1);
    $cleanupNow = 3001.5;
    $cleanupCache->put('select fresh one', [], [], 'fresh-one');
    $cleanupCache->put('select fresh two', [], [], 'fresh-two');
    $expiredFound = false;
    $cleanupCache->get('select expired', [], [], $expiredFound);
    $test->trueValue(!$expiredFound, '写入前应清理过期条目，避免占用 maxEntries');

    echo 'PASS ReportEngineTest (' . $test->checks . " checks)\n";
} catch (\Throwable $error) {
    fwrite(STDERR, 'FAIL ReportEngineTest: ' . $error->getMessage() . "\n");
    fwrite(STDERR, $error->getFile() . ':' . $error->getLine() . "\n");
    exit(1);
}
