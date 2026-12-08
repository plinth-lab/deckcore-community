import type { ComputedRef } from 'vue'
import type { FlowDeskField, FlowDeskFormSection, FlowDeskOption } from '../schema/types'

export interface FormFieldPresentationContext {
  mode: () => 'edit' | 'detail'
  operation: () => 'create' | 'edit' | 'detail'
  values: Record<string, unknown>
  validationErrors: Record<string, string>
  formLabelWidth: ComputedRef<string>
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  fieldRequired: (field: FlowDeskField) => { required: boolean }
  optionDependenciesReady: (field: FlowDeskField) => boolean
  isMultiSelect: (field: FlowDeskField) => boolean
}

/** Pure field presentation helpers; value mutation and option loading stay in the dialog. */
export function useFormFieldPresentation(context: FormFieldPresentationContext) {
  function fieldLabel(field: FlowDeskField) { return field.label || '' }

  function fieldNote(field: FlowDeskField) {
    const notes = [String(field.note || '')]
    const operationNote = field.operationNotes?.[context.operation()]
    if (operationNote) notes.push(String(operationNote))
    return notes.filter(Boolean).join('\n')
  }

  function plainLabelText(label: string) {
    return String(label || '').replace(/<br\s*\/?>(?=.)/gi, '').replace(/<[^>]+>/g, '').replace(/\s+/g, '')
  }

  function computedLabelWidth(fields: FlowDeskField[]) {
    const maxLength = fields.map((field) => plainLabelText(fieldLabel(field))).reduce((max, label) => Math.max(max, label.length), 0)
    return Math.max(110, Math.min(200, maxLength * 14 + 28))
  }

  function isMultiLine(field: FlowDeskField) {
    return ['textarea', 'richText', 'json', 'csv', 'structuredRows', 'selectionTable', 'fieldOrder', 'custom'].includes(field.type)
  }

  function isFullWidth(field: FlowDeskField) {
    return ['structuredRows', 'selectionTable', 'fieldOrder', 'richText', 'custom'].includes(field.type)
  }

  function fixedWidth(field: FlowDeskField) {
    const width = Number(field.width || 0)
    // PHP Field::__construct() sets 350 and legacy Layui forms set 300 as narrow defaults; treat <= 400 as adaptive so all fields align cleanly.
    if (!Number.isFinite(width) || width <= 0 || width <= 400) return 0
    return width
  }

  function fieldStyle(field: FlowDeskField) {
    if (isFullWidth(field)) {
      return { width: '100%' }
    }
    const explicit = fixedWidth(field)
    if (explicit > 0) {
      return { width: `${explicit}px`, maxWidth: '100%' }
    }
    return { width: '100%', maxWidth: '640px' }
  }

  function sectionDividerStyle(_section: FlowDeskFormSection) {
    return { width: '100%', maxWidth: '100%' }
  }

  function textareaRows(field: FlowDeskField) {
    const height = Number(field.height || 0)
    return !Number.isFinite(height) || height <= 0 ? 3 : Math.max(3, Math.min(30, Math.round(height / 24)))
  }

  function formItemClasses(field: FlowDeskField) {
    const required = context.fieldRequired(field)
    return {
      'fd-form-item--validation-error': Boolean(context.validationErrors[field.key]),
      'fd-form-item--required': required.required,
      'fd-form-item--single-line': !isMultiLine(field),
      'fd-form-item--multi-line': isMultiLine(field),
      'fd-form-item--has-note': Boolean(fieldNote(field)),
      'fd-form-item--structured-rows': field.type === 'structuredRows',
      'fd-form-item--selection-table': field.type === 'selectionTable',
      'fd-form-item--field-order': field.type === 'fieldOrder'
    }
  }

  function fieldControlClasses(field: FlowDeskField) {
    return {
      'fd-form-control--fill': isFullWidth(field),
      'fd-form-control--auto-height': field.autoHeight === true && context.isMultiSelect(field),
      'fd-form-control--dependency-missing': !context.optionDependenciesReady(field)
    }
  }

  function fieldControlDisabled(field: FlowDeskField) {
    return field.disabled === true || field.readonly === true || !context.optionDependenciesReady(field)
  }

  function isReadonlyText(field: FlowDeskField) {
    return field.type === 'text' && field.readonly === true && field.readonlyInput !== true
  }

  function isEditLabel(field: FlowDeskField) {
    return context.mode() === 'edit' && context.operation() === 'edit' && field.editMode === 'label'
  }

  function flattenOptions(options: FlowDeskOption[]): FlowDeskOption[] {
    return options.flatMap((option) => option.children?.length ? [option, ...flattenOptions(option.children)] : [option])
  }

  function optionLabelValue(field: FlowDeskField) {
    const raw = context.values[field.key]
    const labels = context.values.__field_labels
    const storedLabel = labels && typeof labels === 'object' && !Array.isArray(labels)
      ? (labels as Record<string, unknown>)[field.key]
      : undefined
    if (storedLabel !== undefined && storedLabel !== null && storedLabel !== '') return String(storedLabel)
    const value = String(raw ?? '')
    const matched = flattenOptions(context.fieldOptions(field)).find((option) => String(option.value) === value)
    return matched?.label || (value === '' ? '-' : value)
  }

  function fieldRequiredStatus(field: FlowDeskField): { state: 'missing' | 'filled' | 'inactive'; symbol: string; tooltip: string } | null {
    if (field.type === 'staticText') return null
    const required = context.fieldRequired(field).required
    const val = context.values[field.key]
    const filled = val !== undefined
      && val !== null
      && (Array.isArray(val) ? val.length > 0 : String(val).trim() !== '')
    if (required && !filled) {
      return { state: 'missing', symbol: '!', tooltip: '必填项（尚未填写）' }
    }
    if (filled) {
      return {
        state: 'filled',
        symbol: '✓',
        tooltip: required ? '必填项（已填写）' : '非必填项（已填写）'
      }
    }
    return { state: 'inactive', symbol: '-', tooltip: '非必填项' }
  }

  return {
    fieldLabel,
    fieldNote,
    plainLabelText,
    computedLabelWidth,
    isMultiLine,
    isFullWidth,
    fixedWidth,
    fieldStyle,
    sectionDividerStyle,
    textareaRows,
    formItemClasses,
    fieldRequiredStatus,
    fieldControlClasses,
    fieldControlDisabled,
    isReadonlyText,
    isEditLabel,
    flattenOptions,
    optionLabelValue
  }
}
