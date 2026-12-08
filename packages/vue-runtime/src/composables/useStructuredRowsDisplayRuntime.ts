import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsDisplayContext {
  rows: (field: FlowDeskField) => RowRecord[]
  fields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  fieldVisible: (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  options: (rowField: FlowDeskStructuredRowField, row: RowRecord) => FlowDeskOption[]
  isSelect: (rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  isTreeSelect: (rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  splitValue: (value: unknown) => unknown[]
  flattenOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
  isEmpty: (value: unknown) => boolean
  configValue: (field: FlowDeskField, key: string) => unknown
  validationFields: () => FlowDeskField[]
}

/** Projects structuredRows cell/card text and option-config duplicate errors without owning row/schema state. */
export function useStructuredRowsDisplayRuntime(context: StructuredRowsDisplayContext) {
  const optionLabelCache = new WeakMap<FlowDeskOption[], Map<string, string>>()

  function getOptionLabelMap(options: FlowDeskOption[]) {
    let map = optionLabelCache.get(options)
    if (!map) {
      map = new Map<string, string>()
      const flat = context.flattenOptions(options)
      for (let i = 0; i < flat.length; i += 1) {
        const opt = flat[i]
        map.set(String(opt.value), opt.label)
      }
      optionLabelCache.set(options, map)
    }
    return map
  }

  function cellValue(value: unknown, field: FlowDeskStructuredRowField) {
    if (value === undefined || value === null) return ''
    if (Array.isArray(value)) {
      return field.multiline || field.multiple || field.type === 'optionValuePicker'
        ? value.join('\n')
        : JSON.stringify(value)
    }
    return typeof value === 'object' ? JSON.stringify(value) : String(value)
  }

  function cellPreview(value: unknown, field: FlowDeskStructuredRowField, row: RowRecord) {
    if (value === undefined || value === null || value === '') return ''
    if (context.isSelect(field, row) || context.isTreeSelect(field, row)) {
      const labelMap = getOptionLabelMap(context.options(field, row))
      if (!field.multiple) {
        const key = String(value)
        return labelMap.get(key) || key
      }
      const selected = context.splitValue(value)
      return selected.map(item => {
        const key = String(item)
        return labelMap.get(key) || key
      }).join('、')
    }
    return cellValue(value, field)
  }

  function meta(field: FlowDeskField) {
    const labels = context.displayFields(field).map(item => item.label).join(' / ')
    return `${context.rows(field).length} 行 · ${labels}`
  }

  function cardTitle(field: FlowDeskField, row: RowRecord, rowIndex: number) {
    const titleField = context.fields(field).find(rowField => (
      context.fieldVisible(field, rowField, row) && !context.isEmpty(row[rowField.key])
    ))
    if (!titleField) return `第 ${rowIndex + 1} 行`
    return `${titleField.label}：${cellPreview(row[titleField.key], titleField, row)}`
  }

  function cardSummary(field: FlowDeskField, row: RowRecord) {
    return context.fields(field)
      .filter(rowField => context.fieldVisible(field, rowField, row) && !context.isEmpty(row[rowField.key]))
      .slice(1, 4)
      .map(rowField => `${rowField.label} ${cellPreview(row[rowField.key], rowField, row)}`)
      .join(' · ')
  }

  function duplicateFixedValues(field: FlowDeskField) {
    if (field.key !== 'option_config' || String(context.configValue(field, 'type') || 'fixed') !== 'fixed') {
      return new Set<string>()
    }
    const seen = new Set<string>()
    const duplicates = new Set<string>()
    context.rows(field).forEach(row => {
      const value = String(row.value ?? '').trim()
      if (!value) return
      if (seen.has(value)) duplicates.add(value)
      else seen.add(value)
    })
    return duplicates
  }

  function fieldError(field: FlowDeskField, rowIndex: number, rowField: FlowDeskStructuredRowField) {
    if (rowField.key !== 'value') return ''
    const value = String(context.rows(field)[rowIndex]?.value ?? '').trim()
    return value && duplicateFixedValues(field).has(value) ? '选项值重复' : ''
  }

  function validationError() {
    const field = context.validationFields().find(item => (
      item.type === 'structuredRows' && duplicateFixedValues(item).size > 0
    ))
    if (!field) return ''
    return `固定选项值重复：${Array.from(duplicateFixedValues(field)).join('、')}`
  }

  return { cellValue, cellPreview, meta, cardTitle, cardSummary, duplicateFixedValues, fieldError, validationError }
}
