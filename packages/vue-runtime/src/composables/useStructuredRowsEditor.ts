import type { Ref, ShallowRef } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'
import { useStructuredRowsMutations } from './useStructuredRowsMutations'
import { useStructuredRowsClipboard } from './useStructuredRowsClipboard'
import { useStructuredRowsGridSelection } from './useStructuredRowsGridSelection'
import { useStructuredRowsKeyboard } from './useStructuredRowsKeyboard'
import { useStructuredRowsRowActions, type PendingStructuredRows } from './useStructuredRowsRowActions'
import { useStructuredRowsDismissal } from './useStructuredRowsDismissal'
import { createStructuredRowsHistory } from '../services/structuredRowsHistory'
import type { PendingStructuredRowsCells } from './useStructuredRowsClipboard'

export interface StructuredRowsEditorContext {
  visible: boolean
  body: Ref<HTMLElement | undefined>
  values: Record<string, unknown>
  extraColumns: Record<string, number>
  editingCells: Record<string, string>
  selectedCells: Record<string, { rowIndex: number; fieldKey: string }>
  selectedRows: Record<string, { indices: number[]; anchor: number }>
  pendingRows: ShallowRef<PendingStructuredRows | null>
  pendingCells: ShallowRef<PendingStructuredRowsCells | null>
  contextMenu: { visible: boolean; fieldKey: string; rowIndex: number; x: number; y: number }
  contextMenuStyle: { value: Record<string, string> }
  drag: { fieldKey: string; rowIndex: number; overKey: string }
  grid: {
    selections: Record<string, { kind: 'cells' | 'columns' | 'all' } | undefined>
    select: (key: string, cell: { row: number; column: number }, extend?: boolean, kind?: 'cells' | 'columns' | 'all') => void
    clear: () => void
    bounds: (key: string, rows: number, columns: number) => { top: number; bottom: number; left: number; right: number } | null
  }
  dimensions: {
    rowResize: { active: boolean }
    columnResize: { active: boolean }
    cardFieldStyle: (field: FlowDeskStructuredRowField) => Record<string, string | undefined>
    controlStyle: (field: FlowDeskStructuredRowField) => Record<string, string | undefined>
    autoHeight: (field: FlowDeskStructuredRowField) => boolean
    tableHeightStyle: (field: FlowDeskField, row: number) => Record<string, string | undefined>
    startRowHeightResize: (event: PointerEvent, field: FlowDeskField, row: number, selectedIndices?: number[]) => void
    tableColumnWidth: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => string | number
    startColumnResize: (event: PointerEvent, field: FlowDeskField, key: string) => void
  }
  rows: (field: FlowDeskField) => RowRecord[]
  tableRows: (field: FlowDeskField) => RowRecord[]
  tableFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  allFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  fixed: (field: FlowDeskField) => boolean
  rowFieldDisabled: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => boolean
  fieldVisible: (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  blankRow: (field: FlowDeskField) => RowRecord
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  cellValue: (value: unknown, rowField: FlowDeskStructuredRowField) => string
  rowOptions: (rowField: FlowDeskStructuredRowField, row: RowRecord) => any[]
  flattenOptions: (options: any[]) => any[]
  loadDependentOptions: (field: FlowDeskField, row: RowRecord, key: string) => void
  loadVisibleOptions: (field: FlowDeskField, row: RowRecord) => void
  loadAllOptions: () => void
  scrollToLatest: (field: FlowDeskField) => void
  nextTick: (callback: () => void) => void
  inputName: (fieldKey: string, row: number, fieldKeyInRow: string) => string
  clearRecord: (record: Record<string, unknown>) => void
  cssEscape: (value: string) => string
  isMultiline: (field: FlowDeskStructuredRowField) => boolean
  warning: (message: string) => void
  copyClipboard: (text: string) => void | Promise<void>
}

/** Owns structuredRows edit coordination: selection, keyboard, clipboard and row actions. */
export function useStructuredRowsEditor(context: StructuredRowsEditorContext) {
  const history = createStructuredRowsHistory(context.values)
  const beforeMutation = (field: FlowDeskField) => history.record(field.key)
  function cellKey(row: number, fieldKey: string) { return `${row}:${fieldKey}` }

  function isCellEditing(field: FlowDeskField, row: number, fieldKey: string) {
    return context.editingCells[field.key] === cellKey(row, fieldKey)
  }

  function selectCell(field: FlowDeskField, row: number, fieldKey: string) {
    context.selectedCells[field.key] = { rowIndex: row, fieldKey }
    const column = context.tableFields(field).findIndex(item => item.key === fieldKey)
    context.grid.select(field.key, { row, column })
  }

  function startEdit(field: FlowDeskField, row: number, fieldKey: string, initialText?: string) {
    const rowField = context.tableFields(field).find(item => item.key === fieldKey)
    const rowValue = context.rows(field)[row] || context.tableRows(field)[row]
    if (row < 0 || !rowValue) return
    if (!rowField || context.rowFieldDisabled(field, rowField) || !context.fieldVisible(field, rowField, rowValue)) return
    if (row >= context.rows(field).length) {
      if (context.fixed(field) || field.disabled || field.readonly) return
      while (row >= context.rows(field).length) mutations.addRow(field)
    }
    const options = context.rowOptions(rowField, rowValue)
    const isSelect = rowField.type === 'select' || rowField.type === 'fieldPicker'
      || ((rowField.type === 'optionValuePicker' || rowField.multiple) && options.length > 0)
    if (initialText !== undefined) {
      if (!isSelect) mutations.updateCell(field, row, fieldKey, initialText)
    }
    selectCell(field, row, fieldKey)
    context.editingCells[field.key] = cellKey(row, fieldKey)
    context.nextTick(() => {
      const root = document.querySelector<HTMLElement>(`[data-fd-structured-key="${context.cssEscape(field.key)}"]`)
      const cellEl = root?.querySelector<HTMLElement>(`[data-fd-structured-cell="${context.cssEscape(cellKey(row, fieldKey))}"]`)
      const input = root?.querySelector<HTMLElement>(`[name="${context.cssEscape(context.inputName(field.key, row, fieldKey))}"]`)
      input?.focus()
      if (initialText !== undefined && !isSelect && (input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement)) {
        input.setSelectionRange(input.value.length, input.value.length)
      }
      if (isSelect) {
        const trigger = (input?.getAttribute('role') === 'combobox' ? input : null)
          || cellEl?.querySelector<HTMLElement>('button[role="combobox"], [role="combobox"], .fd-form-virtual-tree-select__reference')
        if (trigger && trigger.getAttribute('aria-expanded') !== 'true') {
          trigger.click()
        }
      }
      if (input?.getAttribute('role') === 'combobox') {
        if (initialText !== undefined && isSelect && input instanceof HTMLInputElement) {
          const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set
          setter?.call(input, initialText)
          input.dispatchEvent(new Event('input', { bubbles: true }))
        }
      }
    })
  }

  function finishEdit(field: FlowDeskField) { delete context.editingCells[field.key] }

  function clearSelection() {
    context.clearRecord(context.selectedRows)
    context.pendingRows.value = null
    context.grid.clear()
    context.clearRecord(context.selectedCells)
    closeContextMenu()
  }

  function closeContextMenu() { context.contextMenu.visible = false }
  function isRowSelected(field: FlowDeskField, row: number) { return rowActions.isSelected(field, row) }
  function openContextMenu(event: MouseEvent, field: FlowDeskField, row: number) { rowActions.openContextMenu(event, field, row) }
  function selectRow(field: FlowDeskField, row: number, event?: PointerEvent) { rowActions.selectRow(field, row, event) }
  function extendRow(field: FlowDeskField, row: number) { rowActions.extendRow(field, row) }
  function insertRow(field: FlowDeskField, row: number) { rowActions.insertRow(field, row) }
  function copyRow(field: FlowDeskField, row: number) { return rowActions.copyRow(field, row) }
  function cutRow(field: FlowDeskField, row: number) { return rowActions.cutRow(field, row) }
  function insertPending(field: FlowDeskField, row: number) { rowActions.insertPending(field, row) }

  function bounds(field: FlowDeskField) {
    return context.grid.bounds(field.key, context.tableRows(field).length, context.tableFields(field).length)
  }

  const mutations = useStructuredRowsMutations({
    values: context.values, rows: context.rows, tableFields: context.tableFields, fixed: context.fixed,
    fieldDisabled: field => field.disabled === true || field.readonly === true,
    rowFieldDisabled: context.rowFieldDisabled, blankRow: context.blankRow, cleanRow: context.cleanRow,
    loadDependentOptions: context.loadDependentOptions, loadVisibleOptions: context.loadVisibleOptions,
    nextTick: context.nextTick, scrollToLatest: context.scrollToLatest, drag: context.drag, beforeMutation
  })

  const clipboard = useStructuredRowsClipboard({
    values: context.values, extraColumns: context.extraColumns, editingCells: context.editingCells,
    selectedRows: context.selectedRows, grid: context.grid, bounds, fixed: context.fixed, rows: context.rows,
    tableRows: context.tableRows, tableFields: context.tableFields, displayFields: context.displayFields,
    fieldDisabled: context.rowFieldDisabled, rowFieldVisible: context.fieldVisible, rowOptions: context.rowOptions,
    blankRow: context.blankRow, cleanRow: context.cleanRow, cellValue: context.cellValue,
    flattenOptions: context.flattenOptions, loadAllOptions: context.loadAllOptions, warning: context.warning,
    pendingCells: context.pendingCells, beforeMutation
  })

  const gridSelection = useStructuredRowsGridSelection({
    body: context.body, selectedCells: context.selectedCells, selectedRows: context.selectedRows,
    editingCells: context.editingCells, rowResize: context.dimensions.rowResize,
    columnResize: context.dimensions.columnResize, grid: context.grid, bounds, rows: context.tableRows,
    fields: context.tableFields, isEditing: isCellEditing, finishEditing: finishEdit,
    clearRows: clearSelection, clearRecord: context.clearRecord, escape: context.cssEscape
  })

  const rowActions = useStructuredRowsRowActions({
    values: context.values, pending: context.pendingRows, selectedRows: context.selectedRows,
    selectedCells: context.selectedCells, contextMenu: context.contextMenu, fixed: context.fixed,
    rows: context.rows, blankRow: context.blankRow, displayFields: context.displayFields,
    cellValue: context.cellValue, clearRecord: context.clearRecord, clearSelection, finishEdit,
    selectCell, focusGrid: gridSelection.focusGrid, closeContextMenu, copyClipboard: context.copyClipboard,
    warning: context.warning, beforeMutation
  })

  const keyboard = useStructuredRowsKeyboard({
    visible: context.visible, body: context.body, selectedCells: context.selectedCells,
    selectedRows: context.selectedRows, editingCells: context.editingCells, contextMenu: context.contextMenu,
    grid: context.grid, fields: context.tableFields, rows: context.tableRows, sourceRows: context.rows,
    fixed: context.fixed, addRow: mutations.addRow,
    addExtraColumn: (field: FlowDeskField) => {
      if (field.disabled || field.readonly) return
      const displayCount = context.displayFields(field).length
      const baseExtra = Math.max(0, 10 - displayCount)
      const maxExtra = Math.max(0, 200 - displayCount)
      const current = Math.max(baseExtra, context.extraColumns[field.key] || 0)
      context.extraColumns[field.key] = Math.min(maxExtra, current + 1)
    },
    focusGrid: gridSelection.focusGrid, allFields: context.allFields,
    cellKey, inputMultiline: context.isMultiline, startEdit, finishEdit, closeContextMenu,
    clearCells: field => clipboard.clearCells(field), copyRow, cutRow, undo, redo, fillDown: clipboard.fillDown,
    clearRecord: context.clearRecord, escape: context.cssEscape
  })

  const dismissal = useStructuredRowsDismissal({
    visible: () => context.visible, body: context.body, editingCells: context.editingCells,
    selectedCells: context.selectedCells, selectedRows: context.selectedRows, pending: context.pendingRows,
    grid: context.grid, contextMenu: context.contextMenu, clearRecord: context.clearRecord,
    clearSelection, closeContextMenu, escape: context.cssEscape
  })

  function updateCell(field: FlowDeskField, row: number, key: string, value: unknown) { mutations.updateCell(field, row, key, value) }
  function addRow(field: FlowDeskField) { mutations.addRow(field) }
  function removeRow(field: FlowDeskField, row: number) { mutations.removeRow(field, row) }
  function startRowDrag(field: FlowDeskField, row: number, event: DragEvent) { mutations.startDrag(field, row, event) }
  function clearRowDragOver(field: FlowDeskField, row: number) { mutations.clearDragOver(field, row) }
  function dropRow(field: FlowDeskField, row: number) { mutations.dropRow(field, row) }
  function clearRowDrag() { mutations.clearDrag() }
  function handleCellPointerDown(field: FlowDeskField, row: number, key: string, event: PointerEvent) { gridSelection.handleCellPointerDown(field, row, key, event) }
  function extendCell(field: FlowDeskField, row: number, key: string, event: PointerEvent) { gridSelection.extendCell(field, row, key, event) }
  function selectColumn(field: FlowDeskField, column: number, event: PointerEvent) { gridSelection.selectColumn(field, column, event) }
  function extendColumn(field: FlowDeskField, column: number, event: PointerEvent) { gridSelection.extendColumn(field, column, event) }
  function handleCopy(field: FlowDeskField, event: ClipboardEvent) { clipboard.handleCopy(field, event) }
  function clearCells(field: FlowDeskField) { clipboard.clearCells(field) }
  function handleCut(field: FlowDeskField, event: ClipboardEvent) { clipboard.handleCut(field, event) }
  function handlePaste(field: FlowDeskField, event: ClipboardEvent) { clipboard.handlePaste(field, event) }
  function handleKeydown(field: FlowDeskField, event: KeyboardEvent) { keyboard.handleKeydown(field, event) }
  function handleTextInput(field: FlowDeskField, text: string) { keyboard.handleTextInput(field, text) }
  function undo(field: FlowDeskField) { if (history.undo(field.key)) { context.pendingCells.value = null; context.clearRecord(context.editingCells) } }
  function redo(field: FlowDeskField) { if (history.redo(field.key)) { context.pendingCells.value = null; context.clearRecord(context.editingCells) } }
  function isCellSelected(field: FlowDeskField, row: number, key: string) { return gridSelection.isCellSelected(field, row, key) }
  function isColumnSelected(field: FlowDeskField, column: number) { return gridSelection.isColumnSelected(field, column) }
  function isHeaderRowSelected(field: FlowDeskField) { return gridSelection.isHeaderRowSelected(field) }
  function selectHeaderRow(field: FlowDeskField, event: PointerEvent) { gridSelection.selectHeaderRow(field, event) }
  function focusGrid(field: FlowDeskField) { gridSelection.focusGrid(field) }
  function handleOutsidePointerDown(event: PointerEvent) { dismissal.handleOutsidePointerDown(event) }
  function handleCancelKeydown(event: KeyboardEvent) { dismissal.handleCancelKeydown(event) }
  function startRowHeightResize(event: PointerEvent, field: FlowDeskField, row: number) {
    context.dimensions.startRowHeightResize(event, field, row, context.selectedRows[field.key]?.indices)
  }
  function startColumnResize(event: PointerEvent, field: FlowDeskField, key: string) { context.dimensions.startColumnResize(event, field, key) }

  return {
    mutations, rowActions, gridSelection, keyboard, dismissal, cellKey, isCellEditing,
    selectCell, startEdit, finishEdit, clearSelection, closeContextMenu, isRowSelected,
    openContextMenu, selectRow, extendRow, insertRow, copyRow, cutRow, insertPending, bounds, updateCell,
    addRow, removeRow, startRowDrag, clearRowDragOver, dropRow, clearRowDrag, handleCellPointerDown,
    extendCell, selectColumn, extendColumn, handleCopy, clearCells, handleCut, handlePaste,
    handleKeydown, handleTextInput, undo, redo, isCellSelected, isColumnSelected, isHeaderRowSelected, selectHeaderRow, focusGrid, handleOutsidePointerDown,
    handleCancelKeydown, startRowHeightResize, startColumnResize
  }
}
