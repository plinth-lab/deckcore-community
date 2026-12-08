import type { FlowDeskColumn } from '../schema/types'
import { reportDisplayValue } from './reportCellDisplay'
import {
  loadExcelRuntime,
  type ExcelRuntime,
  type ExcelRuntimeWorkbook
} from './excelRuntimeLoader'

type ReportRow = Record<string, unknown>

/** Zero-based workbook cell coordinate. */
export interface ExcelCellAddress {
  r: number
  c: number
}

/** Inclusive merged-cell range. */
export interface ExcelCellRange {
  s: ExcelCellAddress
  e: ExcelCellAddress
}

/** Two-row report header, data matrix and merge metadata ready for XLSX generation. */
export interface ReportExcelSheet {
  rows: unknown[][]
  merges: ExcelCellRange[]
  centeredHeaderColumns: number[]
}

interface ExpandedColumn {
  source: FlowDeskColumn
  metricKey?: string
  metricLabel?: string
}

/** Expand multiline cells into columns and build centered merged group headers. */
export function buildReportExcelSheet(
  rows: readonly ReportRow[],
  columns: readonly FlowDeskColumn[]
): ReportExcelSheet {
  const exportColumns = columns.filter((column) => column.type !== 'actions')
  const childColumns = exportColumns.map((column) => metricLineEntries(rows, column))
  const expanded = expandColumns(exportColumns, childColumns)
  const topHeader: unknown[] = []
  const childHeader: unknown[] = []
  const merges: ExcelCellRange[] = []
  const centeredHeaderColumns: number[] = []
  const hasMultiline = childColumns.some((children) => children.length > 0)
  let cursor = 0

  exportColumns.forEach((column, columnIndex) => {
    const children = childColumns[columnIndex]
    if (!children.length) {
      topHeader.push('')
      childHeader.push(column.title)
      cursor += 1
      return
    }

    topHeader.push(column.title, ...children.slice(1).map(() => ''))
    childHeader.push(...children.map(([, label]) => label))
    merges.push({
      s: { r: 0, c: cursor },
      e: { r: 0, c: cursor + children.length - 1 }
    })
    centeredHeaderColumns.push(cursor)
    cursor += children.length
  })

  return {
    rows: [
      ...(hasMultiline ? [topHeader, childHeader] : [childHeader]),
      ...rows.map((row) => expanded.map((column) => excelCellValue(row, column)))
    ],
    merges,
    centeredHeaderColumns
  }
}

/** Convert the normalized sheet into an Excel runtime workbook. */
export function createReportExcelWorkbook(
  runtime: ExcelRuntime,
  rows: readonly ReportRow[],
  columns: readonly FlowDeskColumn[]
): ExcelRuntimeWorkbook {
  const table = buildReportExcelSheet(rows, columns)
  const sheet = runtime.utils.aoa_to_sheet(table.rows)
  sheet['!merges'] = table.merges
  sheet['!cols'] = reportColumnWidths(table.rows)
  table.centeredHeaderColumns.forEach((columnIndex) => {
    const address = excelColumnAddress(columnIndex, 1)
    const cell = sheet[address]
    if (cell && typeof cell === 'object') {
      ;(cell as Record<string, unknown>).s = {
        alignment: {
          horizontal: 'center',
          vertical: 'center'
        }
      }
    }
  })
  const workbook = runtime.utils.book_new()
  runtime.utils.book_append_sheet(workbook, sheet, '报表')
  return workbook
}

function reportColumnWidths(rows: readonly unknown[][]) {
  const columnCount = rows.reduce((maximum, row) => Math.max(maximum, row.length), 0)
  return Array.from({ length: columnCount }, (_, columnIndex) => {
    const contentWidth = rows.reduce((maximum, row) => {
      return Math.max(maximum, excelDisplayWidth(row[columnIndex]))
    }, 0)
    return { wch: Math.min(40, Math.max(10, contentWidth + 2)) }
  })
}

function excelDisplayWidth(value: unknown) {
  const lines = String(value ?? '').split(/\r?\n/)
  return lines.reduce((maximum, line) => {
    const width = Array.from(line).reduce((total, character) => {
      return total + (/^[\x00-\xff]$/.test(character) ? 1 : 2)
    }, 0)
    return Math.max(maximum, width)
  }, 0)
}

function excelColumnAddress(columnIndex: number, rowNumber: number) {
  let index = columnIndex
  let letters = ''
  do {
    letters = String.fromCharCode(65 + index % 26) + letters
    index = Math.floor(index / 26) - 1
  } while (index >= 0)
  return `${letters}${rowNumber}`
}

/** Lazy-load the Excel runtime and download the current in-browser report rows. */
export async function downloadReportExcel(
  rows: readonly ReportRow[],
  columns: readonly FlowDeskColumn[],
  fileName: string
): Promise<void> {
  const runtime = await loadExcelRuntime()
  const workbook = createReportExcelWorkbook(runtime, rows, columns)
  const content = runtime.write(workbook, {
    bookType: 'xlsx',
    type: 'array',
    compression: true
  })
  const blob = new Blob([content], {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
  })
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = ensureXlsxExtension(fileName)
  anchor.style.display = 'none'
  document.body.appendChild(anchor)
  anchor.click()
  window.setTimeout(() => {
    URL.revokeObjectURL(url)
    anchor.remove()
  }, 1000)
}

function ensureXlsxExtension(fileName: string) {
  const normalized = fileName.trim() || 'flowdesk-report'
  return /\.xlsx$/i.test(normalized) ? normalized : `${normalized}.xlsx`
}

function expandColumns(
  columns: readonly FlowDeskColumn[],
  childColumns: ReadonlyArray<Array<[string, string]>>
): ExpandedColumn[] {
  return columns.flatMap((column, columnIndex) => {
    const lines = childColumns[columnIndex]
    if (!lines.length) {
      return [{ source: column }]
    }
    return lines.map(([metricKey, metricLabel]) => ({ source: column, metricKey, metricLabel }))
  })
}

function metricLineEntries(
  rows: readonly ReportRow[],
  column: FlowDeskColumn
): Array<[string, string]> {
  if (column.type !== 'multiline') {
    return []
  }
  if (column.metricLines && Object.keys(column.metricLines).length > 0) {
    return Object.entries(column.metricLines)
  }

  const keys: string[] = []
  const seen = new Set<string>()
  rows.forEach((row) => {
    const value = row[column.key]
    if (!value || typeof value !== 'object' || Array.isArray(value)) {
      return
    }
    Object.keys(value as Record<string, unknown>).forEach((key) => {
      if (!seen.has(key)) {
        seen.add(key)
        keys.push(key)
      }
    })
  })
  return keys.map((key) => [key, key])
}

function excelCellValue(row: ReportRow, column: ExpandedColumn): unknown {
  const value = row[column.source.key]
  if (!column.metricKey) {
    if (column.source.key === 'role_id'
      && typeof value === 'string'
      && /^\d{16,}$/.test(value)) {
      return `,${value}`
    }
    if (column.source.type === 'detail') {
      return detailExcelValue(value)
    }
    return scalarCellValue(reportDisplayValue(value), column.source.type)
  }
  if (!value || typeof value !== 'object') {
    return ''
  }
  if (Array.isArray(value)) {
    return scalarCellValue(metricArrayValue(value, column.metricKey, column.source), column.source.type)
  }
  return scalarCellValue((value as Record<string, unknown>)[column.metricKey], column.source.type)
}

/** Resolve a metric key from either the legacy key map or compact positional array. */
function metricArrayValue(values: readonly unknown[], metricKey: string, column: FlowDeskColumn) {
  if (/^\d+$/.test(metricKey)) {
    return values[Number(metricKey)]
  }
  const index = Object.keys(column.metricLines || {}).indexOf(metricKey)
  return index >= 0 ? values[index] : undefined
}

/** Preserve detail dialogs in the UI while exporting their primary media value like the legacy report. */
function detailExcelValue(value: unknown): unknown {
  let detail = value
  if (typeof value === 'string') {
    try {
      detail = JSON.parse(value)
    } catch (error) {
      return scalarCellValue(value, 'detail')
    }
  }
  if (!detail || typeof detail !== 'object' || Array.isArray(detail)) {
    return scalarCellValue(value, 'detail')
  }
  const record = detail as Record<string, unknown>
  for (const key of ['video', 'image']) {
    if (record[key] !== undefined && record[key] !== null && String(record[key]) !== '') {
      return scalarCellValue(record[key], 'detail')
    }
  }
  return scalarCellValue(value, 'detail')
}

function scalarCellValue(value: unknown, columnType = ''): unknown {
  if (value === undefined || value === null) {
    return ''
  }
  if (typeof value === 'string') {
    return numericExcelValue(value) ?? safeExcelText(value)
  }
  if (typeof value === 'number' || typeof value === 'boolean') {
    return value
  }
  if (typeof value === 'bigint') {
    return String(value)
  }
  if (Array.isArray(value)) {
    return value.map((item) => scalarCellValue(item, columnType)).join(', ')
  }
  if (columnType === 'link' && isStructuredLink(value)) {
    return safeExcelText(value.url)
  }
  if (columnType === 'image' && isStructuredImage(value)) {
    return safeExcelText(value.src)
  }
  try {
    return JSON.stringify(value)
  } catch (error) {
    return String(value)
  }
}

function isStructuredLink(value: unknown): value is { url: string; text: unknown } {
  return typeof value === 'object'
    && value !== null
    && !Array.isArray(value)
    && typeof (value as Record<string, unknown>).url === 'string'
}

function isStructuredImage(value: unknown): value is { src: string; alt?: string } {
  return typeof value === 'object'
    && value !== null
    && !Array.isArray(value)
    && typeof (value as Record<string, unknown>).src === 'string'
}

/**
 * SQL drivers return counts and decimal metrics as strings. Export safe decimal
 * values as numbers so Excel can calculate them, while preserving identifiers
 * with leading zeros and values beyond Excel's 15 significant-digit precision.
 * Percentages and formula-like strings remain text and keep the existing guard.
 */
function numericExcelValue(value: string): number | undefined {
  if (!/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(value)) {
    return undefined
  }
  const digits = value.replace(/[-.]/g, '').replace(/^0+/, '')
  if (digits.length > 15) {
    return undefined
  }
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : undefined
}

/** Keep numeric negatives intact while preventing user text from becoming an Excel formula. */
function safeExcelText(value: string) {
  const formulaProbe = value.replace(/^[\x00-\x20\x7F]+/, '')
  const unsafePrefix = /^[=+@]/.test(formulaProbe)
    || (formulaProbe.startsWith('-') && !/^-\d+(?:\.\d+)?%?$/.test(formulaProbe))
  return unsafePrefix ? `'${value}` : value
}
