<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Storage\SchemaEndpoint;

/**
 * Framework-agnostic HTTP handler for custom stored Schema management.
 */
class SchemaHandler
{
    /** @var SchemaEndpoint */
    private $endpoint;

    public function __construct(SchemaEndpoint $endpoint)
    {
        $this->endpoint = $endpoint;
    }

    /**
     * Register schema management HTTP routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/flowdesk/api/schema')
    {
        $base = rtrim((string)$prefix, '/');
        $self = $this;
        $dispatcher->add('POST', $base . '/save', function (RequestContext $req) use ($self) {
            return $self->dispatch('save', $req);
        });
        $dispatcher->add('POST', $base . '/validate', function (RequestContext $req) use ($self) {
            return $self->dispatch('validate', $req);
        });
        $dispatcher->add('GET', $base . '/get', function (RequestContext $req) use ($self) {
            return $self->dispatch('get', $req);
        });
        $dispatcher->add('POST', $base . '/delete', function (RequestContext $req) use ($self) {
            return $self->dispatch('delete', $req);
        });
        $dispatcher->add('GET', $base . '/list', function (RequestContext $req) use ($self) {
            return $self->dispatch('listSchemas', $req);
        });
    }

    public function dispatch($action, RequestContext $request)
    {
        $action = (string)$action;
        $payload = $request->hasJsonBody() ? $request->json() : $request->all();
        if ($action === 'save') {
            return ResponseSpec::json($this->endpoint->save($payload));
        }
        if ($action === 'validate') {
            return ResponseSpec::json($this->endpoint->validate($payload));
        }
        if ($action === 'get') {
            return ResponseSpec::json($this->endpoint->get($payload));
        }
        if ($action === 'delete') {
            return ResponseSpec::json($this->endpoint->delete($payload));
        }
        if ($action === 'listSchemas') {
            return ResponseSpec::json($this->endpoint->listSchemas($payload));
        }
        return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown schema action: ' . $action, 'content' => null], 404);
    }
}
