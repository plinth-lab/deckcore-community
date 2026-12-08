<?php

namespace Plinth\DeckCore\Core\Form;

use Plinth\DeckCore\Core\Table\Column;

/**
 * 表单选择表格列 Builder。
 *
 * 最小用法：`$field->columns(function (SelectionTableBuilder $table) {
 *     $table->text('order_sn', '订单号');
 *     $table->money('amount_usd', '金额')->alignRight();
 * });`。
 */
class SelectionTableBuilder
{
    private $columns = [];

    /** 添加文本展示列。 */
    public function text($key, $title)
    {
        return $this->addColumn(Column::text($key, $title));
    }

    /** 添加金额展示列。 */
    public function money($key, $title)
    {
        return $this->addColumn(Column::money($key, $title));
    }

    /** 添加紧凑状态标签列。 */
    public function tag($key, $title)
    {
        return $this->addColumn(Column::tag($key, $title));
    }

    /** @return array 表单选择表格列 Schema。 */
    public function toArray()
    {
        return array_map(function (Column $column) {
            return $column->toArray();
        }, $this->columns);
    }

    /** @return Column 返回列实例以继续配置宽度和对齐。 */
    private function addColumn(Column $column)
    {
        $this->columns[] = $column;
        return $column;
    }
}
