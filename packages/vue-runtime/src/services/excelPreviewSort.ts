/** Precomputed spreadsheet sort keys and pure header sort/freeze transitions. */
export interface ExcelSortRule {
  col: number
  dir: 'asc' | 'desc'
}

interface SortKeys {
  empty: Uint8Array
  values: Float64Array | string[]
}

const DATE_TEXT = /^\d{4}[-/]\d{1,2}[-/]\d{1,2}(?:[ T]\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/

/** Cycle one column; Shift preserves the other columns and their priority. */
export function toggleExcelSortRule(
  rules: readonly ExcelSortRule[],
  col: number,
  additive = false
): ExcelSortRule[] {
  const existing = rules.find((rule) => rule.col === col)
  const nextDir = !existing ? 'asc' : existing.dir === 'asc' ? 'desc' : null
  const next: ExcelSortRule[] = additive ? rules.map((rule) => ({ ...rule })) : []
  const position = next.findIndex((rule) => rule.col === col)
  if (position >= 0) {
    if (nextDir) {
      next[position] = { col, dir: nextDir }
    } else {
      next.splice(position, 1)
    }
  } else if (nextDir) {
    next.push({ col, dir: nextDir })
  }
  return next
}

/** Pin the prefix ending at col, or unpin when the current boundary is clicked. */
export function toggleExcelFrozenColumns(current: number, col: number): number {
  return current === col + 1 ? 0 : col + 1
}

function prepareColumnKeys(rows: readonly (readonly unknown[])[], col: number): SortKeys {
  const empty = new Uint8Array(rows.length)
  const numbers = new Float64Array(rows.length)
  const dates = new Float64Array(rows.length)
  const strings: string[] = new Array(rows.length)
  let numericColumn = true
  let dateColumn = true

  // Inspect the whole column, not just the display-type sample: late mixed values
  // and long identifiers must never be silently coerced to imprecise numbers.
  for (let i = 0; i < rows.length; i++) {
    const raw = rows[i]?.[col]
    const text = raw == null ? '' : String(raw).trim()
    strings[i] = text.toLowerCase()
    if (text === '') {
      empty[i] = 1
      continue
    }
    if (numericColumn) {
      const number = Number(text)
      const safe = typeof raw === 'number' || !Number.isInteger(number) || Number.isSafeInteger(number)
      if (Number.isFinite(number) && safe) {
        numbers[i] = number
      } else {
        numericColumn = false
      }
    }
    if (dateColumn) {
      const timestamp = DATE_TEXT.test(text) ? Date.parse(text.replace(/\//g, '-')) : NaN
      if (Number.isFinite(timestamp)) {
        dates[i] = timestamp
      } else {
        dateColumn = false
      }
    }
  }
  return { empty, values: numericColumn ? numbers : dateColumn ? dates : strings }
}

/** Cache keys for an immutable preview dataset; direction/filter changes reuse them. */
export function createExcelSortKeyCache(rows: readonly (readonly unknown[])[]) {
  const columns = new Map<number, SortKeys>()
  return (col: number): SortKeys => {
    let keys = columns.get(col)
    if (!keys) {
      keys = prepareColumnKeys(rows, col)
      columns.set(col, keys)
    }
    return keys
  }
}

/** Sort only row indices, with empty cells last in both directions and stable ties. */
export function sortExcelIndices(
  indices: number[],
  rows: readonly (readonly unknown[])[],
  rules: readonly ExcelSortRule[],
  getKeys = createExcelSortKeyCache(rows)
): number[] {
  if (!rules.length || indices.length < 2) return indices
  const prepared = rules.map((rule) => ({
    ...getKeys(rule.col),
    direction: rule.dir === 'asc' ? 1 : -1
  }))
  // The hot comparator uses precomputed scalars only. Normalized text uses
  // deterministic code-point order rather than locale-dependent collation.
  indices.sort((a, b) => {
    for (const { empty, values, direction } of prepared) {
      if (empty[a] !== empty[b]) return empty[a] ? 1 : -1
      if (empty[a]) continue
      const left = values[a]
      const right = values[b]
      if (left < right) return -direction
      if (left > right) return direction
    }
    return a - b
  })
  return indices
}
