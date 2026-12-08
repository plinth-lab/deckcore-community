<script setup lang="ts">
/** Accessible dropdown action menu built on Reka DropdownMenu primitives and semantic overlay z-index stacking. */
import type { Component } from 'vue'
import {
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuPortal,
  DropdownMenuRoot,
  DropdownMenuSeparator,
  DropdownMenuTrigger
} from 'reka-ui'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({ name: 'FdDropdown' })

/** Menu entry metadata shared across `FdDropdown` and `FdContextMenu`. */
export interface FdMenuOption {
  key: string
  label?: string
  icon?: Component
  disabled?: boolean
  danger?: boolean
  divided?: boolean
  type?: 'item' | 'separator' | 'label'
}

const open = defineModel<boolean>('open', { default: false })

const {
  items = [],
  side = 'bottom',
  align = 'end',
  sideOffset = 6,
  to,
  contentClass = ''
} = defineProps<{
  items?: FdMenuOption[]
  side?: 'top' | 'right' | 'bottom' | 'left'
  align?: 'start' | 'center' | 'end'
  sideOffset?: number
  to?: string | HTMLElement
  contentClass?: string
}>()

const emit = defineEmits<{
  select: [key: string, item: FdMenuOption]
}>()

const { portalTarget, zIndex } = useFdOverlayLayer('dropdown', () => to)

function handleSelect(item: FdMenuOption) {
  if (item.disabled) return
  emit('select', item.key, item)
}
</script>

<template>
  <DropdownMenuRoot v-model:open="open">
    <DropdownMenuTrigger as-child>
      <slot name="trigger">
        <slot />
      </slot>
    </DropdownMenuTrigger>
    <DropdownMenuPortal :to="portalTarget">
      <DropdownMenuContent
        :side="side"
        :align="align"
        :side-offset="sideOffset"
        :collision-padding="8"
        :style="{ zIndex }"
        :class="cn(
          'fd-ui-dropdown-content box-border min-w-[152px] p-1',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)] font-sans text-[length:var(--fd-font-size-sm)]',
          'border border-solid border-[var(--fd-border-subtle)] rounded-[var(--fd-radius-md)] shadow-[var(--fd-shadow-popover)]',
          'focus:outline-none',
          contentClass
        )"
      >
        <slot name="content">
          <template v-for="(item, idx) in items" :key="item.key || idx">
            <DropdownMenuSeparator
              v-if="item.divided || item.type === 'separator'"
              class="my-1 h-px bg-[var(--fd-border-subtle)]"
            />
            <DropdownMenuLabel
              v-if="item.type === 'label'"
              class="px-2 py-1 text-[length:var(--fd-font-size-xs)] font-medium text-[var(--fd-text-muted)]"
            >
              {{ item.label }}
            </DropdownMenuLabel>
            <DropdownMenuItem
              v-else-if="item.type !== 'separator'"
              :disabled="item.disabled"
              :class="cn(
                'box-border flex items-center gap-2 px-2.5 py-1.5 rounded-[var(--fd-radius-sm)]',
                'outline-none select-none cursor-pointer transition-colors duration-100',
                'data-[disabled]:pointer-events-none data-[disabled]:opacity-45',
                item.danger
                  ? 'text-[var(--fd-danger-text)] data-[highlighted]:bg-[var(--fd-danger-soft)]'
                  : 'text-[var(--fd-text-primary)] data-[highlighted]:bg-[var(--fd-primary-soft)] data-[highlighted]:text-[var(--accent-foreground)]'
              )"
              @select="handleSelect(item)"
            >
              <component
                :is="item.icon"
                v-if="item.icon"
                :size="14"
                class="shrink-0 opacity-85"
                aria-hidden="true"
              />
              <span class="truncate">{{ item.label }}</span>
            </DropdownMenuItem>
          </template>
        </slot>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>
