<?php

namespace Plinth\DeckCore\Core\Page;

use Plinth\DeckCore\Core\Filter\Filter;

/**
 * 页面搜索区构建器。
 *
 * 业务 controller 通过具名方法声明搜索项，输出仍保持 DeckCore 前端现有
 * filters schema。
 */
class PageFilterBuilder
{
    private $filters = [];

    /**
     * 添加文本搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function text($key, $label = '')
    {
        return $this->add(Filter::text($key, $label));
    }

    /**
     * 添加下拉搜索。默认单选，通过 Filter::multiple() 开启多选。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function select($key, $label = '')
    {
        return $this->add(Filter::select($key, $label));
    }

    /**
     * 添加单选下拉搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function singleSelect($key, $label = '')
    {
        return $this->add(Filter::select($key, $label));
    }

    /**
     * 添加多选下拉搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function multiSelect($key, $label = '')
    {
        return $this->add(Filter::select($key, $label)->multiple());
    }

    /**
     * 添加平铺复选框搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function checkboxGroup($key, $label = '')
    {
        return $this->add(Filter::checkboxGroup($key, $label));
    }

    /**
     * 添加树形选择搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function treeSelect($key, $label = '')
    {
        return $this->add(Filter::select($key, $label)->multiple());
    }

    /**
     * 添加日期范围搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function dateRange($key, $label = '')
    {
        return $this->add(Filter::dateRange($key, $label));
    }

    /**
     * 添加按周选择的日期范围；值仍为 YYYY-MM-DD，不联动维度。
     *
     * @param string $key 查询字段，服务端负责周界归整。
     * @param string $label 显示名称。
     * @return Filter
     */
    public function weekRange($key, $label = '')
    {
        return $this->add(Filter::weekRange($key, $label));
    }

    /**
     * 添加月份范围搜索，值格式固定为 YYYY-MM。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function monthRange($key, $label = '')
    {
        return $this->add(Filter::monthRange($key, $label));
    }

    /**
     * 添加时间范围搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function dateTimeRange($key, $label = '')
    {
        return $this->add(Filter::dateTimeRange($key, $label));
    }

    /**
     * 添加数字范围搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function numberRange($key, $label = '')
    {
        return $this->add(Filter::numberRange($key, $label));
    }

    /**
     * 添加开关搜索。
     *
     * @param string $key 字段标识。
     * @param string $label 页面显示名称。
     * @return Filter
     */
    public function switchField($key, $label = '')
    {
        return $this->add(Filter::switchField($key, $label));
    }

    /**
     * 收集搜索项。
     *
     * @return Filter
     */
    private function add(Filter $filter)
    {
        $this->filters[] = $filter;
        return $filter;
    }

    public function toArray()
    {
        $items = [];
        foreach ($this->filters as $filter) {
            $items[] = $filter->toArray();
        }

        return $items;
    }
}
