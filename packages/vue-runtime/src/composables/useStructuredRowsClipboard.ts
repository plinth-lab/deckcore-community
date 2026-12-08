import type { ShallowRef } from 'vue'
import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'
import { encodeGridClipboard, parseGridClipboard } from '../services/structuredRowsGrid'

type GridBounds = { top: number; bottom: number; left: number; right: number }
type GridSelection = { kind: 'cells' | 'columns' | 'all' }
export type PendingStructuredRowsCells = {
  fieldKey: string
  mode: 'copy' | 'cut'
  range: GridBounds
  rows: RowRecord[]
}

interface GridState {
  selections: Record<string, GridSelection | undefined>
  select: (key: string, cell: { row: number; column: number }, extend?: boolean, kind?: 'cells' | 'columns' | 'all') => void
}

export interface StructuredRowsClipboardContext {
  values: Record<string, unknown>
  extraColumns: Record<string, number>
  editingCells: Record<string, string>
  selectedRows: Record<string, { indices: number[]; anchor: number }>
  grid: GridState
  bounds: (field: FlowDeskField) => GridBounds | null
  fixed: (field: FlowDeskField) => boolean
  rows: (field: FlowDeskField) => RowRecord[]
  tableRows: (field: FlowDeskField) => RowRecord[]
  tableFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  fieldDisabled: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => boolean
  rowFieldVisible: (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  rowOptions: (rowField: FlowDeskStructuredRowField, row: RowRecord) => FlowDeskOption[]
  blankRow: (field: FlowDeskField) => RowRecord
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  cellValue: (value: unknown, rowField: FlowDeskStructuredRowField) => string
  flattenOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
  loadAllOptions: () => void
  warning: (message: string) => void
  pendingCells: ShallowRef<PendingStructuredRowsCells | null>
  beforeMutation?: (field: FlowDeskField) => void
}

/**
 * Owns only grid clipboard transformations. Schema visibility, field permissions,
 * row normalization and option matching remain explicit host callbacks.
 */
export function useStructuredRowsClipboard(context: StructuredRowsClipboardContext) {
  function handleCopy(field: FlowDeskField, event: ClipboardEvent) {
    if (context.editingCells[field.key] || context.selectedRows[field.key]?.indices.length) return
    const range = context.bounds(field)
    if (!range || !event.clipboardData) return
    const fields = context.tableFields(field).slice(range.left, range.right + 1)
    const includeHeader = range.top === -1
    const dataStart = Math.max(0, range.top)
    const rows = range.bottom >= 0 ? context.tableRows(field).slice(dataStart, range.bottom + 1) : []
    context.pendingCells.value = {
      fieldKey: field.key,
      mode: 'copy',
      range: { ...range },
      rows: rows.map(row => Object.fromEntries(fields.map(item => [item.key, row[item.key]])))
    }
    const matrix: string[][] = []
    if (includeHeader) {
      matrix.push(fields.map(item => (item.key.startsWith('__extra_col_') ? '' : String(item.label ?? item.key ?? ''))))
    }
    rows.forEach(row => {
      matrix.push(fields.map(item => context.cellValue(row[item.key], item)))
    })
    event.clipboardData.setData('text/plain', encodeGridClipboard(matrix))
    event.preventDefault()
    event.stopPropagation()
  }

  function clearCells(field: FlowDeskField) {
    if (field.disabled || field.readonly) return
    const range = context.bounds(field)
    if (!range || range.bottom < 0) return
    const startRow = Math.max(0, range.top)
    const fields = context.tableFields(field).slice(range.left, range.right + 1)
    context.beforeMutation?.(field)
    context.values[field.key] = context.rows(field).map((source, rowIndex) => {
      const row = { ...source }
      if (rowIndex < startRow || rowIndex > range.bottom) return row
      fields.forEach(item => {
        if (!context.fieldDisabled(field, item) && context.rowFieldVisible(field, item, row)) {
          row[item.key] = ''
        }
      })
      return context.cleanRow(field, row)
    })
    context.loadAllOptions()
  }

  function handleCut(field: FlowDeskField, event: ClipboardEvent) {
    if (field.disabled || field.readonly || context.editingCells[field.key] || context.selectedRows[field.key]?.indices.length) return
    const range = context.bounds(field)
    handleCopy(field, event)
    if (event.defaultPrevented && context.pendingCells.value && range && range.bottom >= 0) {
      context.pendingCells.value.mode = 'cut'
    }
  }

  function fillDown(field: FlowDeskField) {
    if (field.disabled || field.readonly || context.editingCells[field.key]) return
    const range = context.bounds(field)
    if (!range || range.top < 0 || range.top === range.bottom) return
    context.beforeMutation?.(field)
    const fields = context.tableFields(field).slice(range.left, range.right + 1)
    const rows = context.rows(field).map(row => ({ ...row }))
    const source = rows[range.top]
    for (let rowIndex = range.top + 1; rowIndex <= range.bottom; rowIndex += 1) {
      while (rows.length <= rowIndex) rows.push(context.blankRow(field))
      fields.forEach(item => {
        if (!context.fieldDisabled(field, item) && context.rowFieldVisible(field, item, rows[rowIndex])) {
          rows[rowIndex][item.key] = source?.[item.key]
        }
      })
      rows[rowIndex] = context.cleanRow(field, rows[rowIndex])
    }
    context.values[field.key] = rows
    context.loadAllOptions()
  }

  /** Paste atomically while preserving string values and schema row alignment. */
  function handlePaste(field: FlowDeskField, event: ClipboardEvent) {
    if (field.disabled || field.readonly || context.editingCells[field.key]) return
    const text = event.clipboardData?.getData('text/plain')
    const range = context.bounds(field)
    if (text === undefined || !range) return
    if (range.top < 0) {
      context.warning('表头行不可直接粘贴覆盖，请先选中数据单元格')
      return
    }
    event.preventDefault()
    event.stopPropagation()
    context.beforeMutation?.(field)
    const grid = parseGridClipboard(text)
    const width = Math.max(...grid.map(row => row.length))
    const height = context.rows(field).length
    if (context.fixed(field) && range.top + grid.length > height) {
      context.warning('固定行表格不能追加行，本次粘贴未应用')
      return
    }
    const schemaFields = context.displayFields(field)
    const columns = Math.max(context.tableFields(field).length, range.left + width)
    const rowCount = Math.max(context.tableRows(field).length, range.top + grid.length)
    if (columns * rowCount > 50000 || columns > 200) {
      context.warning('粘贴范围过大（最多200列、50000格），请分批粘贴')
      return
    }
    context.extraColumns[field.key] = Math.max(0, columns - schemaFields.length)
    const fields = context.tableFields(field)
    const rows = context.rows(field).map(row => ({ ...row }))
    grid.forEach((cells, offset) => {
      const index = range.top + offset
      while (rows.length <= index) rows.push(context.blankRow(field))
      cells.forEach((cell, column) => {
        const item = fields[range.left + column]
        if (!item || context.fieldDisabled(field, item) || !context.rowFieldVisible(field, item, rows[index])) return
        const option = context.flattenOptions(context.rowOptions(item, rows[index]))
          .find(candidate => String(candidate.value) === cell || candidate.label === cell)
        rows[index][item.key] = option?.value ?? cell
      })
      rows[index] = context.cleanRow(field, rows[index])
    })
    context.values[field.key] = rows
    const pending = context.pendingCells.value
    if (pending?.fieldKey === field.key && pending.mode === 'cut') {
      const source = pending.range
      const destination = { top: range.top, bottom: range.top + grid.length - 1, left: range.left, right: range.left + width - 1 }
      const next = context.rows(field).map((row, rowIndex) => {
        if (rowIndex < source.top || rowIndex > source.bottom) return row
        const nextRow = { ...row }
        context.tableFields(field).forEach((item, column) => {
          const inSource = column >= source.left && column <= source.right
          const inDestination = rowIndex >= destination.top && rowIndex <= destination.bottom
            && column >= destination.left && column <= destination.right
          if (inSource && !inDestination && !context.fieldDisabled(field, item)
            && context.rowFieldVisible(field, item, nextRow)) nextRow[item.key] = ''
        })
        return context.cleanRow(field, nextRow)
      })
      context.values[field.key] = next
      context.pendingCells.value = null
    }
    context.grid.select(field.key, { row: range.top, column: range.left })
    context.grid.select(field.key, {
      row: range.top + grid.length - 1,
      column: range.left + width - 1
    }, true)
    context.loadAllOptions()
  }

  return { handleCopy, clearCells, handleCut, handlePaste, fillDown }
}
