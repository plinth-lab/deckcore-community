<template>
  <DeckCoreSchemaPage
    :key="pageRenderKey"
    :schema-api="schemaApi"
    :initial-schema="pageTab?.bootstrapSchema"
    :tab="pageTab"
    :subject-cache-key="subjectCacheKey"
    :mobile-chrome-hidden="mobileChromeHidden"
    @update-filters="(tabId, filters) => emit('update-filters', tabId, filters)"
    @open-edit-tab="(payload) => emit('open-edit-tab', payload)"
    @open-schema-tab="(payload) => emit('open-schema-tab', payload)"
    @open-schema-form-tab="(payload) => emit('open-schema-form-tab', payload)"
    @open-form-ext-tab="(payload) => emit('open-form-ext-tab', payload)"
    @mobile-chrome-change="(hidden) => emit('mobile-chrome-change', hidden)"
  />
</template>

<script setup lang="ts">
/* Resolves a schema/custom page from the host registry and remounts it when the sidebar requests a fresh configuration. */
import { computed, nextTick, shallowRef, watch } from 'vue'
import type { FlowDeskPageSchema } from '../schema/types'
import { defineResilientAsyncComponent } from '../services/resilientAsyncComponent'

const DeckCoreSchemaPage = defineResilientAsyncComponent(
  () => import('../components/schema/DeckCoreSchemaPage.vue'),
  '业务列表页',
  'page'
)

defineOptions({ name: 'SchemaPageHost' })

const props = defineProps<{
  subjectCacheKey?: string
  mobileChromeHidden?: boolean
  tab?: {
    id?: string
    schemaApi?: string
    bootstrapSchema?: FlowDeskPageSchema
    filters?: Record<string, unknown>
    refreshKey?: number
    renderKey?: number
    refreshMode?: 'search' | 'schema'
  }
}>()

/**
 * KeepAlive activates the cached descendants in a post-render callback. Replacing
 * the page in that same render clears the old virtual-list DOM before its
 * activation callback restores scrolling. Finish activation before remounting;
 * invalidate pending refreshes when a newer key arrives or the host unmounts.
 */
// Snapshot the tab too: the old page must not observe a new refreshKey and
// launch a query while its replacement waits for cached activation to finish.
// Lock each KeepAlive host instance to its originating tab id so a deactivated tab
// never receives props from a newly selected tab during KeepAlive slot patching.
const ownerTabId = props.tab?.id || ''
const pageTab = shallowRef(props.tab ? { ...props.tab } : undefined)
const pageRenderKey = computed(() => `${pageTab.value?.id || pageTab.value?.schemaApi || 'page'}:${pageTab.value?.renderKey || 0}`)
watch(() => props.tab ? { ...props.tab } : undefined, async (tab, _previousTab, onCleanup) => {
  if (ownerTabId && tab?.id && tab.id !== ownerTabId) {
    return
  }
  let cancelled = false
  onCleanup(() => { cancelled = true })
  const nextKey = `${tab?.id || tab?.schemaApi || 'page'}:${tab?.renderKey || 0}`
  if (nextKey !== pageRenderKey.value) {
    await nextTick()
  }
  if (!cancelled) {
    pageTab.value = tab
  }
})

const schemaApi = computed(() => pageTab.value?.schemaApi || '/api/flowdesk/admin/motherApp/schema')

const emit = defineEmits<{
  (event: 'update-filters', tabId: string, filters: Record<string, unknown>): void
  (event: 'open-edit-tab', payload: {
    sourceTabId?: string
    title: string
    formKey: string
    rowKey: string
    row: Record<string, unknown>
  }): void
  (event: 'open-schema-tab', payload: {
    sourceTabId?: string
    tabId: string
    title?: string
  }): void
  (event: 'open-schema-form-tab', payload: {
    sourceTabId?: string
    tabId: string
    title: string
    formKey: string
    rowKey: string
    row: Record<string, unknown>
  }): void
  (event: 'open-form-ext-tab', payload: {
    sourceTabId?: string
    title: string
    schemaApi: string
  }): void
  (event: 'mobile-chrome-change', hidden: boolean): void
}>()

</script>
