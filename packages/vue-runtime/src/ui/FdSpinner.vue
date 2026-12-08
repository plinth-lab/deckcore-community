<script setup lang="ts">
import { computed, useId } from 'vue'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdSpinner'
})

const {
  size = 'md',
  class: extraClass = ''
} = defineProps<{
  size?: 'xs' | 'sm' | 'md' | 'lg'
  class?: string
}>()

const gradId = `fd-spin-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`

const pixelSize = computed(() => {
  if (size === 'xs') return 13
  if (size === 'sm') return 15
  if (size === 'lg') return 28
  return 20
})

const strokeWidth = computed(() => {
  if (size === 'xs' || size === 'sm') return 2.4
  if (size === 'lg') return 2.2
  return 2.3
})
</script>

<template>
  <svg
    :width="pixelSize"
    :height="pixelSize"
    viewBox="0 0 24 24"
    fill="none"
    aria-hidden="true"
    :class="cn('fd-ui-spinner shrink-0', extraClass)"
  >
    <defs>
      <linearGradient :id="gradId" x1="0%" y1="0%" x2="100%" y2="100%">
        <stop offset="0%" stop-color="currentColor" stop-opacity="1" />
        <stop offset="65%" stop-color="currentColor" stop-opacity="0.45" />
        <stop offset="100%" stop-color="currentColor" stop-opacity="0.06" />
      </linearGradient>
    </defs>
    <!-- Subtle ambient track ring -->
    <circle
      cx="12"
      cy="12"
      r="9"
      stroke="currentColor"
      :stroke-width="strokeWidth"
      stroke-opacity="0.16"
    />
    <!-- Tapered luminous arc -->
    <path
      d="M12 3a9 9 0 0 1 8.485 6"
      :stroke="`url(#${gradId})`"
      :stroke-width="strokeWidth"
      stroke-linecap="round"
    />
    <!-- Leading bright dot for crisp tactile polish -->
    <circle
      cx="12"
      cy="3"
      :r="strokeWidth / 2"
      fill="currentColor"
    />
  </svg>
</template>

<style scoped>
.fd-ui-spinner {
  display: inline-block;
  animation: fd-spinner-orbit 0.78s cubic-bezier(0.45, 0.05, 0.55, 0.95) infinite;
  transform-origin: center;
}

@keyframes fd-spinner-orbit {
  0% {
    transform: rotate(0deg);
  }
  100% {
    transform: rotate(360deg);
  }
}
</style>
