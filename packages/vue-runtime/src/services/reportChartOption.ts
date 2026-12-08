import {
  compactAxisLabel,
  formatMetricValue,
  type ChartMetricOption,
  type ChartModel,
  type ChartSeriesModel,
  type ChartType
} from './reportChartModel'
import { resolveFlowDeskChartTheme, type FlowDeskChartThemeColors } from './chartThemeTokens'

export const CHART_EDGE_PADDING = 40

export interface BuildReportChartOptionParams {
  chartType: ChartType
  model: ChartModel
  showLegend: boolean
  showValueLabels: boolean
  topNLimit: number
  funnelMainMetrics: ChartMetricOption[]
  funnelBranchMetrics: ChartMetricOption[]
  theme?: FlowDeskChartThemeColors
}

function chartUnitName(unit: string) {
  if (unit === 'USD') return 'USD'
  if (unit === '%') return '%'
  return '数值'
}

function chartSeriesUnits(series: ChartSeriesModel[]) {
  return Array.from(new Set(series.map((item) => item.unit)))
}

function valueAxes(series: ChartSeriesModel[], theme: FlowDeskChartThemeColors) {
  return chartSeriesUnits(series).map((unit, index) => ({
    type: 'value',
    name: chartUnitName(unit),
    position: index === 0 ? 'left' : 'right',
    offset: index > 1 ? (index - 1) * 56 : 0,
    nameTextStyle: { color: theme.textSecondary, fontSize: 11 },
    axisLine: { lineStyle: { color: theme.axisLine } },
    axisLabel: {
      color: theme.textSecondary,
      fontSize: 11,
      formatter: unit === '%' ? (value: unknown) => `${value}%` : undefined
    },
    splitLine: {
      show: index === 0,
      lineStyle: { color: theme.splitLine, type: 'dashed' }
    }
  }))
}

export function buildReportChartOption(params: BuildReportChartOptionParams): Record<string, unknown> {
  const theme = params.theme || resolveFlowDeskChartTheme()
  if (params.chartType === 'funnel') {
    return buildFunnelChartOption(params.model, params.funnelMainMetrics, params.funnelBranchMetrics, theme)
  }
  if (params.chartType === 'pie') {
    return buildPieChartOption(params.model, params.showLegend, params.showValueLabels, params.topNLimit, theme)
  }
  if (params.chartType === 'hbar') {
    return buildHorizontalBarChartOption(params.model, params.showLegend, params.showValueLabels, theme)
  }
  return buildCartesianChartOption(params.chartType, params.model, params.showLegend, params.showValueLabels, theme)
}

function buildCartesianChartOption(
  chartType: ChartType,
  model: ChartModel,
  showLegend: boolean,
  showValueLabels: boolean,
  theme: FlowDeskChartThemeColors
): Record<string, unknown> {
  const units = chartSeriesUnits(model.series)
  const zoomEnabled = model.categories.length > 8
  const comboMode = chartType === 'combo'
  const barMode = chartType === 'bar' || chartType === 'stacked'
  const mixedUnits = units.length > 1
  const hasPercentMetric = model.series.some((s) => s.unit === '%')
  return {
    color: theme.palette,
    animationDuration: 240,
    aria: { enabled: true },
    grid: {
      left: 18,
      right: CHART_EDGE_PADDING + Math.max(0, units.length - 2) * 56,
      top: showLegend && model.series.length > 1 ? 58 : 34,
      bottom: zoomEnabled ? 50 : 26,
      containLabel: true
    },
    tooltip: {
      trigger: 'axis',
      confine: true,
      backgroundColor: theme.tooltipBg,
      borderColor: theme.tooltipBorder,
      borderWidth: 1,
      textStyle: { color: theme.textPrimary, fontSize: 12 },
      axisPointer: { type: barMode || comboMode ? 'shadow' : 'line' }
    },
    legend: {
      show: showLegend && model.series.length > 1,
      top: 4,
      left: 12,
      icon: 'roundRect',
      itemWidth: 10,
      itemHeight: 6,
      textStyle: { color: theme.textSecondary, fontSize: 11 }
    },
    xAxis: {
      type: 'category',
      boundaryGap: barMode || comboMode,
      data: model.categories,
      axisTick: { show: false },
      axisLine: { lineStyle: { color: theme.axisLine } },
      axisLabel: {
        color: theme.textSecondary,
        fontSize: 11,
        hideOverlap: true,
        formatter: compactAxisLabel,
        rotate: model.categories.length > 12 ? 28 : 0
      }
    },
    yAxis: valueAxes(model.series, theme),
    dataZoom: zoomEnabled ? [
      { type: 'inside', xAxisIndex: 0, filterMode: 'none' },
      {
        type: 'slider',
        xAxisIndex: 0,
        filterMode: 'none',
        height: 12,
        bottom: 5,
        borderColor: theme.axisLine,
        fillerColor: theme.sliderFiller,
        backgroundColor: theme.sliderBg,
        showDetail: false
      }
    ] : [],
    series: model.series.map((series, seriesIdx) => {
      // 组合双轴：有百分比指标时，百分比走折线（右轴）、金额/人数走柱形（左轴）；否则首指标柱形、其余折线
      const useBar = comboMode
        ? (hasPercentMetric ? series.unit !== '%' : seriesIdx === 0)
        : barMode
      if (useBar) {
        return {
          id: series.key,
          name: series.name,
          type: 'bar',
          data: series.data,
          yAxisIndex: units.indexOf(series.unit),
          stack: chartType === 'stacked' && !mixedUnits ? 'total' : undefined,
          barMaxWidth: 36,
          label: {
            show: showValueLabels,
            position: 'top',
            formatter: (params: { value?: unknown }) => formatMetricValue(params.value, series.unit)
          },
          tooltip: { valueFormatter: (value: unknown) => formatMetricValue(value, series.unit) },
          itemStyle: { borderRadius: [3, 3, 0, 0] },
          emphasis: { focus: 'series' }
        }
      }
      return {
        id: series.key,
        name: series.name,
        type: 'line',
        data: series.data,
        yAxisIndex: units.indexOf(series.unit),
        areaStyle: chartType === 'area' ? { opacity: 0.18 } : undefined,
        connectNulls: false,
        label: {
          show: showValueLabels,
          position: 'top',
          formatter: (params: { value?: unknown }) => formatMetricValue(params.value, series.unit)
        },
        tooltip: { valueFormatter: (value: unknown) => formatMetricValue(value, series.unit) },
        showSymbol: model.categories.length <= 18,
        symbol: 'circle',
        symbolSize: 6,
        lineStyle: { width: 2 },
        emphasis: { focus: 'series' }
      }
    })
  }
}

function buildHorizontalBarChartOption(
  model: ChartModel,
  showLegend: boolean,
  showValueLabels: boolean,
  theme: FlowDeskChartThemeColors
): Record<string, unknown> {
  const zoomEnabled = model.categories.length > 10
  return {
    color: theme.palette,
    animationDuration: 240,
    aria: { enabled: true },
    grid: {
      left: 16,
      right: 36,
      top: showLegend && model.series.length > 1 ? 38 : 16,
      bottom: 20,
      containLabel: true
    },
    tooltip: {
      trigger: 'axis',
      confine: true,
      backgroundColor: theme.tooltipBg,
      borderColor: theme.tooltipBorder,
      borderWidth: 1,
      textStyle: { color: theme.textPrimary, fontSize: 12 },
      axisPointer: { type: 'shadow' }
    },
    legend: {
      show: showLegend && model.series.length > 1,
      top: 4,
      left: 12,
      icon: 'roundRect',
      itemWidth: 10,
      itemHeight: 6,
      textStyle: { color: theme.textSecondary, fontSize: 11 }
    },
    xAxis: {
      type: 'value',
      splitLine: { lineStyle: { color: theme.splitLine, type: 'dashed' } },
      axisLabel: { color: theme.textSecondary, fontSize: 11 }
    },
    yAxis: {
      type: 'category',
      inverse: true,
      data: model.categories,
      axisTick: { show: false },
      axisLine: { lineStyle: { color: theme.axisLine } },
      axisLabel: { color: theme.textPrimary, fontSize: 11, formatter: compactAxisLabel }
    },
    dataZoom: zoomEnabled ? [
      { type: 'inside', yAxisIndex: 0, startValue: 0, endValue: 9 },
      { type: 'slider', yAxisIndex: 0, width: 10, right: 4, startValue: 0, endValue: 9, showDetail: false }
    ] : [],
    series: model.series.map((series) => ({
      id: series.key,
      name: series.name,
      type: 'bar',
      data: series.data,
      barMaxWidth: 22,
      itemStyle: { borderRadius: [0, 3, 3, 0] },
      label: {
        show: showValueLabels,
        position: 'right',
        formatter: (params: { value?: unknown }) => formatMetricValue(params.value, series.unit)
      },
      tooltip: { valueFormatter: (value: unknown) => formatMetricValue(value, series.unit) },
      emphasis: { focus: 'series' }
    }))
  }
}

function buildPieChartOption(
  model: ChartModel,
  showLegend: boolean,
  showValueLabels: boolean,
  topNLimit: number,
  theme: FlowDeskChartThemeColors
): Record<string, unknown> {
  const primary = model.series[0]
  if (!primary) {
    return {}
  }
  const items = model.categories
    .map((name, idx) => ({ name, value: primary.data[idx] }))
    .filter((entry): entry is { name: string; value: number } => entry.value !== null && entry.value > 0)
    .sort((a, b) => b.value - a.value)
  const limit = topNLimit > 0 ? topNLimit : items.length
  const kept = items.slice(0, limit)
  const rest = items.slice(limit)
  if (rest.length > 0) {
    const otherSum = rest.reduce((acc, item) => acc + item.value, 0)
    kept.push({ name: `其他 (${rest.length})`, value: Number(otherSum.toFixed(4)) })
  }
  return {
    color: theme.palette,
    animationDuration: 240,
    aria: { enabled: true },
    tooltip: {
      trigger: 'item',
      renderMode: 'richText',
      confine: true,
      backgroundColor: theme.tooltipBg,
      borderColor: theme.tooltipBorder,
      borderWidth: 1,
      textStyle: { color: theme.textPrimary, fontSize: 12 },
      formatter: (params: { name?: string; value?: unknown; percent?: number }) => (
        `${params.name || ''}\n${primary.name}: ${formatMetricValue(params.value, primary.unit)} (${params.percent ?? 0}%)`
      )
    },
    legend: {
      show: showLegend,
      type: 'scroll',
      orient: 'vertical',
      right: 12,
      top: 14,
      bottom: 14,
      textStyle: { color: theme.textSecondary, fontSize: 11 }
    },
    series: [{
      name: primary.name,
      type: 'pie',
      radius: ['38%', '70%'],
      center: [showLegend ? '40%' : '50%', '52%'],
      itemStyle: { borderRadius: 4, borderColor: theme.canvasBg, borderWidth: 2 },
      label: {
        show: showValueLabels,
        color: theme.textPrimary,
        formatter: '{b}: {d}%',
        fontSize: 11
      },
      data: kept
    }]
  }
}

function buildFunnelChartOption(
  model: ChartModel,
  mainMetrics: ChartMetricOption[],
  branchMetrics: ChartMetricOption[],
  theme: FlowDeskChartThemeColors
): Record<string, unknown> {
  const mainData = funnelSeriesData(model, mainMetrics)
  const branchData = funnelSeriesData(model, branchMetrics)
  const series: Array<Record<string, unknown>> = [{
    id: 'flowdesk-funnel-main',
    name: '成功主链',
    type: 'funnel',
    left: '4%',
    width: branchData.length ? '66%' : '90%',
    top: 18,
    bottom: 18,
    minSize: '8%',
    maxSize: '100%',
    sort: 'none',
    gap: 3,
    data: mainData,
    label: {
      show: true,
      position: 'inside',
      formatter: (params: { name?: string; value?: unknown }) => `${params.name || ''}  ${params.value ?? ''}`
    },
    labelLine: { show: false },
    emphasis: { focus: 'self' }
  }]
  if (branchData.length) {
    series.push({
      id: 'flowdesk-funnel-branch',
      name: '失败分支',
      type: 'funnel',
      left: '74%',
      width: '22%',
      top: 18,
      bottom: 18,
      minSize: '45%',
      maxSize: '100%',
      sort: 'none',
      gap: 3,
      data: branchData,
      label: {
        show: true,
        position: 'inside',
        formatter: (params: { name?: string; value?: unknown }) => `${params.name || ''}  ${params.value ?? ''}`
      },
      labelLine: { show: false },
      emphasis: { focus: 'self' }
    })
  }
  return {
    color: theme.palette,
    animationDuration: 240,
    aria: { enabled: true },
    tooltip: {
      trigger: 'item',
      confine: true,
      backgroundColor: theme.tooltipBg,
      borderColor: theme.tooltipBorder,
      borderWidth: 1,
      textStyle: { color: theme.textPrimary, fontSize: 12 }
    },
    legend: { show: false },
    series
  }
}

function funnelSeriesData(model: ChartModel, metrics: ChartMetricOption[]) {
  const seriesByKey = new Map(model.series.map((series) => [series.key, series]))
  return metrics.map((metric) => {
    const series = seriesByKey.get(metric.key)
    const values = series?.data.filter((value): value is number => value !== null) || []
    return {
      key: metric.childKey || metric.columnKey,
      name: metric.name,
      value: values.reduce((sum, value) => sum + value, 0)
    }
  })
}
