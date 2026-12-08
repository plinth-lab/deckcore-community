import type { FlowDeskField, FlowDeskForm, FlowDeskImportedRule, FlowDeskOption, FlowDeskRuleCondition, FlowDeskRuleGroup } from '../schema/types'

function valuesEqual(left: unknown, right: unknown) {
  if (isEmptyRuleValue(left) && isEmptyRuleValue(right)) {
    return true
  }
  if ((left === true && (right === 1 || right === '1')) || (right === true && (left === 1 || left === '1'))) {
    return true
  }
  if ((left === false && (right === 0 || right === '0')) || (right === false && (left === 0 || left === '0'))) {
    return true
  }
  return String(left) === String(right)
}

function isEmptyRuleValue(value: unknown) {
  return value === undefined
    || value === null
    || (typeof value === 'string' && value.trim() === '')
    || (Array.isArray(value) && value.length === 0)
}

function valueByPath(values: Record<string, unknown>, path: string) {
  if (path in values) {
    return values[path]
  }
  if (!path.includes('.')) {
    return values[path]
  }
  return path.split('.').reduce<unknown>((current, part) => {
    if (current && typeof current === 'object' && part in current) {
      return (current as Record<string, unknown>)[part]
    }
    return undefined
  }, values)
}

function conditionValues(condition: FlowDeskRuleCondition) {
  if (Array.isArray(condition.values)) {
    return condition.values
  }
  if (Array.isArray(condition.value)) {
    return condition.value
  }
  if (typeof condition.value === 'string') {
    if (isEmptyRuleValue(condition.value)) {
      return [condition.value]
    }
    return splitRuleValues(condition.value)
  }
  return condition.value === undefined ? [] : [condition.value]
}

function matchesCondition(condition: FlowDeskRuleCondition, values: Record<string, unknown>) {
  if (typeof condition.field !== 'string' || condition.field.trim() === '') {
    return true
  }
  const current = valueByPath(values, condition.field)
  const currentValues = Array.isArray(current) && current.length > 0 ? current : [current]
  const targets = conditionValues(condition)
  const operator = normalizeOperator(condition.operator || '=')
  if (operator === '!=' || operator === '<>') {
    return !currentValues.some((item) => targets.some((target) => valuesEqual(item, target)))
  }
  if (operator === 'in') {
    return currentValues.some((item) => targets.some((target) => valuesEqual(item, target)))
  }
  if (operator === 'notIn' || operator === 'not in') {
    return !currentValues.some((item) => targets.some((target) => valuesEqual(item, target)))
  }
  return currentValues.some((item) => targets.some((target) => valuesEqual(item, target)))
}

function requiredRuleType(rule: unknown) {
  if (!rule || typeof rule !== 'object') {
    return 'create'
  }
  const typedRule = rule as { required_type?: unknown, scene?: unknown, when?: FlowDeskRuleGroup }
  const requiredType = String(typedRule.required_type || '').trim()
  if (['create', 'edit', 'field', 'custom'].includes(requiredType)) {
    return requiredType
  }
  const scene = String(typedRule.scene || '').trim()
  if (scene === 'sdk') {
    return 'custom'
  }
  if (scene === 'online') {
    return 'field'
  }
  if (typedRule.when?.conditions?.length) {
    return 'field'
  }
  return 'create'
}

function isCurrentFormRequiredRule(rule: unknown, operation: 'create' | 'edit' | 'detail') {
  if (operation === 'detail') {
    return false
  }
  const requiredType = requiredRuleType(rule)
  if (requiredType === 'custom') {
    return false
  }
  if (requiredType === 'field') {
    return true
  }
  return requiredType === operation
}

/** Evaluate a declarative AND/OR rule without executing schema-provided code. */
export function matchesRule(rule: FlowDeskRuleGroup | undefined, values: Record<string, unknown>) {
  if (!rule || !Array.isArray(rule.conditions) || rule.conditions.length === 0) {
    return true
  }
  const results = rule.conditions.map((condition) => matchesCondition(condition, values))
  return (rule.logic || 'and') === 'or'
    ? results.some(Boolean)
    : results.every(Boolean)
}

/** Resolve field visibility from the current form snapshot. */
export function isFieldVisible(field: FlowDeskField, values: Record<string, unknown>) {
  if (!matchesRule(field.visibleWhen, values)) {
    return false
  }
  const importedRules = field.flowdeskFieldConfig?.field_visibility_rules || []
  if (!importedRules.length) {
    return true
  }
  let visible = false
  for (const rule of importedRules) {
    if (matchesImportedRule(rule, values)) {
      visible = importedRuleVisible(rule)
    }
  }
  return visible
}

/** Resolve required state/message, ignoring fields hidden for the current operation. */
export function fieldRequiredState(field: FlowDeskField, values: Record<string, unknown>, operation: 'create' | 'edit' | 'detail' = 'create') {
  if (!isFieldVisible(field, values)) {
    return {
      required: false,
      message: '',
      mode: 'none' as const,
      messages: []
    }
  }

  const conditionalRules = field.validation?.requiredRules?.length
    ? field.validation.requiredRules
    : (field.validation?.requiredWhen ? [field.validation.requiredWhen] : [])
  if (conditionalRules.length > 0) {
    const messages = conditionalRules
      .filter((rule) => isCurrentFormRequiredRule(rule, operation))
      .filter((rule) => matchesRule(rule.when, values))
      .map((rule) => rule.message || '必填')
    if (messages.length === 0 && field.validation?.required === true) {
      const message = field.validation.requiredMessage || '必填'
      return {
        required: true,
        message,
        mode: 'always' as const,
        messages: [message]
      }
    }
    return {
      required: messages.length > 0,
      message: messages.join('；'),
      mode: messages.length > 0 ? 'conditional' as const : 'none' as const,
      messages
    }
  }

  if (field.validation?.required === true) {
    const message = field.validation.requiredMessage || '必填'
    return {
      required: true,
      message,
      mode: 'always' as const,
      messages: [message]
    }
  }

  return {
    required: false,
    message: '',
    mode: 'none' as const,
    messages: []
  }
}

/** Return every possible required message so Element validation can be predeclared. */
export function fieldRequiredRuleMessages(field: FlowDeskField) {
  const conditionalRules = field.validation?.requiredRules?.length
    ? field.validation.requiredRules
    : (field.validation?.requiredWhen ? [field.validation.requiredWhen] : [])
  const messages = conditionalRules
    .map((rule) => requiredRuleDisplay(rule))
    .filter(Boolean)
  return Array.from(new Set(messages))
}

/** Flatten sections while preserving their visible declaration order. */
export function flattenFormFields(form: FlowDeskForm) {
  return form.sections.flatMap((section) => section.fields)
}

/** Return fields allowed in detail mode after visibility and detailVisible rules. */
export function visibleDetailFields(form: FlowDeskForm, values: Record<string, unknown>) {
  return flattenFormFields(form).filter((field) => field.detailVisible !== false && isFieldVisible(field, values))
}

/** Apply declarative option filters against the current form values. */
export function fieldOptionsForValues(field: FlowDeskField, values: Record<string, unknown>) {
  // 兼容后端直接传数组 options: [...] 或标准对象 options: { items: [...] }
  const options = Array.isArray(field.options)
    ? field.options
    : (field.options?.items || [])
  const rules = field.flowdeskFieldConfig?.option_filter_rules || []
  if (!options.length || !rules.length) {
    return options
  }

  const allowedValues = new Set<string>()
  const allowedGroups = new Set<string>()
  const labels = new Map<string, string>()
  let useConfiguredOrder = false
  rules.forEach((rule) => {
    if (!matchesImportedRule(rule, values)) {
      return
    }
    splitRuleValues(rule.option_values).forEach((value) => allowedValues.add(String(value)))
    splitRuleValues(rule.option_groups).forEach((value) => allowedGroups.add(String(value)))
    if (['1', 'true', 'yes', 'on'].includes(String(rule.option_order).toLowerCase())) {
      useConfiguredOrder = true
    }
    String(rule.option_labels || '').split(/\r?\n/).forEach((line) => {
      const separator = line.indexOf('=')
      if (separator < 1) return
      const value = line.slice(0, separator).trim()
      const label = line.slice(separator + 1).trim()
      if (value && label) labels.set(value, label)
    })
  })

  if (!allowedValues.size && !allowedGroups.size) {
    return options
  }

  const filtered = filterOptions(options, allowedValues, allowedGroups)
  const order = new Map(Array.from(allowedValues, (value, index) => [value, index]))
  const applyPresentation = (items: FlowDeskOption[]): FlowDeskOption[] => {
    const presented = items.map((option) => {
      if (option.children?.length) {
        return { ...option, children: applyPresentation(option.children) }
      }
      const label = labels.get(String(option.value))
      return label === undefined ? option : { ...option, label }
    })
    if (!useConfiguredOrder || presented.some((option) => option.children?.length)) return presented
    return presented.sort((a, b) => (order.get(String(a.value)) ?? Number.MAX_SAFE_INTEGER) - (order.get(String(b.value)) ?? Number.MAX_SAFE_INTEGER))
  }
  return applyPresentation(filtered)
}

function matchesImportedRule(rule: FlowDeskImportedRule, values: Record<string, unknown>) {
  const conditions = Array.isArray(rule.conditions) && rule.conditions.length > 0
    ? rule.conditions
    : importedRuleSingleCondition(rule)
  return matchesRule({
    logic: rule.logic || 'and',
    conditions
  }, values)
}

function importedRuleSingleCondition(rule: FlowDeskImportedRule): FlowDeskRuleCondition[] {
  const field = String(rule.driver || rule.field || '')
  if (!field) {
    return []
  }
  return [{
    field,
    operator: normalizeOperator(rule.operator || '='),
    value: rule.values !== undefined ? rule.values : rule.value
  }]
}

function requiredRuleDisplay(rule: { when: FlowDeskRuleGroup, message?: string }) {
  return rule.message || '必填'
}

function importedRuleVisible(rule: FlowDeskImportedRule) {
  return ['1', 'true', 'on', 'yes'].includes(String(rule.visible ?? '1'))
}

function normalizeOperator(operator: string) {
  const normalized = String(operator || '=').trim().toLowerCase()
  if (normalized === 'notin' || normalized === 'not in') {
    return 'not in'
  }
  return normalized
}

function splitRuleValues(value: unknown): Array<string | number | boolean> {
  if (Array.isArray(value)) {
    return value
  }
  if (value === undefined || value === null || value === '') {
    return []
  }
  if (typeof value !== 'string') {
    return [value as string | number | boolean]
  }
  return value
    .split(/[\r\n,^|]+/)
    .map((item) => item.trim())
    .filter(Boolean)
}

function filterOptions(options: FlowDeskOption[], allowedValues: Set<string>, allowedGroups: Set<string>): FlowDeskOption[] {
  return options.flatMap((option) => {
    if (option.children?.length) {
      const groupValue = String(option.value)
      if (allowedGroups.size > 0 && !allowedGroups.has(groupValue)) {
        return []
      }
      const children = filterOptions(option.children, allowedValues, new Set())
      return children.length > 0 ? [{ ...option, children }] : []
    }
    const optionValue = String(option.value)
    return !allowedValues.size || allowedValues.has(optionValue) ? [option] : []
  })
}
