import type { FlowDeskField } from '../schema/types'

export interface FormPayloadContext {
  fields: () => FlowDeskField[]
  values: Record<string, unknown>
  mode: () => 'edit' | 'detail'
  operation: () => 'create' | 'edit' | 'detail'
  submitGroups: () => Array<{ fields: string[]; triggers: string[] }>
  structuredRowsValue: (field: FlowDeskField) => unknown
  serialize: (field: FlowDeskField, value: unknown, values: Record<string, unknown>) => unknown
  editGroupTriggerChanged: (field: FlowDeskField) => boolean
  additionalValues: () => Record<string, unknown>
}

/** Builds the transport payload while keeping adapter and edit-baseline policy with the form host. */
export function useFormPayload(context: FormPayloadContext) {
  function buildPayload() {
    const values = context.values
    const payload: Record<string, unknown> = { ...values }
    context.fields().forEach((field) => {
      if (field.submit === false) {
        delete payload[field.key]
        return
      }
      if (!(field.key in values) && field.type !== 'structuredRows') return
      const value = field.type === 'structuredRows' ? context.structuredRowsValue(field) : values[field.key]
      payload[field.key] = context.serialize(field, value, values)
    })

    if (context.mode() === 'edit' && context.operation() === 'edit') {
      const fields = new Map(context.fields().map((field) => [field.key, field]))
      const supportedTypes = new Set(['text', 'password', 'textarea', 'richText', 'checkbox', 'select', 'multiSelect', 'radio', 'switch'])
      context.submitGroups().forEach((group) => {
        // A configured but unsupported trigger has no tracked edit baseline; keep its full payload.
        if (!group.triggers.length || group.triggers.some((key) => fields.has(key) && !supportedTypes.has(fields.get(key)!.type))) return
        if (group.triggers.some((key) => {
          const field = fields.get(key)
          return field && context.editGroupTriggerChanged(field)
        })) return
        group.fields.forEach((key) => delete payload[key])
      })
    }

    const additionalValues = context.additionalValues()
    if (Object.keys(additionalValues).length > 0) payload.__fd_additional_values = additionalValues
    return payload
  }

  return { buildPayload }
}
