<template>
  <DeckCoreWindowModal
    v-if="!embedded"
    :model-value="modelValue"
    :title="title"
    :width="modalWidth"
    height="82vh"
    :close-on-click-modal="closeOnClickModal"
    :close-on-press-escape="closeOnPressEscape"
    :box-class="$attrs.class as any"
    @opened="$emit('opened')"
    @update:model-value="$emit('update:modelValue', $event)"
  >
    <template v-if="$slots.footer" #actions>
      <slot name="footer" />
    </template>
    <slot />
  </DeckCoreWindowModal>
  <div v-else class="fd-form-embedded">
    <div v-if="$slots.footer" class="fd-form-embedded__top-actions">
      <slot name="footer" />
    </div>
    <slot />
  </div>
</template>

<script setup lang="ts">
/* The shell fixes dialog height/scroll/button placement so each field adapter can stay layout-agnostic. */
import { computed, useAttrs } from 'vue'
import DeckCoreWindowModal from '../layout/DeckCoreWindowModal.vue'

defineOptions({
  name: 'DeckCoreFormShell',
  inheritAttrs: false
})

const attrs = useAttrs()

withDefaults(defineProps<{
  embedded?: boolean
  modelValue?: boolean
  title?: string
  closeOnClickModal?: boolean
  closeOnPressEscape?: boolean
}>(), {
  embedded: false,
  modelValue: false,
  title: '',
  closeOnClickModal: false,
  closeOnPressEscape: true
})

defineEmits<{
  (event: 'opened'): void
  (event: 'update:modelValue', value: boolean): void
}>()

const modalWidth = computed(() => {
  const w = attrs.width
  return typeof w === 'number' || typeof w === 'string' ? w : 760
})
</script>

<style scoped>
.fd-form-embedded {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
}

.fd-form-embedded__top-actions {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 5px 14px;
  border-bottom: 1px solid #e5e7eb;
  background: #ffffff;
  box-shadow: 0 4px 10px -2px rgba(15, 23, 42, 0.08);
  flex-shrink: 0;
}

.fd-form-embedded__top-actions :deep(.fd-form-dialog__footer) {
  padding: 0 !important;
  margin: 0 !important;
  border: none !important;
  background: transparent !important;
  box-shadow: none !important;
}
</style>
