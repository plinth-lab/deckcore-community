import { nextTick, watch } from 'vue'
import type { FlowDeskField, FlowDeskForm } from '../schema/types'

export type FormInitializationMode = 'open' | 'reset'

export interface FormInitializationContext {
  visible: () => boolean
  loading: () => boolean
  mode: () => 'edit' | 'detail'
  form: () => FlowDeskForm | undefined
  initialValues: () => Record<string, unknown> | undefined
  fields: () => FlowDeskField[]
  formKey: () => string | undefined
  assertAdapters: () => void
  clearSelection: () => void
  clearExtraColumns: () => void
  nextReuseGeneration: () => void
  setReuseLoading: (loading: boolean) => void
  resetLookup: () => void
  resetServerDerivations: () => void
  resetUpload: () => void
  setInitializing: (initializing: boolean) => void
  clearValidationErrors: () => void
  clearValues: () => void
  clearNumberRawEmpty: () => void
  resetAutoFill: () => void
  clearUserEditBaselines: () => void
  resetOptionValues: () => void
  assignInitialValues: () => void
  setValue: (key: string, value: unknown) => void
  normalizeInitialValue: (field: FlowDeskField, source: unknown) => unknown
  clearStructuredRowsState: () => void
  initializeStructuredRowsField: (field: FlowDeskField) => void
  normalizeFieldOrderValue: (field: FlowDeskField) => void
  applyNoEmptyDefaults: () => void
  applyAutoFill: (mode: 'initial') => void
  captureHistoricalOptionValues: () => void
  normalizeDynamicOptionValues: () => void
  refreshInitialTemplateValues: () => void
  loadVisibleFieldOrders: () => void
  scheduleStructuredRowsHydration: () => void
  resetDialogPosition: () => void
  cancelDiffConfirm: () => void
  serverDerivationVersion: () => number
  initializeServerDerivations: () => void
  bindPageScopedDialogScrollCompensation: () => void
  unbindPageScopedDialogScrollCompensation: () => void
}

/**
 * Owns the form session lifecycle. Value ownership and field-specific rules
 * remain in the dialog through typed callbacks; this composable only fixes
 * the ordering and invalidates stale work when a dialog is reused.
 */
export function useFormInitialization(context: FormInitializationContext) {
  function initializeValues(mode: FormInitializationMode) {
    context.clearNumberRawEmpty()
    context.clearValidationErrors()
    context.clearValues()
    if (mode === 'open') context.resetAutoFill()
    context.clearUserEditBaselines()
    if (mode === 'open') context.resetOptionValues()
    context.assignInitialValues()

    context.fields().forEach((field) => {
      const initialValues = context.initialValues()
      const source = initialValues && Object.prototype.hasOwnProperty.call(initialValues, field.key)
        ? initialValues[field.key]
        : undefined
      const normalized = context.normalizeInitialValue(field, source)
      if (normalized !== undefined) {
        context.setValue(field.key, normalized)
      }
    })
  }

  function initializeStructuredRowsState(mode: FormInitializationMode) {
    if (mode === 'open') context.clearStructuredRowsState()
    context.fields().forEach((field) => {
      if (field.type === 'structuredRows') context.initializeStructuredRowsField(field)
      if (field.type === 'fieldOrder') context.normalizeFieldOrderValue(field)
    })
  }

  function prepareInitialValues(mode: FormInitializationMode) {
    initializeValues(mode)
    initializeStructuredRowsState(mode)
    context.applyNoEmptyDefaults()
    context.applyAutoFill('initial')
    if (mode === 'open') context.captureHistoricalOptionValues()
    if (mode === 'open') context.normalizeDynamicOptionValues()
    context.applyNoEmptyDefaults()
    context.refreshInitialTemplateValues()
    if (mode === 'open') {
      context.loadVisibleFieldOrders()
      context.scheduleStructuredRowsHydration()
    }
  }

  function openSession() {
    context.nextReuseGeneration()
    context.setReuseLoading(false)
    context.resetLookup()
    context.resetServerDerivations()
    context.resetUpload()
    context.setInitializing(true)
    prepareInitialValues('open')
    context.resetDialogPosition()
    context.cancelDiffConfirm()
    const deriveEpoch = context.serverDerivationVersion()
    nextTick(() => {
      if (deriveEpoch !== context.serverDerivationVersion()) return
      context.setInitializing(false)
      if (context.visible()) {
        context.initializeServerDerivations()
        context.bindPageScopedDialogScrollCompensation()
      } else {
        context.unbindPageScopedDialogScrollCompensation()
      }
    })
  }

  function reset() {
    if (context.mode() === 'detail' || context.loading()) return
    context.clearSelection()
    context.setInitializing(true)
    context.resetLookup()
    context.resetServerDerivations()
    prepareInitialValues('reset')
    context.setInitializing(false)
    nextTick(() => context.initializeServerDerivations())
  }

  watch(
    () => [context.visible(), context.loading(), context.initialValues(), context.formKey()],
    () => {
      context.clearSelection()
      context.clearExtraColumns()
      context.assertAdapters()
      // Defer full form initialization and server derivations until the record payload finishes loading.
      if (!context.visible() || context.loading()) return
      openSession()
    },
    { immediate: true }
  )

  return { reset, prepareInitialValues }
}
