/** One bounded page returned by a remote option data source. */
export interface OptionDataChunk<T> {
  items?: T[]
  hasMore?: boolean
  nextCursor?: string | number | null
}

/** Subject/dependency snapshot and abort signal passed to each chunk request. */
export interface OptionChunkRequest {
  subject: string
  dependencies: Record<string, unknown>
  cursor?: string
  signal: AbortSignal
}

/** Chunked option source with optional caller-defined safety limits. */
export interface OptionDataSource<T> {
  key: string
  fetchChunk: (request: OptionChunkRequest) => Promise<OptionDataChunk<T>>
  ttlMs?: number
  maxChunks?: number
  /** Stop after the named chunk and expose the continuation instead of failing. */
  stopAfterChunks?: number
  maxItems?: number
}

/** One complete option load, including incremental progress callbacks. */
export interface OptionDataLoadRequest<T> {
  subject: string
  source: OptionDataSource<T>
  dependencies?: Record<string, unknown>
  force?: boolean
  /**
   * Keep the assembled result in memory. Streaming callers that consume chunks
   * into their own index can disable it to avoid retaining a second full copy.
   */
  collectItems?: boolean
  onChunk?: (chunk: Required<Pick<OptionDataChunk<T>, 'items'>> & Omit<OptionDataChunk<T>, 'items'>, progress: {
    chunkIndex: number
    totalItems: number
  }) => void
}

/** Complete option result assembled from one or more chunks. */
export interface OptionDataResult<T> {
  items: T[]
  chunks: number
  fromCache: boolean
  /** Present only when a bounded source stopped before the server reported completion. */
  hasMore?: boolean
  nextCursor?: string | null
}

type RuntimeEntry<T> = {
  subject: string
  generation: number
  controller?: AbortController
  pending?: Promise<OptionDataResult<T>>
  cached?: {
    value: OptionDataResult<T>
    expiresAt: number
  }
}

/** Stable option-runtime failure used for limits, invalid JSON and stale responses. */
export class OptionDataRuntimeError extends Error {
  code: string

  constructor(code: string, message: string) {
    super(message)
    this.name = 'OptionDataRuntimeError'
    this.code = code
  }
}

/** Global fallback settings; exhaustive loading is unbounded unless a caller opts into limits. */
export interface OptionDataRuntimeOptions {
  defaultTtlMs?: number
  defaultMaxChunks?: number
  defaultMaxItems?: number
  now?: () => number
  disableRemote?: () => boolean
}

function positiveFiniteInteger(value: number | undefined, fallback: number) {
  return typeof value === 'number' && Number.isFinite(value) && value >= 1
    ? Math.floor(value)
    : fallback
}

function nonNegativeFiniteNumber(value: number | undefined, fallback: number) {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0
    ? value
    : fallback
}

function cloneJsonValue(
  value: unknown,
  code: string,
  path: string,
  ancestors = new WeakSet<object>(),
  omitUndefinedProperties = false
): unknown {
  if (value === null || typeof value === 'string' || typeof value === 'boolean') {
    return value
  }
  if (typeof value === 'number') {
    if (Number.isFinite(value)) {
      return value
    }
    throw new OptionDataRuntimeError(code, `${path} must contain only finite JSON numbers.`)
  }
  if (typeof value !== 'object') {
    throw new OptionDataRuntimeError(code, `${path} must contain only JSON values.`)
  }
  if (ancestors.has(value)) {
    throw new OptionDataRuntimeError(code, `${path} must not contain cyclic values.`)
  }
  ancestors.add(value)
  try {
    if (Array.isArray(value)) {
      return value.map((item, index) => cloneJsonValue(item, code, `${path}[${index}]`, ancestors, omitUndefinedProperties))
    }
    const prototype = Object.getPrototypeOf(value)
    if (prototype !== Object.prototype && prototype !== null) {
      throw new OptionDataRuntimeError(code, `${path} must contain only plain JSON objects.`)
    }
    return Object.keys(value as Record<string, unknown>).sort().reduce<Record<string, unknown>>((result, key) => {
      const child = (value as Record<string, unknown>)[key]
      if (omitUndefinedProperties && child === undefined) {
        return result
      }
      result[key] = cloneJsonValue(child, code, `${path}.${key}`, ancestors, omitUndefinedProperties)
      return result
    }, {})
  } finally {
    ancestors.delete(value)
  }
}

function snapshotDependencies(dependencies: Record<string, unknown>) {
  return cloneJsonValue(dependencies, 'OPTION_DEPENDENCIES_INVALID', 'Option dependencies') as Record<string, unknown>
}

function cloneItems<T>(items: T[]) {
  return cloneJsonValue(items, 'OPTION_ITEMS_INVALID', 'Option items', new WeakSet<object>(), true) as T[]
}

function requestKey(subject: string, sourceKey: string, dependencies: Record<string, unknown>) {
  return JSON.stringify([subject, sourceKey, dependencies])
}

/**
 * Subject-scoped option loader with request deduplication, chunk assembly and TTL caching.
 * Dependency values are snapshotted as JSON so later form mutations cannot alter an in-flight key.
 */
export class OptionDataRuntime {
  private entries = new Map<string, RuntimeEntry<unknown>>()
  private readonly defaultTtlMs: number
  private readonly defaultMaxChunks: number
  private readonly defaultMaxItems: number
  private readonly now: () => number
  private readonly disableRemote?: () => boolean

  constructor(options: OptionDataRuntimeOptions = {}) {
    this.defaultTtlMs = nonNegativeFiniteNumber(options.defaultTtlMs, 300_000)
    this.defaultMaxChunks = positiveFiniteInteger(options.defaultMaxChunks, Number.POSITIVE_INFINITY)
    this.defaultMaxItems = positiveFiniteInteger(options.defaultMaxItems, Number.POSITIVE_INFINITY)
    this.now = options.now || Date.now
    this.disableRemote = options.disableRemote
  }

  /** Whether this runtime operates in an offline sandbox where remote fetches are suppressed. */
  isRemoteDisabled(): boolean {
    return this.disableRemote?.() === true
  }

  /** Load all chunks once; force reload aborts the prior generation and stale responses are rejected. */
  load<T>(request: OptionDataLoadRequest<T>): Promise<OptionDataResult<T>> {
    if (this.isRemoteDisabled()) {
      return Promise.resolve({ items: [], chunks: 0, fromCache: true })
    }
    const dependencies = snapshotDependencies(request.dependencies || {})
    this.pruneExpiredEntries(this.now())
    const key = requestKey(request.subject, request.source.key, dependencies)
    const existing = this.entries.get(key) as RuntimeEntry<T> | undefined
    if (!request.force && existing?.pending) {
      return existing.pending
    }
    if (existing?.cached && existing.cached.expiresAt <= this.now()) {
      delete existing.cached
    }
    if (!request.force && existing?.cached) {
      return Promise.resolve({ ...existing.cached.value, items: cloneItems(existing.cached.value.items), fromCache: true })
    }

    const entry: RuntimeEntry<T> = existing || { subject: request.subject, generation: 0 }
    if (request.force && entry.controller) {
      entry.controller.abort()
    }
    const generation = ++entry.generation
    const controller = new AbortController()
    entry.controller = controller
    const pending = (async () => {
      const items: T[] = []
      const collectItems = request.collectItems !== false
      let totalItemCount = 0
      const seenCursors = new Set<string>([''])
      const maxChunks = positiveFiniteInteger(request.source.maxChunks, this.defaultMaxChunks)
      const stopAfterChunks = positiveFiniteInteger(request.source.stopAfterChunks, 0)
      const maxItems = positiveFiniteInteger(request.source.maxItems, this.defaultMaxItems)
      let cursor: string | undefined
      let chunks = 0
      let stopped = false
      let nextCursor: string | null = null
      while (true) {
        const chunk = await request.source.fetchChunk({
          subject: request.subject,
          dependencies,
          ...(cursor === undefined ? {} : { cursor }),
          signal: controller.signal
        })
        if (this.entries.get(key) !== entry || entry.generation !== generation) {
          throw new OptionDataRuntimeError('OPTION_REQUEST_STALE', 'Option data response belongs to a stale request generation.')
        }
        chunks += 1
        const chunkItems = Array.isArray(chunk.items) ? cloneItems(chunk.items) : []
        totalItemCount += chunkItems.length
        if (totalItemCount > maxItems) {
          throw new OptionDataRuntimeError('OPTION_MAX_ITEMS', `Option data source exceeded the ${maxItems} item limit.`)
        }
        if (collectItems) {
          chunkItems.forEach((item) => items.push(item))
        }
        request.onChunk?.({
          // The non-collected streaming path deliberately hands over its one
          // normalized copy; cloning it again would double the retained data.
          items: collectItems ? cloneItems(chunkItems) : chunkItems,
          hasMore: chunk.hasMore,
          nextCursor: chunk.nextCursor
        }, {
          chunkIndex: chunks,
          totalItems: totalItemCount
        })
        if (chunk.hasMore !== true) {
          break
        }
        if (chunks >= maxChunks) {
          throw new OptionDataRuntimeError('OPTION_MAX_CHUNKS', `Option data source exceeded the ${maxChunks} chunk limit.`)
        }
        const chunkCursor = chunk.nextCursor === undefined || chunk.nextCursor === null
          ? ''
          : String(chunk.nextCursor)
        if (seenCursors.has(chunkCursor)) {
          throw new OptionDataRuntimeError('OPTION_CURSOR_STALLED', 'Option data source repeated a chunk cursor.')
        }
        seenCursors.add(chunkCursor)
        cursor = chunkCursor
        nextCursor = chunkCursor
        if (stopAfterChunks > 0 && chunks >= stopAfterChunks) {
          stopped = true
          break
        }
      }
      const value = {
        items: collectItems ? items : [],
        chunks,
        fromCache: false,
        ...(stopped ? { hasMore: true, nextCursor: nextCursor || null } : {})
      }
      const ttlMs = nonNegativeFiniteNumber(request.source.ttlMs, this.defaultTtlMs)
      if (ttlMs > 0) {
        entry.cached = {
          value: { ...value, items: cloneItems(value.items) },
          expiresAt: this.now() + ttlMs
        }
      } else {
        delete entry.cached
      }
      return value
    })().finally(() => {
      const current = this.entries.get(key)
      if (current === entry && entry.generation === generation) {
        delete entry.pending
        delete entry.controller
        if (!entry.cached || entry.cached.expiresAt <= this.now()) {
          delete entry.cached
          this.entries.delete(key)
        }
      }
    })
    entry.pending = pending
    this.entries.set(key, entry as RuntimeEntry<unknown>)
    return pending
  }

  /** Abort the matching in-flight load while preserving a still-valid cached result. */
  abort<T>(request: Pick<OptionDataLoadRequest<T>, 'subject' | 'source' | 'dependencies'>) {
    const dependencies = snapshotDependencies(request.dependencies || {})
    const key = requestKey(request.subject, request.source.key, dependencies)
    const entry = this.entries.get(key)
    if (!entry?.pending || !entry.controller) {
      return false
    }
    entry.generation += 1
    entry.controller.abort()
    delete entry.pending
    delete entry.controller
    if (!entry.cached || entry.cached.expiresAt <= this.now()) {
      delete entry.cached
      this.entries.delete(key)
    }
    return true
  }

  /** Remove all pending/cached option state when the authenticated subject changes. */
  disposeSubject(subject: string) {
    let disposed = 0
    this.entries.forEach((entry, key) => {
      if (entry.subject !== subject) {
        return
      }
      this.disposeEntry(entry)
      this.entries.delete(key)
      disposed += 1
    })
    return disposed
  }

  /** Abort and clear every option source owned by this runtime instance. */
  disposeAll() {
    const disposed = this.entries.size
    this.entries.forEach((entry) => this.disposeEntry(entry))
    this.entries.clear()
    return disposed
  }

  private disposeEntry(entry: RuntimeEntry<unknown>) {
    entry.generation += 1
    entry.controller?.abort()
    delete entry.pending
    delete entry.controller
    delete entry.cached
  }

  private pruneExpiredEntries(now: number) {
    this.entries.forEach((entry, key) => {
      if (!entry.pending && entry.cached && entry.cached.expiresAt <= now) {
        this.entries.delete(key)
      }
    })
  }
}
