/** Load subject-scoped column options and share cached cell formatting across table renderers. */
import type { ComputedRef, Ref } from 'vue'
import { computed, nextTick, ref } from 'vue'
import { readFlowDeskBootstrap } from '../bootstrap'
import { OptionDataRuntime } from '../runtime/options/OptionDataRuntime'
import { OptionStore } from '../runtime/options/OptionStore'
import type {
  FlowDeskColumn,
  FlowDeskLinkCellValue,
  FlowDeskMediaCellValue,
  FlowDeskOption,
  FlowDeskPageSchema
} from '../schema/types'
import { loadRemoteOptions as loadSharedRemoteOptions } from '../services/remoteOptions'
import { flattenOptions } from '../services/selectDisplay'
import type { FlowDeskMetricLineItem, TableCellFormatCache } from '../services/tableCellFormat'
import {
  formatCellValue,
  formatHtmlCellValue,
  formatLinkCell,
  formatOptionMappedText,
  formatPlainCellText,
  normalizeOptionItems,
  mediaCell as parseMediaCell,
  metricRows as resolveMetricRows,
  shouldMapColumnOptions
} from '../services/tableCellFormat'
import type { UseDeckCoreTableColumnsReturn } from './useDeckCoreTableColumns'

export interface UseDeckCoreTableColumnOptionsOptions {
  props: Readonly<{
    schema: FlowDeskPageSchema
    subjectCacheKey?: string
    optionDataRuntime?: OptionDataRuntime
  }>
  syncTableLayout: () => void
  cellFormatCache: TableCellFormatCache
  columns: Pick<UseDeckCoreTableColumnsReturn, 'visibleColumns' | 'scheduleInitialAutoColumnWidths'>
}

export interface UseDeckCoreTableColumnOptionsReturn {
  metricRows: (row: Record<string, unknown>, column: FlowDeskColumn) => FlowDeskMetricLineItem[]
  plainCellText: (row: Record<string, unknown>, column: FlowDeskColumn) => string
  columnOptionLabelMaps: ComputedRef<Record<string, Record<string, string>>>
  optionStore: OptionStore
  optionSubjectKey: (value?: string | undefined) => string
  remoteColumnOptions: Ref<Record<string, FlowDeskOption[]>>
  pendingColumnOptionApis: Set<string>
  loadVisibleColumnOptions: () => void
  cellActionOptions: (column: FlowDeskColumn) => FlowDeskOption[]
  hasPendingInitialColumnOptions: () => boolean
  htmlCellValue: (row: Record<string, unknown>, column: FlowDeskColumn) => string
  cellValue: (row: Record<string, unknown>, columnOrKey: FlowDeskColumn | string) => string
  linkCell: (row: Record<string, unknown>, key: string) => FlowDeskLinkCellValue
  mediaCell: (row: Record<string, unknown>, key: string) => FlowDeskMediaCellValue
}

/**
 * Load subject-scoped column options and share cached cell formatting across table renderers.
 * @param options Reactive schema and subject identity, shared format cache, and layout callbacks.
 * @returns Subject-scoped option state and consistent value, label, link, media, and metric formatters.
 */
export function useDeckCoreTableColumnOptions(options: UseDeckCoreTableColumnOptionsOptions): UseDeckCoreTableColumnOptionsReturn {
  const remoteColumnOptions = ref<Record<string, FlowDeskOption[]>>({})
  const optionStore = new OptionStore({ runtime: options.props.optionDataRuntime })
  const optionDataRuntime = optionStore.runtime
  const pendingColumnOptionApis = new Set<string>()

  const columnOptionLabelMaps = computed(() => {
    const maps: Record<string, Record<string, string>> = {}
    options.props.schema.table.columns.forEach((column) => {
      if (!shouldMapColumnOptions(column)) {
        return
      }
      const labels: Record<string, string> = {}
      flattenOptions(columnOptionItems(column)).forEach((option) => {
        labels[String(option.value)] = option.label
      })
      if (Object.keys(labels).length > 0) {
        maps[column.key] = labels
      }
    })
    return maps
  })

  function hasPendingInitialColumnOptions() {
    return options.columns.visibleColumns.value.some((column) => {
      return shouldMapColumnOptions(column)
        && Boolean(column.optionsApi)
        && !remoteColumnOptions.value[columnOptionCacheKey(column.optionsApi as string)]
        && pendingColumnOptionApis.has(columnOptionCacheKey(column.optionsApi as string))
    })
  }

  function cellActionOptions(column: FlowDeskColumn) {
    if (column.cellAction?.optionsApi) {
      const items = remoteColumnOptions.value[columnOptionCacheKey(column.cellAction.optionsApi)] || []
      return flattenOptions(items)
    }
    return column.cellAction?.options ? flattenOptions(column.cellAction.options.items || []) : flattenOptions(columnOptionItems(column))
  }

  function columnOptionItems(column: FlowDeskColumn): FlowDeskOption[] {
    if (Array.isArray(column.options)) {
      return column.options
    }
    if (column.options?.items?.length) {
      return column.options.items
    }
    if (column.optionsApi && remoteColumnOptions.value[columnOptionCacheKey(column.optionsApi)]) {
      return remoteColumnOptions.value[columnOptionCacheKey(column.optionsApi)]
    }
    return []
  }

  function loadVisibleColumnOptions() {
    const columnsByApi = new Map<string, FlowDeskColumn>()
    options.columns.visibleColumns.value
      .filter((column) => (shouldMapColumnOptions(column) || column.cellAction?.type === 'select') && Boolean(column.optionsApi || column.cellAction?.optionsApi))
      .forEach((column) => columnsByApi.set((column.optionsApi || column.cellAction?.optionsApi) as string, column))
    const apis = Array.from(new Set(options.columns.visibleColumns.value
      .filter((column) => (shouldMapColumnOptions(column) || column.cellAction?.type === 'select') && Boolean(column.optionsApi || column.cellAction?.optionsApi))
      .map((column) => (column.optionsApi || column.cellAction?.optionsApi) as string)))
    apis.forEach((api) => {
      const cacheKey = columnOptionCacheKey(api)
      if (remoteColumnOptions.value[cacheKey] || pendingColumnOptionApis.has(cacheKey)) {
        return
      }
      pendingColumnOptionApis.add(cacheKey)
      const column = columnsByApi.get(api)
      const source = column?.optionIdentity || api
      optionStore.loadSnapshot<FlowDeskOption>({
        key: cacheKey,
        subscriptionKey: JSON.stringify([optionSubjectKey(), source, api]),
        api,
        subjectCacheKey: String(options.props.subjectCacheKey || ''),
        sessionCache: Boolean(column?.optionSessionCache),
        sourceIdentity: source,
        normalizeItems: normalizeOptionItems,
        isCurrent: () => cacheKey === columnOptionCacheKey(api),
        loadFallback: () => loadOrdinaryColumnOptions(api),
        onUpdate: (items) => {
          remoteColumnOptions.value = { ...remoteColumnOptions.value, [cacheKey]: items }
          options.columns.scheduleInitialAutoColumnWidths()
          nextTick(options.syncTableLayout)
        },
        onInvalidate: () => {
          delete remoteColumnOptions.value[cacheKey]
          options.columns.scheduleInitialAutoColumnWidths()
          nextTick(options.syncTableLayout)
        }
      })
        .then((items) => {
          remoteColumnOptions.value = { ...remoteColumnOptions.value, [cacheKey]: items }
        })
        .catch(() => {
          if (!cacheKey.startsWith(`${optionSubjectKey()}|`))
            return
          remoteColumnOptions.value = { ...remoteColumnOptions.value, [cacheKey]: [] }
        })
        .finally(() => {
          pendingColumnOptionApis.delete(cacheKey)
          options.columns.scheduleInitialAutoColumnWidths()
          nextTick(options.syncTableLayout)
        })
    })
  }

  /** Share the search selector's complete single-request source so a table-first load
  * cannot cache a truncated first page under the same subject/API key. Failures
  * retain the raw cell value rather than exposing incomplete labels as complete. */
  function loadOrdinaryColumnOptions(api: string): Promise<FlowDeskOption[]> {
    return loadSharedRemoteOptions(optionDataRuntime, String(options.props.subjectCacheKey || 'anonymous'), api, {}, normalizeOptionItems)
  }

  function columnOptionCacheKey(api: string) {
    return `${optionSubjectKey()}|${api}`
  }

  function optionSubjectKey(value = options.props.subjectCacheKey) {
    const user = readFlowDeskBootstrap().user
    if (user?.subjectCacheKey && user.sessionRevision && user.subjectCacheKey === value) {
      return `${user.subjectCacheKey}:${user.sessionRevision}`
    }
    return String(value || 'anonymous')
  }

  function metricRows(row: Record<string, unknown>, column: FlowDeskColumn) {
    return resolveMetricRows(row, column, options.cellFormatCache)
  }

  function mediaCell(row: Record<string, unknown>, key: string) {
    return parseMediaCell(row, key, options.cellFormatCache)
  }

  function cellValue(row: Record<string, unknown>, columnOrKey: FlowDeskColumn | string) {
    return formatCellValue(row, columnOrKey, columnOptionLabelMaps.value, options.cellFormatCache)
  }

  function htmlCellValue(row: Record<string, unknown>, column: FlowDeskColumn) {
    return formatHtmlCellValue(row, column, columnOptionLabelMaps.value, options.cellFormatCache)
  }

  function optionMappedText(column: FlowDeskColumn, value: unknown) {
    return formatOptionMappedText(column, value, columnOptionLabelMaps.value[column.key] || {})
  }

  function plainCellText(row: Record<string, unknown>, column: FlowDeskColumn) {
    return formatPlainCellText(row, column, columnOptionLabelMaps.value, options.cellFormatCache)
  }

  function linkCell(row: Record<string, unknown>, key: string) {
    return formatLinkCell(row, key, columnOptionLabelMaps.value, options.cellFormatCache)
  }

  return {
    metricRows,
    plainCellText,
    columnOptionLabelMaps,
    optionStore,
    optionSubjectKey,
    remoteColumnOptions,
    pendingColumnOptionApis,
    loadVisibleColumnOptions,
    cellActionOptions,
    hasPendingInitialColumnOptions,
    htmlCellValue,
    cellValue,
    linkCell,
    mediaCell
  }
}
