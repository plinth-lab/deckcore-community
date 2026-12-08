import type { FlowDeskField, FlowDeskOption } from '../schema/types'

type HistoricalValue = { value: string; drivers: string[]; signature: string }

export interface FormOptionValuesContext {
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  initialValues: () => Record<string, unknown> | undefined
  operation: () => 'create' | 'edit' | 'detail'
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  isEmpty: (value: unknown) => boolean
  isArrayField: (field: FlowDeskField) => boolean
  isMultiSelect: (field: FlowDeskField) => boolean
  dependencyReady: (field: FlowDeskField) => boolean
  signature: (value: unknown) => string
}

/** Normalizes option-backed values without owning option requests or field configuration. */
export function useFormOptionValues(context: FormOptionValuesContext) {
  const historical = new Map<string, HistoricalValue>()

  function reset() { historical.clear() }

  function flatten(options: FlowDeskOption[]): FlowDeskOption[] {
    return options.flatMap((option) => option.children?.length ? [option, ...flatten(option.children)] : [option])
  }

  function leaf(options: FlowDeskOption[]): FlowDeskOption[] {
    return options.flatMap((option) => option.children?.length ? leaf(option.children) : [option])
  }

  function split(value: unknown) {
    if (value === undefined || value === null || value === '') return []
    return String(value).split(/[,|\n\t]+/).map((item) => item.trim()).filter(Boolean)
  }

  function matching(value: unknown, options: FlowDeskOption[]): string | number | null | undefined {
    const option = flatten(options).find((item) => String(item.value) === String(value))
    if (option) return option.value
    if (value === undefined || value === null) return value
    return typeof value === 'string' || typeof value === 'number' ? value : String(value)
  }

  function normalizedDefaults(field: FlowDeskField) {
    return Array.isArray(field.defaultValue) ? field.defaultValue : split(field.defaultValue)
  }

  function capture() {
    if (context.operation() !== 'edit') return
    context.fields().forEach((field) => {
      const rules = field.flowdeskFieldConfig?.option_filter_rules || []
      if (!rules.length || !Object.prototype.hasOwnProperty.call(context.initialValues() || {}, field.key)) return
      const drivers = [...new Set(rules.flatMap((rule) => (
        rule.conditions?.length
          ? rule.conditions.map((condition) => condition.field)
          : [rule.driver || rule.field || '']
      )).filter(Boolean))]
      if (!drivers.length) return
      historical.set(field.key, {
        value: context.signature(context.values[field.key]),
        drivers,
        signature: context.signature(drivers.map((key) => context.values[key]))
      })
    })
  }

  function normalize() {
    context.fields().forEach((field) => {
      if (!['select', 'multiSelect', 'radio', 'selectionTable'].includes(field.type)) return
      const shouldNormalize = Boolean(field.flowdeskFieldConfig?.option_filter_rules?.length)
        || field.options?.remoteOnDependencyChange === true
      if (!shouldNormalize) return
      const previous = historical.get(field.key)
      if (previous) {
        const sameValue = previous.value === context.signature(context.values[field.key])
        const sameDrivers = previous.signature === context.signature(previous.drivers.map((key) => context.values[key]))
        if (sameValue && sameDrivers) return
        historical.delete(field.key)
      }
      const options = leaf(context.fieldOptions(field))
      if (!options.length) return
      const allowed = new Set(options.map((option) => String(option.value)))
      const fallback = normalizedDefaults(field).filter((value) => allowed.has(String(value)))
      if (context.isMultiSelect(field) || field.type === 'selectionTable') {
        const raw = context.values[field.key]
        const current = Array.isArray(raw) ? raw as unknown[] : split(raw)
        const next = current.filter((value) => allowed.has(String(value)))
        const finalValues = next.length ? next : (Array.isArray(raw) && raw.length === 0 ? [] : fallback)
        if (JSON.stringify(current.map(String)) !== JSON.stringify(finalValues.map(String))) context.values[field.key] = finalValues
        return
      }
      const current = context.values[field.key]
      if (!allowed.has(String(current ?? ''))) context.values[field.key] = fallback.length ? fallback[0] : ''
    })
  }

  function clearUnavailable() {
    context.fields().forEach((field) => {
      if (field.options?.remoteOnDependencyChange !== true || context.dependencyReady(field)) return
      context.values[field.key] = context.isMultiSelect(field) || field.type === 'selectionTable' ? [] : ''
    })
  }

  function selectedAdditionalValues() {
    const result: Record<string, Record<string, unknown>> = {}
    context.fields().forEach((field) => {
      if (!['select', 'multiSelect', 'radio'].includes(field.type)) return
      const selected: unknown[] = Array.isArray(context.values[field.key]) ? context.values[field.key] as unknown[] : [context.values[field.key]]
      if (!selected.some((value) => !context.isEmpty(value))) return
      flatten(context.fieldOptions(field)).forEach((option) => {
        if (!selected.some((value) => String(value) === String(option.value))) return
        const additional = option.additional_values || option.additionalValues
        if (!additional || typeof additional !== 'object') return
        result[field.key] = { ...(result[field.key] || {}), ...(additional as Record<string, unknown>) }
      })
    })
    return result
  }

  return { reset, flatten, leaf, split, matching, normalizedDefaults, capture, normalize, clearUnavailable, selectedAdditionalValues }
}
