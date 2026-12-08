import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsSelectActionsContext {
  options: (rowField: FlowDeskStructuredRowField, row: RowRecord) => FlowDeskOption[]
  normalizeValues: (value: unknown, options: FlowDeskOption[]) => unknown[]
  toggleNode: (value: unknown, option: FlowDeskOption, options: FlowDeskOption[]) => unknown
  isDisabled: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => boolean
  updateCell: (field: FlowDeskField, rowIndex: number, key: string, value: unknown) => void
}

/** Applies structuredRows select actions through the host's typed value-update boundary. */
export function useStructuredRowsSelectActions(context: StructuredRowsSelectActionsContext) {
  function removeTag(
    field: FlowDeskField,
    rowIndex: number,
    rowField: FlowDeskStructuredRowField,
    row: RowRecord,
    removedValues: Array<string | number>
  ) {
    const removed = new Set(removedValues.map(String))
    const next = context.normalizeValues(row[rowField.key], context.options(rowField, row))
      .filter(value => !removed.has(String(value)))
    context.updateCell(field, rowIndex, rowField.key, next)
  }

  function nodeClick(
    field: FlowDeskField,
    rowIndex: number,
    rowField: FlowDeskStructuredRowField,
    row: RowRecord,
    option: FlowDeskOption
  ) {
    if (context.isDisabled(field, rowField) || !option || typeof option !== 'object') return
    const options = context.options(rowField, row)
    const next = rowField.multiple === true
      ? context.toggleNode(row[rowField.key], option, options)
      : options.find(item => String(item.value) === String(option.value))?.value
    context.updateCell(field, rowIndex, rowField.key, next)
  }

  return { removeTag, nodeClick }
}
