/**
 * Admin shell composable for tab & sidebar context menu state, pin/share/refresh
 * commands, and batch tab closure actions.
 */
import { computed, ref, type Ref } from 'vue'
import type { FlowDeskMenuItem, FlowDeskTabItem } from '../components/layout/types'
import { shareRouteForTab } from '../runtime/shell/adminNavigation'
import { copyTextToClipboard } from '../runtime/shell/watermark'
import { flowDeskMessage, flowDeskToast } from '../services/flowDeskAlert'
import { flowDeskErrorMessage, isAuthExpiredError, requestJson } from '../services/http'

export interface UseAdminContextMenuOptions {
  tabs: Ref<FlowDeskTabItem[]>
  activeTabId: Ref<string>
  pinnedMenuIds: Ref<string[]>
  openTab: (menu: FlowDeskMenuItem, resetFilters?: boolean) => void
  handlePinMenu: (menuId: string) => void
  handleUnpinMenu: (menuId: string) => void
  buildAdminTabUrl: (target: string | FlowDeskMenuItem | FlowDeskTabItem) => string
  buildShareUrl: (tab: FlowDeskTabItem, token: string) => string
  nextRefreshKey: () => number
  saveTabsToStorage: (syncUrl?: boolean) => void
}

/**
 * Manages right-click context menu state for both tabs and sidebar menus,
 * including search-filter sharing and new-window launch workflows.
 */
export function useAdminContextMenu(options: UseAdminContextMenuOptions) {
  const contextMenuVisible = ref(false)
  const contextMenuTarget = ref<FlowDeskMenuItem | FlowDeskTabItem | null>(null)
  const contextMenuSource = ref<'tab' | 'menu'>('tab')
  const contextMenuPosition = ref({ x: 0, y: 0 })

  const isContextMenuPinned = computed(() => Boolean(
    contextMenuSource.value === 'menu'
      && contextMenuTarget.value?.id
      && options.pinnedMenuIds.value.includes(contextMenuTarget.value.id)
  ))

  const canMoveContextMenuPinnedTop = computed(() => Boolean(
    isContextMenuPinned.value
      && contextMenuTarget.value?.id
      && options.pinnedMenuIds.value.length > 1
      && options.pinnedMenuIds.value[0] !== contextMenuTarget.value.id
  ))

  const isExistingTab = computed(() => Boolean(
    contextMenuTarget.value && options.tabs.value.some((tab) => tab.id === contextMenuTarget.value?.id)
  ))

  const canShareContext = computed(() => {
    if (contextMenuSource.value !== 'tab' || !contextMenuTarget.value) {
      return false
    }
    const tab = options.tabs.value.find((item) => item.id === contextMenuTarget.value?.id)
    return Boolean(tab && tab.kind === 'menu')
  })

  function hideContextMenu() {
    contextMenuVisible.value = false
    contextMenuTarget.value = null
  }

  function showTabContext(event: MouseEvent, tab: FlowDeskTabItem) {
    hideContextMenu()
    contextMenuVisible.value = true
    contextMenuTarget.value = tab
    contextMenuSource.value = 'tab'
    contextMenuPosition.value = { x: event.pageX, y: event.pageY }
  }

  function showMenuContext(event: MouseEvent, menu: FlowDeskMenuItem) {
    hideContextMenu()
    contextMenuVisible.value = true
    contextMenuTarget.value = menu
    contextMenuSource.value = 'menu'
    contextMenuPosition.value = { x: event.pageX, y: event.pageY }
  }

  /**
   * A sidebar menu has no in-memory tab to share from. When the same function is
   * already open, reuse its filters; otherwise "with search" degrades to no search.
   */
  async function openContextTargetInWindowWithSearch() {
    const target = contextMenuTarget.value
    if (!target) {
      return
    }
    const tab = options.tabs.value.find((item) => item.id === target.id)
    if (!tab || tab.kind !== 'menu') {
      window.open(options.buildAdminTabUrl(target), '_blank')
      return
    }
    // Open synchronously before the request, otherwise the async response can
    // lose the click gesture and trigger the browser's popup blocker.
    const newWindow = window.open('', '_blank')
    try {
      const payload = await requestJson<{ token?: string }>('/api/flowdesk/admin/shareSearch', {
        method: 'POST',
        body: {
          tabId: tab.id,
          route: shareRouteForTab(tab),
          filters: tab.filters || {}
        }
      })
      if (!payload.token) {
        throw new Error('分享标识为空')
      }
      if (newWindow) {
        newWindow.location.href = options.buildShareUrl(tab, payload.token)
      }
    } catch (error) {
      newWindow?.close()
      if (!isAuthExpiredError(error)) {
        window.open(options.buildAdminTabUrl(target), '_blank')
      }
    }
  }

  async function shareSearchConditions() {
    const target = contextMenuTarget.value
    if (!target) {
      return
    }
    const tab = options.tabs.value.find((item) => item.id === target.id)
    if (!tab || tab.kind !== 'menu') {
      flowDeskMessage.warning('只能分享功能标签的搜索条件')
      return
    }

    try {
      const payload = await requestJson<{ token?: string }>('/api/flowdesk/admin/shareSearch', {
        method: 'POST',
        body: {
          tabId: tab.id,
          route: shareRouteForTab(tab),
          filters: tab.filters || {}
        }
      })
      if (!payload.token) {
        throw new Error('分享标识为空')
      }
      await copyTextToClipboard(options.buildShareUrl(tab, payload.token))
      flowDeskToast.success('搜索条件链接已复制，1 小时内有效')
    } catch (error) {
      if (!isAuthExpiredError(error)) {
        flowDeskMessage.error(flowDeskErrorMessage(error, '分享失败'))
      }
    }
  }

  function refreshTargetTab() {
    const target = contextMenuTarget.value
    if (!target) {
      return
    }
    const tab = options.tabs.value.find((item) => item.id === target.id)
    if (tab) {
      tab.filters = {}
      tab.refreshMode = 'search'
      tab.refreshKey = options.nextRefreshKey()
      options.activeTabId.value = tab.id
      options.saveTabsToStorage()
    }
  }

  function closeOtherTabs() {
    if (!contextMenuTarget.value) {
      return
    }
    const tab = options.tabs.value.find((item) => item.id === contextMenuTarget.value?.id)
    if (tab) {
      options.tabs.value = [tab]
      options.activeTabId.value = tab.id
      options.saveTabsToStorage()
    }
  }

  function closeLeftTabs() {
    if (!contextMenuTarget.value) {
      return
    }
    const index = options.tabs.value.findIndex((tab) => tab.id === contextMenuTarget.value?.id)
    if (index >= 0) {
      options.tabs.value = options.tabs.value.slice(index)
      options.saveTabsToStorage()
    }
  }

  function closeRightTabs() {
    if (!contextMenuTarget.value) {
      return
    }
    const index = options.tabs.value.findIndex((tab) => tab.id === contextMenuTarget.value?.id)
    if (index >= 0) {
      options.tabs.value = options.tabs.value.slice(0, index + 1)
      options.saveTabsToStorage()
    }
  }

  async function handleContextCommand(command: string) {
    if (!contextMenuTarget.value) {
      return
    }

    if (command === 'openTab') {
      options.openTab(contextMenuTarget.value as FlowDeskMenuItem, true)
    } else if (command === 'pinMenu' || command === 'pinMenuTop') {
      options.handlePinMenu(contextMenuTarget.value.id)
    } else if (command === 'unpinMenu') {
      options.handleUnpinMenu(contextMenuTarget.value.id)
    } else if (command === 'refresh') {
      refreshTargetTab()
    } else if (command === 'closeOther') {
      closeOtherTabs()
    } else if (command === 'closeLeft') {
      closeLeftTabs()
    } else if (command === 'closeRight') {
      closeRightTabs()
    } else if (command === 'newWindow' || command === 'newWindowNoSearch') {
      window.open(options.buildAdminTabUrl(contextMenuTarget.value), '_blank')
    } else if (command === 'newWindowWithSearch') {
      await openContextTargetInWindowWithSearch()
    } else if (command === 'shareSearch') {
      await shareSearchConditions()
    }
    hideContextMenu()
  }

  return {
    contextMenuVisible,
    contextMenuPosition,
    contextMenuSource,
    isContextMenuPinned,
    canMoveContextMenuPinnedTop,
    isExistingTab,
    canShareContext,
    showTabContext,
    showMenuContext,
    hideContextMenu,
    handleContextCommand
  }
}
