<script setup lang="ts">
/** Stacked notifications with independent action targets and hover/focus timer control. */
import { computed, shallowRef, watch } from 'vue'
import { AlertTriangle, CircleAlert, CircleCheck, Info, Loader2, X } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({ name: 'FdToastViewport' })

/** Notification tone, including persistent asynchronous progress. */
export type FdToastType = 'success' | 'warning' | 'info' | 'error' | 'loading'

/** Public notification content shared with the overlay host. */
export interface FdToastEntry {
  id: string
  type: FdToastType
  message: string
  customClass?: string
  description?: string
  action?: {
    label: string
    onClick: () => void | Promise<void>
  }
  undo?: {
    label?: string
    onUndo: () => void | Promise<void>
  }
  loading?: boolean
}

const {
  toasts = [],
  zIndex = 2600,
  maxVisible = 3
} = defineProps<{
  toasts?: readonly FdToastEntry[]
  zIndex?: number
  maxVisible?: number
}>()

const emit = defineEmits<{
  clickToast: [entry: FdToastEntry]
  dismiss: [id: string]
  pause: [id: string]
  resume: [id: string]
  undo: [entry: FdToastEntry]
  action: [entry: FdToastEntry]
}>()

const hovered = shallowRef(false)
const focused = shallowRef(false)
const pendingActions = shallowRef<readonly string[]>([])
const expanded = computed(() => hovered.value || focused.value)
const visibleLimit = computed(() => Number.isFinite(maxVisible) ? Math.max(1, Math.floor(maxVisible)) : 3)
const visibleToasts = computed(() => expanded.value ? toasts : toasts.slice(-visibleLimit.value))
const hiddenCount = computed(() => Math.max(0, toasts.length - visibleLimit.value))

function setInteraction(kind: 'hover' | 'focus', active: boolean) {
  if (kind === 'hover') hovered.value = active
  else focused.value = active
  for (const item of toasts) {
    if (expanded.value) emit('pause', item.id)
    else emit('resume', item.id)
  }
}

// A new toast can arrive while the viewport is already hovered or focused.
watch(() => toasts, (next) => {
  if (next.length === 0) {
    hovered.value = false
    focused.value = false
    return
  }
  if (!expanded.value) return
  for (const item of next) emit('pause', item.id)
})

function handleFocusOut(event: FocusEvent) {
  if ((event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) return
  setInteraction('focus', false)
}

async function runAction(item: FdToastEntry, kind: 'undo' | 'action') {
  if (pendingActions.value.includes(item.id)) return
  pendingActions.value = [...pendingActions.value, item.id]
  if (kind === 'undo') emit('undo', item)
  else emit('action', item)
  try {
    if (kind === 'undo') await item.undo?.onUndo()
    else await item.action?.onClick()
  } catch {
    // User callbacks own their error reporting; do not leak rejected event promises to Vue.
  } finally {
    pendingActions.value = pendingActions.value.filter((id) => id !== item.id)
    emit('dismiss', item.id)
  }
}

function handleToastClick(item: FdToastEntry) {
  if (window.getSelection()?.toString()) return
  emit('clickToast', item)
}

function iconFor(type: FdToastType) {
  switch (type) {
    case 'loading':
      return Loader2
    case 'success':
      return CircleCheck
    case 'warning':
      return AlertTriangle
    case 'error':
      return CircleAlert
    case 'info':
    default:
      return Info
  }
}

function toneClasses(type: FdToastType): string {
  switch (type) {
    case 'success':
      return 'border-[color-mix(in_srgb,var(--fd-success)_32%,var(--fd-border-subtle))] text-[var(--fd-success-text)]'
    case 'warning':
      return 'border-[color-mix(in_srgb,var(--fd-warning)_32%,var(--fd-border-subtle))] text-[var(--fd-warning-text)]'
    case 'error':
      return 'border-[color-mix(in_srgb,var(--fd-danger)_32%,var(--fd-border-subtle))] text-[var(--fd-danger-text)]'
    case 'info':
    default:
      return 'border-[color-mix(in_srgb,var(--fd-info)_32%,var(--fd-border-subtle))] text-[var(--fd-info-text)]'
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="toasts.length > 0"
      :style="{ zIndex }"
      class="fd-ui-toast-viewport pointer-events-auto fixed top-5 left-1/2 -translate-x-1/2 flex flex-col items-center gap-2 max-w-[calc(100vw-24px)]"
      role="region"
      aria-label="通知提示"
      aria-live="polite"
      @mouseenter="setInteraction('hover', true)"
      @mouseleave="setInteraction('hover', false)"
      @focusin="setInteraction('focus', true)"
      @focusout="handleFocusOut"
    >
      <div
        v-for="item in visibleToasts"
        :key="item.id"
        role="status"
        :data-fd-toast-type="item.type"
        :class="cn(
          'fd-ui-toast pointer-events-auto box-border flex items-center gap-2 min-w-[220px] max-w-[min(480px,calc(100vw-32px))] px-3.5 py-2',
          'bg-[var(--fd-bg-elevated)] font-sans text-[length:var(--fd-font-size-sm)] leading-snug',
          'border border-solid rounded-[var(--fd-radius-lg)] shadow-[var(--fd-shadow-popover)]',
          'cursor-pointer select-none transition-all duration-150 hover:brightness-[0.98]',
          toneClasses(item.type),
          item.customClass
        )"
        @click="handleToastClick(item)"
        @mouseenter="emit('pause', item.id)"
        @mouseleave="!expanded && emit('resume', item.id)"
      >
        <component
          :is="item.loading ? Loader2 : iconFor(item.type)"
          :size="15"
          :class="cn('shrink-0', (item.loading || item.type === 'loading') && 'fd-ui-toast__spinner')"
          aria-hidden="true"
        />
        <div class="min-w-0 flex-1 break-words">
          <span
            class="fd-ui-toast__message cursor-pointer select-text text-[var(--fd-text-primary)]"
            title="点击复制消息"
          >
            {{ item.message }}
          </span>
          <p
            v-if="item.description"
            class="fd-ui-toast__description m-0 mt-1 text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-muted)]"
          >
            {{ item.description }}
          </p>
        </div>
        <button
          v-if="item.undo"
          :disabled="pendingActions.includes(item.id)"
          type="button"
          class="fd-ui-toast__undo rounded-[var(--fd-radius-sm)] border-0 bg-transparent p-1 font-medium text-[var(--fd-primary)] cursor-pointer focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]"
          @click.stop="runAction(item, 'undo')"
        >
          {{ item.undo.label || '撤销' }}
        </button>
        <button
          v-if="item.action"
          :disabled="pendingActions.includes(item.id)"
          type="button"
          class="fd-ui-toast__action rounded-[var(--fd-radius-sm)] border-0 bg-transparent p-1 font-medium text-[var(--fd-primary)] cursor-pointer focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]"
          @click.stop="runAction(item, 'action')"
        >
          {{ item.action.label }}
        </button>
        <button
          type="button"
          aria-label="关闭提示"
          class="box-border m-0 p-0.5 inline-flex shrink-0 items-center justify-center rounded-full border-0 bg-transparent text-[var(--fd-text-muted)] hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)] cursor-pointer"
          @click.stop="emit('dismiss', item.id)"
        >
          <X :size="13" aria-hidden="true" />
        </button>
      </div>
      <button
        v-if="hiddenCount > 0"
        type="button"
        class="fd-ui-toast__stack-preview pointer-events-auto px-4 py-1 rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] bg-[var(--fd-bg-elevated)] text-[var(--fd-text-muted)] text-[length:var(--fd-font-size-xs)] shadow-[var(--fd-shadow-sm)] cursor-pointer"
        :aria-label="expanded ? `共 ${toasts.length} 条通知` : `展开另外 ${hiddenCount} 条通知`"
        :aria-expanded="expanded"
        @click.stop="setInteraction('focus', true)"
      >
        {{ expanded ? `共 ${toasts.length} 条通知` : `另外 ${hiddenCount} 条通知` }}
      </button>
    </div>
  </Teleport>
</template>

<style scoped>
.fd-ui-toast__spinner {
  animation: fd-toast-spin 0.9s linear infinite;
}

@keyframes fd-toast-spin {
  to {
    transform: rotate(360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .fd-ui-toast__spinner {
    animation: none;
  }
}
</style>
