<script setup lang="ts">
/** Accessible tabbed navigation with line, pill, and card visual styles powered by Reka Tabs. */
import type { Component } from 'vue'
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui'
import { cn } from './lib/utils'

defineOptions({ name: 'FdTabs' })

/** Tab item descriptor for `FdTabs`. */
export interface FdTabItem {
  value: string | number
  label: string
  disabled?: boolean
  icon?: Component
  badge?: string | number
}

const model = defineModel<string | number>({ default: '' })

const {
  items = [],
  variant = 'line',
  size = 'md',
  listClass = ''
} = defineProps<{
  items?: FdTabItem[]
  variant?: 'line' | 'pill' | 'card'
  size?: 'sm' | 'md'
  listClass?: string
}>()

const emit = defineEmits<{
  change: [value: string | number]
}>()

function handleUpdate(next: string | number) {
  model.value = next
  emit('change', next)
}
</script>

<template>
  <TabsRoot :model-value="model" class="fd-ui-tabs flex flex-col min-w-0" @update:model-value="handleUpdate">
    <TabsList
      :class="cn(
        'box-border flex items-center gap-1 min-w-0 overflow-x-auto overflow-y-hidden',
        variant === 'line' && 'border-0 border-b border-solid border-[var(--fd-border-subtle)] gap-4',
        variant === 'pill' && 'p-1 rounded-[var(--fd-radius-md)] bg-[var(--fd-bg-subtle)] border border-solid border-[var(--fd-border-subtle)] w-fit',
        variant === 'card' && 'gap-1 border-0 border-b border-solid border-[var(--fd-border-default)]',
        listClass
      )"
    >
      <TabsTrigger
        v-for="tab in items"
        :key="String(tab.value)"
        :value="tab.value"
        :disabled="tab.disabled"
        :class="cn(
          'box-border m-0 inline-flex items-center justify-center gap-1.5 whitespace-nowrap font-sans font-medium select-none cursor-pointer transition-[color,background-color,border-color,box-shadow,opacity] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none',
          'border-0 bg-transparent text-[var(--fd-text-secondary)] hover:text-[var(--fd-text-primary)]',
          'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
          'disabled:pointer-events-none disabled:opacity-45',
          size === 'sm' ? 'h-[var(--fd-control-height-sm)] text-[length:var(--fd-font-size-xs)]' : 'h-[var(--fd-control-height)] text-[length:var(--fd-font-size-sm)]',
          variant === 'line' && [
            'px-1 pb-2 pt-1.5 relative border-0 border-b-2 border-solid border-transparent rounded-none',
            'data-[state=active]:border-[var(--fd-primary)] data-[state=active]:text-[var(--accent-foreground)]'
          ],
          variant === 'pill' && [
            'px-2.5 rounded-[var(--fd-radius-sm)]',
            'data-[state=active]:bg-[var(--fd-bg-surface)] data-[state=active]:text-[var(--fd-text-primary)] data-[state=active]:shadow-[var(--fd-shadow-sm)]'
          ],
          variant === 'card' && [
            'px-3 rounded-t-[var(--fd-radius-sm)] border border-solid border-transparent border-b-0',
            'data-[state=active]:bg-[var(--fd-bg-surface)] data-[state=active]:border-[var(--fd-border-default)] data-[state=active]:text-[var(--accent-foreground)]'
          ]
        )"
      >
        <component
          :is="tab.icon"
          v-if="tab.icon"
          :size="14"
          class="shrink-0"
          aria-hidden="true"
        />
        <span>{{ tab.label }}</span>
        <span
          v-if="tab.badge !== undefined && tab.badge !== ''"
          class="inline-flex items-center justify-center min-w-[16px] h-4 px-1 rounded-full bg-[var(--fd-primary-soft)] text-[var(--fd-tag-text)] text-[13px] font-semibold tabular-nums"
        >
          {{ tab.badge }}
        </span>
      </TabsTrigger>
    </TabsList>

    <template v-if="$slots.default">
      <slot />
    </template>
    <template v-else>
      <TabsContent
        v-for="tab in items"
        :key="`panel:${String(tab.value)}`"
        :value="tab.value"
        class="pt-3 focus:outline-none"
      >
        <slot :name="`tab-${String(tab.value)}`" :tab="tab" />
      </TabsContent>
    </template>
  </TabsRoot>
</template>
