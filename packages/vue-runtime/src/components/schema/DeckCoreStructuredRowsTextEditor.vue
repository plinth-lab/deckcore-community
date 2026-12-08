<template>
  <FdPopover
    v-if="props.rowField.type === 'fieldTemplate'"
    v-model:open="suggestOpen"
    side="bottom"
    align="start"
    :width="240"
  >
    <template #trigger>
      <FdInput
        size="sm"
        :name="props.inputName"
        :model-value="String(props.value ?? '')"
        clearable
        :disabled="props.disabled"
        @focus="loadSuggestions(String(props.value ?? ''))"
        @update:model-value="handleTemplateInput"
      />
    </template>
    <div class="fd-template-suggest-list">
      <button
        v-for="item in suggestions"
        :key="item.value"
        type="button"
        class="fd-template-suggest-item"
        @click="pickSuggestion(item)"
      >
        {{ item.label || item.value }}
      </button>
      <div v-if="!suggestions.length" class="fd-template-suggest-empty">无建议项</div>
    </div>
  </FdPopover>
  <textarea
    v-else-if="props.multiline"
    :name="props.inputName"
    :value="String(props.value ?? '')"
    rows="2"
    class="fd-structured-text-area"
    :disabled="props.disabled"
    @input="emit('update:value', ($event.target as HTMLTextAreaElement).value)"
  />
  <FdInput
    v-else
    size="sm"
    :name="props.inputName"
    :model-value="String(props.value ?? '')"
    :disabled="props.disabled"
    @update:model-value="emit('update:value', $event)"
  />
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { FdInput, FdPopover } from '../../ui'
import type { FlowDeskStructuredRowField } from '../../schema/types'

type TemplateSuggestion = { value: string; label: string }
type TemplateSuggestionCallback = (items: TemplateSuggestion[]) => void

const props = defineProps<{
  rowField: FlowDeskStructuredRowField
  inputName: string
  value: unknown
  multiline: boolean
  disabled: boolean
  fetchSuggestions: (query: string, callback: TemplateSuggestionCallback) => void
}>()

const emit = defineEmits<{
  'update:value': [value: unknown]
  select: [item: TemplateSuggestion]
}>()

const suggestOpen = ref(false)
const suggestions = ref<TemplateSuggestion[]>([])

function loadSuggestions(query: string) {
  props.fetchSuggestions(query, (items) => {
    suggestions.value = Array.isArray(items) ? items : []
    if (suggestions.value.length > 0) {
      suggestOpen.value = true
    }
  })
}

function handleTemplateInput(val: string | number | undefined) {
  const str = String(val ?? '')
  emit('update:value', str)
  loadSuggestions(str)
}

function pickSuggestion(item: TemplateSuggestion) {
  emit('update:value', item.value)
  emit('select', item)
  suggestOpen.value = false
}
</script>

<style scoped>
.fd-structured-text-area {
  width: 100%;
  min-height: 44px;
  padding: 4px 8px;
  border: 1px solid var(--fd-border-default, #d5dde7);
  border-radius: 4px;
  background: var(--fd-bg-surface, #fff);
  color: var(--fd-text-primary, #1e293b);
  font-size: 12px;
  line-height: 1.45;
  resize: vertical;
  box-sizing: border-box;
}
.fd-template-suggest-list {
  display: flex;
  flex-direction: column;
  max-height: 200px;
  overflow-y: auto;
}
.fd-template-suggest-item {
  width: 100%;
  padding: 5px 8px;
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: var(--fd-text-primary, #1e293b);
  font-size: 12px;
  text-align: left;
  cursor: pointer;
}
.fd-template-suggest-item:hover {
  background: var(--fd-bg-subtle, #f1f5f9);
}
.fd-template-suggest-empty {
  padding: 8px;
  text-align: center;
  color: var(--fd-text-muted, #94a3b8);
  font-size: 12px;
}
</style>
