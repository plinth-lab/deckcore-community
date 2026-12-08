<?php

namespace Plinth\DeckCore\Core\Query;

use Plinth\DeckCore\Core\Search\SearchConditionBuilder as CoreSearchConditionBuilder;

/**
 * 兼容旧命名空间的搜索条件构建器。
 *
 * 新代码应优先使用 Core\Search\SearchConditionBuilder；这里仅保留旧业务调用期望的
 * field/operator/value 三元数组形状。
 */
class SearchConditionBuilder
{
    /**
     * Core 搜索条件构建器。
     *
     * @var CoreSearchConditionBuilder
     */
    private $builder;

    /**
     * 初始化兼容构建器。
     *
     * @param array $definitions 搜索字段定义。
     */
    public function __construct(array $definitions)
    {
        $this->builder = CoreSearchConditionBuilder::fromSchema($definitions);
    }

    /**
     * 构建旧 TP5 adapter 兼容条件数组。
     *
     * @param array $params 请求参数。
     * @return array 每项包含 field、operator、value。
     */
    public function build(array $params)
    {
        $conditions = $this->builder->build($params);
        $items = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition) || empty($condition['field'])) {
                continue;
            }
            $items[] = [
                'field' => $condition['field'],
                'operator' => isset($condition['operator']) ? $condition['operator'] : '=',
                'value' => array_key_exists('value', $condition) ? $condition['value'] : null,
            ];
        }
        return $items;
    }
}
