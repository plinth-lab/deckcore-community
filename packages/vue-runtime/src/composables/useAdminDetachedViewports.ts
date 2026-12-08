import { ref, type Ref } from 'vue'
import type DeckCoreViewportLayer from '../components/layout/DeckCoreViewportLayer.vue'
import type {
  DetachedViewportWindow,
  ViewportSnapMode
} from '../components/layout/DeckCoreViewportLayer.vue'
import type { FlowDeskTabItem } from '../components/layout/types'
import { flowDeskMessage } from '../services/flowDeskAlert'

export interface UseAdminDetachedViewportsOptions {
  tabs: Ref<FlowDeskTabItem[]>
  activeTabId: Ref<string>
  saveTabsToStorage: (includeActive?: boolean) => void
  maxWindows?: number
}

export function useAdminDetachedViewports(options: UseAdminDetachedViewportsOptions) {
  const maxWindows = options.maxWindows ?? 4
  const viewportLayerRef = ref<InstanceType<typeof DeckCoreViewportLayer> | null>(null)
  const detachedWindows = ref<DetachedViewportWindow[]>([])
  const tabTearDragPoint = ref<{ x: number; y: number } | null>(null)
  let nextViewportZ = 50

  function handleTabTearPreview(point: { x: number; y: number } | null) {
    tabTearDragPoint.value = point
  }

  function focusViewportWindow(tabId: string) {
    nextViewportZ += 1
    detachedWindows.value = detachedWindows.value.map((w) =>
      w.tab.id === tabId ? { ...w, zIndex: nextViewportZ } : w
    )
  }

  function handleTabTearOff(payload: { tab: FlowDeskTabItem; x: number; y: number }) {
    tabTearDragPoint.value = null
    const { tab, x, y } = payload
    const existing = detachedWindows.value.find((w) => w.tab.id === tab.id)
    if (existing) {
      focusViewportWindow(tab.id)
      return
    }
    if (detachedWindows.value.length >= maxWindows) {
      flowDeskMessage.warning(`最多同时开启 ${maxWindows} 个多视口窗口`)
      return
    }
    const snap: ViewportSnapMode = viewportLayerRef.value?.detectSnapAtClientPoint(x, y) || 'float'
    const rect = viewportLayerRef.value?.rectForSnap(snap, { x, y }) || { x: 80, y: 40, w: 720, h: 520 }
    nextViewportZ += 1
    detachedWindows.value = [
      ...detachedWindows.value,
      {
        tab: { ...tab },
        x: rect.x,
        y: rect.y,
        w: rect.w,
        h: rect.h,
        snap,
        zIndex: nextViewportZ
      }
    ]
    const idx = options.tabs.value.findIndex((t) => t.id === tab.id)
    if (idx >= 0) {
      const nextTabs = options.tabs.value.filter((t) => t.id !== tab.id)
      options.tabs.value = nextTabs
      if (options.activeTabId.value === tab.id) {
        options.activeTabId.value = nextTabs[Math.max(0, idx - 1)]?.id || nextTabs[0]?.id || ''
      }
      options.saveTabsToStorage()
    }
  }

  function updateViewportWindow(updated: DetachedViewportWindow) {
    detachedWindows.value = detachedWindows.value.map((w) =>
      w.tab.id === updated.tab.id ? updated : w
    )
  }

  function dockViewportWindow(tabId: string) {
    const win = detachedWindows.value.find((w) => w.tab.id === tabId)
    if (!win) return
    detachedWindows.value = detachedWindows.value.filter((w) => w.tab.id !== tabId)
    if (!options.tabs.value.some((t) => t.id === win.tab.id)) {
      options.tabs.value = [...options.tabs.value, win.tab]
    }
    options.activeTabId.value = win.tab.id
    options.saveTabsToStorage()
  }

  function closeViewportWindow(tabId: string) {
    detachedWindows.value = detachedWindows.value.filter((w) => w.tab.id !== tabId)
  }

  function tileViewportGrid() {
    const count = detachedWindows.value.length
    if (count === 0) return
    const slots: ViewportSnapMode[] =
      count === 1 ? ['max']
        : count === 2 ? ['left', 'right']
          : ['tl', 'tr', 'bl', 'br']
    detachedWindows.value = detachedWindows.value.map((w, i) => ({
      ...w,
      snap: slots[i] || 'br'
    }))
  }

  return {
    viewportLayerRef,
    detachedWindows,
    tabTearDragPoint,
    handleTabTearPreview,
    handleTabTearOff,
    focusViewportWindow,
    updateViewportWindow,
    dockViewportWindow,
    closeViewportWindow,
    tileViewportGrid
  }
}
