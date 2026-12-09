/** Remote option request lifecycle, session snapshots and subject isolation. */

import { computed, markRaw, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import type { FlowDeskFilter, FlowDeskOption } from '../../schema/types'
import { flowDeskErrorMessage, isAuthExpiredError } from '../../services/http'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import { loadRemoteOptions as loadSharedRemoteOptions } from '../../services/remoteOptions'
import { readFlowDeskBootstrap } from '../../bootstrap'
import { SelectorNotCacheableError } from '../../services/versionedSelectorOptions'
import { OptionStore } from '../../runtime/options/OptionStore'

import {
  buildSharedLookupCacheKey,
  clearSharedLookupCacheForSubject,
  getCachedSharedLookupIndex,
  loadSharedLookupCached
} from '../../services/sharedLookupCache'
import {
  hasOptionValue,
  isMultiValueField,
  isOptionAbortError,
  isSharedLookup,
  normalizeCascadeOptionRows,
  normalizeOptionItems,
  optionValueSignature,
  sharedLookupLevels
} from '../../services/searchFormOptionHelpers'
import { FD_SELECT_ALL_VALUE, buildSelectDisplayState, hasSelectAllValue } from '../../services/selectDisplay'
import { usesVirtualOptions } from '../../services/virtualOptions'

import {
  useSearchCascadeOptions,
  type SearchOptionSourceProps,
  type SearchOptionSourceEvents
} from './useSearchCascadeOptions'
export type { SearchOptionSourceProps } from './useSearchCascadeOptions'

/** Loads remote options while consumers own selection display and dropdown DOM. */
export function useSearchOptionSource(props: SearchOptionSourceProps, events: SearchOptionSourceEvents) {
  const nestedOptionItemsCache = new WeakMap<object, boolean>()

  const remoteOptions = shallowRef<Record<string, FlowDeskOption[]>>({})
  const cascade = useSearchCascadeOptions(props, events, { remoteOptions, optionRequestKey, rawFilterOptions })
  const {
    remoteCascadeIndexes, remoteCascadeReady, remoteCascadeLoading, commitMultiSelectInteraction,
    sharedLookupFilterOptions, publishSharedLookupIndex, deleteCascadeIndex, semanticFullySelectedFilterKeys,
    addSharedLookupSelectAllIntent, fullySelectedFilterStateReady
  } = cascade

  function setRemoteOptions(requestKey: string, items: FlowDeskOption[]) {
    remoteOptions.value = {
      ...remoteOptions.value,
      [requestKey]: markRaw(items)
    }
  }

  function deleteRemoteOptions(requestKey: string) {
    if (!Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)) {
      return
    }
    const next = { ...remoteOptions.value }
    delete next[requestKey]
    remoteOptions.value = next
  }

  const sharedLookupRequestGenerations = new Map<string, number>()

  let searchFormDisposed = false

  const remoteOptionPending: Partial<Record<string, Promise<void>>> = {}

  const remoteOptionAbortControllers = new Map<string, AbortController>()

  const optionStore = new OptionStore({ runtime: props.optionDataRuntime })

  const optionDataRuntime = optionStore.runtime

  const optionSnapshotRevision = ref(0)

  const filterByKey = computed(() => {
    const map = new Map<string, FlowDeskFilter>()
    props.filters.forEach((field) => {
      if (!map.has(field.key)) {
        map.set(field.key, field)
      }
    })
    return map
  })

  const dependencySignatures = new Map<string, string>()

  function isSelect(field: FlowDeskFilter) {
    return (field.type === 'select' || field.type === 'multiSelect') && !hasNestedOptions(field)
  }

  function isTreeSelect(field: FlowDeskFilter) {
    return field.type === 'treeSelect'
      || ((field.type === 'select' || field.type === 'multiSelect') && hasNestedOptions(field))
  }

  function usesVirtualTreeSelect(field: FlowDeskFilter) {
    // All tree selectors use one virtual popover so node clicks stay predictable
    // and do not close the dropdown after updating a multi-select value.
    return isTreeSelect(field)
  }

  function hasNestedOptions(field: FlowDeskFilter) {
    return hasNestedOptionItems(rawFilterOptions(field))
  }

  function usesVirtualSelect(field: FlowDeskFilter) {
    if (!isSelect(field) && !isMultiValueField(field)) {
      return false
    }
    if (isTreeSelect(field)) {
      return false
    }
    // Shared lookups start empty and stream thousands of rows. Keep the renderer
    // stable from the first open; switching to the virtual component after the
    // first chunk arrives would unmount the dropdown the user just opened.
    if (isSharedLookup(field)) {
      return true
    }
    // Pin ordering and disabled-last sorting never change leaf count or hierarchy.
    return usesVirtualOptions(field, rawFilterOptions(field))
  }


  function rawFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
    const requestKey = optionRequestKey(field)
    if (isSharedLookup(field)) {
      return sharedLookupFilterOptions(field)
    }
    if (field.optionsApi && remoteOptions.value[requestKey]) {
      return remoteOptions.value[requestKey]
    }
    if (Array.isArray(field.options)) {
      return field.options
    }
    return field.options?.items || []
  }

  function loadRemoteOptions(field: FlowDeskFilter) {
    const api = field.optionsApi
    const requestKey = optionRequestKey(field)
    const sharedLookup = isSharedLookup(field)
    const deferredRemoteOptions = isDeferredRemoteOptions(field)
    // Exhaustive sources are released after initial rows settle. A remoteOnOpen
    // source additionally waits for an explicit control-open event.
    if (deferredRemoteOptions && props.remoteOptionPrefetchReady === false) {
      return
    }
    // Do not issue an uncached request while the authenticated subject is still
    // being attached to the page. The schema watcher will retry once the
    // subject/session revision is available; this avoids a duplicate lookup.
    if (field.optionSessionCache && !sessionSelectorSubject(field)
      && readFlowDeskBootstrap().user?.subjectCacheKey && !isSharedLookup(field)) {
      return
    }
    if (sharedLookup && semanticFullySelectedFilterKeys().has(field.key) && hasOptionValue(props.values[field.key])) {
      addSharedLookupSelectAllIntent(field)
    }
    if (
      !api
      || remoteOptionPending[requestKey]
      || remoteOptions.value[requestKey]
      || remoteCascadeIndexes.value[requestKey]
    ) {
      return
    }
    if (sharedLookup) {
      const levels = sharedLookupLevels(field)
      const cachedIndex = getCachedSharedLookupIndex(sharedLookupCacheKey(field, levels))
      if (cachedIndex) {
        publishSharedLookupIndex(requestKey, levels, cachedIndex)
        return
      }
      remoteCascadeReady.value[requestKey] = false
      remoteCascadeLoading.value[requestKey] = true
      cascade.prepare(requestKey)
    }
    const generation = (sharedLookupRequestGenerations.get(requestKey) || 0) + 1
    if (sharedLookup) {
      sharedLookupRequestGenerations.set(requestKey, generation)
    }
    const request = sharedLookup
      ? loadSharedLookupSnapshot(api, requestKey, field, generation)
      : (sessionSelectorSubject(field) && !optionStore.isNonCacheable(requestKey)
          ? loadSessionSelector(field, requestKey)
          : loadOrdinarySelector(field, requestKey))
    const settled = request
      .catch((err) => {
        if (sharedLookup) {
          // An aborted request from a prior subject must not clear its replacement.
          if (!isCurrentSharedLookupRequest(requestKey, generation)) return
          deleteCascadeIndex(requestKey)
          remoteCascadeReady.value[requestKey] = false
          remoteCascadeLoading.value[requestKey] = false
          cascade.clearProjection(requestKey)
        } else {
          deleteRemoteOptions(requestKey)
        }
        if (!isAuthExpiredError(err) && !isOptionAbortError(err)) {
          flowDeskMessage.error(flowDeskErrorMessage(err, '加载搜索选项失败'))
        }
      })
      .finally(() => {
        if (remoteOptionPending[requestKey] === settled) delete remoteOptionPending[requestKey]
      })
    remoteOptionPending[requestKey] = settled
  }

  function sessionSelectorSubject(field: FlowDeskFilter): string {
    if (!field.optionSessionCache || !field.optionsApi || isSharedLookup(field)
      || field.remoteOnOpen || field.remoteOnDependencyChange || field.dependsOn?.length) return ''
    const user = readFlowDeskBootstrap().user
    if (!user?.subjectCacheKey || !user.sessionRevision || user.subjectCacheKey !== props.subjectCacheKey) return ''
    return `${user.subjectCacheKey}:${user.sessionRevision}`
  }

  function publishSelectorOptions(field: FlowDeskFilter, requestKey: string, items: FlowDeskOption[]) {
    if (searchFormDisposed || optionRequestKey(field) !== requestKey) return
    setRemoteOptions(requestKey, items)
    optionSnapshotRevision.value++
    syncSemanticSelectAllValue(field, items)
  }

  async function loadOrdinarySelector(field: FlowDeskFilter, requestKey: string) {
    const sessionRevision = readFlowDeskBootstrap().user?.sessionRevision
    const items = await loadSharedRemoteOptions(optionDataRuntime, optionSubjectKey(),
      field.optionsApi!, optionDependencyParams(field), normalizeOptionItems)
    if (readFlowDeskBootstrap().user?.sessionRevision === sessionRevision) {
      publishSelectorOptions(field, requestKey, items)
    }
  }

  async function loadSessionSelector(field: FlowDeskFilter, requestKey: string, refreshOnly = false) {
    const subject = sessionSelectorSubject(field)
    if (!subject || !field.optionsApi) return loadOrdinarySelector(field, requestKey)
    const api = field.optionsApi
    const current = () => !searchFormDisposed && optionRequestKey(field) === requestKey
      && sessionSelectorSubject(field) === subject
    const source = field.optionIdentity || api
    await optionStore.loadSnapshot<FlowDeskOption>({
      key: requestKey,
      subscriptionKey: JSON.stringify([subject, source, field.key]),
      api,
      subjectCacheKey: String(props.subjectCacheKey || ''),
      sessionCache: true,
      sourceIdentity: source,
      refreshOnly,
      normalizeItems: normalizeOptionItems,
      isCurrent: current,
      loadFallback: async () => {
        await loadOrdinarySelector(field, requestKey)
        return remoteOptions.value[requestKey] || []
      },
      onUpdate: (items) => {
        publishSelectorOptions(field, requestKey, items)
      },
      onInvalidate: (error) => {
        deleteRemoteOptions(requestKey)
        optionSnapshotRevision.value++
        if (error instanceof SelectorNotCacheableError) {
          void loadOrdinarySelector(field, requestKey).catch(() => { /* The control may retry on demand. */ })
        }
      }
    })
  }

  function sharedLookupCacheKey(field: FlowDeskFilter, levels = sharedLookupLevels(field)) {
    const sessionRevision = String(readFlowDeskBootstrap().user?.sessionRevision || 'default')
    const sourceKey = String(field.optionSource?.key || field.optionsApi || field.key)
    return buildSharedLookupCacheKey(optionSubjectKey(), sessionRevision, sourceKey, levels)
  }

  function loadSharedLookupSnapshot(
    api: string,
    requestKey: string,
    field: FlowDeskFilter,
    generation: number
  ): Promise<void> {
    if (optionDataRuntime.isRemoteDisabled()) {
      return Promise.resolve()
    }
    const abortController = new AbortController()
    remoteOptionAbortControllers.set(requestKey, abortController)
    const levels = sharedLookupLevels(field)
    const cacheKey = sharedLookupCacheKey(field, levels)
    return (async () => {
      const index = await loadSharedLookupCached({
        cacheKey,
        subjectKey: optionSubjectKey(),
        api,
        levels,
        normalizeLegacyRows: normalizeCascadeOptionRows,
        signal: abortController.signal
      })
      if (searchFormDisposed || !isCurrentSharedLookupRequest(requestKey, generation)) return
      publishSharedLookupIndex(requestKey, levels, index)
    })().finally(() => {
      if (remoteOptionAbortControllers.get(requestKey) === abortController) {
        remoteOptionAbortControllers.delete(requestKey)
      }
    })
  }

  function isCurrentSharedLookupRequest(requestKey: string, generation: number) {
    return sharedLookupRequestGenerations.get(requestKey) === generation
  }

  function invalidateSharedLookupRequests() {
    remoteOptionAbortControllers.forEach((controller, requestKey) => {
      sharedLookupRequestGenerations.set(
        requestKey,
        (sharedLookupRequestGenerations.get(requestKey) || 0) + 1
      )
      controller.abort()
    })
    remoteOptionAbortControllers.clear()
  }

  function isDeferredRemoteOptions(field: FlowDeskFilter) {
    // remoteOnOpen owns its trigger; the prefetch-ready watcher must not start a large
    // shared lookup behind the user's back just because report data has finished loading.
    return field.remoteOnOpen !== true
      && (isSharedLookup(field) || field.deferRemoteOptions === true)
  }

  function retryRemoteOptions(field: FlowDeskFilter) {
    if (!field.optionsApi) {
      return
    }
    const requestKey = optionRequestKey(field)
    const pending = remoteOptionPending[requestKey]
    if (pending) {
      void pending.then(() => retryRemoteOptions(field))
      return
    }
    if (
      isSharedLookup(field)
        ? remoteCascadeReady.value[requestKey] === true
        : Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)
    ) {
      return
    }
    loadRemoteOptions(field)
  }

  function optionDependencyParams(field: FlowDeskFilter) {
    const params: Record<string, unknown> = {}
    ;(field.dependsOn || []).forEach((key) => {
      const value = props.values[key]
      if (value !== undefined && value !== null && value !== '' && (!Array.isArray(value) || value.length > 0)) {
        params[key] = value
      }
    })
    return params
  }

  function optionDependencySignature(field: FlowDeskFilter) {
    return JSON.stringify(optionDependencyParams(field))
  }

  function optionRequestKey(field: FlowDeskFilter) {
    const sourceKey = isSharedLookup(field)
      ? `sharedLookup|${field.optionSource?.key || field.optionsApi || field.key}`
      : `${field.optionsApi || ''}|${optionDependencySignature(field)}`
    return `${optionSubjectKey()}|${sourceKey}`
  }

  function optionSubjectKey(value = props.subjectCacheKey) {
    return String(value || 'anonymous')
  }

  function syncSemanticSelectAllValue(field: FlowDeskFilter, options: FlowDeskOption[]) {
    if (!semanticFullySelectedFilterKeys().has(field.key) || !hasOptionValue(props.values[field.key])) {
      return
    }
    if (hasSelectAllValue(props.values[field.key])) {
      return
    }
    const next = usesVirtualSelect(field)
      ? [FD_SELECT_ALL_VALUE]
      : buildSelectDisplayState([], options).allValues
    if (optionValueSignature(props.values[field.key]) !== optionValueSignature(next)) {
      events.setFilter(field.key, next)
    }
  }

  function hasNestedOptionItems(options: FlowDeskOption[]) {
    const cached = nestedOptionItemsCache.get(options)
    if (cached !== undefined) {
      return cached
    }
    const hasNested = options.some((option) => Array.isArray(option.children) && option.children.length > 0)
    nestedOptionItemsCache.set(options, hasNested)
    return hasNested
  }

  /** Register reconciliation once after selection and dropdown consumers have been wired. */
  function start() {
    cascade.startSelectionReconciliation()
    watch(
      () => optionSubjectKey(),
      (_nextSubject, previousSubject) => {
        optionStore.resetSubject(previousSubject)
        clearSharedLookupCacheForSubject(previousSubject)
        remoteOptions.value = {}
        invalidateSharedLookupRequests()
        cascade.reset()
        Object.keys(remoteOptionPending).forEach((key) => delete remoteOptionPending[key])
        dependencySignatures.clear()

      }
    )
    watch(
      () => props.filters.map((field) => `${field.key}:${optionRequestKey(field)}`).join('|'),
      () => {
        props.filters.forEach((field) => {
          const signature = optionDependencySignature(field)
          const previous = dependencySignatures.get(field.key)
          dependencySignatures.set(field.key, signature)
          if (previous !== undefined && previous !== signature && field.remoteOnDependencyChange === true) {
            if (isMultiValueField(field)) {
              commitMultiSelectInteraction(field, [], false)
            } else {
              events.setFilter(field.key, '')
            }
          }
          // On-open option sources are driven by visible-change, not schema mount.
          if (field.remoteOnOpen === true) {
            return
          }
          loadRemoteOptions(field)
        })
      },
      { immediate: true }
    )
    watch(
      () => props.remoteOptionPrefetchReady,
      (ready) => {
        if (ready === false) {
          return
        }
        props.filters.forEach((field) => {
          if (isDeferredRemoteOptions(field)) {
            loadRemoteOptions(field)
          }
        })
      }
    )
    cascade.startCascadeReconciliation()
  }

  /** Refresh published session sources while retaining snapshots through transient failures. */
  function refreshSessionSelectors() {
    props.filters.forEach((field) => {
      const key = optionRequestKey(field)
      if (remoteOptions.value[key] && sessionSelectorSubject(field) && !optionStore.isNonCacheable(key)) {
        void loadSessionSelector(field, key, true).catch(() => {
          // Refresh failures leave the last authorized snapshot available.
        })
      }
    })
  }

  onBeforeUnmount(() => {
    searchFormDisposed = true
    invalidateSharedLookupRequests()
    optionStore.dispose()
  })

  return {
    rawFilterOptions, filterByKey, remoteOptions, remoteCascadeIndexes, remoteCascadeReady,
    optionSnapshotRevision, optionRequestKey, optionSubjectKey, isSelect, isTreeSelect,
    usesVirtualTreeSelect, usesVirtualSelect, hasNestedOptions, fullySelectedFilterStateReady,
    commitMultiSelectInteraction, loadRemoteOptions, retryRemoteOptions, refreshSessionSelectors, start,
    isDisposed: () => searchFormDisposed,
    sharedLookupLoading: (field: FlowDeskFilter) => isSharedLookup(field)
      && remoteCascadeLoading.value[optionRequestKey(field)] === true
      && !remoteCascadeIndexes.value[optionRequestKey(field)]
  }
}

export type SearchOptionSource = ReturnType<typeof useSearchOptionSource>
