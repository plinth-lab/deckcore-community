<?php

namespace Plinth\DeckCore\Core\Page;

use Plinth\DeckCore\Core\Table\Column;

/**
 * 页面表格构建器。
 *
 * 业务代码通过 `$table->text()`、`$table->actions()` 直接声明列，
 * 不需要再手动嵌套 `Table::...` 和 `Column::...`。
 */
class PageTableBuilder
{
    private $rowKey;
    private $selectionKey;
    private $kind;
    private $selection = 'none';
    private $pagination = [
        'mode' => 'server',
        'pageSize' => 20,
        'pageSizes' => [20, 50, 100],
    ];
    private $sort = [];
    private $layout = [];
    private $freeze = [];
    private $reorder = [];
    private $cell = [
        'copyEnabled' => true,
    ];
    private $export = [];
    private $chart = [];
    private $columns = [];
    private $cellActionDefinitions = [];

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

    /**
     * 声明表格稳定行键。
     *
     * 字符串表示单字段键；字段数组表示真实复合业务键。浏览器可以内部序列化复合键用于
     * DOM 和行索引，但详情与动作请求必须分别提交数组中的字段，不生成业务哈希列。
     *
     * @param string|string[] $rowKey
     * @param string $kind
     */
    public function __construct($rowKey, $kind = 'functional')
    {
        $this->rowKey = $rowKey;
        $this->kind = $kind === 'data' ? 'data' : 'functional';
    }

    /**
     * 设置分页大小。
     *
     * @return $this
     */
    public function pageSize($pageSize)
    {
        $this->pagination['pageSize'] = (int)$pageSize;
        return $this;
    }

    /**
     * 设置分页可选项。
     *
     * @return $this
     */
    public function pageSizes(array $pageSizes)
    {
        $this->pagination['pageSizes'] = array_values(array_map('intval', $pageSizes));
        return $this;
    }

    /**
     * 使用不计算真实总数的服务端分页。
     *
     * 后端读取 pageSize + 1 行判断 hasMore，适合用户、订单等 COUNT 成本高的事实表。
     *
     * @return $this
     */
    public function simplePagination()
    {
        $this->pagination['mode'] = 'server';
        $this->pagination['totalMode'] = 'none';
        return $this;
    }

    /**
     * 使用固定伪总数的服务端分页；只读取当前页，不执行 COUNT 或额外行探测。
     *
     * @param int $total 页面展示用的固定总数。
     * @return $this
     */
    public function fixedTotalPagination($total = 2500)
    {
        $this->pagination['mode'] = 'server';
        $this->pagination['totalMode'] = 'fixed';
        $this->pagination['fakeTotal'] = max(0, (int)$total);
        return $this;
    }

    /**
     * 关闭分页，整批结果交由前端排序和导出。
     *
     * @return $this
     */
    public function noPagination()
    {
        $this->pagination['mode'] = 'none';
        return $this;
    }

    /**
     * 无分页表按块从后端读取，最终仍由前端持有完整结果并排序。
     *
     * @return $this
     */
    public function chunked($chunkSize = 1000)
    {
        $this->pagination['mode'] = 'none';
        $this->pagination['chunkSize'] = max(1, (int)$chunkSize);
        return $this;
    }

    /**
     * 即使页面读取完整结果，排序仍重新请求后端。
     *
     * 适合小计 + 明细等带业务分组的报表；后端必须读取 sort_field/sort_order，
     * 返回已经按业务分组排好的完整结果。
     *
     * @return $this
     */
    public function serverSort()
    {
        $this->sort['mode'] = 'server';
        return $this;
    }

    /**
     * 前端排序后按当前显示顺序重写排名字段。
     *
     * 例如完整加载的排行榜使用 `$table->clientRank('rank_no')`，点击表头不再查询后端，
     * 但第一行到最后一行仍显示连续的 1..N。
     *
     * @param string $rankKey 排名字段 key。
     * @return $this
     */
    public function clientRank($rankKey)
    {
        $rankKey = trim((string)$rankKey);
        if ($rankKey === '') {
            throw new \InvalidArgumentException('DeckCore client rank key must not be empty.');
        }
        unset($this->sort['mode']);
        $this->sort['rankKey'] = $rankKey;
        return $this;
    }

    /**
     * 声明前端分组排序：以组首行排序各组，组内保持组首固定并排序明细。
     *
     * 例如业绩报表可按月份和母游戏分组，以 `row_type=subtotal` 标记产品小计。
     *
     * @param string[] $groupKeys 构成稳定组身份的字段。
     * @param string $headerField 识别组首行的字段。
     * @param string $headerValue 识别组首行的字段值。
     * @return $this
     */
    public function groupedClientSort(array $groupKeys, $headerField, $headerValue)
    {
        $groupKeys = array_values(array_unique(array_filter(array_map(function ($key) {
            return trim((string)$key);
        }, $groupKeys), 'strlen')));
        $headerField = trim((string)$headerField);
        $headerValue = trim((string)$headerValue);
        if (!$groupKeys || $headerField === '' || $headerValue === '') {
            throw new \InvalidArgumentException('DeckCore grouped client sort requires group keys and a header marker.');
        }
        unset($this->sort['mode']);
        $this->sort['group'] = [
            'keys' => $groupKeys,
            'headerField' => $headerField,
            'headerValue' => $headerValue,
        ];
        return $this;
    }

    /**
     * 设置行选择模式：none、single、multiple。
     *
     * @return $this
     */
    public function selection($selection)
    {
        $this->selection = $selection;
        return $this;
    }

    /**
     * 设置批量动作提交的业务主键，默认回退到 rowKey。
     *
     * 适用于表格用复合键或哈希保持行稳定，但写操作必须提交数据库整数 ID 的页面。
     *
     * @param string $selectionKey 行数据中用于 selected_ids/selected_revisions 的字段。
     * @return $this
     */
    public function selectionKey($selectionKey)
    {
        $selectionKey = trim((string)$selectionKey);
        if ($selectionKey === '') {
            throw new \InvalidArgumentException('DeckCore table selection key must not be empty.');
        }
        $this->selectionKey = $selectionKey;
        return $this;
    }

    /**
     * 开启多行文本行高自适应。
     *
     * @return $this
     */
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

    /**
     * 冻结左侧列。
     *
     * @return $this
     */
    public function freezeColumns($left, $lockReorder = true, $lockVisibility = true)
    {
        $this->freeze['columns'] = [
            'left' => (int)$left,
            'lockReorder' => (bool)$lockReorder,
            'lockVisibility' => (bool)$lockVisibility,
        ];
        return $this;
    }

    /**
     * 冻结顶部行。
     *
     * @return $this
     */
    public function freezeRows($top, $lockDrag = true)
    {
        $this->freeze['rows'] = [
            'top' => (int)$top,
            'lockDrag' => (bool)$lockDrag,
        ];
        return $this;
    }

    /**
     * 开启列拖拽排序。
     *
     * @return $this
     */
    public function reorderColumns($enabled = true)
    {
        $this->reorder = [
            'columns' => (bool)$enabled,
            'rows' => false,
        ];
        return $this;
    }

    /**
     * 开启单元格复制。
     *
     * @return $this
     */
    public function cellCopy($enabled = true)
    {
        $this->cell['copyEnabled'] = (bool)$enabled;
        return $this;
    }

    /**
     * Enable or disable the table cell context menu.
     *
     * Report pages can disable it when the copy/zoom menu adds little value and
     * its per-cell listeners would compete with high-frequency virtual scrolling.
     *
     * @param bool $enabled False removes cell context/long-press menu behavior; header menus are unaffected.
     * @return $this
     */
    public function contextMenu($enabled = true)
    {
        $this->cell['contextMenu'] = (bool)$enabled;
        return $this;
    }

    /**
     * 设置前端和服务端一致的导出明细行上限；0 表示不限制。
     *
     * @return $this
     */
    public function exportMaxRows($maxRows)
    {
        $this->export['maxRows'] = max(0, (int)$maxRows);
        return $this;
    }

    /**
     * 声明导出格式；Excel 优先作为默认格式，CSV 作为兼容选项。
     *
     * @param string[] $formats 当前支持 excel 和 csv。
     * @return $this
     */
    public function exportFormats(array $formats)
    {
        $allowed = ['excel', 'csv'];
        $normalized = [];
        foreach ($formats as $format) {
            $format = strtolower(trim((string)$format));
            if ($format === 'xlsx') {
                $format = 'excel';
            }
            if (in_array($format, $allowed, true) && !in_array($format, $normalized, true)) {
                $normalized[] = $format;
            }
        }
        if (count($normalized) > 1 && in_array('excel', $normalized, true)) {
            $normalized = array_values(array_unique(array_merge(['excel'], $normalized)));
        }
        $this->export['formats'] = empty($normalized) ? ['excel'] : $normalized;
        return $this;
    }

    /**
     * 开启图表 SVG 和数据下载。
     *
     * @return $this
     */
    public function chartDownloads($enabled = true)
    {
        $this->chart['downloads'] = (bool)$enabled;
        return $this;
    }

    /**
     * 声明由多个表格字段拼成的图表横轴。
     *
     * 例如客服报表可使用
     * `$table->chartDimension('mother_owner', '母游戏 / 客服', ['mother_detail', 'owner_summary'])`
     * 避免同一母游戏的多名客服被画成无法区分的重复横轴。
     *
     * @param string $key 图表内部维度 key，不要求是表格实体列。
     * @param string $title 维度选择器和横轴标题。
     * @param string[] $fields 按顺序参与拼接的表格字段。
     * @param string $separator 非空字段之间的分隔符。
     * @return $this
     */
    public function chartDimension($key, $title, array $fields, $separator = ' / ')
    {
        $key = trim((string)$key);
        $title = trim((string)$title);
        $fields = array_values(array_unique(array_filter(array_map(function ($field) {
            return trim((string)$field);
        }, $fields), 'strlen')));
        if ($key === '' || $title === '' || !$fields) {
            throw new \InvalidArgumentException('DeckCore chart dimension requires key, title and fields.');
        }
        if (!isset($this->chart['dimensions'])) {
            $this->chart['dimensions'] = [];
        }
        $this->chart['dimensions'][] = [
            'key' => $key,
            'title' => $title,
            'fields' => $fields,
            'separator' => (string)$separator,
        ];
        return $this;
    }

    /**
     * 设置图表首次打开时的业务维度和指标；无效 key 由浏览器回退到首个可用项。
     *
     * @param string $dimensionKey 普通列 key 或 chartDimension() 声明的复合 key。
     * @param string[] $metricKeys 普通指标 key；多行指标使用 `column::child`。
     * @return $this
     */
    public function chartDefaults($dimensionKey, array $metricKeys)
    {
        $dimensionKey = trim((string)$dimensionKey);
        $metricKeys = array_values(array_unique(array_filter(array_map(function ($key) {
            return trim((string)$key);
        }, $metricKeys), 'strlen')));
        if ($dimensionKey === '' || !$metricKeys) {
            throw new \InvalidArgumentException('DeckCore chart defaults require a dimension and metrics.');
        }
        $this->chart['defaultDimension'] = $dimensionKey;
        $this->chart['defaultMetrics'] = $metricKeys;
        return $this;
    }

    /**
     * 声明业务保序漏斗；主步骤和分支步骤都使用报表原子指标 key。
     *
     * @param array $mainSteps 成功主链，按业务顺序展示。
     * @param array $branchSteps 独立失败/旁路分支。
     * @return $this
     */
    public function funnelChart(array $mainSteps, array $branchSteps = [])
    {
        $this->chart['types'] = ['bar', 'line', 'area', 'stacked', 'funnel'];
        $this->chart['defaultType'] = 'funnel';
        $this->chart['funnel'] = [
            'mainSteps' => array_values($mainSteps),
            'branchSteps' => array_values($branchSteps),
        ];
        return $this;
    }

    /**
     * 添加普通文本列。
     *
     * @return Column
     */
    public function text($key, $title)
    {
        return $this->addColumn(Column::text($key, $title));
    }

    /**
     * 添加链接列。
     *
     * @return Column
     */
    public function link($key, $title)
    {
        return $this->addColumn(Column::link($key, $title));
    }

    /**
     * 添加安全图片列；业务数据必须返回结构化 `{src, alt}`，不接受原始 HTML。
     *
     * @return Column
     */
    public function image($key, $title)
    {
        return $this->addColumn(Column::image($key, $title));
    }

    /**
     * 添加媒体素材列；支持结构化 `{video, image, detail_url}` 预览图与视频弹窗。
     *
     * @return Column
     */
    public function media($key, $title)
    {
        return $this->addColumn(Column::media($key, $title));
    }

    /**
     * 添加标签列。
     *
     * @return Column
     */
    public function tag($key, $title)
    {
        return $this->addColumn(Column::tag($key, $title));
    }

    /**
     * 添加带登录方式图标的邮箱标签列（悬浮/点击下拉显示完整邮箱）。
     *
     * @return Column
     */
    public function emailTags($key, $title)
    {
        return $this->addColumn(Column::emailTags($key, $title));
    }

    /**
     * 添加金额列。
     *
     * @return Column
     */
    public function money($key, $title)
    {
        return $this->addColumn(Column::money($key, $title));
    }

    /**
     * 添加可信 HTML 列。
     *
     * @return Column
     */
    public function html($key, $title)
    {
        return $this->addColumn(Column::html($key, $title));
    }

    /**
     * 添加详情弹窗列，表格内只显示“详情”，完整源值在弹窗查看。
     *
     * @param string $key 字段标识。
     * @param string $title 列标题。
     * @return Column
     */
    public function detail($key, $title)
    {
        return $this->addColumn(Column::detail($key, $title));
    }

    /**
     * 添加报表多行指标列。
     *
     * @param string $key 指标组合 key，通常为 field1|field2。
     * @param string $title 列标题。
     * @param array $lines 子指标 key => label。
     * @return Column
     */
    public function metricGroup($key, $title, array $lines)
    {
        return $this->addColumn(Column::multiline($key, $title, $lines));
    }

    /**
     * 添加操作列。
     *
     * @param array $actions 操作 key 列表。
     * @param string $title 列标题。
     * @return Column
     */
    public function actions(array $actions, $title = '操作')
    {
        return $this->addColumn(Column::actions($actions, $title));
    }

    /**
     * 收集表格列。
     *
     * @return Column
     */
    private function addColumn(Column $column)
    {
        $this->columns[] = $column;
        return $column;
    }

    /** 返回列内直接声明的单元格动作，供 PageSchema 编译进完整 action 列表。 */
    public function cellActionDefinitions()
    {
        $this->cellActionDefinitions = [];
        $this->columns = array_map(function (Column $column) {
            $cellAction = $column->toArray()['cellAction'] ?? null;
            if (!is_array($cellAction) || empty($cellAction['definition'])) {
                return $column;
            }
            $definition = $cellAction['definition'];
            $definition = array_merge([
                'key' => (string)$cellAction['action'],
                'label' => isset($definition['label']) ? (string)$definition['label'] : (string)$column->toArray()['title'],
                'scope' => 'row',
                'style' => 'default',
                'enabled' => true,
            ], $definition);
            $this->cellActionDefinitions[$definition['key']] = $definition;
            return $column;
        }, $this->columns);
        return array_values($this->cellActionDefinitions);
    }

    public function toArray()
    {
        $columns = [];
        foreach ($this->columns as $column) {
            $columns[] = $column->toArray();
        }

        $schema = [
            'kind' => $this->kind,
            'rowKey' => $this->rowKey,
            'selection' => $this->selection,
            'pagination' => $this->pagination,
            'cell' => $this->cell,
            'columns' => $columns,
        ];

        if (!empty($this->sort)) {
            $schema['sort'] = $this->sort;
        }

        if ($this->selectionKey !== null) {
            $schema['selectionKey'] = $this->selectionKey;
        }

        if (!empty($this->layout)) {
            $schema['layout'] = $this->layout;
        }
        if (!empty($this->freeze)) {
            $schema['freeze'] = $this->freeze;
        }
        if (!empty($this->reorder)) {
            $schema['reorder'] = $this->reorder;
        }
        if (!empty($this->export)) {
            $schema['export'] = $this->export;
        }
        if (!empty($this->chart)) {
            $schema['chart'] = $this->chart;
        }


        return $schema;
    }
}
