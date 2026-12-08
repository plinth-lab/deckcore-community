import type { FlowDeskAction, FlowDeskFilter, FlowDeskOption } from '../schema/types'
import type { CascadingOptionLevel, CascadingOptionRow } from './cascadingOptions'
import { formatSharedLookupLabel } from './sharedLookupWire'

export function isText(field: FlowDeskFilter): boolean {
  return field.type === 'text' || field.type === 'input'
}

export function isCheckboxGroup(field: FlowDeskFilter): boolean {
  return field.type === 'checkboxGroup'
}

export function isMultiValueField(field: FlowDeskFilter): boolean {
  return field.multiple === true || field.type === 'multiSelect' || field.type === 'treeSelect' || isCheckboxGroup(field)
}

export function isSharedLookup(field: FlowDeskFilter): boolean {
  return field.optionSource?.mode === 'sharedLookup'
}

export function sharedLookupLevels(field: FlowDeskFilter): CascadingOptionLevel[] {
  const levels = field.optionSource?.levels
  if (!Array.isArray(levels)) {
    return []
  }
  return levels.map((level) => ({
    fieldKey: String(level.fieldKey || ''),
    level: Number(level.level || 0)
  })).filter((level) => level.fieldKey !== '' && level.level > 0)
}

export function isOptionAbortError(error: unknown): boolean {
  return (error instanceof DOMException && error.name === 'AbortError')
    || (typeof error === 'object' && error !== null && (error as { code?: unknown }).code === 'OPTION_REQUEST_STALE')
}

export function normalizeOptionValue(value: unknown): string | number {
  return typeof value === 'number' ? value : String(value ?? '')
}

export function normalizeOptionItems(items: unknown): FlowDeskOption[] {
  if (!items) {
    return []
  }
  if (Array.isArray(items)) {
    return items.map((item) => {
      if (typeof item !== 'object' || item === null) {
        return {
          label: String(item ?? ''),
          value: normalizeOptionValue(item)
        }
      }
      const option = item as Record<string, unknown> & {
        children?: unknown
        options?: unknown
      }
      const children = Array.isArray(option.children)
        ? option.children
        : Array.isArray(option.options) ? option.options : []
      const normalized: FlowDeskOption = {
        label: String(option.label || option.key || option.value || ''),
        value: normalizeOptionValue(option.value !== undefined ? option.value : option.key),
        children: children.length > 0 ? normalizeOptionItems(children) : undefined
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
    const optionItems = record.items
    if (Array.isArray(optionItems)) {
      return normalizeOptionItems(optionItems)
    }
    return Object.entries(record).map(([value, label]) => ({
      label: String(label ?? value),
      value: normalizeOptionValue(value)
    }))
  }
  return []
}

export function normalizeCascadeOptionRows(
  items: unknown,
  columns: string[] = [],
  encoding = '',
  displayOptions: Record<string, string> = {}
): CascadingOptionRow[] {
  if (!Array.isArray(items)) {
    return []
  }
  return items.map((item) => {
    const row = encoding === 'option-pairs-flat' && Array.isArray(item)
      ? columns.reduce<Record<string, unknown>>((result, fieldKey, index) => {
          const value = item[index * 2]
          const label = item[index * 2 + 1]
          result[fieldKey] = { value, label: formatSharedLookupLabel(value, label, displayOptions[fieldKey]) }
          return result
        }, {})
      : Array.isArray(item)
      ? columns.reduce<Record<string, unknown>>((result, value, index) => {
          result[value] = item[index]
          return result
        }, {})
      : item && typeof item === 'object' ? item as Record<string, unknown> : {}
    const result: CascadingOptionRow = {}
    Object.entries(row).forEach(([fieldKey, option]) => {
      if (option && typeof option === 'object') {
        const normalized = normalizeOptionItems([option])[0]
        if (normalized) {
          result[fieldKey] = normalized
        }
      }
    })
    return result
  })
}

export function mergeOptionValues(current: unknown, available: Array<string | number>): Array<string | number> {
  const merged = Array.isArray(current)
    ? current.filter((value): value is string | number => typeof value === 'string' || typeof value === 'number')
    : []
  const seen = new Set(merged.map(String))
  available.forEach((value) => {
    if (!seen.has(String(value))) {
      seen.add(String(value))
      merged.push(value)
    }
  })
  return merged
}

export function selectedOptionValues(value: unknown): string[] {
  if (Array.isArray(value)) {
    return value.map(String).filter(Boolean)
  }
  return value === undefined || value === null || value === '' ? [] : [String(value)]
}

export function hasOptionValue(value: unknown): boolean {
  if (Array.isArray(value)) {
    return value.some((item) => item !== undefined && item !== null && item !== '')
  }
  return value !== undefined && value !== null && value !== ''
}

export function optionValueSignature(value: unknown): string {
  return JSON.stringify(Array.isArray(value) ? value.map(String) : value ?? '')
}

export function buttonType(action: FlowDeskAction): 'primary' | 'danger' | 'default' {
  if (action.style === 'primary') {
    return 'primary'
  }
  if (action.style === 'danger') {
    return 'danger'
  }
  return 'default'
}
