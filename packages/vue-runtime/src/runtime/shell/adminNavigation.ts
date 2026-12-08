import type { FlowDeskMenuItem, FlowDeskTabItem } from '../../components/layout/types'
import type { FlowDeskPageSchema } from '../../schema/types'

export function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

export function hasMenuChildren(menu: FlowDeskMenuItem): boolean {
  return Array.isArray(menu.children) && menu.children.length > 0
}

export function buildMenuMap(menuItems: FlowDeskMenuItem[]): Map<string, FlowDeskMenuItem> {
  const menuMap = new Map<string, FlowDeskMenuItem>()
  menuItems.forEach((menu) => {
    menuMap.set(menu.id, menu)
    buildMenuMap(menu.children || []).forEach((child, key) => {
      menuMap.set(key, child)
    })
  })
  return menuMap
}

export function findMenuPathById(menuItems: FlowDeskMenuItem[], menuId: string, path: string[] = []): string[] {
  for (const menu of menuItems) {
    const nextPath = hasMenuChildren(menu) ? [...path, menu.id] : path
    if (menu.id === menuId) {
      return nextPath
    }
    const childPath = findMenuPathById(menu.children || [], menuId, nextPath)
    if (childPath.length) {
      return childPath
    }
  }
  return []
}

export function migrateLegacyTabId(tabId: string): string {
  const legacyMap: Record<string, string> = {
    'test-page': 'flow-mother-app',
    'vip-user-demo': 'flow-mother-app',
    'nested-demo-detail': 'flow-mother-app',
    'test-child-game': 'flow-app',
    'vip-pay-demo': 'flow-app-pay-conf',
    'flowdesk-field-config': 'flowdesk-columns',
    'data-table-test': '',
    'data-table-log': ''
  }
  return legacyMap[tabId] || tabId
}

export function normalizeMenuPath(path: string): string {
  if (!path) {
    return ''
  }
  try {
    const origin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const url = new URL(path, origin)
    return `${url.pathname}${url.search}`
  } catch (_error) {
    return path
  }
}

export function menuPathAliases(path: string): string[] {
  const normalized = normalizeMenuPath(path)
  if (!normalized) {
    return ['']
  }
  const aliases = [normalized]
  const queryIndex = normalized.indexOf('?')
  const routePath = queryIndex >= 0 ? normalized.slice(0, queryIndex) : normalized
  const query = queryIndex >= 0 ? normalized.slice(queryIndex) : ''
  if (routePath === '/flowdesk') {
    aliases.push(`/flowdesk/admin/index${query}`)
  } else if (routePath === '/flowdesk/admin/index') {
    aliases.push(`/flowdesk${query}`)
  }
  if (routePath.startsWith('/flowdesk/')) {
    const withoutPrefix = routePath.slice('/flowdesk'.length)
    if (withoutPrefix && withoutPrefix !== '/admin/index' && !withoutPrefix.startsWith('/legacy/')) {
      aliases.push(`${withoutPrefix}${query}`)
    }
  } else if (/^\/[^/]+\/[^/]+\/(index|lists)$/.test(routePath)) {
    aliases.push(`/flowdesk${routePath}${query}`)
  }
  return Array.from(new Set(aliases))
}

export function sameMenuPath(left: string, right: string): boolean {
  const leftAliases = menuPathAliases(left)
  const rightAliases = menuPathAliases(right)
  return leftAliases.some((leftPath) => leftPath && rightAliases.includes(leftPath))
}

export function findMenuByPath(path: string, menuItems: FlowDeskMenuItem[]): FlowDeskMenuItem | null {
  for (const menu of menuItems) {
    if (sameMenuPath(menu.path, path)) {
      return menu
    }
    const child = findMenuByPath(path, menu.children || [])
    if (child) {
      return child
    }
  }
  return null
}

export function flowdeskRouteForPath(path: string): string {
  if (!path) {
    return ''
  }
  const normalized = normalizeMenuPath(path)
  const queryIndex = normalized.indexOf('?')
  const routePath = queryIndex >= 0 ? normalized.slice(0, queryIndex) : normalized
  const query = queryIndex >= 0 ? normalized.slice(queryIndex) : ''
  if (routePath === '/flowdesk' || routePath === '/flowdesk/admin/index') {
    return `/flowdesk${query}`
  }
  if (routePath.startsWith('/flowdesk/') && !routePath.startsWith('/flowdesk/legacy/')) {
    return `${routePath}${query}`
  }
  if (/^\/[^/]+\/[^/]+\/(index|lists)$/.test(routePath)) {
    return `/flowdesk${routePath}${query}`
  }
  return ''
}

export function isLocalDevShell(): boolean {
  return window.location.pathname.endsWith('/index-admin.html') || window.location.port === '5173'
}

export function adminShellUrl(): string {
  const url = new URL(window.location.href)
  if (isLocalDevShell()) {
    url.pathname = '/index-admin.html'
  } else if (url.pathname.startsWith('/flowdesk')) {
    url.pathname = '/flowdesk'
  } else {
    url.pathname = '/deckcore'
  }
  url.search = ''
  url.hash = ''
  return url.toString()
}

export function cleanAdminAddressBar(): void {
  const nextUrl = adminShellUrl()
  if (nextUrl !== window.location.href) {
    window.history.replaceState(window.history.state, '', nextUrl)
  }
}

export function currentRoutePath(): string {
  const currentUrl = new URL(window.location.href)
  return `${currentUrl.pathname}${currentUrl.search}`
}

export function shareRouteForTab(tab: FlowDeskTabItem): string {
  const route = flowdeskRouteForPath(tab.path)
  if (route) {
    return route
  }
  return `/flowdesk?tab=${encodeURIComponent(tab.id)}`
}

export function buildAdminTabUrlForTarget(
  target: string | FlowDeskMenuItem | FlowDeskTabItem,
  menus: FlowDeskMenuItem[],
  tabs: FlowDeskTabItem[],
  findById: (menuId: string, menuItems: FlowDeskMenuItem[]) => FlowDeskMenuItem | null
): string {
  const tabId = typeof target === 'string' ? target : target.id
  const path = typeof target === 'string'
    ? findById(tabId, menus)?.path || tabs.find((tab) => tab.id === tabId)?.path || ''
    : target.path || ''

  const menu = findById(tabId, menus)
  const contentType = typeof target === 'string'
    ? menu?.contentType || tabs.find((tab) => tab.id === tabId)?.contentType
    : target.contentType

  if (contentType !== 'iframe') {
    const route = flowdeskRouteForPath(path)
    if (route) {
      return new URL(route, window.location.origin).toString()
    }
  }

  const url = new URL(adminShellUrl())
  url.searchParams.set('tab', tabId)
  return url.toString()
}

export function normalizeStoredTabsList(
  savedTabs: string | null,
  menus: FlowDeskMenuItem[],
  getBootstrapSchema: (tabId: string) => FlowDeskPageSchema | undefined,
  nextRefreshKey: () => number
): FlowDeskTabItem[] {
  if (!savedTabs) {
    return []
  }

  let parsed: unknown
  try {
    parsed = JSON.parse(savedTabs)
  } catch (_error) {
    return []
  }

  if (!Array.isArray(parsed)) {
    return []
  }

  const menuMap = buildMenuMap(menus)
  const seen = new Set<string>()
  return parsed.reduce<FlowDeskTabItem[]>((items, item) => {
    if (!isPlainRecord(item) || typeof item.id !== 'string') {
      return items
    }
    const id = migrateLegacyTabId(item.id)
    if (seen.has(id)) {
      return items
    }
    const isEditTab = id.startsWith('edit:')
    const isFormExtTab = id.startsWith('formExt:')
    const sourceMenuId = isEditTab || isFormExtTab
      ? (isPlainRecord(item.filters) && typeof item.filters.sourceTabId === 'string'
          ? item.filters.sourceTabId
          : id.split(':')[1] || '')
      : id
    const menu = menuMap.get(sourceMenuId)
    if (!menu) {
      if (item.contentType === 'custom' && typeof item.customPageKey === 'string' && item.customPageKey.trim() !== '') {
        seen.add(id)
        items.push({
          id,
          name: typeof item.name === 'string' && item.name.trim() !== '' ? item.name : id,
          path: typeof item.path === 'string' ? item.path : '',
          contentType: 'custom',
          customPageKey: item.customPageKey.trim(),
          kind: 'menu',
          filters: isPlainRecord(item.filters) ? item.filters : {},
          refreshKey: typeof item.refreshKey === 'number' && Number.isFinite(item.refreshKey)
            ? item.refreshKey
            : nextRefreshKey(),
          renderKey: typeof item.renderKey === 'number' && Number.isFinite(item.renderKey)
            ? item.renderKey
            : nextRefreshKey(),
          refreshMode: item.refreshMode === 'schema' ? 'schema' : 'search'
        })
      }
      return items
    }
    seen.add(id)
    items.push({
      id,
      name: isEditTab || isFormExtTab ? String(item.name || (isEditTab ? '编辑' : '扩展表单')) : menu.name,
      path: isEditTab || isFormExtTab ? String(item.path || '') : menu.path,
      schemaApi: isEditTab || isFormExtTab ? (typeof item.schemaApi === 'string' ? item.schemaApi : undefined) : menu.schemaApi,
      contentType: isEditTab || isFormExtTab
        ? (item.contentType === 'iframe' || item.contentType === 'custom' ? item.contentType : 'schema')
        : menu.contentType || (menu.iframeUrl ? 'iframe' : 'schema'),
      iframeUrl: isEditTab || isFormExtTab ? undefined : menu.iframeUrl,
      customPageKey: isEditTab || isFormExtTab ? undefined : menu.customPageKey,
      bootstrapSchema: getBootstrapSchema(sourceMenuId),
      kind: isEditTab ? 'edit' : 'menu',
      filters: isPlainRecord(item.filters) ? item.filters : {},
      refreshKey: typeof item.refreshKey === 'number' && Number.isFinite(item.refreshKey)
        ? item.refreshKey
        : nextRefreshKey(),
      renderKey: typeof item.renderKey === 'number' && Number.isFinite(item.renderKey)
        ? item.renderKey
        : nextRefreshKey(),
      refreshMode: item.refreshMode === 'schema' ? 'schema' : 'search'
    })
    return items
  }, [])
}
