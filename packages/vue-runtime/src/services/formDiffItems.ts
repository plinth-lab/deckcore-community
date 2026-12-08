import type { FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'

export interface DiffRowFieldChange {
  key: string
  label: string
  oldText: string
  newText: string
}

export interface DiffRowItem {
  kind: 'added' | 'removed' | 'modified'
  title: string
  fields: DiffRowFieldChange[]
}

export interface StructuredRowDiff {
  items: DiffRowItem[]
  unchangedCount: number
}

export interface FormDiffChange {
  key: string
  label: string
  oldText: string
  newText: string
  rowDiff?: StructuredRowDiff
}

const IDENTITY_KEYS = [
  'target_value',
  'product_id',
  'game_product_id',
  'lang',
  'country',
  'app_id',
  'id',
  'key',
  'code',
  'start_at',
  'name'
]

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value)
}

function tryParseRows(value: unknown): Array<Record<string, unknown>> | null {
  if (Array.isArray(value)) {
    if (value.length === 0) return []
    return value.every(isPlainObject) ? value : null
  }
  if (typeof value === 'string') {
    const trimmed = value.trim()
    if (!trimmed || trimmed === '空' || trimmed === '（空）') return []
    if (trimmed.startsWith('[') && trimmed.endsWith(']')) {
      try {
        const parsed = JSON.parse(trimmed)
        if (Array.isArray(parsed) && parsed.every(isPlainObject)) {
          return parsed
        }
      } catch {
        return null
      }
    }
  }
  return null
}

function optionLabelMap(options?: FlowDeskOption[]): Map<string, string> {
  const map = new Map<string, string>()
  if (!Array.isArray(options)) return map
  for (const item of options) {
    if (item && item.value !== undefined && item.value !== null) {
      map.set(String(item.value), String(item.label ?? item.value))
    }
    if (Array.isArray(item?.children)) {
      for (const child of item.children) {
        if (child && child.value !== undefined && child.value !== null) {
          map.set(String(child.value), String(child.label ?? child.value))
        }
      }
    }
  }
  return map
}

function formatCellValue(value: unknown, field?: FlowDeskStructuredRowField): string {
  if (value === undefined || value === null || value === '') return '（空）'
  if (typeof value === 'boolean') return value ? '是' : '否'
  if (Array.isArray(value)) {
    return value.length ? value.map((item) => formatCellValue(item, field)).join(', ') : '（空）'
  }
  if (typeof value === 'object') {
    return JSON.stringify(value)
  }
  const str = String(value)
  const opts = optionLabelMap(field?.options)
  if (opts.has(str)) {
    return opts.get(str)!
  }
  return str
}

function rowIdentity(
  row: Record<string, unknown>,
  rowIndex: number,
  rowFields?: FlowDeskStructuredRowField[]
): { key: string; title: string } {
  for (const candidate of IDENTITY_KEYS) {
    const raw = row[candidate]
    if (raw !== undefined && raw !== null && String(raw).trim() !== '') {
      const val = String(raw).trim()
      return { key: `${candidate}:${val}`, title: val }
    }
  }
  const firstField = rowFields?.[0]
  if (firstField && row[firstField.key] !== undefined && String(row[firstField.key]).trim() !== '') {
    const val = String(row[firstField.key]).trim()
    return { key: `row:${rowIndex}:${val}`, title: `第 ${rowIndex + 1} 行 · ${val}` }
  }
  return { key: `index:${rowIndex}`, title: `第 ${rowIndex + 1} 行` }
}

/**
 * Computes item-level and field-level diffs for structured row arrays (e.g. blacklist items, maintenance windows, products).
 */
export function buildStructuredRowDiff(
  oldRaw: unknown,
  newRaw: unknown,
  rowFields?: FlowDeskStructuredRowField[]
): StructuredRowDiff | undefined {
  const oldRows = tryParseRows(oldRaw)
  const newRows = tryParseRows(newRaw)
  if (!oldRows || !newRows) {
    return undefined
  }
  if (oldRows.length === 0 && newRows.length === 0) {
    return undefined
  }

  const fieldMap = new Map<string, FlowDeskStructuredRowField>()
  const fieldOrder: string[] = []
  if (Array.isArray(rowFields)) {
    for (const f of rowFields) {
      fieldMap.set(f.key, f)
      fieldOrder.push(f.key)
    }
  }

  const collectKeys = (a: Record<string, unknown>, b?: Record<string, unknown>) => {
    const seen = new Set<string>()
    const keys: string[] = []
    for (const k of fieldOrder) {
      if ((k in a) || (b && k in b)) {
        seen.add(k)
        keys.push(k)
      }
    }
    for (const k of [...Object.keys(a), ...(b ? Object.keys(b) : [])]) {
      if (!seen.has(k)) {
        seen.add(k)
        keys.push(k)
      }
    }
    return keys
  }

  // Group old rows by identity key (supporting duplicate keys via occurrence suffix)
  const makeUniqueEntries = (rows: Array<Record<string, unknown>>) => {
    const counts = new Map<string, number>()
    return rows.map((row, idx) => {
      const base = rowIdentity(row, idx, rowFields)
      const count = (counts.get(base.key) || 0) + 1
      counts.set(base.key, count)
      const uniqueKey = count > 1 ? `${base.key}#${count}` : base.key
      const title = count > 1 ? `${base.title} (#${count})` : base.title
      return { uniqueKey, title, row }
    })
  }

  const oldEntries = makeUniqueEntries(oldRows)
  const newEntries = makeUniqueEntries(newRows)
  const oldByKey = new Map(oldEntries.map((e) => [e.uniqueKey, e]))
  const newByKey = new Map(newEntries.map((e) => [e.uniqueKey, e]))

  const items: DiffRowItem[] = []
  let unchangedCount = 0

  for (const nextEntry of newEntries) {
    const prevEntry = oldByKey.get(nextEntry.uniqueKey)
    if (!prevEntry) {
      const keys = collectKeys(nextEntry.row)
      const fields: DiffRowFieldChange[] = keys
        .map((key) => {
          const def = fieldMap.get(key)
          const newText = formatCellValue(nextEntry.row[key], def)
          if (newText === '（空）') return null
          return {
            key,
            label: def?.label || key,
            oldText: '（无）',
            newText
          }
        })
        .filter((f): f is DiffRowFieldChange => Boolean(f))
      items.push({
        kind: 'added',
        title: nextEntry.title,
        fields
      })
      continue
    }

    const keys = collectKeys(prevEntry.row, nextEntry.row)
    const changedFields: DiffRowFieldChange[] = []
    for (const key of keys) {
      const def = fieldMap.get(key)
      const oldText = formatCellValue(prevEntry.row[key], def)
      const newText = formatCellValue(nextEntry.row[key], def)
      if (oldText !== newText) {
        changedFields.push({
          key,
          label: def?.label || key,
          oldText,
          newText
        })
      }
    }
    if (changedFields.length > 0) {
      items.push({
        kind: 'modified',
        title: nextEntry.title,
        fields: changedFields
      })
    } else {
      unchangedCount += 1
    }
  }

  for (const prevEntry of oldEntries) {
    if (newByKey.has(prevEntry.uniqueKey)) {
      continue
    }
    const keys = collectKeys(prevEntry.row)
    const fields: DiffRowFieldChange[] = keys
      .map((key) => {
        const def = fieldMap.get(key)
        const oldText = formatCellValue(prevEntry.row[key], def)
        if (oldText === '（空）') return null
        return {
          key,
          label: def?.label || key,
          oldText,
          newText: '（已移除）'
        }
      })
      .filter((f): f is DiffRowFieldChange => Boolean(f))
    items.push({
      kind: 'removed',
      title: prevEntry.title,
      fields
    })
  }

  return { items, unchangedCount }
}
