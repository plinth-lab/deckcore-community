import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'
import { buildSelectDisplayState, buildVisibleSelectDisplayItems } from '../services/selectDisplay'

export interface SelectDisplayRuntimeContext {
  fieldValue: (field: FlowDeskField) => unknown
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  fieldAutoHeight: (field: FlowDeskField) => boolean
  structuredRowValue: (rowField: FlowDeskStructuredRowField, row: RowRecord) => unknown
  structuredRowOptions: (rowField: FlowDeskStructuredRowField, row: RowRecord) => FlowDeskOption[]
  structuredRowSelectValue: (value: unknown, rowField: FlowDeskStructuredRowField, options: FlowDeskOption[]) => unknown
  flattenOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
}

/** Projects select values into compact display tags without owning form or row mutation. */
export function useSelectDisplayRuntime(context: SelectDisplayRuntimeContext) {
  function availableWidth(width: unknown) {
    const numericWidth = Number(width || 350)
    if (!Number.isFinite(numericWidth) || numericWidth <= 0) return 180
    return Math.max(92, Math.min(420, numericWidth - 8))
  }

  function fieldItems(field: FlowDeskField) {
    return buildSelectDisplayState(context.fieldValue(field), context.fieldOptions(field)).displayItems
  }

  function fieldVisibleTags(field: FlowDeskField) {
    if (context.fieldAutoHeight(field)) return fieldItems(field)
    return buildVisibleSelectDisplayItems(fieldItems(field), availableWidth(field.width)).visibleItems
  }

  function fieldHiddenCount(field: FlowDeskField) {
    if (context.fieldAutoHeight(field)) return 0
    return buildVisibleSelectDisplayItems(fieldItems(field), availableWidth(field.width)).hiddenCount
  }

  function rowItems(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    const options = context.structuredRowOptions(rowField, row)
    return buildSelectDisplayState(
      context.structuredRowSelectValue(context.structuredRowValue(rowField, row), rowField, options),
      options
    ).displayItems
  }

  function rowVisibleTags(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    return buildVisibleSelectDisplayItems(rowItems(rowField, row), availableWidth(rowField.width)).visibleItems
  }

  function rowHiddenCount(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    return buildVisibleSelectDisplayItems(rowItems(rowField, row), availableWidth(rowField.width)).hiddenCount
  }

  function rowSelectedLabel(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    const options = context.structuredRowOptions(rowField, row)
    const value = context.structuredRowSelectValue(context.structuredRowValue(rowField, row), rowField, options)
    return context.flattenOptions(options).find((option) => String(option.value) === String(value))?.label || '请选择'
  }

  return {
    availableWidth,
    fieldItems,
    fieldVisibleTags,
    fieldHiddenCount,
    rowItems,
    rowVisibleTags,
    rowHiddenCount,
    rowSelectedLabel
  }
}
