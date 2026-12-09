import type { FlowDeskField, FlowDeskStructuredRowField } from '../schema/types'
import { matchesRule } from '../services/formRules'
import type { RowRecord } from '../services/structuredRows'
import { delimitedTextToRows, rowsToCsvText, rowsToStorageRecord, storageRecordToRows } from '../services/structuredRows'
import { useFormPayload } from './useFormPayload'
import { useFormDiff } from './useFormDiff'
import { useFormSubmitPipeline } from './useFormSubmitPipeline'

import type { FormDiffChange } from '../services/formDiffItems'

type DiffChange = FormDiffChange

export interface FormDialogSubmitRuntimeContext {
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  mode: () => 'edit' | 'detail'
  operation: () => 'create' | 'edit' | 'detail'
  /** Read the current form policy at submission time; confirmation-only commands may have no editable diff. */
  diffConfirmEnabled: () => boolean
  initialValues: () => Record<string, unknown> | undefined
  submitGroups: () => Array<{ fields: string[]; triggers: string[] }>
  baselines: Map<string, string>
  structuredRowsValue: (field: FlowDeskField) => unknown
  structuredRowsAllFields: (field: FlowDeskField) => FlowDeskField[]
  normalizeRows: (rows: RowRecord[], fields: FlowDeskField[]) => RowRecord[]
  injectConfig: (field: FlowDeskField, row: RowRecord) => RowRecord
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  isStorageRecord: (value: unknown) => boolean
  serialize: (field: FlowDeskField, value: unknown, values: Record<string, unknown>) => unknown
  adapterField: (field: FlowDeskField) => unknown
  fieldOptions: (field: FlowDeskField) => any[]
  isArrayField: (field: FlowDeskField) => boolean
  isEmpty: (value: unknown) => boolean
  splitValue: (value: unknown) => unknown[]
  matchingValue: (value: unknown, options: any[]) => string | number | null | undefined
  isFieldDisabled: (field: FlowDeskField) => boolean
  selectedAdditionalValues: () => Record<string, Record<string, unknown>>
  diffConfirm: { visible: boolean; pendingPayload: Record<string, unknown>; changes: DiffChange[] }
  emitSubmit: (payload: Record<string, unknown>) => void
  fieldLabel: (field: FlowDeskField) => string
  stableText: (value: unknown) => string
  submitGuards: {
    loading: () => boolean
    loadingError: () => string | undefined
    structuredDraft: () => FlowDeskField | undefined
    blockedDerivation: () => any
    blockedUpload: () => any
    lookupDisabled: () => boolean
    lookupStatusText: () => string
    validateFields: () => string
    validationErrorCount: () => number
    validateStructuredRows: () => string | undefined
    warning: (message: string) => void
    error: (message: string) => void
    info: (message: string) => void
  }
}

/** Owns payload/diff/submit ordering; it never owns form values or server requests. */
export function useFormDialogSubmitRuntime(context: FormDialogSubmitRuntimeContext) {
  const shouldConfirmDiff = () => context.mode() === 'edit' && context.operation() === 'edit' && context.diffConfirmEnabled()
  function stableDiffText(value: unknown) {
    return context.stableText(value)
  }

  function editGroupValueSignature(field: FlowDeskField, value: unknown) {
    return stableDiffText(diff.comparisonValue(field, diff.normalizeValue(field, value)))
  }

  function initialConfigForStructuredRows(field: FlowDeskField, rows: RowRecord[]): Record<string, unknown> {
    const configFields = field.structuredRows?.configFields || []
    return configFields.reduce<Record<string, unknown>>((config, configField) => {
      const firstRowValue = rows.find(row => !context.isEmpty(row[configField.key]))?.[configField.key]
      config[configField.key] = firstRowValue ?? configField.defaultValue ?? ''
      return config
    }, {})
  }

  function cleanInitialStructuredRow(
    field: FlowDeskField,
    row: RowRecord,
    initialConfig: Record<string, unknown>,
    fields: FlowDeskStructuredRowField[]
  ): RowRecord {
    const next = { ...row }
    const baseValues = { ...(context.initialValues() || {}), ...initialConfig, ...next }
    fields.forEach((rowField) => {
      if (rowField.clearWhenHidden !== false && rowField.visibleWhen && !matchesRule(rowField.visibleWhen, baseValues)) {
        delete next[rowField.key]
      }
    })
    return (field.structuredRows?.configFields || []).length > 0 ? { ...next, ...initialConfig } : next
  }

  function initialValueForDiff(field: FlowDeskField) {
    const initialValue = context.initialValues()?.[field.key]
    if (field.type !== 'structuredRows') return initialValue
    const fields = context.structuredRowsAllFields(field) as unknown as FlowDeskStructuredRowField[]
    const rows = typeof initialValue === 'string'
      ? delimitedTextToRows(initialValue, fields)
      : Array.isArray(initialValue)
        ? context.normalizeRows(initialValue as RowRecord[], fields as any)
        : context.isStorageRecord(initialValue)
          ? storageRecordToRows(initialValue as any, fields)
          : []
    // diff 基准必须按初始行自身的 configFields（如 option_config.type / display_option）归一化，
    // 不能注入用户编辑后的实时 configValues，否则修改顶部配置项会被误判为“无变更”。
    const initialConfig = initialConfigForStructuredRows(field, rows)
    const cleanedRows = rows.map(row => cleanInitialStructuredRow(field, row, initialConfig, fields))
    if (field.structuredRows?.storage === 'tabText') return rowsToCsvText(cleanedRows, fields)
    if (field.structuredRows?.storage === 'rows') return cleanedRows
    return rowsToStorageRecord(cleanedRows, fields, field.structuredRows?.defaults || {})
  }

  const payload = useFormPayload({
    fields: context.fields,
    values: context.values,
    mode: context.mode,
    operation: context.operation,
    submitGroups: context.submitGroups,
    structuredRowsValue: context.structuredRowsValue,
    serialize: (field, value, values) => context.serialize(field, value, values),
    editGroupTriggerChanged: field => context.baselines.has(field.key)
      && context.baselines.get(field.key) !== editGroupValueSignature(field, context.values[field.key]),
    additionalValues: context.selectedAdditionalValues
  })

  const diff = useFormDiff({
    fields: context.fields,
    isFieldDisabled: context.isFieldDisabled,
    initialValue: initialValueForDiff,
    fieldOptions: context.fieldOptions,
    isArrayField: context.isArrayField,
    isEmpty: context.isEmpty,
    splitSelectValue: context.splitValue,
    matchingOptionValue: context.matchingValue,
    serializeSelectionTable: (field, value) => context.serialize(field, value, context.values),
    stableText: stableDiffText
  })

  const pipeline = useFormSubmitPipeline<Record<string, unknown>>({
    loading: context.submitGuards.loading,
    loadingError: () => context.submitGuards.loadingError() || '',
    structuredDraft: context.submitGuards.structuredDraft,
    blockedDerivation: context.submitGuards.blockedDerivation,
    blockedUpload: context.submitGuards.blockedUpload,
    lookupDisabled: context.submitGuards.lookupDisabled,
    lookupStatusText: context.submitGuards.lookupStatusText,
    validateFields: context.submitGuards.validateFields,
    validationErrorCount: context.submitGuards.validationErrorCount,
    validateStructuredRows: () => context.submitGuards.validateStructuredRows() || '',
    buildPayload: () => payload.buildPayload(),
    shouldConfirmDiff,
    buildDiffChanges: values => diff.buildChanges(values),
    showDiffConfirm: (pendingPayload, changes) => {
      context.diffConfirm.pendingPayload = pendingPayload
      context.diffConfirm.changes = changes
      context.diffConfirm.visible = true
    },
    emitSubmit: context.emitSubmit,
    warning: context.submitGuards.warning,
    error: context.submitGuards.error,
    info: context.submitGuards.info,
    fieldLabel: context.fieldLabel
  })

  function setUserFieldValue(key: string, value: unknown) {
    if (!context.baselines.has(key)) {
      const field = context.fields().find(item => item.key === key)
      if (field) context.baselines.set(key, editGroupValueSignature(field, context.values[key]))
    }
    context.values[key] = value
  }

  function cancelDiffConfirm() {
    context.diffConfirm.visible = false
    context.diffConfirm.pendingPayload = {}
    context.diffConfirm.changes = []
  }

  function confirmDiffSave() {
    const payloadValue = { ...context.diffConfirm.pendingPayload }
    cancelDiffConfirm()
    context.emitSubmit(payloadValue)
  }

  return {
    payload, diff, pipeline, setUserFieldValue, editGroupValueSignature,
    submit: pipeline.submit, submitPayload: payload.buildPayload,
    shouldConfirmDiff,
    buildDiffChanges: diff.buildChanges, diffFields: diff.fields,
    normalizedDiffValueForField: diff.normalizeValue,
    diffComparisonValue: diff.comparisonValue,
    diffValueText: diff.valueText, stableDiffText,
    cancelDiffConfirm, confirmDiffSave
  }
}
