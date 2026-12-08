<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Page\PageActionBuilder;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;
use Plinth\DeckCore\Core\Page\PageTableBuilder;

/**
 * Builds the standard DeckCore report page schema from business callbacks.
 *
 * The TP5 Controller owns only HTTP dispatch and supplies report-specific
 * declarations. This runtime owns the repeated page/table/action composition
 * so report variants do not reimplement the framework contract.
 */
class ReportPageSchemaRuntime
{
    private $config;
    private $options;

    /**
     * @param ReportConfigBuilder $config Resolved report configuration.
     * @param array $options Business callbacks and resolved page values.
     */
    public function __construct($config, array $options)
    {
        if (!$config instanceof ReportConfigBuilder) {
            throw new \InvalidArgumentException('DeckCore report schema runtime requires ReportConfigBuilder.');
        }
        $this->config = $config;
        $this->options = $options;
    }

    /**
     * Build the shared report page schema.
     *
     * Required callbacks are configureFilters, addColumn and defineActions.
     * Optional callbacks configureTable and configurePage retain the narrow
     * business extension points used by special report variants.
     *
     * @return mixed DeckCore page builder.
     */
    public function build()
    {
        $columns = isset($this->options['columns']) && is_array($this->options['columns'])
            ? $this->options['columns']
            : [];
        $title = $this->config->title();
        $page = DeckCore::page($this->config->key(), $title)
            ->listApi($this->requiredString('listApi'));

        $legacyPresetKey = isset($this->options['legacySearchPresetKey'])
            ? (string)$this->options['legacySearchPresetKey']
            : '';
        if ($legacyPresetKey !== '') {
            $page->legacySearchPresetKey($legacyPresetKey);
        }

        if ($this->booleanOption('exportEnabled')) {
            $page->exportApi($this->requiredString('exportApi'));
        }

        $configureFilters = $this->requiredCallback('configureFilters');
        $addColumn = $this->requiredCallback('addColumn');
        $defineActions = $this->requiredCallback('defineActions');
        $configureTable = isset($this->options['configureTable']) && is_callable($this->options['configureTable'])
            ? $this->options['configureTable']
            : function (PageTableBuilder $table) {
                return $table;
            };
        $exportEnabled = $this->booleanOption('exportEnabled');
        $exportRowLimit = $this->config->exportRowLimit();
        $dataChunkSize = $this->config->dataChunkSize();
        $rowKey = isset($this->options['rowKey']) ? $this->options['rowKey'] : '__fd_report_row_id';

        $page->filters(function (PageFilterBuilder $filter) use ($configureFilters) {
                call_user_func($configureFilters, $filter);
            })
            ->table($rowKey, function (PageTableBuilder $table) use (
                $columns,
                $addColumn,
                $configureTable,
                $exportEnabled,
                $exportRowLimit,
                $dataChunkSize
            ) {
                // Excel is the default; a report may explicitly opt into CSV in configureTable().
                $table->selection('none')->chartDownloads()->exportFormats(['excel']);
                if ($exportEnabled) {
                    $table->exportMaxRows($exportRowLimit);
                }
                foreach ($columns as $column) {
                    if (is_array($column) && isset($column['key']) && isset($column['title'])) {
                        call_user_func($addColumn, $table, $column);
                    }
                }
                call_user_func($configureTable, $table);
                $table->noPagination();
                if ($dataChunkSize > 0) {
                    $table->chunked($dataChunkSize);
                }
                $table->cellCopy()->multiline(true, true)->freezeColumns(1)->freezeRows(0)->reorderColumns();
            }, 'data')
            ->actions(function (PageActionBuilder $action) use ($defineActions, $exportEnabled) {
                call_user_func($defineActions, $action);
                if ($exportEnabled) {
                    $action->export('export', '导出');
                }
            })
            ->columnPrefs()
            ->searchPresets()
            ->tablePreferences()
            ->cellCopy()
            ->initialQuery($this->config->initialQuery())
            ->initialQueryHint($this->config->initialQueryHint())
            ->reportCharts($this->config->reportCharts())
            ->watermark('DeckCore ' . $title)
            ->description($title . '，由 Controller 配置维度、搜索项和指标数组，Model 自动构建 SQL 与计算字段。')
            ->tableHeight(620)
            ->searchWidth($this->integerOption('searchWidth', 1700));

        if (isset($this->options['configurePage']) && is_callable($this->options['configurePage'])) {
            return call_user_func($this->options['configurePage'], $page);
        }
        return $page;
    }

    /** @return callable */
    private function requiredCallback($key)
    {
        if (!isset($this->options[$key]) || !is_callable($this->options[$key])) {
            throw new \InvalidArgumentException('DeckCore report schema runtime requires callback: ' . $key);
        }
        return $this->options[$key];
    }

    /** @return string */
    private function requiredString($key)
    {
        if (!isset($this->options[$key]) || (string)$this->options[$key] === '') {
            throw new \InvalidArgumentException('DeckCore report schema runtime requires option: ' . $key);
        }
        return (string)$this->options[$key];
    }

    /** @return bool */
    private function booleanOption($key)
    {
        return !empty($this->options[$key]);
    }

    /** @return int */
    private function integerOption($key, $default)
    {
        return isset($this->options[$key]) ? (int)$this->options[$key] : $default;
    }
}
