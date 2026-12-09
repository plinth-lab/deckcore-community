import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import {
  delimitedTextToRows,
  rowsToCsvText,
  rowsToStorageRecord,
  storageRecordToRows
} from '../services/structuredRows'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsStorageContext {
  values: Record<string, unknown>
  fields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  allFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  hasConfigFields: (field: FlowDeskField) => boolean
  configValues: (field: FlowDeskField) => Record<string, unknown>
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  isEmpty: (value: unknown) => boolean
  csvTexts: Record<string, string>
  csvBaseRows: Record<string, RowRecord[]>
}

/** Owns structuredRows storage conversion and CSV draft state, not form values or validation. */
export function useStructuredRowsStorage(context: StructuredRowsStorageContext) {
  function emptyRow(field: FlowDeskField) {
    return context.fields(field).reduce<RowRecord>((row, rowField) => {
      row[rowField.key] = rowField.defaultValue ?? ''
      return row
    }, {})
  }

  function blankRow(field: FlowDeskField) {
    return context.fields(field).reduce<RowRecord>((row, rowField) => {
      row[rowField.key] = ''
      return row
    }, {})
  }

  function isStorageRecord(value: unknown): value is Record<string, RowRecord> {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
  }

  function normalizeRows(rows: RowRecord[], fields: FlowDeskStructuredRowField[]) {
    return rows.map((row) => delimitedTextToRows(rowsToCsvText([row], fields), fields)[0] || {})
  }

  function rows(field: FlowDeskField) {
    const value = context.values[field.key]
    const fields = context.allFields(field)
    if (typeof value === 'string') return delimitedTextToRows(value, fields)
    if (Array.isArray(value)) return value as RowRecord[]
    if (isStorageRecord(value)) return storageRecordToRows(value, fields)
    return []
  }

  const DEFAULT_EMPTY_TABLE_ROWS = 3

  function resolveEmptyTableRows(field: FlowDeskField): number {
    const configured = field.structuredRows?.emptyRows ?? field.structuredRows?.minRows
    if (typeof configured === 'number' && Number.isFinite(configured)) {
      return Math.max(0, Math.floor(configured))
    }
    return DEFAULT_EMPTY_TABLE_ROWS
  }

  function tableRows(field: FlowDeskField, fixed: boolean) {
    const src = rows(field)
    const minRows = resolveEmptyTableRows(field)
    if (fixed || src.length >= minRows) return src
    const nextRows = src.slice()
    for (let index = nextRows.length; index < minRows; index += 1) nextRows.push(blankRow(field))
    return nextRows
  }

  function text(field: FlowDeskField) {
    ensureCsvState(field)
    return context.csvTexts[field.key] || ''
  }

  function ensureCsvState(field: FlowDeskField) {
    if (Object.prototype.hasOwnProperty.call(context.csvTexts, field.key)) return
    const sourceRows = rows(field).map((row) => ({ ...row }))
    context.csvBaseRows[field.key] = sourceRows
    context.csvTexts[field.key] = rowsToCsvText(sourceRows, context.displayFields(field))
  }

  function resetCsvState(field: FlowDeskField) {
    delete context.csvTexts[field.key]
    delete context.csvBaseRows[field.key]
    ensureCsvState(field)
  }

  function hasValue(field: FlowDeskField, row: RowRecord) {
    return context.allFields(field).some((rowField) => !context.isEmpty(row[rowField.key]))
  }

  function injectConfig(field: FlowDeskField, row: RowRecord) {
    if (!context.hasConfigFields(field)) return row
    return { ...row, ...context.configValues(field) }
  }

  function forAdapter(field: FlowDeskField) {
    const fields = context.allFields(field)
    const value = context.values[field.key]
    const sourceRows = typeof value === 'string'
      ? delimitedTextToRows(value, fields)
      : Array.isArray(value)
        ? normalizeRows((value as RowRecord[]).filter((row) => hasValue(field, row)), fields)
        : isStorageRecord(value)
          ? storageRecordToRows(value, fields)
          : []
    return sourceRows
      .map((row) => injectConfig(field, context.cleanRow(field, row)))
      .filter((row) => hasValue(field, row))
  }

  function inputName(fieldKey: string, rowIndex: number, rowFieldKey: string) {
    return `form[${fieldKey}][${rowIndex}][${rowFieldKey}]`
  }

  return {
    emptyRow,
    blankRow,
    resolveEmptyTableRows,
    rows,
    tableRows,
    text,
    ensureCsvState,
    resetCsvState,
    hasValue,
    injectConfig,
    forAdapter,
    inputName,
    normalizeRows,
    isStorageRecord
  }
}
