import { watch } from 'vue'
import type { FlowDeskField, FlowDeskForm } from '../schema/types'

export interface FormOptionLifecycleGroup {
  key: string
  levels: Array<{ fieldKey: string; level: number }>
  valueSignatures?: Record<string, string>
}

export interface FormOptionLifecycleContext {
  visible: () => boolean
  form: () => FlowDeskForm | undefined
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  isArrayField: (field: FlowDeskField) => boolean
  isMultiSelect: (field: FlowDeskField) => boolean
  subject: () => string
  ownsOptionDataRuntime: boolean
  disposeSubject: (subject: string) => void
  resetSubject: (previousSubject?: string) => void
  clearOptionState: () => void
  clearPendingOptions: () => void
  invalidateReuse: () => void
  beginForm: () => void
  clearSessionCache: (field: FlowDeskField) => void
  loadFieldOptions: (field: FlowDeskField) => void | Promise<unknown>
  shouldLoadFieldOptions: (field: FlowDeskField) => boolean
  loadVisibleStructuredRowsConfigOptions: (field: FlowDeskField) => void
  loadFieldOrder: (field: FlowDeskField) => void | Promise<unknown>
  optionCacheKey: (api: string, dependencies?: string[], row?: Record<string, unknown>, includeDependencies?: boolean) => string
  optionDependencySignature: () => string
  optionValueSignature: (value: unknown) => string
  parseDependencySignature: (signature: unknown) => Record<string, unknown>
  dependenciesChanged: (
    dependencies: string[] | undefined,
    current: Record<string, unknown>,
    previous: Record<string, unknown>
  ) => boolean
  isStructuredRowsReady: (field: FlowDeskField) => boolean
  structuredRowsRows: (field: FlowDeskField) => Array<Record<string, unknown>>
  loadVisibleStructuredRowOptions: (field: FlowDeskField, row: Record<string, unknown>) => void
  sharedLookupGroups: () => FormOptionLifecycleGroup[]
  sharedLookupReady: (key: string) => boolean
  reconcileSharedLookup: (key: string, levels: Array<{ fieldKey: string; level: number }>) => void
  pruneSharedLookup: (key: string, levels: Array<{ fieldKey: string; level: number }>, changedFieldKey: string) => void
  clearUnavailableDependentOptionValues: () => void
  normalizeDynamicOptionValues: () => void
  autoFillApplying: () => boolean
  autoFillApplyingDefaults: () => boolean
  initializing: () => boolean
  clearHiddenFormValues: () => void
  applyNoEmptyDefaults: () => void
  applyAutoFillFields: (mode: 'interactive') => void
  updateServerDerivations: () => void
  lookupRequestSignature: () => string
  lookupStatus: () => string
  lookupCurrentSignature: () => string
  invalidateLookup: () => void
}

/**
 * Registers the cross-field option lifecycle in one place. The runtime only
 * schedules invalidation and loading; values, caches, permissions and row data
 * remain owned by the form host and the specialized option runtimes.
 */
export function useFormOptionLifecycle(context: FormOptionLifecycleContext) {
  function clearRecord(record: Record<string, unknown>) {
    Object.keys(record).forEach((key) => delete record[key])
  }

  watch(
    () => context.sharedLookupGroups().map((group) => {
      const valueSignatures: Record<string, string> = {}
      group.levels.forEach((level) => {
        valueSignatures[level.fieldKey] = context.optionValueSignature(context.values[level.fieldKey])
      })
      return { ...group, valueSignatures }
    }),
    (groups, previousGroups) => {
      groups.forEach((group) => {
        context.reconcileSharedLookup(group.key, group.levels)
        if (!context.sharedLookupReady(group.key)) return
        const previous = previousGroups?.find((item) => item.key === group.key)
        const changed = group.levels.find((level) => (
          group.valueSignatures?.[level.fieldKey] !== previous?.valueSignatures?.[level.fieldKey]
        ))
        if (!changed) return
        context.pruneSharedLookup(group.key, group.levels, changed.fieldKey)
      })
    },
    { deep: true }
  )

  watch(
    () => context.subject(),
    (_nextSubject, previousSubject) => {
      if (context.ownsOptionDataRuntime && previousSubject) context.disposeSubject(previousSubject)
      context.clearOptionState()
      context.resetSubject(previousSubject)
    }
  )

  watch(
    () => context.form(),
    () => context.invalidateReuse(),
    { immediate: true }
  )

  watch(
    () => [context.form(), context.subject()],
    () => {
      context.clearPendingOptions()
      context.beginForm()
      context.form()?.sections.forEach((section) => section.fields.forEach((field) => {
        context.clearSessionCache(field)
        if (field.optionsApi) context.loadFieldOptions(field)
        if (field.type === 'structuredRows') context.loadVisibleStructuredRowsConfigOptions(field)
        if (field.type === 'fieldOrder') context.loadFieldOrder(field)
      }))
    },
    { immediate: true }
  )

  watch(
    () => context.fields()
      .filter((field) => field.optionsApi && context.shouldLoadFieldOptions(field))
      .map((field) => field.key)
      .join('|'),
    (visibleKeys, previousVisibleKeys) => {
      const previous = new Set(String(previousVisibleKeys || '').split('|').filter(Boolean))
      context.fields().forEach((field) => {
        if (field.optionsApi && context.shouldLoadFieldOptions(field) && !previous.has(field.key)) {
          context.loadFieldOptions(field)
        }
      })
    }
  )

  watch(
    () => context.optionDependencySignature(),
    (signature, previousSignature) => {
      const current = context.parseDependencySignature(signature)
      const previous = context.parseDependencySignature(previousSignature)
      context.clearUnavailableDependentOptionValues()
      context.form()?.sections.forEach((section) => section.fields.forEach((field) => {
        const changed = context.dependenciesChanged(field.options?.dependsOn, current, previous)
        if (!context.initializing() && field.options?.remoteOnDependencyChange === true && changed) {
          context.values[field.key] = context.isMultiSelect(field) || field.type === 'selectionTable' ? [] : ''
        }
        if (field.optionsApi && field.options?.remoteOnDependencyChange === true && changed) {
          context.loadFieldOptions(field)
        }
        if (field.type === 'fieldOrder') context.loadFieldOrder(field)
        if (field.type !== 'structuredRows') return
        context.loadVisibleStructuredRowsConfigOptions(field)
        if (!context.isStructuredRowsReady(field)) return
        context.structuredRowsRows(field).forEach((row) => context.loadVisibleStructuredRowOptions(field, row))
      }))
      context.normalizeDynamicOptionValues()
    }
  )

  watch(
    context.values,
    () => {
      if (context.autoFillApplying() || context.autoFillApplyingDefaults() || context.initializing()) return
      context.clearHiddenFormValues()
      context.applyNoEmptyDefaults()
      context.applyAutoFillFields('interactive')
      context.updateServerDerivations()
      context.normalizeDynamicOptionValues()
      context.applyNoEmptyDefaults()
    },
    { deep: true }
  )

  watch(
    () => context.lookupRequestSignature(),
    (signature) => {
      if (context.initializing() || context.lookupStatus() === 'idle') return
      if (signature === context.lookupCurrentSignature()) return
      context.invalidateLookup()
    }
  )

  return { clearRecord }
}
