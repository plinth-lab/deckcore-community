/** Search selection values, display projections and persistent option pin ordering. */

import { computed, nextTick, ref } from 'vue'
import type { FlowDeskFilter, FlowDeskOption } from '../../schema/types'

import {
  hasOptionValue,
  isMultiValueField,
  isSharedLookup,
  mergeOptionValues
} from '../../services/searchFormOptionHelpers'
import { loadOrderedPinnedOptions, loadPinnedOptionValues, togglePinnedOptionValue } from '../../services/optionPins'
import { sortOptionItems } from '../../services/optionSort'

import {
  FD_SELECT_ALL_VALUE,
  buildSelectDisplayState,
  buildVisibleSelectDisplayItems,
  flattenOptions,
  hasExclusionValues,
  hasSelectAllValue,
  isExcludedSelectValue,
  moveDisabledOptionsLast,
  nextMultiSelectValues,
  optionTreeSignature,
  retainDisabledOptionValues,
  toggleMultiSelectNodeValue
} from '../../services/selectDisplay'
import { virtualMultiSelectUpdate, virtualMultiSelectModel } from '../../services/virtualOptions'

import type { SearchOptionSourceProps, SearchOptionSource } from './useSearchOptionSource'

interface SearchSelectionProps extends SearchOptionSourceProps {
  optionPinScope?: string
}

/** Applies selection policy and pin ordering to snapshots without owning request or DOM lifetimes. */
export function useSearchSelection(
  props: SearchSelectionProps,
  source: SearchOptionSource,
  onSetFilter: (key: string, value: unknown) => void
) {
  const {
    rawFilterOptions, remoteOptions, remoteCascadeIndexes, remoteCascadeReady, optionSnapshotRevision,
    optionRequestKey, usesVirtualSelect, fullySelectedFilterStateReady, commitMultiSelectInteraction
  } = source
  const optionPinRevision = ref(0)
  const filterOptionsCache = new Map<string, { epoch: string, options: FlowDeskOption[] }>()
  const pinnedOptionsCache = new Map<string, {
    source: FlowDeskOption[]
    scope: string
    revision: number
    complete: boolean
    options: FlowDeskOption[]
  }>()
  const filterOptionsEpoch = computed(() => {
    let remoteKeys = 0
    for (const key in remoteOptions.value) {
      if (Object.prototype.hasOwnProperty.call(remoteOptions.value, key)) remoteKeys += 1
    }
    let cascadeKeys = 0
    for (const key in remoteCascadeIndexes.value) {
      if (Object.prototype.hasOwnProperty.call(remoteCascadeIndexes.value, key)) cascadeKeys += 1
    }
    // Static options can be replaced by props.filters without a remote request. Include
    // their tree signature so caches and Element Plus receive the replacement immediately.
    const staticOptionsSignature = props.filters
      .filter((field) => !isSharedLookup(field) && !field.optionsApi)
      .map((field) => `${field.key}:${optionTreeSignature(Array.isArray(field.options)
        ? field.options
        : field.options?.items || [])}`)
      .join('|')
    return `${remoteKeys}:${cascadeKeys}:${optionPinRevision.value}:${optionSnapshotRevision.value}`
      + `:${staticOptionsSignature}`
  })

  function fieldValue(key: string) {
    return props.values[key]
  }
  function setFilter(key: string, value: unknown) {
    const field = props.filters.find((item) => item.key === key)
    if (field?.forceDefault === true && isEmptyValue(value) && field.defaultValue !== undefined) {
      onSetFilter(key, cloneDefaultValue(field.defaultValue))
      return
    }
    onSetFilter(key, value)
  }

  function setSelectFilter(field: FlowDeskFilter, value: unknown) {
    if (isMultiValueField(field)) {
      if (Array.isArray(value) && value.length === 0) {
        commitMultiSelectInteraction(
          field,
          retainDisabledSelectedValues(
            field,
            field.forceDefault === true && field.defaultValue !== undefined
              ? normalizeDefaultMultiValue(field.defaultValue)
              : []
          ),
          false
        )
        return
      }
      const options = filterOptions(field)
      const nextValue = usesVirtualSelect(field)
        ? virtualMultiSelectUpdate(value, fieldValue(field.key), options)
        : nextMultiSelectValues(value, options, fieldValue(field.key))
      const explicitlySelectedAll = Array.isArray(value)
        && value.some((item) => String(item) === FD_SELECT_ALL_VALUE)
        && hasOptionValue(nextValue)
        && !hasExclusionValues(nextValue)
      commitMultiSelectInteraction(field, retainDisabledSelectedValues(field, nextValue), explicitlySelectedAll)
      return
    }
    onSetFilter(
      field.key,
      field.forceDefault === true && isEmptyValue(value) && field.defaultValue !== undefined
        ? cloneDefaultValue(field.defaultValue)
        : value
    )
    // P2 fix: close single-select popper after selection by blurring the select input
    nextTick(() => {
      const active = document.activeElement
      if (active instanceof HTMLElement && active.closest('.fd-search-select')) {
        active.blur()
      }
    })
  }
  function handleOptionTextClick(field: FlowDeskFilter, option: FlowDeskOption) {
    if (option.disabled) return
    if (isMultiValueField(field)) {
      const nextValue = toggleMultiSelectNodeValue(
        props.values[field.key],
        option,
        filterOptions(field)
      )
      const explicitlySelectedAll = String(option.value) === FD_SELECT_ALL_VALUE
        && nextValue.length > 0
      commitMultiSelectInteraction(field, retainDisabledSelectedValues(field, nextValue), explicitlySelectedAll)
      return
    }
    setSelectFilter(field, String(fieldValue(field.key)) === String(option.value) ? '' : option.value)
  }

  function isEmptyValue(value: unknown) {
    return value === undefined || value === null || value === ''
      || (Array.isArray(value) && value.length === 0)
  }

  function cloneDefaultValue(value: unknown): unknown {
    if (Array.isArray(value)) return value.map((item) => cloneDefaultValue(item))
    if (value && typeof value === 'object') return JSON.parse(JSON.stringify(value))
    return value
  }

  function normalizeDefaultMultiValue(value: unknown): Array<string | number> {
    const values = Array.isArray(value) ? value : [value]
    return values.filter((item) => item !== undefined && item !== null && item !== '')
      .map((item) => item as string | number)
  }
  function selectModelValue(field: FlowDeskFilter) {
    const value = fieldValue(field.key)
    if (isMultiValueField(field)) {
      if (!hasOptionValue(value)) {
        return []
      }
      if (hasSelectAllValue(value) && !hasExclusionValues(value)) {
        return [FD_SELECT_ALL_VALUE]
      }
      const options = filterOptions(field)
      if (usesVirtualSelect(field)) {
        return virtualMultiSelectModel(value, options)
      }
      const state = buildSelectDisplayState(value, options)
      return state.allSelected
        ? [FD_SELECT_ALL_VALUE, ...state.values]
        : state.values
    }
    const matched = flattenOptions(filterOptions(field))
      .find((option) => String(option.value) === String(value))
    return matched ? matched.value : value
  }
  function setTreeNodeFilter(field: FlowDeskFilter, option: FlowDeskOption) {
    const nextValue = toggleMultiSelectNodeValue(props.values[field.key], option, filterOptions(field))
    const explicitlySelectedAll = String(option.value) === FD_SELECT_ALL_VALUE && nextValue.length > 0
    const shouldPreserveUnloadedValues = String(option.value) !== FD_SELECT_ALL_VALUE || explicitlySelectedAll
    commitMultiSelectInteraction(
      field,
      retainDisabledSelectedValues(
        field,
        shouldPreserveUnloadedValues ? preservePendingUnloadedValues(field, nextValue) : nextValue
      ),
      explicitlySelectedAll
    )
  }
  function retainDisabledSelectedValues(
    field: FlowDeskFilter,
    nextValue: Array<string | number>
  ): Array<string | number> {
    return retainDisabledOptionValues(props.values[field.key], nextValue, filterOptions(field))
  }

  function preservePendingUnloadedValues(
    field: FlowDeskFilter,
    nextValue: Array<string | number>
  ) {
    if (fullySelectedFilterStateReady(field)) {
      return nextValue
    }
    const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
    const loadedValues = new Set(state.allValues.map(String))
    const unloadedValues = state.values.filter((value) => !loadedValues.has(String(value)))
    return mergeOptionValues(nextValue, unloadedValues)
  }

  function multiSelectDisplayItems(field: FlowDeskFilter) {
    if (!hasOptionValue(props.values[field.key])) {
      return []
    }
    const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
    return state.displayItems
  }

  function selectDisplayAvailableWidth(field: FlowDeskFilter) {
    const width = Number(field.width || 180)
    if (!Number.isFinite(width) || width <= 0) {
      return 180
    }
    return Math.max(92, Math.min(420, width - 8))
  }

  function visibleMultiSelectTags(field: FlowDeskFilter) {
    return buildVisibleSelectDisplayItems(
      multiSelectDisplayItems(field),
      selectDisplayAvailableWidth(field)
    ).visibleItems
  }

  function hiddenMultiSelectTagCount(field: FlowDeskFilter) {
    return buildVisibleSelectDisplayItems(
      multiSelectDisplayItems(field),
      selectDisplayAvailableWidth(field)
    ).hiddenCount
  }

  function removeMultiSelectTag(field: FlowDeskFilter, removedValues: Array<string | number>) {
    const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
    // Removing the 'all minus k' exclusion bundle restores the full all selection.
    if (state.allSelected && removedValues.some((value) => isExcludedSelectValue(value))) {
      commitMultiSelectInteraction(field, [FD_SELECT_ALL_VALUE], true)
      return
    }
    const removedSet = new Set(removedValues.map(String))
    commitMultiSelectInteraction(
      field,
      retainDisabledSelectedValues(field, state.values.filter((value) => !removedSet.has(String(value)))),
      false
    )
  }

  function resolveFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
    const options = rawFilterOptions(field)
    if (options.length === 0) {
      return options
    }
    const scope = optionPinScope()
    const revision = optionPinRevision.value
    const complete = !isSharedLookup(field) || remoteCascadeReady.value[optionRequestKey(field)] === true
    const cached = pinnedOptionsCache.get(field.key)
    if (cached
      && cached.source === options
      && cached.scope === scope
      && cached.revision === revision
      && cached.complete === complete) {
      return cached.options
    }
    const sorted = sortOptionItems(options, field.optionSort)
    const ordered = moveDisabledOptionsLast(
      loadOrderedPinnedOptions(scope, field.key, sorted, undefined, complete).options
    )
    pinnedOptionsCache.set(field.key, { source: options, scope, revision, complete, options: ordered })
    return ordered
  }

  function filterOptions(field: FlowDeskFilter): FlowDeskOption[] {
    if (isSharedLookup(field)) {
      return resolveFilterOptions(field)
    }
    const epoch = filterOptionsEpoch.value
    const cached = filterOptionsCache.get(field.key)
    if (cached && cached.epoch === epoch) {
      return cached.options
    }
    const options = resolveFilterOptions(field)
    filterOptionsCache.set(field.key, { epoch, options })
    return options
  }

  function selectedOptionKeys(field: FlowDeskFilter, options = filterOptions(field)): Set<string> {
    // "全选" is a compact semantic value for large sources. Expanding it here
    // would defeat lazy rendering and would make every search result contain
    // thousands of rows. The query itself still returns matching rows.
    if (hasSelectAllValue(props.values[field.key])) {
      return new Set()
    }
    const state = buildSelectDisplayState(props.values[field.key], options)
    const selected = new Set(state.values.map(String))
    state.exclusionValues.forEach((value) => selected.delete(String(value)))
    return selected
  }
  function optionPinningEnabled(field: FlowDeskFilter) {
    return field.optionPinning?.enabled !== false
  }

  function optionPinScope() {
    return props.optionPinScope || 'flowdesk-search'
  }
  const optionPinMembership = new Map<string, { revision: number; values: Set<string> }>()
  function isOptionPinned(field: FlowDeskFilter, option: FlowDeskOption) {
    const key = `${optionPinScope()}:${field.key}`
    let cached = optionPinMembership.get(key)
    if (!cached || cached.revision !== optionPinRevision.value) {
      cached = {
        revision: optionPinRevision.value,
        values: new Set(loadPinnedOptionValues(optionPinScope(), field.key).map(String))
      }
      optionPinMembership.set(key, cached)
    }
    return cached.values.has(String(option.value))
  }

  function toggleOptionPin(field: FlowDeskFilter, option: FlowDeskOption) {
    togglePinnedOptionValue(optionPinScope(), field.key, option.value, {
      limit: field.optionPinning?.limit
    })
    optionPinRevision.value += 1
  }

  return {
    fieldLabel, fieldHelp, fieldPlaceholder, fieldInputId, fieldInputName, rangeInputId, rangeInputName,
    filterOptions, fieldValue, setFilter, setSelectFilter, handleOptionTextClick, setTreeNodeFilter,
    selectModelValue, visibleMultiSelectTags, hiddenMultiSelectTagCount, removeMultiSelectTag,
    selectedOptionKeys, optionPinRevision, optionPinScope, optionPinningEnabled, isOptionPinned, toggleOptionPin
  }
}

export type SearchSelection = ReturnType<typeof useSearchSelection>

function fieldLabel(field: FlowDeskFilter) {
  return field.label || ''
}

function fieldHelp(field: FlowDeskFilter) {
  return field.help || ''
}

function fieldPlaceholder(field: FlowDeskFilter, fallback: string) {
  if (field.hint) {
    return field.hint
  }
  if (Array.isArray(field.placeholder)) {
    return field.placeholder[0] || fallback
  }
  if (fallback === '请选择' && field.placeholder === '请输入') {
    return fallback
  }
  return field.placeholder || fallback
}

function fieldInputId(key: string) {
  return `fd-search-${key.replace(/[^a-zA-Z0-9_-]/g, '-')}`
}

function fieldInputName(key: string) {
  return `search[${key}]`
}

function rangeInputId(key: string, side: string) {
  return `${fieldInputId(key)}-${side}`
}

function rangeInputName(key: string, side: string) {
  return `${fieldInputName(key)}[${side}]`
}
