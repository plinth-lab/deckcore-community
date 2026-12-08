<?php

namespace Plinth\DeckCore\Notification;

use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

/**
 * Framework-agnostic DeckCore in-app notification handler (single table: flowdesk_notification).
 */
class NotificationHandler
{
    /** @var NotificationStore|null */
    private $storeInstance = null;
    /** @var RequestContext|null */
    private $activeRequest = null;

    public function __construct(?NotificationStore $store = null)
    {
        $this->storeInstance = $store;
    }

    /**
     * Register notification HTTP routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/api/flowdesk/notifications')
    {
        $base = rtrim((string)$prefix, '/');
        $self = $this;
        $dispatcher->add('GET', $base . '/list', function (RequestContext $req) use ($self) {
            return $self->dispatch('listItems', $req);
        });
        $dispatcher->add('POST', $base . '/read', function (RequestContext $req) use ($self) {
            return $self->dispatch('markRead', $req);
        });
        $dispatcher->add('POST', $base . '/prefs', function (RequestContext $req) use ($self) {
            return $self->dispatch('updatePrefs', $req);
        });
    }

    public function dispatch($action, RequestContext $request)
    {
        $action = (string)$action;
        if (!method_exists($this, $action)) {
            return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown notification action: ' . $action, 'content' => null], 404);
        }
        $prev = $this->activeRequest;
        $this->activeRequest = $request;
        try {
            $result = $this->{$action}();
            return $result instanceof ResponseSpec ? $result : ResponseSpec::json(['ret' => 1, 'msg' => 'ok', 'content' => $result]);
        } finally {
            $this->activeRequest = $prev;
        }
    }

    public function withRequest(RequestContext $request)
    {
        $clone = clone $this;
        $clone->activeRequest = $request;
        return $clone;
    }

    private function request()
    {
        if ($this->activeRequest === null) {
            $this->activeRequest = RequestContext::fromGlobals();
        }
        return $this->activeRequest;
    }

    private function store()
    {
        if ($this->storeInstance === null) {
            $this->storeInstance = new NotificationStore();
        }
        return $this->storeInstance;
    }

    private function currentUser()
    {
        $subject = CurrentSubject::get();
        return isset($subject['aucUsername']) && (string)$subject['aucUsername'] !== ''
            ? (string)$subject['aucUsername']
            : 'local';
    }

    private function payload()
    {
        $req = $this->request();
        if ($req->hasJsonBody()) {
            return $req->json();
        }
        return $req->all();
    }

    /** GET /api/flowdesk/notifications/list */
    public function listItems()
    {
        $req = $this->request();
        $unreadOnly = !empty($req->input('unread_only', 0));
        $limit = (int)$req->input('limit', 30);
        $user = $this->currentUser();
        $result = $this->store()->listForUser($user, $unreadOnly, $limit);
        $result['feishu_sync'] = NotificationStore::getFeishuSync($user);
        $result['feishu_bound'] = class_exists('\\Plinth\\DeckCore\\DataExport\\FeishuAlertNotifier')
            && \Plinth\DeckCore\DataExport\FeishuAlertNotifier::getUserBinding($user) !== null;
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => 'ok',
            'content' => $result,
        ]);
    }

    /** POST /api/flowdesk/notifications/prefs */
    public function updatePrefs()
    {
        $p = $this->payload();
        $user = $this->currentUser();
        $enabled = !empty($p['feishu_sync']);
        NotificationStore::setFeishuSync($user, $enabled);
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => $enabled ? '已开启站内消息同步推送至飞书' : '已关闭飞书同步推送',
            'content' => [
                'feishu_sync' => NotificationStore::getFeishuSync($user),
            ],
        ]);
    }

    /** POST /api/flowdesk/notifications/read */
    public function markRead()
    {
        $p = $this->payload();
        $id = (int)(isset($p['id']) ? $p['id'] : 0);
        $all = !empty($p['all']);
        if (!$all && $id <= 0) {
            return ResponseSpec::json([
                'ret' => 0,
                'msg' => '请提供有效的消息 ID',
                'content' => null,
            ]);
        }
        $unreadOnly = !empty($p['unread_only']);
        $limit = isset($p['limit']) ? max(1, min(100, (int)$p['limit'])) : 30;
        $user = $this->currentUser();
        $this->store()->markRead($user, $id, $all);
        $result = $this->store()->listForUser($user, $unreadOnly, $limit);
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => 'ok',
            'content' => $result,
        ]);
    }
}
