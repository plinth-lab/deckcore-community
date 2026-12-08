import { reactive } from 'vue'

type Cell = { row: number; column: number }
type GridSelection = { anchor: Cell; end: Cell; kind: 'cells' | 'columns' | 'all' }

/** Own per-field grid coordinates only; the dialog retains schema, data and edit lifetimes. */
export function useStructuredGridSelection() {
  const selections = reactive<Record<string, GridSelection>>({})
  function select(key: string, cell: Cell, extend = false, kind: GridSelection['kind'] = 'cells') {
    const previous = selections[key]
    selections[key] = { anchor: extend && previous ? previous.anchor : cell, end: cell, kind }
  }
  function bounds(key: string, rowCount: number, columnCount: number) {
    const value = selections[key]
    if (!value || !columnCount) return null
    if (value.kind !== 'cells' && !rowCount) return null
    const top = value.kind === 'cells'
      ? Math.max(-1, Math.min(value.anchor.row, value.end.row))
      : 0
    const bottom = value.kind === 'cells'
      ? Math.min(rowCount - 1, Math.max(value.anchor.row, value.end.row))
      : rowCount - 1
    if (top > bottom) return null
    return {
      top,
      bottom,
      left: value.kind === 'all' ? 0 : Math.min(value.anchor.column, value.end.column),
      right: value.kind === 'all' ? columnCount - 1 : Math.min(columnCount - 1, Math.max(value.anchor.column, value.end.column))
    }
  }
  function clear() { Object.keys(selections).forEach(key => delete selections[key]) }
  return { selections, select, bounds, clear }
}
