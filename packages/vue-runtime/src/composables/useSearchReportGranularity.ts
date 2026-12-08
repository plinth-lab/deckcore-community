import { computed, ref, watch } from 'vue'
import type { FlowDeskFilter } from '../schema/types'

export function replaceGranularityDimensionValues(
  current: unknown[],
  familyKeys: Set<string>,
  dimensionKey: string
): unknown[] {
  const firstFamilyIndex = current.findIndex((item) => familyKeys.has(String(item)))
  const remaining = current.filter((item) => !familyKeys.has(String(item)))
  remaining.splice(firstFamilyIndex >= 0 ? Math.min(firstFamilyIndex, remaining.length) : 0, 0, dimensionKey)
  return remaining
}

export interface UseSearchReportGranularityOptions {
  getFilters: () => FlowDeskFilter[]
  getValues: () => Record<string, unknown>
  onConvertRangeValue: (field: FlowDeskFilter, previous: string, next: string) => void
  onSetFilter: (key: string, value: unknown) => void
}

export function useSearchReportGranularity(options: UseSearchReportGranularityOptions) {
  const granularityConfigByTarget = computed(() => {
    const map = new Map<string, NonNullable<FlowDeskFilter['reportGranularity']>>()
    options.getFilters().forEach((field) => {
      if (field.reportGranularity?.target) {
        map.set(field.reportGranularity.target, field.reportGranularity)
      }
    })
    return map
  })

  // 粒度不能只从 dimension 反推：用户取消时间维度后，仍需保留当前周/月状态，
  // 这样后续切换只改变可选项文案，不会把已取消的时间维度重新注入请求。
  const reportGranularityState = ref<Record<string, string>>({})

  function reportGranularityEnabled(field: FlowDeskFilter) {
    return field.type === 'dateRange'
      && Boolean(field.reportGranularity?.target)
      && (field.reportGranularity?.items?.length || 0) > 0
  }

  function reportGranularityOptions(field: FlowDeskFilter) {
    return (field.reportGranularity?.items || []).map((item) => ({
      label: item.label,
      value: item.value
    }))
  }

  function reportGranularityForTarget(target: string) {
    return granularityConfigByTarget.value.get(target)
  }

  /** 返回当前报表日/周/月粒度对应的维度 key 集合。 */
  function timeDimensionFamily(target: string): Set<string> {
    const config = granularityConfigByTarget.value.get(target)
    if (!config) {
      return new Set()
    }
    return new Set(config.items.map((item) => String(item.dimensionKey)))
  }

  function reportDimensionValues(target: string) {
    const value = options.getValues()[target]
    return Array.isArray(value)
      ? value.slice()
      : value === undefined || value === null || value === '' ? [] : [value]
  }

  function reportGranularityValue(field: FlowDeskFilter) {
    const config = field.reportGranularity
    if (!config) {
      return 'day'
    }
    return reportGranularityState.value[field.key] || config.default
  }

  function replaceReportGranularityDimension(target: string, dimensionKey: string) {
    const config = reportGranularityForTarget(target)
    if (!config) {
      return reportDimensionValues(target)
    }
    const family = new Set(config.items.map((item) => String(item.dimensionKey)))
    return replaceGranularityDimensionValues(reportDimensionValues(target), family, dimensionKey)
  }

  function setReportGranularity(field: FlowDeskFilter, value: unknown) {
    const config = field.reportGranularity
    const selected = config?.items.find((item) => String(item.value) === String(value))
    if (!config || !selected) {
      return
    }
    const previous = reportGranularityValue(field)
    const next = String(value)
    const family = timeDimensionFamily(config.target)
    const hadTimeDimension = reportDimensionValues(config.target)
      .some((item) => family.has(String(item)))
    reportGranularityState.value[field.key] = next
    if (previous !== next) {
      options.onConvertRangeValue(field, previous, next)
    }
    if (hadTimeDimension) {
      options.onSetFilter(config.target, replaceReportGranularityDimension(config.target, selected.dimensionKey))
    }
  }

  function activeFieldGranularity(field: FlowDeskFilter): string | undefined {
    return reportGranularityEnabled(field) ? reportGranularityValue(field) : undefined
  }

  // 外部缓存或请求明确带时间维度时同步粒度；未带时间维度时保留本地状态，
  // 初始化才使用 default。这里绝不向 dimension 自动补值。
  watch(
    () => options.getFilters()
      .filter(reportGranularityEnabled)
      .map((field) => {
        const config = field.reportGranularity!
        const items = config.items.map((item) => `${item.value}:${item.dimensionKey}`).join(',')
        const values = reportDimensionValues(config.target).map(String).join(',')
        return `${field.key}:${config.target}:${config.default}:${items}:${values}`
      })
      .join('|'),
    () => {
      options.getFilters().filter(reportGranularityEnabled).forEach((field) => {
        const config = field.reportGranularity!
        const current = new Set(reportDimensionValues(config.target).map(String))
        const selected = config.items.find((item) => current.has(String(item.dimensionKey)))
        if (selected) {
          reportGranularityState.value[field.key] = String(selected.value)
          return
        }
        const active = reportGranularityState.value[field.key]
        if (!active || !config.items.some((item) => String(item.value) === String(active))) {
          const fallback = config.items.find((item) => String(item.value) === String(config.default)) || config.items[0]
          if (fallback) {
            reportGranularityState.value[field.key] = String(fallback.value)
          }
        }
      })
    },
    { immediate: true }
  )

  return {
    granularityConfigByTarget,
    reportGranularityState,
    reportGranularityEnabled,
    reportGranularityOptions,
    reportGranularityForTarget,
    timeDimensionFamily,
    reportDimensionValues,
    reportGranularityValue,
    replaceReportGranularityDimension,
    setReportGranularity,
    activeFieldGranularity
  }
}
