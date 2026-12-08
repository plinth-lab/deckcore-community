import { reactive, type Ref } from 'vue'
import { OptionDataRuntime } from '../runtime/options/OptionDataRuntime'
import { useSharedLookupRuntime } from './useSharedLookupRuntime'
import { useFormFieldOptions } from './useFormFieldOptions'

/** Composes shared lookup and ordinary-field option sources without owning form values. */
export function useFormDialogOptionSources(context: Record<string, any>) {
  const c = context
  const ownsOptionDataRuntime = !c.providedOptionDataRuntime
  const optionDataRuntime = c.providedOptionDataRuntime || new OptionDataRuntime()
  const sharedLookup = useSharedLookupRuntime({
    values: c.values,
    fields: c.fields,
    subject: c.subject,
    form: c.form,
    sessionRevision: c.sessionRevision,
    optionDataRuntime,
    request: c.request,
    normalizeOptions: c.normalizeOptions,
    isCurrentKey: c.isCurrentKey,
    isCurrentForm: c.isCurrentForm,
    isEmpty: c.isEmpty,
    selectAllValue: c.selectAllValue
  })
  const formFieldOptions = useFormFieldOptions({
    form: c.form,
    subject: c.subject,
    subjectCacheKey: c.subjectCacheKey,
    mode: c.mode,
    fields: c.fields,
    optionCacheKey: c.optionCacheKey,
    sharedLookupKey: sharedLookup.key,
    dependencyParams: c.dependencyParams,
    dependenciesReady: c.dependenciesReady,
    shouldLoad: c.shouldLoad,
    isSharedLookup: field => Boolean(sharedLookup.source(field)),
    sharedLookupReady: key => sharedLookup.ready[key] === true,
    loadSharedLookup: (field, key) => sharedLookup.load(field, key),
    invalidateSharedLookup: key => sharedLookup.invalidate(key),
    loadOptions: c.loadOptions,
    normalizeOptions: c.normalizeOptions,
    isCurrentKey: c.isCurrentKey,
    isAbortError: c.isAbortError,
    isDisposed: c.isDisposed,
    onLoaded: c.onLoaded,
    onError: c.onError
  })
  return {
    ownsOptionDataRuntime,
    optionDataRuntime,
    sharedLookup,
    formFieldOptions,
    fieldOptionsCache: formFieldOptions.cache,
    fieldOptionsPending: formFieldOptions.pending,
    nonCacheableFormSelectors: formFieldOptions.nonCacheable
    ,loadFieldOptions: (field: any) => formFieldOptions.loadField(field)
    ,formSelectorSubject: (field: any) => formFieldOptions.selectorSubject(field)
    ,loadSessionFormOptions: (field: any, key: string, refreshOnly = false) => formFieldOptions.loadSession(field, key, refreshOnly)
    ,loadSharedLookupSnapshot: (field: any, key: string) => sharedLookup.load(field, key)
    ,fieldSharedLookupSource: (field: any) => sharedLookup.source(field)
    ,sharedLookupKey: (field: any) => sharedLookup.key(field)
    ,sharedLookupIndex: (key: string, levels: any) => sharedLookup.index(key, levels)
    ,sharedLookupLevels: (source: any) => sharedLookup.levels(source)
    ,sharedLookupGroups: () => sharedLookup.groups()
    ,updateFieldSharedLookupSelectAllIntent: (field: any, value: unknown) => sharedLookup.updateIntent(field, value)
    ,clearFieldSharedLookupSelectAllIntent: (field: any) => sharedLookup.clearIntent(field)
    ,syncFormSharedLookupSelectAllValues: (key: string, levels: any) => sharedLookup.syncSelectAll(key, levels)
    ,reconcileFormSharedLookupSelectAllIntents: (key: string, levels: any) => sharedLookup.reconcileSelectAll(key, levels)
    ,pruneLoadedFormSharedLookupValues: (key: string, levels: any) => sharedLookup.prune(key, levels)
  }
}
