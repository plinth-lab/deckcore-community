<?php

namespace Plinth\DeckCore\Core\Search;

/**
 * DeckCore 搜索请求值容器。
 *
 * 只保存前端传回的原始值，不表达数据库或框架查询语义。
 */
class SearchRequestValues
{
    /**
     * 前端请求值。
     *
     * @var array
     */
    private $values;

    /**
     * @param array $values 前端搜索请求值。
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * 返回请求值数组。
     *
     * @return array
     */
    public function toArray()
    {
        return $this->values;
    }
}
