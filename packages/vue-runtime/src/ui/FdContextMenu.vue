<script setup lang="ts">
/** Accessible right-click context menu layered safely over active dialogs and virtual grids. */
import {
  ContextMenuContent,
  ContextMenuItem,
  ContextMenuLabel,
  ContextMenuPortal,
  ContextMenuRoot,
  ContextMenuSeparator,
  ContextMenuTrigger
} from 'reka-ui'
import type { FdMenuOption } from './FdDropdown.vue'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({ name: 'FdContextMenu' })

const {
  items = [],
  disabled = false,
  to,
  contentClass = ''
} = defineProps<{
  items?: FdMenuOption[]
  disabled?: boolean
  to?: string | HTMLElement
  contentClass?: string
}>()

const emit = defineEmits<{
  select: [key: string, item: FdMenuOption]
}>()

const { portalTarget, zIndex } = useFdOverlayLayer('contextMenu', () => to)

function handleSelect(item: FdMenuOption) {
  if (item.disabled) return
  emit('select', item.key, item)
}
</script>

<template>
  <ContextMenuRoot>
    <ContextMenuTrigger :disabled="disabled" as-child>
      <slot />
    </ContextMenuTrigger>
    <ContextMenuPortal :to="portalTarget">
      <ContextMenuContent
        :collision-padding="8"
        :style="{ zIndex }"
        :class="cn(
          'fd-ui-context-menu-content box-border min-w-[160px] p-1',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)] font-sans text-[length:var(--fd-font-size-sm)]',
          'border border-solid border-[var(--fd-border-subtle)] rounded-[var(--fd-radius-md)] shadow-[var(--fd-shadow-popover)]',
          'focus:outline-none',
          contentClass
        )"
      >
        <slot name="content">
          <template v-for="(item, idx) in items" :key="item.key || idx">
            <ContextMenuSeparator
              v-if="item.divided || item.type === 'separator'"
              class="my-1 h-px bg-[var(--fd-border-subtle)]"
            />
            <ContextMenuLabel
              v-if="item.type === 'label'"
              class="px-2 py-1 text-[length:var(--fd-font-size-xs)] font-medium text-[var(--fd-text-muted)]"
            >
              {{ item.label }}
            </ContextMenuLabel>
            <ContextMenuItem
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
            </ContextMenuItem>
          </template>
        </slot>
      </ContextMenuContent>
    </ContextMenuPortal>
  </ContextMenuRoot>
</template>
