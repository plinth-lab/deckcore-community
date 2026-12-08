<script setup lang="ts">
/** Two accessible, keyboard-resizable panels backed by Reka's persistence and bounds. */
import { SplitterGroup, SplitterPanel, SplitterResizeHandle } from 'reka-ui'
import { GripHorizontal, GripVertical } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({ name: 'FdSplitPane' })

const {
  direction = 'horizontal',
  defaultSizes = [38, 62],
  minSizes = [18, 22],
  maxSizes = [80, 82],
  collapsible = false,
  autoSaveId,
  disabled = false,
  class: extraClass = ''
} = defineProps<{
  direction?: 'horizontal' | 'vertical'
  defaultSizes?: [number, number]
  minSizes?: [number, number]
  maxSizes?: [number, number]
  collapsible?: boolean
  autoSaveId?: string
  disabled?: boolean
  class?: string
}>()

const emit = defineEmits<{
  layout: [sizes: number[]]
}>()
</script>

<template>
  <SplitterGroup
    :direction="direction"
    :auto-save-id="autoSaveId"
    :class="cn('fd-ui-split-pane min-h-0 min-w-0 h-full w-full', extraClass)"
    @layout="emit('layout', [...$event])"
  >
    <SplitterPanel
      :default-size="defaultSizes[0]"
      :min-size="minSizes[0]"
      :max-size="maxSizes[0]"
      :collapsible="collapsible"
      :order="0"
      class="min-h-0 min-w-0 overflow-auto"
    >
      <slot name="first">
        <slot name="left" />
      </slot>
    </SplitterPanel>
    <SplitterResizeHandle
      :disabled="disabled"
      aria-label="调整面板大小"
      :class="cn(
        'fd-ui-split-pane__handle relative flex shrink-0 items-center justify-center outline-none',
        'text-[var(--fd-text-muted)] transition-colors hover:text-[var(--fd-primary)] focus-visible:text-[var(--fd-primary)]',
        'focus-visible:shadow-[var(--fd-focus-ring)] data-[state=drag]:text-[var(--fd-primary)]',
        direction === 'horizontal' ? 'w-3 cursor-col-resize' : 'h-3 cursor-row-resize',
        disabled && 'pointer-events-none opacity-45'
      )"
    >
      <span
        aria-hidden="true"
        :class="direction === 'horizontal' ? 'fd-ui-split-pane__line w-px h-full' : 'fd-ui-split-pane__line h-px w-full'"
      />
      <component
        :is="direction === 'horizontal' ? GripVertical : GripHorizontal"
        :size="14"
        aria-hidden="true"
        class="absolute bg-[var(--fd-bg-surface)]"
      />
    </SplitterResizeHandle>
    <SplitterPanel
      :default-size="defaultSizes[1]"
      :min-size="minSizes[1]"
      :max-size="maxSizes[1]"
      :collapsible="collapsible"
      :order="1"
      class="min-h-0 min-w-0 overflow-auto"
    >
      <slot name="second">
        <slot name="right" />
      </slot>
    </SplitterPanel>
  </SplitterGroup>
</template>

<style scoped>
.fd-ui-split-pane__line {
  background: var(--fd-border-default);
  transition: background 150ms ease;
}

.fd-ui-split-pane__handle:hover .fd-ui-split-pane__line,
.fd-ui-split-pane__handle:active .fd-ui-split-pane__line,
.fd-ui-split-pane__handle:focus-visible .fd-ui-split-pane__line,
.fd-ui-split-pane__handle[data-state='drag'] .fd-ui-split-pane__line {
  background: var(--fd-primary);
}
</style>
