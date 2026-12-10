<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Security\DataMaskingGovernance;

/**
 * Executes the framework-owned report lifecycle without depending on host HTTP APIs.
 *
 * Report Controllers/Handlers provide the model, compiled schema, request values and
 * small business hooks (result decoration and export audit). The runtime owns
 * the shared data/export contract, including the Excel-default format policy and
 * optional export quota/watermark governance.
 */
class ReportPageRuntime
{
    private $runner;
    private $columnSelector;
    /** @var DataMaskingGovernance|null */
    private $maskingGovernance;
    /** @var callable|null */
    private $exportUsageResolver;
    /** @var callable|null */
    private $operatorResolver;
    /** @var callable|null */
    private $exportQuotaRecorder;
    /** @var callable|null */
    private $quotaReserver;
    /** @var string|null */
    private $quotaLedgerDir;

    /**
     * @param ReportEndpointRunner $runner Configured query/transport runner.
     * @param callable|null $columnSelector Receives available and requested columns.
     * @param DataMaskingGovernance|null $maskingGovernance Optional export governance.
     * @param callable|null $exportQuotaRecorder Receives a successful-export usage event.
     * @param callable|null $quotaReserver Atomic distributed quota reservation callback.
     * @param string|null $quotaLedgerDir Optional directory for the file-backed quota ledger.
     */
    public function __construct(
        ReportEndpointRunner $runner,
        ?callable $columnSelector = null,
        ?DataMaskingGovernance $maskingGovernance = null,
        ?callable $exportQuotaRecorder = null,
        ?callable $quotaReserver = null,
        $quotaLedgerDir = null
    ) {
        $this->runner = $runner;
        $this->columnSelector = $columnSelector ?: function (array $available, $requested) {
            return ReportExportColumns::select($available, $requested);
        };
        $this->maskingGovernance = $maskingGovernance;
        $this->exportUsageResolver = null;
        $this->operatorResolver = null;
        $this->exportQuotaRecorder = $exportQuotaRecorder;
        $this->quotaReserver = $quotaReserver;
        $this->quotaLedgerDir = $quotaLedgerDir === null ? null : trim((string) $quotaLedgerDir);
    }

    /**
     * Replace or clear export quota and watermark governance without changing
     * the existing constructor contract used by host applications.
     *
     * @param DataMaskingGovernance|null $governance
     * @return $this
     */
    public function setMaskingGovernance(?DataMaskingGovernance $governance)
    {
        $this->maskingGovernance = $governance;
        return $this;
    }

    /**
     * Fluent alias for hosts that prefer the runner's with* configuration style.
     *
     * @param DataMaskingGovernance|null $governance
     * @return $this
     */
    public function withMaskingGovernance(?DataMaskingGovernance $governance)
    {
        return $this->setMaskingGovernance($governance);
    }

    /**
     * Configure trusted server-side export governance identity resolvers.
     *
     * Both resolvers receive request params and report schema only to allow
     * host-side lookup; their return values are treated as authoritative. Raw
     * request keys such as __fd_export_usage and __fd_operator_context are never
     * read because clients could otherwise bypass quotas or forge watermarks.
     * When a resolver is omitted, export usage/operator identity is read from
     * CurrentSubject (including its host-populated raw metadata).
     *
     * @param callable|null $usageResolver
     * @param callable|null $operatorResolver
     * @return $this
     */
    public function withExportGovernanceResolvers(
        ?callable $usageResolver = null,
        ?callable $operatorResolver = null
    ) {
        $this->exportUsageResolver = $usageResolver;
        $this->operatorResolver = $operatorResolver;
        return $this;
    }

    /**
     * Configure a host-side success-event recorder for exported downloads.
     *
     * The recorder receives an event array as its first argument containing
     * subject_key, date, exports_today, rows_today, exports_delta and
     * rows_delta, followed by the request params and report schema. Quota
     * enforcement is performed separately by the atomic pre-export reservation,
     * so this recorder is for auditing/integrations, not quota correctness.
     *
     * @param callable|null $recorder
     * @return $this
     */
    public function withExportQuotaRecorder(?callable $recorder)
    {
        $this->exportQuotaRecorder = $recorder;
        return $this;
    }

    /** @param callable|null $recorder @return $this */
    public function setExportQuotaRecorder(?callable $recorder)
    {
        return $this->withExportQuotaRecorder($recorder);
    }

    /**
     * Configure an atomic distributed quota reservation callback.
     *
     * The callback receives one request array and must return:
     * ['allowed' => bool, 'release' => callable] for an allowed reservation,
     * or ['allowed' => false, 'reasons' => string[]] when quota is exhausted.
     * The release callback is invoked only when export generation fails.
     *
     * @param callable|null $quotaReserver
     * @return $this
     */
    public function withQuotaReserver(?callable $quotaReserver)
    {
        $this->quotaReserver = $quotaReserver;
        return $this;
    }

    /** @param callable|null $quotaReserver @return $this */
    public function setQuotaReserver(?callable $quotaReserver)
    {
        return $this->withQuotaReserver($quotaReserver);
    }

    /** @param callable|null $quotaReserver @return $this */
    public function withExportQuotaReserver(?callable $quotaReserver)
    {
        return $this->withQuotaReserver($quotaReserver);
    }

    /** @param callable|null $quotaReserver @return $this */
    public function setExportQuotaReserver(?callable $quotaReserver)
    {
        return $this->withQuotaReserver($quotaReserver);
    }

    /**
     * Override the directory used by the flock-backed file quota ledger.
     *
     * @param string|null $directory
     * @return $this
     */
    public function withQuotaLedgerDir($directory)
    {
        $this->quotaLedgerDir = $directory === null ? null : trim((string) $directory);
        return $this;
    }

    /** @param string|null $directory @return $this */
    public function setQuotaLedgerDir($directory)
    {
        return $this->withQuotaLedgerDir($directory);
    }

    /**
     * Execute one report data request.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Normalized request values.
     * @param callable|null $resultDecorator Optional business result decoration.
     * @return mixed Array result or chunked response object.
     */
    public function data($model, array $params, ?callable $resultDecorator = null)
    {
        return $this->runner->data($model, $params, $resultDecorator);
    }

    /**
     * Execute a report export and return a transport-neutral download specification.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $schema Compiled server-side report schema.
     * @param array $requestParams Request values after server defaults are merged.
     * @param mixed $config ReportConfigBuilder-compatible object.
     * @param callable|null $auditHook Receives model, params and complete result.
     * @return array Download specification or audit result.
     */
    public function export($model, array $schema, array $requestParams, $config, ?callable $auditHook = null)
    {
        $params = $this->runner->exportParams($requestParams);
        $this->stripClientExportGovernanceParams($params);
        $format = ReportExportFormat::normalize(
            isset($params['__fd_export_format']) ? $params['__fd_export_format'] : null
        );

        if (isset($params['__fd_audit_only']) && (string)$params['__fd_audit_only'] === '1') {
            $rowCount = $this->auditRowCount($params);
            $this->enforceConfiguredExportRowLimit($rowCount, $config);
            $this->enforceExportQuota($params, $rowCount, $schema);
            $result = ['rows' => [], 'rowCount' => $rowCount];
            if ($auditHook) {
                call_user_func($auditHook, $model, $params, $result);
            }
            return $this->attachWatermark([
                'audited' => true,
                'rowCount' => $rowCount,
            ], $schema, $params, $config);
        }

        $result = $this->runner->rows($model, $params);
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : [];
        $rowCount = count($rows);
        // Actual result rows are authoritative; a client-supplied count must not
        // lower the number used for export limits, audits, or quota checks.
        $params['__fd_export_row_count'] = $rowCount;
        $this->enforceConfiguredExportRowLimit($rowCount, $config);
        // Reserve before audit or file serialization so concurrent PHP-FPM
        // requests cannot both pass the daily quota check.
        $reservation = $this->reserveExportQuota($params, $rowCount, $schema);
        try {
            if ($auditHook) {
                call_user_func($auditHook, $model, $params, $result);
            }

            $availableColumns = isset($result['columns']) && is_array($result['columns'])
                ? $result['columns']
                : [];
            $requestedColumns = isset($params['__fd_export_columns'])
                ? $params['__fd_export_columns']
                : [];
            $columns = call_user_func($this->columnSelector, $availableColumns, $requestedColumns);
            $title = (string)$config->title();

            if ($format === 'csv') {
                $download = [
                    'format' => 'csv',
                    'fileName' => ReportCsvExporter::fileName($title),
                    'content' => ReportCsvExporter::encode($rows, $columns),
                    'mime' => 'text/csv; charset=UTF-8',
                ];
            } else {
                $download = [
                    'format' => 'excel',
                    'fileName' => ReportExcelExporter::fileName($title),
                    'content' => ReportExcelExporter::encode($rows, $columns),
                    'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ];
            }
            $download = $this->attachWatermark($download, $schema, $params, $config);
            $this->recordSuccessfulExport($params, $schema, $rowCount, $reservation);
            return $download;
        } catch (\Throwable $exception) {
            $this->releaseQuotaReservation($reservation, $exception);
            throw $exception;
        }
    }

    /** Reject an oversized export before audit or file serialization. */
    private function enforceConfiguredExportRowLimit($rowCount, $config)
    {
        $limit = (int)$config->exportRowLimit();
        if ($limit > 0 && $rowCount > $limit) {
            throw new ReportExportLimitExceeded($limit);
        }
    }

    /** Enforce governance limits for non-downloading audit-only requests. */
    private function enforceExportQuota(array $params, $rowCount, array $schema)
    {
        if ($this->maskingGovernance === null) {
            return;
        }
        $decision = $this->maskingGovernance->checkExportQuota(
            $rowCount,
            $this->exportUsage($params, $schema)
        );
        if (!empty($decision['allowed'])) {
            return;
        }
        throw $this->exportQuotaException(
            isset($decision['reasons']) ? $decision['reasons'] : [],
            $rowCount
        );
    }

    /**
     * Read trusted current usage without accepting client-controlled metadata.
     * Limits must come from the server-side governance configuration.
     *
     * @param array $params
     * @param array $schema
     * @return array{exports_today:int,rows_today:int}
     */
    private function exportUsage(array $params, array $schema)
    {
        $usage = [];
        if ($this->exportUsageResolver !== null) {
            $usage = $this->normalizeGovernanceArray(
                call_user_func($this->exportUsageResolver, $params, $schema)
            );
        } else {
            $subject = CurrentSubject::get();
            $raw = isset($subject['raw']) && is_array($subject['raw']) ? $subject['raw'] : [];
            foreach (['export_usage', 'exportUsage'] as $key) {
                $source = array_key_exists($key, $subject) ? $subject : $raw;
                if (array_key_exists($key, $source)) {
                    $usage = $this->normalizeGovernanceArray($source[$key]);
                    break;
                }
            }
        }
        return [
            'exports_today' => isset($usage['exports_today'])
                ? max(0, (int)$usage['exports_today'])
                : 0,
            'rows_today' => isset($usage['rows_today'])
                ? max(0, (int)$usage['rows_today'])
                : 0,
        ];
    }

    /**
     * Atomically reserve one day's export slot and row budget before serialization.
     *
     * @param array $params
     * @param int $rowCount
     * @param array $schema
     * @return array
     */
    private function reserveExportQuota(array $params, $rowCount, array $schema)
    {
        if ($this->maskingGovernance === null) {
            return [
                'allowed' => true,
                'release' => null,
                'usage' => null,
            ];
        }

        $rowCount = max(0, (int)$rowCount);
        $scope = $this->exportUsageScope();
        $date = gmdate('Y-m-d');
        $usage = $this->exportUsage($params, $schema);
        $precheck = $this->maskingGovernance->checkExportQuota($rowCount, $usage);
        if (empty($precheck['allowed'])) {
            throw $this->exportQuotaException(
                isset($precheck['reasons']) ? $precheck['reasons'] : [],
                $rowCount
            );
        }

        $request = [
            'scope_key' => $scope,
            'date' => $date,
            'row_count' => $rowCount,
            'rows' => $rowCount,
            'usage' => $usage,
            'params' => $params,
            'schema' => $schema,
        ];
        if ($this->quotaReserver !== null) {
            return $this->reserveExternalQuota($request);
        }
        return $this->reserveFileQuota($request);
    }

    /**
     * Delegate reservation to a host-provided distributed atomic store.
     *
     * @param array $request
     * @return array
     */
    private function reserveExternalQuota(array $request)
    {
        $decision = call_user_func($this->quotaReserver, $request);
        if (!is_array($decision)) {
            throw new \RuntimeException('导出配额预留器必须返回数组');
        }
        if (empty($decision['allowed'])) {
            throw $this->exportQuotaException(
                isset($decision['reasons']) ? $decision['reasons'] : [],
                $request['row_count']
            );
        }
        $release = isset($decision['release']) ? $decision['release'] : null;
        if (!is_callable($release)) {
            throw new \RuntimeException('允许导出时，导出配额预留器必须返回 release callable');
        }
        return [
            'allowed' => true,
            'release' => $release,
            'usage' => $this->reservationUsage($decision, $request),
            'scope_key' => $request['scope_key'],
            'date' => $request['date'],
        ];
    }

    /**
     * Reserve against a flock()-serialized daily ledger shared by PHP-FPM workers.
     *
     * @param array $request
     * @return array
     */
    private function reserveFileQuota(array $request)
    {
        $scopeKey = (string)$request['scope_key'] . '|' . (string)$request['date'];
        $path = $this->quotaLedgerPath($scopeKey);
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('无法打开导出配额账本');
        }

        $locked = false;
        $allowed = false;
        $decision = ['allowed' => false, 'reasons' => []];
        $usage = $request['usage'];
        try {
            if (!@flock($handle, LOCK_EX)) {
                throw new \RuntimeException('无法锁定导出配额账本');
            }
            $locked = true;
            $state = $this->readQuotaLedger(
                $handle,
                (string)$request['scope_key'],
                (string)$request['date']
            );
            $usage = [
                'exports_today' => max(
                    $state['exports_today'],
                    (int)$request['usage']['exports_today']
                ),
                'rows_today' => max(
                    $state['rows_today'],
                    (int)$request['usage']['rows_today']
                ),
            ];
            $decision = $this->maskingGovernance->checkExportQuota(
                (int)$request['row_count'],
                $usage
            );
            if (!empty($decision['allowed'])) {
                $state['exports_today'] = $usage['exports_today'] + 1;
                $state['rows_today'] = $usage['rows_today'] + (int)$request['row_count'];
                $this->writeQuotaLedger($handle, $state);
                $usage = [
                    'exports_today' => $state['exports_today'],
                    'rows_today' => $state['rows_today'],
                ];
                $allowed = true;
            }
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }

        if (!$allowed) {
            throw $this->exportQuotaException(
                isset($decision['reasons']) ? $decision['reasons'] : [],
                $request['row_count']
            );
        }

        $released = false;
        $release = function () use ($path, $scopeKey, $request, &$released) {
            if ($released) {
                return;
            }
            $released = true;
            $this->releaseFileQuota(
                $path,
                (string)$request['scope_key'],
                (string)$request['date'],
                (int)$request['row_count']
            );
        };
        return [
            'allowed' => true,
            'release' => $release,
            'usage' => $usage,
            'scope_key' => $request['scope_key'],
            'date' => $request['date'],
        ];
    }

    /**
     * Read and validate one ledger state while its exclusive lock is held.
     *
     * @param resource $handle
     * @param string $scopeKey
     * @param string $date
     * @return array<string,int|string>
     */
    private function readQuotaLedger($handle, $scopeKey, $date)
    {
        if (!rewind($handle)) {
            throw new \RuntimeException('无法读取导出配额账本');
        }
        $contents = stream_get_contents($handle);
        if ($contents === false) {
            throw new \RuntimeException('无法读取导出配额账本');
        }
        if (trim($contents) === '') {
            return [
                'scope_key' => $scopeKey,
                'date' => $date,
                'exports_today' => 0,
                'rows_today' => 0,
            ];
        }
        $decoded = json_decode($contents, true);
        if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('导出配额账本内容损坏，已拒绝导出');
        }
        if (!isset($decoded['scope_key'], $decoded['date'])
            || (string)$decoded['scope_key'] !== $scopeKey
            || (string)$decoded['date'] !== $date
        ) {
            return [
                'scope_key' => $scopeKey,
                'date' => $date,
                'exports_today' => 0,
                'rows_today' => 0,
            ];
        }
        return [
            'scope_key' => $scopeKey,
            'date' => $date,
            'exports_today' => isset($decoded['exports_today'])
                ? max(0, (int)$decoded['exports_today'])
                : 0,
            'rows_today' => isset($decoded['rows_today'])
                ? max(0, (int)$decoded['rows_today'])
                : 0,
        ];
    }

    /**
     * Flush one ledger state without releasing the caller's exclusive lock.
     *
     * @param resource $handle
     * @param array $state
     * @return void
     */
    private function writeQuotaLedger($handle, array $state)
    {
        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES);
        if ($encoded === false || !rewind($handle) || !ftruncate($handle, 0)) {
            throw new \RuntimeException('无法写入导出配额账本');
        }
        $length = strlen($encoded);
        $written = 0;
        while ($written < $length) {
            $chunk = fwrite($handle, substr($encoded, $written));
            if ($chunk === false || $chunk === 0) {
                throw new \RuntimeException('无法写入导出配额账本');
            }
            $written += $chunk;
        }
        if (!fflush($handle)) {
            throw new \RuntimeException('无法刷新导出配额账本');
        }
    }

    /**
     * Release one failed reservation under the same daily ledger lock.
     *
     * @param string $path
     * @param string $scope
     * @param string $date
     * @param int $rowCount
     * @return void
     */
    private function releaseFileQuota($path, $scope, $date, $rowCount)
    {
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('无法打开导出配额账本以释放预留');
        }
        $locked = false;
        try {
            if (!@flock($handle, LOCK_EX)) {
                throw new \RuntimeException('无法锁定导出配额账本以释放预留');
            }
            $locked = true;
            $state = $this->readQuotaLedger($handle, $scope, $date);
            $state['exports_today'] = max(0, $state['exports_today'] - 1);
            $state['rows_today'] = max(0, $state['rows_today'] - max(0, (int)$rowCount));
            $this->writeQuotaLedger($handle, $state);
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    /**
     * Build the configured quota ledger path and ensure its directory exists.
     *
     * @param string $scopeKey
     * @return string
     */
    private function quotaLedgerPath($scopeKey)
    {
        $directory = $this->quotaLedgerDir;
        if ($directory === null || $directory === '') {
            $directory = sys_get_temp_dir();
        }
        $directory = rtrim((string)$directory, '/\\');
        if ($directory === '') {
            $directory = DIRECTORY_SEPARATOR;
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建导出配额账本目录');
        }
        if (!is_writable($directory)) {
            throw new \RuntimeException('导出配额账本目录不可写');
        }
        return $directory . DIRECTORY_SEPARATOR
            . 'deckcore-export-quota-' . sha1((string)$scopeKey) . '.json';
    }

    /**
     * Normalize usage returned by an injected reservation callback.
     *
     * @param array $decision
     * @param array $request
     * @return array{exports_today:int,rows_today:int}
     */
    private function reservationUsage(array $decision, array $request)
    {
        $usage = isset($decision['usage']) && is_array($decision['usage'])
            ? $decision['usage']
            : $decision;
        return [
            'exports_today' => isset($usage['exports_today'])
                ? max(0, (int)$usage['exports_today'])
                : (int)$request['usage']['exports_today'] + 1,
            'rows_today' => isset($usage['rows_today'])
                ? max(0, (int)$usage['rows_today'])
                : (int)$request['usage']['rows_today'] + (int)$request['row_count'],
        ];
    }

    /**
     * Release a failed export reservation without hiding the export failure.
     *
     * @param array $reservation
     * @param \Throwable $exportException
     * @return void
     */
    private function releaseQuotaReservation(array $reservation, \Throwable $exportException)
    {
        if (!isset($reservation['release']) || !is_callable($reservation['release'])) {
            return;
        }
        try {
            call_user_func($reservation['release']);
        } catch (\Throwable $releaseException) {
            throw new \RuntimeException(
                '导出失败且配额预留释放失败: ' . $releaseException->getMessage(),
                0,
                $exportException
            );
        }
    }

    /**
     * Record a successful download for integrations and audit consumers.
     *
     * @param array $params
     * @param array $schema
     * @param int $rowCount
     * @param array $reservation
     * @return void
     */
    private function recordSuccessfulExport(array $params, array $schema, $rowCount, array $reservation)
    {
        if ($this->maskingGovernance === null || $this->exportQuotaRecorder === null) {
            return;
        }
        $scope = isset($reservation['scope_key'])
            ? (string)$reservation['scope_key']
            : $this->exportUsageScope();
        $date = isset($reservation['date'])
            ? (string)$reservation['date']
            : gmdate('Y-m-d');
        $usage = isset($reservation['usage']) && is_array($reservation['usage'])
            ? $reservation['usage']
            : [];
        $event = [
            'subject_key' => $scope,
            'date' => $date,
            'exports_today' => isset($usage['exports_today'])
                ? max(0, (int)$usage['exports_today'])
                : 1,
            'rows_today' => isset($usage['rows_today'])
                ? max(0, (int)$usage['rows_today'])
                : max(0, (int)$rowCount),
            'exports_delta' => 1,
            'rows_delta' => max(0, (int)$rowCount),
        ];
        try {
            call_user_func($this->exportQuotaRecorder, $event, $params, $schema);
        } catch (\Throwable $exception) {
            throw new \RuntimeException(
                '导出配额持久化记录失败: ' . $exception->getMessage(),
                0,
                $exception
            );
        }
    }

    /**
     * Build the stable quota error returned by every enforcement path.
     *
     * @param mixed $reasons
     * @param int $rowCount
     * @return DeckCoreApiException
     */
    private function exportQuotaException($reasons, $rowCount)
    {
        if (is_string($reasons) && $reasons !== '') {
            $reasons = [$reasons];
        } elseif (!is_array($reasons)) {
            $reasons = [];
        }
        return new DeckCoreApiException(
            'REPORT_EXPORT_QUOTA_EXCEEDED',
            '报表导出超过安全配额，请缩小筛选范围或稍后重试',
            429,
            [
                'requestedRows' => max(0, (int)$rowCount),
                'reasons' => array_values($reasons),
            ],
            true
        );
    }

    private function exportUsageScope()
    {
        $subject = CurrentSubject::get();
        $raw = isset($subject['raw']) && is_array($subject['raw']) ? $subject['raw'] : [];
        $tenantId = $this->firstText([
            isset($subject['tenant_id']) ? $subject['tenant_id'] : null,
            isset($subject['tenantId']) ? $subject['tenantId'] : null,
            isset($raw['tenant_id']) ? $raw['tenant_id'] : null,
            isset($raw['tenantId']) ? $raw['tenantId'] : null,
        ]);
        $identity = $this->firstText([
            isset($subject['subjectKey']) ? $subject['subjectKey'] : null,
            isset($subject['userName']) ? $subject['userName'] : null,
            isset($subject['uid']) ? $subject['uid'] : null,
            isset($subject['user_id']) ? $subject['user_id'] : null,
            isset($subject['id']) ? $subject['id'] : null,
            isset($raw['uid']) ? $raw['uid'] : null,
            isset($raw['user_id']) ? $raw['user_id'] : null,
            isset($raw['id']) ? $raw['id'] : null,
        ]);
        if ($identity === '') {
            $identity = 'anonymous';
        }
        return ($tenantId !== '' ? $tenantId : 'default') . ':' . $identity;
    }

    /**
     * Attach an HMAC watermark only when the host supplied an operator context
     * and the governance instance owns a non-empty server-side secret.
     *
     * @param array $download
     * @param array $schema
     * @param array $params
     * @param mixed $config
     * @return array
     */
    private function attachWatermark(array $download, array $schema, array $params, $config)
    {
        $payload = $this->watermarkPayload($schema, $params, $config);
        if ($payload !== null) {
            $download['watermark'] = $payload;
        }
        return $download;
    }

    /** @return array|null */
    private function watermarkPayload(array $schema, array $params, $config)
    {
        if ($this->maskingGovernance === null) {
            return null;
        }
        $context = $this->operatorContext($params, $schema);
        if ($context === null) {
            return null;
        }
        $reportKey = $this->reportKey($schema, $config);
        if ($reportKey === '') {
            return null;
        }
        try {
            return $this->maskingGovernance->buildWatermarkPayload(
                $context['operator'],
                $context['uid'],
                $context['ip'],
                $reportKey,
                $context['timestamp']
            );
        } catch (\InvalidArgumentException $error) {
            // An unconfigured watermark secret intentionally leaves ordinary
            // exports unchanged; hosts opt in through governance options.
            return null;
        }
    }

    /** @return array|null */
    private function operatorContext(array $params, array $schema)
    {
        $context = $this->operatorResolver !== null
            ? call_user_func($this->operatorResolver, $params, $schema)
            : CurrentSubject::get();
        if (is_string($context)) {
            $context = ['operator' => $context];
        }
        if (!is_array($context)) {
            return null;
        }

        $raw = isset($context['raw']) && is_array($context['raw']) ? $context['raw'] : [];
        $operator = $this->firstText([
            isset($context['operator']) ? $context['operator'] : null,
            isset($context['operator_name']) ? $context['operator_name'] : null,
            isset($context['userName']) ? $context['userName'] : null,
            isset($context['aucUsername']) ? $context['aucUsername'] : null,
            isset($context['subjectKey']) ? $context['subjectKey'] : null,
            isset($raw['name']) ? $raw['name'] : null,
            isset($raw['nickname']) ? $raw['nickname'] : null,
            isset($raw['display_name']) ? $raw['display_name'] : null,
        ]);
        if ($operator === '') {
            return null;
        }
        $uid = $this->firstText([
            isset($context['uid']) ? $context['uid'] : null,
            isset($context['user_id']) ? $context['user_id'] : null,
            isset($context['id']) ? $context['id'] : null,
            isset($raw['id']) ? $raw['id'] : null,
            isset($raw['user_id']) ? $raw['user_id'] : null,
            isset($raw['uid']) ? $raw['uid'] : null,
            isset($context['subjectKey']) ? $context['subjectKey'] : null,
        ]);
        $ip = $this->firstText([
            isset($context['ip']) ? $context['ip'] : null,
            isset($context['client_ip']) ? $context['client_ip'] : null,
            isset($raw['ip']) ? $raw['ip'] : null,
            isset($raw['client_ip']) ? $raw['client_ip'] : null,
            isset($raw['remote_addr']) ? $raw['remote_addr'] : null,
        ]);
        $timestamp = null;
        if (isset($context['timestamp']) && is_scalar($context['timestamp'])) {
            $timestamp = $context['timestamp'];
        }
        return [
            'operator' => $operator,
            'uid' => $uid,
            'ip' => $ip,
            'timestamp' => $timestamp,
        ];
    }

    /** @param mixed $value @return array */
    private function normalizeGovernanceArray($value)
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($value) ? $value : [];
    }

    /**
     * Remove legacy/client governance metadata before it reaches models or audit
     * hooks. Trusted values must arrive through resolver callbacks or CurrentSubject.
     *
     * @param array $params
     * @return void
     */
    private function stripClientExportGovernanceParams(array &$params)
    {
        foreach ([
            '__fd_export_usage',
            'export_usage',
            '__fd_export_context',
            'export_context',
            '__fd_operator_context',
            'operator_context',
            '__fd_export_operator',
            '__fd_operator',
            '__fd_uid',
            '__fd_ip',
            '__fd_export_timestamp',
        ] as $key) {
            unset($params[$key]);
        }
    }

    private function reportKey(array $schema, $config)
    {
        if (is_object($config) && is_callable([$config, 'key'])) {
            $key = trim((string)$config->key());
            if ($key !== '') {
                return $key;
            }
        }
        foreach (['key', 'report_key', 'reportKey'] as $field) {
            if (isset($schema[$field]) && is_scalar($schema[$field])) {
                $value = trim((string)$schema[$field]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    /** @param array $values @return string */
    private function firstText(array $values)
    {
        foreach ($values as $value) {
            if (is_scalar($value) && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        return '';
    }

    private function auditRowCount(array $params)
    {
        $rawRowCount = isset($params['__fd_export_row_count']) ? $params['__fd_export_row_count'] : null;
        if (!is_scalar($rawRowCount) || !preg_match('/^\d+$/', (string)$rawRowCount)) {
            throw DeckCoreApiException::validation('导出行数不正确', [
                '__fd_export_row_count' => ['导出行数不正确'],
            ]);
        }
        return (int)$rawRowCount;
    }
}
