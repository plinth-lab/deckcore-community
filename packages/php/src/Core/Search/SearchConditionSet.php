<?php

namespace Plinth\DeckCore\Core\Search;

/**
 * DeckCore 框架无关搜索条件集合。
 */
class SearchConditionSet
{
    /**
     * 标准条件数组。
     *
     * @var array
     */
    private $conditions;

    /**
     * @param array $conditions 标准条件数组。
     */
    public function __construct(array $conditions)
    {
        $this->conditions = array_values($conditions);
    }

    /**
     * 返回标准条件数组。
     *
     * @return array
     */
    public function toArray()
    {
        return $this->conditions;
    }
}
