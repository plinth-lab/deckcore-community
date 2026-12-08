import type { FlowDeskMenuItem } from '../components/layout/types'
import { FlowDeskApiError, requestJson } from './http'

export const MAX_PINNED_MENUS = 30

const PREFERENCE_SCOPE = {
  pageKey: 'flowdesk.admin.sidebar',
  tableKey: 'main',
  type: 'pinnedMenus'
} as const

const PREFERENCE_GET_API = '/flowdesk/preference/get'
const PREFERENCE_SAVE_API = '/flowdesk/preference/save'

export interface PinnedMenuEntry {
  menu: FlowDeskMenuItem
  breadcrumb: string
  parentName: string
  duplicateName: boolean
}

interface RemotePinnedPreference {
  pinnedIds?: unknown
  _meta?: {
    revision?: number
  }
}

interface PreferenceApiResponse {
  preference?: RemotePinnedPreference
  degraded?: boolean
}

const remoteRevisions = new Map<string, number>()
const remoteSaveQueues = new Map<string, Promise<void>>()

function normalizeScopeKey(subjectScope: string): string {
  const cleaned = String(subjectScope || '').trim()
  return cleaned || 'default'
}

function localStorageKey(subjectScope: string): string {
  return `flowdesk-pinned-menus:${encodeURIComponent(normalizeScopeKey(subjectScope))}`
}

export function normalizePinnedMenuIds(raw: unknown): string[] {
  if (!Array.isArray(raw)) {
    return []
  }
  const seen = new Set<string>()
  const result: string[] = []
  for (const item of raw) {
    const id = typeof item === 'string' ? item.trim() : ''
    if (!id || id.length > 160 || seen.has(id)) {
      continue
    }
    seen.add(id)
    result.push(id)
    if (result.length >= MAX_PINNED_MENUS) {
      break
    }
  }
  return result
}

export function loadLocalPinnedMenuIds(subjectScope: string): string[] {
  try {
    const raw = localStorage.getItem(localStorageKey(subjectScope))
    if (!raw) {
      return []
    }
    return normalizePinnedMenuIds(JSON.parse(raw))
  } catch (_error) {
    return []
  }
}

export function saveLocalPinnedMenuIds(subjectScope: string, ids: string[]): void {
  const normalized = normalizePinnedMenuIds(ids)
  try {
    const key = localStorageKey(subjectScope)
    if (normalized.length === 0) {
      localStorage.removeItem(key)
    } else {
      localStorage.setItem(key, JSON.stringify(normalized))
    }
  } catch (_error) {
    // Ignore private-mode / quota errors so menu interaction never breaks.
  }
}

export function pinMenuIdToTop(ids: string[], menuId: string): string[] {
  const target = String(menuId || '').trim()
  if (!target) {
    return normalizePinnedMenuIds(ids)
  }
  const rest = normalizePinnedMenuIds(ids).filter((id) => id !== target)
  return [target, ...rest].slice(0, MAX_PINNED_MENUS)
}

export function unpinMenuId(ids: string[], menuId: string): string[] {
  const target = String(menuId || '').trim()
  return normalizePinnedMenuIds(ids).filter((id) => id !== target)
}

export async function loadRemotePinnedMenuIds(subjectScope: string): Promise<string[] | null> {
  const scopeKey = normalizeScopeKey(subjectScope)
  try {
    const data = await requestJson<PreferenceApiResponse>(PREFERENCE_GET_API, {
      params: PREFERENCE_SCOPE
    })
    if (data?.degraded) {
      return null
    }
    const pref = data?.preference
    if (!pref || typeof pref !== 'object') {
      remoteRevisions.set(scopeKey, 0)
      return null
    }
    const rev = Number(pref._meta?.revision)
    if (Number.isInteger(rev) && rev >= 0) {
      remoteRevisions.set(scopeKey, rev)
    }
    if (!Array.isArray(pref.pinnedIds)) {
      return null
    }
    return normalizePinnedMenuIds(pref.pinnedIds)
  } catch (_error) {
    return null
  }
}

export function saveRemotePinnedMenuIds(subjectScope: string, ids: string[]): Promise<void> {
  const scopeKey = normalizeScopeKey(subjectScope)
  const normalized = normalizePinnedMenuIds(ids)
  const previous = remoteSaveQueues.get(scopeKey) || Promise.resolve()
  const next = previous
    .catch(() => undefined)
    .then(() => persistRemoteWithRetry(scopeKey, normalized))
  remoteSaveQueues.set(scopeKey, next)
  return next.finally(() => {
    if (remoteSaveQueues.get(scopeKey) === next) {
      remoteSaveQueues.delete(scopeKey)
    }
  })
}

async function persistRemoteWithRetry(scopeKey: string, pinnedIds: string[]): Promise<void> {
  const send = async () => {
    const expectedRevision = remoteRevisions.get(scopeKey) ?? 0
    const data = await requestJson<PreferenceApiResponse>(PREFERENCE_SAVE_API, {
      method: 'POST',
      body: {
        ...PREFERENCE_SCOPE,
        payload: {
          pinnedIds,
          _meta: { revision: expectedRevision }
        }
      }
    })
    const savedRev = Number(data?.preference?._meta?.revision)
    remoteRevisions.set(
      scopeKey,
      Number.isInteger(savedRev) && savedRev >= 0 ? savedRev : expectedRevision + 1
    )
  }

  try {
    await send()
  } catch (error) {
    if (error instanceof FlowDeskApiError && error.code === 'PREFERENCE_REVISION_CONFLICT') {
      try {
        const latest = await requestJson<PreferenceApiResponse>(PREFERENCE_GET_API, {
          params: PREFERENCE_SCOPE
        })
        const rev = Number(latest?.preference?._meta?.revision)
        remoteRevisions.set(scopeKey, Number.isInteger(rev) && rev >= 0 ? rev : 0)
        await send()
      } catch (_retryError) {
        // Keep localStorage copy authoritative on transient backend failures.
      }
    }
  }
}

/**
 * Resolve valid pinned leaf menus from the current permission-filtered menu tree.
 * Unauthorized or removed menu IDs are automatically excluded without mutating the tree.
 */
export function resolvePinnedMenus(
  menus: FlowDeskMenuItem[],
  pinnedIds: string[]
): PinnedMenuEntry[] {
  if (!pinnedIds.length || !menus.length) {
    return []
  }

  const leavesById = new Map<string, { menu: FlowDeskMenuItem; parents: string[] }>()
  const walk = (items: FlowDeskMenuItem[], parents: string[]) => {
    for (const item of items) {
      if (Array.isArray(item.children) && item.children.length > 0) {
        walk(item.children, [...parents, item.name])
      } else if (item.id && !leavesById.has(item.id)) {
        leavesById.set(item.id, { menu: item, parents })
      }
    }
  }
  walk(menus, [])

  const matched: Array<{ menu: FlowDeskMenuItem; parents: string[] }> = []
  for (const id of pinnedIds) {
    const hit = leavesById.get(id)
    if (hit) {
      matched.push(hit)
    }
  }

  const nameCounts = new Map<string, number>()
  for (const entry of matched) {
    nameCounts.set(entry.menu.name, (nameCounts.get(entry.menu.name) || 0) + 1)
  }

  return matched.map(({ menu, parents }) => ({
    menu,
    breadcrumb: [...parents, menu.name].join(' / '),
    parentName: parents.length ? parents[parents.length - 1] : '',
    duplicateName: (nameCounts.get(menu.name) || 0) > 1
  }))
}
