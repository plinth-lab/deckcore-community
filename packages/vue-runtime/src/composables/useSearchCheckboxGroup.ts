import type { FlowDeskFilter, FlowDeskOption } from '../schema/types'
import { FD_SELECT_ALL_VALUE, flattenCheckboxGroupOptions } from '../services/selectDisplay'

export interface UseSearchCheckboxGroupOptions {
  getFilters: () => FlowDeskFilter[]
  getFieldValue: (key: string) => unknown
  getFilterOptions: (field: FlowDeskFilter) => FlowDeskOption[]
  getReportGranularityForTarget: (target: string) => NonNullable<FlowDeskFilter['reportGranularity']> | undefined
  getReportGranularityValue: (field: FlowDeskFilter) => string
  getTimeDimensionFamily: (target: string) => Set<string>
  onSetFilter: (key: string, value: unknown) => void
}

export function useSearchCheckboxGroup(options: UseSearchCheckboxGroupOptions) {
  function checkboxGroupSelectAllEnabled(field: FlowDeskFilter) {
    return field.selectAll === true
  }

  function checkboxGroupRealOptions(field: FlowDeskFilter) {
    const flattened = flattenCheckboxGroupOptions(options.getFilterOptions(field))
    const config = options.getReportGranularityForTarget(field.key)
    if (!config) {
      return flattened
    }
    const sourceField = options.getFilters().find((item) => item.reportGranularity?.target === field.key)
    const activeValue = sourceField ? options.getReportGranularityValue(sourceField) : config.default
    const active = config.items.find((item) => String(item.value) === String(activeValue))
      || config.items.find((item) => String(item.value) === String(config.default))
      || config.items[0]
    if (!active) {
      return flattened
    }
    const family = options.getTimeDimensionFamily(field.key)
    const familyIndex = flattened.findIndex((option) => family.has(String(option.value)))
    const declaredActive = flattened.find((option) => String(option.value) === String(active.dimensionKey))
    const activeOption: FlowDeskOption = declaredActive || {
      value: active.dimensionKey,
      label: active.value === 'day' ? '日期' : active.value === 'month' ? '月份' : active.label
    }
    const result = flattened.filter((option) => !family.has(String(option.value)))
    result.splice(familyIndex >= 0 ? Math.min(familyIndex, result.length) : 0, 0, activeOption)
    return result
  }

  function checkboxGroupValue(field: FlowDeskFilter) {
    const value = options.getFieldValue(field.key)
    const selected = Array.isArray(value)
      ? value
      : value === undefined || value === null || value === '' ? [] : [value]
    const optionValues = checkboxGroupRealOptions(field).map((option) => option.value)
    return checkboxGroupSelectAllEnabled(field)
      && optionValues.length > 1
      && optionValues.every((optionValue) => selected.some((item) => String(item) === String(optionValue)))
      ? [FD_SELECT_ALL_VALUE, ...selected]
      : selected
  }

  function checkboxGroupOptions(field: FlowDeskFilter) {
    const realOptions = checkboxGroupRealOptions(field)
    return checkboxGroupSelectAllEnabled(field) && realOptions.length > 1
      ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...realOptions]
      : realOptions
  }

  function setCheckboxGroupValue(field: FlowDeskFilter, values: unknown[]) {
    options.onSetFilter(field.key, values)
  }

  function setCheckboxGroupFilter(field: FlowDeskFilter, value: unknown) {
    const next = Array.isArray(value) ? value : []
    const realValues = checkboxGroupRealOptions(field).map((option) => option.value)
    if (!checkboxGroupSelectAllEnabled(field)) {
      setCheckboxGroupValue(field, next.filter((item) => String(item) !== FD_SELECT_ALL_VALUE))
      return
    }
    const previous = checkboxGroupValue(field)
    const previouslyAll = previous.some((item) => String(item) === FD_SELECT_ALL_VALUE)
    const nextHasAll = next.some((item) => String(item) === FD_SELECT_ALL_VALUE)
    const nextRealValues = next.filter((item) => String(item) !== FD_SELECT_ALL_VALUE)
    if (nextHasAll && !previouslyAll) {
      setCheckboxGroupValue(field, realValues)
      return
    }
    if (previouslyAll && !nextHasAll && nextRealValues.length === realValues.length) {
      setCheckboxGroupValue(field, [])
      return
    }
    setCheckboxGroupValue(field, nextRealValues)
  }

  return {
    checkboxGroupValue,
    checkboxGroupOptions,
    checkboxGroupSelectAllEnabled,
    checkboxGroupRealOptions,
    setCheckboxGroupValue,
    setCheckboxGroupFilter
  }
}
