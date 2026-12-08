export interface FlowDeskSavedViewSnapshot {
  filters?: Record<string, unknown>
  visibleColumns?: string[]
  columnWidths?: Record<string, number>
  pinnedColumns?: string[]
  sort?: { prop?: string; order?: string } | null
  density?: 'compact' | 'default' | 'comfortable'
}

export interface FlowDeskSavedView {
  id: string
  name: string
  pageKey: string
  isDefault?: boolean
  createdAt: string
  updatedAt: string
  snapshot: FlowDeskSavedViewSnapshot
}

/** Local mutations are immediate. Await store.ready for loading and flushSync() for queued writes. */
export interface FlowDeskSavedViewSyncAdapter {
  load?(pageKey: string): Promise<FlowDeskSavedView[]>
  save?(pageKey: string, view: FlowDeskSavedView): Promise<void>
  remove?(pageKey: string, id: string): Promise<void>
}

type SavedViewStorage = Pick<Storage, 'getItem' | 'setItem'>
type SavedViewPatch = Partial<Pick<FlowDeskSavedView, 'name' | 'snapshot' | 'isDefault'>>

function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function fail(message: string): never {
  throw new Error(`无效的视图预设：${message}`)
}

function nameValue(value: unknown): string {
  if (typeof value !== 'string' || !value.trim() || value.trim().length > 100) fail('名称须为 1–100 个字符')
  return value.trim()
}

function assertJson(value: unknown, ancestors = new Set<object>()): void {
  if (value === null || typeof value === 'string' || typeof value === 'boolean') return
  if (typeof value === 'number' && Number.isFinite(value)) return
  if (typeof value !== 'object' || ancestors.has(value)) fail('筛选条件必须是可序列化 JSON')
  if (!Array.isArray(value) && Object.getPrototypeOf(value) !== Object.prototype && Object.getPrototypeOf(value) !== null) fail('不支持非 JSON 对象')
  ancestors.add(value)
  Object.values(value).forEach((child: unknown) => assertJson(child, ancestors))
  ancestors.delete(value)
}

function clone<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

function snapshotValue(value: unknown): FlowDeskSavedViewSnapshot {
  if (!record(value)) fail('快照必须为对象')
  const allowed = ['filters', 'visibleColumns', 'columnWidths', 'pinnedColumns', 'sort', 'density']
  if (Object.keys(value).some((key) => !allowed.includes(key))) fail('快照包含未知字段')
  if (value.filters !== undefined) {
    if (!record(value.filters)) fail('filters 必须为对象')
    assertJson(value.filters)
  }
  for (const key of ['visibleColumns', 'pinnedColumns']) {
    const columns = value[key]
    if (columns !== undefined && (!Array.isArray(columns) || columns.some((item: unknown) => typeof item !== 'string' || !item.trim()))) fail(`${key} 必须为列名数组`)
  }
  if (value.columnWidths !== undefined && (!record(value.columnWidths) || Object.values(value.columnWidths).some((width) => typeof width !== 'number' || !Number.isFinite(width) || width <= 0))) fail('columnWidths 必须为正数映射')
  if (value.sort !== undefined && value.sort !== null) {
    if (!record(value.sort) || Object.keys(value.sort).some((key) => !['prop', 'order'].includes(key)) || Object.values(value.sort).some((item) => typeof item !== 'string')) fail('sort 必须为排序对象或 null')
  }
  if (value.density !== undefined && (typeof value.density !== 'string' || !['compact', 'default', 'comfortable'].includes(value.density))) fail('density 不受支持')
  return clone(value) as FlowDeskSavedViewSnapshot
}

function viewValue(value: unknown): FlowDeskSavedView {
  if (!record(value)) fail('视图必须为对象')
  for (const key of ['id', 'pageKey', 'createdAt', 'updatedAt']) {
    if (typeof value[key] !== 'string' || !value[key].trim()) fail(`缺少 ${key}`)
  }
  if (!Number.isFinite(Date.parse(String(value.createdAt))) || !Number.isFinite(Date.parse(String(value.updatedAt)))) fail('时间戳无效')
  if (value.isDefault !== undefined && typeof value.isDefault !== 'boolean') fail('isDefault 必须为布尔值')
  return {
    id: value.id as string,
    pageKey: value.pageKey as string,
    name: nameValue(value.name),
    createdAt: value.createdAt as string,
    updatedAt: value.updatedAt as string,
    isDefault: value.isDefault === true,
    snapshot: snapshotValue(value.snapshot)
  }
}

/** UTF-8 URL-safe base64 JSON; filters are directly usable by the shareSearch request. */
export function buildSharePayload(view: FlowDeskSavedView): string {
  const valid = viewValue(view)
  const json = JSON.stringify({ version: 1, pageKey: valid.pageKey, name: valid.name, filters: valid.snapshot.filters ?? {}, snapshot: valid.snapshot })
  let binary = ''
  new TextEncoder().encode(json).forEach((byte) => { binary += String.fromCharCode(byte) })
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

export function createSavedViewsStore(pageKey: string, options: { storage?: SavedViewStorage | null; syncAdapter?: FlowDeskSavedViewSyncAdapter } = {}) {
  if (typeof pageKey !== 'string' || !pageKey.trim()) fail('pageKey 不能为空')
  const storageKey = `flowdesk:saved-views:v1:${encodeURIComponent(pageKey)}`
  let storage = options.storage
  let storageError: unknown = null
  let syncError: unknown = null
  if (storage === undefined) {
    try { storage = typeof window === 'undefined' ? null : window.localStorage } catch (error) { storageError = error; storage = null }
  }
  let views: FlowDeskSavedView[] = []
  const touched = new Set<string>()
  let defaultTouched = false
  let sequence = 0

  function normalizeDefaults(items: FlowDeskSavedView[]): FlowDeskSavedView[] {
    let found = false
    const ids = new Set<string>()
    return items.filter((view) => {
      if (view.pageKey !== pageKey || ids.has(view.id)) return false
      ids.add(view.id)
      return true
    }).map((view) => {
      const isDefault = view.isDefault === true && !found
      if (isDefault) found = true
      return { ...view, isDefault }
    })
  }

  try {
    const stored = storage?.getItem(storageKey)
    if (stored) {
      const parsed: unknown = JSON.parse(stored)
      if (!record(parsed) || parsed.version !== 1 || !Array.isArray(parsed.views)) fail('存储格式无效')
      const recovered: FlowDeskSavedView[] = []
      for (const item of parsed.views) {
        try { recovered.push(viewValue(item)) } catch (error) { storageError = error }
      }
      views = normalizeDefaults(recovered)
    }
  } catch (error) { storageError = error }

  function persist() {
    try { storage?.setItem(storageKey, JSON.stringify({ version: 1, views })); storageError = null } catch (error) { storageError = error }
  }

  const adapter = options.syncAdapter
  const ready = Promise.resolve().then(async () => {
    if (!adapter?.load) return
    try {
      const remote = await adapter.load(pageKey)
      if (!Array.isArray(remote)) fail('同步结果须为数组')
      const loaded = remote.map(viewValue).filter((view) => view.pageKey === pageKey && !touched.has(view.id))
      // Local edits made while loading win; tombstones prevent deleted views from reappearing.
      const remoteIds = new Set(loaded.map((view) => view.id))
      const local = views.filter((view) => !remoteIds.has(view.id))
      views = normalizeDefaults([...local, ...loaded.map((view) => defaultTouched ? { ...view, isDefault: false } : view)])
      persist()
    } catch (error) { syncError = error }
  })
  let pending = ready

  function enqueue(work: () => Promise<void> | undefined) {
    pending = pending.then(async () => {
      try { await work() } catch (error) { syncError = error }
    })
  }

  function commit(next: FlowDeskSavedView[]) {
    const previous = new Map(views.map((view) => [view.id, view]))
    const nextIds = new Set(next.map((view) => view.id))
    views = next
    persist()
    for (const view of next) {
      if (JSON.stringify(previous.get(view.id)) !== JSON.stringify(view)) {
        touched.add(view.id)
        const copy = clone(view)
        enqueue(() => adapter?.save?.(pageKey, copy))
      }
    }
    for (const id of previous.keys()) {
      if (!nextIds.has(id)) {
        touched.add(id)
        enqueue(() => adapter?.remove?.(pageKey, id))
      }
    }
  }

  function requireView(id: string): FlowDeskSavedView {
    return views.find((view) => view.id === id) ?? fail('视图不存在')
  }

  function save(name: string, snapshot: FlowDeskSavedViewSnapshot): FlowDeskSavedView {
    const now = new Date().toISOString()
    const view: FlowDeskSavedView = {
      id: typeof globalThis.crypto?.randomUUID === 'function' ? globalThis.crypto.randomUUID() : `view-${Date.now().toString(36)}-${++sequence}-${Math.random().toString(36).slice(2)}`,
      name: nameValue(name), pageKey, createdAt: now, updatedAt: now, isDefault: false, snapshot: snapshotValue(snapshot)
    }
    commit([...views, view])
    return clone(view)
  }

  function update(id: string, patch: SavedViewPatch): FlowDeskSavedView {
    const current = requireView(id)
    if (patch.isDefault !== undefined && typeof patch.isDefault !== 'boolean') fail('isDefault 必须为布尔值')
    const next: FlowDeskSavedView = {
      ...current,
      name: patch.name === undefined ? current.name : nameValue(patch.name),
      snapshot: patch.snapshot === undefined ? current.snapshot : snapshotValue(patch.snapshot),
      isDefault: patch.isDefault ?? current.isDefault,
      updatedAt: new Date().toISOString()
    }
    if (patch.isDefault !== undefined) defaultTouched = true
    commit(views.map((view) => view.id === id ? next : next.isDefault && patch.isDefault === true ? { ...view, isDefault: false, updatedAt: next.updatedAt } : view))
    return clone(next)
  }

  return {
    storageKey,
    ready,
    get storageError() { return storageError },
    get syncError() { return syncError },
    async flushSync() { await pending },
    list: () => clone(views),
    save,
    update,
    rename: (id: string, name: string) => update(id, { name }),
    remove(id: string) {
      const current = requireView(id)
      if (current.isDefault) defaultTouched = true
      commit(views.filter((view) => view.id !== id))
    },
    /** Passing null clears the default; setting an id always leaves at most one default. */
    setDefault: (id: string | null) => {
      if (id !== null) return update(id, { isDefault: true })
      defaultTouched = true
      const now = new Date().toISOString()
      commit(views.map((view) => view.isDefault ? { ...view, isDefault: false, updatedAt: now } : view))
      return null
    },
    exportViewJson: (id: string) => JSON.stringify({ version: 1, view: requireView(id) }, null, 2),
    importViewJson(json: string) {
      const parsed: unknown = JSON.parse(json)
      if (!record(parsed) || parsed.version !== 1) fail('导入版本不受支持')
      const imported = viewValue(parsed.view)
      // Imports are copies scoped to this page and never replace its default view.
      return save(imported.name, imported.snapshot)
    },
    buildSharePayload
  }
}
