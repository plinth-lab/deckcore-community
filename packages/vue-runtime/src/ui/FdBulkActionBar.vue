<script setup lang="ts">
/** Contextual selection actions with a sticky, keyboard-accessible surface. */
import type { Component } from 'vue'
import { CheckSquare, X } from 'lucide-vue-next'
import FdButton from './FdButton.vue'
import FdTag from './FdTag.vue'
import { cn } from './lib/utils'

defineOptions({ name: 'FdBulkActionBar' })

/** An action available for the current selection. */
export interface FdBulkActionItem {
  key: string
  label: string
  variant?: 'default' | 'primary' | 'danger' | 'secondary' | 'ghost'
  icon?: Component
  disabled?: boolean
  loading?: boolean
}

const {
  selectedCount,
  actions = [],
  unitLabel = '项',
  sticky = true,
  clearText = '取消选择',
  showWhenEmpty = false
} = defineProps<{
  selectedCount: number
  actions?: readonly FdBulkActionItem[]
  unitLabel?: string
  sticky?: boolean
  clearText?: string
  showWhenEmpty?: boolean
}>()

const emit = defineEmits<{
  action: [key: string]
  clear: []
}>()
</script>

<template>
  <Transition name="fd-bulk-action">
    <div
      v-if="selectedCount > 0 || showWhenEmpty"
      role="toolbar"
      aria-label="批量操作"
      :class="cn(
        'fd-ui-bulk-action-bar flex flex-wrap items-center gap-3 p-3 font-sans',
        'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)]',
        'border border-solid border-[var(--fd-border-default)] rounded-[var(--fd-radius-lg)] shadow-[var(--fd-shadow-dialog)]',
        sticky && 'sticky bottom-4 z-[var(--fd-z-sticky)]'
      )"
    >
      <CheckSquare :size="17" class="text-[var(--fd-primary)]" aria-hidden="true" />
      <span class="inline-flex items-center gap-1.5 text-[length:var(--fd-font-size-sm)]" aria-live="polite">
        已选择
        <FdTag variant="primary">{{ Math.max(0, selectedCount) }}</FdTag>
        {{ unitLabel }}
      </span>
      <div class="flex flex-1 flex-wrap items-center gap-2">
        <FdButton
          v-for="item in actions"
          :key="item.key"
          :variant="item.variant ?? 'default'"
          :disabled="item.disabled"
          :loading="item.loading"
          @click="emit('action', item.key)"
        >
          <component
            :is="item.icon"
            v-if="item.icon"
            :size="14"
            aria-hidden="true"
          />
          {{ item.label }}
        </FdButton>
        <slot />
      </div>
      <FdButton variant="ghost" @click="emit('clear')">
        <X :size="14" aria-hidden="true" />
        {{ clearText }}
      </FdButton>
    </div>
  </Transition>
</template>

<style scoped>
.fd-bulk-action-enter-active,
.fd-bulk-action-leave-active {
  transition: opacity 160ms ease, transform 160ms ease;
}

.fd-bulk-action-enter-from,
.fd-bulk-action-leave-to {
  opacity: 0;
  transform: translateY(8px);
}

@media (prefers-reduced-motion: reduce) {
  .fd-bulk-action-enter-active,
  .fd-bulk-action-leave-active {
    transition: none;
  }
}
</style>
