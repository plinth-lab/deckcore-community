/**
 * Multi-tab workspace preset persistence for FlowDesk Admin Shell.
 * Allows operators to snapshot an open set of tabs (e.g. "Daily Patrol")
 * and restore the entire workspace in one click.
 */

export interface FlowDeskWorkspaceTabSnapshot {
  id: string
  name: string
  path: string
  schemaApi?: string
  contentType?: 'schema' | 'iframe' | 'custom'
  iframeUrl?: string
  customPageKey?: string
  kind?: 'menu' | 'edit'
  filters?: Record<string, unknown>
}

export interface FlowDeskWorkspacePreset {
  id: string
  name: string
  activeTabId: string
  tabs: FlowDeskWorkspaceTabSnapshot[]
  createdAt: string
  updatedAt: string
}

export interface WorkspacePresetStoreOptions {
  storage?: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>
  storageKey?: string
  subjectScope?: string
  maxPresets?: number
}

const DEFAULT_STORAGE_KEY = 'flowdesk.workspace.presets.v1'
const DEFAULT_MAX_PRESETS = 20

function buildScopedStorageKey(baseKey: string, subjectScope?: string): string {
  const scope = String(subjectScope || '').trim()
  return scope ? `${baseKey}:${scope}` : baseKey
}

function resolveStorage(custom?: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>) {
  if (custom) {
    return custom
  }
  try {
    return typeof window !== 'undefined' ? window.localStorage : undefined
  } catch {
    return undefined
  }
}

function sanitizeTabSnapshot(raw: unknown): FlowDeskWorkspaceTabSnapshot | null {
  if (!raw || typeof raw !== 'object') {
    return null
  }
  const obj = raw as Record<string, unknown>
  const id = typeof obj.id === 'string' ? obj.id.trim() : ''
  const name = typeof obj.name === 'string' ? obj.name.trim() : ''
  const path = typeof obj.path === 'string' ? obj.path.trim() : ''
  if (!id || (!name && !path)) {
    return null
  }
  const contentType = obj.contentType === 'schema' || obj.contentType === 'iframe' || obj.contentType === 'custom'
    ? obj.contentType
    : undefined
  const kind = obj.kind === 'menu' || obj.kind === 'edit'
    ? obj.kind
    : undefined
  let filters: Record<string, unknown> | undefined
  if (obj.filters && typeof obj.filters === 'object' && !Array.isArray(obj.filters)) {
    const cleaned: Record<string, unknown> = {}
    for (const [k, v] of Object.entries(obj.filters as Record<string, unknown>)) {
      // Never persist transient edit-row payloads or internal __fd_* runtime fields.
      if (k === '__fd_edit_row' || k.startsWith('__fd_')) {
        continue
      }
      cleaned[k] = v
    }
    filters = cleaned
  }

  return {
    id,
    name: name || path,
    path,
    ...(typeof obj.schemaApi === 'string' && obj.schemaApi ? { schemaApi: obj.schemaApi } : {}),
    ...(contentType ? { contentType } : {}),
    ...(typeof obj.iframeUrl === 'string' && obj.iframeUrl ? { iframeUrl: obj.iframeUrl } : {}),
    ...(typeof obj.customPageKey === 'string' && obj.customPageKey ? { customPageKey: obj.customPageKey } : {}),
    ...(kind ? { kind } : {}),
    ...(filters ? { filters } : {})
  }
}

function clonePreset(preset: FlowDeskWorkspacePreset): FlowDeskWorkspacePreset {
  return {
    ...preset,
    tabs: preset.tabs.map((tab) => ({
      ...tab,
      ...(tab.filters ? { filters: { ...tab.filters } } : {})
    }))
  }
}

/**
 * Create a resilient localStorage-backed store for multi-tab workspace snapshots.
 */
export function createWorkspacePresetStore(options: WorkspacePresetStoreOptions = {}) {
  const storageKey = buildScopedStorageKey(options.storageKey || DEFAULT_STORAGE_KEY, options.subjectScope)
  const maxPresets = Math.max(1, options.maxPresets ?? DEFAULT_MAX_PRESETS)
  let memoryFallback: FlowDeskWorkspacePreset[] | null = null

  function readAll(): FlowDeskWorkspacePreset[] {
    // Prefer pending in-memory fallback whenever an earlier write failed so unsaved
    // saves, renames, or deletions are not shadowed by stale persisted storage.
    if (memoryFallback !== null) {
      return memoryFallback.map(clonePreset)
    }
    const storage = resolveStorage(options.storage)
    if (!storage) {
      return []
    }
    try {
      const raw = storage.getItem(storageKey)
      if (!raw) {
        return []
      }
      const parsed = JSON.parse(raw)
      if (!Array.isArray(parsed)) {
        return []
      }
      const valid: FlowDeskWorkspacePreset[] = []
      for (const item of parsed) {
        if (!item || typeof item !== 'object') continue
        const rec = item as Record<string, unknown>
        const id = typeof rec.id === 'string' ? rec.id.trim() : ''
        const name = typeof rec.name === 'string' ? rec.name.trim() : ''
        const tabs = Array.isArray(rec.tabs)
          ? rec.tabs.map(sanitizeTabSnapshot).filter((t): t is FlowDeskWorkspaceTabSnapshot => t !== null)
          : []
        if (!id || !name || tabs.length === 0) continue
        const activeTabId = typeof rec.activeTabId === 'string' && tabs.some((t) => t.id === rec.activeTabId)
          ? rec.activeTabId
          : tabs[0].id
        valid.push({
          id,
          name,
          activeTabId,
          tabs,
          createdAt: typeof rec.createdAt === 'string' ? rec.createdAt : new Date().toISOString(),
          updatedAt: typeof rec.updatedAt === 'string' ? rec.updatedAt : new Date().toISOString()
        })
      }
      return valid
    } catch {
      return []
    }
  }

  function writeAll(presets: FlowDeskWorkspacePreset[]): boolean {
    const bounded = presets.slice(0, maxPresets)
    memoryFallback = bounded.map(clonePreset)
    const storage = resolveStorage(options.storage)
    if (!storage) {
      return false
    }
    try {
      storage.setItem(storageKey, JSON.stringify(bounded))
      memoryFallback = null
      return true
    } catch {
      // Keep in-memory fallback when quota/private-mode rejects storage writes.
      return false
    }
  }

  function list(): FlowDeskWorkspacePreset[] {
    return readAll().map(clonePreset)
  }

  function save(
    rawName: string,
    rawTabs: ReadonlyArray<FlowDeskWorkspaceTabSnapshot>,
    activeTabId = ''
  ): FlowDeskWorkspacePreset & { persisted: boolean } {
    const name = String(rawName || '').trim().slice(0, 60)
    if (!name) {
      throw new Error('工作区名称不能为空')
    }
    const tabs = rawTabs
      .map(sanitizeTabSnapshot)
      .filter((t): t is FlowDeskWorkspaceTabSnapshot => t !== null)
    if (tabs.length === 0) {
      throw new Error('当前没有可保存的打开标签页')
    }
    const now = new Date().toISOString()
    const resolvedActiveId = tabs.some((t) => t.id === activeTabId) ? activeTabId : tabs[0].id
    const current = readAll()
    const existingIndex = current.findIndex((item) => item.name === name)
    const entry: FlowDeskWorkspacePreset = {
      id: existingIndex >= 0 ? current[existingIndex].id : `ws_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
      name,
      activeTabId: resolvedActiveId,
      tabs,
      createdAt: existingIndex >= 0 ? current[existingIndex].createdAt : now,
      updatedAt: now
    }
    const next = existingIndex >= 0
      ? [entry, ...current.filter((_, idx) => idx !== existingIndex)]
      : [entry, ...current]
    const persisted = writeAll(next)
    return { ...clonePreset(entry), persisted }
  }

  function rename(id: string, rawName: string): FlowDeskWorkspacePreset | null {
    const name = String(rawName || '').trim().slice(0, 60)
    if (!name) {
      return null
    }
    const current = readAll()
    const target = current.find((item) => item.id === id)
    if (!target) {
      return null
    }
    target.name = name
    target.updatedAt = new Date().toISOString()
    writeAll(current)
    return clonePreset(target)
  }

  function remove(id: string): boolean {
    const current = readAll()
    const next = current.filter((item) => item.id !== id)
    if (next.length === current.length) {
      return false
    }
    writeAll(next)
    return true
  }

  function getById(id: string): FlowDeskWorkspacePreset | null {
    const found = readAll().find((item) => item.id === id)
    return found ? clonePreset(found) : null
  }

  return {
    list,
    save,
    rename,
    remove,
    getById
  }
}
