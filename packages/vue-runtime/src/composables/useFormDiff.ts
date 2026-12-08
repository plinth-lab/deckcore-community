import type { FlowDeskField, FlowDeskOption } from '../schema/types'
import { buildStructuredRowDiff, type FormDiffChange } from '../services/formDiffItems'

export interface FormDiffContext {
  fields: () => FlowDeskField[]
  isFieldDisabled: (field: FlowDeskField) => boolean
  initialValue: (field: FlowDeskField) => unknown
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  isArrayField: (field: FlowDeskField) => boolean
  isEmpty: (value: unknown) => boolean
  splitSelectValue: (value: unknown) => unknown[]
  matchingOptionValue: (value: unknown, options: FlowDeskOption[]) => unknown
  serializeSelectionTable: (field: FlowDeskField, value: unknown) => unknown
  stableText: (value: unknown) => string
}

/** Normalizes schema values into comparable snapshots for edit diff confirmation. */
export function useFormDiff(context: FormDiffContext) {
  function isTrackedScopeHiddenField(field: FlowDeskField): boolean {
    return field.type === 'hidden' && field.key.startsWith('scope_')
  }

  function fields() {
    return context.fields().filter((field) => (
      field.submit !== false
      && (field.type !== 'hidden' || isTrackedScopeHiddenField(field))
      && !field.readonly
      && !context.isFieldDisabled(field)
    ))
  }

  function normalizeScopeAllFlag(value: unknown): number {
    if (Array.isArray(value)) {
      return value.some((item) => ['1', 'true', 'on', 'yes'].includes(String(item ?? '').toLowerCase())) ? 1 : 0
    }
    if (context.isEmpty(value)) return 0
    return ['1', 'true', 'on', 'yes'].includes(String(value).toLowerCase()) ? 1 : 0
  }

  function normalizeValue(field: FlowDeskField, value: unknown): unknown {
    if (field.type === 'hidden' && field.key.startsWith('scope_all__')) {
      return normalizeScopeAllFlag(value)
    }
    if (field.type === 'hidden' && (field.key.startsWith('scope_values__') || field.key.startsWith('scope_denied__'))) {
      return Array.from(new Set(
        context.splitSelectValue(value).map((item) => String(item ?? '').trim()).filter(Boolean)
      )).sort()
    }
    if (field.type === 'selectionTable') {
      const serialized = context.serializeSelectionTable(field, value)
      return context.splitSelectValue(serialized)
        .map((item) => context.matchingOptionValue(item, context.fieldOptions(field)))
        .map(normalizedValue)
    }
    if (context.isArrayField(field)) {
      return context.splitSelectValue(value)
        .map((item) => context.matchingOptionValue(item, context.fieldOptions(field)))
        .map(normalizedValue)
    }
    if (field.type === 'radio' || field.type === 'select') {
      const nextValue = context.isEmpty(value) && field.defaultValue !== undefined ? field.defaultValue : value
      return normalizedValue(context.matchingOptionValue(nextValue, context.fieldOptions(field)))
    }
    if (field.type === 'switch') {
      if (context.isEmpty(value)) return 0
      return ['1', 'true', 'on', 'yes'].includes(String(value).toLowerCase()) ? 1 : 0
    }
    if (field.key === 'and_sign') return normalizeAndroidSign(value)
    return normalizedValue(value)
  }

  function comparisonValue(field: FlowDeskField, value: unknown): unknown {
    if (field.type !== 'selectionTable' || !Array.isArray(value)) return value
    return [...value].sort((left, right) => context.stableText(left).localeCompare(context.stableText(right)))
  }

  function buildChanges(payload: Record<string, unknown>): FormDiffChange[] {
    return fields()
      .filter((field) => Object.prototype.hasOwnProperty.call(payload, field.key))
      .map((field) => {
        const oldValue = normalizeValue(field, context.initialValue(field))
        const newValue = normalizeValue(field, payload[field.key])
        if (context.stableText(comparisonValue(field, oldValue)) === context.stableText(comparisonValue(field, newValue))) {
          return null
        }
        const rowDiff = buildStructuredRowDiff(oldValue, newValue, field.structuredRows?.fields)
        return {
          key: field.key,
          label: field.label || field.key,
          oldText: fieldDisplayText(field, oldValue),
          newText: fieldDisplayText(field, newValue),
          ...(rowDiff && rowDiff.items.length > 0 ? { rowDiff } : {})
        }
      })
      .filter((item): item is FormDiffChange => Boolean(item))
  }

  function normalizeAndroidSign(value: unknown): string[] {
    if (context.isEmpty(value)) return []
    const text = Array.isArray(value) ? value.join('\n') : String(value)
    return text.split(/[\r,\n]+/).map((item) => item.replace(/[:\s]/g, '').trim().toLowerCase()).filter(Boolean)
  }

  function normalizedValue(value: unknown): unknown {
    if (value === undefined || value === null) return ''
    if (Array.isArray(value)) return value.map(normalizedValue)
    if (typeof value === 'object') {
      return Object.keys(value as Record<string, unknown>).sort().reduce<Record<string, unknown>>((result, key) => {
        result[key] = normalizedValue((value as Record<string, unknown>)[key])
        return result
      }, {})
    }
    return value
  }

  function flattenOptions(options: FlowDeskOption[]): FlowDeskOption[] {
    const result: FlowDeskOption[] = []
    const walk = (items: FlowDeskOption[]) => {
      for (const item of items) {
        if (!item) continue
        result.push(item)
        if (Array.isArray(item.children) && item.children.length) {
          walk(item.children)
        }
      }
    }
    walk(options)
    return result
  }

  function formatOptionText(value: unknown, options: FlowDeskOption[]): string {
    if (value === '' || value === undefined || value === null) return '空'
    const raw = String(value)
    const matched = options.find((item) => String(item.value) === raw)
    if (!matched) return valueText(value)
    const label = String(matched.label ?? '').trim()
    if (!label || label === raw) return raw
    // Avoid duplicating `[value]` if the backend option label already carries it.
    if (label.startsWith(`[${raw}]`) || label.startsWith(`【${raw}】`)) {
      return label
    }
    return `[${raw}]${label}`
  }

  function isOptionField(field: FlowDeskField): boolean {
    return field.type === 'select'
      || field.type === 'multiSelect'
      || field.type === 'radio'
      || field.type === 'checkbox'
      || field.type === 'selectionTable'
  }

  function fieldDisplayText(field: FlowDeskField, value: unknown): string {
    if (field.type === 'switch' || (field.type === 'hidden' && field.key.startsWith('scope_all__'))) {
      return Number(value) === 1 ? '开启' : '关闭'
    }
    if (isOptionField(field)) {
      const options = flattenOptions(context.fieldOptions(field))
      if (options.length) {
        if (Array.isArray(value)) {
          return value.length ? value.map((item) => formatOptionText(item, options)).join('\n') : '空'
        }
        return formatOptionText(value, options)
      }
    }
    return valueText(value)
  }

  function valueText(value: unknown): string {
    if (value === '') return '空'
    if (Array.isArray(value)) return value.length ? value.map(valueText).join('\n') : '空'
    if (typeof value === 'object' && value !== null) return JSON.stringify(value, null, 2)
    if (value === true) return '是'
    if (value === false) return '否'
    return String(value)
  }

  return { fields, normalizeValue, comparisonValue, buildChanges, valueText }
}
