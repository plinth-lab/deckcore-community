import { reactive } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsDimensionsContext {
  rows: (field: FlowDeskField) => RowRecord[]
  fixed: (field: FlowDeskField) => boolean
  tableFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
}

/** Owns structuredRows view-only geometry; it never writes row values or schema state. */
export function useStructuredRowsDimensions(context: StructuredRowsDimensionsContext) {
  const rowHeights = reactive<Record<string, Record<number, number>>>({})
  const columnWidths = reactive<Record<string, Record<string, number>>>({})
  const rowResize = reactive({ active: false, fieldKey: '', rowIndex: -1, indices: [] as number[], startY: 0, startHeight: 0, zoom: 1 })
  const columnResize = reactive({ active: false, fieldKey: '', rowFieldKey: '', startX: 0, startWidth: 0, zoom: 1 })

  function pointerZoom(event: PointerEvent) {
    const table = (event.target as HTMLElement | null)?.closest?.('[data-fd-structured-zoom]') as HTMLElement | null
    const zoom = Number(table?.dataset?.fdStructuredZoom)
    return Number.isFinite(zoom) && zoom > 0 ? zoom : 1
  }

  function controlStyle(rowField: FlowDeskStructuredRowField) {
    const height = typeof rowField.height === 'number' && rowField.height >= 24
      ? Math.min(rowField.height, 240)
      : null
    return height ? { '--fd-structured-row-control-height': `${height}px` } : {}
  }

  function autoHeight(rowField: FlowDeskStructuredRowField) {
    return rowField.autoHeight === true || rowField.height === 'auto'
  }

  function columnWidth(rowField: FlowDeskStructuredRowField) {
    if (typeof rowField.width === 'number' && rowField.width > 0) {
      return Math.max(40, Math.min(rowField.width, 360))
    }
    if (rowField.multiple || rowField.type === 'optionValuePicker') return 220
    if (rowField.multiline || rowField.complex) return 240
    return 160
  }

  function tableColumnWidth(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
    const customWidth = columnWidths[field.key]?.[rowField.key]
    return typeof customWidth === 'number' ? customWidth : columnWidth(rowField)
  }

  function cardFieldStyle(rowField: FlowDeskStructuredRowField) {
    const width = columnWidth(rowField)
    return { minWidth: `${Math.min(width, 220)}px`, ...controlStyle(rowField) }
  }

  function tableHeightStyle(field: FlowDeskField, rowIndex: number) {
    const height = rowHeights[field.key]?.[rowIndex]
    return height ? { height: `${height}px`, '--fd-structured-row-height': `${height}px` } : {}
  }

  function startRowHeightResize(event: PointerEvent, field: FlowDeskField, rowIndex: number, selectedIndices: number[] = []) {
    if (rowIndex >= context.rows(field).length) return
    const row = (event.target as HTMLElement).closest('tr')
    if (!row) return
    const zoom = pointerZoom(event)
    Object.assign(rowResize, {
      active: true,
      fieldKey: field.key,
      rowIndex,
      indices: selectedIndices.includes(rowIndex)
        ? [...new Set(selectedIndices.filter(index => index >= 0 && index < context.rows(field).length))]
        : [rowIndex],
      startY: event.clientY,
      startHeight: row.getBoundingClientRect().height / zoom,
      zoom
    })
    document.addEventListener('pointermove', moveRowHeightResize)
    document.addEventListener('pointerup', stopRowHeightResize)
    document.addEventListener('pointercancel', stopRowHeightResize)
  }

  function moveRowHeightResize(event: PointerEvent) {
    if (!rowResize.active) return
    const height = Math.max(24, Math.min(600, rowResize.startHeight + (event.clientY - rowResize.startY) / rowResize.zoom))
    const heights = { ...rowHeights[rowResize.fieldKey] }
    rowResize.indices.forEach(index => { heights[index] = height })
    rowHeights[rowResize.fieldKey] = heights
  }

  function stopRowHeightResize() {
    rowResize.active = false
    document.removeEventListener('pointermove', moveRowHeightResize)
    document.removeEventListener('pointerup', stopRowHeightResize)
    document.removeEventListener('pointercancel', stopRowHeightResize)
  }

  function startColumnResize(event: PointerEvent, field: FlowDeskField, rowFieldKey: string) {
    const rowField = context.tableFields(field).find(item => item.key === rowFieldKey)
    if (!rowField) return
    Object.assign(columnResize, {
      active: true,
      fieldKey: field.key,
      rowFieldKey,
      startX: event.clientX,
      startWidth: tableColumnWidth(field, rowField),
      zoom: pointerZoom(event)
    })
    document.addEventListener('pointermove', moveColumnResize)
    document.addEventListener('pointerup', stopColumnResize)
    document.addEventListener('pointercancel', stopColumnResize)
  }

  function moveColumnResize(event: PointerEvent) {
    if (!columnResize.active) return
    const width = Math.max(40, Math.min(600, columnResize.startWidth + (event.clientX - columnResize.startX) / columnResize.zoom))
    columnWidths[columnResize.fieldKey] ||= {}
    columnWidths[columnResize.fieldKey][columnResize.rowFieldKey] = width
  }

  function stopColumnResize() {
    columnResize.active = false
    document.removeEventListener('pointermove', moveColumnResize)
    document.removeEventListener('pointerup', stopColumnResize)
    document.removeEventListener('pointercancel', stopColumnResize)
  }

  function stopAll() {
    stopColumnResize()
    stopRowHeightResize()
  }

  return {
    rowHeights,
    columnWidths,
    rowResize,
    columnResize,
    controlStyle,
    autoHeight,
    cardFieldStyle,
    tableColumnWidth,
    tableHeightStyle,
    startColumnResize,
    startRowHeightResize,
    stopAll
  }
}
