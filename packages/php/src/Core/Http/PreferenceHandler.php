<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Preference\PreferenceEndpoint;

/**
 * Framework-agnostic HTTP handler for per-user table preferences, personal notes,
 * and admin-only shared feature descriptions.
 */
class PreferenceHandler
{
    /** @var PreferenceEndpoint|null */
    private $endpoint;
    /** @var callable|null */
    private $adminChecker;

    public function __construct(?PreferenceEndpoint $endpoint = null, ?callable $adminChecker = null)
    {
        $this->endpoint = $endpoint;
        $this->adminChecker = $adminChecker;
    }

    /**
     * Register preference HTTP routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/flowdesk/preference')
    {
        $base = rtrim((string)$prefix, '/');
        $self = $this;
        $dispatcher->add('GET', $base . '/get', function (RequestContext $req) use ($self) {
            return $self->dispatch('get', $req);
        });
        $dispatcher->add('POST', $base . '/save', function (RequestContext $req) use ($self) {
            return $self->dispatch('save', $req);
        });
        $dispatcher->add('POST', $base . '/reset', function (RequestContext $req) use ($self) {
            return $self->dispatch('reset', $req);
        });
        $dispatcher->add('POST', $base . '/feature-toggle', function (RequestContext $req) use ($self) {
            return $self->dispatch('featureToggle', $req);
        });
    }

    public function dispatch($action, RequestContext $request)
    {
        $action = (string)$action;
        if ($action === 'get') {
            return $this->get($request);
        }
        if ($action === 'save') {
            return $this->save($request);
        }
        if ($action === 'reset') {
            return $this->reset($request);
        }
        if ($action === 'featureToggle') {
            return $this->featureToggle($request);
        }
        return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown preference action: ' . $action, 'content' => null], 404);
    }

    public function get(RequestContext $request)
    {
        return ResponseSpec::json(
            $this->endpoint()->load($this->aucUsername(), $request->all(), $this->canEditSharedFeatureDoc())
        );
    }

    public function save(RequestContext $request)
    {
        return ResponseSpec::json(
            $this->endpoint()->save($this->aucUsername(), $request->all(), $this->canEditSharedFeatureDoc())
        );
    }

    public function reset(RequestContext $request)
    {
        return ResponseSpec::json(
            $this->endpoint()->reset($this->aucUsername(), $request->all())
        );
    }

    public function featureToggle(RequestContext $request)
    {
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => 'ok',
            'content' => [
                'enabled' => true,
            ],
        ]);
    }

    private function endpoint()
    {
        return $this->endpoint !== null ? $this->endpoint : PreferenceEndpoint::instance();
    }

    private function aucUsername()
    {
        $subject = CurrentSubject::get();
        return isset($subject['aucUsername']) ? (string)$subject['aucUsername'] : '';
    }

    private function canEditSharedFeatureDoc()
    {
        if ($this->adminChecker !== null) {
            return (bool)call_user_func($this->adminChecker);
        }
        try {
            return AuthManager::authorize('/admin/flowdesk_permission/post', 'POST');
        } catch (\Throwable $exception) {
            return false;
        }
    }
}
