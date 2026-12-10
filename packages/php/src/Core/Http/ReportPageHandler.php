<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\FieldConfig\OptionVersionEnvelope;
use Plinth\DeckCore\Core\Report\ReportConfigBuilder;
use Plinth\DeckCore\Core\Report\ReportEndpointRunner;
use Plinth\DeckCore\Core\Report\ReportPageRuntime;
use Plinth\DeckCore\Core\Report\ReportRequestPolicy;
use Plinth\DeckCore\Core\Response\ChunkedNdjsonEncoder;

/**
 * Framework-agnostic HTTP handler for DeckCore report pages.
 *
 * Bridges RequestContext / ResponseSpec with Core\Report\ReportPageRuntime,
 * Core\Report\ReportEndpointRunner, and ChunkedNdjsonEncoder so ThinkPHP 8,
 * Laravel, PSR-7, or standalone hosts can mount full report pages (schema,
 * JSON/NDJSON data, CSV/Excel export, fieldOptions) without TP5 controllers.
 */
class ReportPageHandler
{
    /** @var array */
    private $spec;
    /** @var ApiEndpointExecutor */
    private $executor;

    /**
     * @param array $spec Report handler specification:
     *   - schema (callable|array): Returns compiled schema array or object with toArray()
     *   - model (callable|object): Returns report model exposing reportRows()
     *   - config (callable|ReportConfigBuilder): Returns ReportConfigBuilder
     *   - paramsNormalizer (callable|null): Optional fn(array $rawParams, array $schema): array
     *   - validator (callable|null): Optional fn(array $params, array $schema): void
     *   - resultDecorator (callable|null): Optional fn(array $result): array
     *   - columnSelector (callable|null): Optional fn(array $available, $requested): array
     *   - auditHook (callable|null): Optional fn($model, array $params, array $result): void
     *   - exportEnabled (callable|bool): Whether export is allowed (default true)
     *   - fieldOptionsResolver (callable|null): Optional fn(array $params): array|ResponseSpec
     *   - apiOptions (array): ApiEndpointExecutor options
     * @param ApiEndpointExecutor|null $executor
     */
    public function __construct(array $spec, ?ApiEndpointExecutor $executor = null)
    {
        if (!isset($spec['schema']) || !isset($spec['model']) || !isset($spec['config'])) {
            throw new \InvalidArgumentException('ReportPageHandler requires schema, model, and config.');
        }
        $this->spec = $spec;
        $this->executor = $executor !== null ? $executor : new ApiEndpointExecutor();
    }

    /**
     * Register standard report routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix Route prefix, e.g. '/api/flowdesk/report/revenue'
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix)
    {
        $base = rtrim((string)$prefix, '/');
        $self = $this;

        $dispatcher->add('GET', $base . '/schema', function (RequestContext $req) use ($self) {
            return $self->schema($req);
        });
        $dispatcher->add(['GET', 'POST'], $base . '/data', function (RequestContext $req) use ($self) {
            return $self->data($req);
        });
        $dispatcher->add(['GET', 'POST'], $base . '/export', function (RequestContext $req) use ($self) {
            return $self->export($req);
        });
        $dispatcher->add(['GET', 'POST'], $base . '/fieldOptions', function (RequestContext $req) use ($self) {
            return $self->fieldOptions($req);
        });
    }

    public function schema(RequestContext $request)
    {
        return $this->executor->run(function () {
            return ['schema' => $this->resolveSchema()];
        }, $this->apiOptions($request));
    }

    public function data(RequestContext $request)
    {
        return $this->executor->run(function () use ($request) {
            $schema = $this->resolveSchema();
            $params = $this->normalizeParams($request->all(), $schema);
            $config = $this->resolveConfig();
            $this->validateDateSpan($params, $schema, $config);
            $decorator = isset($this->spec['resultDecorator']) && is_callable($this->spec['resultDecorator'])
                ? $this->spec['resultDecorator']
                : null;
            return $this->buildRuntime($schema, $config)->data($this->resolveModel(), $params, $decorator);
        }, $this->apiOptions($request));
    }

    public function export(RequestContext $request)
    {
        return $this->executor->run(
            function () use ($request) {
                if (!$this->isExportEnabled()) {
                    throw new DeckCoreApiException('PERMISSION_DENIED', '当前账号没有报表导出权限', 403);
                }
                $schema = $this->resolveSchema();
                $params = $this->normalizeParams($request->all(), $schema);
                $config = $this->resolveConfig();
                $this->validateDateSpan($params, $schema, $config);
                $auditHook = isset($this->spec['auditHook']) && is_callable($this->spec['auditHook'])
                    ? $this->spec['auditHook']
                    : null;
                $download = $this->buildRuntime($schema, $config)->export(
                    $this->resolveModel(),
                    $schema,
                    $params,
                    $config,
                    $auditHook
                );
                if (!empty($download['audited'])) {
                    return $download;
                }
                $fileName = str_replace(['"', "\r", "\n"], '', (string)$download['fileName']);
                return ResponseSpec::raw((string)$download['content'], 200, [
                    'Content-Type' => (string)$download['mime'],
                    'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                ]);
            },
            $this->apiOptions($request)
        );
    }

    public function fieldOptions(RequestContext $request)
    {
        $params = $request->all();
        return $this->executor->run(
            function () use ($params) {
                if (!isset($this->spec['fieldOptionsResolver']) || !is_callable($this->spec['fieldOptionsResolver'])) {
                    throw new DeckCoreApiException('NOT_IMPLEMENTED', '报表未配置字段选项解析器', 404);
                }
                $resolverParams = ResourcePageHandler::normalizeFieldOptionParams($params);
                return call_user_func($this->spec['fieldOptionsResolver'], $resolverParams);
            },
            $this->apiOptions($request),
            function (array $result) use ($params) {
                $envelope = OptionVersionEnvelope::make($result, $params);
                return $envelope === null
                    ? ApiEndpointExecutor::successJson($result)
                    : ResponseSpec::json($envelope);
            }
        );
    }

    private function resolveSchema()
    {
        $schema = is_callable($this->spec['schema']) ? call_user_func($this->spec['schema']) : $this->spec['schema'];
        if (is_object($schema) && is_callable([$schema, 'toArray'])) {
            $schema = $schema->toArray();
        }
        if (!is_array($schema)) {
            throw new \LogicException('DeckCore report schema must be an array or expose toArray().');
        }
        return $schema;
    }

    private function resolveModel()
    {
        return is_callable($this->spec['model']) ? call_user_func($this->spec['model']) : $this->spec['model'];
    }

    private function resolveConfig()
    {
        $config = is_callable($this->spec['config']) ? call_user_func($this->spec['config']) : $this->spec['config'];
        if (!$config instanceof ReportConfigBuilder) {
            throw new \LogicException('DeckCore report config must be a ReportConfigBuilder.');
        }
        return $config;
    }

    private function isExportEnabled()
    {
        $config = $this->resolveConfig();
        if (method_exists($config, 'exportEnabled') && !$config->exportEnabled()) {
            return false;
        }
        if (!array_key_exists('exportEnabled', $this->spec)) {
            return true;
        }
        return is_callable($this->spec['exportEnabled'])
            ? (bool)call_user_func($this->spec['exportEnabled'])
            : (bool)$this->spec['exportEnabled'];
    }

    private function normalizeParams(array $rawParams, array $schema)
    {
        if (isset($this->spec['paramsNormalizer']) && is_callable($this->spec['paramsNormalizer'])) {
            $normalized = call_user_func($this->spec['paramsNormalizer'], $rawParams, $schema);
            return is_array($normalized) ? $normalized : $rawParams;
        }
        return ReportRequestPolicy::mergeParams($rawParams, $schema);
    }

    /** Enforce the configured date span before the model is called. */
    private function validateDateSpan(array $params, array $schema, ReportConfigBuilder $config)
    {
        $modelConfig = $config->toModelConfig();
        if (!isset($modelConfig['max_date_span_days']) || (int)$modelConfig['max_date_span_days'] <= 0) {
            return;
        }
        ReportRequestPolicy::validateDateSpan($params, $schema, $modelConfig);
    }

    private function buildRuntime(array $schema, ?ReportConfigBuilder $config = null)
    {
        $config = $config !== null ? $config : $this->resolveConfig();
        $validator = isset($this->spec['validator']) && is_callable($this->spec['validator'])
            ? $this->spec['validator']
            : null;
        $columnSelector = isset($this->spec['columnSelector']) && is_callable($this->spec['columnSelector'])
            ? $this->spec['columnSelector']
            : null;
        // Always produce framework-agnostic ResponseSpec::stream() for chunked NDJSON inside ReportPageHandler.
        $runner = new ReportEndpointRunner(
            $schema,
            $validator,
            $config->dataChunkSize(),
            $config->exportRowLimit(),
            $config->dataRowLimit(),
            function (array $result, $chunkSize) {
                return ChunkedNdjsonEncoder::toResponseSpec($result, $chunkSize);
            }
        );
        return new ReportPageRuntime($runner, $columnSelector);
    }

    private function apiOptions(RequestContext $request)
    {
        $base = isset($this->spec['apiOptions']) && is_array($this->spec['apiOptions'])
            ? $this->spec['apiOptions']
            : [
                'fallbackCode' => 'FLOWDESK_REPORT_FAILED',
                'fallbackMessage' => '报表查询失败，请稍后重试',
                'timeoutMessage' => '查询超时，请缩小筛选范围后重试',
                'logPrefix' => 'DeckCore Report API',
            ];
        $base['requestUri'] = $request->path();
        return $base;
    }
}
