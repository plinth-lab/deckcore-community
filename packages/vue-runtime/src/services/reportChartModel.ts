import type { FlowDeskColumn, DeckCoreTable } from '../schema/types'
import { reportDisplayLabel } from './reportCellDisplay'

export type ChartType = 'bar' | 'line' | 'combo' | 'hbar' | 'pie' | 'area' | 'stacked' | 'funnel'
export type ChartSortMode = 'original' | 'dimension-asc' | 'dimension-desc' | 'metric-asc' | 'metric-desc'

export interface ChartSeriesModel {
  key: string
  name: string
  unit: string
  data: Array<number | null>
}

export interface ChartModel {
  categories: string[]
  series: ChartSeriesModel[]
}

export interface ChartMetricOption {
  key: string
  columnKey: string
  childKey?: string
  childIndex?: number
  name: string
  selectLabel: string
  columnType: string
}

export interface ChartDimensionOption {
  key: string
  title: string
  fields: string[]
  separator: string
}

export function sortChartRows(
  rows: Array<Record<string, unknown>>,
  mode: ChartSortMode,
  dimension: ChartDimensionOption | undefined,
  firstMetric: ChartMetricOption | undefined,
  columnMap?: Map<string, FlowDeskColumn>
): Array<Record<string, unknown>> {
  if (mode === 'original' || rows.length <= 1) {
    return rows
  }
  const byMetric = mode === 'metric-asc' || mode === 'metric-desc'
  const direction = mode.endsWith('-desc') ? -1 : 1
  if (byMetric) {
    if (!firstMetric) {
      return rows
    }
    const prepared = rows.map((row, index) => ({
      row,
      index,
      num: numericMetricValue(metricValue(row, firstMetric, columnMap))
    }))
    prepared.sort((left, right) => {
      if (left.num === right.num) {
        return left.index - right.index
      }
      if (left.num === null) return 1
      if (right.num === null) return -1
      const diff = (left.num - right.num) * direction
      return diff === 0 ? left.index - right.index : diff
    })
    return prepared.map((item) => item.row)
  }
  if (!dimension) {
    return rows
  }
  const prepared = rows.map((row, index) => {
    const raw = dimensionValue(row, dimension)
    const text = raw === undefined || raw === null ? '' : String(raw)
    const trimmed = text.trim()
    const empty = trimmed === '' || trimmed === '-'
    return {
      row,
      index,
      empty,
      num: empty ? null : numericMetricValue(trimmed),
      text
    }
  })
  prepared.sort((left, right) => {
    if (left.empty !== right.empty) {
      return left.empty ? 1 : -1
    }
    if (left.num !== null && right.num !== null) {
      const diff = (left.num - right.num) * direction
      return diff === 0 ? left.index - right.index : diff
    }
    if (left.text === right.text) {
      return left.index - right.index
    }
    const cmp = left.text.localeCompare(right.text, 'zh-CN', {
      numeric: true,
      sensitivity: 'base'
    }) * direction
    return cmp === 0 ? left.index - right.index : cmp
  })
  return prepared.map((item) => item.row)
}

export function buildChartModel(
  rows: Array<Record<string, unknown>>,
  dimension: ChartDimensionOption | undefined,
  metrics: ChartMetricOption[],
  seriesDimension?: ChartDimensionOption,
  topN = 8,
  columnMap?: Map<string, FlowDeskColumn>
): ChartModel {
  if (!dimension || metrics.length === 0) {
    return { categories: [], series: [] }
  }

  // 类 Excel 透视拆系列：按横轴 × 系列维度展开首指标，Top N 以外归入“其他”
  if (seriesDimension && seriesDimension.key !== dimension.key) {
    const primaryMetric = metrics[0]
    const categoryOrder: string[] = []
    const categorySet = new Set<string>()
    const bucketAgg = new Map<string, Map<string, { sum: number; count: number }>>()
    const seriesTotals = new Map<string, number>()
    const rawValues: unknown[] = []

    rows.forEach((row, index) => {
      const cat = categoryLabel(dimensionValue(row, dimension), index)
      const ser = categoryLabel(dimensionValue(row, seriesDimension), index)
      const raw = metricValue(row, primaryMetric, columnMap)
      rawValues.push(raw)
      const num = numericMetricValue(raw)
      if (!categorySet.has(cat)) {
        categorySet.add(cat)
        categoryOrder.push(cat)
      }
      if (num === null) return
      let serMap = bucketAgg.get(ser)
      if (!serMap) {
        serMap = new Map<string, { sum: number; count: number }>()
        bucketAgg.set(ser, serMap)
      }
      const prev = serMap.get(cat) || { sum: 0, count: 0 }
      serMap.set(cat, { sum: prev.sum + num, count: prev.count + 1 })
      seriesTotals.set(ser, (seriesTotals.get(ser) || 0) + Math.abs(num))
    })

    const unit = metricValueUnit(rawValues, primaryMetric)
    const isRate = unit === '%'
    const ranked = Array.from(seriesTotals.entries())
      .sort((a, b) => b[1] - a[1])
      .map(([name]) => name)
    const limit = topN > 0 ? topN : ranked.length
    const kept = ranked.slice(0, limit)
    const overflow = ranked.slice(limit)
    const series: ChartSeriesModel[] = kept.map((name) => {
      const serMap = bucketAgg.get(name)
      return {
        key: `pivot:${name}`,
        name,
        unit,
        data: categoryOrder.map((cat) => {
          const entry = serMap?.get(cat)
          if (!entry || entry.count === 0) return null
          const val = isRate ? entry.sum / entry.count : entry.sum
          return Number(val.toFixed(4))
        })
      }
    })
    if (overflow.length > 0 && !isRate) {
      series.push({
        key: 'pivot:__other__',
        name: `其他 (${overflow.length})`,
        unit,
        data: categoryOrder.map((cat) => {
          let sum = 0
          let hasAny = false
          overflow.forEach((name) => {
            const entry = bucketAgg.get(name)?.get(cat)
            if (entry && entry.count > 0) {
              sum += entry.sum
              hasAny = true
            }
          })
          return hasAny ? Number(sum.toFixed(4)) : null
        })
      })
    }
    return { categories: categoryOrder, series }
  }

  // 按横轴唯一分类去重聚合，避免多维明细行（或多个应用/渠道同日期）在横轴重复画柱子：
  // 金额/人数等可加指标自动求和，百分比/比率类指标求均值。
  const categoryOrder: string[] = []
  const categoryIndex = new Map<string, number>()
  const rowBuckets: number[][] = []
  rows.forEach((row, index) => {
    const label = categoryLabel(dimensionValue(row, dimension), index)
    let catIdx = categoryIndex.get(label)
    if (catIdx === undefined) {
      catIdx = categoryOrder.length
      categoryIndex.set(label, catIdx)
      categoryOrder.push(label)
      rowBuckets.push([])
    }
    rowBuckets[catIdx].push(index)
  })

  return {
    categories: categoryOrder,
    series: metrics.map((metric) => {
      const rawValues = rows.map((row) => metricValue(row, metric, columnMap))
      const unit = metricValueUnit(rawValues, metric)
      const isRate = unit === '%'
      const parsed = rawValues.map(numericMetricValue)
      const aggregated = rowBuckets.map((indices) => {
        if (indices.length === 1) {
          return parsed[indices[0]]
        }
        let sum = 0
        let count = 0
        indices.forEach((rowIdx) => {
          const val = parsed[rowIdx]
          if (val !== null) {
            sum += val
            count += 1
          }
        })
        if (count === 0) return null
        const result = isRate ? sum / count : sum
        return Number(result.toFixed(4))
      })
      return {
        key: metric.key,
        name: metric.name,
        unit,
        data: aggregated
      }
    })
  }
}

/** Sample up to 500 representative rows for chart column-role detection on large tables. */
export function sampleChartDetectionRows(rows: Array<Record<string, unknown>>) {
  if (rows.length <= 500) {
    return rows
  }
  const headCount = 300
  const tailBudget = 200
  const stride = Math.max(1, Math.floor((rows.length - headCount) / tailBudget))
  const picked = rows.slice(0, headCount)
  for (let i = headCount; i < rows.length && picked.length < 500; i += stride) {
    picked.push(rows[i])
  }
  return picked
}

/** Combine declared fields without materializing synthetic columns in report rows or exports. */
export function buildDimensionOptions(
  columns: FlowDeskColumn[],
  rows: Array<Record<string, unknown>>,
  configured: NonNullable<DeckCoreTable['chart']>['dimensions']
): ChartDimensionOption[] {
  const sampleRows = sampleChartDetectionRows(rows)
  const availableKeys = new Set(columns.map((column) => column.key))
  const composite = (configured || [])
    .filter((dimension) => (
      dimension.key
      && dimension.title
      && dimension.fields.length > 0
      && dimension.fields.every((field) => availableKeys.has(field))
    ))
    .map((dimension): ChartDimensionOption => ({
      key: dimension.key,
      title: dimension.title,
      fields: [...dimension.fields],
      separator: dimension.separator ?? ' / '
    }))
  const configuredKeys = new Set(composite.map((dimension) => dimension.key))
  const scalar = columns.filter((column) => {
    if (configuredKeys.has(column.key)) {
      return false
    }
    if (hasExplicitReportRoles(columns)) {
      return column.reportRole === 'dimension'
    }
    if (['actions', 'detail', 'html', 'link', 'multiline', 'media', 'image'].includes(column.type || '')) {
      return false
    }
    return sampleRows.every((row) => {
      const value = row[column.key]
      return typeof value !== 'object' || value === null
    })
  }).map((column): ChartDimensionOption => ({
    key: column.key,
    title: column.title,
    fields: [column.key],
    separator: ''
  }))
  return [...composite, ...scalar]
}

export function dimensionValue(row: Record<string, unknown>, dimension: ChartDimensionOption) {
  return dimension.fields
    .map((field) => row[field])
    .filter((value) => value !== undefined && value !== null && String(value).trim() !== '')
    .map(String)
    .join(dimension.separator)
}

export function buildMetricOptions(
  columns: FlowDeskColumn[],
  rows: Array<Record<string, unknown>>,
  columnMap?: Map<string, FlowDeskColumn>
): ChartMetricOption[] {
  const sampleRows = sampleChartDetectionRows(rows)
  const options: ChartMetricOption[] = []
  const hasExplicitRoles = hasExplicitReportRoles(columns)
  columns.forEach((column) => {
    if (hasExplicitRoles && column.reportRole !== 'metric') {
      return
    }
    if (['actions', 'detail', 'html', 'link', 'media', 'image'].includes(column.type || '')) {
      return
    }
    if (column.type !== 'multiline') {
      if (sampleRows.some((row) => numericMetricValue(row[column.key]) !== null)) {
        options.push({
          key: column.key,
          columnKey: column.key,
          name: column.title,
          selectLabel: column.title,
          columnType: column.type || 'text'
        })
      }
      return
    }

    metricLineEntries(sampleRows, column).forEach(([childKey, childLabel], childIndex) => {
      const metric: ChartMetricOption = {
        key: `${column.key}::${childKey}`,
        columnKey: column.key,
        childKey,
        childIndex,
        name: `${column.title} / ${childLabel}`,
        selectLabel: `${column.title} / ${childLabel}`,
        columnType: column.type || 'multiline'
      }
      if (sampleRows.some((row) => numericMetricValue(metricValue(row, metric, columnMap)) !== null)) {
        options.push(metric)
      }
    })
  })
  return options
}

/** Resolve raw report metric keys to flattened chart options without changing business order. */
export function resolveFunnelMetrics(stepKeys: string[], metricOptions: ChartMetricOption[]): ChartMetricOption[] {
  const byField = new Map<string, ChartMetricOption>()
  metricOptions.forEach((metric) => {
    const field = metric.childKey || metric.columnKey
    if (!byField.has(field)) {
      byField.set(field, metric)
    }
  })
  return stepKeys
    .map((key) => byField.get(key))
    .filter((metric): metric is ChartMetricOption => Boolean(metric))
}

export function hasExplicitReportRoles(columns: FlowDeskColumn[]) {
  return columns.some((column) => column.reportRole === 'dimension' || column.reportRole === 'metric')
}

export function metricLineEntries(rows: Array<Record<string, unknown>>, metric: FlowDeskColumn) {
  if (metric.metricLines && Object.keys(metric.metricLines).length) {
    return Object.entries(metric.metricLines)
  }
  const keys: string[] = []
  const seen = new Set<string>()
  for (const row of rows) {
    const value = row[metric.key]
    if (typeof value === 'object' && value !== null && !Array.isArray(value)) {
      Object.keys(value as Record<string, unknown>).forEach((key) => {
        if (!seen.has(key)) {
          seen.add(key)
          keys.push(key)
        }
      })
    }
  }
  return keys.map((key) => [key, key] as [string, string])
}

export function metricValue(
  row: Record<string, unknown>,
  metric: ChartMetricOption,
  columnMap?: Map<string, FlowDeskColumn>
) {
  const value = row[metric.columnKey]
  if (!metric.childKey) {
    return value
  }
  const record = typeof value === 'object' && value !== null && !Array.isArray(value)
    ? value as Record<string, unknown>
    : {}
  if (Array.isArray(value)) {
    if (metric.childIndex !== undefined && metric.childIndex >= 0) {
      return value[metric.childIndex]
    }
    const childKey = metric.childKey
    if (childKey !== undefined && /^\d+$/.test(childKey)) {
      return value[Number(childKey)]
    }
    const column = columnMap?.get(metric.columnKey)
    const index = Object.keys(column?.metricLines || {}).indexOf(metric.childKey)
    return index >= 0 ? value[index] : undefined
  }
  return record[metric.childKey]
}

export function categoryLabel(value: unknown, index: number) {
  return value === undefined || value === null || value === '' ? String(index + 1) : reportDisplayLabel(value)
}

export function compactAxisLabel(value: unknown) {
  const text = String(value ?? '')
  return text.length > 18 ? `${text.slice(0, 17)}...` : text
}

export function numericMetricValue(value: unknown): number | null {
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : null
  }
  const text = String(value ?? '').trim()
  if (!text || text === '-') {
    return null
  }
  let candidate = text
  if (candidate.charAt(0) === '$') {
    candidate = candidate.slice(1).trim()
  }
  if (candidate.slice(-1) === '%') {
    candidate = candidate.slice(0, -1).trim()
  }
  const plainNumber = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/
  const groupedNumber = /^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?(?:[eE][+-]?\d+)?$/
  if (!plainNumber.test(candidate) && !groupedNumber.test(candidate)) {
    return null
  }
  const normalized = candidate.replace(/,/g, '')
  const number = Number(normalized)
  return Number.isFinite(number) ? number : null
}

export function metricValueUnit(values: unknown[], metric: ChartMetricOption) {
  if (metric.columnType === 'money' || /(?:^|\s)USD(?:\s|$)/i.test(metric.name)) {
    return 'USD'
  }
  return values.some((value) => typeof value === 'string' && /%\s*$/.test(value)) ? '%' : ''
}

export function formatMetricValue(value: unknown, unit: string) {
  if (value === undefined || value === null) {
    return ''
  }
  return unit === 'USD' ? `${value} USD` : `${value}${unit}`
}
