<template>
  <span ref="anchorRef" class="fd-rc-anchor" aria-hidden="true"></span>
  <Teleport :to="contentHost" :disabled="!contentHost">
    <div
      v-if="visible && keepAliveActive"
      class="fd-rc-overlay"
      :class="{ 'fd-rc-overlay--fullscreen': isFullscreen }"
      @click.self="emit('update:visible', false)"
    >
      <div
        class="fd-rc-modal"
        :class="{ 'fd-rc-modal--fullscreen': isFullscreen }"
        role="dialog"
        aria-modal="true"
        aria-label="选区图表分析"
      >
        <div class="fd-rc__topbar">
          <div class="fd-rc__brand">
            <span class="fd-rc__title">选区图表分析</span>
          </div>
          <div class="fd-rc__top-actions">
            <FdButton size="sm" variant="ghost" @click="isFullscreen = !isFullscreen">
              {{ isFullscreen ? '退出全屏' : '全屏' }}
            </FdButton>
            <FdButton size="sm" variant="ghost" aria-label="关闭" @click="emit('update:visible', false)">
              ✕
            </FdButton>
          </div>
        </div>

        <div class="fd-rc" data-fd-range-chart-dialog>
          <div class="fd-rc__toolbar">
            <FdRadioGroup
              v-model="chartType"
              variant="button"
              size="sm"
              :options="CHART_TYPE_OPTIONS"
            />

            <span title="按行对比：每行作为横轴，各指标作为图例；按列对比：各指标作为横轴，每行作为图例">
              <FdRadioGroup
                v-model="axisMode"
                variant="button"
                size="sm"
                :options="AXIS_MODE_OPTIONS"
              />
            </span>

            <span class="fd-rc__switch">
              <span>图例</span>
              <FdSwitch v-model="showLegend" size="sm" />
            </span>
            <span class="fd-rc__switch">
              <span>数值</span>
              <FdSwitch v-model="showLabels" size="sm" />
            </span>

            <div class="fd-rc__exports">
              <FdButton size="sm" :disabled="!chartInstance" @click="copyChartImage">复制图片</FdButton>
              <FdButton size="sm" :disabled="!chartInstance" @click="downloadChartImage">下载 PNG</FdButton>
            </div>
          </div>

          <div class="fd-rc__stage-wrap">
            <div v-if="!dataset.hasNumericData" class="fd-rc__empty">
              当前选区未包含可绘制的数值列，请框选包含数字指标的单元格。
            </div>
            <div v-else-if="loadError" class="fd-rc__empty">
              <span>{{ loadError }}</span>
              <FdButton size="sm" style="margin-left: 8px" @click="renderChart">重新加载</FdButton>
            </div>
            <div v-else ref="stageRef" class="fd-rc__stage" data-fd-range-chart-stage></div>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, watch } from 'vue'
import { FdButton, FdRadioGroup, FdSwitch } from '../../ui'
import { flowDeskToast } from '../../services/flowDeskAlert'
import { loadEChartsRuntime } from '../../services/echartsRuntimeLoader'
import { buildRangeChartDataset, type RangeChartMatrix } from '../../services/rangeChartBuilder'
import { observeFlowDeskChartTheme, resolveFlowDeskChartTheme } from '../../services/chartThemeTokens'

const CHART_TYPE_OPTIONS = [
  { label: '柱形', value: 'bar' },
  { label: '折线', value: 'line' },
  { label: '组合双轴', value: 'combo' },
  { label: '条形', value: 'hbar' },
  { label: '面积', value: 'area' },
  { label: '饼图', value: 'pie' }
]

const AXIS_MODE_OPTIONS = [
  { label: '横轴: 按行', value: 'row' },
  { label: '横轴: 按列', value: 'col' }
]

const props = defineProps<{
  visible: boolean
  matrix: RangeChartMatrix
}>()

const emit = defineEmits<{
  (e: 'update:visible', value: boolean): void
}>()

const PALETTE = ['#0d9488', '#2563eb', '#f59e0b', '#e11d48', '#7c3aed', '#0891b2', '#16a34a', '#ea580c']

const isFullscreen = ref(false)
const chartType = ref<'bar' | 'line' | 'combo' | 'hbar' | 'area' | 'pie'>('bar')
const axisMode = ref<'row' | 'col'>('row')
const showLegend = ref(true)
const showLabels = ref(false)
const stageRef = ref<HTMLElement | null>(null)
const chartInstance = ref<any>(null)
const loadError = ref('')
let resizeObserver: ResizeObserver | null = null
let stopThemeObserver: (() => void) | null = null
let renderSeq = 0
let unmounted = false

const dataset = computed(() => buildRangeChartDataset(props.matrix, { transpose: axisMode.value === 'col' }))

function buildEChartsOption() {
  const { categories, series } = dataset.value
  if (!series.length) return null
  const theme = resolveFlowDeskChartTheme(stageRef.value)

  const sharedTooltip = {
    backgroundColor: theme.tooltipBg,
    borderColor: theme.tooltipBorder,
    borderWidth: 1,
    textStyle: { color: theme.textPrimary, fontSize: 12 }
  }

  if (chartType.value === 'pie') {
    const first = series[0]
    const pieData = categories
      .map((name, i) => ({ name, value: first.values[i] ?? 0 }))
      .filter((item) => item.value > 0)
    return {
      color: theme.palette,
      tooltip: { ...sharedTooltip, trigger: 'item', formatter: '{b}: {c} ({d}%)' },
      legend: showLegend.value
        ? { top: 6, type: 'scroll', textStyle: { color: theme.textSecondary }, pageTextStyle: { color: theme.textSecondary } }
        : { show: false },
      series: [{
        name: first.name,
        type: 'pie',
        radius: ['42%', '70%'],
        center: ['50%', '56%'],
        itemStyle: { borderRadius: 6, borderColor: theme.canvasBg, borderWidth: 2 },
        label: { show: true, color: theme.textPrimary, formatter: '{b}: {d}%' },
        data: pieData
      }]
    }
  }

  const isHbar = chartType.value === 'hbar'
  const isCombo = chartType.value === 'combo'
  const hasDualAxis = isCombo && series.some((s) => s.isPercent) && series.some((s) => !s.isPercent)

  const valueAxis = (isPercentAxis: boolean) => ({
    type: 'value',
    name: isPercentAxis ? '%' : '',
    nameTextStyle: { color: theme.textSecondary, fontSize: 11 },
    axisLine: { lineStyle: { color: theme.axisLine } },
    axisLabel: {
      color: theme.textSecondary,
      fontSize: 11,
      formatter: isPercentAxis ? '{value}%' : undefined
    },
    splitLine: { lineStyle: { color: theme.splitLine, type: 'dashed' } }
  })

  const categoryAxis = {
    type: 'category',
    data: categories,
    axisLine: { lineStyle: { color: theme.axisLine } },
    axisTick: { alignWithLabel: true, lineStyle: { color: theme.axisLine } },
    axisLabel: {
      show: true,
      interval: categories.length <= 12 ? 0 : 'auto',
      color: theme.textPrimary,
      fontSize: 12,
      margin: 10
    }
  }

  return {
    color: theme.palette,
    tooltip: {
      ...sharedTooltip,
      trigger: 'axis',
      axisPointer: { type: chartType.value === 'line' || chartType.value === 'area' ? 'line' : 'shadow' }
    },
    legend: showLegend.value
      ? { top: 4, type: 'scroll', textStyle: { color: theme.textSecondary }, pageTextStyle: { color: theme.textSecondary } }
      : { show: false },
    grid: { top: showLegend.value ? 46 : 24, left: 24, right: hasDualAxis ? 36 : 24, bottom: 38, containLabel: true },
    xAxis: isHbar ? valueAxis(false) : categoryAxis,
    yAxis: isHbar
      ? categoryAxis
      : hasDualAxis
        ? [valueAxis(false), valueAxis(true)]
        : valueAxis(series.every((s) => s.isPercent)),
    series: series.map((s, idx) => {
      const useLine = chartType.value === 'line' || chartType.value === 'area' || (isCombo && (s.isPercent || idx > 0 && !hasDualAxis))
      return {
        name: s.name,
        type: useLine ? 'line' : 'bar',
        yAxisIndex: hasDualAxis && s.isPercent ? 1 : 0,
        smooth: useLine,
        areaStyle: chartType.value === 'area' ? { opacity: 0.18 } : undefined,
        barMaxWidth: 36,
        itemStyle: useLine ? undefined : { borderRadius: isHbar ? [0, 4, 4, 0] : [4, 4, 0, 0] },
        label: showLabels.value
          ? {
            show: true,
            position: isHbar ? 'right' : 'top',
            color: theme.textPrimary,
            fontSize: 11,
            formatter: s.isPercent ? '{c}%' : '{c}'
          }
          : { show: false },
        data: s.values
      }
    })
  }
}

async function renderChart() {
  if (!props.visible || !dataset.value.hasNumericData || unmounted) return
  loadError.value = ''
  const seq = ++renderSeq
  await nextTick()
  const el = stageRef.value
  if (!el || !el.isConnected || !props.visible || unmounted || seq !== renderSeq) return
  let echarts: Awaited<ReturnType<typeof loadEChartsRuntime>>
  try {
    echarts = await loadEChartsRuntime()
  } catch (err) {
    if (seq === renderSeq && !unmounted) {
      loadError.value = `图表引擎加载失败：${err instanceof Error ? err.message : String(err)}`
    }
    return
  }
  // 异步返回后再次核对弹窗状态、请求序号与 DOM 节点身份，防止关闭后泄漏实例
  if (seq !== renderSeq || !props.visible || unmounted || stageRef.value !== el || !el.isConnected) {
    return
  }
  if (chartInstance.value && chartInstance.value.getDom?.() !== el) {
    disposeChart()
  }
  if (!chartInstance.value) {
    chartInstance.value = echarts.init(el)
    if (typeof ResizeObserver !== 'undefined') {
      resizeObserver = new ResizeObserver(() => chartInstance.value?.resize())
      resizeObserver.observe(el)
    }
  }
  const option = buildEChartsOption()
  if (option) {
    chartInstance.value.setOption(option, true)
    chartInstance.value.resize()
  }
}

function disposeChart() {
  renderSeq += 1
  if (resizeObserver) {
    resizeObserver.disconnect()
    resizeObserver = null
  }
  if (chartInstance.value) {
    chartInstance.value.dispose()
    chartInstance.value = null
  }
}

async function copyChartImage() {
  if (!chartInstance.value) return
  const theme = resolveFlowDeskChartTheme(stageRef.value)
  const dataUrl = chartInstance.value.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: theme.canvasBg })
  try {
    if (typeof ClipboardItem !== 'undefined' && navigator.clipboard?.write) {
      const blob = await (await fetch(dataUrl)).blob()
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })])
      flowDeskToast.success('已复制高清图表图片')
      return
    }
  } catch {
    // 非 HTTPS 环境降级为下载
  }
  downloadChartImage()
  const isSecure = typeof window !== 'undefined' && window.isSecureContext
  flowDeskToast.info(
    isSecure
      ? '图片写入剪贴板失败（可能未授予剪贴板权限），已为您自动下载 PNG'
      : '当前非 HTTPS 环境不支持直接写入图片剪贴板，已为您自动下载 PNG'
  )
}

function downloadChartImage() {
  if (!chartInstance.value) return
  const theme = resolveFlowDeskChartTheme(stageRef.value)
  const dataUrl = chartInstance.value.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: theme.canvasBg })
  const a = document.createElement('a')
  a.href = dataUrl
  a.download = `flowdesk-range-chart-${Date.now()}.png`
  a.click()
}

const anchorRef = ref<HTMLElement | null>(null)
const contentHost = ref<HTMLElement | null>(null)
const keepAliveActive = ref(true)

function syncContentHost() {
  contentHost.value = anchorRef.value?.closest('.fd-schema-page') as HTMLElement | null
}

function handleEscClose(event: KeyboardEvent) {
  if (event.key === 'Escape' && props.visible && keepAliveActive.value) {
    emit('update:visible', false)
  }
}

onMounted(() => {
  keepAliveActive.value = true
  syncContentHost()
  window.addEventListener('keydown', handleEscClose)
})

onActivated(() => {
  keepAliveActive.value = true
  void nextTick(() => {
    syncContentHost()
    if (props.visible) {
      void renderChart()
    }
  })
})

onDeactivated(() => {
  keepAliveActive.value = false
})

watch(() => props.visible, (open) => {
  if (open) {
    syncContentHost()
    if (!stopThemeObserver) {
      stopThemeObserver = observeFlowDeskChartTheme(() => {
        if (props.visible) {
          void renderChart()
        }
      })
    }
    void renderChart()
  } else {
    stopThemeObserver?.()
    stopThemeObserver = null
    disposeChart()
  }
}, { immediate: true })

watch([dataset, chartType, showLegend, showLabels, isFullscreen], () => {
  if (props.visible) {
    void renderChart()
  }
})

onBeforeUnmount(() => {
  unmounted = true
  window.removeEventListener('keydown', handleEscClose)
  stopThemeObserver?.()
  stopThemeObserver = null
  disposeChart()
})
</script>

<style scoped>
.fd-rc-anchor {
  display: none;
}

.fd-rc-overlay {
  position: absolute;
  inset: 0;
  z-index: 56;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  background: rgba(15, 23, 42, 0.42);
  backdrop-filter: blur(2px);
  box-sizing: border-box;
}

.fd-rc-overlay--fullscreen {
  padding: 0;
}

.fd-rc-modal {
  width: 100%;
  height: 100%;
  max-width: 1360px;
  display: flex;
  flex-direction: column;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #1f2329);
  border: 1px solid var(--fd-border-default, #e2e8f0);
  border-radius: 12px;
  box-shadow: 0 20px 56px rgba(15, 23, 42, 0.24);
  overflow: hidden;
}

.fd-rc-modal--fullscreen {
  max-width: none;
  border-radius: 0;
  border: 0;
}

.fd-rc__topbar {
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 11px 16px;
  border-bottom: 1px solid var(--fd-border-subtle, #e2e8f0);
  background: var(--fd-bg-surface, #ffffff);
}

.fd-rc__brand {
  display: flex;
  align-items: center;
  gap: 10px;
}

.fd-rc__title {
  font-size: 15px;
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-rc__badge {
  padding: 2px 8px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--fd-primary) 14%, transparent);
  color: var(--fd-primary);
  font-size: 11.5px;
  font-weight: 500;
}

.fd-rc__top-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.fd-rc {
  flex: 1 1 auto;
  min-height: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px 16px 16px;
  box-sizing: border-box;
}

.fd-rc__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  padding: 8px 12px;
  background: var(--fd-surface-muted);
  border: 1px solid var(--fd-border);
  border-radius: 8px;
}

.fd-rc__switch {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--fd-text-secondary);
}

.fd-rc__exports {
  margin-left: auto;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.fd-rc__stage-wrap {
  flex: 1 1 auto;
  min-height: 0;
  border: 1px solid var(--fd-border);
  border-radius: 10px;
  background: var(--fd-surface);
  padding: 12px;
  display: flex;
}

.fd-rc__stage {
  width: 100%;
  height: 100%;
}

.fd-rc__empty {
  margin: auto;
  font-size: 13px;
  color: var(--fd-text-muted);
}
</style>
