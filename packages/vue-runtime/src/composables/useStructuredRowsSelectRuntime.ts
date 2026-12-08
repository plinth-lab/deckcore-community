import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsSelectRuntimeContext {
  configOptions: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => FlowDeskOption[]
  rowOptions: (rowField: FlowDeskStructuredRowField, row: RowRecord) => FlowDeskOption[]
  usesVirtualOptions: (owner: FlowDeskStructuredRowField, options: FlowDeskOption[]) => boolean
  hasNestedOptions: (options: FlowDeskOption[]) => boolean
  splitValue: (value: unknown) => unknown[]
  matchingValue: (value: unknown, options: FlowDeskOption[]) => string | number | null | undefined
  normalizeVirtualMultiSelect: (value: unknown, previous: unknown, options: FlowDeskOption[]) => unknown
  virtualMultiSelectModel: (value: unknown, options: FlowDeskOption[]) => unknown
  normalizeTreeValues: (value: unknown, options: FlowDeskOption[]) => unknown
  treeOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
  updateCell: (field: FlowDeskField, rowIndex: number, key: string, value: unknown) => void
}

/** Owns structuredRows select value projection and normalization, not row permissions or value storage. */
export function useStructuredRowsSelectRuntime(context: StructuredRowsSelectRuntimeContext) {
  function configUsesVirtualSelect(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
    return context.usesVirtualOptions(rowField, context.configOptions(field, rowField))
  }

  function rowUsesVirtualSelect(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    return context.usesVirtualOptions(rowField, context.rowOptions(rowField, row))
  }

  function isTreeSelect(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    return (rowField.type === 'optionValuePicker' || rowField.multiple === true)
      && context.rowOptions(rowField, row).length > 0
  }

  function isSelect(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    if (rowField.type === 'optionValuePicker') return context.rowOptions(rowField, row).length > 0
    return rowField.type === 'select' || rowField.type === 'fieldPicker'
  }

  function usesVirtualTreeSelect(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    const options = context.rowOptions(rowField, row)
    return isTreeSelect(rowField, row) && context.hasNestedOptions(options)
  }

  function selectValue(value: unknown, rowField: FlowDeskStructuredRowField, options: FlowDeskOption[] = []) {
    if (rowField.multiple === true) {
      return context.splitValue(value).map(item => context.matchingValue(item, options)).filter(isOptionValue)
    }
    return context.matchingValue(value, options)
  }

  function virtualSelectValue(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    const options = context.rowOptions(rowField, row)
    return rowField.multiple === true
      ? context.virtualMultiSelectModel(row[rowField.key], options)
      : selectValue(row[rowField.key], rowField, options)
  }

  function updateVirtualSelectCell(
    field: FlowDeskField,
    rowIndex: number,
    rowField: FlowDeskStructuredRowField,
    row: RowRecord,
    value: unknown
  ) {
    const options = context.rowOptions(rowField, row)
    const nextValue = rowField.multiple === true
      ? context.normalizeVirtualMultiSelect(value, row[rowField.key], options)
      : context.matchingValue(value, options)
    context.updateCell(field, rowIndex, rowField.key, nextValue)
  }

  function treeOptions(rowField: FlowDeskStructuredRowField, row: RowRecord) {
    return context.treeOptions(context.rowOptions(rowField, row))
  }

  function normalizeSelectUpdate(value: unknown, rowField: FlowDeskStructuredRowField, options: FlowDeskOption[] = []) {
    return rowField.multiple === true ? context.normalizeTreeValues(value, options) : context.matchingValue(value, options)
  }

  return {
    configUsesVirtualSelect,
    rowUsesVirtualSelect,
    usesVirtualTreeSelect,
    isTreeSelect,
    isSelect,
    selectValue,
    virtualSelectValue,
    updateVirtualSelectCell,
    treeOptions,
    normalizeSelectUpdate
  }
}

function isOptionValue(value: string | number | null | undefined): value is string | number {
  return value !== undefined && value !== null
}
