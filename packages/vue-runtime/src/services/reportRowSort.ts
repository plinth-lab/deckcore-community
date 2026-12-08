import type { FlowDeskColumn, DeckCoreTable } from '../schema/types'

type SortOrder = 'asc' | 'desc'
type EmptyPolicy = 'first' | 'last' | 'natural'

export interface ReportSortRule {
  key: string
  order: SortOrder
}

export interface ResolvedReportSortRule {
  column: FlowDeskColumn
  order: SortOrder
}

const naturalTextCollator = new Intl.Collator('zh-CN', { numeric: true })
const NUMERIC_PATTERN = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/

/** Pre-parsed sort key so O(N log N) comparisons never re-run regexes or string allocations. */
export interface PreparedReportSortKey {
  empty: boolean
  num: number | null
  text: string
}

export interface PreparedGroupedReportSortKey {
  rowKey: PreparedReportSortKey
  groupId: string
  groupOrder: number
  groupKey: PreparedReportSortKey
  isGroupHeader: boolean
}

const EMPTY_SORT_KEY: PreparedReportSortKey = {
  empty: true,
  num: null,
  text: ''
}

/** Return a stable frontend-sorted copy while keeping the server-provided summary row fixed. */
export function sortReportRows(
  rows: Array<Record<string, unknown>>,
  column: FlowDeskColumn,
  order: SortOrder
) {
  const summaryRows: Array<Record<string, unknown>> = []
  const detailRows: Array<{ row: Record<string, unknown>; index: number; key: PreparedReportSortKey }> = []
  const firstMetricLineKey = resolveFirstMetricLineKey(column)
  for (let i = 0; i < rows.length; i += 1) {
    const row = rows[i]
    if (row.__fd_report_row_id === '__sum') {
      summaryRows.push(row)
    } else {
      detailRows.push({
        row,
        index: detailRows.length,
        key: prepareReportSortKey(extractReportRowSortValue(row, column, firstMetricLineKey))
      })
    }
  }

  const emptyPolicy: EmptyPolicy = column.sort?.empty || 'natural'
  const direction = order === 'asc' ? 1 : -1
  detailRows.sort((left, right) => {
    const comparison = comparePreparedSortKeys(left.key, right.key, emptyPolicy, direction)
    return comparison === 0 ? left.index - right.index : comparison
  })

  const result = new Array<Record<string, unknown>>(summaryRows.length + detailRows.length)
  let out = 0
  for (let i = 0; i < summaryRows.length; i += 1) {
    result[out++] = summaryRows[i]
  }
  for (let i = 0; i < detailRows.length; i += 1) {
    result[out++] = detailRows[i].row
  }
  return result
}

/** Return a stable multi-column frontend-sorted copy while keeping summary rows fixed at top. */
export function sortReportRowsMulti(
  rows: Array<Record<string, unknown>>,
  rules: ResolvedReportSortRule[]
) {
  if (!rules.length) {
    return rows
  }
  if (rules.length === 1) {
    return sortReportRows(rows, rules[0].column, rules[0].order)
  }
  const summaryRows: Array<Record<string, unknown>> = []
  const ruleMeta = rules.map((rule) => ({
    column: rule.column,
    firstMetricLineKey: resolveFirstMetricLineKey(rule.column),
    emptyPolicy: (rule.column.sort?.empty || 'natural') as EmptyPolicy,
    direction: (rule.order === 'asc' ? 1 : -1) as 1 | -1
  }))
  const detailRows: Array<{ row: Record<string, unknown>; index: number; keys: PreparedReportSortKey[] }> = []
  for (let i = 0; i < rows.length; i += 1) {
    const row = rows[i]
    if (row.__fd_report_row_id === '__sum') {
      summaryRows.push(row)
    } else {
      const keys = new Array<PreparedReportSortKey>(ruleMeta.length)
      for (let r = 0; r < ruleMeta.length; r += 1) {
        keys[r] = prepareReportSortKey(extractReportRowSortValue(row, ruleMeta[r].column, ruleMeta[r].firstMetricLineKey))
      }
      detailRows.push({ row, index: detailRows.length, keys })
    }
  }

  detailRows.sort((left, right) => {
    for (let r = 0; r < ruleMeta.length; r += 1) {
      const comparison = comparePreparedSortKeys(
        left.keys[r],
        right.keys[r],
        ruleMeta[r].emptyPolicy,
        ruleMeta[r].direction
      )
      if (comparison !== 0) {
        return comparison
      }
    }
    return left.index - right.index
  })

  const result = new Array<Record<string, unknown>>(summaryRows.length + detailRows.length)
  let out = 0
  for (let i = 0; i < summaryRows.length; i += 1) {
    result[out++] = summaryRows[i]
  }
  for (let i = 0; i < detailRows.length; i += 1) {
    result[out++] = detailRows[i].row
  }
  return result
}

/**
 * Build a multi-column Schwartzian-transform sort plan for DataGridRowStore.sortBy().
 * Delegates to createReportRowSortPlan for single-column sorts to preserve zero extra allocations.
 */
export function createMultiReportRowSortPlan(
  rows: Array<Record<string, unknown>>,
  rules: ResolvedReportSortRule[],
  group?: NonNullable<DeckCoreTable['sort']>['group']
): {
  select: (row: Record<string, unknown>) => unknown
  compare: (left: unknown, right: unknown) => number
} {
  if (rules.length <= 1) {
    const primary = rules[0]
    const singlePlan = createReportRowSortPlan(rows, primary.column, primary.order, group)
    return {
      select: singlePlan.select,
      compare: (left, right) => singlePlan.compare(
        left as PreparedReportSortKey | PreparedGroupedReportSortKey,
        right as PreparedReportSortKey | PreparedGroupedReportSortKey
      )
    }
  }
  const ruleMeta = rules.map((rule) => ({
    column: rule.column,
    firstMetricLineKey: resolveFirstMetricLineKey(rule.column),
    emptyPolicy: (rule.column.sort?.empty || 'natural') as EmptyPolicy,
    direction: (rule.order === 'asc' ? 1 : -1) as 1 | -1
  }))

  const extractKeys = (row: Record<string, unknown>): PreparedReportSortKey[] => {
    const keys = new Array<PreparedReportSortKey>(ruleMeta.length)
    for (let r = 0; r < ruleMeta.length; r += 1) {
      keys[r] = prepareReportSortKey(extractReportRowSortValue(row, ruleMeta[r].column, ruleMeta[r].firstMetricLineKey))
    }
    return keys
  }

  const compareKeys = (left: PreparedReportSortKey[], right: PreparedReportSortKey[]): number => {
    for (let r = 0; r < ruleMeta.length; r += 1) {
      const comparison = comparePreparedSortKeys(left[r], right[r], ruleMeta[r].emptyPolicy, ruleMeta[r].direction)
      if (comparison !== 0) {
        return comparison
      }
    }
    return 0
  }

  if (!group || group.keys.length === 0) {
    return {
      select: (row) => extractKeys(row),
      compare: (left, right) => compareKeys(left as PreparedReportSortKey[], right as PreparedReportSortKey[])
    }
  }

  type MultiGroupEntry = {
    rowKeys: PreparedReportSortKey[]
    groupId: string
    groupOrder: number
    groupKeys: PreparedReportSortKey[]
    isGroupHeader: boolean
  }

  const groupStates = new Map<string, { order: number; header?: Record<string, unknown>; first: Record<string, unknown> }>()
  for (let i = 0; i < rows.length; i += 1) {
    const row = rows[i]
    const groupId = group.keys.map((key) => String(row[key] ?? '')).join('\u0000')
    let state = groupStates.get(groupId)
    if (!state) {
      state = { order: groupStates.size, first: row }
      groupStates.set(groupId, state)
    }
    if (group.headerField && String(row[group.headerField] ?? '') === String(group.headerValue ?? '')) {
      state.header = row
    }
  }
  const groupKeyCache = new Map<string, { order: number; keys: PreparedReportSortKey[] }>()
  groupStates.forEach((state, groupId) => {
    groupKeyCache.set(groupId, { order: state.order, keys: extractKeys(state.header || state.first) })
  })

  return {
    select: (row): MultiGroupEntry => {
      const groupId = group.keys.map((key) => String(row[key] ?? '')).join('\u0000')
      const cached = groupKeyCache.get(groupId)
      const isGroupHeader = Boolean(
        group.headerField && String(row[group.headerField] ?? '') === String(group.headerValue ?? '')
      )
      return {
        rowKeys: extractKeys(row),
        groupId,
        groupOrder: cached ? cached.order : Number.MAX_SAFE_INTEGER,
        groupKeys: cached ? cached.keys : extractKeys(row),
        isGroupHeader
      }
    },
    compare: (leftRaw, rightRaw) => {
      const left = leftRaw as MultiGroupEntry
      const right = rightRaw as MultiGroupEntry
      if (left.groupId !== right.groupId) {
        const groupCmp = compareKeys(left.groupKeys, right.groupKeys)
        return groupCmp !== 0 ? groupCmp : left.groupOrder - right.groupOrder
      }
      if (left.isGroupHeader !== right.isGroupHeader) {
        return left.isGroupHeader ? -1 : 1
      }
      return compareKeys(left.rowKeys, right.rowKeys)
    }
  }
}

/** Compare two report rows using the selected column's display/value semantics. */
export function compareReportRows(
  left: Record<string, unknown>,
  right: Record<string, unknown>,
  column: FlowDeskColumn,
  order: SortOrder
) {
  return compareReportSortValues(
    reportRowSortValue(left, column),
    reportRowSortValue(right, column),
    column,
    order
  )
}

/**
 * Build a Schwartzian-transform key extractor + comparator pair for DataGridRowStore.sortBy().
 * Every row's sort key (and optional subtotal group header key) is parsed once in O(N),
 * keeping O(N log N) comparisons allocation-free and regex-free.
 */
export function createReportRowSortPlan(
  rows: Array<Record<string, unknown>>,
  column: FlowDeskColumn,
  order: SortOrder,
  group?: NonNullable<DeckCoreTable['sort']>['group']
): {
  select: (row: Record<string, unknown>) => PreparedReportSortKey | PreparedGroupedReportSortKey
  compare: (
    left: PreparedReportSortKey | PreparedGroupedReportSortKey,
    right: PreparedReportSortKey | PreparedGroupedReportSortKey
  ) => number
} {
  const emptyPolicy: EmptyPolicy = column.sort?.empty || 'natural'
  const direction = order === 'asc' ? 1 : -1
  const firstMetricLineKey = resolveFirstMetricLineKey(column)

  if (!group || group.keys.length === 0) {
    return {
      select: (row) => prepareReportSortKey(extractReportRowSortValue(row, column, firstMetricLineKey)),
      compare: (left, right) => comparePreparedSortKeys(
        left as PreparedReportSortKey,
        right as PreparedReportSortKey,
        emptyPolicy,
        direction
      )
    }
  }

  type GroupState = {
    order: number
    first: Record<string, unknown>
    header?: Record<string, unknown>
    groupKey?: PreparedReportSortKey
  }
  const groups = new Map<string, GroupState>()
  const rowGroups = new Map<Record<string, unknown>, string>()
  const groupKeys = group.keys
  const singleGroupKey = groupKeys.length === 1 ? groupKeys[0] : null

  for (let i = 0; i < rows.length; i += 1) {
    const row = rows[i]
    const key = singleGroupKey !== null
      ? `${typeof row[singleGroupKey]}:${String(row[singleGroupKey] ?? '')}`
      : JSON.stringify(groupKeys.map((field) => [typeof row[field], row[field]]))
    let state = groups.get(key)
    if (!state) {
      state = { order: groups.size, first: row }
      groups.set(key, state)
    }
    if (String(row[group.headerField] ?? '') === group.headerValue) {
      state.header = row
    }
    rowGroups.set(row, key)
  }

  groups.forEach((state) => {
    const targetRow = state.header || state.first
    state.groupKey = prepareReportSortKey(extractReportRowSortValue(targetRow, column, firstMetricLineKey))
  })

  return {
    select: (row): PreparedGroupedReportSortKey => {
      const rowKey = prepareReportSortKey(extractReportRowSortValue(row, column, firstMetricLineKey))
      const groupId = rowGroups.get(row) || ''
      const state = groups.get(groupId)
      return {
        rowKey,
        groupId,
        groupOrder: state ? state.order : -1,
        groupKey: state?.groupKey || rowKey,
        isGroupHeader: Boolean(state && row === state.header)
      }
    },
    compare: (rawLeft, rawRight) => {
      const left = rawLeft as PreparedGroupedReportSortKey
      const right = rawRight as PreparedGroupedReportSortKey
      if (left.groupOrder < 0 || right.groupOrder < 0) {
        return comparePreparedSortKeys(left.rowKey, right.rowKey, emptyPolicy, direction)
      }
      if (left.groupId !== right.groupId) {
        const compared = comparePreparedSortKeys(left.groupKey, right.groupKey, emptyPolicy, direction)
        return compared === 0 ? left.groupOrder - right.groupOrder : compared
      }
      if (left.isGroupHeader !== right.isGroupHeader) {
        return left.isGroupHeader ? -1 : 1
      }
      return comparePreparedSortKeys(left.rowKey, right.rowKey, emptyPolicy, direction)
    }
  }
}

/**
 * Build a stable row comparator for optional subtotal groups.
 * Different groups compare their header rows; within a group the header stays first and details
 * compare normally. This preserves business hierarchy without another backend query.
 */
export function createReportRowComparator(
  rows: Array<Record<string, unknown>>,
  column: FlowDeskColumn,
  order: SortOrder,
  group?: NonNullable<DeckCoreTable['sort']>['group']
) {
  const plan = createReportRowSortPlan(rows, column, order, group)
  const keyCache = new WeakMap<Record<string, unknown>, PreparedReportSortKey | PreparedGroupedReportSortKey>()
  const resolve = (row: Record<string, unknown>) => {
    let cached = keyCache.get(row)
    if (cached === undefined) {
      cached = plan.select(row)
      keyCache.set(row, cached)
    }
    return cached
  }
  return (left: Record<string, unknown>, right: Record<string, unknown>) => (
    plan.compare(resolve(left), resolve(right))
  )
}

/** Update an explicitly declared rank column after client sorting or order reset. */
export function applyClientRank(rows: Array<Record<string, unknown>>, rankKey?: string) {
  const key = String(rankKey || '').trim()
  if (!key) {
    return rows
  }
  for (let i = 0; i < rows.length; i += 1) {
    rows[i][key] = i + 1
  }
  return rows
}

/** Compare null, numeric and text values consistently for asc/desc sorting. */
export function compareReportSortValues(
  leftValue: unknown,
  rightValue: unknown,
  column: FlowDeskColumn,
  order: SortOrder
) {
  return comparePreparedSortKeys(
    prepareReportSortKey(leftValue),
    prepareReportSortKey(rightValue),
    column.sort?.empty || 'natural',
    order === 'asc' ? 1 : -1
  )
}

/** Pre-parse a cell value once into a fast comparable struct. */
export function prepareReportSortKey(value: unknown): PreparedReportSortKey {
  if (value === undefined || value === null || value === '' || value === '-') {
    return EMPTY_SORT_KEY
  }
  if (typeof value === 'number') {
    return Number.isFinite(value)
      ? { empty: false, num: value, text: '' }
      : { empty: false, num: null, text: String(value) }
  }
  const rawText = typeof value === 'string' ? value : String(value)
  const trimmed = rawText.trim()
  if (trimmed === '' || trimmed === '-') {
    return EMPTY_SORT_KEY
  }
  // Fast reject strings that cannot start a number (+, -, ., 0-9).
  const firstCode = trimmed.charCodeAt(0)
  const mayBeNumeric = (firstCode >= 48 && firstCode <= 57)
    || firstCode === 45
    || firstCode === 43
    || firstCode === 46
  if (mayBeNumeric) {
    let candidate = trimmed
    if (candidate.indexOf(',') !== -1) {
      candidate = candidate.replace(/,/g, '')
    }
    if (candidate.charCodeAt(candidate.length - 1) === 37) {
      candidate = candidate.slice(0, -1)
    }
    if (NUMERIC_PATTERN.test(candidate)) {
      const parsed = Number(candidate)
      if (Number.isFinite(parsed)) {
        return { empty: false, num: parsed, text: rawText }
      }
    }
  }
  return { empty: false, num: null, text: rawText }
}

function comparePreparedSortKeys(
  left: PreparedReportSortKey,
  right: PreparedReportSortKey,
  emptyPolicy: EmptyPolicy,
  direction: 1 | -1
): number {
  if (left.empty || right.empty) {
    if (left.empty && right.empty) {
      return 0
    }
    if (emptyPolicy === 'first') {
      return left.empty ? -1 : 1
    }
    if (emptyPolicy === 'last') {
      return left.empty ? 1 : -1
    }
    // Natural empty placement always sorts empty after non-empty before applying direction.
    return (left.empty ? 1 : -1) * direction
  }
  if (left.num !== null && right.num !== null) {
    const diff = left.num - right.num
    return diff === 0 ? 0 : diff * direction
  }
  if (left.text === right.text) {
    return 0
  }
  return naturalTextCollator.compare(left.text, right.text) * direction
}

function resolveFirstMetricLineKey(column: FlowDeskColumn): string | null {
  if (column.type !== 'multiline' || column.sort?.multiLine !== 'firstLine') {
    return null
  }
  if (column.metricLines) {
    const keys = Object.keys(column.metricLines)
    if (keys.length > 0) {
      return keys[0]
    }
  }
  return null
}

function extractReportRowSortValue(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  firstMetricLineKey: string | null
) {
  const value = row[column.key]
  if (column.type !== 'multiline') {
    return value
  }
  if (Array.isArray(value)) {
    if (column.sort?.multiLine === 'firstLine') {
      return value.length ? value[0] : ''
    }
    return value.join(' ')
  }
  if (typeof value !== 'object' || value === null) {
    return value
  }
  const record = value as Record<string, unknown>
  if (column.sort?.multiLine === 'firstLine') {
    const key = firstMetricLineKey || Object.keys(record)[0]
    return key ? record[key] : ''
  }
  return Object.values(record).join(' ')
}

/** Extract the sortable primitive from scalar or structured report cells. */
export function reportRowSortValue(row: Record<string, unknown>, column: FlowDeskColumn) {
  return extractReportRowSortValue(row, column, resolveFirstMetricLineKey(column))
}
