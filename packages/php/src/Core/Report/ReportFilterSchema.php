<?php

namespace Plinth\DeckCore\Core\Report;

/** 提取报表请求解析使用的结构化搜索声明，并标记服务端 schema 是否为权威权限源。 */
class ReportFilterSchema
{
    const AUTHORITATIVE_CONFIG_KEY = '__fd_filter_schema_authoritative';

    /**
     * 把 HTTP 入口注入的搜索声明写入报表配置，并保留“显式空 schema”语义。
     *
     * 页面数据和导出入口总会传入该键；直接调用旧 Model 时缺少该键，继续走
     * alias/dimension 兼容路径，不能仅凭空数组判断两种调用来源。
     */
    public static function applyToConfig(array $config, array $params)
    {
        $config['filter_schema'] = self::fromParams($params);
        $config[self::AUTHORITATIVE_CONFIG_KEY] = array_key_exists('__fd_filter_schema', $params);
        return $config;
    }

    /** 返回当前搜索 schema 是否由服务端页面入口显式注入。 */
    public static function isAuthoritative(array $config)
    {
        return !empty($config[self::AUTHORITATIVE_CONFIG_KEY]);
    }

    public static function fromParams(array $params)
    {
        return isset($params['__fd_filter_schema']) && is_array($params['__fd_filter_schema'])
            ? array_values($params['__fd_filter_schema'])
            : [];
    }

    public static function isQueryDisabled($field, array $schema)
    {
        $item = self::fieldSchema($field, $schema);
        return !empty($item) && array_key_exists('query', $item) && $item['query'] === false;
    }

    public static function queryField($field, array $schema)
    {
        $item = self::fieldSchema($field, $schema);
        return !empty($item['field']) ? (string)$item['field'] : (string)$field;
    }

    public static function isRange($field, array $schema)
    {
        $item = self::fieldSchema($field, $schema);
        return !empty($item['type']) && in_array($item['type'], [
            'dateRange', 'monthRange', 'dateTimeRange', 'numberRange', 'sliderRange',
        ], true);
    }

    private static function fieldSchema($field, array $schema)
    {
        $field = (string)$field;
        foreach ($schema as $item) {
            if (!is_array($item) || !isset($item['key'])) {
                continue;
            }
            if ((string)$item['key'] === $field) {
                return $item;
            }
        }
        return [];
    }
}
