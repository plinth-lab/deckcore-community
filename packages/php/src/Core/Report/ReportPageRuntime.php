<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * Executes the framework-owned report lifecycle without depending on host HTTP APIs.
 *
 * Report Controllers/Handlers provide the model, compiled schema, request values and
 * small business hooks (result decoration and export audit). The runtime owns
 * the shared data/export contract, including the Excel-default format policy.
 */
class ReportPageRuntime
{
    private $runner;
    private $columnSelector;

    /**
     * @param ReportEndpointRunner $runner Configured query/transport runner.
     * @param callable|null $columnSelector Receives available and requested columns.
     */
    public function __construct(ReportEndpointRunner $runner, ?callable $columnSelector = null)
    {
        $this->runner = $runner;
        $this->columnSelector = $columnSelector ?: function (array $available, $requested) {
            return ReportExportColumns::select($available, $requested);
        };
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
        $format = ReportExportFormat::normalize(
            isset($params['__fd_export_format']) ? $params['__fd_export_format'] : null
        );

        if (isset($params['__fd_audit_only']) && (string)$params['__fd_audit_only'] === '1') {
            $rowCount = $this->auditRowCount($params);
            $limit = (int)$config->exportRowLimit();
            if ($limit > 0 && $rowCount > $limit) {
                throw new ReportExportLimitExceeded($limit);
            }
            $result = ['rows' => [], 'rowCount' => $rowCount];
            if ($auditHook) {
                call_user_func($auditHook, $model, $params, $result);
            }
            return [
                'audited' => true,
                'rowCount' => $rowCount,
            ];
        }

        $result = $this->runner->rows($model, $params);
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
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : [];

        if ($format === 'csv') {
            return [
                'format' => 'csv',
                'fileName' => ReportCsvExporter::fileName($title),
                'content' => ReportCsvExporter::encode($rows, $columns),
                'mime' => 'text/csv; charset=UTF-8',
            ];
        }

        return [
            'format' => 'excel',
            'fileName' => ReportExcelExporter::fileName($title),
            'content' => ReportExcelExporter::encode($rows, $columns),
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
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
