import type { FlowDeskField, FlowDeskOption } from '../schema/types'
import { normalizeTreeSelectValues, toggleMultiSelectNodeValue } from '../services/selectDisplay'
import { normalizeVirtualMultiSelectUpdate, virtualMultiSelectModel } from '../services/virtualOptions'

export interface FormFieldSelectRuntimeContext {
  values: Record<string, unknown>
  options: (field: FlowDeskField) => FlowDeskOption[]
  setValue: (key: string, value: unknown) => void
  isDisabled: (field: FlowDeskField) => boolean
  clearSelectAllIntent: (field: FlowDeskField) => void
  updateSelectAllIntent: (field: FlowDeskField, value: unknown) => void
  usesVirtualOptions: (field: FlowDeskField, options: FlowDeskOption[]) => boolean
  hasNestedOptions: (options: FlowDeskOption[]) => boolean
  splitValue: (value: unknown) => unknown[]
  matchingValue: (value: unknown, options: FlowDeskOption[]) => string | number | null | undefined
  isEmpty: (value: unknown) => boolean
  treeOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
}

/** Owns ordinary field select projections and value normalization; option loading and field policy stay with the form host. */
export function useFormFieldSelectRuntime(context: FormFieldSelectRuntimeContext) {
  function isMultiSelectField(field: FlowDeskField) {
    return field.multiple === true || field.type === 'multiSelect'
  }

  function isArrayValueField(field: FlowDeskField) {
    return isMultiSelectField(field) || field.type === 'checkbox' || field.type === 'selectionTable'
  }

  function virtualSelectKey(field: FlowDeskField) {
    return `field:${field.key}`
  }

  function hasGroupedOptions(field: FlowDeskField) {
    return context.hasNestedOptions(context.options(field))
  }

  function usesVirtualTreeSelect(field: FlowDeskField) {
    return isMultiSelectField(field) && hasGroupedOptions(field)
  }

  function usesVirtualSelect(field: FlowDeskField) {
    if (isMultiSelectField(field) && hasGroupedOptions(field)) return false
    return context.usesVirtualOptions(field, context.options(field))
  }

  function fieldTreeOptions(field: FlowDeskField) {
    return context.treeOptions(context.options(field))
  }

  function multiSelectValue(field: FlowDeskField) {
    return context.splitValue(context.values[field.key])
      .map(value => context.matchingValue(value, context.options(field)))
      .filter(isOptionValue)
  }

  function flatMultiSelectValue(field: FlowDeskField) {
    return virtualMultiSelectModel(context.values[field.key], context.options(field))
  }

  function virtualMultiSelectValue(field: FlowDeskField) {
    return virtualMultiSelectModel(context.values[field.key], context.options(field))
  }

  function updateVirtualMultiSelect(field: FlowDeskField, value: unknown) {
    context.updateSelectAllIntent(field, value)
    context.setValue(field.key, normalizeVirtualMultiSelectUpdate(value, context.values[field.key], context.options(field)))
  }

  function normalizeMultiSelectUpdate(value: unknown, options: FlowDeskOption[] = []) {
    return normalizeTreeSelectValues(value, options)
  }

  function updateMultiSelect(field: FlowDeskField, value: unknown) {
    context.updateSelectAllIntent(field, value)
    context.setValue(field.key, normalizeMultiSelectUpdate(value, context.options(field)))
  }

  function updateFlatMultiSelect(field: FlowDeskField, value: unknown) {
    context.updateSelectAllIntent(field, value)
    context.setValue(field.key, normalizeVirtualMultiSelectUpdate(value, context.values[field.key], context.options(field)))
  }

  function removeSelectTag(field: FlowDeskField, removedValues: Array<string | number>) {
    context.clearSelectAllIntent(field)
    const removed = new Set(removedValues.map(String))
    context.setValue(field.key, normalizeTreeSelectValues(context.values[field.key], context.options(field))
      .filter(value => !removed.has(String(value))))
  }

  function treeNodeClick(field: FlowDeskField, option: FlowDeskOption) {
    if (context.isDisabled(field) || !option || typeof option !== 'object') return
    context.setValue(field.key, toggleMultiSelectNodeValue(context.values[field.key], option, context.options(field)))
  }

  function selectSingleOption(field: FlowDeskField, option: FlowDeskOption) {
    if (context.isDisabled(field) || option.disabled) return
    const next = String(context.values[field.key]) === String(option.value) ? '' : option.value
    context.setValue(field.key, field.forceDefault && context.isEmpty(next) ? field.defaultValue : next)
  }

  function choiceOptions(field: FlowDeskField) {
    return context.options(field).flatMap(option => option.children?.length ? option.children : [option])
  }

  function setRadioValue(field: FlowDeskField, value: string | number | boolean | undefined) {
    if (context.isDisabled(field)) return
    const option = choiceOptions(field).find(item => String(item.value) === String(value))
    if (option && !option.disabled) context.setValue(field.key, option.value)
  }

  return {
    isMultiSelectField,
    isArrayValueField,
    virtualSelectKey,
    hasGroupedOptions,
    usesVirtualTreeSelect,
    usesVirtualSelect,
    fieldTreeOptions,
    multiSelectValue,
    flatMultiSelectValue,
    virtualMultiSelectValue,
    updateVirtualMultiSelect,
    updateMultiSelect,
    updateFlatMultiSelect,
    removeSelectTag,
    treeNodeClick,
    selectSingleOption,
    choiceOptions,
    setRadioValue
  }
}

function isOptionValue(value: string | number | null | undefined): value is string | number {
  return value !== undefined && value !== null
}
