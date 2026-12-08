import { ref } from 'vue'

export interface MetricTooltipState {
  visible: boolean
  text: string
  left: number
  top: number
  placement: 'top' | 'bottom'
}

export interface MetricTooltipAnchorRect {
  left: number
  top: number
  right: number
  bottom: number
  width: number
}

export function computeMetricTooltipLayout(
  rect: MetricTooltipAnchorRect,
  estimatedTextWidth: number,
  viewportWidth: number,
  viewportHeight: number
): { left: number; top: number; placement: 'top' | 'bottom' } {
  const safeViewportWidth = Math.max(16, viewportWidth)
  const safeViewportHeight = Math.max(16, viewportHeight)
  const availableWidth = Math.max(1, Math.min(320, safeViewportWidth - 16))
  const tooltipWidth = Math.min(availableWidth, Math.max(44, estimatedTextWidth + 18))
  const estimatedLines = Math.max(1, Math.ceil((estimatedTextWidth + 18) / availableWidth))
  const estimatedHeight = estimatedLines * 17 + 12
  const spaceAbove = rect.top - 8
  const spaceBelow = safeViewportHeight - rect.bottom - 8
  const placement: 'top' | 'bottom' = spaceAbove >= estimatedHeight || spaceAbove >= spaceBelow
    ? 'top'
    : 'bottom'
  return {
    left: Math.max(8 + tooltipWidth / 2, Math.min(safeViewportWidth - 8 - tooltipWidth / 2, rect.left + rect.width / 2)),
    top: placement === 'top' ? rect.top - 8 : rect.bottom + 8,
    placement
  }
}

export interface UseTableMetricTooltipOptions {
  estimateTextWidth: (text: string) => number
  delayMs?: number
}

export function useTableMetricTooltip(options: UseTableMetricTooltipOptions) {
  const delayMs = options.delayMs ?? 500
  const metricTooltip = ref<MetricTooltipState>({
    visible: false,
    text: '',
    left: 0,
    top: 0,
    placement: 'top'
  })

  let metricTooltipTimer = 0
  let metricTooltipTarget: HTMLElement | null = null

  function hasActiveMetricTooltip() {
    return Boolean(metricTooltipTimer || metricTooltip.value.visible)
  }

  function hideMetricTooltip() {
    if (metricTooltipTimer) {
      window.clearTimeout(metricTooltipTimer)
      metricTooltipTimer = 0
    }
    metricTooltipTarget = null
    if (metricTooltip.value.visible) {
      metricTooltip.value = {
        visible: false,
        text: '',
        left: 0,
        top: 0,
        placement: 'top'
      }
    }
  }

  /** 直接给定 tooltip 锚点元素，用于虚拟表单元格上的事件委托定位。 */
  function scheduleMetricTooltipOn(target: HTMLElement | null, text: string) {
    hideMetricTooltip()
    if (!target || !text) {
      return
    }
    metricTooltipTarget = target
    metricTooltipTimer = window.setTimeout(() => {
      metricTooltipTimer = 0
      if (metricTooltipTarget !== target || !target.isConnected) {
        return
      }
      const rect = target.getBoundingClientRect()
      const viewportWidth = window.innerWidth || document.documentElement.clientWidth || 1024
      const viewportHeight = window.innerHeight || document.documentElement.clientHeight || 768
      const layout = computeMetricTooltipLayout(rect, options.estimateTextWidth(text), viewportWidth, viewportHeight)
      metricTooltip.value = {
        visible: true,
        text,
        left: layout.left,
        top: layout.top,
        placement: layout.placement
      }
    }, delayMs)
  }

  function scheduleMetricTooltip(event: MouseEvent, text: string) {
    scheduleMetricTooltipOn(event.currentTarget as HTMLElement | null, text)
  }

  /** 表格容器级 metric tooltip 委托：单元格无需各自绑定 mouseenter/mouseleave。 */
  function handleTableMetricMouseOver(event: MouseEvent) {
    const target = event.target as HTMLElement | null
    const metric = target?.closest?.('[data-fd-metric-label]') as HTMLElement | null
    if (!metric) {
      return
    }
    scheduleMetricTooltipOn(metric, metric.dataset.fdMetricLabel || '')
  }

  function handleTableMetricMouseOut(event: MouseEvent) {
    const target = event.target as HTMLElement | null
    if (target?.closest?.('[data-fd-metric-label]')) {
      hideMetricTooltip()
    }
  }

  return {
    metricTooltip,
    hasActiveMetricTooltip,
    scheduleMetricTooltip,
    scheduleMetricTooltipOn,
    handleTableMetricMouseOver,
    handleTableMetricMouseOut,
    hideMetricTooltip
  }
}
