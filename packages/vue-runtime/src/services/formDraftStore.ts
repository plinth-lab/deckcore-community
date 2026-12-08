/** Versioned local form drafts with bounded LRU retention and a resilient in-memory fallback. */

/** Minimal synchronous storage surface; pass null to deliberately disable persistence. */
export interface FormDraftStorage {
  getItem(key: string): string | null
  setItem(key: string, value: string): void
}

/** Configure persistence and retention without depending on browser globals during SSR. */
export interface FormDraftStoreOptions {
  storage?: FormDraftStorage | null
  ttlMs?: number
  maxEntries?: number
}

/** Stored snapshots are JSON objects; timestamps are epoch milliseconds. */
export interface FormDraft {
  key: string
  values: Record<string, unknown>
  meta: Record<string, unknown>
  updatedAt: number
  accessedAt: number
}

const STORAGE_KEY = 'flowdesk.form-drafts.v1'
const DEFAULT_TTL = 7 * 24 * 60 * 60 * 1000
const DEFAULT_LIMIT = 30

function isRecord(value: unknown): value is Record<string, unknown> {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return false
  const prototype = Object.getPrototypeOf(value)
  return prototype === Object.prototype || prototype === null
}

function isJsonValue(value: unknown, ancestors = new Set<object>()): boolean {
  if (value === null || typeof value === 'string' || typeof value === 'boolean') return true
  if (typeof value === 'number') return Number.isFinite(value)
  if (typeof value !== 'object' || ancestors.has(value)) return false
  if (!Array.isArray(value) && !isRecord(value)) return false
  ancestors.add(value)
  const valid = (Array.isArray(value) ? Array.from(value) : Object.values(value))
    .every((entry) => isJsonValue(entry, ancestors))
  ancestors.delete(value)
  return valid
}

function clone<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

function browserStorage(): FormDraftStorage | null {
  try {
    return typeof window === 'undefined' ? null : window.localStorage
  } catch {
    // Access itself can throw in private/blocked browsing contexts.
    return null
  }
}

function validDraft(value: unknown, now: number, ttlMs: number): value is FormDraft {
  if (!isRecord(value)) return false
  return typeof value.key === 'string' && value.key.length > 0
    && isRecord(value.values) && isJsonValue(value.values)
    && isRecord(value.meta) && isJsonValue(value.meta)
    && typeof value.updatedAt === 'number' && Number.isFinite(value.updatedAt)
    && typeof value.accessedAt === 'number' && Number.isFinite(value.accessedAt)
    && value.updatedAt >= 0 && value.updatedAt <= now
    && value.accessedAt >= value.updatedAt && value.accessedAt <= now
    && now - value.updatedAt < ttlMs
}

/** Encode route and record separately, preserving ID 0 and distinguishing new records from edits. */
export function buildFormDraftKey(route: string, recordId?: string | number | null): string {
  const record = recordId === null || recordId === undefined
    ? 'new'
    : `record:${encodeURIComponent(String(recordId))}`
  return `flowdesk:draft:${encodeURIComponent(route)}:${record}`
}

/**
 * Create an isolated draft store. Loads refresh LRU order, never the save-time TTL.
 * Invalid JSON snapshots return null on save. Storage failures retain usable local state.
 */
export function createFormDraftStore(options: FormDraftStoreOptions = {}) {
  const storage = options.storage === undefined ? browserStorage() : options.storage
  const ttlMs = Number.isFinite(options.ttlMs) && (options.ttlMs ?? 0) > 0
    ? options.ttlMs as number
    : DEFAULT_TTL
  const maxEntries = Number.isFinite(options.maxEntries) && (options.maxEntries ?? 0) >= 1
    ? Math.floor(options.maxEntries as number)
    : DEFAULT_LIMIT
  // Array order is the LRU tie-breaker when multiple operations share a millisecond.
  let drafts: FormDraft[] = []
  try {
    const raw = storage?.getItem(STORAGE_KEY)
    const envelope: unknown = raw ? JSON.parse(raw) : null
    if (isRecord(envelope) && envelope.version === 1 && Array.isArray(envelope.drafts)) {
      const now = Date.now()
      const unique = new Map<string, FormDraft>()
      for (const draft of envelope.drafts) {
        if (validDraft(draft, now, ttlMs)) {
          unique.delete(draft.key)
          unique.set(draft.key, draft)
        }
      }
      drafts = [...unique.values()].slice(-maxEntries)
    }
  } catch {
    // Corrupt JSON, denied reads and storage getters must never prevent form editing.
    drafts = []
  }

  function persist() {
    try {
      storage?.setItem(STORAGE_KEY, JSON.stringify({ version: 1, drafts }))
    } catch {
      // Quota exhaustion keeps the latest draft in memory instead of failing the form.
    }
  }

  function prune() {
    const now = Date.now()
    const retained = drafts.filter((draft) => validDraft(draft, now, ttlMs)).slice(-maxEntries)
    if (retained.length !== drafts.length) {
      drafts = retained
      persist()
    }
  }

  /** Save an isolated JSON snapshot, replacing the same key and evicting least-recently-used entries. */
  function saveDraft(
    key: string,
    values: Record<string, unknown>,
    meta: Record<string, unknown> = {}
  ): FormDraft | null {
    try {
      if (!key || !isRecord(values) || !isRecord(meta) || !isJsonValue(values) || !isJsonValue(meta)) {
        return null
      }
      const now = Date.now()
      const draft: FormDraft = { key, values: clone(values), meta: clone(meta), updatedAt: now, accessedAt: now }
      prune()
      drafts = drafts.filter((entry) => entry.key !== key)
      drafts.push(draft)
      drafts = drafts.slice(-maxEntries)
      persist()
      return clone(draft)
    } catch {
      return null
    }
  }

  /** Load a detached snapshot and make it most recently used; expired drafts return null. */
  function loadDraft(key: string): FormDraft | null {
    prune()
    const index = drafts.findIndex((draft) => draft.key === key)
    if (index < 0) return null
    const [draft] = drafts.splice(index, 1)
    draft.accessedAt = Date.now()
    drafts.push(draft)
    persist()
    return clone(draft)
  }

  /** Remove only the requested key, leaving other forms and unrelated storage untouched. */
  function clearDraft(key: string): void {
    drafts = drafts.filter((draft) => draft.key !== key)
    persist()
  }

  /** Return detached, unexpired snapshots, most recently used first, without touching recency. */
  function listDrafts(): FormDraft[] {
    prune()
    return clone([...drafts].reverse())
  }

  return { saveDraft, loadDraft, clearDraft, listDrafts, hasMeaningfulDraftDiff }
}

/**
 * Compare form data structurally, ignoring object key order and equivalent empty field values.
 * Array order and nonempty scalar types remain meaningful; cycle pairs terminate safely.
 */
export function hasMeaningfulDraftDiff(draftValues: unknown, baselineValues: unknown): boolean {
  const visited = new WeakMap<object, WeakSet<object>>()
  const empty = (value: unknown) => value === null || value === undefined || value === ''
  const equal = (left: unknown, right: unknown): boolean => {
    if (Object.is(left, right) || (empty(left) && empty(right))) return true
    if (left instanceof Date || right instanceof Date) {
      return left instanceof Date && right instanceof Date && left.getTime() === right.getTime()
    }
    if (!left || !right || typeof left !== 'object' || typeof right !== 'object') return false
    if (Array.isArray(left) !== Array.isArray(right)) return false
    if (!Array.isArray(left) && (!isRecord(left) || !isRecord(right))) return false
    let partners = visited.get(left)
    if (partners?.has(right)) return true
    if (!partners) {
      partners = new WeakSet<object>()
      visited.set(left, partners)
    }
    partners.add(right)
    if (Array.isArray(left) && Array.isArray(right)) {
      return left.length === right.length && left.every((value, index) => equal(value, right[index]))
    }
    const a = left as Record<string, unknown>
    const b = right as Record<string, unknown>
    const keys = new Set([...Object.keys(a), ...Object.keys(b)])
    return [...keys].every((key) => equal(
      Object.prototype.hasOwnProperty.call(a, key) ? a[key] : undefined,
      Object.prototype.hasOwnProperty.call(b, key) ? b[key] : undefined
    ))
  }
  return !equal(draftValues, baselineValues)
}
