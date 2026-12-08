<script setup lang="ts">
/** Community Edition placeholder — Rich Doc Editor is available in DeckCore Pro/Enterprise. */
defineProps<{
  pageKey?: string
  pageTitle?: string
  scope?: string
  apiBase?: string
  readOnly?: boolean
  modelValue?: string
}>()
defineEmits<{
  (event: 'update:modelValue', value: string): void
  (event: 'saved'): void
}>()
</script>

<template>
  <div style="padding: 16px; color: var(--fd-text-secondary, #64748b); font-size: 13px;">
    Rich collaborative docs are included in DeckCore Pro / Enterprise.
  </div>
</template>
