<script setup lang="ts">
import { computed, type Component } from 'vue'
import { cn } from './lib/utils'

defineOptions({ name: 'FdIcon' })

const SIZE_MAP = {
  xs: 12,
  sm: 14,
  md: 16,
  lg: 20
} as const

const {
  icon,
  size = 'sm',
  spin = false,
  class: className = ''
} = defineProps<{
  icon: Component
  size?: keyof typeof SIZE_MAP | number
  spin?: boolean
  class?: string
}>()

const pixelSize = computed(() => (typeof size === 'number' ? size : SIZE_MAP[size]))
</script>

<template>
  <component
    :is="icon"
    :size="pixelSize"
    :class="cn('inline-block shrink-0 align-middle', spin && 'animate-spin', className)"
    aria-hidden="true"
  />
</template>
