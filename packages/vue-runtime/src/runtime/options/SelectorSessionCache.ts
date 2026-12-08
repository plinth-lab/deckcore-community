/** The scoped options endpoint returns either a complete snapshot or an unchanged version. */
export interface SelectorCacheResponse<T> {
  ret: number
  version: string
  items?: T[]
}

type Snapshot<T> = { version: string; items: T[]; checkedAt: number }
type RefreshResult<T> = { items: T[]; changed: boolean }
type Entry<T> = { snapshot?: Snapshot<T>; generation: number; pending?: Promise<RefreshResult<T>> }
type FetchOptions<T> = (version: string) => Promise<SelectorCacheResponse<T>>
type CacheListener = (event: { items?: unknown[]; error?: unknown }) => void

/**
 * Session-scoped cache for explicitly shareable selector results.
 * Callers must include the authenticated subject and the server-owned feature/source identity
 * in the key; dynamic or dependent selectors must not use this cache. A five-minute interval
 * triggers revalidation rather than eviction. Concurrent consumers share one request, and a
 * generation fence prevents an invalidated response from restoring old authorized data.
 * Storage failures fall back to memory; a network failure never discards the last snapshot.
 */
export class SelectorSessionCache {
  private entries = new Map<string, Entry<unknown>>()
  private listeners = new Map<string, Set<CacheListener>>()
  private readonly prefix = 'flowdesk:selector:v1:'

  constructor(private readonly storage: Storage | undefined, private readonly now: () => number = () => Date.now(),
    private readonly intervalMs = 300_000) {}

  private key(subject: string, source: string) {
    if (!subject || subject === 'anonymous' || !source) throw new Error('选择器缓存缺少账号或来源信息')
    return this.prefix + JSON.stringify([subject, source])
  }

  private entry<T>(key: string): Entry<T> {
    let entry = this.entries.get(key) as Entry<T> | undefined
    if (entry) return entry
    entry = { generation: 0 }
    try {
      const value = this.storage?.getItem(key)
      if (value) {
        const snapshot = JSON.parse(value) as Snapshot<T>
        if (typeof snapshot.version === 'string' && snapshot.version && Array.isArray(snapshot.items)
          && typeof snapshot.checkedAt === 'number' && Number.isFinite(snapshot.checkedAt)) entry.snapshot = snapshot
      }
    } catch (_error) { /* Browser storage can be unavailable or contain stale malformed values. */ }
    this.entries.set(key, entry)
    return entry
  }

  /** Return a snapshot immediately when present; refresh asynchronously and publish only changes. */
  async load<T>(subject: string, source: string, fetcher: FetchOptions<T>, onUpdate?: (items: T[]) => void, onInvalidate?: (error: unknown) => void): Promise<T[]> {
    const key = this.key(subject, source)
    const entry = this.entry<T>(key)
    const snapshot = entry.snapshot
    if (!snapshot) return (await this.refresh(key, entry, fetcher)).items.slice()
    if (this.now() - snapshot.checkedAt >= this.intervalMs || this.now() < snapshot.checkedAt) {
      void this.refresh(key, entry, fetcher).then((result) => {
        if (result.changed) onUpdate?.(result.items.slice())
      }).catch((error) => {
        // Access revocation clears the snapshot; transient failures preserve it.
        if (!entry.snapshot) onInvalidate?.(error)
      })
    }
    return snapshot.items.slice()
  }

  /** Subscribe while a control is mounted so every visible consumer sees refresh or revocation. */
  subscribe<T>(subject: string, source: string, listener: (event: { items?: T[]; error?: unknown }) => void): () => void {
    const key = this.key(subject, source)
    let listeners = this.listeners.get(key)
    if (!listeners) { listeners = new Set(); this.listeners.set(key, listeners) }
    const callback = listener as CacheListener
    listeners.add(callback)
    return () => {
      listeners!.delete(callback)
      if (!listeners!.size) this.listeners.delete(key)
    }
  }

  private notify(key: string, event: { items?: unknown[]; error?: unknown }): void {
    this.listeners.get(key)?.forEach((listener) => {
      try { listener(event.items ? { items: event.items.slice() } : event) } catch (_error) { /* One view must not prevent other views from updating. */ }
    })
  }

  /** Inspect only the current account/source entry; returned arrays cannot mutate the stored array. */
  peek<T>(subject: string, source: string): T[] | undefined {
    return this.entry<T>(this.key(subject, source)).snapshot?.items.slice()
  }

  /** Invalidate on explicit access revocation or account change, including in-flight responses. */
  clear(subject: string, source: string): void {
    const key = this.key(subject, source)
    const entry = this.entry(key)
    entry.generation++
    delete entry.snapshot
    delete entry.pending
    try { this.storage?.removeItem(key) } catch (_error) { /* Memory invalidation still applies. */ }
    this.notify(key, { error: new Error('选择器缓存已失效') })
  }

  private refresh<T>(key: string, entry: Entry<T>, fetcher: FetchOptions<T>): Promise<RefreshResult<T>> {
    if (entry.pending) return entry.pending
    const generation = entry.generation
    const previous = entry.snapshot
    let pending!: Promise<RefreshResult<T>>
    pending = (async () => {
      try {
        const response = await Promise.resolve().then(() => fetcher(previous?.version || ''))
        if (entry.generation !== generation) throw new Error('选择器缓存已失效')
        if (!response.version || (response.ret !== 1 && response.ret !== 2)) throw new Error('选择器响应状态异常')
        if (response.ret === 2 && (!previous || previous.version !== response.version)) {
          throw new Error('选择器缓存不存在或版本不一致')
        }
        if (response.ret === 1 && !Array.isArray(response.items)) throw new Error('选择器选项数据异常')
        const snapshot: Snapshot<T> = {
          version: response.version,
          items: response.ret === 2 ? previous!.items : response.items!,
          checkedAt: this.now()
        }
        entry.snapshot = snapshot
        try { this.storage?.setItem(key, JSON.stringify(snapshot)) } catch (_error) { /* Keep the memory snapshot. */ }
        if (previous && response.ret === 1) this.notify(key, { items: snapshot.items })
        return { items: snapshot.items, changed: response.ret === 1 }
      } catch (error) {
        const api = error as { status?: number; code?: string }
        if (entry.generation === generation && (api?.status === 401 || api?.status === 403
          || api?.code === 'AUTH_EXPIRED' || api?.code === 'FORBIDDEN' || api?.code === 'OPTION_NOT_CACHEABLE')) {
          entry.generation++
          delete entry.snapshot
          try { this.storage?.removeItem(key) } catch (_error) { /* Memory invalidation still applies. */ }
          if (previous) this.notify(key, { error })
        }
        throw error
      } finally {
        if (entry.pending === pending) delete entry.pending
      }
    })()
    entry.pending = pending
    return pending
  }
}

let browserCache: SelectorSessionCache | undefined

/** One runtime per browser tab; disabled sessionStorage falls back to process memory. */
export function sharedSelectorSessionCache(): SelectorSessionCache {
  if (!browserCache) {
    let storage: Storage | undefined
    try { storage = typeof window === 'undefined' ? undefined : window.sessionStorage } catch (_error) { /* Private mode. */ }
    browserCache = new SelectorSessionCache(storage)
  }
  return browserCache
}
