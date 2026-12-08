import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsMutationContext {
  values: Record<string, unknown>
  rows: (field: FlowDeskField) => RowRecord[]
  tableFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  fixed: (field: FlowDeskField) => boolean
  fieldDisabled: (field: FlowDeskField) => boolean
  rowFieldDisabled: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => boolean
  blankRow: (field: FlowDeskField) => RowRecord
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  loadDependentOptions: (field: FlowDeskField, row: RowRecord, changedKey: string) => void
  loadVisibleOptions: (field: FlowDeskField, row: RowRecord) => void
  nextTick: (callback: () => void) => void
  scrollToLatest: (field: FlowDeskField) => void
  drag: { fieldKey: string; rowIndex: number; overKey: string }
  beforeMutation?: (field: FlowDeskField) => void
}

/** Owns structuredRows local row mutations while schema, permissions and values remain host-owned. */
export function useStructuredRowsMutations(context: StructuredRowsMutationContext) {
  function updateCell(field: FlowDeskField, rowIndex: number, rowFieldKey: string, value: unknown) {
    const rowField = context.tableFields(field).find(item => item.key === rowFieldKey)
    if (!rowField || context.rowFieldDisabled(field, rowField)) return

    context.beforeMutation?.(field)
    const rows = context.rows(field).map(row => ({ ...row }))
    while (rows.length <= rowIndex) rows.push(context.blankRow(field))
    rows[rowIndex] = context.cleanRow(field, { ...rows[rowIndex], [rowFieldKey]: value })
    context.values[field.key] = rows
    context.loadDependentOptions(field, rows[rowIndex], rowFieldKey)
  }

  function addRow(field: FlowDeskField, count = 1) {
    if (context.fixed(field) || context.fieldDisabled(field)) return
    const delta = Math.max(1, Math.floor(Number(count) || 1))
    context.beforeMutation?.(field)
    const rows = context.rows(field).map(row => ({ ...row }))
    for (let index = 0; index < delta; index += 1) {
      rows.push(context.blankRow(field))
    }
    context.values[field.key] = rows
    context.loadVisibleOptions(field, rows[rows.length - 1])
    context.nextTick(() => context.scrollToLatest(field))
  }

  function removeRow(field: FlowDeskField, rowIndex: number) {
    if (context.fixed(field) || context.fieldDisabled(field) || rowIndex >= context.rows(field).length) return
    context.beforeMutation?.(field)
    context.values[field.key] = context.rows(field)
      .filter((_, index) => index !== rowIndex)
      .map(row => ({ ...row }))
  }

  function dragKey(field: FlowDeskField, rowIndex: number) {
    return `${field.key}:${rowIndex}`
  }

  function startDrag(field: FlowDeskField, rowIndex: number, event: DragEvent) {
    if (context.fixed(field) || context.fieldDisabled(field)) {
      event.preventDefault()
      return
    }
    context.drag.fieldKey = field.key
    context.drag.rowIndex = rowIndex
    context.drag.overKey = dragKey(field, rowIndex)
    event.dataTransfer?.setData('text/plain', context.drag.overKey)
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
  }

  function clearDragOver(field: FlowDeskField, rowIndex: number) {
    if (context.drag.overKey === dragKey(field, rowIndex)) context.drag.overKey = ''
  }

  function clearDrag() {
    context.drag.fieldKey = ''
    context.drag.rowIndex = -1
    context.drag.overKey = ''
  }

  function dropRow(field: FlowDeskField, rowIndex: number) {
    if (context.fixed(field)
      || context.drag.fieldKey !== field.key
      || context.drag.rowIndex < 0
      || context.drag.rowIndex === rowIndex) {
      clearDrag()
      return
    }
    const rows = context.rows(field).map(row => ({ ...row }))
    context.beforeMutation?.(field)
    const [moved] = rows.splice(context.drag.rowIndex, 1)
    rows.splice(rowIndex, 0, moved)
    context.values[field.key] = rows
    clearDrag()
  }

  return { updateCell, addRow, removeRow, dragKey, startDrag, clearDragOver, dropRow, clearDrag }
}
