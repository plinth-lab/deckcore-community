import type { Ref } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'

type GridSelection = { kind: 'cells' | 'columns' | 'all' }
type GridState = {
  selections: Record<string, GridSelection | undefined>
  select: (key: string, cell: { row: number; column: number }, extend?: boolean, kind?: 'cells' | 'columns' | 'all') => void
}

export interface StructuredRowsKeyboardContext {
  visible: boolean
  body: Ref<HTMLElement | undefined>
  selectedCells: Record<string, { rowIndex: number; fieldKey: string }>
  selectedRows: Record<string, { indices: number[]; anchor: number }>
  editingCells: Record<string, string>
  contextMenu: { visible: boolean }
  grid: GridState
  fields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  rows: (field: FlowDeskField) => Array<Record<string, unknown>>
  sourceRows: (field: FlowDeskField) => Array<Record<string, unknown>>
  fixed: (field: FlowDeskField) => boolean
  addRow: (field: FlowDeskField, count?: number) => void
  addExtraColumn?: (field: FlowDeskField) => void
  focusGrid: (field: FlowDeskField) => void
  allFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  cellKey: (row: number, fieldKey: string) => string
  inputMultiline: (field: FlowDeskStructuredRowField) => boolean
  startEdit: (field: FlowDeskField, row: number, fieldKey: string, initialText?: string) => void
  finishEdit: (field: FlowDeskField) => void
  closeContextMenu: () => void
  clearCells: (field: FlowDeskField) => void
  copyRow: (field: FlowDeskField, row: number) => void | Promise<void>
  cutRow: (field: FlowDeskField, row: number) => void | Promise<void>
  undo: (field: FlowDeskField) => void
  redo: (field: FlowDeskField) => void
  fillDown: (field: FlowDeskField) => void
  clearRecord: (record: Record<string, unknown>) => void
  escape: (value: string) => string
}

/** Owns keyboard semantics for a structuredRows grid without owning its form data. */
export function useStructuredRowsKeyboard(context: StructuredRowsKeyboardContext) {
  function scrollCellIntoView(field: FlowDeskField, row: number, fieldKey: string) {
    queueMicrotask(() => {
      const root = context.body.value?.querySelector(`[data-fd-structured-key="${context.escape(field.key)}"]`)
      root?.querySelector(`[data-fd-structured-cell="${context.escape(context.cellKey(row, fieldKey))}"]`)
        ?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
    })
  }

  function moveDown(field: FlowDeskField, backwards = false) {
    const selected = context.selectedCells[field.key]
    if (!selected) return
    const fields = context.fields(field)
    const column = fields.findIndex(item => item.key === selected.fieldKey)
    if (column < 0) return
    const visibleRows = context.rows(field)
    const sourceRows = context.sourceRows(field)
    const canAppend = !backwards && !context.fixed(field) && !field.disabled && !field.readonly
    if (canAppend && selected.rowIndex >= visibleRows.length - 1) {
      const needed = Math.max(1, selected.rowIndex + 2 - sourceRows.length)
      context.addRow(field, needed)
    } else if (canAppend && selected.rowIndex === sourceRows.length - 1) {
      context.addRow(field)
    }
    const row = Math.max(0, Math.min(context.rows(field).length - 1, selected.rowIndex + (backwards ? -1 : 1)))
    if (row < 0) return
    context.selectedCells[field.key] = { rowIndex: row, fieldKey: selected.fieldKey }
    context.clearRecord(context.selectedRows)
    context.grid.select(field.key, { row, column })
    context.focusGrid(field)
    scrollCellIntoView(field, row, selected.fieldKey)
  }

  function moveHorizontal(field: FlowDeskField, backwards = false) {
    const selected = context.selectedCells[field.key]
    if (!selected) return
    let fields = context.fields(field)
    const currentColumn = fields.findIndex(item => item.key === selected.fieldKey)
    if (currentColumn < 0) return
    if (!backwards && currentColumn === fields.length - 1 && !field.disabled && !field.readonly && context.addExtraColumn) {
      context.addExtraColumn(field)
      fields = context.fields(field)
    }
    const column = Math.max(0, Math.min(fields.length - 1, currentColumn + (backwards ? -1 : 1)))
    const nextFieldKey = fields[column].key
    context.selectedCells[field.key] = { rowIndex: selected.rowIndex, fieldKey: nextFieldKey }
    context.clearRecord(context.selectedRows)
    context.grid.select(field.key, { row: selected.rowIndex, column })
    context.focusGrid(field)
    scrollCellIntoView(field, selected.rowIndex, nextFieldKey)
  }

  function handleTextInput(field: FlowDeskField, text: string) {
    const selected = context.selectedCells[field.key]
    if (!text || !selected || selected.rowIndex < 0 || context.editingCells[field.key]) return
    context.startEdit(field, selected.rowIndex, selected.fieldKey, text)
  }

  function handleKeydown(field: FlowDeskField, event: KeyboardEvent) {
    if (context.contextMenu.visible && event.key === 'Escape') {
      event.preventDefault()
      context.closeContextMenu()
      return
    }
    const selected = context.selectedCells[field.key]
    if ((event.metaKey || event.ctrlKey) && selected && !context.editingCells[field.key]) {
      if (event.key.toLowerCase() === 'z') {
        event.preventDefault()
        event.shiftKey ? context.redo(field) : context.undo(field)
        return
      }
      if (event.key.toLowerCase() === 'y') {
        event.preventDefault()
        context.redo(field)
        return
      }
      if (event.key.toLowerCase() === 'd') {
        event.preventDefault()
        context.fillDown(field)
        return
      }
    }
    if ((event.metaKey || event.ctrlKey) && selected && context.selectedRows[field.key]?.indices.length
      && !context.editingCells[field.key]) {
      if (event.key.toLowerCase() === 'c') {
        event.preventDefault()
        void context.copyRow(field, selected.rowIndex)
        return
      }
      if (event.key.toLowerCase() === 'x') {
        event.preventDefault()
        void context.cutRow(field, selected.rowIndex)
        return
      }
    }
    if (!context.editingCells[field.key]) {
      if (!selected || event.isComposing) return
      const key = event.key.toLowerCase()
      if ((event.metaKey || event.ctrlKey) && key === 'a') {
        event.preventDefault()
        event.stopPropagation()
        context.clearRecord(context.selectedRows)
        context.grid.select(field.key, { row: 0, column: 0 }, false, 'all')
        return
      }
      if (event.key === 'Delete' || event.key === 'Backspace') {
        event.preventDefault()
        context.clearCells(field)
        return
      }
      if (event.key === 'Enter') {
        event.preventDefault()
        event.stopPropagation()
        moveDown(field, event.shiftKey)
        return
      }
      if (event.key === 'F2') {
        if (selected.rowIndex < 0) return
        event.preventDefault()
        event.stopPropagation()
        context.startEdit(field, selected.rowIndex, selected.fieldKey)
        return
      }
      if (event.key === 'Tab') {
        event.preventDefault()
        event.stopPropagation()
        moveHorizontal(field, event.shiftKey)
        return
      }
      const directions: Record<string, [number, number]> = {
        ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1]
      }
      const direction = directions[event.key]
      if (direction) {
        event.preventDefault()
        const fields = context.fields(field)
        const row = Math.max(-1, Math.min(context.rows(field).length - 1, selected.rowIndex + direction[0]))
        const column = Math.max(0, Math.min(fields.length - 1, fields.findIndex(item => item.key === selected.fieldKey) + direction[1]))
        context.selectedCells[field.key] = { rowIndex: row, fieldKey: fields[column].key }
        context.grid.select(field.key, { row, column }, event.shiftKey)
        scrollCellIntoView(field, row, fields[column].key)
      }
      return
    }
    if (event.key === 'Escape' && !event.isTrusted) return
    if (event.isComposing) return
    if (event.key === 'Enter') {
      const editingCell = context.editingCells[field.key]
      const separator = editingCell.indexOf(':')
      const editingFieldKey = separator >= 0 ? editingCell.slice(separator + 1) : ''
      const rowField = context.allFields(field).find(item => item.key === editingFieldKey)
      const target = event.target
      const isTextarea = target instanceof HTMLTextAreaElement
        || (target instanceof Element && target.closest('textarea') !== null)
      if (isTextarea && rowField && context.inputMultiline(rowField) && event.altKey) {
        event.stopPropagation()
        if (event.altKey && !event.isComposing && target instanceof HTMLTextAreaElement) {
          event.preventDefault()
          target.setRangeText('\n', target.selectionStart, target.selectionEnd, 'end')
          target.dispatchEvent(new Event('input', { bubbles: true }))
        }
        return
      }
      if (target instanceof Element && target.closest('[role="combobox"][aria-expanded="true"]')) return
    }
    if (event.key === 'Tab') {
      event.preventDefault()
      event.stopPropagation()
      context.finishEdit(field)
      moveHorizontal(field, event.shiftKey)
      return
    }
    if (event.key === 'Escape' || event.key === 'Enter') {
      event.preventDefault()
      event.stopPropagation()
      context.finishEdit(field)
      if (event.key === 'Enter') moveDown(field, event.shiftKey)
      else context.focusGrid(field)
    }
  }

  return { handleKeydown, handleTextInput }
}
