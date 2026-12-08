import { yieldToMainThread } from '../../services/yieldToMainThread'

/** Stable primitive identity used by the large-grid row index. */
export type DataGridRowKey = string | number

/** Comparator contract used by cooperative frontend sorting. */
export type RowComparator<T> = (left: T, right: T) => number

/** Optional worker/idle scheduler for hosts with a dedicated sorting implementation. */
export type RowSortScheduler = (
  task: () => readonly DataGridRowKey[]
) => Promise<readonly DataGridRowKey[]>

/** Ingestion failures that prevent partial row-store mutation. */
export type DataGridRowStoreErrorCode = 'MISSING_ROW_KEY' | 'DUPLICATE_ROW_KEY'

/** Stable ingestion error for missing or duplicate row identities. */
export class DataGridRowStoreError extends Error {
  readonly code: DataGridRowStoreErrorCode
  readonly rowKey: string | readonly string[]
  readonly rowIndex: number
  readonly key?: DataGridRowKey

  constructor(options: {
    code: DataGridRowStoreErrorCode
    rowKey: string | readonly string[]
    rowIndex: number
    key?: DataGridRowKey
    message: string
  }) {
    super(options.message)
    this.name = 'DataGridRowStoreError'
    this.code = options.code
    this.rowKey = options.rowKey
    this.rowIndex = options.rowIndex
    this.key = options.key
  }
}

/** Identifies the immutable key used to index large table rows. */
export interface DataGridRowStoreOptions<T extends object> {
  rowKey: Extract<keyof T, string> | Array<Extract<keyof T, string>>
}

const SORT_CHUNK_SIZE = 16_384
const SORT_TIME_SLICE_MS = 8
const MERGE_CHECK_MASK = 2_047

type SortEntry<T, V = T> = {
  key: DataGridRowKey
  position: number
  value: V
}

function nowMs(): number {
  return typeof performance !== 'undefined' && typeof performance.now === 'function'
    ? performance.now()
    : Date.now()
}

function compareEntries<T, V>(
  left: SortEntry<T, V>,
  right: SortEntry<T, V>,
  compare: (left: V, right: V) => number
) {
  const compared = Number(compare(left.value, right.value))
  return Number.isFinite(compared) && compared !== 0 ? compared : left.position - right.position
}

async function mergeEntries<T, V>(
  left: Array<SortEntry<T, V>>,
  right: Array<SortEntry<T, V>>,
  compare: (left: V, right: V) => number,
  isCurrent: () => boolean,
  sliceClock: { lastYield: number }
): Promise<Array<SortEntry<T, V>> | null> {
  const totalLength = left.length + right.length
  const merged = new Array<SortEntry<T, V>>(totalLength)
  let outIndex = 0
  let leftIndex = 0
  let rightIndex = 0
  let comparisons = 0

  while (leftIndex < left.length && rightIndex < right.length) {
    if (compareEntries(left[leftIndex], right[rightIndex], compare) <= 0) {
      merged[outIndex++] = left[leftIndex++]
    } else {
      merged[outIndex++] = right[rightIndex++]
    }
    comparisons += 1
    if ((comparisons & MERGE_CHECK_MASK) === 0 && nowMs() - sliceClock.lastYield >= SORT_TIME_SLICE_MS) {
      await yieldToMainThread()
      sliceClock.lastYield = nowMs()
      if (!isCurrent()) {
        return null
      }
    }
  }
  while (leftIndex < left.length) {
    merged[outIndex++] = left[leftIndex++]
  }
  while (rightIndex < right.length) {
    merged[outIndex++] = right[rightIndex++]
  }
  return merged
}

async function cooperativeStableSort<T, V>(
  entries: Array<SortEntry<T, V>>,
  compare: (left: V, right: V) => number,
  isCurrent: () => boolean,
  sliceClock: { lastYield: number }
): Promise<readonly DataGridRowKey[] | null> {
  if (entries.length <= 1) {
    return entries.map((entry) => entry.key)
  }
  // Small datasets sort in a single sub-millisecond pass without allocating merge buffers.
  if (entries.length <= SORT_CHUNK_SIZE) {
    entries.sort((left, right) => compareEntries(left, right, compare))
    return entries.map((entry) => entry.key)
  }
  let chunks: Array<Array<SortEntry<T, V>>> = []
  for (let offset = 0; offset < entries.length; offset += SORT_CHUNK_SIZE) {
    const chunk = entries.slice(offset, offset + SORT_CHUNK_SIZE)
    chunk.sort((left, right) => compareEntries(left, right, compare))
    chunks.push(chunk)
    if (nowMs() - sliceClock.lastYield >= SORT_TIME_SLICE_MS) {
      await yieldToMainThread()
      sliceClock.lastYield = nowMs()
      if (!isCurrent()) {
        return null
      }
    }
  }
  while (chunks.length > 1) {
    const mergedChunks: Array<Array<SortEntry<T, V>>> = []
    for (let index = 0; index < chunks.length; index += 2) {
      if (!chunks[index + 1]) {
        mergedChunks.push(chunks[index])
        continue
      }
      const merged = await mergeEntries(chunks[index], chunks[index + 1], compare, isCurrent, sliceClock)
      if (!merged) {
        return null
      }
      mergedChunks.push(merged)
      if (nowMs() - sliceClock.lastYield >= SORT_TIME_SLICE_MS) {
        await yieldToMainThread()
        sliceClock.lastYield = nowMs()
        if (!isCurrent()) {
          return null
        }
      }
    }
    chunks = mergedChunks
  }
  const finalChunk = chunks[0] || []
  const result = new Array<DataGridRowKey>(finalChunk.length)
  for (let i = 0; i < finalChunk.length; i += 1) {
    result[i] = finalChunk[i].key
  }
  return result
}

function isRowKey(value: unknown): value is DataGridRowKey {
  if (typeof value === 'string') {
    return value.length > 0
  }
  return typeof value === 'number' && Number.isFinite(value)
}

/** Return the declared business-key fields without inventing a transport key. */
export function dataGridRowKeyFields(rowKey: string | readonly string[]): string[] {
  return typeof rowKey === 'string' ? [rowKey] : rowKey.slice()
}

/**
 * Build a collision-free identity for browser indexes and DOM rows only.
 * API callers must submit `dataGridRowKeyRecord()` so business fields remain explicit.
 */
export function dataGridRowIdentity(
  row: Record<string, unknown>,
  rowKey: string | readonly string[]
): DataGridRowKey | undefined {
  if (typeof rowKey === 'string') {
    const value = row[rowKey]
    return isRowKey(value) ? value : undefined
  }
  const length = rowKey.length
  const typedValues = new Array<[string, DataGridRowKey]>(length)
  for (let i = 0; i < length; i += 1) {
    const value = row[rowKey[i]]
    if (!isRowKey(value)) {
      return undefined
    }
    typedValues[i] = [typeof value, value]
  }
  return encodeURIComponent(JSON.stringify(typedValues))
}

/** Extract real business-key fields for record and action requests. */
export function dataGridRowKeyRecord(
  row: Record<string, unknown>,
  rowKey: string | readonly string[]
): Record<string, DataGridRowKey> | null {
  const result: Record<string, DataGridRowKey> = {}
  if (typeof rowKey === 'string') {
    const value = row[rowKey]
    if (!isRowKey(value)) {
      return null
    }
    result[rowKey] = value
    return result
  }
  for (let i = 0; i < rowKey.length; i += 1) {
    const field = rowKey[i]
    const value = row[field]
    if (!isRowKey(value)) {
      return null
    }
    result[field] = value
  }
  return result
}

/**
 * Data-only storage for large grids. Rows live in one key index while sorting
 * replaces only the lightweight key order.
 */
export class DataGridRowStore<T extends object> {
  private readonly rowKey: Extract<keyof T, string> | Array<Extract<keyof T, string>>
  private readonly rowIndex = new Map<DataGridRowKey, T>()
  private rowOrder: DataGridRowKey[] = []
  private ingestOrder: DataGridRowKey[] = []
  private summaryRow: T | null = null
  private generation = 0

  constructor(options: DataGridRowStoreOptions<T>) {
    this.rowKey = options.rowKey
  }

  get summary(): T | null {
    return this.summaryRow
  }

  get size(): number {
    return this.rowIndex.size
  }

  setSummary(row: T | null): void {
    this.summaryRow = row
  }

  /** Append one response chunk atomically; invalid keys leave the existing store unchanged. */
  ingestChunk(rows: readonly T[]): void {
    const count = rows.length
    if (count === 0) {
      return
    }
    const pendingKeys = new Array<DataGridRowKey>(count)
    const chunkKeys = new Set<DataGridRowKey>()
    const singleKey = typeof this.rowKey === 'string' ? this.rowKey : null

    for (let rowIndex = 0; rowIndex < count; rowIndex += 1) {
      const row = rows[rowIndex] as Record<string, unknown>
      const value = singleKey !== null
        ? (isRowKey(row[singleKey]) ? (row[singleKey] as DataGridRowKey) : undefined)
        : dataGridRowIdentity(row, this.rowKey)
      if (!isRowKey(value)) {
        throw new DataGridRowStoreError({
          code: 'MISSING_ROW_KEY',
          rowKey: this.rowKey,
          rowIndex,
          message: `Row ${rowIndex} is missing a valid "${this.rowKey}" row key.`
        })
      }
      if (this.rowIndex.has(value) || chunkKeys.has(value)) {
        throw new DataGridRowStoreError({
          code: 'DUPLICATE_ROW_KEY',
          rowKey: this.rowKey,
          rowIndex,
          key: value,
          message: `Row ${rowIndex} has duplicate "${this.rowKey}" row key: ${String(value)}.`
        })
      }
      chunkKeys.add(value)
      pendingKeys[rowIndex] = value
    }

    // A data mutation invalidates sort work based on an older row snapshot.
    this.generation += 1
    for (let i = 0; i < count; i += 1) {
      const key = pendingKeys[i]
      this.rowIndex.set(key, rows[i])
      this.rowOrder.push(key)
      this.ingestOrder.push(key)
    }
  }

  getRow(key: DataGridRowKey | null | undefined): T | undefined {
    if (key === null || key === undefined) {
      return undefined
    }
    return this.rowIndex.get(key)
  }

  keys(): DataGridRowKey[] {
    return this.rowOrder.slice()
  }

  rows(): T[] {
    const length = this.rowOrder.length
    const result = new Array<T>(length)
    let outIndex = 0
    for (let i = 0; i < length; i += 1) {
      const row = this.rowIndex.get(this.rowOrder[i])
      if (row !== undefined) {
        result[outIndex++] = row
      }
    }
    if (outIndex !== length) {
      result.length = outIndex
    }
    return result
  }

  /** Build the display array (optional summary row + ordered detail rows) in a single pass. */
  toDisplayRows(summaryRow: T | null = this.summaryRow): T[] {
    const length = this.rowOrder.length
    const hasSummary = summaryRow !== null
    const result = new Array<T>(length + (hasSummary ? 1 : 0))
    let outIndex = 0
    if (hasSummary) {
      result[outIndex++] = summaryRow
    }
    for (let i = 0; i < length; i += 1) {
      const row = this.rowIndex.get(this.rowOrder[i])
      if (row !== undefined) {
        result[outIndex++] = row
      }
    }
    if (outIndex !== result.length) {
      result.length = outIndex
    }
    return result
  }

  /** Apply an in-place visitor to every ordered detail row without allocating an array copy. */
  forEachRow(visitor: (row: T, index: number) => void): void {
    let index = 0
    for (let i = 0; i < this.rowOrder.length; i += 1) {
      const row = this.rowIndex.get(this.rowOrder[i])
      if (row !== undefined) {
        visitor(row, index++)
      }
    }
  }

  /** Restore original response order without rebuilding or cloning row objects. */
  resetOrder(): void {
    this.generation += 1
    this.rowOrder = this.ingestOrder.slice()
  }

  /** Sort lightweight row keys cooperatively so large datasets do not monopolize the UI thread. */
  async sort(
    compare: RowComparator<T>,
    scheduler?: RowSortScheduler
  ): Promise<boolean> {
    const generation = ++this.generation
    const length = this.rowOrder.length
    const entries = new Array<SortEntry<T, T>>(length)
    for (let i = 0; i < length; i += 1) {
      const key = this.rowOrder[i]
      entries[i] = {
        key,
        position: i,
        value: this.rowIndex.get(key) as T
      }
    }

    const sliceClock = { lastYield: nowMs() }
    const sortTask = () => entries
      .slice()
      .sort((left, right) => compareEntries(left, right, compare))
      .map((entry) => entry.key)
    const nextOrder = scheduler
      ? await scheduler(sortTask)
      : await cooperativeStableSort(entries, compare, () => generation === this.generation, sliceClock)

    if (!nextOrder || generation !== this.generation) {
      return false
    }

    this.rowOrder = Array.from(nextOrder)
    return true
  }

  /** Precompute sort values once directly onto sort entries, then run cooperative stable sort. */
  async sortBy<V>(
    select: (row: T, index: number) => V,
    compare: (left: V, right: V) => number,
    scheduler?: RowSortScheduler
  ): Promise<boolean> {
    const generation = ++this.generation
    const length = this.rowOrder.length
    const entries = new Array<SortEntry<T, V>>(length)
    const sliceClock = { lastYield: nowMs() }

    for (let i = 0; i < length; i += 1) {
      const key = this.rowOrder[i]
      const row = this.rowIndex.get(key) as T
      entries[i] = {
        key,
        position: i,
        value: select(row, i)
      }
      if ((i & MERGE_CHECK_MASK) === MERGE_CHECK_MASK && nowMs() - sliceClock.lastYield >= SORT_TIME_SLICE_MS) {
        await yieldToMainThread()
        sliceClock.lastYield = nowMs()
        if (generation !== this.generation) {
          return false
        }
      }
    }

    const sortTask = () => entries
      .slice()
      .sort((left, right) => compareEntries(left, right, compare))
      .map((entry) => entry.key)
    const nextOrder = scheduler
      ? await scheduler(sortTask)
      : await cooperativeStableSort(entries, compare, () => generation === this.generation, sliceClock)

    if (!nextOrder || generation !== this.generation) {
      return false
    }

    this.rowOrder = Array.from(nextOrder)
    return true
  }

  /** Invalidate pending sorts and release all retained row data. */
  dispose(): void {
    this.generation += 1
    this.summaryRow = null
    this.rowOrder = []
    this.ingestOrder = []
    this.rowIndex.clear()
  }
}
