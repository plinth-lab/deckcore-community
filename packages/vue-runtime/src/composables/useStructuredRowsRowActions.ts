import type { ShallowRef } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export type PendingStructuredRows = {
  fieldKey: string
  mode: 'copy' | 'cut'
  indices: number[]
  rows: RowRecord[]
}

export interface StructuredRowsRowActionsContext {
  values: Record<string, unknown>
  pending: ShallowRef<PendingStructuredRows | null>
  selectedRows: Record<string, { indices: number[]; anchor: number }>
  selectedCells: Record<string, { rowIndex: number; fieldKey: string }>
  contextMenu: { visible: boolean; fieldKey: string; rowIndex: number; x: number; y: number }
  fixed: (field: FlowDeskField) => boolean
  rows: (field: FlowDeskField) => RowRecord[]
  blankRow: (field: FlowDeskField) => RowRecord
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  cellValue: (value: unknown, rowField: FlowDeskStructuredRowField) => string
  clearRecord: (record: Record<string, unknown>) => void
  clearSelection: () => void
  finishEdit: (field: FlowDeskField) => void
  selectCell: (field: FlowDeskField, row: number, fieldKey: string) => void
  focusGrid: (field: FlowDeskField) => void
  closeContextMenu: () => void
  copyClipboard: (text: string) => void | Promise<void>
  warning: (message: string) => void
  beforeMutation?: (field: FlowDeskField) => void
}

/** Owns local row selection and copy/cut staging; mutation remains a host callback. */
export function useStructuredRowsRowActions(context: StructuredRowsRowActionsContext) {
  function isSelected(field: FlowDeskField, rowIndex: number) {
    return context.selectedRows[field.key]?.indices.includes(rowIndex) === true
  }

  function openContextMenu(event: MouseEvent, field: FlowDeskField, rowIndex: number) {
    if (context.fixed(field) || field.disabled || field.readonly || rowIndex >= context.rows(field).length) return
    if (context.pending.value?.fieldKey !== field.key && !isSelected(field, rowIndex)) {
      selectRow(field, rowIndex)
    }
    Object.assign(context.contextMenu, {
      visible: true,
      fieldKey: field.key,
      rowIndex,
      x: event.clientX,
      y: event.clientY
    })
  }

  function selectRow(field: FlowDeskField, rowIndex: number, event?: PointerEvent) {
    context.finishEdit(field)
    const previous = context.selectedRows[field.key]
    const anchor = event?.shiftKey && previous ? previous.anchor : rowIndex
    const indices = event?.shiftKey && previous
      ? Array.from({ length: Math.abs(rowIndex - anchor) + 1 }, (_, i) => Math.min(rowIndex, anchor) + i)
      : event && (event.metaKey || event.ctrlKey) && previous
        ? previous.indices.includes(rowIndex)
          ? previous.indices.filter(i => i !== rowIndex)
          : [...previous.indices, rowIndex].sort((a, b) => a - b)
        : [rowIndex]
    context.clearSelection()
    context.selectedRows[field.key] = { indices, anchor }
    const firstField = context.displayFields(field)[0]
    if (firstField) context.selectCell(field, rowIndex, firstField.key)
    context.focusGrid(field)
  }

  function extendRow(field: FlowDeskField, rowIndex: number) {
    const selection = context.selectedRows[field.key]
    if (!selection || rowIndex < 0 || rowIndex >= context.rows(field).length) return
    const start = Math.min(selection.anchor, rowIndex)
    const end = Math.max(selection.anchor, rowIndex)
    context.selectedRows[field.key] = {
      anchor: selection.anchor,
      indices: Array.from({ length: end - start + 1 }, (_, index) => start + index)
    }
  }

  function insertRow(field: FlowDeskField, rowIndex: number) {
    if (context.fixed(field) || field.disabled || field.readonly) return
    context.beforeMutation?.(field)
    const rows = context.rows(field).map(row => ({ ...row }))
    rows.splice(Math.max(0, Math.min(rowIndex, rows.length)), 0, context.blankRow(field))
    context.values[field.key] = rows
    context.closeContextMenu()
  }

  async function stageRow(field: FlowDeskField, rowIndex: number, mode: 'copy' | 'cut') {
    if (context.fixed(field) || field.disabled || field.readonly) return
    const indices = isSelected(field, rowIndex) ? [...context.selectedRows[field.key].indices] : [rowIndex]
    const rows = context.rows(field)
    const snapshots: RowRecord[] = JSON.parse(JSON.stringify(
      indices.map(index => rows[index] || context.blankRow(field))
    ))
    context.pending.value = { fieldKey: field.key, mode, indices, rows: snapshots }
    context.closeContextMenu()
    const fields = context.displayFields(field)
    const text = snapshots.map(row => fields.map(rowField => {
      const value = context.cellValue(row[rowField.key], rowField)
      return /[\t\r\n"]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value
    }).join('\t')).join('\n')
    await context.copyClipboard(text)
  }

  function copyRow(field: FlowDeskField, rowIndex: number) {
    return stageRow(field, rowIndex, 'copy')
  }

  function cutRow(field: FlowDeskField, rowIndex: number) {
    return stageRow(field, rowIndex, 'cut')
  }

  function insertPending(field: FlowDeskField, rowIndex: number) {
    const pending = context.pending.value
    if (!pending || pending.fieldKey !== field.key || context.fixed(field) || field.disabled || field.readonly) return
    let rows = context.rows(field).map(row => ({ ...row }))
    context.beforeMutation?.(field)
    while (rows.length < rowIndex) rows.push(context.blankRow(field))
    let destination = rowIndex
    if (pending.mode === 'cut') {
      if (pending.indices.some((index, n) => JSON.stringify(rows[index] || context.blankRow(field)) !== JSON.stringify(pending.rows[n]))) {
        context.clearSelection()
        context.warning('源行已变化，请重新选择并剪切')
        return
      }
      destination -= pending.indices.filter(index => index < rowIndex).length
      rows = rows.filter((_, index) => !pending.indices.includes(index))
    }
    rows.splice(Math.max(0, destination), 0, ...JSON.parse(JSON.stringify(pending.rows)))
    context.values[field.key] = rows
    context.clearSelection()
  }

  return { isSelected, openContextMenu, selectRow, extendRow, insertRow, copyRow, cutRow, insertPending }
}
