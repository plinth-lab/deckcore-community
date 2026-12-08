import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../../schema/types'
import { matchesRule } from '../../services/formRules'
import {
  delimitedTextToRows,
  rowsToCsvText,
  rowsToStorageRecord,
  storageRecordToRows,
  type RowRecord
} from '../../services/structuredRows'
import { FieldAdapterRegistry } from './FieldAdapterRegistry'
import type {
  FieldAdapter,
  FieldAdapterContext,
  FieldDetailValue,
  FieldValidationIssue,
  FieldValidationResult
} from './types'

const scalarFieldTypes = [
  'text',
  'password',
  'textarea',
  'richText',
  'number',
  'switch',
  'upload',
  'imageUpload',
  'staticText',
  'hidden',
  'fieldOrder',
  'custom'
] as const

const selectFieldTypes = ['select', 'multiSelect', 'radio', 'checkbox'] as const
const dateFieldTypes = ['date', 'monthDay', 'dateRange', 'monthRange', 'dateTime', 'dateTimeRange'] as const

function isBlank(value: unknown) {
  return value === undefined
    || value === null
    || value === ''
    || (Array.isArray(value) && value.length === 0)
}

function cloneValue<T>(value: T): T {
  if (value === undefined || value === null || typeof value !== 'object') {
    return value
  }
  if (value instanceof Date) {
    return new Date(value.getTime()) as T
  }
  if (Array.isArray(value)) {
    return value.map((item) => cloneValue(item)) as T
  }
  const prototype = Object.getPrototypeOf(value)
  if (prototype !== Object.prototype && prototype !== null) {
    return value
  }
  return Object.entries(value).reduce<Record<string, unknown>>((copy, [key, item]) => {
    copy[key] = cloneValue(item)
    return copy
  }, {}) as T
}

function initialValue(value: unknown, field: FlowDeskField) {
  return cloneValue(value === undefined ? field.defaultValue : value)
}

function validateBase(value: unknown, context: FieldAdapterContext): FieldValidationResult {
  const issues: FieldValidationIssue[] = []
  const validation = context.field.validation
  if (validation?.required && isBlank(value)) {
    issues.push({
      code: 'REQUIRED',
      message: validation.requiredMessage || `${context.field.label || context.field.key}必填`
    })
  }
  if (
    validation?.maxLength !== undefined
      && !isBlank(value)
      && String(value).length > validation.maxLength
  ) {
    issues.push({
      code: 'MAX_LENGTH',
      message: `${context.field.label || context.field.key}最多${validation.maxLength}个字符`
    })
  }
  return { valid: issues.length === 0, issues }
}

function scalarDetail(value: unknown, field: FlowDeskField): FieldDetailValue {
  if (isBlank(value)) {
    return { value: '-' }
  }
  if (field.type === 'switch' || typeof value === 'boolean') {
    const enabled = value === true || ['1', 'true', 'on', 'yes'].includes(String(value).toLowerCase())
    return { value: enabled ? '是' : '否' }
  }
  if (Array.isArray(value)) {
    return { value: value.join('，') }
  }
  if (typeof value === 'object') {
    const record = value as Record<string, unknown>
    if ('text' in record || 'label' in record) {
      return { value: String(record.text ?? record.label ?? '-') }
    }
  }
  return { value }
}

export const scalarFieldAdapter: FieldAdapter = {
  normalizeInitial(value, context) {
    const normalized = initialValue(value, context.field)
    if (context.field.type !== 'switch') {
      return normalized
    }
    if (isBlank(normalized)) {
      return 0
    }
    return normalized === true || ['1', 'true', 'on', 'yes'].includes(String(normalized).toLowerCase()) ? 1 : 0
  },
  serialize(value, context) {
    return normalizeScalarSubmission(value, context.field)
  },
  validate(value, context) {
    return validateBase(value, context)
  },
  detail(value, context) {
    return scalarDetail(value, context.field)
  }
}

function optionItems(field: FlowDeskField) {
  return Array.isArray(field.options) ? field.options : (field.options?.items || [])
}

function flattenOptions(options: FlowDeskOption[]): FlowDeskOption[] {
  return options.flatMap((option) => [option, ...flattenOptions(option.children || [])])
}

function matchingOptionValue(value: unknown, options: FlowDeskOption[]) {
  const primitive = unwrapOptionValue(value)
  const matched = flattenOptions(options).find((option) => String(option.value) === String(primitive))
  if (matched) {
    return matched.value
  }
  return typeof primitive === 'number' ? primitive : String(primitive ?? '')
}

/** Select controls may receive an option record during edit hydration; submit its value, not its display object. */
function unwrapOptionValue(value: unknown): unknown {
  if (Array.isArray(value)) {
    return value.map((item) => unwrapOptionValue(item))
  }
  if (value && typeof value === 'object') {
    const record = value as Record<string, unknown>
    if (Object.prototype.hasOwnProperty.call(record, 'value')) {
      return unwrapOptionValue(record.value)
    }
    if (Object.prototype.hasOwnProperty.call(record, 'key')) {
      return unwrapOptionValue(record.key)
    }
  }
  return value
}

/** Scalar controls must not submit renderer-only option records or empty arrays; hidden fields preserve array/structured payloads (e.g. scope_values__mother_id). */
function normalizeScalarSubmission(value: unknown, field: FlowDeskField): unknown {
  if (field.type === 'upload' || field.type === 'imageUpload' || field.type === 'hidden') {
    return cloneValue(value)
  }
  const normalized = unwrapOptionValue(value)
  if (Array.isArray(normalized)) {
    if (normalized.length === 0) return ''
    return normalized.length === 1 && normalized[0] !== undefined ? normalized[0] : ''
  }
  return normalized === null || normalized === undefined ? '' : cloneValue(normalized)
}

function splitSelectValue(value: unknown): unknown[] {
  if (Array.isArray(value)) {
    return value
  }
  if (isBlank(value)) {
    return []
  }
  return String(value)
    .replace(/\r?\n/g, ',')
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
}

function isMultiSelect(field: FlowDeskField) {
  return field.multiple === true || field.type === 'multiSelect' || field.type === 'checkbox'
}

function normalizeSelect(value: unknown, field: FlowDeskField) {
  const options = optionItems(field)
  if (isMultiSelect(field)) {
    return splitSelectValue(value).map((item) => matchingOptionValue(item, options))
  }
  if (isBlank(value)) {
    return isMultiSelect(field) ? [] : ''
  }
  return matchingOptionValue(value, options)
}

export const selectFieldAdapter: FieldAdapter = {
  normalizeInitial(value, context) {
    return normalizeSelect(initialValue(value, context.field), context.field)
  },
  serialize(value, context) {
    return normalizeSelect(value, context.field)
  },
  validate(value, context) {
    return validateBase(value, context)
  },
  detail(value, context) {
    const options = flattenOptions(optionItems(context.field))
    const labels = (isMultiSelect(context.field) ? splitSelectValue(value) : [value])
      .filter((item) => !isBlank(item))
      .map((item) => options.find((option) => String(option.value) === String(item))?.label || String(item))
    return { value: labels.length ? labels.join('，') : '-' }
  }
}

function selectionTableValues(value: unknown, field: FlowDeskField) {
  const valueField = field.selectionTable?.valueField || 'value'
  return splitSelectValue(value).map((item) => {
    if (item && typeof item === 'object') {
      const row = item as Record<string, unknown>
      return row[valueField] ?? row.value ?? row.order_sn ?? ''
    }
    return item
  }).filter((item) => !isBlank(item))
}

/** Selection tables submit only primitive row values so business services stay renderer-independent. */
export const selectionTableFieldAdapter: FieldAdapter = {
  normalizeInitial(value, context) {
    return selectionTableValues(initialValue(value, context.field), context.field)
  },
  serialize(value, context) {
    return selectionTableValues(value, context.field)
  },
  validate(value, context) {
    return validateBase(selectionTableValues(value, context.field), context)
  },
  detail(value, context) {
    const values = selectionTableValues(value, context.field)
    return { value: values.length ? values.join('，') : '-' }
  }
}

function pad(value: number) {
  return String(value).padStart(2, '0')
}

function dateText(value: unknown, withTime: boolean) {
  if (!(value instanceof Date)) {
    return isBlank(value) ? '' : String(value)
  }
  if (Number.isNaN(value.getTime())) {
    return ''
  }
  const date = `${value.getUTCFullYear()}-${pad(value.getUTCMonth() + 1)}-${pad(value.getUTCDate())}`
  if (!withTime) {
    return date
  }
  return `${date} ${pad(value.getUTCHours())}:${pad(value.getUTCMinutes())}:${pad(value.getUTCSeconds())}`
}

function monthDayText(value: unknown) {
  const normalized = dateText(value, false)
  if (/^\d{4}-\d{2}-\d{2}$/.test(normalized)) {
    return normalized.slice(5, 10)
  }
  return normalized
}

function isDateRange(field: FlowDeskField) {
  return field.type === 'dateRange' || field.type === 'monthRange' || field.type === 'dateTimeRange'
}

function normalizeDate(value: unknown, field: FlowDeskField) {
  const withTime = field.type === 'dateTime' || field.type === 'dateTimeRange'
  const withMonth = field.type === 'monthRange'
  const withMonthDay = field.type === 'monthDay'
  if (!isDateRange(field)) {
    return withMonthDay ? monthDayText(value) : dateText(value, withTime)
  }
  if (!Array.isArray(value)) {
    return []
  }
  return value.map((item) => {
    const normalized = dateText(item, withTime)
    return withMonth ? normalized.slice(0, 7) : normalized
  })
}

export const dateFieldAdapter: FieldAdapter = {
  normalizeInitial(value, context) {
    const initial = initialValue(value, context.field)
    return initial === undefined ? undefined : normalizeDate(initial, context.field)
  },
  serialize(value, context) {
    return normalizeDate(value, context.field)
  },
  validate(value, context) {
    return validateBase(value, context)
  },
  detail(value, context) {
    const normalized = normalizeDate(value, context.field)
    return {
      value: Array.isArray(normalized)
        ? normalized.filter(Boolean).join(' 至 ') || '-'
        : normalized || '-'
    }
  }
}

function structuredFields(field: FlowDeskField): FlowDeskStructuredRowField[] {
  return field.structuredRows?.fields || []
}

function isStorageRecord(value: unknown): value is Record<string, RowRecord> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function structuredRows(value: unknown, field: FlowDeskField) {
  const fields = structuredFields(field)
  if (typeof value === 'string') {
    return delimitedTextToRows(value, fields)
  }
  if (Array.isArray(value)) {
    return value.map((row) => cloneValue(row as RowRecord))
  }
  if (isStorageRecord(value)) {
    return storageRecordToRows(value, fields)
  }
  return []
}

function serializeStructuredRows(value: unknown, field: FlowDeskField) {
  const fields = structuredFields(field)
  const rows = structuredRows(value, field)
  if (field.structuredRows?.storage === 'tabText') {
    return rowsToCsvText(rows, fields)
  }
  if (field.structuredRows?.storage === 'rows') {
    return rows
  }
  return rowsToStorageRecord(rows, fields, field.structuredRows?.defaults || {})
}

export const structuredRowsFieldAdapter: FieldAdapter = {
  normalizeInitial(value, context) {
    return structuredRows(initialValue(value, context.field), context.field)
  },
  serialize(value, context) {
    return serializeStructuredRows(value, context.field)
  },
  validate(value, context) {
    const base = validateBase(value, context)
    const issues = [...base.issues]
    structuredRows(value, context.field).forEach((row, rowIndex) => {
      const rowValues = { ...context.values, ...row }
      structuredFields(context.field).forEach((field) => {
        if (field.required && matchesRule(field.visibleWhen, rowValues) && isBlank(row[field.key])) {
          issues.push({
            code: 'REQUIRED',
            message: `${field.label || field.key}必填`,
            path: `[${rowIndex}].${field.key}`
          })
        }
      })
    })
    return { valid: issues.length === 0, issues }
  },
  detail(value, context) {
    return {
      value: structuredRows(value, context.field),
      columns: structuredFields(context.field).map((field) => ({
        key: field.key,
        label: field.label || field.key
      }))
    }
  }
}

/** Build a fresh registry so hosts may add adapters without mutating global shared state. */
export function createBuiltinFieldAdapterRegistry() {
  return new FieldAdapterRegistry()
    .registerMany(scalarFieldTypes, scalarFieldAdapter)
    .registerMany(selectFieldTypes, selectFieldAdapter)
    .registerMany(dateFieldTypes, dateFieldAdapter)
    .register('structuredRows', structuredRowsFieldAdapter)
    .register('selectionTable', selectionTableFieldAdapter)
}

export const builtinFieldAdapterRegistry = createBuiltinFieldAdapterRegistry()
