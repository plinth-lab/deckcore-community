import { computed, nextTick, type Ref } from 'vue'
import type { FlowDeskColumn, FlowDeskFilter } from '../schema/types'
import type { SelectControlRuntime } from '../runtime/options/SelectControlRuntime'
import { loadPinnedOptionValues } from '../services/optionPins'
import { buildVisibleSelectDisplayItems, FD_SELECT_ALL_VALUE } from '../services/selectDisplay'

export interface UseSearchColumnSelectOptions {
  getOrderedColumns: () => FlowDeskColumn[]
  getVisibleColumnKeys: () => string[]
  getLockedColumnKeys: () => string[]
  selectControlRuntime: SelectControlRuntime
  optionPinRevision: Ref<number>
  getOptionPinScope: () => string
  virtualOptionThreshold: number
  onFocusSelectSearch: (field: FlowDeskFilter) => void
  onVisibleKeysChange: (keys: string[]) => void
}

export function useSearchColumnSelect(options: UseSearchColumnSelectOptions) {
  function isVisibilityLocked(column: FlowDeskColumn) {
    return options.getLockedColumnKeys().includes(column.key)
  }

  const columnSelectModelValue = computed(() => {
    const orderedKeys = options.getOrderedColumns().map((column) => column.key)
    const visibleKeys = options.getVisibleColumnKeys()
    // Element Plus opens a multiple select at its last selected option. Keep the
    // first configured column as that internal anchor without changing the
    // emitted visibility order or the custom tag display.
    const selectionOrder = [...orderedKeys].reverse()
    if (!orderedKeys.length || orderedKeys.every((key) => visibleKeys.includes(key))) {
      return [FD_SELECT_ALL_VALUE, ...selectionOrder]
    }
    return selectionOrder.filter((key) => visibleKeys.includes(key))
  })

  const columnSelectDisplayItems = computed(() => {
    const orderedColumns = options.getOrderedColumns()
    const orderedKeys = orderedColumns.map((column) => column.key)
    const visibleKeys = options.getVisibleColumnKeys()
    if (!orderedKeys.length) {
      return []
    }
    if (orderedKeys.every((key) => visibleKeys.includes(key))) {
      return [{
        label: `全选+${orderedKeys.length}`,
        values: orderedKeys,
        removable: false
      }]
    }
    return orderedColumns
      .filter((column) => visibleKeys.includes(column.key))
      .map((column) => ({
        label: column.title,
        values: [column.key],
        removable: !isVisibilityLocked(column)
      }))
  })

  const columnSelectVisibleState = computed(() => buildVisibleSelectDisplayItems(columnSelectDisplayItems.value, 210))
  const visibleColumnSelectTags = computed(() => columnSelectVisibleState.value.visibleItems)
  const hiddenColumnSelectTagCount = computed(() => columnSelectVisibleState.value.hiddenCount)
  const virtualizeColumnSelect = computed(() => options.getOrderedColumns().length > options.virtualOptionThreshold)
  const virtualColumnOptions = computed(() => [
    { label: '全选', value: FD_SELECT_ALL_VALUE },
    ...options.getOrderedColumns().map((column) => ({
      label: column.title,
      value: column.key,
      disabled: isVisibilityLocked(column)
    }))
  ])
  const columnSelectQuery = computed(() => options.selectControlRuntime.query('__columns'))
  const filteredColumnOptions = computed(() => {
    const query = columnSelectQuery.value.trim().toLowerCase()
    void options.optionPinRevision.value
    const ranks = new Map(loadPinnedOptionValues(options.getOptionPinScope(), '__columns').map((key, index) => [String(key), index]))
    const columns = [...options.getOrderedColumns()].sort((a, b) => (ranks.get(a.key) ?? Infinity) - (ranks.get(b.key) ?? Infinity))
    return query
      ? columns.filter((column) =>
        column.title.toLowerCase().includes(query)
        || column.key.toLowerCase().includes(query)
      )
      : columns
  })
  const virtualColumnOptionsFiltered = computed(() => {
    const items = filteredColumnOptions.value.map((column) => ({
      label: column.title,
      value: column.key,
      disabled: isVisibilityLocked(column)
    }))
    return items.length ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...items] : []
  })

  function removeColumnSelectTag(removedValues: string[]) {
    const removedSet = new Set(removedValues.map(String))
    const orderedKeys = options.getOrderedColumns().map((column) => column.key)
    const nextKeys = options.getVisibleColumnKeys().filter((key) => !removedSet.has(String(key)))
    options.onVisibleKeysChange(orderedKeys.filter((key) => nextKeys.includes(key)))
  }

  function emitVisibleColumns(nextKeys: unknown) {
    if (!Array.isArray(nextKeys)) {
      return
    }
    const orderedKeys = options.getOrderedColumns().map((column) => column.key)
    const currentVisibleKeys = options.getVisibleColumnKeys()
    const wasAllSelected = orderedKeys.length > 0 && orderedKeys.every((key) => currentVisibleKeys.includes(key))
    const normalizedKeys = nextKeys.map(String)
    const realSelectedKeys = normalizedKeys.filter((key) => key !== FD_SELECT_ALL_VALUE)
    if (normalizedKeys.includes(FD_SELECT_ALL_VALUE) && (!wasAllSelected || realSelectedKeys.length === 0)) {
      options.onVisibleKeysChange(orderedKeys)
      return
    }
    const visibleSet = new Set(realSelectedKeys)
    options.getLockedColumnKeys().forEach((columnKey) => visibleSet.add(columnKey))
    options.onVisibleKeysChange(orderedKeys.filter((columnKey) => visibleSet.has(columnKey)))
  }

  function setColumnSelectQuery(value: unknown) {
    options.selectControlRuntime.setQuery('__columns', value)
  }

  function columnSelectFilterMethod(query: string) {
    setColumnSelectQuery(query)
  }

  function handleColumnSelectVisibleChange(visible: boolean) {
    if (!visible) {
      setColumnSelectQuery('')
      return
    }
    void nextTick(() => options.onFocusSelectSearch({
      key: '__columns',
      type: 'select',
      label: '显示列',
      options: virtualColumnOptions.value
    } as FlowDeskFilter))
  }

  return {
    columnSelectModelValue,
    columnSelectDisplayItems,
    columnSelectVisibleState,
    visibleColumnSelectTags,
    hiddenColumnSelectTagCount,
    virtualizeColumnSelect,
    virtualColumnOptions,
    columnSelectQuery,
    filteredColumnOptions,
    virtualColumnOptionsFiltered,
    removeColumnSelectTag,
    isVisibilityLocked,
    emitVisibleColumns,
    setColumnSelectQuery,
    columnSelectFilterMethod,
    handleColumnSelectVisibleChange
  }
}
