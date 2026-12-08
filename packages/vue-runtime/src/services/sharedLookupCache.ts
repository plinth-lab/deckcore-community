import type { FlowDeskOption } from '../schema/types'
import { requestNdjson } from './http'
import {
  createCascadingOptionIndexBuilder,
  type CascadingOptionIndex,
  type CascadingOptionLevel,
  type CascadingOptionRow
} from './cascadingOptions'
import { decodeSharedLookupDictionaryFrame } from './sharedLookupWire'
import { yieldToMainThread } from './yieldToMainThread'

interface CachedSharedLookupEntry {
  subjectKey: string
  index: CascadingOptionIndex
  fetchedAt: number
}

interface PendingSharedLookupEntry {
  subjectKey: string
  promise: Promise<CascadingOptionIndex>
  abortController: AbortController
  refCount: number
}

const SHARED_LOOKUP_CACHE_TTL_MS = 10 * 60 * 1000
const SHARED_LOOKUP_CACHE_MAX_ENTRIES = 4

const completedCache = new Map<string, CachedSharedLookupEntry>()
const pendingLoads = new Map<string, PendingSharedLookupEntry>()

export function buildSharedLookupCacheKey(
  subjectKey: string,
  sessionRevision: string,
  sourceKey: string,
  levels: CascadingOptionLevel[]
): string {
  const levelsKey = levels
    .map((level) => `${level.level}:${level.fieldKey}`)
    .sort()
    .join('|')
  return `${subjectKey}|${sessionRevision}|${sourceKey}|${levelsKey}`
}

export function getCachedSharedLookupIndex(cacheKey: string, now = Date.now()): CascadingOptionIndex | null {
  const entry = completedCache.get(cacheKey)
  if (!entry) {
    return null
  }
  if (now - entry.fetchedAt > SHARED_LOOKUP_CACHE_TTL_MS || now < entry.fetchedAt) {
    completedCache.delete(cacheKey)
    return null
  }
  // Refresh LRU order on hit.
  completedCache.delete(cacheKey)
  completedCache.set(cacheKey, entry)
  return entry.index
}

function storeCompletedSharedLookupIndex(
  cacheKey: string,
  subjectKey: string,
  index: CascadingOptionIndex,
  now = Date.now()
) {
  if (completedCache.has(cacheKey)) {
    completedCache.delete(cacheKey)
  } else if (completedCache.size >= SHARED_LOOKUP_CACHE_MAX_ENTRIES) {
    const oldestKey = completedCache.keys().next().value
    if (oldestKey !== undefined) {
      completedCache.delete(oldestKey)
    }
  }
  completedCache.set(cacheKey, {
    subjectKey,
    index,
    fetchedAt: now
  })
}

export function clearSharedLookupCacheForSubject(subjectKey?: string) {
  if (!subjectKey) {
    return
  }
  completedCache.forEach((entry, key) => {
    if (entry.subjectKey === subjectKey) {
      completedCache.delete(key)
    }
  })
  pendingLoads.forEach((entry, key) => {
    if (entry.subjectKey === subjectKey) {
      entry.abortController.abort()
      pendingLoads.delete(key)
    }
  })
}

export function clearAllSharedLookupCache() {
  completedCache.clear()
  pendingLoads.forEach((entry) => {
    entry.abortController.abort()
  })
  pendingLoads.clear()
}

export interface LoadSharedLookupCachedOptions {
  cacheKey: string
  subjectKey: string
  api: string
  levels: CascadingOptionLevel[]
  normalizeLegacyRows: (
    rows: unknown[],
    columns: string[],
    encoding?: string,
    displayOptions?: Record<string, string>
  ) => CascadingOptionRow[]
  signal?: AbortSignal
}

/**
 * Fetch and stream-index a shared lookup snapshot once per subject+source across all tabs.
 *
 * - Reuses the completed in-memory index on tab close/reopen or sibling reports.
 * - Deduplicates concurrent in-flight streams when multiple tabs share one lookup source.
 * - Uses cross-frame option interning and streaming index construction so raw 100k+ row
 *   objects and dedup key strings are never retained on the V8 heap.
 */
export function loadSharedLookupCached(options: LoadSharedLookupCachedOptions): Promise<CascadingOptionIndex> {
  const { cacheKey, subjectKey, api, levels, normalizeLegacyRows, signal } = options
  const cached = getCachedSharedLookupIndex(cacheKey)
  if (cached) {
    return Promise.resolve(cached)
  }

  let pending = pendingLoads.get(cacheKey)
  if (!pending) {
    const abortController = new AbortController()
    const promise = (async () => {
      type SharedLookupFrame =
        | { type: 'meta'; ret: number; msg?: string; content?: { columns?: string[]; displayOptions?: Record<string, string> } }
        | { type: 'rows'; encoding?: string; columns?: string[]; nodes?: unknown; rows?: unknown[] }
        | { type: 'done' }

      let columns: string[] = []
      let displayOptions: Record<string, string> = {}
      const internPool = new Map<string, Map<string, FlowDeskOption>>()
      const builder = createCascadingOptionIndexBuilder(levels)
      let completed = false

      await requestNdjson<SharedLookupFrame>(api, {
        params: { stream: 2, chunkSize: 1000 },
        signal: abortController.signal
      }, async (frame) => {
        if (frame.type === 'meta') {
          if (frame.ret !== 1) {
            throw new Error(frame.msg || '加载搜索选项失败')
          }
          columns = frame.content?.columns || columns
          displayOptions = frame.content?.displayOptions || displayOptions
        } else if (frame.type === 'rows') {
          if (Array.isArray(frame.columns) && frame.columns.length) {
            columns = frame.columns
          }
          const incomingRows = frame.encoding === 'dictionary-v1'
            ? decodeSharedLookupDictionaryFrame(columns, displayOptions, frame.nodes, frame.rows, internPool)
            : normalizeLegacyRows(frame.rows || [], columns, frame.encoding, displayOptions)
          builder.ingest(incomingRows)
          await yieldToMainThread()
        } else if (frame.type === 'done') {
          completed = true
        }
      })

      if (!completed) {
        throw new Error('选项分片响应未完整结束')
      }
      internPool.clear()
      const index = builder.finalize()
      storeCompletedSharedLookupIndex(cacheKey, subjectKey, index)
      return index
    })().finally(() => {
      if (pendingLoads.get(cacheKey)?.promise === promise) {
        pendingLoads.delete(cacheKey)
      }
    })

    pending = {
      subjectKey,
      promise,
      abortController,
      refCount: 0
    }
    pendingLoads.set(cacheKey, pending)
  }

  pending.refCount += 1
  const activePending = pending

  if (!signal) {
    return activePending.promise.finally(() => {
      activePending.refCount = Math.max(0, activePending.refCount - 1)
    })
  }

  return new Promise<CascadingOptionIndex>((resolve, reject) => {
    let settled = false
    const release = () => {
      activePending.refCount = Math.max(0, activePending.refCount - 1)
      if (activePending.refCount === 0 && pendingLoads.get(cacheKey) === activePending) {
        activePending.abortController.abort()
        pendingLoads.delete(cacheKey)
      }
    }
    const onAbort = () => {
      if (settled) return
      settled = true
      release()
      reject(new DOMException('The operation was aborted.', 'AbortError'))
    }
    if (signal.aborted) {
      onAbort()
      return
    }
    signal.addEventListener('abort', onAbort, { once: true })
    activePending.promise.then(
      (index) => {
        if (settled) return
        settled = true
        signal.removeEventListener('abort', onAbort)
        activePending.refCount = Math.max(0, activePending.refCount - 1)
        resolve(index)
      },
      (err) => {
        if (settled) return
        settled = true
        signal.removeEventListener('abort', onAbort)
        activePending.refCount = Math.max(0, activePending.refCount - 1)
        reject(err)
      }
    )
  })
}
