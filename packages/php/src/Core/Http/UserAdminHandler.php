<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\SessionStoreInterface;

use Plinth\DeckCore\Core\Access\AccessDecisionService;
use Plinth\DeckCore\Core\Audit\AuditLogger;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Auth\UserRepositoryInterface;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Support\InputGuard;

/**
 * Framework-independent local account administration and authenticated password changes.
 * Administrative mutations require users:manage; password changes always resolve the subject's own account.
 */
class UserAdminHandler
{
    /** @var SessionStoreInterface|null */
    private $writeSession;
    /** @var array */
    private $writeGuardOptions;
    /** @var UserRepositoryInterface */
    private $users;
    /** @var AccessDecisionService|null */
    private $decision;
    /** @var AuditLogger|null */
    private $auditLogger;
    /** @var callable|null */
    private $authorizer;
    /** @var ApiEndpointExecutor */
    private $executor;
    /** @var string */
    private $defaultNodeKey;

    /**
     * @param UserRepositoryInterface $users
     * @param AccessDecisionService|null $decision
     * @param AuditLogger|null $auditLogger
     * @param callable|null $authorizer Receives operator key, capability, and request; must return true.
     * @param ApiEndpointExecutor|null $executor
     * @param string $defaultNodeKey
     * @param SessionStoreInterface|null $writeSession Shared authentication session.
     * @param array $writeGuardOptions Origin allowlist and CSRF enforcement options.
     * @return void
     */
    public function __construct(
        UserRepositoryInterface $users,
        ?AccessDecisionService $decision = null,
        ?AuditLogger $auditLogger = null,
        ?callable $authorizer = null,
        ?ApiEndpointExecutor $executor = null,
        $defaultNodeKey = 'default',
        ?SessionStoreInterface $writeSession = null,
        array $writeGuardOptions = []
    ) {
        $this->writeSession = $writeSession;
        $this->writeGuardOptions = $writeGuardOptions;
        $this->users = $users;
        $this->decision = $decision;
        $this->auditLogger = $auditLogger;
        $this->authorizer = $authorizer;
        $this->executor = $executor !== null ? $executor : new ApiEndpointExecutor();
        $this->defaultNodeKey = trim((string) $defaultNodeKey) ?: 'default';
    }

    /**
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/api/flowdesk/users')
    {
        $base = rtrim((string) $prefix, '/');
        $routes = [
            ['GET', '/list', 'listUsers'],
            ['POST', '/create', 'createUser'],
            ['POST', '/update', 'updateUser'],
            ['POST', '/status', 'setStatus'],
            ['POST', '/reset-password', 'resetPassword'],
            ['POST', '/change-password', 'changeOwnPassword'],
        ];
        foreach ($routes as $route) {
            $handler = $this;
            $method = $route[2];
            $dispatcher->add($route[0], $base . $route[1], function (RequestContext $request) use ($handler, $method) {
                return $handler->$method($request);
            });
        }
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function listUsers(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            $result = $this->users->listUsers($request->query());
            $result['items'] = array_map([$this, 'publicUser'], $result['items']);
            return $result;
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function createUser(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            $payload = $this->payload($request);
            $data = array_intersect_key($payload, array_flip(['username', 'nickname', 'email', 'roles', 'meta',
                'status']));
            $data['username'] = $this->stringField($payload, 'username');
            $data['password'] = $this->stringField($payload, 'password', false);
            foreach (['nickname', 'email'] as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = InputGuard::requireOptionalString($data[$field], $field);
                }
            }
            foreach (['roles', 'meta'] as $field) {
                if (isset($data[$field]) && !is_array($data[$field])) {
                    throw new \InvalidArgumentException($field . ' must be an array.');
                }
            }
            if (isset($data['status']) && !in_array($data['status'], [0, 1, '0', '1'], true)) {
                throw new \InvalidArgumentException('status 必须为 0 或 1');
            }
            if (trim($data['password']) === '' || strlen($data['password']) < 6
                || strpos($data['password'], "\0") !== false
            ) {
                throw new \InvalidArgumentException('密码至少需要 6 个字符且不能包含空字节');
            }
            if ($this->users->findByUsername($data['username']) !== null) {
                throw new DeckCoreApiException('CONFLICT', '用户名已存在', 409);
            }
            $user = $this->publicUser($this->users->createUser($data));
            $this->record($request, 'user_create', $user['id'], null, $user);
            return ['user' => $user];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function updateUser(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            $payload = $this->payload($request);
            $id = $this->userId($payload);
            $before = $this->requireUser($id);
            $profile = array_intersect_key($payload, array_flip(['nickname', 'email', 'roles', 'meta']));
            $user = $this->publicUser($this->users->updateProfile($id, $profile));
            $this->record($request, 'user_update', $id, $before, $user);
            return ['user' => $user];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function setStatus(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            $payload = $this->payload($request);
            $id = $this->userId($payload);
            if (!isset($payload['status']) || !in_array($payload['status'], [0, 1, '0', '1'], true)) {
                throw new \InvalidArgumentException('status 必须为 0 或 1');
            }
            $before = $this->requireUser($id);
            $this->users->setStatus($id, (int) $payload['status'] === 1);
            $after = $this->requireUser($id);
            $this->record($request, 'user_status', $id, $before, $after);
            return ['user' => $after];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function resetPassword(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            $payload = $this->payload($request);
            $id = $this->userId($payload);
            $this->users->resetPassword($id, $this->stringField($payload, 'new_password', false));
            $this->record($request, 'user_password_reset', $id);
            return ['changed' => true];
        });
    }

    /**
     * Change only the authenticated account, ignoring any user_id supplied in the request.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function changeOwnPassword(RequestContext $request)
    {
        return $this->run($request, function () use ($request) {
            // Resolve by the trusted subject name, never by an untrusted payload identifier.
            $subject = CurrentSubject::get();
            $user = $this->users->findByUsername($this->operatorKey($subject));
            if ($user === null || empty($user['status']) || !empty($user['external_provider'])) {
                throw new DeckCoreApiException('FORBIDDEN', '当前身份不是有效的本地账号', 403);
            }
            $payload = $this->payload($request);
            $this->users->changePassword(
                $user['id'],
                $this->stringField($payload, 'current_password', false),
                $this->stringField($payload, 'new_password', false)
            );
            // Credential values and hashes never enter the audit event, including before/after snapshots.
            $this->record($request, 'user_password_change', $user['id']);
            return ['changed' => true];
        }, true);
    }

    /**
     * @param RequestContext $request
     * @param callable $action
     * @param bool $selfService
     * @return ResponseSpec
     */
    private function run(RequestContext $request, callable $action, $selfService = false)
    {
        return $this->executor->run(function () use ($request, $action, $selfService) {
            WriteOriginGuard::assertWriteAllowed($request, $this->writeSession, $this->writeGuardOptions);
            $operator = $this->operatorKey(CurrentSubject::get());
            if ($operator === '') {
                throw new DeckCoreApiException('UNAUTHENTICATED', '请先登录', 401);
            }
            if (!$selfService) {
                $allowed = false;
                if ($this->authorizer !== null) {
                    $allowed = call_user_func($this->authorizer, $operator, 'users:manage', $request) === true;
                } elseif ($this->decision !== null) {
                    // User accounts are global; always authorize against this handler's configured authority node.
                    $allowed = $this->decision->can($operator, 'users:manage', $this->defaultNodeKey);
                }
                if (!$allowed) {
                    throw new DeckCoreApiException('FORBIDDEN', '当前账号没有账号管理权限', 403);
                }
            }
            return call_user_func($action);
        }, ['logPrefix' => 'DeckCore Users API', 'requestUri' => $request->path()]);
    }

    /**
     * @param RequestContext $request
     * @return array
     * @throws \InvalidArgumentException When the body is invalid.
     */
    private function payload(RequestContext $request)
    {
        $payload = $request->hasJsonBody() ? $request->json() : $request->post();
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('请求体必须为 JSON 对象或表单参数');
        }
        return $payload;
    }

    /**
     * @param array $payload
     * @param string $field
     * @param bool $trim
     * @return string
     * @throws \InvalidArgumentException When the field is missing or invalid.
     */
    private function stringField(array $payload, $field, $trim = true)
    {
        if (!isset($payload[$field]) || !is_string($payload[$field]) || $payload[$field] === '') {
            throw new \InvalidArgumentException('缺少或无效的 ' . $field . ' 参数');
        }
        $value = $trim ? trim($payload[$field]) : $payload[$field];
        if ($value === '') {
            throw new \InvalidArgumentException('缺少 ' . $field . ' 参数');
        }
        return $value;
    }

    /**
     * @param array $payload
     * @return string
     * @throws \InvalidArgumentException When the identifier is invalid.
     */
    private function userId(array $payload)
    {
        $id = isset($payload['user_id']) ? $payload['user_id'] : (isset($payload['id']) ? $payload['id'] : null);
        return (string) InputGuard::parsePositiveInt($id, 'user_id', PHP_INT_MAX);
    }

    /**
     * @param int|string $id
     * @return array
     * @throws DeckCoreApiException When the user does not exist.
     */
    private function requireUser($id)
    {
        $user = $this->users->findById($id);
        if ($user === null) {
            throw new DeckCoreApiException('NOT_FOUND', '账号不存在', 404);
        }
        return $this->publicUser($user);
    }

    /**
     * @param array $user
     * @return array
     */
    private function publicUser(array $user)
    {
        unset($user['password_hash']);
        return $user;
    }

    /**
     * @param array $subject
     * @return string
     */
    private function operatorKey(array $subject)
    {
        foreach (['subjectKey', 'aucUsername', 'userName'] as $field) {
            if (isset($subject[$field]) && is_scalar($subject[$field]) && trim((string) $subject[$field]) !== '') {
                return trim((string) $subject[$field]);
            }
        }
        return '';
    }

    /**
     * @param RequestContext $request
     * @return string
     * @throws \InvalidArgumentException When node_key is invalid.
     */
    private function nodeKey(RequestContext $request)
    {
        return InputGuard::requireOptionalString($request->input('node_key', ''), 'node_key') ?: $this->defaultNodeKey;
    }

    /**
     * @param RequestContext $request
     * @param string $action
     * @param int|string $id
     * @param array|null $before
     * @param array|null $after
     * @return void
     */
    private function record(RequestContext $request, $action, $id, ?array $before = null, ?array $after = null)
    {
        if ($this->auditLogger !== null) {
            $this->auditLogger->record([
                'category' => 'users',
                'action' => $action,
                'target_type' => 'user',
                'target_id' => (string) $id,
                'node_key' => $this->nodeKey($request),
                'before' => $before,
                'after' => $after,
            ], $request);
        }
    }
}
