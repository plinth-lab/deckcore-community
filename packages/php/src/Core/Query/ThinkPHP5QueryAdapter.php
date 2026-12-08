<?php

namespace Plinth\DeckCore\Core\Query;

/**
 * 兼容旧类名的 TP5 查询适配器。
 *
 * 新代码应使用 ThinkPHP5QueryApplier；这里保留历史 applyConditions/applyCondition 入口。
 */
class ThinkPHP5QueryAdapter
{
    /**
     * 批量应用条件。
     *
     * @param mixed $query TP5 查询构造器或兼容对象。
     * @param array $conditions 标准搜索条件数组。
     * @return mixed 原查询对象。
     */
    public static function applyConditions($query, array $conditions)
    {
        return ThinkPHP5QueryApplier::apply($query, $conditions);
    }

    /**
     * 应用单个条件。
     *
     * @param mixed $query TP5 查询构造器或兼容对象。
     * @param array $condition 标准搜索条件。
     * @return void
     */
    public static function applyCondition($query, array $condition)
    {
        ThinkPHP5QueryApplier::applyCondition($query, $condition);
    }
}
