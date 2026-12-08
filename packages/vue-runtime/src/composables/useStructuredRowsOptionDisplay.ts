import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsOptionDisplayContext {
  values: Record<string, unknown>
  cache: Record<string, FlowDeskOption[]>
  optionRevision: { value: number }
  optionCacheKey: (api: string, dependencies?: string[], row?: RowRecord, includeDependencies?: boolean) => string
  normalizeOptions: (items: unknown) => FlowDeskOption[]
  orderOptions: (key: string, options: FlowDeskOption[], includeDefault?: boolean) => FlowDeskOption[]
}

/** Projects structured-row option sources into display/edit options without mutating row values. */
export function useStructuredRowsOptionDisplay(context: StructuredRowsOptionDisplayContext) {
  function rawOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
    const staticOptions = context.normalizeOptions(rowField.options || [])
    if (staticOptions.length) return staticOptions
    if (!rowField.optionsApi) return []
    const items = context.cache[context.optionCacheKey(
      rowField.optionsApi,
      rowField.dependsOn,
      row,
      rowField.remoteOnDependencyChange === true
    )] || []
    if (rowField.type !== 'optionValuePicker') return items
    const sourceField = rowField.optionSourceField || 'driver'
    const driverKey = String(row[sourceField] ?? context.values[sourceField] ?? '')
    return findOptionSource(items, driverKey, row, context.values)?.children || []
  }

  function options(rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
    void context.optionRevision.value
    const ordered = context.orderOptions(rowField.key, rawOptions(rowField, row), false)
    if (!['select', 'fieldPicker', 'optionValuePicker'].includes(rowField.type || '') && !rowField.multiple) {
      return ordered
    }
    return addChoiceKeys(ordered)
  }

  function findOptionSource(
    items: FlowDeskOption[],
    driverKey: string,
    row: RowRecord,
    values: Record<string, unknown>
  ) {
    if (!driverKey) return undefined
    const candidates = items.filter((item) => {
      const itemValue = String(item.value ?? '')
      const fieldKey = String(item.field_key ?? '')
      return itemValue === driverKey || fieldKey === driverKey
    })
    if (candidates.length <= 1) return candidates[0]
    const tableName = String(row.table_name ?? values.table_name ?? '')
    if (tableName) {
      const scoped = candidates.find((item) => String(item.table_name ?? '') === tableName && String(item.field_kind ?? '') !== 'common')
      if (scoped) return scoped
      const common = candidates.find((item) => String(item.table_name ?? '') === tableName)
      if (common) return common
    }
    return candidates.find((item) => String(item.field_kind ?? '') === 'common' && String(item.table_name ?? '') === '')
      || candidates[0]
  }

  function addChoiceKeys(options: FlowDeskOption[]): FlowDeskOption[] {
    return options.map((option) => option.children?.length
      ? { ...option, children: addChoiceKeys(option.children) }
      : { ...option, label: option.label.startsWith(`[${option.value}]`) ? option.label : `[${option.value}]${option.label}` })
  }

  function templateFieldSuggestions(
    rowField: FlowDeskStructuredRowField,
    row: RowRecord,
    query: string,
    flatten: (options: FlowDeskOption[]) => FlowDeskOption[],
    callback: (items: Array<{ value: string; label: string }>) => void
  ) {
    const text = String(query || '')
    const prefix = templateSearchPrefix(text)
    const matched = flatten(options(rowField, row))
      .filter((option) => {
        const value = String(option.value ?? '').toLowerCase()
        const label = String(option.label ?? '').toLowerCase()
        return prefix === '' || value.includes(prefix) || label.includes(prefix)
      })
      .slice(0, 20)
      .map((option) => ({
        value: templateSuggestionValue(text, String(option.value ?? '')),
        label: `${option.label}[${option.value}]`
      }))
    callback(matched)
  }

  function templateSearchPrefix(text: string) {
    const lastOpen = text.lastIndexOf('{')
    const lastClose = text.lastIndexOf('}')
    return lastOpen > lastClose ? text.slice(lastOpen + 1).trim().toLowerCase() : ''
  }

  function templateSuggestionValue(text: string, fieldKey: string) {
    const token = `{${fieldKey}}`
    const lastOpen = text.lastIndexOf('{')
    const lastClose = text.lastIndexOf('}')
    return lastOpen > lastClose ? `${text.slice(0, lastOpen)}${token}` : `${text}${token}`
  }

  return { rawOptions, options, findOptionSource, addChoiceKeys, templateFieldSuggestions }
}
