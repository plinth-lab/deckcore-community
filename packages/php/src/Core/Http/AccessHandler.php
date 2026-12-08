<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\SessionStoreInterface;
use Plinth\DeckCore\Core\Database\ConnectionInterface;

use Plinth\DeckCore\Core\Access\AccessCatalog;
use Plinth\DeckCore\Core\Access\AccessDecisionService;
use Plinth\DeckCore\Core\Access\AccessPolicyRepositoryInterface;
use Plinth\DeckCore\Core\Access\PermissionInspectorService;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Audit\AuditLogger;
use Plinth\DeckCore\Core\Support\InputGuard;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * Framework-agnostic HTTP handler for DeckCore standalone RBAC management & auditing.
 *
 * Exposes catalog inspection, role template CRUD, subject access binding/revocation,
 * and forward/reverse permission auditing with fail-closed management authorization.
 */
class AccessHandler
{
    /** @var SessionStoreInterface|null */
    private $writeSession;
    /** @var array */
    private $writeGuardOptions;
    /** @var ConnectionInterface|null */
    private $transactionDb;
    /** @var AccessPolicyRepositoryInterface */
    private $repo;
    /** @var AccessCatalog */
    private $catalog;
    /** @var AccessDecisionService */
    private $decision;
    /** @var PermissionInspectorService */
    private $inspector;
    /** @var ApiEndpointExecutor */
    private $executor;
    /** @var callable|null */
    private $manageAuthorizer;
    /** @var AuditLogger|null */
    private $auditLogger;
    /** @var string */
    private $defaultNodeKey;

    /**
     * @param AccessPolicyRepositoryInterface $repo
     * @param AccessCatalog $catalog
     * @param AccessDecisionService|null $decision
     * @param PermissionInspectorService|null $inspector
     * @param callable|null $manageAuthorizer
     * @param ApiEndpointExecutor|null $executor
     * @param AuditLogger|null $auditLogger
     * @param string $defaultNodeKey
     * @param SessionStoreInterface|null $writeSession Shared authentication session.
     * @param array $writeGuardOptions Origin allowlist and CSRF enforcement options.
     * @param ConnectionInterface|null $transactionDb Shared permission and audit connection.
     * @param array $options allowNonAtomicAudit explicitly permits audit without a shared transaction.
     * @return void
     * @throws \InvalidArgumentException When audit cannot be made atomic.
     */
    public function __construct(
        AccessPolicyRepositoryInterface $repo,
        AccessCatalog $catalog,
        ?AccessDecisionService $decision = null,
        ?PermissionInspectorService $inspector = null,
        ?callable $manageAuthorizer = null,
        ?ApiEndpointExecutor $executor = null,
        ?AuditLogger $auditLogger = null,
        $defaultNodeKey = 'default',
        ?SessionStoreInterface $writeSession = null,
        array $writeGuardOptions = [],
        ?ConnectionInterface $transactionDb = null,
        array $options = []
    ) {
        if ($transactionDb === null && method_exists($repo, 'connection') && is_callable([$repo, 'connection'])) {
            $connection = $repo->connection();
            if ($connection instanceof ConnectionInterface) {
                $transactionDb = $connection;
            }
        }
        // Fail closed for independent hosts that forget to wire atomic audit persistence.
        if ($auditLogger !== null && $transactionDb === null && ($options['allowNonAtomicAudit'] ?? false) !== true) {
            throw new \InvalidArgumentException(
                'AccessHandler with AuditLogger requires a transaction-capable ConnectionInterface.'
            );
        }
        $this->transactionDb = $transactionDb;
        $this->writeSession = $writeSession;
        $this->writeGuardOptions = $writeGuardOptions;
        $this->auditLogger = $auditLogger;
        $this->defaultNodeKey = trim((string) $defaultNodeKey) ?: 'default';
        $this->repo = $repo;
        $this->catalog = $catalog;
        $this->decision = $decision !== null ? $decision : new AccessDecisionService($repo, $catalog);
        $this->inspector = $inspector !== null ? $inspector : new PermissionInspectorService($repo, $catalog,
            $this->decision);
        $this->manageAuthorizer = $manageAuthorizer;
        $this->executor = $executor !== null ? $executor : new ApiEndpointExecutor();
    }

    /**
     * Register RBAC management & audit endpoints onto HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/api/flowdesk/access')
    {
        $base = rtrim((string) $prefix, '/');
        $self = $this;

        $dispatcher->add('GET', $base . '/catalog', function (RequestContext $req) use ($self) {
            return $self->catalog($req);
        });
        $dispatcher->add('GET', $base . '/roles', function (RequestContext $req) use ($self) {
            return $self->listRoles($req);
        });
        $dispatcher->add('POST', $base . '/roles/save', function (RequestContext $req) use ($self) {
            return $self->saveRole($req);
        });
        $dispatcher->add('POST', $base . '/roles/delete', function (RequestContext $req) use ($self) {
            return $self->deleteRole($req);
        });
        $dispatcher->add('GET', $base . '/subjects', function (RequestContext $req) use ($self) {
            return $self->listSubjects($req);
        });
        $dispatcher->add('GET', $base . '/subject', function (RequestContext $req) use ($self) {
            return $self->getSubject($req);
        });
        $dispatcher->add('POST', $base . '/subject/save', function (RequestContext $req) use ($self) {
            return $self->saveSubject($req);
        });
        $dispatcher->add('POST', $base . '/subject/revoke', function (RequestContext $req) use ($self) {
            return $self->revokeSubject($req);
        });
        $dispatcher->add('GET', $base . '/inspect/subject', function (RequestContext $req) use ($self) {
            return $self->inspectSubject($req);
        });
        $dispatcher->add('GET', $base . '/inspect/capability', function (RequestContext $req) use ($self) {
            return $self->inspectCapability($req);
        });
        $dispatcher->add('GET', $base . '/inspect/scope', function (RequestContext $req) use ($self) {
            return $self->inspectScope($req);
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function catalog(RequestContext $request)
    {
        return $this->runAuthorized($request, function () {
            return $this->catalog->toArray();
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function listRoles(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $nodeKey = $this->nodeKey($request);
            return ['nodeKey' => $nodeKey, 'roles' => $this->repo->listRoles($nodeKey)];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function saveRole(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $payload = $this->payload($request);
            $nodeKey = $this->nodeKeyFromPayloadOrRequest($payload, $request);
            $payload['updated_by'] = $this->operatorKey();
            $roleKey = self::requireStringField($payload, 'role_key');
            $before = $this->repo->findRole($roleKey, $nodeKey);
            $saved = $this->repo->saveRole($payload, $nodeKey);
            $this->recordMutation($request, 'role_save', 'role', $roleKey, $nodeKey, $before, $saved);
            return ['role' => $saved];
        }, true);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function deleteRole(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $payload = $this->payload($request);
            $nodeKey = $this->nodeKeyFromPayloadOrRequest($payload, $request);
            $roleKey = self::requireStringField($payload, 'role_key');
            $before = $this->repo->findRole($roleKey, $nodeKey);
            $deleted = $this->repo->deleteRole($roleKey, $nodeKey);
            $this->recordMutation($request, 'role_delete', 'role', $roleKey, $nodeKey, $before, null);
            return ['deleted' => $deleted, 'role_key' => $roleKey];
        }, true);
    }

    /**
     * List bindings, including revoked accounts, so administrators can remove stale role references.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function listSubjects(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $node = $this->nodeKey($request);
            $role = self::optionalScalarString($request->input('role_key', ''), 'role_key');
            $keyword = self::optionalScalarString($request->input('keyword', ''), 'keyword');
            $page = InputGuard::parsePositiveInt($request->input('page', 1), 'page', 1000000);
            $size = InputGuard::parsePositiveInt($request->input('pageSize', 20), 'pageSize', 100);
            $items = [];
            foreach ($this->repo->listSubjectAccess($node) as $binding) {
                if ($role !== '' && !in_array($role, $binding['roles'], true)) {
                    continue;
                }
                if ($keyword !== '' && stripos($binding['subject_key'], $keyword) === false) {
                    continue;
                }
                $items[] = $binding;
            }
            return [
                'nodeKey' => $node,
                'items' => array_slice($items, ($page - 1) * $size, $size),
                'total' => count($items),
                'page' => $page,
                'pageSize' => $size,
            ];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function getSubject(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $subjectKey = self::requireScalarString($request->input('subject_key', ''), 'subject_key');
            $nodeKey = $this->nodeKey($request);
            return [
                'subject' => $this->repo->findSubjectAccess($subjectKey, $nodeKey),
                'evaluation' => $this->decision->evaluate($subjectKey, $nodeKey),
            ];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function saveSubject(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $payload = $this->payload($request);
            $subjectKey = self::requireStringField($payload, 'subject_key');
            $nodeKey = $this->nodeKeyFromPayloadOrRequest($payload, $request);
            $payload['updated_by'] = $this->operatorKey();
            $before = $this->repo->findSubjectAccess($subjectKey, $nodeKey);
            $saved = $this->repo->saveSubjectAccess($subjectKey, $payload, $nodeKey);
            $this->recordMutation($request, 'subject_save', 'subject', $subjectKey, $nodeKey, $before, $saved);
            return ['subject' => $saved];
        }, true);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function revokeSubject(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $payload = $this->payload($request);
            $subjectKey = self::requireStringField($payload, 'subject_key');
            $nodeKey = $this->nodeKeyFromPayloadOrRequest($payload, $request);
            $before = $this->repo->findSubjectAccess($subjectKey, $nodeKey);
            $revoked = $this->repo->revokeSubjectAccess($subjectKey, $nodeKey, $this->operatorKey());
            $after = $this->repo->findSubjectAccess($subjectKey, $nodeKey);
            $this->recordMutation($request, 'subject_revoke', 'subject', $subjectKey, $nodeKey, $before, $after);
            return [
                'revoked' => $revoked,
                'subject_key' => $subjectKey,
            ];
        }, true);
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function inspectSubject(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $subjectKey = self::requireScalarString($request->input('subject_key', ''), 'subject_key');
            return $this->inspector->inspectSubject($subjectKey, $this->nodeKey($request));
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function inspectCapability(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $capability = self::requireScalarString($request->input('capability', ''), 'capability');
            $nodeKey = $this->nodeKey($request);
            return [
                'capability' => $capability,
                'nodeKey' => $nodeKey,
                'subjects' => $this->inspector->findSubjectsWithCapability($capability, $nodeKey),
                'legacyDelegatedSubjects' => $this->inspector->findLegacyDelegatedSubjectsForCapability($capability,
                    $nodeKey),
            ];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function inspectScope(RequestContext $request)
    {
        return $this->runAuthorized($request, function () use ($request) {
            $dimension = self::requireScalarString($request->input('dimension', ''), 'dimension');
            $value = self::requireScalarString($request->input('value', ''), 'value');
            $nodeKey = $this->nodeKey($request);
            return [
                'dimension' => $dimension,
                'value' => $value,
                'nodeKey' => $nodeKey,
                'subjects' => $this->inspector->findSubjectsWithScopeValue($dimension, $value, $nodeKey),
            ];
        });
    }

    /**
     * @param RequestContext $request
     * @param string $action
     * @param string $type
     * @param string $id
     * @param string $node
     * @param array|null $before
     * @param array|null $after
     * @return void
     */
    private function recordMutation(RequestContext $request, $action, $type, $id, $node, $before, $after)
    {
        if ($this->auditLogger !== null) {
            $record = $this->auditLogger->record([
                'category' => 'access',
                'action' => $action,
                'target_type' => $type,
                'target_id' => $id,
                'node_key' => $node,
                'before' => $before,
                'after' => $after,
            ], $request);
            if ($record === null) {
                // AuditLogger may suppress persistence errors for other callers; permissions must fail closed.
                throw new \RuntimeException('Permission audit persistence failed.');
            }
        }
    }

    /**
     * @param RequestContext $request
     * @param callable $action
     * @param bool $mutation Whether permission writes and audit must share a transaction.
     * @return ResponseSpec
     */
    private function runAuthorized(RequestContext $request, callable $action, $mutation = false)
    {
        return $this->executor->run(function () use ($request, $action, $mutation) {
            WriteOriginGuard::assertWriteAllowed($request, $this->writeSession, $this->writeGuardOptions);
            $this->assertCanManage($request);
            if ($mutation && $this->transactionDb !== null) {
                // Use the connection's nesting/savepoint contract without committing a caller-owned transaction.
                return $this->transactionDb->transaction($action);
            }
            return call_user_func($action);
        }, [
            'logPrefix' => 'DeckCore Access API',
            'requestUri' => $request->path(),
        ]);
    }

    /**
     * @param RequestContext $request
     * @return void
     */
    private function assertCanManage(RequestContext $request)
    {
        $operator = $this->operatorKey();
        if ($this->manageAuthorizer !== null) {
            if (call_user_func($this->manageAuthorizer, $operator, $request) === true) {
                return;
            }
            throw new DeckCoreApiException('FORBIDDEN', '当前账号没有权限管理操作权限', 403);
        }
        $targetNode = $this->resolveTargetNodeForAuth($request);
        if ($operator !== '' && $this->decision->can($operator, 'access:manage', $targetNode)) {
            return;
        }
        throw new DeckCoreApiException('FORBIDDEN', '当前账号没有权限管理操作权限', 403);
    }

    /**
     * @return string
     */
    private function operatorKey()
    {
        $subject = CurrentSubject::get();
        foreach (['subjectKey', 'aucUsername', 'userName', 'userId'] as $field) {
            if (isset($subject[$field]) && is_scalar($subject[$field]) && !is_bool($subject[$field])) {
                $val = trim((string) $subject[$field]);
                if ($val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    /**
     * @param RequestContext $request
     * @return string
     */
    private function resolveTargetNodeForAuth(RequestContext $request)
    {
        $method = strtoupper($request->method());
        if ($method !== 'GET' && $method !== 'HEAD') {
            $payload = $this->payload($request);
            return $this->nodeKeyFromPayloadOrRequest($payload, $request);
        }
        return $this->nodeKey($request);
    }

    /**
     * @param RequestContext $request
     * @return string
     */
    private function nodeKey(RequestContext $request)
    {
        $node = self::optionalScalarString($request->input('node_key', $this->defaultNodeKey), 'node_key');
        return $node !== '' ? $node : $this->defaultNodeKey;
    }

    /**
     * @param array $payload
     * @param RequestContext $request
     * @return string
     */
    private function nodeKeyFromPayloadOrRequest(array $payload, RequestContext $request)
    {
        if (array_key_exists('node_key', $payload)) {
            $node = self::optionalScalarString($payload['node_key'], 'node_key');
            return $node !== '' ? $node : $this->defaultNodeKey;
        }
        return $this->nodeKey($request);
    }

    /**
     * @param RequestContext $request
     * @return array
     */
    private function payload(RequestContext $request)
    {
        $data = $request->hasJsonBody() ? $request->json() : $request->post();
        if (!is_array($data)) {
            throw new \InvalidArgumentException('请求体必须为合法的 JSON 对象或表单参数');
        }
        return $data;
    }

    /**
     * @param array $payload
     * @param string $field
     * @return string
     */
    private static function requireStringField(array $payload, $field)
    {
        if (!array_key_exists($field, $payload)) {
            throw new \InvalidArgumentException('缺少 ' . $field . ' 参数');
        }
        return self::requireScalarString($payload[$field], $field);
    }

    /**
     * @param mixed $value
     * @param string $field
     * @return string
     */
    private static function requireScalarString($value, $field)
    {
        $normalized = self::optionalScalarString($value, $field);
        if ($normalized === '') {
            throw new \InvalidArgumentException('缺少 ' . $field . ' 参数');
        }
        return $normalized;
    }

    /**
     * @param mixed $value
     * @param string $field
     * @return string
     */
    private static function optionalScalarString($value, $field)
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException('参数 ' . $field . ' 必须为字符串');
        }
        return trim((string) $value);
    }
}
