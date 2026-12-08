import type { FlowDeskFilter } from '../schema/types'

export function isDateRange(field: FlowDeskFilter): boolean {
  return field.type === 'dateRange' || field.type === 'dateTimeRange' || field.type === 'monthRange'
}

export function padDateNumber(value: number): string {
  return String(value).padStart(2, '0')
}

export function formatDate(date: Date): string {
  return [
    date.getFullYear(),
    padDateNumber(date.getMonth() + 1),
    padDateNumber(date.getDate())
  ].join('-')
}

export function formatMonth(date: Date): string {
  return [date.getFullYear(), padDateNumber(date.getMonth() + 1)].join('-')
}

export function formatDateTime(date: Date): string {
  return `${formatDate(date)} ${padDateNumber(date.getHours())}:${padDateNumber(date.getMinutes())}:${padDateNumber(date.getSeconds())}`
}

export function isoWeekInfo(date: Date): { year: number; week: number } {
  const utc = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
  const day = utc.getUTCDay() || 7
  utc.setUTCDate(utc.getUTCDate() + 4 - day)
  const yearStart = new Date(Date.UTC(utc.getUTCFullYear(), 0, 1))
  const week = Math.ceil(((utc.getTime() - yearStart.getTime()) / 86400000 + 1) / 7)
  return { year: utc.getUTCFullYear(), week }
}

export function mondayOfIsoWeek(year: number, week: number): Date {
  const jan4 = new Date(Date.UTC(year, 0, 4))
  const day = jan4.getUTCDay() || 7
  const jan4Monday = new Date(Date.UTC(year, 0, 4 - (day - 1)))
  return new Date(jan4Monday.getTime() + (week - 1) * 7 * 86400000)
}

export function parseDateLike(rawValue: string): Date | null {
  if (/^\d{10}$/.test(rawValue) || /^\d{13}$/.test(rawValue)) {
    const timestamp = Number(rawValue.length === 10 ? `${rawValue}000` : rawValue)
    const date = new Date(timestamp)
    return Number.isNaN(date.getTime()) ? null : date
  }

  if (/^\d{8}$/.test(rawValue)) {
    const parsed = new Date(
      Number(rawValue.slice(0, 4)),
      Number(rawValue.slice(4, 6)) - 1,
      Number(rawValue.slice(6, 8))
    )
    return Number.isNaN(parsed.getTime()) ? null : parsed
  }

  const normalized = rawValue
    .replace(/[年/.]/g, '-')
    .replace(/月/g, '-')
    .replace(/日/g, '')
    .replace(/\s+/g, ' ')
    .trim()
  const date = new Date(normalized)
  if (!Number.isNaN(date.getTime())) {
    return date
  }

  const parts = normalized.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2})(?::(\d{1,2}))?(?::(\d{1,2}))?)?$/)
  if (!parts) {
    return null
  }
  const parsed = new Date(
    Number(parts[1]),
    Number(parts[2]) - 1,
    Number(parts[3]),
    Number(parts[4] || 0),
    Number(parts[5] || 0),
    Number(parts[6] || 0)
  )
  return Number.isNaN(parsed.getTime()) ? null : parsed
}

export function parseGranularityDate(value: string, granularity: string): Date | null {
  if (granularity === 'week') {
    const match = value.match(/^(\d{4})-W(\d{1,2})$/)
    if (!match) {
      return null
    }
    return mondayOfIsoWeek(Number(match[1]), Number(match[2]))
  }
  if (granularity === 'month') {
    const match = value.match(/^(\d{4})-(\d{1,2})$/)
    if (!match) {
      return null
    }
    const date = new Date(Number(match[1]), Number(match[2]) - 1, 1)
    return Number.isNaN(date.getTime()) ? null : date
  }
  return parseDateLike(value)
}

export function formatGranularityDate(date: Date, granularity: string): string {
  if (granularity === 'week') {
    const info = isoWeekInfo(date)
    return `${info.year}-W${padDateNumber(info.week)}`
  }
  if (granularity === 'month') {
    return formatMonth(date)
  }
  return formatDate(date)
}

export function convertGranularityValue(rawValue: unknown, from: string, to: string): string {
  const value = String(rawValue ?? '').trim()
  if (!value) {
    return ''
  }
  const date = parseGranularityDate(value, from)
  if (!date) {
    return value
  }
  return formatGranularityDate(date, to)
}

export function resolveRangePlaceholder(field: FlowDeskFilter, index: number, granularity?: string): string {
  if (Array.isArray(field.placeholder)) {
    return String(field.placeholder[index] || '')
  }
  if (field.type === 'dateTimeRange') {
    return index === 0 ? '开始时间' : '结束时间'
  }
  if (field.type === 'monthRange') {
    return index === 0 ? '开始月份' : '结束月份'
  }
  if (granularity === 'week') {
    return index === 0 ? '开始周' : '结束周'
  }
  if (granularity === 'month') {
    return index === 0 ? '开始月份' : '结束月份'
  }
  return index === 0 ? '开始日期' : '结束日期'
}

export function resolveDatePickerType(field: FlowDeskFilter, granularity?: string): 'week' | 'datetime' | 'month' | 'date' {
  if (field.datePicker === 'week') return 'week'
  if (field.type === 'dateTimeRange') {
    return 'datetime'
  }
  if (granularity) {
    if (granularity === 'week') {
      return 'week'
    }
    if (granularity === 'month') {
      return 'month'
    }
    return 'date'
  }
  return field.type === 'monthRange' ? 'month' : 'date'
}

export function resolveDateDisplayFormat(field: FlowDeskFilter, granularity?: string): string {
  if (field.datePicker === 'week') return 'gggg-ww周'
  if (field.type === 'dateTimeRange') {
    return 'YYYY-MM-DD HH:mm:ss'
  }
  if (granularity === 'week') {
    // 业务值仍提交 '2026-Wxx'；展示层统一使用 '2026-36周' 的业务口径。
    return 'gggg-ww周'
  }
  if (granularity === 'month') {
    return 'YYYY-MM'
  }
  return field.type === 'monthRange' ? 'YYYY-MM' : 'YYYY-MM-DD'
}

export function resolveDateValueFormat(field: FlowDeskFilter, granularity?: string): string {
  // 固定周选择提交日期；用时间戳衔接 Element，避免周格式 token 反向解析错位。
  if (field.datePicker === 'week') return 'x'
  if (granularity === 'week') {
    // Element 用 dayjs(value, format) 非严格解析 'gggg-[W]ww'，实测会把任意日期错位到 W26；
    // 改用 'x'（毫秒时间戳）作为 value-format 彻底绕开 ISO 周 token 的解析缺陷。
    // 业务值 '2026-Wxx' 由 rangeValue / normalizeDateRangeInput 在存储层手动转换。
    return 'x'
  }
  return resolveDateDisplayFormat(field, granularity)
}

export function normalizeDateRangeInputValue(field: FlowDeskFilter, value: unknown, granularity?: string): string {
  if (value === undefined || value === null) {
    return ''
  }
  const rawValue = String(value).trim()
  if (!rawValue) {
    return ''
  }
  if (field.datePicker === 'week' && /^\d{4}-\d{2}-\d{2}$/.test(rawValue)) return rawValue
  if (granularity) {
    if (granularity === 'week') {
      // Element 在 value-format='x' 时把选中值格式化为毫秒时间戳；这里转回业务存储/提交的 '2026-Wxx'
      if (/^\d{10,13}$/.test(rawValue)) {
        const date = parseDateLike(rawValue)
        return date ? formatGranularityDate(date, 'week') : rawValue
      }
      return rawValue
    }
    if (granularity === 'month') {
      return rawValue
    }
  }
  const date = parseDateLike(rawValue)
  if (!date) {
    return rawValue
  }
  if (field.type === 'dateTimeRange') {
    return formatDateTime(date)
  }
  return field.type === 'monthRange' ? formatMonth(date) : formatDate(date)
}
