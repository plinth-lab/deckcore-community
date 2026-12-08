import type { FlowDeskField, FlowDeskOption } from '../schema/types'

export interface FormOptionNormalizationContext {
  values: Record<string, unknown>
  optionSubjectKey: () => string
  isEmpty: (value: unknown) => boolean
  fields: () => FlowDeskField[]
  structuredRowsFields: (field: FlowDeskField) => Array<{ dependsOn?: string[] }>
}

/**
 * Owns the pure option-shape and dependency-key rules shared by field and row
 * option loading. It deliberately does not own caches, requests, or writes.
 */
export function useFormOptionNormalization(context: FormOptionNormalizationContext) {
  function normalizeDependencyValue(value: unknown): unknown {
    if (Array.isArray(value)) {
      return value.map((item) => normalizeDependencyValue(item))
    }
    if (value && typeof value === 'object') {
      const record = value as Record<string, unknown>
      if (Object.prototype.hasOwnProperty.call(record, 'value')) {
        return normalizeDependencyValue(record.value)
      }
      if (Object.prototype.hasOwnProperty.call(record, 'key')) {
        return normalizeDependencyValue(record.key)
      }
    }
    return value
  }

  function normalizeOptionValue(value: unknown): string | number {
    const normalized = normalizeDependencyValue(value)
    return typeof normalized === 'number' ? normalized : String(normalized ?? '')
  }

  function normalizeOptionItems(items: unknown): FlowDeskOption[] {
    if (!items) {
      return []
    }
    if (Array.isArray(items)) {
      return items.map((item) => {
        if (typeof item !== 'object' || item === null) {
          return { label: String(item ?? ''), value: normalizeOptionValue(item) }
        }
        const option = item as Record<string, unknown> & { children?: unknown; options?: unknown }
        const children = Array.isArray(option.children)
          ? option.children
          : Array.isArray(option.options) ? option.options : []
        const normalized: FlowDeskOption = {
          label: String(option.label || option.key || option.value || ''),
          value: normalizeOptionValue(option.value !== undefined ? option.value : option.key),
          children: children.length > 0 ? normalizeOptionItems(children) : undefined
        }
        ;[
          'field_key', 'field_label', 'table_name', 'field_kind', 'config_field_kind',
          'source', 'scope_key', 'json_field', 'help', 'desc'
        ].forEach((key) => {
          if (option[key] !== undefined) {
            ;(normalized as unknown as Record<string, unknown>)[key] = option[key]
          }
        })
        if (option.disabled !== undefined) normalized.disabled = option.disabled === true
        if (option.color !== undefined) normalized.color = String(option.color)
        if (option.parentValue !== undefined) normalized.parentValue = normalizeOptionValue(option.parentValue)
        if (Array.isArray(option.parent_json_field)) {
          normalized.parent_json_field = option.parent_json_field.map((item) => String(item))
        }
        const additionalValues = option.additional_values || option.additionalValues
        if (additionalValues && typeof additionalValues === 'object' && !Array.isArray(additionalValues)) {
          normalized.additional_values = additionalValues as Record<string, unknown>
        }
        return normalized
      })
    }
    if (typeof items === 'object') {
      const record = items as Record<string, unknown>
      if (Array.isArray(record.items)) {
        return normalizeOptionItems(record.items)
      }
      return Object.entries(record).map(([value, label]) => ({
        label: String(label ?? value),
        value: normalizeOptionValue(value)
      }))
    }
    return []
  }

  function optionValueSignature(value: unknown) {
    return JSON.stringify(Array.isArray(value) ? value.map(String) : value ?? '')
  }

  function optionDependencySignature() {
    const dependencies: Record<string, unknown> = {}
    context.fields().forEach((field) => {
      collectDependencyValues(dependencies, field.options?.dependsOn)
      if (field.type === 'structuredRows') {
        context.structuredRowsFields(field).forEach((rowField) => {
          collectDependencyValues(dependencies, rowField.dependsOn)
        })
      }
    })
    return JSON.stringify(dependencies)
  }

  function parseOptionDependencySignature(signature: unknown): Record<string, unknown> {
    if (typeof signature !== 'string' || signature === '') return {}
    try {
      const parsed = JSON.parse(signature)
      return parsed && typeof parsed === 'object' ? parsed as Record<string, unknown> : {}
    } catch (_error) {
      return {}
    }
  }

  function optionDependenciesChanged(
    dependencies: string[] | undefined,
    current: Record<string, unknown>,
    previous: Record<string, unknown>
  ) {
    return (dependencies || []).some((fieldKey) => (
      JSON.stringify(normalizeDependencyValue(current[fieldKey]))
        !== JSON.stringify(normalizeDependencyValue(previous[fieldKey]))
    ))
  }

  function collectDependencyValues(target: Record<string, unknown>, dependencies?: string[]) {
    ;(dependencies || []).forEach((fieldKey) => {
      target[fieldKey] = normalizeDependencyValue(context.values[fieldKey])
    })
  }

  function dependencyParams(dependencies?: string[], row: Record<string, unknown> = {}) {
    const params: Record<string, unknown> = {}
    ;(dependencies || []).forEach((fieldKey) => {
      const normalized = normalizeDependencyValue(row[fieldKey] !== undefined
        ? row[fieldKey]
        : context.values[fieldKey])
      if (normalized !== undefined) params[fieldKey] = normalized
    })
    return params
  }

  function dependenciesReady(dependencies?: string[], row: Record<string, unknown> = {}) {
    return (dependencies || []).every((fieldKey) => {
      const value = row[fieldKey] !== undefined ? row[fieldKey] : context.values[fieldKey]
      return !context.isEmpty(normalizeDependencyValue(value))
    })
  }

  function optionCacheKey(
    api: string,
    dependencies?: string[],
    row: Record<string, unknown> = {},
    includeDependencies = false
  ) {
    const sourceKey = includeDependencies
      ? `${api}?${JSON.stringify(dependencyParams(dependencies, row))}`
      : api
    return `${context.optionSubjectKey()}|${sourceKey}`
  }

  return {
    normalizeDependencyValue,
    normalizeOptionValue,
    normalizeOptionItems,
    optionValueSignature,
    optionDependencySignature,
    parseOptionDependencySignature,
    optionDependenciesChanged,
    dependencyParams,
    dependenciesReady,
    optionCacheKey
  }
}
