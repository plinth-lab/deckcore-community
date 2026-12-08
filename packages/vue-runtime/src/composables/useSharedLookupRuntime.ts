import { reactive, shallowReactive } from 'vue'
import type { FlowDeskField, FlowDeskOption, FlowDeskSharedLookupSource } from '../schema/types'
import type { CascadingOptionIndex, CascadingOptionLevel, CascadingOptionRow } from '../services/cascadingOptions'
import {
  buildCascadingOptionIndex,
  cascadingOptionsForField,
  mergeCascadingOptionRows,
  pruneInvalidCascadingValues
} from '../services/cascadingOptions'
import type { OptionDataRuntime } from '../runtime/options/OptionDataRuntime'

export interface SharedLookupContext {
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  subject: () => string
  form: () => unknown
  sessionRevision: () => unknown
  optionDataRuntime: OptionDataRuntime
  request: <T>(url: string, options: Record<string, unknown>) => Promise<T>
  normalizeOptions: (items: unknown) => FlowDeskOption[]
  isCurrentKey: (key: string) => boolean
  isCurrentForm: (form: unknown) => boolean
  isEmpty: (value: unknown) => boolean
  selectAllValue: string
}

/** Owns shared lookup snapshots, cascading indexes and select-all intent reconciliation. */
export function useSharedLookupRuntime(context: SharedLookupContext) {
  const rows = shallowReactive<Record<string, CascadingOptionRow[]>>({})
  const ready = reactive<Record<string, boolean>>({})
  const indexes = new Map<string, { rows: CascadingOptionRow[]; levels: string; index: CascadingOptionIndex }>()
  const selectAllIntents = new Map<string, Set<string>>()
  const emptyRows: CascadingOptionRow[] = []

  function source(field: FlowDeskField): FlowDeskSharedLookupSource | null {
    return field.options?.source?.mode === 'sharedLookup' ? field.options.source : null
  }

  function key(field: FlowDeskField) {
    return `${context.subject()}|sharedLookup|${source(field)?.key || field.optionsApi || field.key}`
  }

  function levels(input: FlowDeskSharedLookupSource | null): CascadingOptionLevel[] {
    const raw = input && typeof input === 'object' && Array.isArray((input as { levels?: unknown }).levels)
      ? (input as { levels: Array<{ fieldKey?: unknown; level?: unknown }> }).levels : []
    return raw.map((item) => ({ fieldKey: String(item.fieldKey || ''), level: Number(item.level || 0) }))
      .filter((item) => item.fieldKey !== '' && item.level > 0)
  }

  function index(lookupKey: string, lookupLevels: CascadingOptionLevel[]) {
    const snapshot = rows[lookupKey] || emptyRows
    const levelSignature = JSON.stringify(lookupLevels.map(({ fieldKey, level }) => [fieldKey, level]))
    const cached = indexes.get(lookupKey)
    if (cached && cached.rows === snapshot && cached.levels === levelSignature) return cached.index
    const next = buildCascadingOptionIndex(snapshot, lookupLevels)
    indexes.set(lookupKey, { rows: snapshot, levels: levelSignature, index: next })
    return next
  }

  function groups() {
    const grouped = new Map<string, { key: string; levels: CascadingOptionLevel[] }>()
    context.fields().forEach((field) => {
      const lookupSource = source(field)
      if (!lookupSource) return
      const lookupKey = key(field)
      if (!grouped.has(lookupKey)) grouped.set(lookupKey, { key: lookupKey, levels: levels(lookupSource) })
    })
    return Array.from(grouped.values())
  }

  function selectedValues(value: unknown) {
    if (Array.isArray(value)) return value.map(String).filter(Boolean)
    return value === undefined || value === null || value === '' ? [] : [String(value)]
  }

  function syncSelectAll(lookupKey: string, lookupLevels: CascadingOptionLevel[]) {
    const fields = selectAllIntents.get(lookupKey)
    if (!fields?.size) return
    const ordered = lookupLevels.slice().sort((left, right) => left.level - right.level)
    const lookupIndex = index(lookupKey, ordered)
    const working = { ...context.values }
    ordered.forEach((level) => {
      if (!fields.has(level.fieldKey)) return
      const next = cascadingOptionsForField(lookupIndex, level.fieldKey, working, ordered).map((item) => item.value)
      working[level.fieldKey] = next
      context.values[level.fieldKey] = next
    })
  }

  function reconcileSelectAll(lookupKey: string, lookupLevels: CascadingOptionLevel[]) {
    const fields = selectAllIntents.get(lookupKey)
    if (!fields?.size) return
    const lookupIndex = index(lookupKey, lookupLevels)
    Array.from(fields).forEach((fieldKey) => {
      const available = cascadingOptionsForField(lookupIndex, fieldKey, context.values, lookupLevels).map((item) => String(item.value))
      const selected = new Set(selectedValues(context.values[fieldKey]))
      if (!available.length || !available.every((value) => selected.has(value))) fields.delete(fieldKey)
    })
    if (!fields.size) selectAllIntents.delete(lookupKey)
  }

  function updateIntent(field: FlowDeskField, value: unknown) {
    const lookupSource = source(field)
    if (!lookupSource) return
    const lookupKey = key(field)
    const selectedAll = Array.isArray(value) && value.some((item) => String(item) === context.selectAllValue)
    if (!selectedAll) {
      clearIntent(field)
      return
    }
    const fields = selectAllIntents.get(lookupKey) || new Set<string>()
    fields.add(field.key)
    selectAllIntents.set(lookupKey, fields)
  }

  function clearIntent(field: FlowDeskField) {
    if (!source(field)) return
    const fields = selectAllIntents.get(key(field))
    fields?.delete(field.key)
    if (fields?.size === 0) selectAllIntents.delete(key(field))
  }

  function prune(lookupKey: string, lookupLevels: CascadingOptionLevel[]) {
    const ordered = lookupLevels.slice().sort((left, right) => left.level - right.level)
    const changed = ordered.find((level, index) => index < ordered.length - 1 && hasValue(context.values[level.fieldKey]))
    if (!changed) return
    Object.assign(context.values, pruneInvalidCascadingValues(index(lookupKey, ordered), context.values, ordered, changed.fieldKey))
  }

  function hasValue(value: unknown) {
    return Array.isArray(value) ? value.some((item) => !context.isEmpty(item)) : !context.isEmpty(value)
  }

  function normalizeRows(items: unknown): CascadingOptionRow[] {
    if (!Array.isArray(items)) return []
    return items.map((item) => {
      const record = item && typeof item === 'object' ? item as Record<string, unknown> : {}
      const result: CascadingOptionRow = {}
      Object.entries(record).forEach(([fieldKey, option]) => {
        const normalized = context.normalizeOptions([option])[0]
        if (normalized) result[fieldKey] = normalized
      })
      return result
    })
  }

  async function load(field: FlowDeskField, lookupKey = key(field)) {
    const lookupSource = source(field)
    const formAtRequest = context.form()
    const subjectAtRequest = context.subject()
    const revisionAtRequest = context.sessionRevision()
    const result = await context.optionDataRuntime.load<CascadingOptionRow>({
      subject: subjectAtRequest,
      source: {
        key: `sharedLookup:${lookupSource?.key || field.optionsApi || field.key}`,
        fetchChunk: async ({ signal }) => {
          const payload = await context.request<{ items?: unknown; hasMore?: boolean }>(field.optionsApi as string, {
            params: { __fd_single_json: 1 }, signal
          })
          if (!payload || !Array.isArray(payload.items) || payload.hasMore === true) throw new Error('选项接口未返回完整结果（incomplete option response）')
          return { items: normalizeRows(payload.items), hasMore: false, nextCursor: null }
        }
      }
    })
    if (!context.isCurrentForm(formAtRequest) || context.subject() !== subjectAtRequest || context.sessionRevision() !== revisionAtRequest || !context.isCurrentKey(lookupKey)) return []
    rows[lookupKey] = mergeCascadingOptionRows([], result.items)
    ready[lookupKey] = true
    const lookupLevels = levels(lookupSource)
    syncSelectAll(lookupKey, lookupLevels)
    prune(lookupKey, lookupLevels)
    return []
  }

  function reset() {
    Object.keys(rows).forEach((key) => delete rows[key])
    Object.keys(ready).forEach((key) => delete ready[key])
    indexes.clear()
    selectAllIntents.clear()
  }

  function invalidate(lookupKey: string) {
    delete rows[lookupKey]
    delete ready[lookupKey]
    indexes.delete(lookupKey)
  }

  return { rows, ready, indexes, selectAllIntents, source, key, levels, index, groups, load, updateIntent, clearIntent, syncSelectAll, reconcileSelectAll, prune, invalidate, reset }
}
