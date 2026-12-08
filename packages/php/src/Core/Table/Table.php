<?php

namespace Plinth\DeckCore\Core\Table;

/** 低层表格 schema；业务页面通常应使用 PageTableBuilder 的具名列方法。 */
class Table
{
    private $rowKey;
    private $kind = 'data';
    private $selection = 'none';
    private $pagination = [
        'mode' => 'server',
        'pageSize' => 20,
        'pageSizes' => [20, 50, 100],
    ];
    private $layout = [];
    private $freeze = [];
    private $reorder = [];
    private $cell = [
        'copyEnabled' => true,
    ];
    private $columns = [];

    public static function make($rowKey)
    {
        return new self($rowKey);
    }

    public static function data($rowKey)
    {
        return (new self($rowKey))->kind('data');
    }

    public static function functional($rowKey)
    {
        return (new self($rowKey))->kind('functional');
    }

    public function __construct($rowKey)
    {
        $this->rowKey = $rowKey;
    }

    public function selection($selection)
    {
        $this->selection = $selection;
        return $this;
    }

    public function kind($kind)
    {
        $this->kind = $kind;
        return $this;
    }

    public function pageSize($pageSize)
    {
        $this->pagination['pageSize'] = (int)$pageSize;
        return $this;
    }

    public function pageSizes(array $pageSizes)
    {
        $this->pagination['pageSizes'] = array_values(array_map('intval', $pageSizes));
        return $this;
    }

    /**
     * 使用不计算真实总数的服务端分页。
     *
     * 资源端点读取 pageSize + 1 行并返回 hasMore，页面只展示上一页/下一页。
     *
     * @return $this
     */
    public function simplePagination()
    {
        $this->pagination['mode'] = 'server';
        $this->pagination['totalMode'] = 'none';
        return $this;
    }

    public function multiline($enabled = true, $preserveEmptyLines = true)
    {
        $this->layout['multiline'] = [
            'enabled' => (bool)$enabled,
            'preserveEmptyLines' => (bool)$preserveEmptyLines,
            'rowHeightBy' => 'maxLineCount',
            'verticalAlignRest' => 'middle',
            'lineHeight' => 20,
            'minLines' => 1,
            'maxLines' => 8,
            'overflow' => 'expand',
        ];
        return $this;
    }

    public function freezeColumns($left, $lockReorder = true, $lockVisibility = true)
    {
        $this->freeze['columns'] = [
            'left' => (int)$left,
            'lockReorder' => (bool)$lockReorder,
            'lockVisibility' => (bool)$lockVisibility,
        ];
        return $this;
    }

    public function freezeRows($top, $lockDrag = true)
    {
        $this->freeze['rows'] = [
            'top' => (int)$top,
            'lockDrag' => (bool)$lockDrag,
        ];
        return $this;
    }

    public function reorder($columns, $rows)
    {
        $this->reorder = [
            'columns' => (bool)$columns,
            'rows' => (bool)$rows,
        ];
        return $this;
    }

    public function cellCopy($enabled = true)
    {
        $this->cell['copyEnabled'] = (bool)$enabled;
        return $this;
    }

    public function column(Column $column)
    {
        $this->columns[] = $column->toArray();
        return $this;
    }

    public function toArray()
    {
        $schema = [
            'kind' => $this->kind,
            'rowKey' => $this->rowKey,
            'selection' => $this->selection,
            'pagination' => $this->pagination,
            'cell' => $this->cell,
            'columns' => $this->columns,
        ];

        if (!empty($this->layout)) {
            $schema['layout'] = $this->layout;
        }
        if (!empty($this->freeze)) {
            $schema['freeze'] = $this->freeze;
        }
        if (!empty($this->reorder)) {
            $schema['reorder'] = $this->reorder;
        }

        return $schema;
    }
    /**
     * 设置未声明固定宽度列的自动宽度上限，单位 px；默认 300。
     * 例如 $table->autoWidthMax(400)，用户拖拽和 Column::width() 优先。
     * @param int $width 至少 80px。
     * @return $this
     */
    public function autoWidthMax($width = 300)
    {
        $this->layout['autoWidthMax'] = max(80, (int)$width);
        return $this;
    }
}
