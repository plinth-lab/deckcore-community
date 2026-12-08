/** Owns shared feature documentation, local drafts and personal-note persistence. */
import { computed, reactive, ref } from 'vue'
import { flowDeskMessage } from '../services/flowDeskAlert'
import type { FlowDeskPageSchema } from '../schema/types'
import { isAuthExpiredError, requestJson } from '../services/http'
import {
  featureDescriptionPreferenceApi as resolveFeatureDocPreferenceApi,
  featureDescriptionPreferenceScope as resolveFeatureDocPreferenceScope,
  featureDescriptionRevision,
  featureDescriptionStorageKey,
  isRecord,
  sanitizeRichText,
  type FeatureDocSaveStatus,
  type FeatureDocTab
} from '../services/schemaPageHelpers'
import type { ComputedRef, Ref } from 'vue'

export interface DeckCoreSchemaPageFeatureDocsOptions {
  schema: Ref<FlowDeskPageSchema | null>
  disableRemote?: () => boolean
}

export interface DeckCoreSchemaPageFeatureDocsReturn {
  featureDocSaveStatus: Record<FeatureDocTab, FeatureDocSaveStatus>
  featureDescriptionPublishedMeta: Ref<string>
  flushDocSave: (tab: FeatureDocTab) => Promise<void>
  featureDescriptionVisible: Ref<boolean>
  featureDocTab: Ref<FeatureDocTab>
  featureDescriptionCanEdit: Ref<boolean>
  featureDescriptionDisplayHtml: ComputedRef<string>
  personalNoteDisplayHtml: ComputedRef<string>
  sharedDocDiffOpen: Ref<boolean>
  sharedDocPublishedSanitizedHtml: ComputedRef<string>
  sharedDocDraftSanitizedHtml: ComputedRef<string>
  sharedDocHasDraftChanges: ComputedRef<boolean>
  activeFeatureDocStatus: ComputedRef<FeatureDocSaveStatus>
  activeFeatureDocStatusText: ComputedRef<string>
  loadFeatureDescriptionPreference: () => Promise<void>
  showTableDescription: () => void
  switchFeatureDocTab: (nextTab: FeatureDocTab) => void
  closeFeatureDescriptionDialog: () => void
  flushActiveFeatureDoc: () => void
  handleSharedDocInput: (html: string) => void
  revertSharedDocDraft: () => void
  publishSharedFeatureDoc: () => Promise<void>
  handlePersonalNoteInput: (html: string) => void
  resetFeatureDescriptionState: () => void
}

/**
 * Loads and saves shared documentation, local drafts and personal notes.
 * Receives the live schema ref used to scope requests, revisions and local storage.
 * Returns editor state and load/reset/edit/publish/flush operations for the page lifecycle.
 */
export function useDeckCoreSchemaPageFeatureDocs(options: DeckCoreSchemaPageFeatureDocsOptions): DeckCoreSchemaPageFeatureDocsReturn {
  const { schema } = options
  const featureDescriptionVisible = ref(false)
  const featureDocTab = ref<FeatureDocTab>('shared')
  const featureDescriptionCanEdit = ref(false)
  const featureDescriptionOverride = ref<string | null>(null)
  const featureDescriptionPublishedHtml = ref<string | null>(null)
  const featureDescriptionPublishedMeta = ref('')
  const sharedDocDiffOpen = ref(false)
  const personalNoteHtml = ref('')

  const featureDocSaveStatus = reactive<Record<FeatureDocTab, FeatureDocSaveStatus>>({
    shared: 'idle',
    personal: 'idle'
  })

  const featureDocDirty = reactive<Record<FeatureDocTab, boolean>>({
    shared: false,
    personal: false
  })

  const featureDocTimers: Record<FeatureDocTab, number> = { shared: 0, personal: 0 }
  const featureDescriptionRevisions = new Map<string, number>()
  const featureDescriptionDefaultHtml = computed(() => {
    const description = schema.value?.ui?.description
    return typeof description === 'string' ? description : ''
  })

  const featureDescriptionDisplayHtml = computed(() => (
    featureDescriptionOverride.value !== null
      ? featureDescriptionOverride.value
      : sanitizeRichText(featureDescriptionDefaultHtml.value)
  ))

  const personalNoteDisplayHtml = computed(() => personalNoteHtml.value)
  const sharedDocPublishedSanitizedHtml = computed(() => sanitizeRichText(
    featureDescriptionPublishedHtml.value !== null
      ? featureDescriptionPublishedHtml.value
      : featureDescriptionDefaultHtml.value
  ))

  const sharedDocDraftSanitizedHtml = computed(() => sanitizeRichText(featureDescriptionDisplayHtml.value))
  const sharedDocHasDraftChanges = computed(() => (
    featureDescriptionCanEdit.value
    && sharedDocDraftSanitizedHtml.value !== sharedDocPublishedSanitizedHtml.value
  ))

  const activeFeatureDocStatus = computed<FeatureDocSaveStatus>(() => {
    if (featureDocTab.value === 'shared') {
      if (!featureDescriptionCanEdit.value) return 'readonly'
      if (featureDocSaveStatus.shared === 'saving' || featureDocSaveStatus.shared === 'local') {
        return featureDocSaveStatus.shared
      }
      if (sharedDocHasDraftChanges.value) return 'draft'
      return featureDocSaveStatus.shared
    }
    return featureDocSaveStatus.personal
  })

  const activeFeatureDocStatusText = computed(() => {
    const status = activeFeatureDocStatus.value
    if (featureDocTab.value === 'shared') {
      if (status === 'readonly') return '只读（仅管理员可发布）'
      if (status === 'saving') return '发布中...'
      if (status === 'draft') return '草稿已暂存本地（未发布）'
      if (status === 'saved') return '已发布（全员可见）'
      if (status === 'local') return '发布失败，草稿已暂存本地'
      return featureDescriptionPublishedMeta.value ? `已发布 · ${featureDescriptionPublishedMeta.value}` : ''
    }
    if (status === 'saving') return '保存中...'
    if (status === 'saved') return '已自动保存'
    if (status === 'local') return '本地暂存（未接服务端存储）'
    return ''
  })

  async function loadFeatureDoc(tab: FeatureDocTab, currentSchema: FlowDeskPageSchema) {
    const scope = featureDescriptionPreferenceScope(currentSchema, tab)
    const storageKey = featureDescriptionStorageKey(scope)
    const fallback = localStorage.getItem(storageKey)
    if (options.disableRemote?.()) {
      featureDescriptionCanEdit.value = false
      if (tab === 'shared') {
        featureDescriptionPublishedHtml.value = null
        featureDescriptionPublishedMeta.value = ''
        featureDescriptionOverride.value = fallback === null ? null : fallback
      } else {
        personalNoteHtml.value = fallback || ''
      }
      return
    }
    try {
      const data = await requestJson<{
        preference?: Record<string, unknown>
        canEdit?: boolean
      }>(
        featureDescriptionPreferenceApi('get', currentSchema),
        { params: scope }
      )
      if (schema.value !== currentSchema) {
        return
      }
      const preference = data.preference
      featureDescriptionRevisions.set(storageKey, featureDescriptionRevision(preference))
      if (tab === 'shared') {
        featureDescriptionCanEdit.value = data.canEdit === true
        const publishedHtml = isRecord(preference) && typeof preference.html === 'string'
          ? preference.html
          : null
        featureDescriptionPublishedHtml.value = publishedHtml
        if (isRecord(preference)) {
          const by = typeof preference.updatedBy === 'string' && preference.updatedBy ? preference.updatedBy : ''
          const at = typeof preference.updatedAt === 'string' && preference.updatedAt
            ? preference.updatedAt.slice(0, 16).replace('T', ' ')
            : ''
          featureDescriptionPublishedMeta.value = [by, at].filter(Boolean).join(' · ')
        } else {
          featureDescriptionPublishedMeta.value = ''
        }
        const draftKey = `${storageKey}:draft`
        const draftHtml = data.canEdit === true ? localStorage.getItem(draftKey) : null
        if (draftHtml !== null) {
          featureDescriptionOverride.value = draftHtml
        } else if (publishedHtml !== null) {
          featureDescriptionOverride.value = publishedHtml
        } else {
          featureDescriptionOverride.value = fallback === null ? null : fallback
        }
      } else {
        personalNoteHtml.value = isRecord(preference) && typeof preference.html === 'string'
          ? preference.html
          : (fallback || '')
      }
    } catch (error) {
      if (schema.value !== currentSchema) {
        return
      }
      if (tab === 'shared') {
        const draftHtml = localStorage.getItem(`${storageKey}:draft`)
        featureDescriptionOverride.value = draftHtml !== null ? draftHtml : (fallback === null ? null : fallback)
      } else {
        personalNoteHtml.value = fallback || ''
      }
    }
  }

  async function loadFeatureDescriptionPreference() {
    const currentSchema = schema.value
    if (!currentSchema) {
      featureDescriptionOverride.value = null
      personalNoteHtml.value = ''
      featureDescriptionCanEdit.value = false
      return
    }
    await Promise.all([
      loadFeatureDoc('shared', currentSchema),
      loadFeatureDoc('personal', currentSchema)
    ])
  }

  function showTableDescription() {
    featureDocTab.value = 'shared'
    featureDocSaveStatus.shared = 'idle'
    featureDocSaveStatus.personal = 'idle'
    featureDescriptionVisible.value = true
    void loadFeatureDescriptionPreference()
  }

  function switchFeatureDocTab(nextTab: FeatureDocTab) {
    if (featureDocTab.value === nextTab) return
    if (featureDocTab.value === 'personal') {
      void flushDocSave('personal')
    }
    sharedDocDiffOpen.value = false
    featureDocTab.value = nextTab
  }

  function closeFeatureDescriptionDialog() {
    void flushActiveFeatureDoc()
    sharedDocDiffOpen.value = false
    featureDescriptionVisible.value = false
  }

  function flushActiveFeatureDoc() {
    void flushDocSave('personal')
  }

  function handleSharedDocInput(html: string) {
    if (!featureDescriptionCanEdit.value || !schema.value) return
    featureDescriptionOverride.value = html
    featureDocDirty.shared = true
    featureDocSaveStatus.shared = 'draft'
    const draftKey = `${featureDescriptionStorageKey(featureDescriptionPreferenceScope(schema.value, 'shared'))}:draft`
    localStorage.setItem(draftKey, html)
  }

  function revertSharedDocDraft() {
    if (!schema.value) return
    const draftKey = `${featureDescriptionStorageKey(featureDescriptionPreferenceScope(schema.value, 'shared'))}:draft`
    localStorage.removeItem(draftKey)
    featureDescriptionOverride.value = featureDescriptionPublishedHtml.value
    featureDocDirty.shared = false
    featureDocSaveStatus.shared = 'idle'
    sharedDocDiffOpen.value = false
  }

  async function publishSharedFeatureDoc() {
    await saveFeatureDoc('shared')
  }

  function handlePersonalNoteInput(html: string) {
    personalNoteHtml.value = html
    featureDocDirty.personal = true
    scheduleDocAutoSave('personal')
  }

  function scheduleDocAutoSave(tab: FeatureDocTab) {
    window.clearTimeout(featureDocTimers[tab])
    featureDocSaveStatus[tab] = 'saving'
    featureDocTimers[tab] = window.setTimeout(() => {
      featureDocTimers[tab] = 0
      void saveFeatureDoc(tab)
    }, 800)
  }

  function flushDocSave(tab: FeatureDocTab) {
    if (featureDocTimers[tab]) {
      window.clearTimeout(featureDocTimers[tab])
      featureDocTimers[tab] = 0
    }
    if (featureDocDirty[tab]) {
      return saveFeatureDoc(tab)
    }
    return Promise.resolve()
  }

  /**
   * Persist the shared feature doc or personal note against the schema that opened the request.
   * Late completions may update that scope's cache/revision but never mutate a newer page's UI state.
   */
  async function saveFeatureDoc(tab: FeatureDocTab) {
    const originSchema = schema.value
    if (!originSchema) {
      return
    }
    if (tab === 'shared' && !featureDescriptionCanEdit.value) {
      featureDocDirty.shared = false
      featureDocSaveStatus.shared = 'readonly'
      return
    }
    const rawHtml = tab === 'shared'
      ? (featureDescriptionOverride.value !== null ? featureDescriptionOverride.value : featureDescriptionDefaultHtml.value)
      : personalNoteHtml.value
    const html = sanitizeRichText(rawHtml)
    const scope = featureDescriptionPreferenceScope(originSchema, tab)
    const storageKey = featureDescriptionStorageKey(scope)
    const revision = featureDescriptionRevisions.get(storageKey) || 0
    featureDocDirty[tab] = false
    featureDocSaveStatus[tab] = 'saving'
    try {
      const data = await requestJson<{ preference?: Record<string, unknown> }>(featureDescriptionPreferenceApi('save', originSchema), {
        method: 'POST',
        body: {
          ...scope,
          payload: {
            html,
            updatedAt: new Date().toISOString(),
            _meta: { revision }
          }
        }
      })
      featureDescriptionRevisions.set(storageKey, featureDescriptionRevision(data.preference, revision + 1))
      localStorage.removeItem(storageKey)
      if (tab === 'shared') {
        localStorage.removeItem(`${storageKey}:draft`)
        featureDescriptionPublishedHtml.value = html
        featureDescriptionOverride.value = html
        sharedDocDiffOpen.value = false
        const pref = data.preference
        if (isRecord(pref)) {
          const by = typeof pref.updatedBy === 'string' && pref.updatedBy ? pref.updatedBy : ''
          const at = typeof pref.updatedAt === 'string' && pref.updatedAt
            ? pref.updatedAt.slice(0, 16).replace('T', ' ')
            : ''
          featureDescriptionPublishedMeta.value = [by, at].filter(Boolean).join(' · ')
        }
        flowDeskMessage.success('通用说明已发布')
      }
      if (schema.value !== originSchema) {
        return
      }
      if (!featureDocDirty[tab]) {
        featureDocSaveStatus[tab] = 'saved'
      }
    } catch (error) {
      if (isAuthExpiredError(error)) {
        return
      }
      if (tab === 'shared') {
        localStorage.setItem(`${storageKey}:draft`, html)
        flowDeskMessage.warning('云端存储不可用，草稿已暂存本地')
      } else {
        localStorage.setItem(storageKey, html)
      }
      if (schema.value !== originSchema) {
        return
      }
      if (!featureDocDirty[tab]) {
        featureDocSaveStatus[tab] = 'local'
      }
    }
  }

  function resetFeatureDescriptionState() {
    window.clearTimeout(featureDocTimers.shared)
    window.clearTimeout(featureDocTimers.personal)
    featureDocTimers.shared = 0
    featureDocTimers.personal = 0
    featureDescriptionVisible.value = false
    featureDocTab.value = 'shared'
    featureDescriptionCanEdit.value = false
    featureDescriptionOverride.value = null
    featureDescriptionPublishedHtml.value = null
    featureDescriptionPublishedMeta.value = ''
    sharedDocDiffOpen.value = false
    personalNoteHtml.value = ''
    featureDocDirty.shared = false
    featureDocDirty.personal = false
    featureDocSaveStatus.shared = 'idle'
    featureDocSaveStatus.personal = 'idle'
  }

  function featureDescriptionPreferenceScope(targetSchema: FlowDeskPageSchema | null = schema.value, tab: FeatureDocTab = 'shared') {
    return resolveFeatureDocPreferenceScope(targetSchema, tab)
  }

  function featureDescriptionPreferenceApi(action: 'get' | 'save', targetSchema: FlowDeskPageSchema | null = schema.value) {
    return resolveFeatureDocPreferenceApi(action, targetSchema)
  }

  return {
    featureDocSaveStatus,
    featureDescriptionPublishedMeta,
    flushDocSave,
    featureDescriptionVisible,
    featureDocTab,
    featureDescriptionCanEdit,
    featureDescriptionDisplayHtml,
    personalNoteDisplayHtml,
    sharedDocDiffOpen,
    sharedDocPublishedSanitizedHtml,
    sharedDocDraftSanitizedHtml,
    sharedDocHasDraftChanges,
    activeFeatureDocStatus,
    activeFeatureDocStatusText,
    loadFeatureDescriptionPreference,
    showTableDescription,
    switchFeatureDocTab,
    closeFeatureDescriptionDialog,
    flushActiveFeatureDoc,
    handleSharedDocInput,
    revertSharedDocDraft,
    publishSharedFeatureDoc,
    handlePersonalNoteInput,
    resetFeatureDescriptionState
  }
}
