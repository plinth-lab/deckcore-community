/** Spreadsheet filtering, display metadata, selection aggregation and clipboard helpers. */
import { sortExcelIndices, type ExcelSortRule, createExcelSortKeyCache } from './excelPreviewSort'

export type ColType = 'number' | 'date' | 'text'
export type FilterOp = 'contains' | 'not_contains' | 'equals' | 'empty' | 'not_empty'

export interface ColumnFilter {
  op: FilterOp
  keyword: string
  min: string
  max: string
  /** null means all values allowed (no value whitelist active) */
  selectedValues: Set<string> | null
}

export interface DistinctEntry {
  value: string
  label: string
  count: number
}

export interface CellRange {
  r1: number
  c1: number
  r2: number
  c2: number
}

export interface NormalizedCellRange {
  rMin: number
  rMax: number
  cMin: number
  cMax: number
}

const DATE_RE = /^\d{4}[-/]\d{1,2}[-/]\d{1,2}(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/

export function isNumericText(s: string): boolean {
  if (s === '') return false
  if (s.length > 18 && !s.includes('.')) return false // long IDs like order_sn stay text
  const n = Number(s)
  return Number.isFinite(n)
}

export function inferExcelColumnMeta(
  columns: readonly string[],
  rows: readonly (readonly unknown[])[]
): { types: ColType[]; widths: number[] } {
  const sampleLimit = Math.min(rows.length, 200)
  const types: ColType[] = new Array(columns.length)
  const widths: number[] = new Array(columns.length)

  for (let c = 0; c < columns.length; c++) {
    let nonEmpty = 0
    let numHits = 0
    let dateHits = 0
    let maxChars = Math.min(36, String(columns[c] || '').length + 4)

    for (let r = 0; r < sampleLimit; r++) {
      const raw = rows[r]?.[c]
      if (raw === null || raw === undefined || raw === '') continue
      const s = String(raw).trim()
      if (s === '') continue
      nonEmpty++
      if (r < 80) {
        const len = Math.min(40, s.length)
        if (len > maxChars) maxChars = len
      }
      if (typeof raw === 'number' || isNumericText(s)) {
        numHits++
      } else if (DATE_RE.test(s)) {
        dateHits++
      }
    }

    if (nonEmpty > 0 && numHits / nonEmpty >= 0.85) {
      types[c] = 'number'
    } else if (nonEmpty > 0 && dateHits / nonEmpty >= 0.85) {
      types[c] = 'date'
    } else {
      types[c] = 'text'
    }
    widths[c] = Math.max(96, Math.min(280, Math.round(maxChars * 8.2 + 44)))
  }

  return { types, widths }
}

/** Filter rows and sort source indices, retaining legacy single-column options. */
export function computeVisibleExcelIndices(params: {
  rows: readonly (readonly unknown[])[]
  colCount: number
  colTypes: readonly ColType[]
  colFilters: Record<number, ColumnFilter>
  searchQuery: string
  sortColIdx?: number
  sortDir?: 'asc' | 'desc' | 'none'
  sortRules?: readonly ExcelSortRule[]
  getSortKeys?: ReturnType<typeof createExcelSortKeyCache>
}): number[] {
  const { rows: data, colCount, colTypes, colFilters, searchQuery: q, sortColIdx, sortDir } = params
  const total = data.length
  const activeFilters = Object.entries(colFilters).map(([k, f]) => ({
    colIdx: Number(k),
    type: colTypes[Number(k)] || 'text',
    filter: f,
    kwLower: f.keyword.trim().toLowerCase(),
    minNum: f.min.trim() !== '' ? Number(f.min.trim()) : NaN,
    maxNum: f.max.trim() !== '' ? Number(f.max.trim()) : NaN,
    minStr: f.min.trim(),
    maxStr: f.max.trim()
  }))

  const out: number[] = []
  for (let r = 0; r < total; r++) {
    const row = data[r]
    let ok = true

    for (let i = 0; i < activeFilters.length; i++) {
      const af = activeFilters[i]
      const raw = row[af.colIdx]
      const s = raw === null || raw === undefined ? '' : String(raw)
      const trimmed = s.trim()
      const f = af.filter

      if (f.selectedValues !== null && !f.selectedValues.has(s)) {
        ok = false
        break
      }
      if (f.op === 'empty') {
        if (trimmed !== '') { ok = false; break }
      } else if (f.op === 'not_empty') {
        if (trimmed === '') { ok = false; break }
      } else if (af.kwLower !== '') {
        const lower = s.toLowerCase()
        if (f.op === 'contains' && !lower.includes(af.kwLower)) { ok = false; break }
        if (f.op === 'not_contains' && lower.includes(af.kwLower)) { ok = false; break }
        if (f.op === 'equals' && lower !== af.kwLower) { ok = false; break }
      }

      if (af.type === 'number') {
        if (!Number.isNaN(af.minNum) || !Number.isNaN(af.maxNum)) {
          const nv = trimmed === '' ? NaN : Number(trimmed)
          if (Number.isNaN(nv)) { ok = false; break }
          if (!Number.isNaN(af.minNum) && nv < af.minNum) { ok = false; break }
          if (!Number.isNaN(af.maxNum) && nv > af.maxNum) { ok = false; break }
        }
      } else if (af.type === 'date') {
        if (af.minStr !== '' && (trimmed === '' || trimmed < af.minStr)) { ok = false; break }
        if (af.maxStr !== '' && (trimmed === '' || trimmed > af.maxStr + '\uffff')) { ok = false; break }
      }
    }
    if (!ok) continue

    if (q !== '') {
      let matched = false
      for (let c = 0; c < colCount; c++) {
        const v = row[c]
        if (v !== null && v !== undefined && String(v).toLowerCase().includes(q)) {
          matched = true
          break
        }
      }
      if (!matched) continue
    }
    out.push(r)
  }

  const rules = params.sortRules ?? (
    sortColIdx !== undefined && sortColIdx >= 0 && sortDir && sortDir !== 'none'
      ? [{ col: sortColIdx, dir: sortDir }]
      : []
  )
  sortExcelIndices(out, data, rules, params.getSortKeys)

  return out
}

export function computeExcelSelectionStats(
  range: NormalizedCellRange | null,
  visibleIndices: readonly number[],
  rows: readonly (readonly unknown[])[],
  colTypes: readonly ColType[]
) {
  if (!range) return null
  const rowSpan = range.rMax - range.rMin + 1
  const colSpan = range.cMax - range.cMin + 1
  const cellCount = rowSpan * colSpan
  if (cellCount <= 0) return null

  let nonEmpty = 0
  let numCount = 0
  let sum = 0
  let min = Infinity
  let max = -Infinity

  // Cap live aggregation scan at 200k cells so even Ctrl+A on 100k*20 stays instant
  const maxScanCells = 200000
  let scanned = 0
  outer: for (let vi = range.rMin; vi <= range.rMax; vi++) {
    const row = rows[visibleIndices[vi]]
    if (!row) continue
    for (let c = range.cMin; c <= range.cMax; c++) {
      if (++scanned > maxScanCells) break outer
      const raw = row[c]
      if (raw === null || raw === undefined) continue
      const s = String(raw).trim()
      if (s === '') continue
      nonEmpty++
      if (colTypes[c] === 'number' || typeof raw === 'number' || isNumericText(s)) {
        const n = Number(s)
        if (Number.isFinite(n)) {
          numCount++
          sum += n
          if (n < min) min = n
          if (n > max) max = n
        }
      }
    }
  }

  return {
    cellCount,
    nonEmpty,
    numCount,
    sum,
    avg: numCount > 0 ? sum / numCount : 0,
    min: numCount > 0 ? min : 0,
    max: numCount > 0 ? max : 0
  }
}

export function excelColLetter(index: number): string {
  let n = index + 1
  let label = ''
  while (n > 0) {
    const rem = (n - 1) % 26
    label = String.fromCharCode(65 + rem) + label
    n = Math.floor((n - 1) / 26)
  }
  return label
}

export function formatCellText(val: unknown): string {
  if (val === null || val === undefined) return ''
  return String(val)
}

export function formatAggNum(n: number): string {
  if (!Number.isFinite(n)) return '0'
  return Number(n.toFixed(4)).toLocaleString()
}

export function tsvEscape(val: unknown): string {
  const s = val === null || val === undefined ? '' : String(val)
  if (s.includes('\t') || s.includes('\n') || s.includes('\r') || s.includes('"')) {
    return `"${s.replace(/"/g, '""')}"`
  }
  return s
}

export function buildExcelTsvFromRange(
  range: NormalizedCellRange,
  visibleIndices: readonly number[],
  rows: readonly (readonly unknown[])[]
): { text: string; count: number } | { tooLarge: true } {
  const rowSpan = range.rMax - range.rMin + 1
  const colSpan = range.cMax - range.cMin + 1
  if (rowSpan * colSpan > 200000) {
    return { tooLarge: true }
  }
  const lines: string[] = []
  for (let vi = range.rMin; vi <= range.rMax; vi++) {
    const row = rows[visibleIndices[vi]]
    const cells: string[] = []
    for (let c = range.cMin; c <= range.cMax; c++) {
      cells.push(tsvEscape(row ? row[c] : ''))
    }
    lines.push(cells.join('\t'))
  }
  return { text: lines.join('\n'), count: rowSpan * colSpan }
}
