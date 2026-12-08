<?php

namespace Plinth\DeckCore\Core\Resource;

/**
 * Normalize request metadata shared by standard resource endpoints.
 *
 * The policy keeps user-facing resource values intact while making server-owned
 * filter and record metadata authoritative. Controllers only provide the raw
 * TP5 request and the already compiled schema/context.
 */
class ResourceRequestPolicy
{
    /**
     * Add the server-owned filter contract used by resource list queries.
     *
     * @param array $params Raw query parameters.
     * @param array $schema Compiled page schema.
     * @return array
     */
    public static function listParams(array $params, array $schema)
    {
        $params['__fd_filter_schema'] = self::filterSchema($schema);
        $params['__fd_list_fields'] = self::listFields($schema);
        $pagination = isset($schema['table']['pagination']) && is_array($schema['table']['pagination'])
            ? $schema['table']['pagination']
            : [];
        if (isset($pagination['totalMode']) && $pagination['totalMode'] === 'fixed') {
            $params['__fd_pagination_total_mode'] = 'fixed';
            $params['__fd_pagination_fake_total'] = isset($pagination['fakeTotal'])
                ? max(0, (int)$pagination['fakeTotal']) : 2500;
        } elseif (isset($pagination['totalMode']) && $pagination['totalMode'] === 'none') {
            $params['__fd_pagination_total_mode'] = 'none';
            unset($params['__fd_pagination_fake_total']);
        } else {
            unset($params['__fd_pagination_total_mode']);
            unset($params['__fd_pagination_fake_total']);
        }
        return $params;
    }

    /**
     * Return the server-owned table response fields in declared order.
     *
     * Client column preferences are display-only and must never widen this
     * list. The row key is retained even when it is not a visible column so
     * the table can still identify rows for actions and selection.
     *
     * @param array $schema Compiled page schema.
     * @return array
     */
    public static function listFields(array $schema)
    {
        $table = isset($schema['table']) && is_array($schema['table']) ? $schema['table'] : [];
        $columns = isset($table['columns']) && is_array($table['columns']) ? $table['columns'] : [];
        $fields = [];
        foreach ($columns as $column) {
            if (!is_array($column) || !isset($column['key'])) {
                continue;
            }
            $key = trim((string)$column['key']);
            if ($key !== '' && !isset($fields[$key])) {
                $fields[$key] = true;
            }

            // 列内动作可能读写与展示列不同的原字段（如 typeLabel 展示 type）。
            // 这些字段是动作渲染契约的一部分，必须随列表响应返回。
            $cellAction = $column['cellAction'] ?? null;
            if (is_array($cellAction) && isset($cellAction['field'])) {
                $actionField = trim((string)$cellAction['field']);
                if ($actionField !== '' && !isset($fields[$actionField])) {
                    $fields[$actionField] = true;
                }
            }
        }
        if (isset($table['rowKey'])) {
            $rowKey = trim((string)$table['rowKey']);
            if ($rowKey !== '') {
                $fields = [$rowKey => true] + $fields;
            }
        }
        // Batch actions may submit a server-declared key distinct from rowKey
        // (for example a role's reversible transferKey). Preserve only that
        // declared field; business PII policy still removes forbidden values.
        if (isset($table['selectionKey']) && is_string($table['selectionKey'])) {
            $selectionKey = trim($table['selectionKey']);
            if ($selectionKey !== '') {
                $fields[$selectionKey] = true;
            }
        }

        self::appendActionListFields($fields, $schema);

        return array_keys($fields);
    }

    /**
     * 补充已授权动作依赖的列表行字段：
     * 1. 动作显式声明的 payloadFields（无表单行动作、单元格动作或快捷表单隐藏字段）；
     * 2. navigate 行动作声明的目标标签页与筛选条件字段；
     * 3. 页面未提供 api.record 时，有表单行动作绑定表单中的字段（供前端用列表行初始化表单）。
     *
     * 调用方传入的 $schema 已由 ResourceActionPolicy 移除无权限动作和表单，
     * 因此无权操作该动作的账号不会借此扩大列表字段返回范围。
     *
     * @param array $fields 目标字段集合（按 key 去重）。
     * @param array $schema 已编译并经权限过滤的页面 schema。
     * @return void
     */
    private static function appendActionListFields(array &$fields, array $schema)
    {
        $actions = isset($schema['actions']) && is_array($schema['actions']) ? $schema['actions'] : [];
        if (!$actions) {
            return;
        }
        $hasRecordApi = !empty($schema['api']['record']);
        $forms = isset($schema['forms']) && is_array($schema['forms']) ? $schema['forms'] : [];

        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }
            if (!empty($action['payloadFields']) && is_array($action['payloadFields'])) {
                foreach ($action['payloadFields'] as $field) {
                    $name = trim((string)$field);
                    if ($name !== '' && !isset($fields[$name])) {
                        $fields[$name] = true;
                    }
                }
            }
            if (isset($action['navigation']) && is_array($action['navigation'])) {
                foreach (['tabField', 'filtersField'] as $navKey) {
                    if (isset($action['navigation'][$navKey])) {
                        $name = trim((string)$action['navigation'][$navKey]);
                        if ($name !== '' && !isset($fields[$name])) {
                            $fields[$name] = true;
                        }
                    }
                }
            }
            if (!$hasRecordApi
                && isset($action['scope']) && $action['scope'] === 'row'
                && !empty($action['form']) && is_string($action['form'])
                && isset($forms[$action['form']]) && is_array($forms[$action['form']])) {
                self::appendFormFieldKeys($fields, $forms[$action['form']]);
            }
        }
    }

    /**
     * 收集单个表单定义内的字段 key。
     *
     * @param array $fields 目标字段集合。
     * @param array $form 单个表单 schema。
     * @return void
     */
    private static function appendFormFieldKeys(array &$fields, array $form)
    {
        if (!empty($form['fields']) && is_array($form['fields'])) {
            foreach ($form['fields'] as $field) {
                $name = is_array($field) && isset($field['key']) ? trim((string)$field['key']) : '';
                if ($name !== '' && !isset($fields[$name])) {
                    $fields[$name] = true;
                }
            }
        }
        if (!empty($form['sections']) && is_array($form['sections'])) {
            foreach ($form['sections'] as $section) {
                if (!is_array($section) || empty($section['fields']) || !is_array($section['fields'])) {
                    continue;
                }
                foreach ($section['fields'] as $field) {
                    $name = is_array($field) && isset($field['key']) ? trim((string)$field['key']) : '';
                    if ($name !== '' && !isset($fields[$name])) {
                        $fields[$name] = true;
                    }
                }
            }
        }
    }

    /**
     * Add the server-owned filter contract used by resource exports.
     *
     * Export selection and date guards remain in the resource model; this
     * method only protects the schema boundary shared by list and export.
     *
     * @param array $params Raw export parameters.
     * @param array $schema Compiled page schema.
     * @return array
     */
    public static function exportParams(array $params, array $schema)
    {
        $params['__fd_filter_schema'] = self::filterSchema($schema);
        return $params;
    }

    /**
     * Build the canonical detail request after action-level authorization.
     *
     * @param array $params Raw query parameters.
     * @param mixed $rowKey Resource table row key.
     * @param array $recordQuery Additional server-derived lookup constraints.
     * @return array
     */
    public static function recordParams(array $params, $rowKey, array $recordQuery = [])
    {
        foreach ($recordQuery as $field => $value) {
            $params[(string)$field] = $value;
        }
        $params['__fd_row_key'] = $rowKey;
        return $params;
    }

    /**
     * Return only the server-compiled filter declaration.
     *
     * @param array $schema Compiled page schema.
     * @return array
     */
    private static function filterSchema(array $schema)
    {
        return isset($schema['filters']) && is_array($schema['filters'])
            ? $schema['filters']
            : [];
    }
}
