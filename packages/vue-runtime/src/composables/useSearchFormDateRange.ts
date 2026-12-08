/**
 * Search form composable for date/week/granularity range filter values,
 * picker formatting, and input blur coordination.
 */
import { nextTick, type ComputedRef } from 'vue'
import type { FlowDeskFilter } from '../schema/types'
import {
  convertGranularityValue,
  normalizeDateRangeInputValue,
  parseGranularityDate,
  resolveDateDisplayFormat,
  resolveDatePickerType,
  resolveDateValueFormat,
  resolveRangePlaceholder
} from '../services/searchFormDateHelpers'

export interface UseSearchFormDateRangeOptions {
  values: () => Record<string, unknown>
  filterByKey: ComputedRef<Map<string, FlowDeskFilter>>
  reportGranularityEnabled: (field: FlowDeskFilter) => boolean
  reportGranularityValue: (field: FlowDeskFilter) => string | undefined
  activeFieldGranularity: (field: FlowDeskFilter) => string | undefined
  setFilter: (key: string, value: unknown) => void
}

/**
 * Encapsulates date/week range reading, normalization, granularity conversion,
 * and post-selection focus blur for DeckCoreSearchForm.
 */
export function useSearchFormDateRange(options: UseSearchFormDateRangeOptions) {
  function rangeValue(key: string, index: number) {
    const values = options.values()
    const value = Array.isArray(values[key]) ? values[key][index] : ''
    const field = options.filterByKey.value.get(key)
    if (field?.datePicker === 'week') {
      // 日期是本地日历值，不能用 new Date('YYYY-MM-DD') 按 UTC 解析导致美洲账号倒退一天。
      const parts = String(value ?? '').match(/^(\d{4})-(\d{2})-(\d{2})$/)
      return parts ? new Date(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3])).getTime() : ''
    }
    if (field && options.reportGranularityEnabled(field) && options.reportGranularityValue(field) === 'week') {
      const date = parseGranularityDate(String(value ?? ''), 'week')
      return date ? date.getTime() : ''
    }
    return value
  }

  function setRange(key: string, index: number, value: unknown) {
    const values = options.values()
    const current = Array.isArray(values[key]) ? [...(values[key] as unknown[])] : ['', '']
    current[index] = value
    // 两端清空表示取消范围；保留单端值供完整范围校验，避免空范围被序列化成逗号。
    const isEmpty = current.every((item) => item === '' || item === null || item === undefined)
    options.setFilter(key, isEmpty ? [] : current)
  }

  function blurActiveDatePickerInput() {
    if (typeof document === 'undefined') {
      return
    }
    const blurNow = () => {
      const active = document.activeElement as HTMLElement | null
      if (active && active.closest('.fd-ui-datepicker')) {
        active.blur()
      }
    }
    void nextTick(() => {
      blurNow()
      if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
        window.requestAnimationFrame(blurNow)
      }
    })
  }

  function normalizeDateRangeInput(field: FlowDeskFilter, value: unknown) {
    return normalizeDateRangeInputValue(field, value, options.activeFieldGranularity(field) || '')
  }

  function handleDatePickerChange(field: FlowDeskFilter, index: number, value: unknown) {
    setRange(field.key, index, normalizeDateRangeInput(field, value))
    blurActiveDatePickerInput()
  }

  function handleDatePickerVisibleChange(visible: boolean) {
    if (!visible) {
      blurActiveDatePickerInput()
    }
  }

  function handleDateNativeInput(field: FlowDeskFilter, index: number, event: Event) {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
      return
    }
    setRange(field.key, index, normalizeDateRangeInput(field, target.value))
  }

  function rangePlaceholder(field: FlowDeskFilter, index: number) {
    return resolveRangePlaceholder(field, index, options.activeFieldGranularity(field) || '')
  }

  function datePickerType(field: FlowDeskFilter) {
    return resolveDatePickerType(field, options.activeFieldGranularity(field) || '')
  }

  function rangePickerKey(field: FlowDeskFilter, index: number) {
    return `${field.key}:${index}:${datePickerType(field)}`
  }

  function isWeekPicker(field: FlowDeskFilter) {
    return datePickerType(field) === 'week'
  }

  function dateDisplayFormat(field: FlowDeskFilter) {
    return resolveDateDisplayFormat(field, options.activeFieldGranularity(field) || '')
  }

  function dateValueFormat(field: FlowDeskFilter) {
    return resolveDateValueFormat(field, options.activeFieldGranularity(field) || '')
  }

  function convertGranularityRangeValue(field: FlowDeskFilter, from: string, to: string) {
    const values = options.values()
    const current = Array.isArray(values[field.key]) ? [...(values[field.key] as unknown[])] : ['', '']
    const next = current.map((value) => convertGranularityValue(value, from, to))
    options.setFilter(field.key, next)
  }

  return {
    rangeValue,
    setRange,
    blurActiveDatePickerInput,
    handleDatePickerChange,
    handleDatePickerVisibleChange,
    handleDateNativeInput,
    rangePlaceholder,
    normalizeDateRangeInput,
    rangePickerKey,
    isWeekPicker,
    datePickerType,
    dateDisplayFormat,
    dateValueFormat,
    convertGranularityRangeValue
  }
}
