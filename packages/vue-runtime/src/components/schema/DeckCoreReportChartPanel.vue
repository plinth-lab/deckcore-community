<template>
  <section ref="rootRef" class="fd-report-chart" :class="{ 'fd-report-chart--open': open }">
    <Teleport :to="contentHost" :disabled="!contentHost">
      <div
        v-if="open && keepAliveActive"
        class="fd-report-chart__backdrop"
        @click="emit('close')"
      ></div>
      <div
        v-if="open && keepAliveActive"
        class="fd-report-chart__workspace fd-report-chart__workspace--modal"
        :class="{ 'fd-report-chart__workspace--studio': studioExpanded }"
        data-fd-chart-workspace
      >
      <div class="fd-report-chart__modal-head">
        <div class="fd-report-chart__modal-brand">
          <span class="fd-report-chart__modal-title">{{ title || '报表图表分析' }}</span>
        </div>
        <div class="fd-report-chart__modal-actions">
          <button
            type="button"
            data-fd-chart-studio-toggle
            class="fd-report-chart__head-btn"
            :aria-label="studioExpanded ? '退出全屏' : '全屏查看图表'"
            @click="toggleStudioExpanded()"
          >
            {{ studioExpanded ? '退出全屏' : '全屏' }}
          </button>
          <button
            type="button"
            data-fd-chart-close
            class="fd-report-chart__head-btn fd-report-chart__head-btn--close"
            aria-label="关闭图表弹窗"
            @click="emit('close')"
          >
            ✕
          </button>
        </div>
      </div>
      <div class="fd-report-chart__controls">
        <FdRadioGroup
          v-model="chartType"
          class="fd-report-chart__types"
          data-fd-chart-type-control
          aria-label="图表类型"
          variant="button"
          size="sm"
          :options="chartTypeRadioOptions"
        />
        <div class="fd-report-chart__field">
          <span class="fd-report-chart__field-label">横轴</span>
          <FdSelect
            v-model="dimensionKey"
            data-fd-chart-select="dimension"
            aria-label="图表维度"
            size="sm"
            :options="dimensionSelectOptions"
          />
        </div>
        <div
          v-if="chartType !== 'funnel' && chartType !== 'pie' && seriesDimensionOptions.length > 0"
          class="fd-report-chart__field"
        >
          <span class="fd-report-chart__field-label">拆系列</span>
          <FdSelect
            v-model="seriesDimensionKey"
            data-fd-chart-select="series-dimension"
            aria-label="拆系列维度"
            size="sm"
            clearable
            placeholder="不拆分"
            :options="seriesDimensionSelectOptions"
            style="width: 112px"
          />
          <button
            v-if="seriesDimensionKey"
            type="button"
            class="fd-report-chart__mini-btn"
            title="切换横轴与拆系列（类 Excel 行列互换）"
            @click="transposeDimensions"
          >
            行列互换
          </button>
        </div>
        <div
          v-if="chartType === 'pie' || seriesDimensionKey"
          class="fd-report-chart__field"
        >
          <span class="fd-report-chart__field-label">Top</span>
          <FdSelect
            v-model="topNLimit"
            data-fd-chart-select="top-n"
            aria-label="Top N 数量"
            size="sm"
            :options="TOP_N_OPTIONS"
            style="width: 78px"
          />
        </div>
        <div v-if="chartType !== 'funnel'" class="fd-report-chart__field fd-report-chart__field--metrics">
          <span class="fd-report-chart__field-label">指标</span>
          <FdPopover side="bottom" align="start" :width="240">
            <template #trigger>
              <button
                type="button"
                class="fd-report-chart__metrics-trigger"
                data-fd-chart-select="metrics"
                aria-label="图表指标"
              >
                <span class="fd-report-chart__metrics-label">{{ metricSummaryLabel }}</span>
                <span v-if="metricKeys.length > 1" class="fd-report-chart__metrics-count">+{{ metricKeys.length - 1 }}</span>
                <span class="fd-report-chart__metrics-caret" aria-hidden="true">▾</span>
              </button>
            </template>
            <div class="fd-report-chart__metrics-menu">
              <div
                v-for="metric in metricOptions"
                :key="metric.key"
                class="fd-report-chart__metrics-option"
              >
                <FdCheckbox
                  :model-value="metricKeys.includes(metric.key)"
                  :label="metric.selectLabel"
                  @update:model-value="toggleMetricKey(metric.key, $event === true)"
                />
              </div>
            </div>
          </FdPopover>
        </div>
        <div v-if="chartType !== 'funnel'" class="fd-report-chart__field fd-report-chart__field--sort">
          <span class="fd-report-chart__field-label">排序</span>
          <FdSelect
            v-model="sortMode"
            data-fd-chart-select="sort"
            aria-label="图表排序"
            size="sm"
            :options="SORT_MODE_OPTIONS"
          />
        </div>
        <div class="fd-report-chart__switches">
          <span class="fd-report-chart__switch">
            <span>图例</span>
            <FdSwitch
              v-model="showLegend"
              data-fd-chart-switch="legend"
              aria-label="显示图例"
              size="sm"
            />
          </span>
          <span class="fd-report-chart__switch">
            <span>数值</span>
            <FdSwitch
              v-model="showValueLabels"
              data-fd-chart-switch="labels"
              aria-label="显示数值标签"
              size="sm"
            />
          </span>
        </div>
        <div v-if="downloadsEnabled" class="fd-report-chart__downloads" aria-label="图表下载">
          <button
            type="button"
            data-fd-chart-copy-png
            aria-label="复制高清图表图片"
            :disabled="chartLoadState !== 'ready'"
            @click="copyChartPng"
          >
            复制图片
          </button>
          <button
            type="button"
            data-fd-chart-download-png
            aria-label="下载图表 PNG"
            :disabled="chartLoadState !== 'ready'"
            @click="downloadChartPng"
          >
            下载 PNG
          </button>
          <button
            type="button"
            data-fd-chart-download-svg
            aria-label="下载图表 SVG"
            :disabled="chartLoadState !== 'ready'"
            @click="downloadChartSvg"
          >
            下载 SVG
          </button>
          <button
            type="button"
            data-fd-chart-download-csv
            aria-label="下载图表数据 CSV"
            :disabled="!chartReady"
            @click="downloadChartCsv"
          >
            下载数据
          </button>
        </div>
      </div>

      <div class="fd-report-chart__body">
        <div
          v-if="chartReady"
          ref="chartStageRef"
          class="fd-report-chart__stage"
          data-fd-chart-stage
          role="img"
          :aria-label="chartAriaLabel"
          :data-fd-chart-point-count="chartModel.categories.length"
          :data-fd-chart-series-count="chartModel.series.length"
          :data-fd-chart-edge-padding="CHART_EDGE_PADDING"
          :aria-busy="chartLoadState === 'loading'"
        ></div>
        <div v-else class="fd-report-chart__empty" aria-label="暂无图表数据">
          <BarChart3 :size="28" aria-hidden="true" />
        </div>
        <div
          v-if="chartReady && chartLoadState === 'loading'"
          class="fd-report-chart__status"
          data-fd-chart-loading
          role="status"
          aria-live="polite"
        >
          图表加载中…
        </div>
        <div
          v-else-if="chartReady && chartLoadState === 'error'"
          class="fd-report-chart__status fd-report-chart__status--error"
          data-fd-chart-error
          role="alert"
        >
          <span>{{ chartLoadError }}</span>
          <button type="button" data-fd-chart-retry @click="retryChartLoad">重新加载</button>
        </div>
      </div>
      </div>
    </Teleport>

    <div
      v-if="false"
      class="fd-report-chart__resizer"
      data-fd-chart-resizer
      role="separator"
      aria-orientation="horizontal"
      aria-label="调整图表高度"
      :aria-valuemin="MIN_CHART_HEIGHT"
      :aria-valuemax="MAX_CHART_HEIGHT"
      :aria-valuenow="chartHeight"
      tabindex="0"
      @pointerdown="startResize"
      @keydown="resizeWithKeyboard"
      @dblclick="resetChartHeight"
    >
      <ChevronsUpDown :size="14" aria-hidden="true" />
    </div>
  </section>
</template>

<script setup lang="ts">
/* Charts are optional: ECharts loads lazily after the table is usable, and its resize handle never owns table scrolling. */
import { computed, nextTick, onActivated, onDeactivated, onMounted, onUnmounted, ref, watch } from 'vue'
import { BarChart3, ChevronsUpDown } from 'lucide-vue-next'
import { FdCheckbox, FdPopover, FdRadioGroup, FdSelect, FdSwitch } from '../../ui'
import { flowDeskToast } from '../../services/flowDeskAlert'
import type { FlowDeskColumn, DeckCoreTable } from '../../schema/types'
import { loadEChartsRuntime } from '../../services/echartsRuntimeLoader'
import type { EChartsRuntimeInstance } from '../../services/echartsRuntimeLoader'
import {
  buildChartModel,
  buildDimensionOptions,
  buildMetricOptions,
  resolveFunnelMetrics,
  sortChartRows,
  type ChartMetricOption,
  type ChartSortMode,
  type ChartType
} from '../../services/reportChartModel'
import { buildReportChartOption, CHART_EDGE_PADDING } from '../../services/reportChartOption'
import { buildChartCsv, svgDataUrlToPngBlob } from '../../services/reportChartExport'
import { observeFlowDeskChartTheme, resolveFlowDeskChartTheme } from '../../services/chartThemeTokens'

defineOptions({ name: 'DeckCoreReportChartPanel' })

type ChartLoadState = 'idle' | 'loading' | 'ready' | 'error'

const props = defineProps<{
  open: boolean
  columns: FlowDeskColumn[]
  rows: Array<Record<string, unknown>>
  title?: string
  downloadsEnabled?: boolean
  chartConfig?: DeckCoreTable['chart']
}>()

const DEFAULT_CHART_HEIGHT = 300
const MIN_CHART_HEIGHT = 220
const MAX_CHART_HEIGHT = 560
const DEFAULT_CHART_TYPES: ChartType[] = ['bar', 'line', 'combo', 'hbar', 'pie', 'area', 'stacked']
const CHART_RETRY_DELAYS = [500]
const DOWNLOAD_CLEANUP_DELAY_MS = 1000

const chartHeight = ref(DEFAULT_CHART_HEIGHT)
const chartTypes = computed<ChartType[]>(() => {
  const configured = props.chartConfig?.types || DEFAULT_CHART_TYPES
  const allowed = configured.filter((type): type is ChartType => (
    ['bar', 'line', 'combo', 'hbar', 'pie', 'area', 'stacked', 'funnel'] as string[]
  ).includes(type))
  return allowed.length ? Array.from(new Set(allowed)) : DEFAULT_CHART_TYPES
})
const initialChartType = props.chartConfig?.defaultType
const chartType = ref<ChartType>(
  initialChartType && chartTypes.value.includes(initialChartType) ? initialChartType : chartTypes.value[0]
)
const sortMode = ref<ChartSortMode>('dimension-asc')
const showLegend = ref(true)
const showValueLabels = ref(false)
const dimensionKey = ref('')
const seriesDimensionKey = ref('')
const topNLimit = ref(8)
const metricKeys = ref<string[]>([])
const chartStageRef = ref<HTMLElement | null>(null)
const chartLoadState = ref<ChartLoadState>('idle')
const chartLoadError = ref('')
let chartInstance: EChartsRuntimeInstance | null = null
let resizeObserver: ResizeObserver | null = null
let chartRuntimeActive = false
let renderRequestId = 0
let chartRetryAttempt = 0
let chartRetryTimer: number | null = null
let resizeQueued = false
let resizeStartY = 0
let resizeStartHeight = DEFAULT_CHART_HEIGHT
let resizePointerTarget: HTMLElement | null = null
let resizePointerId: number | null = null
const downloadCleanups: Array<() => void> = []

const columnMap = computed(() => new Map(props.columns.map((column) => [column.key, column])))
const dimensionOption = computed(() => dimensionOptions.value.find((option) => option.key === dimensionKey.value))
const seriesDimensionOptions = computed(() => dimensionOptions.value.filter((option) => option.key !== dimensionKey.value))
const seriesDimensionOption = computed(() => seriesDimensionOptions.value.find((option) => option.key === seriesDimensionKey.value))
function transposeDimensions() {
  if (!seriesDimensionKey.value || seriesDimensionKey.value === dimensionKey.value) return
  const nextX = seriesDimensionKey.value
  seriesDimensionKey.value = dimensionKey.value
  dimensionKey.value = nextX
}
const chartRows = computed(() => props.open
  ? props.rows.filter((row) => (
    row.__fd_report_row_id !== '__sum'
    && row.__fd_summary !== true
    && row.row_id !== '__summary__'
    && row.id !== '__summary__'
  ))
  : [])
const dimensionOptions = computed(() => props.open
  ? buildDimensionOptions(props.columns, chartRows.value, props.chartConfig?.dimensions || [])
  : [])
const metricOptions = computed(() => props.open ? buildMetricOptions(props.columns, chartRows.value, columnMap.value) : [])

const CHART_TYPE_LABELS: Record<ChartType, string> = {
  bar: '柱形',
  line: '折线',
  combo: '组合双轴',
  hbar: '条形',
  pie: '饼图',
  area: '面积',
  stacked: '堆叠',
  funnel: '漏斗'
}
const chartTypeRadioOptions = computed(() => chartTypes.value.map((value) => ({
  label: CHART_TYPE_LABELS[value] || value,
  value
})))
const dimensionSelectOptions = computed(() => dimensionOptions.value.map((column) => ({
  label: column.title,
  value: column.key
})))
const seriesDimensionSelectOptions = computed(() => seriesDimensionOptions.value.map((column) => ({
  label: column.title,
  value: column.key
})))
const TOP_N_OPTIONS = [
  { label: 'Top 6', value: 6 },
  { label: 'Top 8', value: 8 },
  { label: 'Top 12', value: 12 },
  { label: 'Top 20', value: 20 },
  { label: '全部', value: 0 }
]
const SORT_MODE_OPTIONS = [
  { label: '原始顺序', value: 'original' },
  { label: '维度升序', value: 'dimension-asc' },
  { label: '维度降序', value: 'dimension-desc' },
  { label: '首指标升序', value: 'metric-asc' },
  { label: '首指标降序', value: 'metric-desc' }
]
const metricSummaryLabel = computed(() => {
  if (!metricKeys.value.length) return '请选择指标'
  const first = metricOptions.value.find((m) => m.key === metricKeys.value[0])
  return first ? first.selectLabel : metricKeys.value[0]
})
function toggleMetricKey(key: string, checked: boolean) {
  if (checked) {
    if (!metricKeys.value.includes(key)) {
      metricKeys.value = [...metricKeys.value, key]
    }
  } else {
    metricKeys.value = metricKeys.value.filter((item) => item !== key)
  }
}
const selectedMetrics = computed(() => {
  const optionMap = new Map(metricOptions.value.map((metric) => [metric.key, metric]))
  return metricKeys.value
    .map((key) => optionMap.get(key))
    .filter((metric): metric is ChartMetricOption => Boolean(metric))
})
const funnelMainMetrics = computed(() => resolveFunnelMetrics(props.chartConfig?.funnel?.mainSteps || [], metricOptions.value))
const funnelBranchMetrics = computed(() => resolveFunnelMetrics(props.chartConfig?.funnel?.branchSteps || [], metricOptions.value))
const effectiveMetrics = computed(() => chartType.value === 'funnel'
  ? [...funnelMainMetrics.value, ...funnelBranchMetrics.value]
  : selectedMetrics.value)
const sortedChartRows = computed(() => sortChartRows(
  chartRows.value,
  chartType.value === 'funnel' ? 'original' : sortMode.value,
  dimensionOption.value,
  effectiveMetrics.value[0],
  columnMap.value
))
const chartModel = computed(() => buildChartModel(
  sortedChartRows.value,
  dimensionOption.value,
  effectiveMetrics.value,
  chartType.value !== 'funnel' && chartType.value !== 'pie' ? seriesDimensionOption.value : undefined,
  topNLimit.value,
  columnMap.value
))
const chartReady = computed(() => {
  return chartModel.value.categories.length > 0
    && chartModel.value.series.some((series) => series.data.some((value) => value !== null))
})
const chartAriaLabel = computed(() => {
  const typeLabel = {
    bar: '柱状图',
    line: '折线图',
    combo: '组合双轴图',
    hbar: '条形排行图',
    pie: '饼图',
    area: '面积图',
    stacked: '堆叠柱状图',
    funnel: '漏斗图'
  }[chartType.value]
  const dimensionLabel = dimensionOption.value?.title || '未选择维度'
  const metricLabels = chartModel.value.series.map((series) => series.name).join('、') || '未选择指标'
  return `${typeLabel}，维度：${dimensionLabel}，指标：${metricLabels}，${chartModel.value.categories.length} 个数据点`
})

watch(dimensionOptions, (options) => {
  if (!options.some((option) => option.key === dimensionKey.value)) {
    const preferred = props.chartConfig?.defaultDimension || ''
    dimensionKey.value = options.some((option) => option.key === preferred)
      ? preferred
      : options[0]?.key || ''
  }
}, { immediate: true })
watch(metricOptions, (options) => {
  const optionKeys = new Set(options.map((metric) => metric.key))
  const validKeys = metricKeys.value.filter((key) => optionKeys.has(key))
  if (validKeys.length !== metricKeys.value.length || validKeys.length === 0) {
    const preferred = (props.chartConfig?.defaultMetrics || []).filter((key) => optionKeys.has(key))
    metricKeys.value = validKeys.length
      ? validKeys
      : preferred.length ? preferred : options.slice(0, 1).map((metric) => metric.key)
  }
}, { immediate: true })
watch(chartTypes, (types) => {
  if (!types.includes(chartType.value)) {
    chartType.value = types[0]
  }
})
watch([() => props.open, chartType, chartModel, showLegend, showValueLabels], queueChartRender)
watch(chartHeight, queueChartResize)
watch(chartStageRef, (stage, previousStage) => {
  if (previousStage && resizeObserver) {
    resizeObserver.unobserve(previousStage)
  }
  if (stage && resizeObserver && chartRuntimeActive) {
    resizeObserver.observe(stage)
  }
  queueChartRender()
})

const rootRef = ref<HTMLElement | null>(null)
const contentHost = ref<HTMLElement | null>(null)
const keepAliveActive = ref(true)

function syncContentHost() {
  contentHost.value = rootRef.value?.closest('.fd-schema-page') as HTMLElement | null
}

onMounted(() => {
  syncContentHost()
  keepAliveActive.value = true
  activateChartRuntime()
})
onActivated(() => {
  syncContentHost()
  keepAliveActive.value = true
  activateChartRuntime()
})
onDeactivated(() => {
  keepAliveActive.value = false
  deactivateChartRuntime()
})

onUnmounted(() => {
  deactivateChartRuntime()
  resizeObserver = null
  cleanupDownloads()
})

function activateChartRuntime() {
  if (chartRuntimeActive) {
    return
  }
  chartRuntimeActive = true
  if (typeof ResizeObserver !== 'undefined') {
    if (!resizeObserver) {
      resizeObserver = new ResizeObserver(resizeChart)
    }
    if (chartStageRef.value) {
      resizeObserver.observe(chartStageRef.value)
    }
  }
  window.addEventListener('resize', resizeChart)
  queueChartRender()
}

function deactivateChartRuntime() {
  cleanupDownloads()
  if (!chartRuntimeActive) {
    stopResize()
    return
  }
  chartRuntimeActive = false
  resetChartRetry()
  stopResize()
  resizeObserver?.disconnect()
  window.removeEventListener('resize', resizeChart)
  disposeChart()
  chartLoadState.value = 'idle'
  chartLoadError.value = ''
}

async function queueChartRender() {
  resetChartRetry()
  await nextTick()
  renderChart()
}

async function queueChartResize() {
  await nextTick()
  resizeChart()
}

async function renderChart() {
  const requestId = ++renderRequestId
  if (!chartRuntimeActive || !props.open || !chartReady.value || !chartStageRef.value) {
    disposeChart()
    chartLoadState.value = 'idle'
    chartLoadError.value = ''
    return
  }

  const rect = chartStageRef.value.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) {
    return
  }
  const stage = chartStageRef.value
  chartLoadState.value = 'loading'
  chartLoadError.value = ''
  try {
    const echarts = await loadEChartsRuntime()
    if (
      requestId !== renderRequestId
      || !chartRuntimeActive
      || !props.open
      || !chartReady.value
      || chartStageRef.value !== stage
    ) {
      return
    }
    if (!chartInstance) {
      chartInstance = echarts.init(stage, null, { renderer: 'svg' })
    }
    resetChartRetry()
    chartInstance.setOption(chartOption(), true)
    chartInstance.resize()
    chartLoadState.value = 'ready'
  } catch (error) {
    if (requestId === renderRequestId) {
      disposeChart()
      if (!scheduleChartRetry()) {
        chartLoadState.value = 'error'
        chartLoadError.value = error instanceof Error
          ? `图表加载失败：${error.message}`
          : '图表加载失败，请重试'
      }
    }
  }
}

function scheduleChartRetry(): boolean {
  if (
    chartRetryTimer !== null
    || chartRetryAttempt >= CHART_RETRY_DELAYS.length
    || !chartRuntimeActive
    || !props.open
    || !chartReady.value
  ) {
    return false
  }
  const delay = CHART_RETRY_DELAYS[chartRetryAttempt]
  chartRetryAttempt += 1
  chartRetryTimer = window.setTimeout(() => {
    chartRetryTimer = null
    renderChart()
  }, delay)
  return true
}

function resetChartRetry() {
  if (chartRetryTimer !== null) {
    window.clearTimeout(chartRetryTimer)
    chartRetryTimer = null
  }
  chartRetryAttempt = 0
}

function retryChartLoad() {
  resetChartRetry()
  chartLoadState.value = 'idle'
  chartLoadError.value = ''
  renderChart()
}

async function copyChartPng() {
  if (!chartInstance || chartLoadState.value !== 'ready') {
    return
  }
  try {
    const bg = resolveFlowDeskChartTheme(chartStageRef.value).canvasBg
    const blob = await svgDataUrlToPngBlob(chartInstance.getDataURL({ type: 'svg' }), 2, bg)
    if (typeof ClipboardItem !== 'undefined' && navigator.clipboard?.write) {
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })])
      flowDeskToast.success('高清图表已复制到剪贴板，可直接粘贴到飞书/Excel')
      return
    }
    flowDeskToast.warning('当前浏览器不支持图片剪贴板，请使用“下载 PNG”')
  } catch {
    flowDeskToast.warning('复制图片失败，请尝试“下载 PNG”')
  }
}

async function downloadChartPng() {
  if (!chartInstance || chartLoadState.value !== 'ready') {
    return
  }
  try {
    const bg = resolveFlowDeskChartTheme(chartStageRef.value).canvasBg
    const blob = await svgDataUrlToPngBlob(chartInstance.getDataURL({ type: 'svg' }), 2, bg)
    const url = URL.createObjectURL(blob)
    createDownload(url, `${downloadTitle()}-图表.png`, () => URL.revokeObjectURL(url))
  } catch {
    flowDeskToast.warning('PNG 导出失败，请使用“下载 SVG”')
  }
}

function downloadChartSvg() {
  if (!chartInstance || chartLoadState.value !== 'ready') {
    return
  }
  createDownload(chartInstance.getDataURL({ type: 'svg' }), `${downloadTitle()}-图表.svg`)
}

function downloadChartCsv() {
  if (!chartReady.value) {
    return
  }
  const csv = buildChartCsv(dimensionOption.value?.title || '维度', chartModel.value)
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  createDownload(url, `${downloadTitle()}-图表数据.csv`, () => URL.revokeObjectURL(url))
}

function downloadTitle() {
  return props.title?.trim() || '数据报表'
}

function createDownload(url: string, filename: string, cleanupUrl?: () => void) {
  const anchor = document.createElement('a')
  let cleanupTimer: number | null = null
  let cleaned = false
  const cleanup = () => {
    if (cleaned) {
      return
    }
    cleaned = true
    if (cleanupTimer !== null) {
      window.clearTimeout(cleanupTimer)
      cleanupTimer = null
    }
    anchor.remove()
    cleanupUrl?.()
    const cleanupIndex = downloadCleanups.indexOf(cleanup)
    if (cleanupIndex >= 0) {
      downloadCleanups.splice(cleanupIndex, 1)
    }
  }
  anchor.href = url
  anchor.download = filename
  anchor.hidden = true
  document.body.appendChild(anchor)
  downloadCleanups.push(cleanup)
  anchor.click()
  if (!cleaned) {
    cleanupTimer = window.setTimeout(cleanup, DOWNLOAD_CLEANUP_DELAY_MS)
  }
}

function cleanupDownloads() {
  downloadCleanups.splice(0).forEach((cleanup) => cleanup())
}

function chartOption(): Record<string, unknown> {
  return buildReportChartOption({
    chartType: chartType.value,
    model: chartModel.value,
    showLegend: showLegend.value,
    showValueLabels: showValueLabels.value,
    topNLimit: topNLimit.value,
    funnelMainMetrics: funnelMainMetrics.value,
    funnelBranchMetrics: funnelBranchMetrics.value,
    theme: resolveFlowDeskChartTheme(chartStageRef.value)
  })
}

function resizeChart() {
  if (resizeQueued || !chartRuntimeActive) {
    return
  }
  resizeQueued = true
  Promise.resolve().then(() => {
    resizeQueued = false
    if (chartRuntimeActive) {
      chartInstance?.resize()
    }
  })
}

function disposeChart() {
  renderRequestId += 1
  if (chartInstance) {
    chartInstance.dispose()
    chartInstance = null
  }
}

function startResize(event: PointerEvent) {
  event.preventDefault()
  stopResize()
  resizeStartY = event.clientY
  resizeStartHeight = chartHeight.value
  resizePointerTarget = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  resizePointerId = Number.isFinite(event.pointerId) ? event.pointerId : null
  if (resizePointerTarget && resizePointerId !== null && resizePointerTarget.setPointerCapture) {
    try {
      resizePointerTarget.setPointerCapture(resizePointerId)
    } catch (error) {
      // Pointer capture is best-effort; window listeners remain the fallback.
    }
  }
  window.addEventListener('pointermove', resizeFromPointer)
  window.addEventListener('pointerup', stopResize)
  window.addEventListener('pointercancel', stopResize)
  document.body.classList.add('fd-report-chart-resizing')
}

function resizeFromPointer(event: PointerEvent) {
  if (resizePointerId !== null && event.pointerId !== resizePointerId) {
    return
  }
  setChartHeight(resizeStartHeight + event.clientY - resizeStartY)
}

function stopResize(event?: PointerEvent) {
  if (event && resizePointerId !== null && event.pointerId !== resizePointerId) {
    return
  }
  window.removeEventListener('pointermove', resizeFromPointer)
  window.removeEventListener('pointerup', stopResize)
  window.removeEventListener('pointercancel', stopResize)
  if (resizePointerTarget && resizePointerId !== null && resizePointerTarget.releasePointerCapture) {
    try {
      if (!resizePointerTarget.hasPointerCapture || resizePointerTarget.hasPointerCapture(resizePointerId)) {
        resizePointerTarget.releasePointerCapture(resizePointerId)
      }
    } catch (error) {
      // The pointer may already have been released by the browser.
    }
  }
  resizePointerTarget = null
  resizePointerId = null
  document.body.classList.remove('fd-report-chart-resizing')
}

function resizeWithKeyboard(event: KeyboardEvent) {
  if (event.key === 'ArrowUp') {
    event.preventDefault()
    setChartHeight(chartHeight.value - 24)
  } else if (event.key === 'ArrowDown') {
    event.preventDefault()
    setChartHeight(chartHeight.value + 24)
  } else if (event.key === 'Home') {
    event.preventDefault()
    setChartHeight(MIN_CHART_HEIGHT)
  } else if (event.key === 'End') {
    event.preventDefault()
    setChartHeight(MAX_CHART_HEIGHT)
  }
}

function resetChartHeight() {
  setChartHeight(DEFAULT_CHART_HEIGHT)
}

function setChartHeight(height: number) {
  chartHeight.value = Math.max(MIN_CHART_HEIGHT, Math.min(MAX_CHART_HEIGHT, Math.round(height)))
}

const emit = defineEmits<{
  (e: 'close'): void
}>()

const studioExpanded = ref(false)

function handleStudioEsc(event: KeyboardEvent) {
  if (event.key === 'Escape' && props.open && keepAliveActive.value) {
    emit('close')
  }
}

function toggleStudioExpanded(next?: boolean) {
  studioExpanded.value = typeof next === 'boolean' ? next : !studioExpanded.value
  void nextTick(() => {
    chartInstance?.resize()
  })
}

let stopThemeObserver: (() => void) | null = null

watch(() => props.open, (isOpen) => {
  if (isOpen) {
    window.addEventListener('keydown', handleStudioEsc)
    if (!stopThemeObserver) {
      stopThemeObserver = observeFlowDeskChartTheme(() => {
        if (props.open && chartInstance && chartReady.value) {
          chartInstance.setOption(chartOption(), true)
        }
      })
    }
    void nextTick(() => {
      chartInstance?.resize()
    })
  } else {
    window.removeEventListener('keydown', handleStudioEsc)
    stopThemeObserver?.()
    stopThemeObserver = null
    studioExpanded.value = false
  }
}, { immediate: true })

onUnmounted(() => {
  window.removeEventListener('keydown', handleStudioEsc)
  stopThemeObserver?.()
  stopThemeObserver = null
})
</script>

<style scoped>
.fd-report-chart {
  width: 0;
  height: 0;
  flex: 0 0 auto;
}

.fd-report-chart__backdrop {
  position: absolute;
  inset: 0;
  z-index: 48;
  background: rgba(15, 23, 42, 0.42);
  backdrop-filter: blur(2px);
}

.fd-report-chart__workspace {
  display: flex;
  flex-direction: column;
  background: var(--fd-surface);
  color: var(--fd-text-primary);
}

.fd-report-chart__workspace--modal {
  position: absolute;
  inset: 16px;
  width: auto;
  height: auto;
  max-height: none;
  z-index: 50;
  border: 1px solid var(--fd-border);
  border-radius: 12px;
  box-shadow: 0 24px 64px rgba(15, 23, 42, 0.24);
  overflow: hidden;
}

.fd-report-chart__workspace--studio {
  inset: 0;
  width: auto;
  height: auto;
  border-radius: 0;
}

.fd-report-chart__modal-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 11px 16px;
  border-bottom: 1px solid var(--fd-border);
  background: var(--fd-surface);
}

.fd-report-chart__mini-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 26px;
  padding: 0 10px;
  border: 1px solid var(--fd-border-default, #dcdce8);
  border-radius: 6px;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #1f2329);
  font-size: 12px;
  font-weight: 500;
  white-space: nowrap;
  flex-shrink: 0;
  cursor: pointer;
  transition: border-color 0.15s ease, color 0.15s ease, background-color 0.15s ease;
}

.fd-report-chart__mini-btn:hover {
  border-color: var(--fd-primary, #6d28d9);
  color: var(--fd-primary, #6d28d9);
  background: color-mix(in srgb, var(--fd-primary, #6d28d9) 6%, transparent);
}

.fd-report-chart__modal-brand {
  display: flex;
  align-items: center;
  gap: 10px;
}

.fd-report-chart__modal-title {
  font-size: 15px;
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-report-chart__modal-badge {
  padding: 2px 8px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--fd-primary) 14%, transparent);
  color: var(--fd-primary);
  font-size: 11.5px;
  font-weight: 500;
}

.fd-report-chart__modal-actions {
  display: flex;
  align-items: center;
  gap: 6px;
}

.fd-report-chart__head-btn {
  height: 28px;
  padding: 0 10px;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: var(--fd-text-secondary);
  font-size: 12.5px;
  cursor: pointer;
}

.fd-report-chart__head-btn:hover {
  background: var(--fd-surface-muted);
  color: var(--fd-text-primary);
}

.fd-report-chart__head-btn--close {
  font-size: 14px;
  padding: 0 8px;
}

.fd-report-chart__controls {
  min-height: 44px;
  padding: 6px 10px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  overflow-x: visible;
  overflow-y: hidden;
  border-bottom: 1px solid var(--fd-border);
  background: var(--fd-surface-muted);
}

.fd-report-chart__field {
  width: 190px;
  height: 32px;
  padding: 0 9px;
  display: flex;
  align-items: center;
  gap: 8px;
  border: 1px solid var(--fd-border);
  border-radius: 6px;
  background: var(--fd-surface);
  flex: 0 0 auto;
}

.fd-report-chart__field-label {
  flex: 0 0 auto;
  color: var(--fd-text-secondary);
  font-size: 11px;
}

.fd-report-chart__field--metrics {
  width: 250px;
}

.fd-report-chart__field--sort {
  width: 170px;
}

.fd-report-chart__types {
  height: 30px;
  display: inline-flex;
  align-items: center;
  flex: 0 0 auto;
}

.fd-report-chart__switches {
  min-width: 142px;
  height: 30px;
  display: inline-flex;
  align-items: center;
  gap: 10px;
  flex: 0 0 auto;
}

.fd-report-chart__switch {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--fd-text-secondary);
  font-size: 11px;
  white-space: nowrap;
}

.fd-report-chart__downloads {
  height: 30px;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex: 0 0 auto;
}

.fd-report-chart__downloads button,
.fd-report-chart__status button {
  height: 28px;
  padding: 0 9px;
  border: 1px solid var(--fd-border);
  border-radius: 5px;
  background: var(--fd-surface);
  color: var(--fd-text-primary);
  cursor: pointer;
  font-size: 12px;
}

.fd-report-chart__downloads button:hover:not(:disabled),
.fd-report-chart__status button:hover {
  border-color: var(--fd-primary);
  color: var(--fd-primary);
}

.fd-report-chart__downloads button:disabled {
  cursor: not-allowed;
  opacity: 0.5;
}

.fd-report-chart__body {
  position: relative;
  min-height: 0;
  flex: 1 1 auto;
  padding: 8px 10px 6px;
  background: var(--fd-surface);
}

.fd-report-chart__status {
  position: absolute;
  inset: 8px 10px 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  border-radius: 5px;
  background: color-mix(in srgb, var(--fd-surface) 92%, transparent);
  color: var(--fd-text-secondary);
  font-size: 13px;
}

.fd-report-chart__status--error {
  color: var(--fd-danger);
}

.fd-report-chart__stage {
  width: 100%;
  height: 100%;
  min-height: 150px;
}

.fd-report-chart__empty {
  width: 100%;
  height: 100%;
  min-height: 150px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px dashed var(--fd-border);
  border-radius: 5px;
  background: var(--fd-surface-muted);
  color: var(--fd-text-muted);
}

.fd-report-chart__empty svg {
  width: 28px;
  height: 28px;
}

.fd-report-chart__resizer {
  height: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-top: 1px solid #edf1f6;
  background: #f7f9fc;
  color: #8b98aa;
  cursor: row-resize;
  touch-action: none;
}

.fd-report-chart__resizer:hover,
.fd-report-chart__resizer:focus-visible {
  color: #2563eb;
  background: #eef4ff;
  outline: 0;
}

.fd-report-chart__resizer svg {
  width: 16px;
  height: 16px;
}

:global(body.fd-report-chart-resizing) {
  cursor: row-resize !important;
  user-select: none !important;
}

@media (max-width: 720px) {
  .fd-report-chart__field {
    width: 150px;
    max-width: none;
    flex: 0 0 150px;
  }

  .fd-report-chart__field--metrics {
    width: 220px;
    flex-basis: 220px;
  }

  .fd-report-chart__field--sort {
    width: 170px;
    flex-basis: 170px;
  }
}
.fd-report-chart__metrics-trigger {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 26px;
  min-width: 140px;
  max-width: 220px;
  padding: 0 8px;
  border: 1px solid var(--fd-border, #d5dde7);
  border-radius: 6px;
  background: var(--fd-surface, #fff);
  color: var(--fd-text, #1e293b);
  font-size: 12px;
  cursor: pointer;
}

.fd-report-chart__metrics-label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: left;
}

.fd-report-chart__metrics-count {
  flex-shrink: 0;
  padding: 0 5px;
  border-radius: 999px;
  background: var(--fd-surface-muted, #eef2f6);
  color: var(--fd-text-muted, #475569);
  font-size: 11px;
}

.fd-report-chart__metrics-caret {
  flex-shrink: 0;
  color: var(--fd-text-muted, #64748b);
  font-size: 11px;
}

.fd-report-chart__metrics-menu {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-height: 240px;
  overflow-y: auto;
  padding: 4px 2px;
}

.fd-report-chart__metrics-option {
  display: flex;
  align-items: center;
}
</style>
