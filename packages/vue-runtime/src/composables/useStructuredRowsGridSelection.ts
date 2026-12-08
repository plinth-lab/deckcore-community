import { nextTick, type Ref } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'

type GridSelection = { kind: 'cells' | 'columns' | 'all' }
type GridState = {
  selections: Record<string, GridSelection | undefined>
  select: (key: string, cell: { row: number; column: number }, extend?: boolean, kind?: 'cells' | 'columns' | 'all') => void
}

export interface StructuredRowsGridSelectionContext {
  body: Ref<HTMLElement | undefined>
  selectedCells: Record<string, { rowIndex: number; fieldKey: string }>
  selectedRows: Record<string, { indices: number[]; anchor: number }>
  editingCells: Record<string, string>
  rowResize: { active: boolean }
  columnResize: { active: boolean }
  grid: GridState
  bounds: (field: FlowDeskField) => { top: number; bottom: number; left: number; right: number } | null
  rows: (field: FlowDeskField) => Array<Record<string, unknown>>
  fields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  isEditing: (field: FlowDeskField, row: number, fieldKey: string) => boolean
  finishEditing: (field: FlowDeskField) => void
  clearRows: () => void
  clearRecord: (record: Record<string, unknown>) => void
  escape: (value: string) => string
  pendingCells?: { value: { fieldKey: string; range: { top: number; bottom: number; left: number; right: number }; mode: 'copy' | 'cut' } | null }
}

/** Keeps pointer selection and focus behavior separate from clipboard transforms and cell values. */
export function useStructuredRowsGridSelection(context: StructuredRowsGridSelectionContext) {
  function isCellSelected(field: FlowDeskField, row: number, key: string) {
    const range = context.bounds(field)
    const column = context.fields(field).findIndex(item => item.key === key)
    return !!range && row >= range.top && row <= range.bottom && column >= range.left && column <= range.right
  }

  function isColumnSelected(field: FlowDeskField, column: number) {
    const range = context.bounds(field)
    return !!range && context.grid.selections[field.key]?.kind === 'columns'
      && column >= range.left && column <= range.right
  }

  function focusGrid(field: FlowDeskField) {
    nextTick(() => {
      if (context.editingCells[field.key]) return
      context.body.value?.querySelector<HTMLElement>(
        `[data-fd-structured-key="${context.escape(field.key)}"] .fd-structured-rows__grid-input`
      )?.focus({ preventScroll: true })
    })
  }

  function isHeaderRowSelected(field: FlowDeskField) {
    const range = context.bounds(field)
    const count = context.fields(field).length
    return !!range && count > 0 && range.top === -1 && range.left === 0 && range.right >= count - 1
  }

  function selectHeaderRow(field: FlowDeskField, event: PointerEvent) {
    const fields = context.fields(field)
    if (!fields.length) return
    context.finishEditing(field)
    context.clearRecord(context.selectedRows)
    context.selectedCells[field.key] = { rowIndex: -1, fieldKey: fields[0].key }
    if (event.shiftKey && context.grid.selections[field.key]?.kind === 'cells') {
      context.grid.select(field.key, { row: -1, column: fields.length - 1 }, true, 'cells')
    } else {
      context.grid.select(field.key, { row: -1, column: 0 }, false, 'cells')
      context.grid.select(field.key, { row: -1, column: fields.length - 1 }, true, 'cells')
    }
    focusGrid(field)
  }

  function handleCellPointerDown(field: FlowDeskField, row: number, key: string, event: PointerEvent) {
    if (row < -1) return
    if (row >= 0 && (row >= context.rows(field).length || context.isEditing(field, row, key))) return
    if (row === -1) context.finishEditing(field)
    event.preventDefault()
    context.clearRecord(context.selectedRows)
    const column = context.fields(field).findIndex(item => item.key === key)
    if (column < 0) return
    context.grid.select(field.key, { row, column }, event.shiftKey)
    context.selectedCells[field.key] = { rowIndex: row, fieldKey: key }
    focusGrid(field)
  }

  function extendCell(field: FlowDeskField, row: number, key: string, event: PointerEvent) {
    if (row < -1 || (row >= 0 && row >= context.rows(field).length) || event.buttons !== 1 || context.editingCells[field.key]
      || context.columnResize.active || context.rowResize.active) return
    if (context.grid.selections[field.key]?.kind !== 'cells' || context.selectedRows[field.key]?.indices.length) return
    const column = context.fields(field).findIndex(item => item.key === key)
    if (column < 0) return
    context.grid.select(field.key, { row, column }, true)
  }

  function selectColumn(field: FlowDeskField, column: number, event: PointerEvent) {
    context.finishEditing(field)
    context.clearRecord(context.selectedRows)
    const key = context.fields(field)[column]?.key
    if (!key) return
    context.selectedCells[field.key] = { rowIndex: 0, fieldKey: key }
    context.grid.select(field.key, { row: 0, column }, event.shiftKey, 'columns')
    focusGrid(field)
  }

  function extendColumn(field: FlowDeskField, column: number, event: PointerEvent) {
    if (event.buttons !== 1 || context.columnResize.active || context.grid.selections[field.key]?.kind !== 'columns') return
    context.grid.select(field.key, { row: 0, column }, true, 'columns')
  }

  return {
    isCellSelected,
    isColumnSelected,
    isHeaderRowSelected,
    selectHeaderRow,
    focusGrid,
    handleCellPointerDown,
    extendCell,
    selectColumn,
    extendColumn
  }
}
