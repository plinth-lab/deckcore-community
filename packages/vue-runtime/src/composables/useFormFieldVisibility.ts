import type { FlowDeskField, FlowDeskForm, FlowDeskFormSection } from '../schema/types'

export interface FormFieldVisibilityContext {
  form: () => FlowDeskForm | undefined
  mode: () => 'edit' | 'detail'
  operation: () => string
  values: Record<string, unknown>
  isVisible: (field: FlowDeskField) => boolean
  isArrayField: (field: FlowDeskField) => boolean
  isEmpty: (value: unknown) => boolean
}

/** Owns operation-aware field and section projection while preserving hidden edit values. */
export function useFormFieldVisibility(context: FormFieldVisibilityContext) {
  function allFields() {
    return context.form()?.sections.flatMap(section => section.fields) || []
  }

  function operationDisabled(field: FlowDeskField) {
    return field.operationDisabled?.[context.operation()] === true
  }

  function operationVisible(field: FlowDeskField) {
    const rules = field.operationVisible
    return !rules || Object.keys(rules).length === 0 || rules[context.operation()] === true
  }

  function disabled(field: FlowDeskField) {
    return field.disabled === true || operationDisabled(field)
  }

  function withOperationState(field: FlowDeskField) {
    return operationDisabled(field) ? { ...field, disabled: true } : field
  }

  function sectionFields(fields: FlowDeskField[]) {
    return fields
      .filter(field => {
        if (field.type === 'hidden' || !operationVisible(field)) return false
        return context.mode() === 'detail'
          ? field.detailVisible !== false
            && (Array.isArray(context.form()?.detailFields) && (context.form()?.detailFields?.length || 0) > 0
              ? true
              : context.isVisible(field))
          : context.isVisible(field)
      })
      .map(withOperationState)
  }

  function visibleSections(): FlowDeskFormSection[] {
    const form = context.form()
    const sections = (form?.sections || [])
      .map(section => ({ ...section, fields: sectionFields(section.fields) }))
      .filter(section => section.fields.length > 0)
    if (context.mode() !== 'detail' || !form?.detailSection || !form.detailFields?.length) return sections

    const detailOrder = new Map(form.detailFields.map((key, index) => [key, index]))
    const detailFields = sections
      .flatMap(section => section.fields)
      .filter(field => detailOrder.has(field.key))
      .sort((left, right) => (detailOrder.get(left.key) || 0) - (detailOrder.get(right.key) || 0))
    const targetSection = form.sections.find(section => section.key === form.detailSection)
    return !targetSection || detailFields.length === 0 ? sections : [{ ...targetSection, fields: detailFields }]
  }

  function clearHiddenValues() {
    if (context.operation() === 'edit') return
    allFields().forEach(field => {
      if (field.clearWhenHidden !== true || context.isVisible(field)) return
      const emptyValue = context.isArrayField(field) ? [] : ''
      if (!context.isEmpty(context.values[field.key])) context.values[field.key] = emptyValue
    })
  }

  return { allFields, operationDisabled, operationVisible, disabled, withOperationState, sectionFields, visibleSections, clearHiddenValues }
}
