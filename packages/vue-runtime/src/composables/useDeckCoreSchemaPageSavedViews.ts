/** Owns saved-view storage, snapshot application and clipboard sharing for a schema page. */
import { computed, ref, watch } from 'vue'
import type { FlowDeskColumn, FlowDeskPageSchema, DeckCoreTablePreferences } from '../schema/types'
import { createSavedViewsStore, type FlowDeskSavedView } from '../services/savedViews'
import { getFlowDeskThemeState, patchFlowDeskTheme } from '../theme/themeRuntime'
import { copyTextOffline } from '../services/devToolbox'
import { flowDeskToast } from '../services/flowDeskAlert'
import type { ComputedRef, Ref } from 'vue'

export interface DeckCoreSchemaPageSavedViewsOptions {
  schema: Ref<FlowDeskPageSchema | null>
  schemaApi: () => string
  filters: Record<string, unknown>
  tablePreferences: Ref<DeckCoreTablePreferences>
  visibleColumnKeys: Readonly<Ref<string[]>>
  orderedColumns: Readonly<Ref<FlowDeskColumn[]>>
  effectiveFreezeLeft: Readonly<Ref<number | null>>
  sortState: {
    key: string
    order: 'asc' | 'desc' | ''
  }
  setFilter: (key: string, value: unknown) => void
  setVisibleColumnKeys: (keys: string[]) => void
  setColumnWidth: (key: string, width: number) => void
  setTemporaryFreeze: (count: number) => void
  search: () => void
  resetFilters: () => void
}

export interface DeckCoreSchemaPageSavedViewsReturn {
  savedViewsList: Ref<FlowDeskSavedView[]>
  activeSavedViewId: Ref<string | null>
  savedViewsPageKey: ComputedRef<string>
  handleSaveCurrentView: (name: string) => void
  handleApplySavedView: (view: FlowDeskSavedView) => void
  handleResetSavedView: () => void
  handleRenameSavedView: (id: string, name: string) => void
  handleRemoveSavedView: (id: string) => void
  handleCopySavedViewShare: (view: FlowDeskSavedView) => Promise<void>
}

/**
 * Maintains page-scoped saved views and applies or shares their snapshots.
 * Receives live table/filter/sort state and explicit layout, search and reset operations.
 * Returns the view list, active view and handlers consumed by the saved-views toolbar.
 */
export function useDeckCoreSchemaPageSavedViews(options: DeckCoreSchemaPageSavedViewsOptions): DeckCoreSchemaPageSavedViewsReturn {
  const {
    schema,
    filters,
    tablePreferences,
    visibleColumnKeys,
    orderedColumns,
    effectiveFreezeLeft,
    sortState,
    setFilter,
    setVisibleColumnKeys,
    setColumnWidth,
    setTemporaryFreeze,
    search,
    resetFilters
  } = options

  const savedViewsList = ref<FlowDeskSavedView[]>([])
  const activeSavedViewId = ref<string | null>(null)

  const savedViewsPageKey = computed(() => String(schema.value?.page?.key || options.schemaApi() || '').trim())
  const savedViewsStore = computed(() => savedViewsPageKey.value ? createSavedViewsStore(savedViewsPageKey.value) : null)

  function refreshSavedViews() {
    savedViewsList.value = savedViewsStore.value ? savedViewsStore.value.list() : []
  }

  watch(savedViewsPageKey, () => {
    activeSavedViewId.value = null
    refreshSavedViews()
  }, { immediate: true })

  function handleSaveCurrentView(name: string) {
    const store = savedViewsStore.value
    if (!store) return
    const created = store.save(name, {
      filters: { ...filters },
      visibleColumns: [...visibleColumnKeys.value],
      columnWidths: tablePreferences.value.columns?.widths ? { ...tablePreferences.value.columns.widths } : undefined,
      pinnedColumns: orderedColumns.value.slice(0, effectiveFreezeLeft.value ?? 0).map((c) => c.key),
      sort: sortState.key ? { prop: sortState.key, order: sortState.order } : null,
      density: getFlowDeskThemeState().value.density
    })
    refreshSavedViews()
    activeSavedViewId.value = created.id
    flowDeskToast.success(`已保存视图「${created.name}」`)
  }

  function handleApplySavedView(view: FlowDeskSavedView) {
    activeSavedViewId.value = view.id
    const snap = view.snapshot || {}
    if (snap.filters && typeof snap.filters === 'object') {
      const nextKeys = new Set(Object.keys(snap.filters))
      for (const existingKey of Object.keys(filters)) {
        if (!nextKeys.has(existingKey)) {
          delete filters[existingKey]
        }
      }
      for (const [k, v] of Object.entries(snap.filters)) {
        setFilter(k, v)
      }
    }
    if (Array.isArray(snap.visibleColumns) && snap.visibleColumns.length > 0) {
      setVisibleColumnKeys(snap.visibleColumns)
    }
    if (snap.columnWidths && typeof snap.columnWidths === 'object') {
      for (const [colKey, width] of Object.entries(snap.columnWidths)) {
        if (typeof width === 'number' && Number.isFinite(width) && width > 0) {
          setColumnWidth(colKey, width)
        }
      }
    }
    if (Array.isArray(snap.pinnedColumns)) {
      setTemporaryFreeze(snap.pinnedColumns.length)
    }
    if (snap.density) {
      patchFlowDeskTheme({ density: snap.density })
    }
    if (snap.sort && snap.sort.prop) {
      sortState.key = snap.sort.prop
      sortState.order = snap.sort.order === 'asc' || snap.sort.order === 'desc' ? snap.sort.order : ''
    } else if (snap.sort === null) {
      sortState.key = ''
      sortState.order = ''
    }
    void search()
  }

  function handleResetSavedView() {
    activeSavedViewId.value = null
    resetFilters()
  }

  function handleRenameSavedView(id: string, name: string) {
    const store = savedViewsStore.value
    if (!store) return
    store.rename(id, name)
    refreshSavedViews()
  }

  function handleRemoveSavedView(id: string) {
    const store = savedViewsStore.value
    if (!store) return
    store.remove(id)
    if (activeSavedViewId.value === id) {
      activeSavedViewId.value = null
    }
    refreshSavedViews()
  }

  async function handleCopySavedViewShare(view: FlowDeskSavedView) {
    const store = savedViewsStore.value
    if (!store) return
    const payload = store.buildSharePayload(view)
    const ok = await copyTextOffline(payload)
    if (ok) {
      flowDeskToast.success(`已复制视图「${view.name}」分享口令`)
    } else {
      flowDeskToast.warning('剪贴板不可用，请手动复制')
    }
  }

  return {
    savedViewsList,
    activeSavedViewId,
    savedViewsPageKey,
    handleSaveCurrentView,
    handleApplySavedView,
    handleResetSavedView,
    handleRenameSavedView,
    handleRemoveSavedView,
    handleCopySavedViewShare
  }
}
