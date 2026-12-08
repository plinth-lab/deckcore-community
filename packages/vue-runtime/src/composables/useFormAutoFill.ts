import { reactive } from 'vue'
import type { FlowDeskField, FlowDeskOption } from '../schema/types'
import { SourceChangeAutoFill } from '../runtime/form/SourceChangeAutoFill'

export interface FormAutoFillContext {
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  initialValues: () => Record<string, unknown> | undefined
  operation: () => 'create' | 'edit' | 'detail'
  preserveInitialSourceChange: () => boolean
  isEmpty: (value: unknown) => boolean
  isArrayField: (field: FlowDeskField) => boolean
  options: (field: FlowDeskField) => FlowDeskOption[]
  leafOptions: (options: FlowDeskOption[]) => FlowDeskOption[]
  splitValue: (value: unknown) => unknown[]
  selectedAdditionalValues: () => Record<string, Record<string, unknown>>
  signature: (value: unknown) => string
}

/** Applies schema auto-fill rules and no-empty defaults while keeping form values owned by the dialog. */
export function useFormAutoFill(context: FormAutoFillContext) {
  const ruleSignatures = reactive<Record<string, string>>({})
  const initializedTemplateRules = new Set<string>()
  const sourceChangeRules = new Map<string, SourceChangeAutoFill>()
  let applying = false
  let applyingDefaults = false

  function reset() {
    Object.keys(ruleSignatures).forEach((key) => delete ruleSignatures[key])
    initializedTemplateRules.clear()
    sourceChangeRules.clear()
  }

  function rules(field: FlowDeskField) {
    const rawRules = field.flowdeskFieldConfig?.auto_fill_rules
    if (!Array.isArray(rawRules)) return []
    return rawRules.filter((rule): rule is Record<string, unknown> => (
      typeof rule === 'object' && rule !== null
      && ['fixed', 'field', 'additional', 'template'].includes(String((rule as Record<string, unknown>).source_type || ''))
    ))
  }

  function ruleKey(field: FlowDeskField, rule: Record<string, unknown>, index: number) {
    return [field.key, index, String(rule.source_type || ''), String(rule.source_field || ''), String(rule.additional_key || ''), String(rule.template || '')].join('|')
  }

  function value(rule: Record<string, unknown>) {
    const sourceType = String(rule.source_type || '')
    if (sourceType === 'fixed') return rule.value ?? ''
    if (sourceType === 'field') {
      const key = String(rule.source_field || '')
      return key && Object.prototype.hasOwnProperty.call(context.values, key) ? context.values[key] : null
    }
    if (sourceType === 'additional') {
      const sourceField = String(rule.source_field || '')
      const additionalKey = String(rule.additional_key || '')
      if (!sourceField || !additionalKey) return null
      const additional = context.selectedAdditionalValues()
      if (Object.prototype.hasOwnProperty.call(additional[sourceField] || {}, additionalKey)) return additional[sourceField]?.[additionalKey]
      return Object.prototype.hasOwnProperty.call(context.values, sourceField) ? '' : null
    }
    if (sourceType === 'template') {
      const template = String(rule.template || '')
      return template ? renderTemplate(template, context.values) : null
    }
    return null
  }

  function ruleSignature(rule: Record<string, unknown>) {
    const sourceType = String(rule.source_type || '')
    if (sourceType === 'fixed') return context.signature(rule.value ?? '')
    if (sourceType === 'field') return context.signature(context.values[String(rule.source_field || '')])
    if (sourceType === 'additional') {
      const sourceField = String(rule.source_field || '')
      const key = String(rule.additional_key || '')
      return context.signature({ value: context.values[sourceField], additional: value(rule), key })
    }
    if (sourceType === 'template') {
      const template = String(rule.template || '')
      const sourceValues = templateKeys(template).reduce<Record<string, unknown>>((result, key) => {
        result[key] = templateFieldValue(context.values, key)
        return result
      }, {})
      return context.signature({ template, sourceValues })
    }
    return ''
  }

  function apply(mode: 'initial' | 'interactive' = 'interactive') {
    const fields = context.fields()
    if (!fields.length) return
    applying = true
    try {
      fields.forEach((field) => rules(field).forEach((rule, index) => {
        const current = context.values[field.key]
        const key = ruleKey(field, rule, index)
        if (rule.overwrite === 'source_change' && ['field', 'additional'].includes(String(rule.source_type))) {
          const sourceField = String(rule.source_field || '')
          const selected = context.selectedAdditionalValues()[sourceField] || {}
          const additionalKey = String(rule.additional_key || '')
          const candidate = rule.source_type === 'additional'
            ? (Object.prototype.hasOwnProperty.call(selected, additionalKey) ? selected[additionalKey] : null)
            : context.values[sourceField]
          let tracker = sourceChangeRules.get(key)
          if (!tracker) {
            tracker = new SourceChangeAutoFill()
            sourceChangeRules.set(key, tracker)
          }
          const next = tracker.update(
            context.signature(context.values[sourceField]),
            context.signature(current), candidate, mode === 'initial',
            context.operation() === 'edit' && context.preserveInitialSourceChange()
          )
          if (next !== undefined && context.signature(current) !== context.signature(next)) context.values[field.key] = next
          return
        }
        const signature = ruleSignature(rule)
        const changed = ruleSignatures[key] !== signature
        ruleSignatures[key] = signature
        if (mode === 'interactive' && !changed) return
        if (mode === 'initial' && !context.isEmpty(current)) return
        if (!field.readonly && String(rule.overwrite || 'empty') !== 'always' && !context.isEmpty(current)) return
        const next = value(rule)
        if (next === null) return
        if (mode === 'initial' && rule.source_type === 'template') initializedTemplateRules.add(key)
        if (String(current ?? '') !== String(next ?? '')) context.values[field.key] = next
      }))
    } finally {
      applying = false
    }
  }

  function refreshTemplates() {
    context.fields().forEach((field) => {
      if (!context.isEmpty(context.initialValues()?.[field.key])) return
      rules(field).forEach((rule, index) => {
        if (!initializedTemplateRules.has(ruleKey(field, rule, index))) return
        const next = value(rule)
        if (next !== null) context.values[field.key] = next
      })
    })
  }

  function applyDefaults() {
    const fields = context.fields()
    if (!fields.length) return
    applyingDefaults = true
    try {
      fields.forEach((field) => {
        if ((field.noEmpty !== true && field.forceDefault !== true) || field.defaultValue === undefined || !context.isEmpty(context.values[field.key])) return
        const next = defaultValue(field)
        if (next !== undefined && !context.isEmpty(next)) context.values[field.key] = next
      })
    } finally {
      applyingDefaults = false
    }
  }

  function defaultValue(field: FlowDeskField): unknown {
    const next = clone(field.defaultValue)
    if (context.isEmpty(next)) return undefined
    if (context.isArrayField(field)) {
      const defaults = Array.isArray(next) ? next : context.splitValue(next)
      if (!defaults.length) return undefined
      const options = context.leafOptions(context.options(field))
      if (!options.length) return defaults
      const allowed = new Set(options.map((option) => String(option.value)))
      const filtered = defaults.filter((item) => allowed.has(String(item)))
      return filtered.length ? filtered : undefined
    }
    if (field.type === 'select' || field.type === 'radio') {
      const options = context.leafOptions(context.options(field))
      if (options.length && !options.some((option) => String(option.value) === String(next))) return undefined
    }
    return next
  }

  function clone(value: unknown): unknown {
    if (Array.isArray(value)) return value.map(clone)
    if (value && typeof value === 'object') {
      if (typeof structuredClone === 'function') return structuredClone(value)
      return JSON.parse(JSON.stringify(value))
    }
    return value
  }

  function templateKeys(template: string) {
    const keys: string[] = []
    template.replace(/\{([A-Za-z_][A-Za-z0-9_.]*)\}/g, (_match, key: string) => { if (!keys.includes(key)) keys.push(key); return '' })
    return keys
  }
  function templateFieldValue(source: Record<string, unknown>, key: string) {
    if (Object.prototype.hasOwnProperty.call(source, key)) return source[key]
    if (!key.includes('.')) return ''
    let value: unknown = source
    key.split('.').forEach((part) => {
      if (typeof value !== 'object' || value === null || !Object.prototype.hasOwnProperty.call(value, part)) value = ''
      else value = (value as Record<string, unknown>)[part]
    })
    return value
  }
  function templateText(value: unknown): string {
    if (value === undefined || value === null) return ''
    if (typeof value === 'boolean') return value ? '1' : '0'
    if (Array.isArray(value)) return value.map(templateText).filter(Boolean).join(',')
    if (typeof value === 'object') return JSON.stringify(value)
    return String(value)
  }
  function renderTemplate(template: string, source: Record<string, unknown>) {
    return template.replace(/\{([A-Za-z_][A-Za-z0-9_.]*)\}/g, (_match, key: string) => templateText(templateFieldValue(source, key)))
  }

  return { ruleSignatures, applying: () => applying, applyingDefaults: () => applyingDefaults, reset, apply, refreshTemplates, applyDefaults, rules, value, ruleKey, ruleSignature, renderTemplate }
}
