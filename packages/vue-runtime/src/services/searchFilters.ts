import type { FlowDeskFilter, FlowDeskOption } from '../schema/types'
import { buildSelectDisplayState, excludedSelectValues, hasExclusionValues, hasSelectAllValue } from './selectDisplay'

/** Structured filter condition submitted alongside the unchanged legacy field value. */
export interface FlowDeskSearchCondition {
  key: string
  operator: '=' | '!=' | 'in' | 'notIn' | 'like' | 'notLike' | 'likeOr' | 'notLikeOr' | 'between'
  value?: unknown
  values?: string[]
  rawValue: unknown
  negated: boolean
  likeMode?: string
}

function isEmptyValue(value: unknown) {
  return value === undefined
    || value === null
    || value === ''
    || (Array.isArray(value) && value.length === 0)
}

function splitMultiValue(value: string, separators: string[]) {
  if (!value) {
    return []
  }
  const escaped = separators
    .filter(Boolean)
    .map((separator) => separator.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
  const regexp = new RegExp(escaped.length ? escaped.join('|') : '[,|\\n\\t]', 'g')
  return value
    .split(regexp)
    .map((item) => item.trim())
    .filter(Boolean)
}

function normalizeValues(value: unknown, field: FlowDeskFilter) {
  if (Array.isArray(value)) {
    return value.map((item) => String(item).trim()).filter(Boolean)
  }
  const rawValue = String(value ?? '').trim()
  const separators = field.multi?.separators || [',', '|', '\n', '\t']
  if (field.multi?.enabled) {
    return splitMultiValue(rawValue, separators)
  }
  return rawValue ? [rawValue] : []
}

function stripNegation(values: string[], field: FlowDeskFilter) {
  const prefix = field.multi?.negationPrefix || '!'
  if (!values.length || !values[0].startsWith(prefix)) {
    return {
      negated: false,
      values
    }
  }
  return {
    negated: true,
    values: [
      values[0].slice(prefix.length).trim(),
      ...values.slice(1)
    ].filter(Boolean)
  }
}

function matchOperator(field: FlowDeskFilter) {
  if (field.operator === '=' || field.operator === 'eq') {
    return 'exact'
  }
  if (field.operator === 'like') {
    return 'like'
  }
  return field.match?.operator || 'exact'
}

function likeMode(field: FlowDeskFilter) {
  return field.match?.likeMode || 'contains'
}

function toLikePattern(value: string, mode: string) {
  if (mode === 'prefix') {
    return `${value}%`
  }
  if (mode === 'suffix') {
    return `%${value}`
  }
  if (mode === 'manual') {
    return value
  }
  return `%${value}%`
}

function buildCondition(field: FlowDeskFilter, rawValue: unknown): FlowDeskSearchCondition | null {
  if (isEmptyValue(rawValue)) {
    return null
  }

  // Compact 'all minus excluded' model: pure all carries no restriction, while
  // all-minus-k compiles to a NOT IN over the small exclusion set.
  if (isMultiValueSelect(field) && hasSelectAllValue(rawValue)) {
    const exclusions = excludedSelectValues(rawValue)
    if (exclusions.length === 0) {
      return null
    }
    return {
      key: field.key,
      operator: 'notIn',
      values: exclusions.map(String),
      rawValue,
      negated: true
    }
  }

  if (isRangeField(field)) {
    return buildRangeCondition(field, rawValue)
  }

  const normalized = stripNegation(normalizeValues(rawValue, field), field)
  if (!normalized.values.length) {
    return null
  }

  const operator = matchOperator(field)
  // Checkbox groups carry explicit business choices, including when every box is checked.
  const multi = field.type === 'checkboxGroup' || isMultiValueSelect(field) || (field.multi?.enabled === true && normalized.values.length > 1)
  if (operator === 'like') {
    const mode = likeMode(field)
    const values = normalized.values.map((value) => toLikePattern(value, mode))
    return {
      key: field.key,
      operator: multi ? (normalized.negated ? 'notLikeOr' : 'likeOr') : (normalized.negated ? 'notLike' : 'like'),
      value: multi ? undefined : values[0],
      values: multi ? values : undefined,
      rawValue,
      negated: normalized.negated,
      likeMode: mode
    }
  }

  return {
    key: field.key,
    operator: multi ? (normalized.negated ? 'notIn' : 'in') : (normalized.negated ? '!=' : '='),
    value: multi ? undefined : normalized.values[0],
    values: multi ? normalized.values : undefined,
    rawValue,
    negated: normalized.negated
  }
}

function isMultiValueSelect(field: FlowDeskFilter) {
  return field.multiple === true || field.type === 'multiSelect' || field.type === 'treeSelect'
}

function configuredOptions(field: FlowDeskFilter): FlowDeskOption[] {
  if (Array.isArray(field.options)) {
    return field.options
  }
  return Array.isArray(field.options?.items) ? field.options.items : []
}

/** Build request values while preserving raw parameters and adding __fd_filters semantics. */
export function buildSearchRequestValues(
  filters: FlowDeskFilter[],
  values: Record<string, unknown>,
  runtimeFullySelectedKeys: string[] = []
) {
  const runtimeKeys = new Set(runtimeFullySelectedKeys)
  const fullySelectedKeys = new Set(
    filters
      .filter((field) => {
        if (!isMultiValueSelect(field)) {
          return false
        }
        if (field.submitAllSelectedValues === true) {
          return false
        }
        if (runtimeKeys.has(field.key)) {
          return true
        }
        const value = values[field.key]
        // All-minus-exclusion is not a full selection: it must be submitted so the
        // backend receives the NOT IN exclusion list rather than dropping the field.
        if (hasExclusionValues(value)) {
          return false
        }
        const options = configuredOptions(field)
        return options.length > 0 && buildSelectDisplayState(value, options).allSelected
      })
      .map((field) => field.key)
  )

  return Object.entries(values).reduce<Record<string, unknown>>((requestValues, [key, value]) => {
    if (!fullySelectedKeys.has(key)) {
      requestValues[key] = value
    }
    return requestValues
  }, {})
}

function isRangeField(field: FlowDeskFilter) {
  return field.type === 'numberRange'
    || field.type === 'dateRange'
    || field.type === 'monthRange'
    || field.type === 'dateTimeRange'
    || field.type === 'sliderRange'
}

function buildRangeCondition(field: FlowDeskFilter, rawValue: unknown): FlowDeskSearchCondition | null {
  if (!Array.isArray(rawValue)) {
    return null
  }
  const values = rawValue.map((item) => String(item ?? '').trim())
  if (values.every((item) => item === '')) {
    return null
  }
  if (field.type === 'sliderRange') {
    const minValue = String(field.min ?? 0)
    const maxValue = String(field.max ?? 100)
    if (values[0] === minValue && values[1] === maxValue) {
      return null
    }
  }
  return {
    key: field.key,
    operator: 'between',
    values,
    rawValue,
    negated: false
  }
}

/** Normalize current search controls into server-safe structured conditions. */
export function normalizeSearchFilters(filters: FlowDeskFilter[], values: Record<string, unknown>) {
  return filters
    .map((field) => buildCondition(field, values[field.key]))
    .filter((condition): condition is FlowDeskSearchCondition => Boolean(condition))
}
