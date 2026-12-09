/**
 * Session-scoped Stale-While-Revalidate (SWR) cache for compiled page schemas.
 *
 * Isolates entries by authenticated subject, session revision, frontend asset version,
 * and schema API path so refreshes can paint the search bar and table frame immediately
 * and issue `/data` in parallel with background `/schema` revalidation.
 */
import type { FlowDeskPageSchema } from '../schema/types'
import { readFlowDeskBootstrap } from '../bootstrap'

export interface PageSchemaCacheScope {
  subjectCacheKey: string
  sessionRevision: string
  assetVersion: string
}

export interface CachedPageSchemaHit {
  schema: FlowDeskPageSchema
  serialized: string
  cachedAt: number
}

interface StoredSchemaEnvelope {
  cachedAt: number
  schema: FlowDeskPageSchema
}

const STORAGE_PREFIX = 'fd:schema-swr:v1:'
const INDEX_STORAGE_KEY = 'fd:schema-swr:v1:__index__'
const DEFAULT_TTL_MS = 5 * 60 * 1000
const MAX_CACHED_ENTRIES = 12
const MAX_SESSION_STORAGE_ENTRY_CHARS = 512 * 1024

const memoryCache = new Map<string, CachedPageSchemaHit>()

function sanitizeSegment(value: string | undefined, fallback: string): string {
  const normalized = String(value || '').trim()
  return normalized || fallback
}

function readAssetVersion(): string {
  if (typeof document === 'undefined') {
    return '0'
  }
  const attr = document.getElementById('flowdesk-bootstrap')?.getAttribute('data-asset-version')
  return sanitizeSegment(attr || undefined, '0')
}

/** Resolve the current cache isolation scope from bootstrap user and asset metadata. */
export function resolvePageSchemaCacheScope(subjectCacheKey?: string): PageSchemaCacheScope {
  const bootstrap = readFlowDeskBootstrap()
  return {
    subjectCacheKey: sanitizeSegment(subjectCacheKey || bootstrap.user?.subjectCacheKey, 'anonymous'),
    sessionRevision: sanitizeSegment(bootstrap.user?.sessionRevision, '0'),
    assetVersion: readAssetVersion()
  }
}

/** Build a deterministic cache key isolating subject, session revision, asset build, and endpoint. */
export function buildPageSchemaCacheKey(scope: PageSchemaCacheScope, schemaApi: string): string {
  const api = String(schemaApi || '').trim()
  if (!api) {
    return ''
  }
  return [
    STORAGE_PREFIX,
    sanitizeSegment(scope.subjectCacheKey, 'anonymous'),
    '|',
    sanitizeSegment(scope.sessionRevision, '0'),
    '|',
    sanitizeSegment(scope.assetVersion, '0'),
    '|',
    api
  ].join('')
}

function safeSessionStorage(): Storage | null {
  try {
    return typeof sessionStorage !== 'undefined' ? sessionStorage : null
  } catch {
    return null
  }
}

function readStorageIndex(storage: Storage): string[] {
  try {
    const raw = storage.getItem(INDEX_STORAGE_KEY)
    const parsed = raw ? JSON.parse(raw) : []
    return Array.isArray(parsed) ? parsed.filter((item): item is string => typeof item === 'string') : []
  } catch {
    return []
  }
}

function writeStorageIndex(storage: Storage, keys: string[]) {
  try {
    storage.setItem(INDEX_STORAGE_KEY, JSON.stringify(keys))
  } catch {
    // Ignore storage quota errors on index bookkeeping.
  }
}

function evictMemoryOverflow() {
  while (memoryCache.size > MAX_CACHED_ENTRIES) {
    const oldestKey = memoryCache.keys().next().value
    if (!oldestKey) {
      break
    }
    memoryCache.delete(oldestKey)
  }
}

function cloneSchema(schema: FlowDeskPageSchema): FlowDeskPageSchema {
  return JSON.parse(JSON.stringify(schema)) as FlowDeskPageSchema
}

/** Read a fresh cached page schema from memory or sessionStorage; returns null on miss or expiry. */
export function readCachedPageSchema(
  scope: PageSchemaCacheScope,
  schemaApi: string,
  options: { now?: number; ttlMs?: number } = {}
): CachedPageSchemaHit | null {
  const key = buildPageSchemaCacheKey(scope, schemaApi)
  if (!key) {
    return null
  }
  const now = options.now ?? Date.now()
  const ttlMs = options.ttlMs ?? DEFAULT_TTL_MS

  const mem = memoryCache.get(key)
  if (mem) {
    if (now - mem.cachedAt <= ttlMs) {
      // Refresh LRU position on hit.
      memoryCache.delete(key)
      memoryCache.set(key, mem)
      return {
        schema: cloneSchema(mem.schema),
        serialized: mem.serialized,
        cachedAt: mem.cachedAt
      }
    }
    memoryCache.delete(key)
  }

  const storage = safeSessionStorage()
  if (!storage) {
    return null
  }
  try {
    const raw = storage.getItem(key)
    if (!raw) {
      return null
    }
    const envelope = JSON.parse(raw) as Partial<StoredSchemaEnvelope>
    if (
      !envelope
      || typeof envelope.cachedAt !== 'number'
      || !envelope.schema
      || typeof envelope.schema !== 'object'
    ) {
      storage.removeItem(key)
      return null
    }
    if (now - envelope.cachedAt > ttlMs) {
      storage.removeItem(key)
      return null
    }
    const serialized = JSON.stringify(envelope.schema)
    const hit: CachedPageSchemaHit = {
      schema: envelope.schema,
      serialized,
      cachedAt: envelope.cachedAt
    }
    memoryCache.set(key, hit)
    evictMemoryOverflow()
    return {
      schema: cloneSchema(hit.schema),
      serialized,
      cachedAt: hit.cachedAt
    }
  } catch {
    return null
  }
}

/** Persist a compiled page schema into memory and bounded sessionStorage for instant SWR reloads. */
export function writeCachedPageSchema(
  scope: PageSchemaCacheScope,
  schemaApi: string,
  schema: FlowDeskPageSchema,
  options: { now?: number } = {}
): string {
  const key = buildPageSchemaCacheKey(scope, schemaApi)
  const serialized = JSON.stringify(schema)
  if (!key) {
    return serialized
  }
  const now = options.now ?? Date.now()
  const snapshot = JSON.parse(serialized) as FlowDeskPageSchema
  memoryCache.delete(key)
  memoryCache.set(key, {
    schema: snapshot,
    serialized,
    cachedAt: now
  })
  evictMemoryOverflow()

  const storage = safeSessionStorage()
  if (!storage || serialized.length > MAX_SESSION_STORAGE_ENTRY_CHARS) {
    return serialized
  }
  const payload = JSON.stringify({
    cachedAt: now,
    schema: snapshot
  } satisfies StoredSchemaEnvelope)
  const index = readStorageIndex(storage).filter((existing) => existing !== key)
  index.push(key)
  while (index.length > MAX_CACHED_ENTRIES) {
    const evicted = index.shift()
    if (evicted) {
      try {
        storage.removeItem(evicted)
      } catch {
        // Ignore storage removal errors.
      }
    }
  }
  try {
    storage.setItem(key, payload)
    writeStorageIndex(storage, index)
  } catch {
    // On quota exhaustion, evict oldest cached schemas once and retry; never break runtime flow.
    while (index.length > 1) {
      const evicted = index.shift()
      if (evicted) {
        try {
          storage.removeItem(evicted)
        } catch {
          // Ignore storage removal errors.
        }
      }
      try {
        storage.setItem(key, payload)
        writeStorageIndex(storage, index)
        return serialized
      } catch {
        // Continue evicting until space frees or only current entry remains.
      }
    }
  }
  return serialized
}

type SchemaInvalidationListener = (schemaApi: string) => void

const invalidationListeners = new Set<SchemaInvalidationListener>()

/** Subscribe to schema invalidation notifications (e.g. when formExt mutates a resource's schema). */
export function onPageSchemaInvalidated(listener: SchemaInvalidationListener): () => void {
  invalidationListeners.add(listener)
  return () => {
    invalidationListeners.delete(listener)
  }
}

/** Remove one cached page schema entry (used when a page explicitly invalidates its schema). */
export function invalidateCachedPageSchema(scope: PageSchemaCacheScope, schemaApi: string) {
  const key = buildPageSchemaCacheKey(scope, schemaApi)
  if (!key) {
    return
  }
  memoryCache.delete(key)
  const storage = safeSessionStorage()
  if (!storage) {
    return
  }
  try {
    storage.removeItem(key)
    writeStorageIndex(storage, readStorageIndex(storage).filter((item) => item !== key))
  } catch {
    // Ignore storage removal errors.
  }
}

/**
 * Invalidate every cached scope entry matching `schemaApi` and notify active pages.
 *
 * Called after `formExt` saves, imports, reorders, or toggles a field so already-open
 * business tabs refresh their form/table schema without requiring a full browser reload.
 */
export function invalidateCachedPageSchemaByApi(schemaApi: string) {
  const normalizedApi = String(schemaApi || '').trim()
  if (!normalizedApi) {
    return
  }
  const suffix = `|${normalizedApi}`
  for (const key of Array.from(memoryCache.keys())) {
    if (key.endsWith(suffix)) {
      memoryCache.delete(key)
    }
  }
  const storage = safeSessionStorage()
  if (storage) {
    try {
      const index = readStorageIndex(storage)
      const kept: string[] = []
      for (const key of index) {
        if (key.endsWith(suffix)) {
          storage.removeItem(key)
        } else {
          kept.push(key)
        }
      }
      writeStorageIndex(storage, kept)
    } catch {
      // Ignore storage removal errors.
    }
  }
  invalidationListeners.forEach((listener) => {
    try {
      listener(normalizedApi)
    } catch {
      // Isolate subscriber errors so all tabs receive invalidation.
    }
  })
}

/** Clear all SWR cached page schemas in memory and sessionStorage (primarily for tests/logout). */
export function clearPageSchemaCache() {
  memoryCache.clear()
  const storage = safeSessionStorage()
  if (!storage) {
    return
  }
  try {
    for (const key of readStorageIndex(storage)) {
      storage.removeItem(key)
    }
    storage.removeItem(INDEX_STORAGE_KEY)
  } catch {
    // Ignore storage cleanup errors.
  }
}
