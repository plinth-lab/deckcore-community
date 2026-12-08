/**
 * Search form composable for responsive row width measurement, global Enter/Esc
 * keyboard shortcuts, and periodic session-selector refresh binding.
 */
import { computed, nextTick, ref, type Ref } from 'vue'
import type { FlowDeskFilter } from '../schema/types'
import { buildSearchLayoutRows } from '../services/searchLayout'
import { hasOpenFlowDeskDialog } from '../services/keyboardScope'

const DEFAULT_SEARCH_ROW_WIDTH = 1700

export interface UseSearchFormLayoutAndShortcutsOptions {
  filters: () => FlowDeskFilter[]
  searchWidth: () => number | undefined
  openVirtualTreePopovers: Ref<Record<string, boolean>>
  setSelectQuery: (field: FlowDeskFilter, value: unknown) => void
  detachOptionPanelWidth: (fieldKey: string) => void
  closeVirtualTreePopoverOnOutside: (event: PointerEvent) => void
  onSearch: () => void
  onSelectorRefreshTick: () => void
  isDisposed: () => boolean
}

/**
 * Manages responsive row wrapping via ResizeObserver, global Enter/Esc search
 * keyboard shortcuts, and background selector refresh intervals.
 */
export function useSearchFormLayoutAndShortcuts(options: UseSearchFormLayoutAndShortcutsOptions) {
  const searchPanelRef = ref<HTMLElement>()
  const searchMaxRowWidth = ref(DEFAULT_SEARCH_ROW_WIDTH)
  const layoutRows = computed(() => buildSearchLayoutRows(options.filters(), 8, searchMaxRowWidth.value))

  let searchRowWidthRaf = 0
  let globalSearchKeydownBound = false
  let pointerdownBound = false
  let selectorRefreshTimer: ReturnType<typeof setInterval> | undefined

  const searchPanelResizeObserver = typeof ResizeObserver === 'undefined'
    ? null
    : new ResizeObserver(() => scheduleSearchMaxRowWidth())

  /**
   * Wrap within the host content width and the configured maximum. Controls wider
   * than that budget remain scrollable inside the search panel.
   */
  function updateSearchMaxRowWidth() {
    const element = searchPanelRef.value
    if (!element || element.clientWidth <= 0) {
      return
    }
    const style = window.getComputedStyle(element)
    const contentWidth = element.clientWidth
      - Number.parseFloat(style.paddingLeft || '0')
      - Number.parseFloat(style.paddingRight || '0')
    const configuredWidth = Number(options.searchWidth() || DEFAULT_SEARCH_ROW_WIDTH)
    const measuredWidth = contentWidth > 0 ? Math.round(contentWidth) : 0
    // Wrap against the actual host, including sidebar space. Explicitly wide
    // controls can still scroll inside the panel, without widening every row.
    const nextWidth = measuredWidth > 0
      ? Math.min(configuredWidth, measuredWidth)
      : configuredWidth
    if (nextWidth !== searchMaxRowWidth.value) {
      searchMaxRowWidth.value = nextWidth
    }
  }

  function scheduleSearchMaxRowWidth() {
    // Measure immediately when the host already has layout geometry so initial
    // paint never flashes at DEFAULT_SEARCH_ROW_WIDTH (1700px) or stalls under background rAF throttling.
    if (searchPanelRef.value && searchPanelRef.value.clientWidth > 0) {
      cancelScheduledSearchMaxRowWidth()
      updateSearchMaxRowWidth()
      return
    }
    if (typeof window === 'undefined' || typeof window.requestAnimationFrame !== 'function') {
      updateSearchMaxRowWidth()
      return
    }
    if (searchRowWidthRaf) {
      return
    }
    searchRowWidthRaf = window.requestAnimationFrame(() => {
      searchRowWidthRaf = 0
      updateSearchMaxRowWidth()
    })
  }

  function cancelScheduledSearchMaxRowWidth() {
    if (searchRowWidthRaf && typeof window !== 'undefined') {
      window.cancelAnimationFrame(searchRowWidthRaf)
      searchRowWidthRaf = 0
    }
  }

  function blurActiveSearchControl() {
    const blurCurrent = () => {
      const active = typeof document !== 'undefined' ? document.activeElement : null
      if (!(active instanceof HTMLElement) || active === document.body) {
        return
      }
      const inSearch = Boolean(searchPanelRef.value && searchPanelRef.value.contains(active))
      const inPopper = Boolean(active.closest('.fd-virtual-tree-select-popper'))
      if (inSearch || inPopper) {
        active.blur()
      }
    }
    blurCurrent()
    void nextTick(blurCurrent)
    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(blurCurrent)
    }
  }

  function closeOpenVirtualTrees() {
    options.openVirtualTreePopovers.value = {}
    options.filters().forEach((field) => {
      options.setSelectQuery(field, '')
      options.detachOptionPanelWidth(field.key)
    })
  }

  function handleGlobalSearchKeydown(event: KeyboardEvent) {
    if (event.isComposing) {
      return
    }
    if (event.key === 'Escape') {
      if (Object.values(options.openVirtualTreePopovers.value).some(Boolean)) {
        closeOpenVirtualTrees()
      }
      const active = typeof document !== 'undefined' ? document.activeElement : null
      if (active instanceof HTMLElement && active !== document.body) {
        active.blur()
      }
      return
    }
    if (event.key !== 'Enter') {
      return
    }
    if (!searchPanelRef.value?.isConnected || searchPanelRef.value.offsetParent === null) {
      return
    }
    if (hasOpenFlowDeskDialog()) {
      return
    }
    if (Object.values(options.openVirtualTreePopovers.value).some(Boolean)) {
      closeOpenVirtualTrees()
      blurActiveSearchControl()
      event.preventDefault()
      options.onSearch()
      return
    }
    if (event.defaultPrevented) {
      return
    }
    event.preventDefault()
    options.onSearch()
  }

  function bindGlobalSearchKeydown() {
    if (globalSearchKeydownBound) {
      return
    }
    document.addEventListener('keydown', handleGlobalSearchKeydown)
    globalSearchKeydownBound = true
  }

  function unbindGlobalSearchKeydown() {
    if (!globalSearchKeydownBound) {
      return
    }
    document.removeEventListener('keydown', handleGlobalSearchKeydown)
    globalSearchKeydownBound = false
  }

  function startSelectorRefreshTimer() {
    if (selectorRefreshTimer || options.isDisposed()) {
      return
    }
    selectorRefreshTimer = setInterval(() => {
      if (typeof document !== 'undefined' && document.hidden) {
        return
      }
      options.onSelectorRefreshTick()
    }, 30_000)
  }

  function stopSelectorRefreshTimer() {
    if (selectorRefreshTimer) {
      clearInterval(selectorRefreshTimer)
      selectorRefreshTimer = undefined
    }
  }

  function bindSearchInteractions() {
    if (!pointerdownBound) {
      document.addEventListener('pointerdown', options.closeVirtualTreePopoverOnOutside, true)
      pointerdownBound = true
    }
    bindGlobalSearchKeydown()
    if (searchPanelResizeObserver && searchPanelRef.value) {
      searchPanelResizeObserver.observe(searchPanelRef.value)
    }
    startSelectorRefreshTimer()
  }

  function unbindSearchInteractions() {
    stopSelectorRefreshTimer()
    searchPanelResizeObserver?.disconnect()
    if (pointerdownBound) {
      document.removeEventListener('pointerdown', options.closeVirtualTreePopoverOnOutside, true)
      pointerdownBound = false
    }
    unbindGlobalSearchKeydown()
  }

  return {
    searchPanelRef,
    searchMaxRowWidth,
    layoutRows,
    scheduleSearchMaxRowWidth,
    cancelScheduledSearchMaxRowWidth,
    updateSearchMaxRowWidth,
    blurActiveSearchControl,
    bindSearchInteractions,
    unbindSearchInteractions,
    stopSelectorRefreshTimer
  }
}
