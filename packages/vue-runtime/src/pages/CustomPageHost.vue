<template>
  <component
    v-if="pageComponent"
    :is="pageComponent"
    :context="pageContext"
  />
  <div v-else-if="errorMessage" class="fd-custom-page__error" role="alert">
    {{ errorMessage }}
  </div>
  <div v-else class="fd-custom-page__loading" role="status" aria-live="polite">
    <span class="fd-custom-page__spinner" aria-hidden="true"></span>
    <span>正在加载「{{ tab.name || '功能模块' }}」…</span>
  </div>
</template>

<script setup lang="ts">
/* Custom pages receive a narrow host context and are lazy-resolved; failures stay inside the page error state. */
import { computed, markRaw, onErrorCaptured, ref, toRaw, watch } from 'vue'
import type { Component } from 'vue'
import type { FlowDeskMenuItem, FlowDeskTabItem } from '../components/layout/types'
import type { FlowDeskCustomPageContext } from '../custom-pages/types'
import { resolveCustomPage } from '../custom-pages/registry'
import { flowDeskErrorMessage, requestJson } from '../services/http'

const props = defineProps<{
  tab: FlowDeskTabItem
  menu?: FlowDeskMenuItem
  isActive: () => boolean
}>()
const emit = defineEmits<{
  (event: 'update-filters', tabId: string, filters: Record<string, unknown>): void
  (event: 'refresh-tab', tabId: string): void
  (event: 'open-tab', payload: { sourceTabId: string; tabId: string }): void
}>()

const pageComponent = ref<Component | null>(null)
const errorMessage = ref('')
let loadGeneration = 0
const pageContext = computed<FlowDeskCustomPageContext>(() => ({
  menu: props.menu
    ? {
        id: props.menu.id,
        name: props.menu.name,
        path: props.menu.path,
        customPageKey: props.menu.customPageKey
      }
    : undefined,
  tab: {
    id: props.tab.id,
    name: props.tab.name,
    path: props.tab.path,
    kind: props.tab.kind,
    refreshKey: props.tab.refreshKey
  },
  filters: snapshotFilters(props.tab.filters),
  get active() {
    return props.isActive()
  },
  requestJson,
  refresh: () => emit('refresh-tab', props.tab.id),
  updateFilters: (filters) => emit('update-filters', props.tab.id, filters),
  openTab: (tabId) => emit('open-tab', { sourceTabId: props.tab.id, tabId })
}))

function snapshotFilters(filters: Record<string, unknown>): Record<string, unknown> {
  const rawFilters = toRaw(filters)
  if (typeof structuredClone === 'function') {
    try {
      return structuredClone(rawFilters)
    } catch (error) {
      // Fall through for values that cannot be cloned by the browser.
    }
  }
  try {
    return JSON.parse(JSON.stringify(rawFilters)) as Record<string, unknown>
  } catch (error) {
    return { ...rawFilters }
  }
}

onErrorCaptured((error) => {
  if (typeof console !== 'undefined' && typeof console.error === 'function') {
    console.error('[FlowDesk CustomPageHost]', error)
  }
  const message = flowDeskErrorMessage(error, '未知错误')
  // Preserve the root error message so secondary unmount errors (e.g. ElTabPane unregister)
  // never overwrite the original failure reason.
  if (!errorMessage.value) {
    errorMessage.value = `自定义页面运行失败：${message}`
  }
  pageComponent.value = null
  return false
})

watch(
  () => props.tab.customPageKey,
  async (key) => {
    const generation = ++loadGeneration
    pageComponent.value = null
    errorMessage.value = ''
    try {
      const component = await resolveCustomPage(key || '')
      if (generation === loadGeneration) {
        pageComponent.value = markRaw(component)
      }
    } catch (error) {
      if (generation === loadGeneration) {
        const message = flowDeskErrorMessage(error, '未知错误')
        errorMessage.value = message.startsWith('Custom page is not registered:')
          ? `自定义页面未注册：${key || '未配置页面标识'}`
          : `自定义页面加载失败：${message}`
      }
    }
  },
  { immediate: true }
)
</script>

<style scoped>
.fd-custom-page__error {
  margin: 24px;
  padding: 16px;
  border: 1px solid var(--fd-danger-soft, #fbc4c4);
  border-radius: 4px;
  color: var(--fd-danger, #dc2626);
  background: var(--fd-danger-soft, #fef0f0);
}

.fd-custom-page__loading {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  width: 100%;
  height: 100%;
  min-height: 300px;
  color: var(--fd-text-secondary, #64748b);
  font-size: 13px;
}

.fd-custom-page__spinner {
  width: 18px;
  height: 18px;
  border-radius: 999px;
  border: 2px solid color-mix(in srgb, var(--fd-primary, #0f766e) 24%, transparent);
  border-top-color: var(--fd-primary, #0f766e);
  animation: fd-spin 0.72s linear infinite;
}
</style>
