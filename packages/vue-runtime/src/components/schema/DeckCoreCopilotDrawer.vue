<script setup lang="ts">
/** Community Edition placeholder — AI Copilot Drawer is available in DeckCore Pro/Enterprise. */
defineProps<{
  open?: boolean
  pageKey?: string
  pageTitle?: string
  rows?: unknown[]
  columns?: unknown[]
  filters?: unknown[] | Record<string, unknown>
  filterValues?: Record<string, unknown>
  summary?: Record<string, unknown> | null
  apiUrl?: string
  defaultIntent?: string
}>()
defineEmits<{
  (event: 'update:open', value: boolean): void
  (event: 'apply-filters', values: Record<string, unknown>): void
}>()
</script>

<template>
  <span v-if="false" />
</template>
