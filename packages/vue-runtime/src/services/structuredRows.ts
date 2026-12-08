import type { FlowDeskStructuredRowField } from '../schema/types'

/** Runtime value accepted by a structured row cell. */
export type RowValue = unknown
/** One structured row before it is encoded for storage or export. */
export type RowRecord = Record<string, RowValue>

function isBlank(value: unknown) {
  return value === undefined || value === null || value === ''
}

function isTextStorageField(field: FlowDeskStructuredRowField) {
  return field.storageMode === 'text'
}

function escapeTextNewlines(value: string) {
  return value.replace(/\r?\n/g, '\\n')
}

function unescapeTextNewlines(value: string) {
  return value.replace(/\\n/g, '\n')
}

function stringifyCell(value: unknown, field: FlowDeskStructuredRowField) {
  if (isBlank(value)) {
    return ''
  }
  if (isTextStorageField(field)) {
    const text = Array.isArray(value) ? value.join('\n') : (typeof value === 'object' ? JSON.stringify(value) : String(value))
    return escapeTextNewlines(text)
  }
  if (field.storageMode === 'json' || field.complex || typeof value === 'object') {
    return JSON.stringify(value)
  }
  const text = String(value)
  if (field.multiline && text.includes('\n')) {
    return JSON.stringify({ type: 'text', value: text })
  }
  return text
}

function parseCell(value: string, field: FlowDeskStructuredRowField) {
  const text = value.trim()
  if (text === '') {
    return field.defaultValue ?? ''
  }
  if (isTextStorageField(field)) {
    return unescapeTextNewlines(text)
  }
  if (text.startsWith('{') || text.startsWith('[')) {
    try {
      const parsed = JSON.parse(text)
      if (
        field.multiline
          && parsed
          && typeof parsed === 'object'
          && !Array.isArray(parsed)
          && (parsed as Record<string, unknown>).type === 'text'
      ) {
        return String((parsed as Record<string, unknown>).value ?? '')
      }
      return parsed
    } catch {
      return text
    }
  }
  if (field.valueType === 'number') {
    const numericValue = Number(text)
    // Avoid silently changing identifiers outside JavaScript's safe integer range.
    if (Number.isInteger(numericValue) && !Number.isSafeInteger(numericValue)) {
      return text
    }
    return Number.isNaN(numericValue) ? text : numericValue
  }
  if (field.valueType === 'boolean') {
    return text === '1' || text === 'true'
  }
  return text
}

function escapeCsvCell(value: string) {
  if (!/[",\r\n]/.test(value)) {
    return value
  }
  return `"${value.replace(/"/g, '""')}"`
}

function detectDelimiter(text: string): ',' | '\t' {
  let inQuotes = false
  for (let index = 0; index < text.length; index += 1) {
    const character = text[index]
    if (character === '"') {
      if (inQuotes && text[index + 1] === '"') {
        index += 1
        continue
      }
      inQuotes = !inQuotes
      continue
    }
    if (inQuotes) {
      continue
    }
    if (character === '\r' || character === '\n') {
      break
    }
    if (character === '\t') {
      return '\t'
    }
  }
  return ','
}

function parseDelimitedRows(text: string, delimiter: ',' | '\t') {
  const rows: string[][] = []
  let row: string[] = []
  let cell = ''
  let inQuotes = false
  const pushRow = () => {
    row.push(cell)
    if (row.some((value) => value.trim() !== '')) {
      rows.push(row)
    }
    row = []
    cell = ''
  }

  for (let index = 0; index < text.length; index += 1) {
    const character = text[index]
    if (character === '"') {
      if (inQuotes && text[index + 1] === '"') {
        cell += '"'
        index += 1
      } else if (inQuotes) {
        inQuotes = false
      } else if (cell === '') {
        inQuotes = true
      } else {
        cell += character
      }
      continue
    }
    if (!inQuotes && character === delimiter) {
      row.push(cell)
      cell = ''
      continue
    }
    if (!inQuotes && (character === '\r' || character === '\n')) {
      if (character === '\r' && text[index + 1] === '\n') {
        index += 1
      }
      pushRow()
      continue
    }
    cell += character
  }
  if (cell !== '' || row.length > 0) {
    pushRow()
  }
  return rows
}

function normalizeFieldValue(row: RowRecord, field: FlowDeskStructuredRowField) {
  const value = row[field.key]
  return isBlank(value) && field.defaultValue !== undefined ? field.defaultValue : value
}

function splitMultiline(value: unknown) {
  if (typeof value !== 'string') {
    return value
  }
  return value
    .split(/\r?\n/)
    .map((item) => item.trim())
    .filter(Boolean)
}

/** Serialize structured rows as RFC-style comma-separated text for copy/export. */
export function rowsToCsvText(rows: RowRecord[], fields: FlowDeskStructuredRowField[]) {
  return rows
    .map((row) => fields
      .map((field) => escapeCsvCell(stringifyCell(normalizeFieldValue(row, field), field)))
      .join(','))
    .join('\n')
}

/** Expand keyed storage records into editable rows while preserving key-field identity. */
export function storageRecordToRows(
  record: Record<string, RowRecord>,
  fields: FlowDeskStructuredRowField[]
) {
  const keyField = fields.find((field) => field.storageKey) || fields[0]
  return Object.keys(record).map((storageKey) => {
    const source = record[storageKey] || {}
    return fields.reduce<RowRecord>((row, field) => {
      if (field.key === keyField.key) {
        row[field.key] = storageKey
        return row
      }
      const value = source[field.key]
      row[field.key] = value === undefined
        ? ''
        : field.multiline && Array.isArray(value) ? value.join('\n') : value
      return row
    }, {})
  })
}

/** Parse comma-separated input by default, with tab-separated text detected for compatibility. */
export function delimitedTextToRows(text: string, fields: FlowDeskStructuredRowField[]) {
  if (!text.trim()) {
    return []
  }
  return parseDelimitedRows(text, detectDelimiter(text))
    .map((cells) => {
      return fields.reduce<RowRecord>((row, field, index) => {
        row[field.key] = parseCell(cells[index] ?? '', field) as RowValue
        return row
      }, {})
    })
}

/** Serialize tab-separated text for legacy clipboard integrations. */
export function rowsToTabText(rows: RowRecord[], fields: FlowDeskStructuredRowField[]) {
  return rowsToCsvText(rows, fields)
}

/** Parse explicitly tab-separated legacy input. */
export function tabTextToRows(text: string, fields: FlowDeskStructuredRowField[]) {
  return delimitedTextToRows(text, fields)
}

/** Collapse editable rows into the server's keyed or list storage mode. */
export function rowsToStorageRecord(
  rows: RowRecord[],
  fields: FlowDeskStructuredRowField[],
  defaults: Record<string, RowValue> = {}
) {
  const keyField = fields.find((field) => field.storageKey) || fields[0]
  return rows.reduce<Record<string, RowRecord>>((record, row) => {
    const storageKey = String(row[keyField.key] ?? '').trim()
    if (!storageKey) {
      return record
    }
    const nextRow: RowRecord = { ...defaults }
    fields.forEach((field) => {
      if (field.key === keyField.key) {
        return
      }
      const value = normalizeFieldValue(row, field)
      if (isBlank(value)) {
        return
      }
      nextRow[field.key] = field.multiline && !isTextStorageField(field)
        ? splitMultiline(value) as RowValue
        : value as RowValue
    })
    record[storageKey] = nextRow
    return record
  }, {})
}
