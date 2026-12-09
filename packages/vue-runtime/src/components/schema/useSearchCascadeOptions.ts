/** Cascade snapshots, ancestor projections and semantic multi-selection reconciliation. */

import { computed, markRaw, ref, shallowRef, watch } from 'vue'
import type { FlowDeskFilter, FlowDeskOption } from '../../schema/types'

import { cascadingOptionsForField, pruneInvalidCascadingValues } from '../../services/cascadingOptions'
import type { CascadingOptionIndex, CascadingOptionLevel } from '../../services/cascadingOptions'

import {
  hasOptionValue,
  isCheckboxGroup,
  isMultiValueField,
  isSharedLookup,
  mergeOptionValues,
  optionValueSignature,
  selectedOptionValues,
  sharedLookupLevels
} from '../../services/searchFormOptionHelpers'
import { buildSelectDisplayState, hasExclusionValues, hasSelectAllValue } from '../../services/selectDisplay'

import type { OptionDataRuntime } from '../../runtime/options/OptionDataRuntime'
import type { ShallowRef } from 'vue'

/** Reactive inputs shared by transport, cascade reconciliation and selection projection. */
export interface SearchOptionSourceProps {
  filters: FlowDeskFilter[]
  values: Record<string, unknown>
  fullySelectedFilterKeys?: string[]
  subjectCacheKey?: string
  optionDataRuntime?: OptionDataRuntime
  remoteOptionPrefetchReady?: boolean
}

/** Public form mutations emitted by option lifecycle workflows. */
export interface SearchOptionSourceEvents {
  setFilter: (key: string, value: unknown) => void
  fullySelectedKeys: (keys: string[]) => void
}

interface CascadeSourceAccess {
  remoteOptions: ShallowRef<Record<string, FlowDeskOption[]>>
  optionRequestKey: (field: FlowDeskFilter) => string
  rawFilterOptions: (field: FlowDeskFilter) => FlowDeskOption[]
}

/** Keeps cascade publication and selection intent atomic while transport owns request cancellation. */
export function useSearchCascadeOptions(
  props: SearchOptionSourceProps,
  events: SearchOptionSourceEvents,
  access: CascadeSourceAccess
) {
  const { remoteOptions, optionRequestKey, rawFilterOptions } = access
  const remoteCascadeIndexes = shallowRef<Record<string, CascadingOptionIndex>>({})

  const remoteCascadeReady = ref<Record<string, boolean>>({})

  const remoteCascadeLoading = ref<Record<string, boolean>>({})

  const sharedLookupRowVersions = new Map<string, number>()

  const sharedLookupSelectAllIntents = new Map<string, Set<string>>()

  const sharedLookupOptionsCache = new Map<string, { options: FlowDeskOption[] }>()

  const sharedLookupIndexIdentity = new WeakMap<CascadingOptionIndex, number>()

  let sharedLookupIndexIdentityNext = 0

  const emptyCascadingIndex: CascadingOptionIndex = { rows: [], levels: [] }

  function commitMultiSelectInteraction(
    field: FlowDeskFilter,
    nextValue: Array<string | number>,
    explicitlySelectedAll: boolean
  ) {
    if (explicitlySelectedAll) {
      addSharedLookupSelectAllIntent(field)
    } else {
      clearSharedLookupSelectAllIntent(field)
      if (!fullySelectedFilterStateReady(field)) {
        emitWithoutSemanticFullySelectedKey(field.key)
      }
    }
    events.setFilter(field.key, nextValue)
  }

  function sharedLookupFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
    const requestKey = optionRequestKey(field)
    const levels = sharedLookupLevels(field)
    const index = sharedLookupIndexFor(requestKey, levels)
    const targetIndex = levels.findIndex((level) => level.fieldKey === field.key)
    const ancestors = targetIndex >= 0 ? levels.slice(0, targetIndex) : []
    const dependencySignature = ancestors
      .map((level) => `${level.fieldKey}=${selectedOptionValues(props.values[level.fieldKey]).join(',')}`)
      .join('|')
    const noSelectedAncestors = ancestors.every((level) => !hasOptionValue(props.values[level.fieldKey]))
    if (noSelectedAncestors) {
      return index.allOptions?.get(field.key) || []
    }
    const indexId = sharedLookupIndexId(index)
    const rowsVersion = sharedLookupRowVersions.get(requestKey) || 0
    const cacheKey = `${requestKey}\u0000${field.key}\u0000${indexId}\u0000${rowsVersion}\u0000${dependencySignature}`
    const cached = sharedLookupOptionsCache.get(cacheKey)
    if (cached) {
      return cached.options
    }
    const options = cascadingOptionsForField(
      index,
      field.key,
      props.values,
      levels
    )
    if (sharedLookupOptionsCache.size >= 100) {
      sharedLookupOptionsCache.clear()
    }
    sharedLookupOptionsCache.set(cacheKey, { options })
    return options
  }

  function sharedLookupIndexFor(requestKey: string, _levels: CascadingOptionLevel[]): CascadingOptionIndex {
    return remoteCascadeIndexes.value[requestKey] || emptyCascadingIndex
  }

  function sharedLookupIndexId(index: CascadingOptionIndex) {
    let id = sharedLookupIndexIdentity.get(index)
    if (!id) {
      id = ++sharedLookupIndexIdentityNext
      sharedLookupIndexIdentity.set(index, id)
    }
    return id
  }

  function publishSharedLookupIndex(
    requestKey: string,
    levels: CascadingOptionLevel[],
    index: CascadingOptionIndex
  ) {
    const rowsVersion = (sharedLookupRowVersions.get(requestKey) || 0) + 1
    setCascadeIndex(requestKey, index)
    sharedLookupRowVersions.set(requestKey, rowsVersion)
    remoteCascadeLoading.value[requestKey] = false
    remoteCascadeReady.value[requestKey] = true
    syncSharedLookupSelectAllValues(requestKey, levels)
    pruneLoadedSharedLookupValues(requestKey, levels)
  }

  function setCascadeIndex(requestKey: string, index: CascadingOptionIndex) {
    remoteCascadeIndexes.value = { ...remoteCascadeIndexes.value, [requestKey]: markRaw(index) }
  }

  function deleteCascadeIndex(requestKey: string) {
    const next = { ...remoteCascadeIndexes.value }
    delete next[requestKey]
    remoteCascadeIndexes.value = next
  }

  function sharedLookupGroups() {
    const groups = new Map<string, { requestKey: string; levels: CascadingOptionLevel[] }>()
    props.filters.forEach((field) => {
      if (!isSharedLookup(field)) {
        return
      }
      const requestKey = optionRequestKey(field)
      if (!groups.has(requestKey)) {
        groups.set(requestKey, { requestKey, levels: sharedLookupLevels(field) })
      }
    })
    return Array.from(groups.values())
  }

  function addSharedLookupSelectAllIntent(field: FlowDeskFilter) {
    if (!isSharedLookup(field)) {
      return
    }
    const requestKey = optionRequestKey(field)
    const fields = sharedLookupSelectAllIntents.get(requestKey) || new Set<string>()
    fields.add(field.key)
    sharedLookupSelectAllIntents.set(requestKey, fields)
  }

  function clearSharedLookupSelectAllIntent(field: FlowDeskFilter) {
    if (!isSharedLookup(field)) {
      return
    }
    const requestKey = optionRequestKey(field)
    const fields = sharedLookupSelectAllIntents.get(requestKey)
    fields?.delete(field.key)
    if (fields?.size === 0) {
      sharedLookupSelectAllIntents.delete(requestKey)
    }
  }

  function syncSharedLookupSelectAllValues(requestKey: string, levels: CascadingOptionLevel[]) {
    const fields = sharedLookupSelectAllIntents.get(requestKey)
    if (!fields?.size) {
      return
    }
    const ordered = levels.slice().sort((left, right) => left.level - right.level)
    const index = sharedLookupIndexFor(requestKey, ordered)
    const workingValues = { ...props.values }
    ordered.forEach((level) => {
      if (!fields.has(level.fieldKey)) {
        return
      }
      if (hasSelectAllValue(props.values[level.fieldKey])) {
        // The compact marker already covers later stream frames. Keep source and
        // selection separate, as with the virtual renderer, instead of cloning IDs.
        return
      }
      const available = cascadingOptionsForField(index, level.fieldKey, workingValues, ordered)
        .map((option) => option.value)
      const next = remoteCascadeReady.value[requestKey] === true
        ? available
        : mergeOptionValues(props.values[level.fieldKey], available)
      workingValues[level.fieldKey] = next
      if (optionValueSignature(props.values[level.fieldKey]) !== optionValueSignature(next)) {
        events.setFilter( level.fieldKey, next)
      }
    })
  }

  function reconcileSharedLookupSelectAllIntents(requestKey: string, levels: CascadingOptionLevel[]) {
    const fields = sharedLookupSelectAllIntents.get(requestKey)
    if (!fields?.size) {
      return
    }
    const index = sharedLookupIndexFor(requestKey, levels)
    Array.from(fields).forEach((fieldKey) => {
      if (hasSelectAllValue(props.values[fieldKey]) && !hasExclusionValues(props.values[fieldKey])) {
        return
      }
      const available = cascadingOptionsForField(index, fieldKey, props.values, levels)
        .map((option) => String(option.value))
      const selected = new Set(selectedOptionValues(props.values[fieldKey]))
      if (!available.length || !available.every((value) => selected.has(value))) {
        fields.delete(fieldKey)
      }
    })
    if (fields.size === 0) {
      sharedLookupSelectAllIntents.delete(requestKey)
    }
  }

  function pruneLoadedSharedLookupValues(requestKey: string, levels: CascadingOptionLevel[]) {
    const ordered = levels.slice().sort((left, right) => left.level - right.level)
    const changed = ordered.find((level, index) =>
      index < ordered.length - 1 && hasOptionValue(props.values[level.fieldKey]))
    if (!changed) {
      return
    }
    const index = sharedLookupIndexFor(requestKey, ordered)
    const updates = pruneInvalidCascadingValues(index, props.values, ordered, changed.fieldKey)
    Object.entries(updates).forEach(([fieldKey, value]) => events.setFilter(fieldKey, value))
  }

  function fullySelectedFilterStateReady(field: FlowDeskFilter) {
    if (selectedOptionValues(props.values[field.key]).length === 0) {
      return true
    }
    const requestKey = optionRequestKey(field)
    if (isSharedLookup(field)) {
      return remoteCascadeReady.value[requestKey] === true
    }
    if (field.optionsApi) {
      return Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)
    }
    return true
  }

  function semanticFullySelectedFilterKeys() {
    return new Set((props.fullySelectedFilterKeys || []).map(String).filter(Boolean))
  }

  function emitWithoutSemanticFullySelectedKey(fieldKey: string) {
    const current = semanticFullySelectedFilterKeys()
    if (!current.delete(fieldKey)) {
      return
    }
    events.fullySelectedKeys(Array.from(current))
  }
  function reset() {
    remoteCascadeIndexes.value = {}
    remoteCascadeReady.value = {}
    remoteCascadeLoading.value = {}
    sharedLookupRowVersions.clear()
    sharedLookupOptionsCache.clear()
    sharedLookupSelectAllIntents.clear()
  }

  function clearProjection(requestKey: string) {
    sharedLookupRowVersions.delete(requestKey)
    sharedLookupOptionsCache.clear()
  }

  /** Register all-selected reconciliation before transport's immediate loading watcher. */
  function startSelectionReconciliation() {
    const reconciledFullySelectedFilterKeys = computed(() => props.filters
      .filter((field) => isMultiValueField(field) && !isCheckboxGroup(field))
      .filter((field) => {
        if (!fullySelectedFilterStateReady(field)) {
          return semanticFullySelectedFilterKeys().has(field.key)
        }
        const value = props.values[field.key]
        if (hasExclusionValues(value)) {
          return false
        }
        const options = rawFilterOptions(field)
        return options.length > 0 && buildSelectDisplayState(value, options).allSelected
      })
      .map((field) => field.key))
    watch(
      () => reconciledFullySelectedFilterKeys.value.join('|'),
      () => {
        events.fullySelectedKeys(reconciledFullySelectedFilterKeys.value.slice())
      },
      { immediate: true }
    )
  }

  /** Register ancestor pruning after transport has initialized the option sources. */
  function startCascadeReconciliation() {
    watch(
      () => sharedLookupGroups().map((group) => {
        const valueSignatures: Record<string, string> = {}
        group.levels.forEach((level) => {
          valueSignatures[level.fieldKey] = optionValueSignature(props.values[level.fieldKey])
        })
        return { ...group, valueSignatures }
      }),
      (groups, previousGroups) => {
        groups.forEach((group) => {
          reconcileSharedLookupSelectAllIntents(group.requestKey, group.levels)
          if (remoteCascadeReady.value[group.requestKey] !== true) {
            return
          }
          const previous = previousGroups?.find((item) => item.requestKey === group.requestKey)
          const changed = group.levels.find((level) =>
            group.valueSignatures[level.fieldKey] !== previous?.valueSignatures[level.fieldKey])
          if (!changed) {
            return
          }
          const index = sharedLookupIndexFor(group.requestKey, group.levels)
          const updates = pruneInvalidCascadingValues(index, props.values, group.levels, changed.fieldKey)
          Object.entries(updates).forEach(([fieldKey, value]) => events.setFilter(fieldKey, value))
        })
      },
      { deep: true }
    )
  }

  return {
    remoteCascadeIndexes, remoteCascadeReady, remoteCascadeLoading,
    commitMultiSelectInteraction, sharedLookupFilterOptions, publishSharedLookupIndex,
    deleteCascadeIndex, semanticFullySelectedFilterKeys, addSharedLookupSelectAllIntent,
    fullySelectedFilterStateReady, reset, clearProjection,
    startSelectionReconciliation, startCascadeReconciliation,
    prepare: (requestKey: string) => {
      sharedLookupRowVersions.set(requestKey, 0)
      sharedLookupOptionsCache.clear()
    }
  }
}
