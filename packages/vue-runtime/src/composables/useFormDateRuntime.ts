export interface FormDateRuntimeContext {
  setValue: (key: string, value: unknown) => void
}

/** Converts schema date types to Element Plus formats while preserving yearless month-day values. */
export function useFormDateRuntime(context: FormDateRuntimeContext) {
  const monthDayAnchorDate = new Date(2000, 0, 1)
  function dateType(type: string) {
    if (type === 'monthDay') return 'date'
    if (type === 'dateRange') return 'daterange'
    if (type === 'monthRange') return 'monthrange'
    if (type === 'dateTime') return 'datetime'
    if (type === 'dateTimeRange') return 'datetimerange'
    return 'date'
  }

  function dateDisplayFormat(type: string) {
    if (type === 'monthDay') return 'MM-DD'
    if (type === 'dateTime' || type === 'dateTimeRange') return 'YYYY-MM-DD HH:mm:ss'
    return type === 'monthRange' ? 'YYYY-MM' : 'YYYY-MM-DD'
  }

  function dateValueFormat(type: string) {
    return dateDisplayFormat(type)
  }

  function monthDayPickerValue(value: unknown) {
    const normalized = String(value ?? '').trim()
    if (!/^\d{2}-\d{2}$/.test(normalized)) return ''
    const [month, day] = normalized.split('-').map(Number)
    const anchored = new Date(2000, month - 1, day)
    return anchored.getFullYear() === 2000 && anchored.getMonth() === month - 1 && anchored.getDate() === day
      ? `2000-${normalized}`
      : ''
  }

  function updateMonthDayPickerValue(key: string, value: unknown) {
    if (value instanceof Date && !Number.isNaN(value.getTime())) {
      context.setValue(key, `${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`)
      return
    }
    const normalized = String(value ?? '').trim()
    context.setValue(key, /^\d{4}-\d{2}-\d{2}$/.test(normalized)
      ? normalized.slice(5)
      : (/^\d{2}-\d{2}$/.test(normalized) ? normalized : ''))
  }

  return { monthDayAnchorDate, dateType, dateDisplayFormat, dateValueFormat, monthDayPickerValue, updateMonthDayPickerValue }
}
