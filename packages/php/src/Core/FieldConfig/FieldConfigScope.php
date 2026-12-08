<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * 字段配置归属的业务展示名。
 *
 * 配置归属使用 scope_key 持久化；旧版 table_name 只作为读取兼容入口。
 */
class FieldConfigScope
{
    /**
     * 返回配置归属的界面显示名。
     *
     * @param string $scopeKey 字段配置持久化的作用域键。
     * @return string
     */
    public static function label($scopeKey)
    {
        $scopeKey = trim((string)$scopeKey);
        if ($scopeKey === '' || $scopeKey === 'all') {
            return '所有功能共用';
        }

        $labels = self::options();
        if (isset($labels[$scopeKey])) {
            return $labels[$scopeKey];
        }

        if (strpos($scopeKey, 'module:') === 0) {
            return '模块：' . substr($scopeKey, 7);
        }
        if (strpos($scopeKey, 'feature:') === 0) {
            return '功能：' . substr($scopeKey, 8);
        }
        return '表：' . $scopeKey;
    }

    /**
     * 返回字段编辑表单可选择的配置归属。
     *
     * @return array 内部键 => 中文业务名称。
     */
    public static function options()
    {
        return ['all' => '所有功能共用'] + self::hostOptions('scopeOptions');
    }

    /**
     * 返回通用字段的模块选项。
     *
     * @return array
     */
    public static function moduleOptions()
    {
        return self::hostOptions('moduleOptions');
    }

    private static function hostOptions($key)
    {
        $val = HostRuntime::config('flowdesk.fieldConfig.' . $key);
        if (is_array($val)) {
            return $val;
        }
        $fromDeckCore = DeckCore::get()->config()->get('fieldConfig.' . $key);
        return is_array($fromDeckCore) ? $fromDeckCore : [];
    }

    /**
     * 返回配置归属的通用说明。
     *
     * @return string
     */
    public static function help()
    {
        return '表字段使用对应表名；通用字段可按所有功能、模块或具体功能限制使用，功能范围优先级最高。';
    }

    /**
     * 返回编辑表单中的字段归属说明。
     *
     * @return string
     */
    public static function note()
    {
        return '表字段选择实际业务表；通用字段选择所有功能、模块或具体功能。';
    }
}
