<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\Auth\AuthManager;

/**
 * 资源页面动作的通用授权和 schema 裁剪策略。
 *
 * DeckCore 负责解释动作、绑定标准提交 API 和清理不可见引用；业务宿主只提供
 * 当前领域能力判断，提交动作本身仍必须在 Controller 中再次鉴权。
 */
class ResourceActionPolicy
{
    /**
     * Resolve action APIs and remove actions denied by route or domain policy.
     *
     * @param array $schema Compiled resource page schema.
     * @param callable $actionAllowed Business capability callback.
     * @param callable $resourceResolver Resource definition callback.
     * @return array
     */
    public static function resolve(array $schema, callable $actionAllowed, callable $resourceResolver)
    {
        $actions = isset($schema['actions']) ? $schema['actions'] : [];
        if (!is_array($actions)) {
            return $schema;
        }

        if (!isset($schema['permissions'])) {
            $schema['permissions'] = [];
        }

        $resource = null;
        $deniedActionKeys = [];
        foreach ($actions as $index => $action) {
            if (!is_array($action)) {
                continue;
            }

            if (!call_user_func($actionAllowed, $action)) {
                self::denyAction($schema, $deniedActionKeys, $action);
                continue;
            }

            $submitPermission = '';
            if (!empty($action['submit'])) {
                $submit = $action['submit'];
                $method = isset($submit['method']) ? trim((string)$submit['method']) : '';
                $submitPermission = isset($submit['permission']) ? trim((string)$submit['permission']) : '';
                if ($method === '') {
                    throw new \LogicException('DeckCore submitted action method must not be empty.');
                }

                if ($resource === null) {
                    $resource = call_user_func($resourceResolver);
                }
                if ($submitPermission === '' && is_callable([$resource, 'submittedActionPermission'])) {
                    $submitPermission = trim((string)$resource->submittedActionPermission($method));
                    if ($submitPermission !== '') {
                        $action['submit']['permission'] = $submitPermission;
                    }
                }
                $api = $resource->api($method);
                $action['api'] = $api;
                $action['type'] = 'command';
                if (!empty($action['preview'])) {
                    $action['previewApi'] = $api;
                }
            }

            $openPermission = isset($action['permission']) ? trim((string)$action['permission']) : '';
            $permissionKey = $openPermission === '' ? $submitPermission : $openPermission;
            if ($permissionKey === '') {
                $schema['actions'][$index] = $action;
                continue;
            }

            $allowed = true;
            if ($submitPermission !== '') {
                $allowed = AuthManager::authorize($submitPermission, 'POST');
            }
            if ($openPermission !== '' && !AuthManager::authorize($openPermission, 'GET')) {
                $allowed = false;
            }

            $action['permission'] = $permissionKey;
            if (!$allowed) {
                self::denyAction($schema, $deniedActionKeys, $action);
            }
            $schema['permissions'][$permissionKey] = $allowed;
            $schema['actions'][$index] = $action;
        }

        return $deniedActionKeys
            ? self::removeDeniedActions($schema, $deniedActionKeys)
            : $schema;
    }

    private static function denyAction(array &$schema, array &$deniedActionKeys, array $action)
    {
        $actionKey = isset($action['key']) ? (string)$action['key'] : '';
        if ($actionKey !== '') {
            $deniedActionKeys[$actionKey] = true;
        }
        $permission = isset($action['permission']) ? trim((string)$action['permission']) : '';
        if ($permission !== '') {
            $schema['permissions'][$permission] = false;
        }
    }

    private static function removeDeniedActions(array $schema, array $deniedActionKeys)
    {
        $visibleActions = [];
        $deniedForms = [];
        $visibleForms = [];
        foreach ($schema['actions'] as $action) {
            $actionKey = isset($action['key']) ? (string)$action['key'] : '';
            if (isset($deniedActionKeys[$actionKey])) {
                if (!empty($action['form'])) {
                    $deniedForms[(string)$action['form']] = true;
                }
                continue;
            }
            if (!empty($action['form'])) {
                $visibleForms[(string)$action['form']] = true;
            }
            $visibleActions[] = $action;
        }
        $schema['actions'] = $visibleActions;

        $pageFormKey = '';
        if (isset($schema['ui']) && is_array($schema['ui'])
            && isset($schema['ui']['pageForm']) && is_string($schema['ui']['pageForm'])) {
            $pageFormKey = (string)$schema['ui']['pageForm'];
        }
        if (!empty($schema['forms']) && is_array($schema['forms'])) {
            foreach ($deniedForms as $formKey => $unused) {
                if (!isset($visibleForms[$formKey]) && $formKey !== $pageFormKey) {
                    unset($schema['forms'][$formKey]);
                }
            }
        }

        if (empty($schema['table']['columns'])) {
            return $schema;
        }

        $visibleColumns = [];
        foreach ($schema['table']['columns'] as $column) {
            if (!is_array($column) || !isset($column['type'])) {
                $visibleColumns[] = $column;
                continue;
            }

            if ($column['type'] !== 'actions') {
                if (isset($column['cellAction']['action'])
                    && isset($deniedActionKeys[(string)$column['cellAction']['action']])) {
                    unset($column['cellAction']);
                }
                $visibleColumns[] = $column;
                continue;
            }

            $actionKeys = isset($column['actions']) ? (array)$column['actions'] : [];
            $column['actions'] = array_values(array_filter($actionKeys, function ($actionKey) use ($deniedActionKeys) {
                return !isset($deniedActionKeys[(string)$actionKey]);
            }));
            if ($column['actions']) {
                $visibleColumns[] = $column;
            }
        }
        $schema['table']['columns'] = $visibleColumns;

        return $schema;
    }
}
