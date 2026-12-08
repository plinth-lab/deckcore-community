import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'
import { useStructuredRowsEditor } from './useStructuredRowsEditor'

/** Exposes structuredRows editor callbacks as a single host-owned binding surface. */
export function useFormDialogStructuredRowsEditorBindings(context: Record<string, any>) {
  const editor = useStructuredRowsEditor(context.editorContext)
  const mutations = editor.mutations
  return {
    editor,
    mutations,
    rowActions: editor.rowActions,
    dismissal: editor.dismissal,
    gridSelection: editor.gridSelection,
    keyboard: editor.keyboard,
    clipboard: {
      handleCopy: editor.handleCopy,
      clearCells: editor.clearCells,
      handleCut: editor.handleCut,
      handlePaste: editor.handlePaste
    },
    isRowSelected: (field: FlowDeskField, row: number) => editor.isRowSelected(field, row),
    cellKey: (row: number, key: string) => editor.cellKey(row, key),
    isCellEditing: (field: FlowDeskField, row: number, key: string) => editor.isCellEditing(field, row, key),
    startEdit: (field: FlowDeskField, row: number, key: string) => editor.startEdit(field, row, key),
    finishEdit: (field: FlowDeskField) => editor.finishEdit(field),
    handleOutsidePointerDown: (event: PointerEvent) => editor.handleOutsidePointerDown(event),
    clearSelection: () => editor.clearSelection(),
    handleCancelKeydown: (event: KeyboardEvent) => editor.handleCancelKeydown(event),
    openContextMenu: (event: MouseEvent, field: FlowDeskField, row: number) => editor.openContextMenu(event, field, row),
    closeContextMenu: () => editor.closeContextMenu(),
    selectRow: (field: FlowDeskField, row: number, event?: PointerEvent) => editor.selectRow(field, row, event),
    extendRow: (field: FlowDeskField, row: number) => editor.extendRow(field, row),
    insertRow: (field: FlowDeskField, row: number) => editor.insertRow(field, row),
    copyRow: (field: FlowDeskField, row: number) => editor.copyRow(field, row),
    cutRow: (field: FlowDeskField, row: number) => editor.cutRow(field, row),
    insertPending: (field: FlowDeskField, row: number) => editor.insertPending(field, row),
    bounds: (field: FlowDeskField) => editor.bounds(field),
    isCellSelected: (field: FlowDeskField, row: number, key: string) => editor.isCellSelected(field, row, key),
    isColumnSelected: (field: FlowDeskField, column: number) => editor.isColumnSelected(field, column),
    isHeaderRowSelected: (field: FlowDeskField) => editor.isHeaderRowSelected(field),
    selectHeaderRow: (field: FlowDeskField, event: PointerEvent) => editor.selectHeaderRow(field, event),
    focusGrid: (field: FlowDeskField) => editor.focusGrid(field),
    handleCellPointerDown: (field: FlowDeskField, row: number, key: string, event: PointerEvent) => editor.handleCellPointerDown(field, row, key, event),
    extendCell: (field: FlowDeskField, row: number, key: string, event: PointerEvent) => editor.extendCell(field, row, key, event),
    selectColumn: (field: FlowDeskField, column: number, event: PointerEvent) => editor.selectColumn(field, column, event),
    extendColumn: (field: FlowDeskField, column: number, event: PointerEvent) => editor.extendColumn(field, column, event),
    handleCopy: (field: FlowDeskField, event: ClipboardEvent) => editor.handleCopy(field, event),
    clearCells: (field: FlowDeskField) => editor.clearCells(field),
    handleCut: (field: FlowDeskField, event: ClipboardEvent) => editor.handleCut(field, event),
    handlePaste: (field: FlowDeskField, event: ClipboardEvent) => editor.handlePaste(field, event),
    handleKeydown: (field: FlowDeskField, event: KeyboardEvent) => editor.handleKeydown(field, event),
    handleTextInput: (field: FlowDeskField, text: string) => editor.handleTextInput(field, text),
    undo: (field: FlowDeskField) => editor.undo(field),
    redo: (field: FlowDeskField) => editor.redo(field),
    updateSelectCell: (field: FlowDeskField, row: number, rowField: FlowDeskStructuredRowField, sourceRow: RowRecord, value: unknown, normalize: (value: unknown, rowField: FlowDeskStructuredRowField, row: RowRecord) => unknown) => {
      mutations.updateCell(field, row, rowField.key, normalize(value, rowField, sourceRow))
    },
    addRow: (field: FlowDeskField) => editor.addRow(field),
    removeRow: (field: FlowDeskField, row: number) => editor.removeRow(field, row),
    dragKey: (field: FlowDeskField, row: number) => mutations.dragKey(field, row),
    startDrag: (field: FlowDeskField, row: number, event: DragEvent) => editor.startRowDrag(field, row, event),
    clearDragOver: (field: FlowDeskField, row: number) => editor.clearRowDragOver(field, row),
    dropRow: (field: FlowDeskField, row: number) => editor.dropRow(field, row),
    clearDrag: () => editor.clearRowDrag(),
    startRowHeightResize: (event: PointerEvent, field: FlowDeskField, row: number) => editor.startRowHeightResize(event, field, row),
    startColumnResize: (event: PointerEvent, field: FlowDeskField, key: string) => editor.startColumnResize(event, field, key),
    updateCell: (field: FlowDeskField, row: number, key: string, value: unknown) => editor.updateCell(field, row, key, value)
  }
}
