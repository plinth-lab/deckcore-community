import { reactive } from 'vue'
import type { FlowDeskField, FlowDeskOption } from '../schema/types'
import { readFlowDeskBootstrap } from '../bootstrap'
import { flowDeskErrorMessage } from '../services/http'
import { SelectorNotCacheableError, resolveSelectorSessionSubject } from '../services/versionedSelectorOptions'
import { OptionStore } from '../runtime/options/OptionStore'

export interface FormFieldOptionsContext {
  form: () => unknown
  subject: () => string
  subjectCacheKey: () => string
  mode: () => 'edit' | 'detail'
  fields: () => FlowDeskField[]
  optionCacheKey: (api: string, dependencies?: string[], row?: Record<string, unknown>, includeDependencies?: boolean) => string
  sharedLookupKey: (field: FlowDeskField) => string
  dependencyParams: (dependencies?: string[], row?: Record<string, unknown>) => Record<string, unknown>
  dependenciesReady: (dependencies?: string[]) => boolean
  shouldLoad: (field: FlowDeskField) => boolean
  isSharedLookup: (field: FlowDeskField) => boolean
  sharedLookupReady: (key: string) => boolean
  loadSharedLookup: (field: FlowDeskField, key: string) => Promise<FlowDeskOption[]>
  invalidateSharedLookup: (key: string) => void
  loadOptions: (api: string, params: Record<string, unknown>) => Promise<FlowDeskOption[]>
  normalizeOptions: (items: unknown) => FlowDeskOption[]
  isCurrentKey: (key: string) => boolean
  isAbortError: (error: unknown) => boolean
  isDisposed: () => boolean
  onLoaded: () => void
  onError: (message: string) => void
}

/** Owns ordinary field option fetches, authenticated session reuse, cache and request deduplication. */
export function useFormFieldOptions(context: FormFieldOptionsContext) {
  const cache = reactive<Record<string, FlowDeskOption[]>>({})
  const pending: Partial<Record<string, Promise<void>>> = {}
  const optionStore = new OptionStore()
  let refreshTimer: ReturnType<typeof setInterval> | undefined

  function clearSubscriptions() {
    optionStore.clearSubscriptions()
  }

  function resetSubject(previousSubject?: string) {
    if (previousSubject) optionStore.resetSubject(previousSubject)
    Object.keys(cache).forEach((key) => delete cache[key])
    Object.keys(pending).forEach((key) => delete pending[key])
  }

  function beginForm() {
    Object.keys(pending).forEach((key) => delete pending[key])
    clearSubscriptions()
    context.fields().forEach((field) => {
      if (field.optionSessionCache && field.optionsApi) delete cache[context.optionCacheKey(field.optionsApi)]
    })
  }

  function selectorSubject(field: FlowDeskField): string {
    if (!field.optionSessionCache || !field.optionsApi || context.isSharedLookup(field)
      || field.options?.dependsOn?.length || field.options?.remoteOnDependencyChange) return ''
    return resolveSelectorSessionSubject(context.subjectCacheKey())
  }

  async function loadSession(field: FlowDeskField, key: string, refreshOnly = false): Promise<FlowDeskOption[]> {
    const subject = selectorSubject(field)
    const api = field.optionsApi!
    if (!subject) return context.loadOptions(api, {})
    const formAtRequest = context.form()
    const source = field.optionIdentity || api
    const isCurrent = () => !context.isDisposed() && context.form() === formAtRequest
      && context.optionCacheKey(api) === key && selectorSubject(field) === subject
    return optionStore.loadSnapshot<FlowDeskOption>({
      key,
      subscriptionKey: JSON.stringify([subject, source, field.key]),
      api,
      subjectCacheKey: context.subjectCacheKey(),
      sessionCache: true,
      sourceIdentity: source,
      refreshOnly,
      normalizeItems: context.normalizeOptions,
      isCurrent,
      loadFallback: () => context.loadOptions(api, {}),
      onUpdate: (items) => { cache[key] = items },
      onInvalidate: (error) => {
        if (!Object.prototype.hasOwnProperty.call(cache, key)) cache[key] = []
        if (error instanceof SelectorNotCacheableError) {
          void loadField(field)
        }
      }
    })
  }

  async function loadField(field: FlowDeskField) {
    if (!field.optionsApi || !context.shouldLoad(field)) return
    const source = context.isSharedLookup(field)
    const remote = field.options?.remoteOnDependencyChange === true
    const sessionSubject = source ? '' : selectorSubject(field)
    if (!source && field.optionSessionCache && !sessionSubject && readFlowDeskBootstrap().user?.subjectCacheKey) return
    if (remote && !context.dependenciesReady(field.options?.dependsOn)) {
      cache[context.optionCacheKey(field.optionsApi, field.options?.dependsOn, {}, true)] = []
      return
    }
    const key = source
      ? context.sharedLookupKey(field)
      : context.optionCacheKey(field.optionsApi, field.options?.dependsOn, {}, remote)
    if (source ? context.sharedLookupReady(key) : Boolean(cache[key])) return
    if (pending[key]) return pending[key]
    const formAtRequest = context.form()
    const subjectAtRequest = context.subject()
    const revisionAtRequest = readFlowDeskBootstrap().user?.sessionRevision
    const request = (source
      ? context.loadSharedLookup(field, key)
      : (sessionSubject && !optionStore.isNonCacheable(key)
          ? loadSession(field, key)
          : context.loadOptions(field.optionsApi, remote ? context.dependencyParams(field.options?.dependsOn) : {}))
    ).then((items) => {
      if (context.isDisposed() || context.form() !== formAtRequest || context.subject() !== subjectAtRequest
        || readFlowDeskBootstrap().user?.sessionRevision !== revisionAtRequest) return
      if (!source) cache[key] = items
      context.onLoaded()
    }).catch((error) => {
      if (context.isDisposed() || context.form() !== formAtRequest || !context.isCurrentKey(key)
        || readFlowDeskBootstrap().user?.sessionRevision !== revisionAtRequest) return
      if (!context.isAbortError(error)) context.onError(flowDeskErrorMessage(error, '加载选项失败'))
      if (source) {
        context.invalidateSharedLookup(key)
        return
      }
      if (!Object.prototype.hasOwnProperty.call(cache, key)) cache[key] = []
    }).finally(() => {
      if (pending[key] === request) delete pending[key]
    })
    pending[key] = request
    return request
  }

  function refreshSessionSelectors() {
    context.fields().forEach((field) => {
      if (!field.optionsApi || !selectorSubject(field) || !context.shouldLoad(field)) return
      const key = context.optionCacheKey(field.optionsApi)
      if (cache[key] && !optionStore.isNonCacheable(key)) {
        void loadSession(field, key, true).catch(() => { /* Preserve the last usable snapshot on transient failures. */ })
      }
    })
  }

  function startRefreshTimer() {
    if (refreshTimer) clearInterval(refreshTimer)
    refreshTimer = setInterval(() => {
      if (typeof document !== 'undefined' && document.hidden) return
      refreshSessionSelectors()
    }, 30_000)
  }

  function stopRefreshTimer() {
    if (refreshTimer) {
      clearInterval(refreshTimer)
      refreshTimer = undefined
    }
  }

  function dispose() {
    stopRefreshTimer()
    optionStore.dispose()
    Object.keys(pending).forEach((key) => delete pending[key])
  }

  return { cache, pending, nonCacheable: optionStore.nonCacheable, optionStore, loadField, selectorSubject, loadSession, clearSubscriptions, resetSubject, beginForm, refreshSessionSelectors, startRefreshTimer, stopRefreshTimer, dispose }
}
