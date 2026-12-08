<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Query\QueryCancellationRuntime;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;

/**
 * Framework-agnostic HTTP handler for best-effort query cancellation.
 */
class QueryCancellationHandler
{
    /**
     * Register query cancellation HTTP route onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/api/flowdesk/query')
    {
        $base = rtrim((string)$prefix, '/');
        $self = $this;
        $dispatcher->add('POST', $base . '/cancel', function (RequestContext $req) use ($self) {
            return $self->dispatch('cancel', $req);
        });
    }

    public function dispatch($action, RequestContext $request)
    {
        $action = (string)$action;
        if ($action === 'cancel') {
            return $this->cancel($request);
        }
        return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown query cancellation action: ' . $action, 'content' => null], 404);
    }

    public function cancel(RequestContext $request)
    {
        $payload = $request->hasJsonBody() ? $request->json() : $request->post();
        $requestId = isset($payload['requestId']) ? (string)$payload['requestId'] : '';
        if ($requestId === '') {
            return ResponseSpec::json(
                ResponseEnvelope::failure('VALIDATION_FAILED', '缺少查询请求标识')->toArray(),
                422
            );
        }
        return ResponseSpec::json(
            ResponseEnvelope::success(QueryCancellationRuntime::cancel($requestId))->toArray()
        );
    }
}
