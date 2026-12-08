<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Response\ChunkedNdjsonEncoder;

/**
 * Runs one complete report query and selects JSON or NDJSON transport afterwards.
 */
class ReportEndpointRunner
{
    /** @var callable|null */
    private static $defaultChunkedResponseFactory = null;

    private $schema;
    private $validator;
    private $chunkSize;
    private $exportLimit;
    private $dataRowLimit;
    /** @var callable|null */
    private $chunkedResponseFactory;

    public function __construct(
        array $schema,
        ?callable $validator = null,
        $chunkSize = 0,
        $exportLimit = 0,
        $dataRowLimit = 0,
        ?callable $chunkedResponseFactory = null
    ) {
        $this->schema = $schema;
        $this->validator = $validator;
        $this->chunkSize = max(0, (int)$chunkSize);
        $this->exportLimit = max(0, (int)$exportLimit);
        $this->dataRowLimit = max(0, (int)$dataRowLimit);
        $this->chunkedResponseFactory = $chunkedResponseFactory;
    }

    /**
     * Configure a host-level factory for chunked NDJSON responses (e.g. TP5 ChunkedJsonResponse).
     * Pass null to revert to framework-agnostic ResponseSpec::stream().
     *
     * @param callable|null $factory
     * @return void
     */
    public static function setDefaultChunkedResponseFactory(?callable $factory)
    {
        self::$defaultChunkedResponseFactory = $factory;
    }

    /**
     * Executes reportRows exactly once, lets the Controller decorate its dynamic
     * columns, and only then selects JSON or NDJSON transport.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Normalized request values.
     * @param callable|null $resultDecorator Receives and returns the complete result array.
     * @return mixed Complete result array or chunked response object.
     */
    public function data($model, array $params, ?callable $resultDecorator = null)
    {
        $params = $this->prepare($params);
        $params['__fd_all_rows'] = 1;
        unset($params['__fd_report_row_limit']);
        if ($this->dataRowLimit > 0) {
            $params['__fd_report_row_limit'] = $this->dataRowLimit;
        }
        $result = $this->rows($model, $params);
        if ($resultDecorator) {
            $result = call_user_func($resultDecorator, $result);
            if (!is_array($result)) {
                throw new \LogicException('DeckCore report result decorator must return an array.');
            }
        }
        // Query text is model-internal diagnostic context, not client metadata.
        // Remove only the top-level plan; a declared business column may be named sql.
        unset($result['sql']);
        if ($this->chunkSize > 0 && !empty($params['__fd_chunked'])) {
            $factory = $this->chunkedResponseFactory !== null
                ? $this->chunkedResponseFactory
                : self::$defaultChunkedResponseFactory;
            if ($factory !== null) {
                return call_user_func($factory, $result, $this->chunkSize);
            }
            return ChunkedNdjsonEncoder::toResponseSpec($result, $this->chunkSize);
        }
        return $result;
    }

    /** Applies the same validation/filter contract and only adds a bound when explicitly configured. */
    public function exportParams(array $params)
    {
        $params = $this->prepare($params);
        ReportRequestPolicy::validateExportConditions($params, $this->schema);
        $params['__fd_report_export'] = 1;
        $params['__fd_all_rows'] = 1;
        unset($params['page'], $params['pageSize'], $params['__fd_export_limit']);
        if ($this->exportLimit > 0) {
            $params['page'] = 1;
            $params['pageSize'] = $this->exportLimit;
            $params['__fd_export_limit'] = $this->exportLimit;
        }
        return $params;
    }

    /**
     * Execute the report model through the shared DeckCore model contract.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Prepared report request values.
     * @return array
     */
    public function rows($model, array $params)
    {
        if (!is_object($model) || !is_callable([$model, 'reportRows'])) {
            throw new \LogicException('DeckCore report model must provide reportRows().');
        }
        $result = $model->reportRows($params);
        if (!is_array($result)) {
            throw new \LogicException('DeckCore reportRows() must return an array.');
        }
        return $result;
    }

    private function prepare(array $params)
    {
        $params['__fd_filter_schema'] = isset($this->schema['filters']) && is_array($this->schema['filters'])
            ? $this->schema['filters']
            : [];
        if ($this->validator) {
            call_user_func($this->validator, $params, $this->schema);
        }
        return $params;
    }
}
