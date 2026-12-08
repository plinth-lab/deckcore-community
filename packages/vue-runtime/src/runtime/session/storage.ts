import type { FlowDeskTabItem } from '../../components/layout/types'

/** Subject-scoped tab snapshot restored after a page refresh. */
export interface StoredPageSession {
  tabs: FlowDeskTabItem[]
  activeTabId: string
}

/** Persist sanitized tabs by subject. The layout passes sessionStorage to isolate browser windows. */
export function savePageSessionTabs(
  storage: Storage,
  subjectCacheKey: string,
  tabs: FlowDeskTabItem[],
  activeTabId: string
) {
  const keys = storageKeys(subjectCacheKey)
  if (!keys) {
    return
  }
  storage.setItem(keys.tabs, JSON.stringify(tabs.map(sanitizeTab)))
  storage.setItem(keys.activeTab, activeTabId)
}

/** Restore tabs only from the current subject scope; malformed entries are ignored. */
export function loadPageSessionTabs(storage: Storage, subjectCacheKey: string): StoredPageSession {
  const keys = storageKeys(subjectCacheKey)
  if (!keys) {
    return { tabs: [], activeTabId: '' }
  }
  const raw = storage.getItem(keys.tabs)
  let tabs: FlowDeskTabItem[] = []
  if (raw) {
    try {
      const parsed = JSON.parse(raw)
      tabs = Array.isArray(parsed) ? parsed : []
    } catch (_error) {
      tabs = []
    }
  }
  return {
    tabs,
    activeTabId: storage.getItem(keys.activeTab) || ''
  }
}

/** Remove all tab/session keys belonging to the current subject. */
export function clearPageSessionStorage(storage: Storage, subjectCacheKey: string) {
  const keys = storageKeys(subjectCacheKey)
  if (!keys) {
    return
  }
  storage.removeItem(keys.tabs)
  storage.removeItem(keys.activeTab)
}

function storageKeys(subjectCacheKey: string) {
  const scope = safeSubjectScope(subjectCacheKey)
  if (!scope) {
    return null
  }
  return {
    tabs: `flowdesk:${scope}:tabs`,
    activeTab: `flowdesk:${scope}:active-tab`
  }
}

function safeSubjectScope(subjectCacheKey: string) {
  const value = String(subjectCacheKey || '').trim()
  return value === '' ? '' : encodeURIComponent(value)
}

function sanitizeTab(tab: FlowDeskTabItem): FlowDeskTabItem {
  const filters = { ...(tab.filters || {}) }
  delete filters.__fd_edit_row
  return {
    id: tab.id,
    name: tab.name,
    path: tab.path,
    schemaApi: tab.schemaApi,
    contentType: tab.contentType,
    iframeUrl: tab.iframeUrl,
    customPageKey: tab.customPageKey,
    kind: tab.kind,
    filters,
    refreshKey: Number.isFinite(tab.refreshKey) ? tab.refreshKey : 0,
    renderKey: Number.isFinite(tab.renderKey) ? tab.renderKey : 0,
    refreshMode: tab.refreshMode
  }
}
