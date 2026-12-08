<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * Executes the standard schema-backed resource contract without HTTP concerns.
 *
 * ThinkPHP controllers should only adapt request/response objects and provide
 * business hooks. This runtime owns the shared schema compilation, request
 * metadata, record-action validation, and conventional Model method dispatch.
 */
class ResourcePageRuntime
{
    private $schemaFactory;
    private $modelFactory;
    private $actionAllowed;
    private $resourceFactory;
    private $authorize;

    /**
     * @param callable $schemaFactory Returns a PageSchema-like object.
     * @param callable $modelFactory Returns the resource Model/adapter.
     * @param callable|null $actionAllowed Business capability narrowing hook.
     * @param callable|null $resourceFactory Resolves a ResourceDefinition for submitted actions.
     * @param callable|null $authorize Route permission callback.
     */
    public function __construct(
        callable $schemaFactory,
        callable $modelFactory,
        ?callable $actionAllowed = null,
        ?callable $resourceFactory = null,
        ?callable $authorize = null
    ) {
        $this->schemaFactory = $schemaFactory;
        $this->modelFactory = $modelFactory;
        $this->actionAllowed = $actionAllowed ?: function (array $action) {
            return true;
        };
        $this->resourceFactory = $resourceFactory ?: function () {
            throw new \LogicException('Submitted DeckCore actions require resourceDefinition().');
        };
        $this->authorize = $authorize ?: function ($permission, $method) {
            return AuthManager::authorize($permission, $method);
        };
    }

    /** @return array Resolved client schema. */
    public function schema()
    {
        return $this->resolve($this->rawSchema());
    }

    /**
     * Resolve actions in a schema supplied by a specialised host such as reports.
     *
     * @param array $schema Compiled page schema.
     * @return array
     */
    public function resolve(array $schema)
    {
        return ResourceActionPolicy::resolve(
            $schema,
            $this->actionAllowed,
            $this->resourceFactory
        );
    }

    /** @return array Unresolved schema used for secure record-action inspection. */
    public function rawSchema()
    {
        $page = call_user_func($this->schemaFactory);
        if (!is_object($page) || !is_callable([$page, 'toArray'])) {
            throw new \LogicException('DeckCore resource page schema must provide toArray().');
        }
        $schema = $page->toArray();
        if (!is_array($schema)) {
            throw new \LogicException('DeckCore resource page schema must compile to an array.');
        }
        return $schema;
    }

    /**
     * Query rows through the business hook after applying the trusted schema contract.
     *
     * @param array $params Raw request parameters.
     * @param callable|null $rows Optional compatibility hook receiving model and normalized parameters.
     * @return mixed
     */
    public function rows(array $params, ?callable $rows = null)
    {
        $schema = $this->schema();
        $params = ResourceRequestPolicy::listParams($params, $schema);
        if ($rows !== null) {
            return call_user_func($rows, call_user_func($this->modelFactory), $params);
        }
        return $this->capability('rows', $params);
    }

    /**
     * Save through the conventional `saveRow()` capability unless a legacy
     * Controller hook is explicitly supplied for a specialised resource.
     *
     * @param array $payload Normalized resource payload.
     * @param callable|null $save Optional compatibility hook receiving model and payload.
     * @return mixed
     */
    public function save(array $payload, ?callable $save = null)
    {
        if ($save !== null) {
            return call_user_func($save, call_user_func($this->modelFactory), $payload);
        }
        return $this->capability('saveRow', $payload);
    }

    /**
     * Load form-backed record data only after the action's own permission is checked.
     *
     * @param array $params Raw request parameters including `__fd_action`.
     * @return array
     */
    public function record(array $params)
    {
        $context = $this->recordActionContext($params);
        $permission = $context['permission'];
        $allowed = $permission === true;
        if (is_string($permission)) {
            $allowed = call_user_func($this->authorize, $permission, 'GET') === true;
        }
        if (!$allowed) {
            throw new DeckCoreApiException('FORBIDDEN', '没有权限查看该记录', 403);
        }

        $params = ResourceRequestPolicy::recordParams(
            $params,
            $context['rowKey'],
            !empty($context['recordQuery']) ? $context['recordQuery'] : []
        );
        $model = call_user_func($this->modelFactory);
        if (!is_object($model) || !is_callable([$model, 'detailRows'])) {
            throw new \LogicException('DeckCore resource record model must provide detailRows().');
        }
        return ['row' => $model->detailRows($params)];
    }

    /** @return mixed */
    public function fieldOptions(array $params)
    {
        return $this->modelCall('fieldOptions', $params);
    }

    /** @return mixed */
    public function uploadField(array $payload)
    {
        return $this->modelCall('uploadField', $payload);
    }

    /** @return mixed */
    public function inlineEdit(array $payload)
    {
        return $this->modelCall('inlineEdit', $payload);
    }

    /**
     * Dispatch a conventional resource capability through the resource Model.
     *
     * Capability names are supplied by the TP5 adapter for compatibility with
     * legacy routes, while authorization, scope, validation and side effects
     * remain owned by the Model implementation.
     *
     * @param string $method Model capability method name.
     * @param array $payload Normalized request payload.
     * @return mixed
     */
    public function capability($method, array $payload)
    {
        return $this->modelCall($method, $payload);
    }

    /**
     * Dispatch the standard preview/import pair used by resource batch flows.
     *
     * @param array|string $payload Adapted batch payload.
     * @param bool $preview Whether this is the preview phase.
     * @param string $previewToken Token returned by the preview phase.
     * @return mixed
     */
    public function batch($payload, $preview, $previewToken = '')
    {
        $model = call_user_func($this->modelFactory);
        if (!is_object($model) || !is_callable([$model, 'previewBatch'])
            || !is_callable([$model, 'importBatch'])) {
            throw new \LogicException('DeckCore resource model must provide previewBatch() and importBatch().');
        }

        if ($preview) {
            return $model->previewBatch($payload);
        }
        return $model->importBatch($payload, $previewToken);
    }

    /**
     * Execute export preparation while preserving the same filter schema as list queries.
     *
     * @param array $payload Raw export parameters.
     * @param callable|null $export Optional compatibility hook receiving model and normalized parameters.
     * @return mixed
     */
    public function export(array $payload, ?callable $export = null)
    {
        $schema = $this->schema();
        $payload = ResourceRequestPolicy::exportParams($payload, $schema);
        if ($export !== null) {
            return call_user_func($export, call_user_func($this->modelFactory), $payload);
        }
        return $this->capability('exportRows', $payload);
    }

    private function modelCall($method, array $payload)
    {
        $model = call_user_func($this->modelFactory);
        if (!is_object($model) || !is_callable([$model, $method])) {
            throw new \LogicException('DeckCore resource model must provide ' . $method . '().');
        }
        return $model->$method($payload);
    }

    private function recordActionContext(array $params)
    {
        $actionKey = isset($params['__fd_action']) ? trim((string)$params['__fd_action']) : '';
        if ($actionKey === '') {
            throw new \InvalidArgumentException('记录动作不能为空');
        }

        // Keep the raw declaration here: an unauthorized action must produce the
        // established FORBIDDEN response instead of leaking whether its form exists.
        $schema = $this->rawSchema();
        $rowKey = isset($schema['table']['rowKey']) ? $schema['table']['rowKey'] : '';
        if (is_array($rowKey)) {
            $rowKey = array_values(array_filter(array_map(function ($field) {
                return trim((string)$field);
            }, $rowKey), 'strlen'));
        } else {
            $rowKey = trim((string)$rowKey);
        }
        if ($rowKey === '' || $rowKey === []) {
            throw new \LogicException('DeckCore resource table row key must not be empty.');
        }

        $actions = isset($schema['actions']) && is_array($schema['actions']) ? $schema['actions'] : [];
        foreach ($actions as $action) {
            if (!is_array($action) || !isset($action['key']) || (string)$action['key'] !== $actionKey) {
                continue;
            }

            // Schema filtering is not a security boundary. Re-apply the same
            // business capability check before loading a record so a hidden
            // action cannot be invoked by forging __fd_action directly.
            if (!call_user_func($this->actionAllowed, $action)) {
                return ['permission' => false, 'rowKey' => $rowKey, 'recordQuery' => []];
            }

            $form = isset($action['form']) && is_string($action['form']) ? $action['form'] : '';
            if ($form === '' || !isset($schema['forms']) || !is_array($schema['forms'])
                || !isset($schema['forms'][$form])) {
                throw new \InvalidArgumentException('记录动作未绑定有效表单');
            }
            $scope = isset($action['scope']) ? (string)$action['scope'] : '';
            $recordQuery = isset($action['recordQuery']) && is_array($action['recordQuery'])
                ? $action['recordQuery'] : [];
            if ($scope !== 'row' && !($scope === 'toolbar' && $recordQuery)) {
                throw new \InvalidArgumentException('记录动作类型不正确');
            }
            $permission = isset($action['permission']) ? trim((string)$action['permission']) : '';
            if ($permission !== '') {
                return ['permission' => $permission, 'rowKey' => $rowKey, 'recordQuery' => $recordQuery];
            }
            if (isset($schema['permissions']) && array_key_exists($actionKey, $schema['permissions'])) {
                return [
                    'permission' => $schema['permissions'][$actionKey] === true,
                    'rowKey' => $rowKey,
                    'recordQuery' => $recordQuery,
                ];
            }
            throw new \LogicException('DeckCore record action permission must not be empty.');
        }
        throw new \InvalidArgumentException('记录动作不存在');
    }
}
