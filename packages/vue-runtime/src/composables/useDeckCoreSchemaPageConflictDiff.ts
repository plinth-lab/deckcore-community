/**
 * Owns optimistic record conflict diff computation and overwrite confirmation for schema forms.
 * Compares the latest server snapshot against submitted values, including structured-row diffs.
 */
import { reactive, type ComputedRef, type Ref } from 'vue'
import { buildStructuredRowDiff, type FormDiffChange } from '../services/formDiffItems'
import type { FlowDeskApiError } from '../services/http'
import { isPlainRecord } from '../services/schemaPageHelpers'
import type { FlowDeskForm, FlowDeskPageSchema } from '../schema/types'

export interface FlowDeskConflictDiffState {
  visible: boolean
  title: string
  summary: string
  changes: FormDiffChange[]
  pendingPayload: Record<string, unknown>
}

export interface DeckCoreSchemaPageConflictDiffOptions {
  schema: Ref<FlowDeskPageSchema | null>
  activeForm: Ref<FlowDeskForm | undefined>
  editTabForm: ComputedRef<FlowDeskForm | undefined>
  embeddedPageForm: ComputedRef<FlowDeskForm | undefined>
  onConfirmOverwrite: (payload: Record<string, unknown>) => Promise<void>
}

export interface DeckCoreSchemaPageConflictDiffReturn {
  conflictDiff: FlowDeskConflictDiffState
  openRecordConflictDiff: (err: FlowDeskApiError, submittedValues: Record<string, unknown>) => boolean
  cancelConflictDiff: () => void
  confirmConflictOverwrite: () => Promise<void>
}

/** Format a candidate field value into stable plain text for side-by-side conflict comparison. */
export function formatConflictDiffValue(value: unknown): string {
  if (value === undefined || value === null || value === '') {
    return '（空）'
  }
  if (typeof value === 'string') {
    const trimmed = value.trim()
    if ((trimmed.startsWith('[') && trimmed.endsWith(']')) || (trimmed.startsWith('{') && trimmed.endsWith('}'))) {
      try {
        return formatConflictDiffValue(JSON.parse(trimmed))
      } catch {
        return value
      }
    }
    return value
  }
  if (Array.isArray(value)) {
    if (value.length === 0) {
      return '（空列表）'
    }
    return value.map((item, idx) => {
      if (isPlainRecord(item)) {
        const pairs = Object.entries(item)
          .filter(([, entryValue]) => entryValue !== '' && entryValue !== null && entryValue !== undefined)
          .map(([key, entryValue]) => `${key}=${typeof entryValue === 'object' ? JSON.stringify(entryValue) : String(entryValue)}`)
        return `#${idx + 1} ${pairs.join(' | ')}`
      }
      return String(item)
    }).join('\n')
  }
  if (typeof value === 'object') {
    return JSON.stringify(value, null, 2)
  }
  return String(value)
}

/** Manage server-vs-local field diffs when a save hits an optimistic lock conflict. */
export function useDeckCoreSchemaPageConflictDiff(
  options: DeckCoreSchemaPageConflictDiffOptions
): DeckCoreSchemaPageConflictDiffReturn {
  const {
    activeForm,
    editTabForm,
    embeddedPageForm,
    onConfirmOverwrite
  } = options

  const conflictDiff = reactive<FlowDeskConflictDiffState>({
    visible: false,
    title: '数据已被更新，请核对差异',
    summary: '',
    changes: [],
    pendingPayload: {}
  })

  function openRecordConflictDiff(
    err: FlowDeskApiError,
    submittedValues: Record<string, unknown>
  ): boolean {
    if (err.code !== 'RECORD_CONFLICT' || !isPlainRecord(err.details)) {
      return false
    }
    const latestRecord = isPlainRecord(err.details.latestRecord) ? err.details.latestRecord : null
    if (!latestRecord) {
      return false
    }
    const concurrencyFields = Array.isArray(err.details.concurrencyFields)
      ? err.details.concurrencyFields.map(String)
      : ['base_fingerprint', 'expected_version']
    const hiddenSet = new Set(['id', 'group_key', ...concurrencyFields])
    const formDef = activeForm.value || editTabForm.value || embeddedPageForm.value
    const fields = formDef ? formDef.sections.flatMap((section) => section.fields) : []
    const changes: FormDiffChange[] = []

    if (fields.length > 0) {
      for (const field of fields) {
        if (field.type === 'hidden' || field.type === 'static' || hiddenSet.has(field.key)) {
          continue
        }
        if (!(field.key in latestRecord) && !(field.key in submittedValues)) {
          continue
        }
        const oldText = formatConflictDiffValue(latestRecord[field.key])
        const newText = formatConflictDiffValue(submittedValues[field.key])
        if (oldText !== newText) {
          const rowDiff = buildStructuredRowDiff(
            latestRecord[field.key],
            submittedValues[field.key],
            field.structuredRows?.fields
          )
          changes.push({
            key: field.key,
            label: field.label || field.key,
            oldText,
            newText,
            ...(rowDiff && rowDiff.items.length > 0 ? { rowDiff } : {})
          })
        }
      }
    } else {
      const allKeys = Array.from(new Set([...Object.keys(latestRecord), ...Object.keys(submittedValues)]))
      for (const key of allKeys) {
        if (hiddenSet.has(key)) {
          continue
        }
        const oldText = formatConflictDiffValue(latestRecord[key])
        const newText = formatConflictDiffValue(submittedValues[key])
        if (oldText !== newText) {
          const rowDiff = buildStructuredRowDiff(latestRecord[key], submittedValues[key])
          changes.push({
            key,
            label: key,
            oldText,
            newText,
            ...(rowDiff && rowDiff.items.length > 0 ? { rowDiff } : {})
          })
        }
      }
    }

    if (changes.length === 0) {
      changes.push({
        key: '__same__',
        label: '内容对比',
        oldText: '线上最新数据与您当前编辑的内容完全一致（仅版本/操作时间不同）',
        newText: '可直接点击「基于最新基线覆盖提交」同步最新基线'
      })
    }

    const nextPayload: Record<string, unknown> = { ...submittedValues }
    for (const fieldKey of concurrencyFields) {
      if (fieldKey in latestRecord) {
        nextPayload[fieldKey] = latestRecord[fieldKey]
      }
    }
    conflictDiff.title = '数据已被更新，请核对差异'
    conflictDiff.summary = err.message || '该记录在您编辑期间已被更新，以下为「线上最新数据」与「您当前编辑」的对比：'
    conflictDiff.changes = changes
    conflictDiff.pendingPayload = nextPayload
    conflictDiff.visible = true
    return true
  }

  function cancelConflictDiff() {
    conflictDiff.visible = false
    conflictDiff.changes = []
    conflictDiff.pendingPayload = {}
  }

  async function confirmConflictOverwrite() {
    const payload = { ...conflictDiff.pendingPayload }
    conflictDiff.visible = false
    await onConfirmOverwrite(payload)
  }

  return {
    conflictDiff,
    openRecordConflictDiff,
    cancelConflictDiff,
    confirmConflictOverwrite
  }
}
