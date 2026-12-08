import type { FlowDeskField, FlowDeskForm, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { FieldAdapterRegistry, FieldAdapterRuntime } from '../runtime/fields'

export interface FormFieldAdapterBridgeContext {
  registry: () => FieldAdapterRegistry
  runtime: () => FieldAdapterRuntime
  values: Record<string, unknown>
  operation: () => string
  visibleFields: () => FlowDeskField[]
  structuredRowsFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  structuredRowsValue: (field: FlowDeskField) => unknown
  requiredState: (field: FlowDeskField) => { required: boolean; message: string }
  label: (field: FlowDeskField) => string
  validationErrors: Record<string, string>
}

/** Bridges schema fields to adapter controls, validation, and structured display input. */
export function useFormFieldAdapterBridge(context: FormFieldAdapterBridgeContext) {
  function assertFormFieldAdapters(form?: FlowDeskForm) {
    form?.sections.forEach(section => {
      section.fields.forEach(field => context.registry().resolve(field.type))
    })
  }

  function control(field: FlowDeskField) {
    return context.registry().resolve(field.type).control || null
  }

  function adaptField(field: FlowDeskField): FlowDeskField {
    if (field.type === 'structuredRows') {
      return {
        ...field,
        structuredRows: field.structuredRows
          ? { ...field.structuredRows, fields: context.structuredRowsFields(field) }
          : field.structuredRows
      }
    }
    if (['select', 'multiSelect', 'radio', 'checkbox', 'selectionTable'].includes(field.type)) {
      return {
        ...field,
        options: { ...field.options, items: context.fieldOptions(field) }
      }
    }
    return field
  }

  function validateVisibleFields() {
    Object.keys(context.validationErrors).forEach(key => delete context.validationErrors[key])
    let firstError = ''
    context.visibleFields().forEach(field => {
      const required = context.requiredState(field)
      const label = context.label(field)
      const runtimeField = adaptField({
        ...field,
        validation: {
          ...field.validation,
          required: required.required,
          requiredMessage: required.message ? `${label}：${required.message}` : `${label}必填`
        }
      })
      const value = field.type === 'structuredRows'
        ? context.structuredRowsValue(field)
        : context.values[field.key]
      const result = context.runtime().validate(runtimeField, value, context.values)
      if (result.valid) return
      const message = result.issues[0]?.message || `${label}校验失败`
      context.validationErrors[field.key] = message
      if (!firstError) firstError = message
    })
    return firstError
  }

  function validationErrorCount() {
    return Object.keys(context.validationErrors).length
  }

  return { assertFormFieldAdapters, control, adaptField, validateVisibleFields, validationErrorCount }
}
