<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * 报表字段选项的通用请求策略。
 *
 * 报表 Controller 只提供业务声明和少量适配回调；字段是否声明、依赖参数、
 * 字段配置读取以及数据范围失败闭环由 DeckCore 统一处理。
 */
class ReportFieldOptionsPolicy
{
    /**
     * Resolve one server-owned report option request.
     *
     * @param array $params Raw request values.
     * @param array $filterDefinitions Declared report filters keyed by field code.
     * @param array $columnKeys Declared report dimensions keyed by field code.
     * @param array $sourceAliases Server-owned option source aliases.
     * @param callable $localOptions Local business option callback.
     * @param string $scopeKey Field configuration scope.
     * @param object $support FieldConfigSupport-compatible adapter.
     * @param array $context Feature/module context for field configuration lookup.
     * @param callable $runtimeFilterKeys Runtime dependency filter callback.
     * @param callable $scopeConditions Data-scope condition callback.
     * @return array|mixed
     */
    public static function resolve(
        array $params,
        array $filterDefinitions,
        array $columnKeys,
        array $sourceAliases,
        callable $localOptions,
        $scopeKey,
        $support,
        array $context,
        callable $runtimeFilterKeys,
        callable $scopeConditions
    )
    {
        $fieldCode = isset($params['field_code'])
            ? trim((string)$params['field_code'])
            : (isset($params['field_key']) ? trim((string)$params['field_key']) : '');
        $localResult = $fieldCode === '' ? null : call_user_func($localOptions, $fieldCode);
        if (is_array($localResult)) {
            return $localResult;
        }

        $declaredFieldCode = isset($sourceAliases[$fieldCode])
            ? (string)$sourceAliases[$fieldCode]
            : $fieldCode;
        if ($fieldCode === ''
            || (!isset($filterDefinitions[$declaredFieldCode]) && !isset($columnKeys[$declaredFieldCode]))) {
            throw new DeckCoreApiException(
                'FIELD_OPTION_FORBIDDEN',
                '当前报表未声明该选项字段',
                403,
                ['field' => $fieldCode],
                false
            );
        }

        $params['scope_key'] = (string)$scopeKey;
        $params['field_code'] = $fieldCode;
        unset($params['table_name'], $params['field_key']);
        $field = $support->findFieldForOptions($params['scope_key'], $fieldCode, $context);
        $params['__fd_context'] = $context;
        $conditions = [];
        if (!empty($field['allow_data_scope'])) {
            $conditions = call_user_func($scopeConditions, $params);
            if (!is_array($conditions)) {
                $conditions = [['field' => '', 'operator' => 'denyAll', 'value' => []]];
            }
        }

        return $support->options(
            $params,
            call_user_func($runtimeFilterKeys, $declaredFieldCode),
            $conditions
        );
    }
}
