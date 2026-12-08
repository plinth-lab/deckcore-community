<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Page\PageTableBuilder;

/**
 * 将 Model 的中性报表列声明映射为 DeckCore 表格列。
 *
 * 该 Runtime 只处理通用列类型和展示元数据；业务 Controller 可以在
 * `addReportColumn()` 中覆写特殊列，并通过 parent 保留默认映射。
 */
class ReportColumnRuntime
{
    /**
     * Add one report column to a DeckCore table builder.
     *
     * @param PageTableBuilder $table DeckCore table builder.
     * @param array $column Model-owned neutral column declaration.
     * @return mixed DeckCore column builder.
     */
    public function add(PageTableBuilder $table, array $column)
    {
        $key = isset($column['key']) ? (string)$column['key'] : '';
        $title = isset($column['title']) ? (string)$column['title'] : $key;
        $type = isset($column['type']) ? (string)$column['type'] : 'text';
        if ($type === 'multiline') {
            $builder = $table->metricGroup($key, $title, isset($column['metricLines']) ? $column['metricLines'] : []);
        } elseif ($type === 'detail') {
            $builder = $table->detail($key, $title);
            if (!empty($column['detail']['mode'])) {
                $builder->detailMode($column['detail']['mode']);
            }
        } elseif ($type === 'link') {
            $builder = $table->link($key, $title);
        } elseif ($type === 'image') {
            $builder = $table->image($key, $title);
        } elseif ($type === 'media') {
            $builder = $table->media($key, $title);
        } elseif ($type === 'tag') {
            $builder = $table->tag($key, $title);
        } elseif ($type === 'money') {
            $builder = $table->money($key, $title);
        } elseif ($type === 'html') {
            $builder = $table->html($key, $title);
        } else {
            $builder = $table->text($key, $title);
        }
        if (!empty($column['reportRole'])) {
            $builder->reportRole($column['reportRole']);
        }
        if (!empty($column['width'])) {
            $builder->width($column['width']);
        }
        if (!empty($column['maxWidth'])) {
            $builder->maxWidth($column['maxWidth']);
        }
        if (!empty($column['help'])) {
            $builder->help($column['help']);
        }
        if (!empty($column['sort']) && is_array($column['sort'])) {
            $builder->sortPolicy(
                isset($column['sort']['empty']) ? $column['sort']['empty'] : 'last',
                isset($column['sort']['multiLine']) ? $column['sort']['multiLine'] : 'plainText'
            );
        }
        return $builder;
    }

    /**
     * Convert dynamic Model columns into the same table-column schema as page schema.
     *
     * @param array $result Model report result containing optional `columns`.
     * @param callable $columnAdder Receives table builder and one valid column.
     * @return array
     */
    public function decorateResult(array $result, callable $columnAdder)
    {
        if (empty($result['columns']) || !is_array($result['columns'])) {
            return $result;
        }
        $table = new PageTableBuilder('__fd_report_row_id', 'data');
        foreach ($result['columns'] as $column) {
            if (is_array($column) && isset($column['key']) && isset($column['title'])) {
                call_user_func($columnAdder, $table, $column);
            }
        }
        $tableSchema = $table->toArray();
        $result['columns'] = isset($tableSchema['columns']) ? $tableSchema['columns'] : [];
        return $result;
    }
}
