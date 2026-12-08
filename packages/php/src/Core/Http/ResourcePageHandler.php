<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\FieldConfig\OptionVersionEnvelope;
use Plinth\DeckCore\Core\Resource\ResourcePageRuntime;

/**
 * Framework-agnostic HTTP handler for schema-backed DeckCore resource pages.
 *
 * Bridges RequestContext / ResponseSpec with Core\Resource\ResourcePageRuntime
 * and Core\Http\ApiEndpointExecutor so ThinkPHP 8, Laravel, PSR-7 (Slim /
 * Symfony / Mezzio), or standalone PHP hosts can mount standard CRUD/read
 * resource pages with zero framework-specific controller boilerplate.
 */
class ResourcePageHandler
{
    /** @var callable */
    private $runtimeFactory;
    /** @var ApiEndpointExecutor */
    private $executor;
    /** @var array */
    private $options;

    /**
     * @param ResourcePageRuntime|callable $runtime ResourcePageRuntime instance or factory callable().
     * @param array $options Optional hooks & settings:
     *   - apiOptions (array): ApiEndpointExecutor options (fallbackCode, fallbackMessage, timeoutMessage, logPrefix)
     *   - rowsHook (callable|null): Compatibility hook($model, array $params)
     *   - saveHook (callable|null): Compatibility hook($model, array $payload)
     *   - exportHook (callable|null): Compatibility hook($model, array $params)
     *   - batchPayloadAdapter (callable|null): Converts full POST payload to batch payload
     *   - mode (string): Default route mode ('schema', 'read', 'report', 'crud')
     *   - extraCapabilities (array): Map of routeSuffix => ['methods' => ['POST'], 'capability' => '...', 'source' => 'post']
     * @param ApiEndpointExecutor|null $executor
     */
    public function __construct($runtime, array $options = [], ?ApiEndpointExecutor $executor = null)
    {
        if ($runtime instanceof ResourcePageRuntime) {
            $this->runtimeFactory = function () use ($runtime) {
                return $runtime;
            };
        } elseif (is_callable($runtime)) {
            $this->runtimeFactory = $runtime;
        } else {
            throw new \InvalidArgumentException('ResourcePageHandler requires a ResourcePageRuntime or factory callable.');
        }
        $this->options = $options;
        $this->executor = $executor !== null ? $executor : new ApiEndpointExecutor();
    }

    /**
     * Register standard resource routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix Route prefix, e.g. '/api/flowdesk/demo/items'
     * @param string|null $mode Optional mode override ('schema', 'read', 'report', 'crud')
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix, $mode = null)
    {
        $base = rtrim((string)$prefix, '/');
        $effectiveMode = $mode !== null ? (string)$mode : (isset($this->options['mode']) ? (string)$this->options['mode'] : 'crud');
        $self = $this;

        $dispatcher->add('GET', $base . '/schema', function (RequestContext $req) use ($self) {
            return $self->schema($req);
        });

        if (in_array($effectiveMode, ['read', 'report', 'crud'], true)) {
            $dispatcher->add(['GET', 'POST'], $base . '/data', function (RequestContext $req) use ($self) {
                return $self->data($req);
            });
            $dispatcher->add('GET', $base . '/record', function (RequestContext $req) use ($self) {
                return $self->record($req);
            });
            $dispatcher->add(['GET', 'POST'], $base . '/fieldOptions', function (RequestContext $req) use ($self) {
                return $self->fieldOptions($req);
            });
        }

        if (in_array($effectiveMode, ['report', 'crud'], true)) {
            $dispatcher->add(['GET', 'POST'], $base . '/export', function (RequestContext $req) use ($self) {
                return $self->export($req);
            });
        }

        if ($effectiveMode === 'crud') {
            $dispatcher->add('POST', $base . '/save', function (RequestContext $req) use ($self) {
                return $self->save($req);
            });
            $dispatcher->add('POST', $base . '/uploadField', function (RequestContext $req) use ($self) {
                return $self->uploadField($req);
            });
            $dispatcher->add('POST', $base . '/inlineEdit', function (RequestContext $req) use ($self) {
                return $self->inlineEdit($req);
            });
            $dispatcher->add('POST', $base . '/batch', function (RequestContext $req) use ($self) {
                return $self->batch($req);
            });
            $dispatcher->add('POST', $base . '/deleteRow', function (RequestContext $req) use ($self) {
                return $self->capability('deleteRow', $req, 'post');
            });
        }

        $extra = isset($this->options['extraCapabilities']) && is_array($this->options['extraCapabilities'])
            ? $this->options['extraCapabilities']
            : [];
        foreach ($extra as $suffix => $spec) {
            if (!is_array($spec) || empty($spec['capability'])) {
                continue;
            }
            $methods = isset($spec['methods']) ? $spec['methods'] : ['POST'];
            $cap = (string)$spec['capability'];
            $source = isset($spec['source']) ? (string)$spec['source'] : 'post';
            $dispatcher->add($methods, $base . '/' . ltrim((string)$suffix, '/'), function (RequestContext $req) use ($self, $cap, $source) {
                return $self->capability($cap, $req, $source);
            });
        }
    }

    public function schema(RequestContext $request)
    {
        return $this->executor->run(function () {
            return ['schema' => $this->runtime()->schema()];
        }, $this->apiOptions($request));
    }

    public function data(RequestContext $request)
    {
        $rowsHook = isset($this->options['rowsHook']) && is_callable($this->options['rowsHook'])
            ? $this->options['rowsHook']
            : null;
        return $this->executor->run(function () use ($request, $rowsHook) {
            return $this->runtime()->rows($request->all(), $rowsHook);
        }, $this->apiOptions($request));
    }

    public function save(RequestContext $request)
    {
        $saveHook = isset($this->options['saveHook']) && is_callable($this->options['saveHook'])
            ? $this->options['saveHook']
            : null;
        return $this->executor->run(function () use ($request, $saveHook) {
            return $this->runtime()->save($this->postPayload($request), $saveHook);
        }, $this->apiOptions($request));
    }

    public function record(RequestContext $request)
    {
        return $this->executor->run(function () use ($request) {
            return $this->runtime()->record($request->all());
        }, $this->apiOptions($request));
    }

    public function fieldOptions(RequestContext $request)
    {
        $params = $request->all();
        return $this->executor->run(
            function () use ($params) {
                $resolverParams = self::normalizeFieldOptionParams($params);
                return $this->runtime()->fieldOptions($resolverParams);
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

    public function uploadField(RequestContext $request)
    {
        return $this->executor->run(function () use ($request) {
            return $this->runtime()->uploadField($this->postPayload($request));
        }, $this->apiOptions($request));
    }

    public function inlineEdit(RequestContext $request)
    {
        return $this->executor->run(function () use ($request) {
            return $this->runtime()->inlineEdit($this->postPayload($request));
        }, $this->apiOptions($request));
    }

    public function batch(RequestContext $request)
    {
        $adapter = isset($this->options['batchPayloadAdapter']) && is_callable($this->options['batchPayloadAdapter'])
            ? $this->options['batchPayloadAdapter']
            : null;
        return $this->executor->run(function () use ($request, $adapter) {
            $data = $this->postPayload($request);
            $payload = $adapter !== null ? call_user_func($adapter, $data) : $data;
            $previewToken = isset($data['__fd_preview_token']) ? (string)$data['__fd_preview_token'] : '';
            return $this->runtime()->batch($payload, !empty($data['__fd_preview']), $previewToken);
        }, $this->apiOptions($request));
    }

    public function export(RequestContext $request)
    {
        $exportHook = isset($this->options['exportHook']) && is_callable($this->options['exportHook'])
            ? $this->options['exportHook']
            : null;
        return $this->executor->run(
            function () use ($request, $exportHook) {
                return $this->runtime()->export($request->all(), $exportHook);
            },
            $this->apiOptions($request),
            function (array $result) {
                if (isset($result['content'], $result['fileName']) && is_string($result['content']) && trim((string)$result['fileName']) !== '') {
                    $fileName = str_replace(['"', "\r", "\n"], '', (string)$result['fileName']);
                    $mime = isset($result['mime']) && trim((string)$result['mime']) !== ''
                        ? (string)$result['mime']
                        : 'application/octet-stream';
                    return ResponseSpec::raw($result['content'], 200, [
                        'Content-Type' => $mime,
                        'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
                        'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    ]);
                }
                return ApiEndpointExecutor::successJson($result);
            }
        );
    }

    public function capability($method, RequestContext $request, $source = 'post')
    {
        $method = (string)$method;
        $source = (string)$source;
        return $this->executor->run(function () use ($method, $request, $source) {
            $payload = $source === 'param' ? $request->all() : $this->postPayload($request);
            return $this->runtime()->capability($method, $payload);
        }, $this->apiOptions($request));
    }

    /**
     * Normalize HTTP transport flags for fieldOptions (shared by Resource & Report handlers).
     *
     * @param array $params
     * @return array
     */
    public static function normalizeFieldOptionParams(array $params)
    {
        $resolverParams = $params;
        unset(
            $resolverParams[OptionVersionEnvelope::REQUEST_KEY],
            $resolverParams['__fd_http_single_json'],
            $resolverParams['__fd_http_version']
        );
        if (!array_key_exists(OptionVersionEnvelope::REQUEST_KEY, $params)) {
            $resolverParams['__fd_http_single_json'] = 1;
        } elseif (empty($params['stream']) && empty($params['__fd_single_json'])
            && (!isset($params['cursor']) || (string)$params['cursor'] === '' || (string)$params['cursor'] === '0')) {
            $resolverParams['__fd_http_version'] = is_string($params[OptionVersionEnvelope::REQUEST_KEY])
                ? $params[OptionVersionEnvelope::REQUEST_KEY]
                : '';
        } else {
            $resolverParams['__fd_http_single_json'] = 1;
        }
        return $resolverParams;
    }

    private function runtime()
    {
        $runtime = call_user_func($this->runtimeFactory);
        if (!$runtime instanceof ResourcePageRuntime) {
            throw new \LogicException('ResourcePageHandler runtime factory must return ResourcePageRuntime.');
        }
        return $runtime;
    }

    private function postPayload(RequestContext $request)
    {
        return $request->hasJsonBody() ? $request->json() : $request->post();
    }

    private function apiOptions(RequestContext $request)
    {
        $base = isset($this->options['apiOptions']) && is_array($this->options['apiOptions'])
            ? $this->options['apiOptions']
            : [
                'fallbackCode' => 'FLOWDESK_FAILED',
                'fallbackMessage' => '请求处理失败，请稍后重试',
                'timeoutMessage' => '查询超时，请缩小筛选范围后重试',
                'logPrefix' => 'DeckCore Resource API',
            ];
        $base['requestUri'] = $request->path();
        return $base;
    }
}
