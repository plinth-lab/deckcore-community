<script setup lang="ts">
/** Empty content guidance with optional illustration, descriptive copy and a primary action. */
import type { Component } from 'vue'
import { Inbox } from 'lucide-vue-next'
import FdButton from './FdButton.vue'
import { cn } from './lib/utils'

defineOptions({ name: 'FdEmptyState' })

const {
  title = '暂无数据',
  description,
  icon = Inbox,
  size = 'md',
  actionLabel,
  actionVariant = 'default'
} = defineProps<{
  title?: string
  description?: string
  icon?: Component
  size?: 'sm' | 'md' | 'lg'
  actionLabel?: string
  actionVariant?: 'default' | 'primary'
}>()

// Slots replace the matching surface, allowing consumer artwork and richer calls to action.
const emit = defineEmits<{
  action: []
}>()
</script>

<template>
  <div
    :class="cn(
      'fd-ui-empty-state flex flex-col items-center justify-center text-center font-sans',
      size === 'sm' ? 'gap-2 px-4 py-6' : size === 'lg' ? 'gap-4 px-8 py-16' : 'gap-3 px-6 py-10'
    )"
  >
    <div
      :class="cn(
        'inline-flex items-center justify-center rounded-full bg-[var(--fd-bg-subtle)] text-[var(--fd-text-muted)]',
        size === 'sm' ? 'w-10 h-10' : size === 'lg' ? 'w-20 h-20' : 'w-14 h-14'
      )"
    >
      <slot name="icon">
        <component
          :is="icon"
          :size="size === 'sm' ? 20 : size === 'lg' ? 36 : 26"
          aria-hidden="true"
        />
      </slot>
    </div>
    <div class="max-w-md">
      <div
        :class="cn(
          'font-medium text-[var(--fd-text-primary)]',
          size === 'lg' ? 'text-[length:var(--fd-font-size-lg)]' : 'text-[length:var(--fd-font-size-sm)]'
        )"
      >
        <slot name="title">{{ title }}</slot>
      </div>
      <div
        v-if="description || $slots.description"
        class="mt-1.5 text-[length:var(--fd-font-size-sm)] leading-relaxed text-[var(--fd-text-muted)]"
      >
        <slot name="description">{{ description }}</slot>
      </div>
    </div>
    <div v-if="actionLabel || $slots.actions || $slots.default" class="mt-1 flex flex-wrap justify-center gap-2">
      <slot name="actions">
        <slot>
          <FdButton :variant="actionVariant" @click="emit('action')">
            {{ actionLabel }}
          </FdButton>
        </slot>
      </slot>
    </div>
  </div>
</template>
