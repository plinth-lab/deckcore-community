/** Owns table layout, display preferences and persisted search presets for a schema page. */
import { computed, ref } from 'vue'
import { flowDeskMessage } from '../services/flowDeskAlert'
import type {
  FlowDeskColumn,
  FlowDeskPageSchema,
  FlowDeskSearchPreset,
  FlowDeskSearchPresetLayout,
  DeckCoreTablePreferences
} from '../schema/types'
import { flowDeskErrorMessage, isAuthExpiredError } from '../services/http'
import { normalizeFreezeCount, resolveFreezePreferenceValue } from '../services/schemaPageHelpers'
import { loadTablePreferences, saveTablePreferences } from '../services/tablePreferences'
import {
  DEFAULT_DISPLAY_PREFERENCES,
  displayPreferenceScope,
  loadFlowDeskDisplayPreferences,
  saveFlowDeskDisplayPreferences,
  type FlowDeskDisplayPreferences
} from '../runtime/preferences/displayPreferences'
import type { ComputedRef, Ref } from 'vue'

export interface DeckCoreSchemaPagePreferencesOptions {
  schema: Ref<FlowDeskPageSchema | null>
  subjectCacheKey: () => string | undefined
  isMobileViewport: Ref<boolean>
  filters: Record<string, unknown>
  fullySelectedFilterKeys: Ref<string[]>
  replaceFilters: (filters: Record<string, unknown>, shouldEmit: boolean) => void
  fullySelectedFilterKeysParam: string
  disableRemote?: () => boolean
  sortState?: { key: string; order: 'asc' | 'desc' | '' }
  onApplySortState?: (sort: { key: string; order: 'asc' | 'desc' | '' }) => void
  onResetDefault?: () => void
}

export interface DeckCoreSchemaPagePreferencesReturn {
  tablePreferences: Ref<DeckCoreTablePreferences>
  displayPreferences: Ref<FlowDeskDisplayPreferences>
  temporaryFreezeLeft: Ref<number | null>
  temporaryFreezeRight: Ref<number | null>
  effectiveFreezeLeft: ComputedRef<number | null>
  effectiveFreezeRight: ComputedRef<number | null>
  activePresetKey: ComputedRef<string>
  hasCustomLayout: ComputedRef<boolean>
  pageDisplayStyle: ComputedRef<Record<string, string>>
  orderedColumns: ComputedRef<FlowDeskColumn[]>
  lockedColumnKeys: ComputedRef<string[]>
  visibleColumnKeys: ComputedRef<string[]>
  loadPreferences: () => Promise<void>
  setVisibleColumnKeys: (columnKeys: string[]) => void
  setColumnOrder: (orderKeys: string[]) => void
  setColumnWidth: (columnKey: string, width: number) => void
  resetColumnWidths: () => void
  setTemporaryFreeze: (leftCount: number) => void
  setTemporaryFreezeRight: (rightCount: number) => void
  setDisplayPreferences: (preferences: FlowDeskDisplayPreferences) => void
  handleDisplayPreferencesEvent: (event: Event) => void
  saveSearchPreset: (payload: string | { name: string; includeLayout?: boolean }) => void
  applySearchPreset: (presetOrFilters: FlowDeskSearchPreset | Record<string, unknown>) => void
  deleteSearchPreset: (key: string) => void
  resetDefaultPreset: () => void
}

/**
 * Maintains persisted table layout, display scaling and search presets.
 * Receives live schema/filter/viewport state, subject lookup and filter replacement callback.
 * Returns layout state and preference operations; the page coordinates lifecycle listeners.
 */
export function useDeckCoreSchemaPagePreferences(options: DeckCoreSchemaPagePreferencesOptions): DeckCoreSchemaPagePreferencesReturn {
  const {
    schema,
    isMobileViewport,
    filters,
    fullySelectedFilterKeys,
    replaceFilters
  } = options

  const tablePreferences = ref<DeckCoreTablePreferences>({})
  const displayPreferences = ref<FlowDeskDisplayPreferences>(loadFlowDeskDisplayPreferences(
    localStorage,
    options.subjectCacheKey()
  ))

  const temporaryFreezeLeft = ref<number | null>(null)
  const temporaryFreezeRight = ref<number | null>(null)

  const effectiveFreezeLeft = computed(() => freezePreferenceValue(
    temporaryFreezeLeft.value,
    tablePreferences.value.columns?.freeze?.left
  ))

  const effectiveFreezeRight = computed(() => freezePreferenceValue(
    temporaryFreezeRight.value,
    tablePreferences.value.columns?.freeze?.right
  ))

  const activePresetKey = computed(() => tablePreferences.value.search?.activePresetKey || '')

  const hasCustomLayout = computed(() => Boolean(
    tablePreferences.value.columns?.visibleKeys?.length
    || tablePreferences.value.columns?.orderKeys?.length
    || Object.keys(tablePreferences.value.columns?.widths || {}).length
    || temporaryFreezeLeft.value !== null
    || temporaryFreezeRight.value !== null
    || tablePreferences.value.columns?.freeze?.left !== undefined
    || tablePreferences.value.columns?.freeze?.right !== undefined
    || activePresetKey.value
  ))

  const pageDisplayStyle = computed(() => {
    const pageScale = displayPreferences.value.pageScale || DEFAULT_DISPLAY_PREFERENCES.pageScale
    const fontScale = displayPreferences.value.tableFontScale || DEFAULT_DISPLAY_PREFERENCES.tableFontScale
    return {
      '--fd-page-scale': String(pageScale),
      '--fd-table-font-scale': String(fontScale),
      '--fd-page-font-size': `${Math.round(13 * pageScale)}px`,
      '--fd-page-small-font-size': `${Math.round(12 * pageScale)}px`,
      '--fd-page-control-height': `${Math.round(30 * pageScale)}px`,
      '--fd-control-height': `${Math.round(30 * pageScale)}px`
    }
  })

  const orderedColumns = computed(() => {
    const columns = schema.value?.table.columns || []
    const orderKeys = tablePreferences.value.columns?.orderKeys || []
    if (!orderKeys.length) {
      return columns
    }

    const columnMap = new Map(columns.map((column) => [column.key, column]))
    const ordered = orderKeys
      .map((key) => columnMap.get(key))
      .filter((column): column is NonNullable<typeof columns[number]> => Boolean(column))
    const missing = columns.filter((column) => !orderKeys.includes(column.key))
    return [...ordered, ...missing]
  })

  const lockedColumnKeys = computed(() => {
    if (!schema.value?.table.freeze?.columns?.lockVisibility) {
      return []
    }
    const frozenCount = schema.value.table.freeze.columns.left || 0
    return schema.value.table.columns
      .slice(0, frozenCount)
      .map((column) => column.key)
  })

  const visibleColumnKeys = computed(() => {
    const columns = schema.value?.table.columns || []
    const fallbackKeys = columns.map((column) => column.key)
    const configuredKeys = tablePreferences.value.columns?.visibleKeys
    const visibleSet = new Set(configuredKeys?.length ? configuredKeys : fallbackKeys)
    lockedColumnKeys.value.forEach((columnKey) => visibleSet.add(columnKey))
    // Row operations are business capabilities, so stale saved preferences cannot hide newly added actions.
    columns.filter((column) => column.type === 'actions').forEach((column) => visibleSet.add(column.key))
    return orderedColumns.value
      .filter((column) => visibleSet.has(column.key))
      .map((column) => column.key)
  })

  async function loadPreferences() {
    const currentSchema = schema.value
    if (options.disableRemote?.() || !currentSchema || !currentSchema.features?.tablePreferences) {
      tablePreferences.value = {}
      return
    }

    try {
      const preferences = await loadTablePreferences(currentSchema)
      if (schema.value !== currentSchema) {
        return
      }
      tablePreferences.value = preferences
    } catch (err) {
      if (schema.value !== currentSchema) {
        return
      }
      tablePreferences.value = {}
      if (!isAuthExpiredError(err)) {
        flowDeskMessage.warning(flowDeskErrorMessage(err, '表格偏好加载失败，已使用默认设置'))
      }
    }
  }

  async function persistPreferences(nextPreferences: DeckCoreTablePreferences) {
    if (options.disableRemote?.() || !schema.value || !schema.value.features?.tablePreferences) {
      tablePreferences.value = nextPreferences
      return
    }

    tablePreferences.value = nextPreferences
    try {
      await saveTablePreferences(schema.value, nextPreferences)
    } catch (err) {
      if (!isAuthExpiredError(err)) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '表格偏好保存失败'))
      }
    }
  }

  function setVisibleColumnKeys(columnKeys: string[]) {
    if (!schema.value) {
      return
    }

    const validKeys = orderedColumns.value.map((column) => column.key)
    const visibleSet = new Set(columnKeys)
    lockedColumnKeys.value.forEach((columnKey) => visibleSet.add(columnKey))
    persistPreferences({
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        visibleKeys: validKeys.filter((columnKey) => visibleSet.has(columnKey))
      }
    })
  }

  function setColumnOrder(orderKeys: string[]) {
    if (!schema.value) {
      return
    }

    const validKeys = schema.value.table.columns.map((column) => column.key)
    const nextOrderKeys = orderKeys.filter((columnKey) => validKeys.includes(columnKey))
    if (nextOrderKeys.length === 0) {
      return
    }

    const frozenCount = schema.value.table.freeze?.columns?.left || 0
    const lockReorder = schema.value.table.freeze?.columns?.lockReorder === true
    const lockedKeys = lockReorder ? schema.value.table.columns.slice(0, frozenCount).map((column) => column.key) : []
    const dedupedOrderKeys = [
      ...lockedKeys,
      ...nextOrderKeys.filter((columnKey) => !lockedKeys.includes(columnKey)),
      ...validKeys.filter((columnKey) => !nextOrderKeys.includes(columnKey) && !lockedKeys.includes(columnKey))
    ]

    tablePreferences.value = {
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        orderKeys: dedupedOrderKeys
      }
    }

    persistPreferences({
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        orderKeys: dedupedOrderKeys
      }
    })
  }

  function setColumnWidth(columnKey: string, width: number) {
    if (!schema.value || width <= 0) {
      return
    }

    const resizedKeys = Array.from(new Set([
      ...(tablePreferences.value.columns?.resizedKeys || []),
      columnKey
    ]))

    persistPreferences({
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        widths: {
          ...tablePreferences.value.columns?.widths,
          [columnKey]: width
        },
        resizedKeys
      }
    })
  }

  function resetColumnWidths() {
    if (!schema.value) {
      return
    }

    persistPreferences({
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        widths: {},
        resizedKeys: []
      }
    })
  }

  function setTemporaryFreeze(leftCount: number) {
    const normalizedCount = normalizeFreezeCount(leftCount)
    temporaryFreezeLeft.value = normalizedCount
    persistFreezePreferences({ left: normalizedCount })
  }

  function setTemporaryFreezeRight(rightCount: number) {
    const normalizedCount = normalizeFreezeCount(rightCount)
    temporaryFreezeRight.value = normalizedCount
    persistFreezePreferences({ right: normalizedCount })
  }

  function persistFreezePreferences(freeze: {
    left?: number
    right?: number
  }) {
    persistPreferences({
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        freeze: {
          ...tablePreferences.value.columns?.freeze,
          ...freeze
        }
      }
    })
  }

  function freezePreferenceValue(sessionValue: number | null, storedValue: unknown) {
    return resolveFreezePreferenceValue(sessionValue, storedValue, isMobileViewport.value)
  }

  function setDisplayPreferences(preferences: FlowDeskDisplayPreferences) {
    displayPreferences.value = saveFlowDeskDisplayPreferences(
      localStorage,
      options.subjectCacheKey() || '',
      preferences
    )
  }

  function handleDisplayPreferencesEvent(event: Event) {
    const detail = (event as CustomEvent<{
      scope?: string
      preferences?: FlowDeskDisplayPreferences
    }>).detail
    if (!detail || detail.scope !== displayPreferenceScope(options.subjectCacheKey() || '') || !detail.preferences) {
      return
    }
    displayPreferences.value = detail.preferences
  }

  /**
   * Captures current filters (excluding transient date ranges) and optionally
   * the current column order/visibility/widths/freeze/sort snapshot under a named preset.
   */
  function saveSearchPreset(payload: string | { name: string; includeLayout?: boolean }) {
    if (!schema.value) {
      return
    }
    const rawName = typeof payload === 'string' ? payload : payload.name
    const includeLayout = typeof payload === 'string' ? true : payload.includeLayout !== false
    const trimmedName = rawName.trim()
    if (!trimmedName) {
      return
    }
    const currentPresets = tablePreferences.value.search?.presets || []
    const existingIndex = currentPresets.findIndex((item) => item.name === trimmedName)
    if (existingIndex === -1 && currentPresets.length >= 10) {
      flowDeskMessage.warning('最多保存 10 个组合缓存，请先删除旧缓存')
      return
    }
    const presetFilters = buildPresetFilters()
    const layout = includeLayout ? buildPresetLayoutSnapshot() : undefined
    const existing = existingIndex >= 0 ? currentPresets[existingIndex] : null
    const preset: FlowDeskSearchPreset = {
      key: existing ? existing.key : `preset-${Date.now()}`,
      name: trimmedName,
      filters: presetFilters,
      ...(layout ? { layout } : {})
    }
    const nextPresets = existingIndex >= 0
      ? currentPresets.map((item, idx) => (idx === existingIndex ? preset : item))
      : [...currentPresets, preset]
    persistPreferences({
      ...tablePreferences.value,
      search: {
        ...tablePreferences.value.search,
        activePresetKey: preset.key,
        presets: nextPresets
      }
    })
    flowDeskMessage.success(existing ? `组合缓存「${trimmedName}」已更新` : `组合缓存「${trimmedName}」已添加`)
  }

  function buildPresetLayoutSnapshot(): FlowDeskSearchPresetLayout {
    const widths = tablePreferences.value.columns?.widths
    const hasWidths = widths && Object.keys(widths).length > 0
    const sortState = options.sortState
    const freezeLeft = effectiveFreezeLeft.value
    const freezeRight = effectiveFreezeRight.value
    return {
      orderKeys: orderedColumns.value.map((col) => col.key),
      visibleKeys: visibleColumnKeys.value.slice(),
      ...(hasWidths ? { widths: { ...widths } } : {}),
      ...(freezeLeft !== null || freezeRight !== null ? {
        freeze: {
          ...(freezeLeft !== null ? { left: freezeLeft } : {}),
          ...(freezeRight !== undefined && freezeRight !== null ? { right: freezeRight } : {})
        }
      } : {}),
      // Always encode sort (including cleared `{ key: '', order: '' }`) when sortState is tracked
      // so restoring an unsorted preset explicitly clears any currently active table sort.
      ...(sortState ? {
        sort: {
          key: sortState.key || '',
          order: sortState.order || ''
        }
      } : {})
    }
  }

  /**
   * Restores a saved filter preset and, when present, its bundled column layout,
   * freeze state, and active sort column while preserving locked schema columns.
   */
  function applySearchPreset(presetOrFilters: FlowDeskSearchPreset | Record<string, unknown>) {
    const isPresetObject = Boolean(
      presetOrFilters
      && typeof presetOrFilters === 'object'
      && 'filters' in presetOrFilters
      && typeof (presetOrFilters as FlowDeskSearchPreset).key === 'string'
      && (presetOrFilters as FlowDeskSearchPreset).filters
      && typeof (presetOrFilters as FlowDeskSearchPreset).filters === 'object'
    )
    const preset = isPresetObject ? (presetOrFilters as FlowDeskSearchPreset) : null
    const nextFilters = preset ? preset.filters : (presetOrFilters as Record<string, unknown>)
    replaceFilters(nextFilters || {}, true)

    let nextColumns = tablePreferences.value.columns
    if (preset?.layout && schema.value) {
      const schemaColumns = schema.value.table.columns
      const validSet = new Set(schemaColumns.map((col) => col.key))
      const layout = preset.layout
      const frozenCount = schema.value.table.freeze?.columns?.left || 0
      const lockReorder = schema.value.table.freeze?.columns?.lockReorder === true
      const lockedOrderKeys = lockReorder
        ? schemaColumns.slice(0, frozenCount).map((col) => col.key)
        : []
      const sanitizedOrder = Array.isArray(layout.orderKeys)
        ? layout.orderKeys.filter((k) => validSet.has(k))
        : (tablePreferences.value.columns?.orderKeys || [])
      const mergedOrder = sanitizedOrder.length > 0
        ? [
            ...lockedOrderKeys,
            ...sanitizedOrder.filter((k) => !lockedOrderKeys.includes(k)),
            ...schemaColumns.map((c) => c.key).filter((k) => !sanitizedOrder.includes(k) && !lockedOrderKeys.includes(k))
          ]
        : undefined
      const sanitizedVisible = Array.isArray(layout.visibleKeys)
        ? layout.visibleKeys.filter((k) => validSet.has(k))
        : undefined
      const sanitizedWidths: Record<string, number> = {}
      if (layout.widths) {
        Object.entries(layout.widths).forEach(([k, w]) => {
          if (validSet.has(k) && typeof w === 'number' && w > 0) {
            sanitizedWidths[k] = w
          }
        })
      }
      const nextFreezeLeft = layout.freeze?.left !== undefined
        ? normalizeFreezeCount(layout.freeze.left)
        : undefined
      const nextFreezeRight = layout.freeze?.right !== undefined
        ? normalizeFreezeCount(layout.freeze.right)
        : undefined
      temporaryFreezeLeft.value = nextFreezeLeft ?? null
      temporaryFreezeRight.value = nextFreezeRight ?? null
      nextColumns = {
        ...tablePreferences.value.columns,
        ...(mergedOrder ? { orderKeys: mergedOrder } : {}),
        ...(sanitizedVisible && sanitizedVisible.length > 0 ? { visibleKeys: sanitizedVisible } : {}),
        widths: sanitizedWidths,
        resizedKeys: Object.keys(sanitizedWidths),
        freeze: {
          ...(nextFreezeLeft !== undefined ? { left: nextFreezeLeft } : {}),
          ...(nextFreezeRight !== undefined ? { right: nextFreezeRight } : {})
        }
      }
      if (options.onApplySortState) {
        options.onApplySortState(layout.sort || { key: '', order: '' })
      }
    }

    persistPreferences({
      ...tablePreferences.value,
      ...(nextColumns ? { columns: nextColumns } : {}),
      search: {
        ...tablePreferences.value.search,
        activePresetKey: preset ? preset.key : tablePreferences.value.search?.activePresetKey
      }
    })
  }

  /** Restores default column visibility, order, widths, freeze settings and triggers filter reset. */
  function resetDefaultPreset() {
    temporaryFreezeLeft.value = null
    temporaryFreezeRight.value = null
    persistPreferences({
      ...tablePreferences.value,
      columns: {},
      search: {
        ...tablePreferences.value.search,
        activePresetKey: undefined
      }
    })
    options.onResetDefault?.()
    flowDeskMessage.success('已恢复默认筛选与列布局')
  }

  function deleteSearchPreset(key: string) {
    const currentPresets = tablePreferences.value.search?.presets || []
    const nextPresets = currentPresets.filter((preset) => preset.key !== key)
    persistPreferences({
      ...tablePreferences.value,
      search: {
        ...tablePreferences.value.search,
        activePresetKey: tablePreferences.value.search?.activePresetKey === key
          ? undefined
          : tablePreferences.value.search?.activePresetKey,
        presets: nextPresets
      }
    })
    flowDeskMessage.success('组合缓存已删除')
  }

  function buildPresetFilters() {
    if (!schema.value) {
      return { ...filters }
    }
    const dateKeys = new Set(
      schema.value.filters
        .filter((field) => field.type === 'dateRange' || field.type === 'monthRange' || field.type === 'dateTimeRange')
        .map((field) => field.key)
    )
    const presetFilters = Object.keys(filters).reduce<Record<string, unknown>>((result, key) => {
      if (!dateKeys.has(key)) {
        result[key] = filters[key]
      }
      return result
    }, {})
    if (fullySelectedFilterKeys.value.length > 0) {
      presetFilters[options.fullySelectedFilterKeysParam] = fullySelectedFilterKeys.value.slice()
    }
    return presetFilters
  }

  return {
    tablePreferences,
    displayPreferences,
    temporaryFreezeLeft,
    temporaryFreezeRight,
    effectiveFreezeLeft,
    effectiveFreezeRight,
    activePresetKey,
    hasCustomLayout,
    pageDisplayStyle,
    orderedColumns,
    lockedColumnKeys,
    visibleColumnKeys,
    loadPreferences,
    setVisibleColumnKeys,
    setColumnOrder,
    setColumnWidth,
    resetColumnWidths,
    setTemporaryFreeze,
    setTemporaryFreezeRight,
    setDisplayPreferences,
    handleDisplayPreferencesEvent,
    saveSearchPreset,
    applySearchPreset,
    deleteSearchPreset,
    resetDefaultPreset
  }
}
