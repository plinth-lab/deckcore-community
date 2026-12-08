/** Pure commercial grid helpers: formatting, inline charts, spreadsheet paste and grouping. */
import { buildSparklineSvgPath } from '../ui/lib/sparkline'

export { buildSparklineSvgPath }
export type ConditionalFormatTone = 'success' | 'warning' | 'danger' | 'info' | 'primary'

/** A first-match formatting rule; field optionally selects a sibling cell in the row. */
export interface ConditionalFormatRule {
  operator: 'gt' | 'gte' | 'lt' | 'lte' | 'eq' | 'neq' | 'contains' | 'in'
  value: unknown
  tone: ConditionalFormatTone
  field?: string
}

/** Target spreadsheet column and its import validation contract. */
export interface SmartPasteColumn {
  key: string
  label?: string
  required?: boolean
  type?: 'string' | 'number'
}

/** Validation coordinates use zero-based data row indices, excluding an optional header. */
export interface SmartPasteError {
  rowIndex: number
  columnKey: string
  message: string
}

/** Parsed rows retain invalid numeric text so callers can show and repair rejected cells. */
export interface SmartPasteResult {
  rows: Record<string, unknown>[]
  errors: SmartPasteError[]
  hasHeader: boolean
}

/** A Kanban lane holds original row references in their original order. */
export interface KanbanGroup {
  key: string
  label: string
  rows: Record<string, unknown>[]
}

function finiteNumber(value: unknown): number | null {
  if (typeof value !== 'number' && typeof value !== 'string') return null
  if (typeof value === 'string' && !value.trim()) return null
  const number = Number(value)
  return Number.isFinite(number) ? number : null
}

/** Return the first matching tone, or null. Equality is strict; ordering accepts numeric text. */
export function evaluateConditionalFormat(
  value: unknown,
  row: Record<string, unknown>,
  rules: readonly ConditionalFormatRule[]
): ConditionalFormatTone | null {
  for (const rule of rules) {
    const actual = rule.field === undefined ? value : row[rule.field]
    let matches = false
    switch (rule.operator) {
      case 'eq':
        matches = Object.is(actual, rule.value)
        break
      case 'neq':
        matches = !Object.is(actual, rule.value)
        break
      case 'contains':
        matches = typeof actual === 'string' && typeof rule.value === 'string'
          ? actual.includes(rule.value)
          : Array.isArray(actual) && actual.includes(rule.value)
        break
      case 'in':
        matches = Array.isArray(rule.value) && rule.value.includes(actual)
        break
      default: {
        const left = finiteNumber(actual)
        const right = finiteNumber(rule.value)
        if (left === null || right === null) break
        if (rule.operator === 'gt') matches = left > right
        if (rule.operator === 'gte') matches = left >= right
        if (rule.operator === 'lt') matches = left < right
        if (rule.operator === 'lte') matches = left <= right
      }
    }
    if (matches) return rule.tone
  }
  return null
}

/** Normalize a finite value to 0–100; invalid or non-increasing bounds produce an empty bar. */
export function computeDataBarPercent(value: unknown, min: number, max: number): number {
  const number = finiteNumber(value)
  if (number === null || !Number.isFinite(min) || !Number.isFinite(max) || max <= min) return 0
  // Scale first to avoid overflow when finite bounds span almost the entire number range.
  const scale = Math.max(Math.abs(min), Math.abs(max), 1)
  const ratio = (number / scale - min / scale) / (max / scale - min / scale)
  return Math.min(100, Math.max(0, ratio * 100))
}

function detectDelimiter(text: string): '\t' | ',' {
  let quoted = false
  let sawComma = false
  for (let index = 0; index < text.length; index++) {
    const char = text[index]
    if (char === '"') {
      if (quoted && text[index + 1] === '"') index++
      else quoted = !quoted
    }
    if (quoted) continue
    if (char === '\t') return '\t'
    if (char === ',') sawComma = true
    if (char === '\r' || char === '\n') break
  }
  return sawComma ? ',' : '\t'
}

function tokenizeMatrix(text: string, delimiter: string) {
  const matrix: string[][] = []
  const malformed = new Map<number, number[]>()
  let row: string[] = []
  let cell = ''
  let quoted = false
  let closedQuote = false
  const markMalformed = () => {
    const indices = malformed.get(matrix.length) ?? []
    if (!indices.includes(row.length)) indices.push(row.length)
    malformed.set(matrix.length, indices)
  }
  const finishCell = () => {
    row.push(cell)
    cell = ''
    closedQuote = false
  }
  for (let index = 0; index < text.length; index++) {
    const char = text[index]
    if (quoted) {
      if (char !== '"') cell += char
      else if (text[index + 1] === '"') {
        cell += '"'
        index++
      } else {
        quoted = false
        closedQuote = true
      }
    } else if (char === '"' && !cell && !closedQuote) {
      quoted = true
    } else if (char === delimiter) {
      finishCell()
    } else if (char === '\r' || char === '\n') {
      finishCell()
      matrix.push(row)
      row = []
      if (char === '\r' && text[index + 1] === '\n') index++
    } else {
      if (closedQuote) markMalformed()
      cell += char
    }
  }
  if (quoted) markMalformed()
  // A terminal newline is a row separator, not an additional empty record.
  if (cell || row.length || quoted || closedQuote) {
    finishCell()
    matrix.push(row)
  }
  return { matrix, malformed }
}

/**
 * Parse Excel/Feishu TSV or CSV with escaped quotes and embedded newlines.
 * A header is recognized only when every cell maps uniquely to a key or label.
 * Empty numeric cells remain empty strings; errors never silently discard data rows.
 */
export function parseSmartPasteMatrix(rawText: string, columns: SmartPasteColumn[]): SmartPasteResult {
  const text = rawText.replace(/^\uFEFF/, '')
  if (!text.trim()) return { rows: [], errors: [], hasHeader: false }
  const { matrix, malformed } = tokenizeMatrix(text, detectDelimiter(text))
  const first = matrix[0] ?? []
  const mapping = first.map((cell) => {
    const header = cell.trim().toLocaleLowerCase()
    const matches = columns.filter((column) =>
      column.key.toLocaleLowerCase() === header || column.label?.trim().toLocaleLowerCase() === header
    )
    return matches.length === 1 ? matches[0].key : null
  })
  const hasHeader = first.length > 0 && mapping.every((key) => key !== null)
    && new Set(mapping).size === mapping.length && !malformed.has(0)
  const keys = hasHeader ? mapping : columns.map((column) => column.key)
  const offset = hasHeader ? 1 : 0
  const errors: SmartPasteError[] = []
  const rows = matrix.slice(offset).map((cells, rowIndex) => {
    // Define own properties to keep user-provided keys such as __proto__ inert.
    const entries = columns.map((column): [string, unknown] => {
      const index = keys.indexOf(column.key)
      const raw = index < 0 ? '' : cells[index] ?? ''
      let value: unknown = raw
      if (column.required && !raw.trim()) {
        errors.push({ rowIndex, columnKey: column.key, message: '必填项不能为空' })
      }
      if (column.type === 'number' && raw.trim()) {
        const numeric = Number(raw.trim())
        if (!Number.isFinite(numeric)) {
          errors.push({ rowIndex, columnKey: column.key, message: '请输入有效数字' })
        } else value = numeric
      }
      if (malformed.get(rowIndex + offset)?.includes(index)) {
        errors.push({ rowIndex, columnKey: column.key, message: '单元格引号未正确闭合' })
      }
      return [column.key, value]
    })
    if (cells.length > keys.length) {
      errors.push({ rowIndex, columnKey: '', message: '数据列数超出目标列数' })
    }
    return Object.fromEntries(entries)
  })
  return { rows, errors, hasHeader }
}

/** Group rows stably, preseed ordered empty lanes and append unlisted lanes on first encounter. */
export function groupRowsForKanban(
  rows: Record<string, unknown>[],
  groupByKey: string,
  orderedGroups: string[] = []
): KanbanGroup[] {
  const groups = new Map<string, KanbanGroup>()
  const ensureGroup = (key: string) => {
    let group = groups.get(key)
    if (!group) {
      group = { key, label: key || '未分组', rows: [] }
      groups.set(key, group)
    }
    return group
  }
  orderedGroups.forEach(ensureGroup)
  for (const row of rows) {
    const value = row[groupByKey]
    const key = value === null || value === undefined ? '' : String(value)
    ensureGroup(key).rows.push(row)
  }
  return [...groups.values()]
}
