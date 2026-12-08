/**
 * Automatic local draft persistence and recovery for FlowDesk form dialogs.
 *
 * Isolates drafts by authenticated subject, form key, and record identity (create vs edit),
 * sanitizes non-JSON runtime objects (such as File instances), debounces edits into
 * `formDraftStore`, prompts recovery on reopen, and clears drafts after successful submit.
 */
import {
  computed,
  getCurrentScope,
  nextTick,
  onScopeDispose,
  shallowRef,
  watch,
  type Ref
} from 'vue'
import type { FlowDeskForm } from '../schema/types'
import { flowDeskToast } from '../services/flowDeskAlert'
import {
  buildFormDraftKey,
  createFormDraftStore,
  type FormDraft,
  type FormDraftStoreOptions
} from '../services/formDraftStore'

/**
 * Configuration options for `useFormDialogDraft`.
 */
export interface UseFormDialogDraftOptions {
  visible: () => boolean
  form: () => FlowDeskForm | undefined
  mode: () => 'edit' | 'detail'
  operation: () => 'create' | 'edit' | 'detail'
  loading: () => boolean
  submitting: () => boolean
  subjectCacheKey: () => string | undefined
  initialValues: () => Record<string, unknown> | undefined
  values: Record<string, unknown>
  storeOptions?: FormDraftStoreOptions
  debounceMs?: number
}

/**
 * Metadata and snapshot values rendered in the form dialog draft recovery banner.
 */
export interface PendingFormDraftBanner {
  key: string
  updatedAt: number
  updatedAtText: string
  values: Record<string, unknown>
}

const DEFAULT_DEBOUNCE_MS = 500

function toJsonSafeValue(value: unknown, depth = 0): unknown {
  if (depth > 8 || value === undefined || typeof value === 'function' || typeof value === 'symbol') {
    return undefined
  }
  if (value === null || typeof value === 'string' || typeof value === 'boolean') {
    return value
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : undefined
  }
  if (value instanceof Date) {
    return Number.isFinite(value.getTime()) ? value.toISOString() : undefined
  }
  if (Array.isArray(value)) {
    return value
      .map((item) => toJsonSafeValue(item, depth + 1))
      .filter((item) => item !== undefined)
  }
  if (typeof value === 'object') {
    const proto = Object.getPrototypeOf(value)
    if (proto !== Object.prototype && proto !== null) {
      return undefined
    }
    const clean: Record<string, unknown> = {}
    for (const [key, entry] of Object.entries(value as Record<string, unknown>)) {
      const next = toJsonSafeValue(entry, depth + 1)
      if (next !== undefined) {
        clean[key] = next
      }
    }
    return clean
  }
  return undefined
}

function snapshotValues(values: Record<string, unknown>): Record<string, unknown> {
  const safe = toJsonSafeValue(values, 0)
  return safe && typeof safe === 'object' && !Array.isArray(safe)
    ? (safe as Record<string, unknown>)
    : {}
}

function formatDraftTime(timestamp: number): string {
  const date = new Date(timestamp)
  if (!Number.isFinite(date.getTime())) {
    return ''
  }
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

let sharedDefaultDraftStore: ReturnType<typeof createFormDraftStore> | null = null

function getSharedDefaultDraftStore() {
  if (!sharedDefaultDraftStore) {
    sharedDefaultDraftStore = createFormDraftStore()
  }
  return sharedDefaultDraftStore
}

function hashRecordSignature(record: Record<string, unknown>): string {
  const keys = Object.keys(record).sort()
  const ordered: Record<string, unknown> = {}
  for (const key of keys) {
    ordered[key] = record[key]
  }
  let serialized = ''
  try {
    serialized = JSON.stringify(ordered)
  } catch {
    return 'edit'
  }
  let hash = 2166136261
  for (let i = 0; i < serialized.length; i += 1) {
    hash ^= serialized.charCodeAt(i)
    hash = Math.imul(hash, 16777619)
  }
  return `rec_${(hash >>> 0).toString(36)}`
}

function resolveRecordId(
  operation: 'create' | 'edit' | 'detail',
  initialValues?: Record<string, unknown>,
  form?: FlowDeskForm
): string | number | null {
  if (operation !== 'edit' || !initialValues) {
    return null
  }
  const explicitKey = (form as { rowKey?: string } | undefined)?.rowKey
  const candidates: unknown[] = []
  if (explicitKey && explicitKey in initialValues) {
    candidates.push(initialValues[explicitKey])
  }
  candidates.push(
    initialValues.id,
    initialValues.row_id,
    initialValues.uid,
    initialValues.app_id,
    initialValues.key,
    initialValues.code
  )
  for (const candidate of candidates) {
    if (typeof candidate === 'number' && Number.isFinite(candidate)) {
      return candidate
    }
    if (typeof candidate === 'string' && candidate.trim()) {
      return candidate.trim()
    }
  }
  const safeInitial = snapshotValues(initialValues)
  return Object.keys(safeInitial).length > 0 ? hashRecordSignature(safeInitial) : 'edit'
}

/**
 * Manages debounced draft persistence and recovery banner state for a FlowDesk form dialog.
 */
export function useFormDialogDraft(options: UseFormDialogDraftOptions) {
  // Reuse one shared default store across all mounted dialogs so concurrent dialogs never
  // overwrite each other's drafts with stale in-memory storage envelopes.
  const store = options.storeOptions
    ? createFormDraftStore(options.storeOptions)
    : getSharedDefaultDraftStore()
  const debounceMs = Math.max(0, options.debounceMs ?? DEFAULT_DEBOUNCE_MS)
  const pendingDraft: Ref<PendingFormDraftBanner | null> = shallowRef(null)

  let baselineSnapshot: Record<string, unknown> = {}
  let activeDraftKey = ''
  let lastSubmittingKey = ''
  let saveTimer: ReturnType<typeof setTimeout> | null = null
  let pendingSnapshotToSave: { key: string; snapshot: Record<string, unknown> } | null = null
  let submittedDuringOpen = false

  const isEligible = computed(() => (
    options.visible()
    && options.mode() !== 'detail'
    && !options.loading()
    && Boolean(options.form())
  ))

  const draftKey = computed(() => {
    const form = options.form()
    if (!form) {
      return ''
    }
    const scope = String(options.subjectCacheKey() || 'default').trim() || 'default'
    const formId = String(form.key || form.title || 'form').trim() || 'form'
    const recordId = resolveRecordId(options.operation(), options.initialValues(), form)
    return buildFormDraftKey(`${scope}::${formId}`, recordId)
  })

  function clearSaveTimer() {
    if (saveTimer !== null) {
      clearTimeout(saveTimer)
      saveTimer = null
    }
    pendingSnapshotToSave = null
  }

  function flushPendingSave() {
    if (!pendingSnapshotToSave) {
      clearSaveTimer()
      return
    }
    const { key, snapshot } = pendingSnapshotToSave
    clearSaveTimer()
    if (!key || submittedDuringOpen || options.submitting()) {
      return
    }
    if (store.hasMeaningfulDraftDiff(snapshot, baselineSnapshot)) {
      store.saveDraft(key, snapshot, {
        formKey: options.form()?.key || '',
        operation: options.operation()
      })
    }
  }

  function hydrateDraftState() {
    clearSaveTimer()
    pendingDraft.value = null
    submittedDuringOpen = false
    if (!isEligible.value || !draftKey.value) {
      baselineSnapshot = {}
      activeDraftKey = ''
      return
    }
    activeDraftKey = draftKey.value
    baselineSnapshot = snapshotValues(options.values)
    const saved: FormDraft | null = store.loadDraft(activeDraftKey)
    if (!saved) {
      return
    }
    if (store.hasMeaningfulDraftDiff(saved.values, baselineSnapshot)) {
      pendingDraft.value = {
        key: saved.key,
        updatedAt: saved.updatedAt,
        updatedAtText: formatDraftTime(saved.updatedAt),
        values: saved.values
      }
    }
  }

  watch(
    [isEligible, draftKey],
    ([eligible]) => {
      if (!eligible) {
        if (submittedDuringOpen && activeDraftKey) {
          clearSaveTimer()
          store.clearDraft(activeDraftKey)
          submittedDuringOpen = false
          lastSubmittingKey = ''
        } else {
          // Persist edits made within the debounce window before tearing down dialog state.
          flushPendingSave()
        }
        // Reset activeDraftKey so reopening with fresh initialValues cannot trigger a stale clearDraft
        // before hydrateDraftState() loads the saved draft.
        activeDraftKey = ''
        baselineSnapshot = {}
        pendingDraft.value = null
        return
      }
      void nextTick(() => {
        hydrateDraftState()
      })
    },
    { immediate: true }
  )

  watch(
    () => options.submitting(),
    (nowSubmitting, prevSubmitting) => {
      if (nowSubmitting) {
        submittedDuringOpen = true
        lastSubmittingKey = activeDraftKey
        clearSaveTimer()
      } else if (prevSubmitting) {
        const keyToClear = activeDraftKey || lastSubmittingKey
        if (!options.visible() && keyToClear) {
          store.clearDraft(keyToClear)
          submittedDuringOpen = false
          lastSubmittingKey = ''
        } else {
          // If the dialog stays open after submitting settles, the request failed:
          // do not clear the draft when the user later closes the dialog.
          void nextTick(() => {
            if (options.visible() && !options.submitting()) {
              submittedDuringOpen = false
              lastSubmittingKey = ''
            }
          })
        }
      }
    }
  )

  watch(
    () => snapshotValues(options.values),
    (snapshot) => {
      if (!isEligible.value || !activeDraftKey || options.submitting()) {
        return
      }
      clearSaveTimer()
      if (!store.hasMeaningfulDraftDiff(snapshot, baselineSnapshot)) {
        // User reverted edits back to baseline; clear any previously saved draft so reopen stays clean.
        store.clearDraft(activeDraftKey)
        pendingDraft.value = null
        return
      }
      // Once user starts typing new edits, dismiss stale recovery prompt and persist fresh draft.
      pendingDraft.value = null
      const keyToSave = activeDraftKey
      pendingSnapshotToSave = { key: keyToSave, snapshot }
      saveTimer = setTimeout(() => {
        saveTimer = null
        pendingSnapshotToSave = null
        if (!isEligible.value || keyToSave !== activeDraftKey || options.submitting()) {
          return
        }
        store.saveDraft(keyToSave, snapshot, {
          formKey: options.form()?.key || '',
          operation: options.operation()
        })
      }, debounceMs)
    },
    { deep: true }
  )

  function restoreDraft() {
    const draft = pendingDraft.value
    if (!draft) {
      return
    }
    clearSaveTimer()
    for (const [key, val] of Object.entries(draft.values)) {
      options.values[key] = val
    }
    pendingDraft.value = null
    flowDeskToast.success('已恢复上次未提交的表单草稿')
  }

  function discardDraft() {
    clearSaveTimer()
    if (activeDraftKey) {
      store.clearDraft(activeDraftKey)
    }
    pendingDraft.value = null
  }

  if (getCurrentScope()) {
    onScopeDispose(() => {
      flushPendingSave()
    })
  }

  return {
    draftKey,
    pendingDraft,
    restoreDraft,
    discardDraft
  }
}
