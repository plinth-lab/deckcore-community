import type { FlowDeskField } from '../schema/types'
import type { DetailColumn } from '../components/schema/DeckCoreDetailValue.vue'

export interface FormDialogValueRuntimeContext {
  values: Record<string, unknown>
  rawEmpty: Set<string>
  isEmpty: (value: unknown) => boolean
  isReadonlyText: (field: FlowDeskField) => boolean
  fieldNote: (field: FlowDeskField) => string
  optionLabelValue: (field: FlowDeskField) => unknown
  structuredRowsValue: (field: FlowDeskField) => unknown
  detailAdapter: (field: FlowDeskField, value: unknown) => { value?: unknown; columns?: DetailColumn[] }
}

/** Keeps form-only display, numeric input and DOM naming rules out of the dialog shell. */
export function useFormDialogValueRuntime(context: FormDialogValueRuntimeContext) {
  function detailUsesOptionLabel(field: FlowDeskField, value: unknown) {
    if (['staticText', 'upload', 'imageUpload', 'structuredRows', 'selectionTable', 'fieldOrder', 'richText'].includes(field.type)) return false
    if (Array.isArray(value) || (value !== null && typeof value === 'object')) return false
    const hasStatic = Array.isArray(field.options)
      ? field.options.length > 0
      : Boolean(field.options?.items?.length)
    return Boolean(hasStatic || field.optionsApi)
  }

  function staticTextValue(field: FlowDeskField) {
    const value = context.values[field.key]
    if (value !== undefined && value !== null && value !== '') return String(value)
    if (field.defaultValue !== undefined && field.defaultValue !== null && field.defaultValue !== '') return String(field.defaultValue)
    if (context.isReadonlyText(field)) return ''
    return context.fieldNote(field)
  }

  function detailValue(field: FlowDeskField) {
    const value = field.type === 'staticText' ? staticTextValue(field) : context.values[field.key]
    if (detailUsesOptionLabel(field, value)) return context.optionLabelValue(field)
    return context.detailAdapter(field, value).value
  }

  function detailColumns(field: FlowDeskField) {
    const value = field.type === 'structuredRows' ? context.structuredRowsValue(field) : context.values[field.key]
    return context.detailAdapter(field, value).columns
  }

  function numberModelValue(value: unknown): number | undefined {
    if (context.isEmpty(value)) return undefined
    const numberValue = Number(value)
    return Number.isFinite(numberValue) ? numberValue : undefined
  }

  function handleNumberInput(key: string, value: number | null | undefined) {
    if (value === null || value === undefined) {
      context.rawEmpty.add(key)
      context.values[key] = ''
      return
    }
    context.rawEmpty.delete(key)
    context.values[key] = value
  }

  function updateNumberValue(key: string, value: number | null | undefined) {
    if (context.rawEmpty.has(key) && (value === null || value === undefined || value === 0)) {
      context.values[key] = ''
      return
    }
    context.values[key] = value === null || value === undefined ? '' : value
  }

  function handleNumberBlur(key: string, event: FocusEvent) {
    if (context.rawEmpty.has(key) || (event.target instanceof HTMLInputElement && event.target.value === '')) context.values[key] = ''
    context.rawEmpty.delete(key)
  }

  function safeDomKey(key: string) { return key.replace(/[^a-zA-Z0-9_-]/g, '-') }
  function fieldInputId(key: string) { return `fd-form-${safeDomKey(key)}` }
  function fieldInputName(key: string) { return `form[${key}]` }
  function dateInputId(key: string, type: string) {
    if (type === 'dateRange' || type === 'monthRange' || type === 'dateTimeRange') {
      return [`${fieldInputId(key)}-start`, `${fieldInputId(key)}-end`]
    }
    return fieldInputId(key)
  }

  return {
    detailUsesOptionLabel, staticTextValue, detailValue, detailColumns,
    numberModelValue, handleNumberInput, updateNumberValue, handleNumberBlur,
    dateInputId, fieldInputId, fieldInputName, safeDomKey
  }
}
