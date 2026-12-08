<script setup lang="ts">
/** Shared confirmation and alert dialog with selectable click-to-copy messages. */
import { computed, shallowRef, watch } from 'vue'
import {
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogOverlay,
  AlertDialogPortal,
  AlertDialogRoot,
  AlertDialogTitle,
  VisuallyHidden
} from 'reka-ui'
import { AlertTriangle, CircleAlert, CircleCheck, HelpCircle, Info } from 'lucide-vue-next'
import { copyTextOffline } from './lib/clipboard'
import { cn } from './lib/utils'

defineOptions({ name: 'FdConfirm' })

export type FdConfirmTone = 'question' | 'info' | 'success' | 'warning' | 'error'
export type FdConfirmMode = 'confirm' | 'alert'

const open = defineModel<boolean>('open', { default: false })

const {
  mode = 'confirm',
  tone = 'question',
  title = '',
  message = '',
  confirmText = '确定',
  cancelText = '取消',
  danger = false,
  closeOnEscape = true,
  zIndex = 2400,
  to = 'body',
  containerClass = '',
  contentClass = ''
} = defineProps<{
  mode?: FdConfirmMode
  tone?: FdConfirmTone
  title?: string
  message?: string
  confirmText?: string
  cancelText?: string
  danger?: boolean
  closeOnEscape?: boolean
  zIndex?: number
  to?: string | HTMLElement
  containerClass?: string
  contentClass?: string
}>()

const emit = defineEmits<{
  confirm: []
  cancel: []
}>()

const copyStatus = shallowRef('')
let settled = false

async function copyMessage() {
  // Keep manual text selection intact; a selection click must not replace it.
  if (window.getSelection()?.toString()) return
  copyStatus.value = await copyTextOffline(message) ? '已复制' : '复制失败，请手动复制'
}

watch(
  () => open.value,
  (isOpen) => {
    if (isOpen) {
      settled = false
      copyStatus.value = ''
    } else if (!settled) {
      settled = true
      emit('cancel')
    }
  }
)

const toneMeta = computed(() => {
  switch (tone) {
    case 'success':
      return {
        icon: CircleCheck,
        badgeClass: 'bg-[var(--fd-success-soft)] text-[var(--fd-success-text)]',
        titleClass: 'text-[var(--fd-text-primary)]'
      }
    case 'warning':
      return {
        icon: AlertTriangle,
        badgeClass: 'bg-[var(--fd-warning-soft)] text-[var(--fd-warning-text)]',
        titleClass: 'text-[var(--fd-text-primary)]'
      }
    case 'error':
      return {
        icon: CircleAlert,
        badgeClass: 'bg-[var(--fd-danger-soft)] text-[var(--fd-danger-text)]',
        titleClass: 'text-[var(--fd-danger-text)]'
      }
    case 'info':
      return {
        icon: Info,
        badgeClass: 'bg-[var(--fd-info-soft)] text-[var(--fd-info-text)]',
        titleClass: 'text-[var(--fd-text-primary)]'
      }
    case 'question':
    default:
      return {
        icon: HelpCircle,
        badgeClass: 'bg-[var(--fd-primary-soft)] text-[var(--accent-foreground)]',
        titleClass: 'text-[var(--fd-text-primary)]'
      }
  }
})

const isDangerAction = computed(() => danger || tone === 'error')

function settle(outcome: 'confirm' | 'cancel') {
  if (settled) return
  settled = true
  open.value = false
  if (outcome === 'confirm') {
    emit('confirm')
  } else {
    emit('cancel')
  }
}

function handleConfirm() {
  settle('confirm')
}

function handleCancel() {
  settle('cancel')
}

function handleUpdateOpen(next: boolean) {
  open.value = next
  if (!next) {
    settle('cancel')
  }
}

function handleEscapeKeyDown(event: KeyboardEvent) {
  if (!closeOnEscape) {
    event.preventDefault()
  }
}
</script>

<template>
  <AlertDialogRoot :open="open" @update:open="handleUpdateOpen">
    <AlertDialogPortal :to="to">
      <AlertDialogOverlay
        :style="{ zIndex }"
        :class="cn(
          'fd-ui-confirm-overlay fixed inset-0 bg-[var(--fd-bg-overlay)] backdrop-blur-[1px]',
          containerClass
        )"
      />
      <AlertDialogContent
        :style="{ zIndex }"
        :class="cn(
          'fd-ui-confirm-content fixed inset-0 m-auto h-fit max-h-[min(86vh,calc(100vh-32px))]',
          'box-border flex flex-col w-[min(430px,calc(100vw-32px))] overflow-hidden p-5',
          'bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] font-sans',
          'border border-solid border-[var(--fd-border-subtle)] rounded-[var(--fd-radius-lg)] shadow-[var(--fd-shadow-dialog)]',
          'focus:outline-none',
          contentClass
        )"
        @escape-key-down="handleEscapeKeyDown"
      >
        <div class="flex min-h-0 flex-1 items-stretch gap-3 overflow-hidden">
          <span
            :class="cn(
              'mt-0.5 inline-flex h-9 w-9 shrink-0 self-start items-center justify-center rounded-full',
              toneMeta.badgeClass
            )"
            aria-hidden="true"
          >
            <component :is="toneMeta.icon" :size="18" />
          </span>

          <div class="flex min-h-0 flex-1 flex-col overflow-hidden">
            <AlertDialogTitle
              v-if="title"
              :class="cn('m-0 shrink-0 text-[15px] font-semibold leading-snug', toneMeta.titleClass)"
            >
              {{ title }}
            </AlertDialogTitle>
            <VisuallyHidden v-else>
              <AlertDialogTitle>提示</AlertDialogTitle>
            </VisuallyHidden>

            <div
              v-if="message"
              data-fd-confirm-body
              class="min-h-0 flex-1 overflow-y-auto rounded pr-1 cursor-pointer select-text hover:bg-[var(--fd-bg-subtle)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--fd-primary)]"
              title="点击复制消息"
              role="button"
              tabindex="0"
              @click="copyMessage"
              @keydown.enter.prevent="copyMessage"
              @keydown.space.prevent="copyMessage"
            >
              <AlertDialogDescription
                :class="cn(
                  'mb-0 text-[length:var(--fd-font-size-sm)] leading-relaxed text-[var(--fd-text-secondary)] whitespace-pre-wrap break-words',
                  title ? 'mt-1.5' : 'mt-0.5'
                )"
              >
                {{ message }}
              </AlertDialogDescription>
              <span
                role="status"
                class="text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-secondary)]"
              >
                {{ copyStatus }}
              </span>
            </div>
            <VisuallyHidden v-else>
              <AlertDialogDescription>{{ title || '确认操作' }}</AlertDialogDescription>
            </VisuallyHidden>
          </div>
        </div>

        <div class="mt-5 flex shrink-0 items-center justify-end gap-2">
          <AlertDialogCancel
            v-if="mode === 'confirm'"
            :class="cn(
              'box-border m-0 h-[var(--fd-control-height)] min-w-[76px] px-3.5 inline-flex items-center justify-center',
              'font-sans text-[length:var(--fd-font-size-sm)] font-medium leading-none rounded-[var(--fd-radius-md)]',
              'bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] border border-solid border-[var(--fd-border-default)]',
              'hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)] cursor-pointer',
              'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]'
            )"
            @click="handleCancel"
          >
            {{ cancelText }}
          </AlertDialogCancel>
          <button
            type="button"
            :class="cn(
              'box-border m-0 h-[var(--fd-control-height)] min-w-[76px] px-3.5 inline-flex items-center justify-center',
              'font-sans text-[length:var(--fd-font-size-sm)] font-medium leading-none rounded-[var(--fd-radius-md)]',
              'border border-solid border-transparent cursor-pointer',
              'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
              isDangerAction
                ? 'bg-[var(--fd-danger)] text-[var(--fd-danger-foreground)] hover:bg-[var(--fd-danger-hover)] active:bg-[var(--fd-danger-active)]'
                : 'bg-[var(--fd-primary)] text-[var(--fd-primary-foreground)] hover:bg-[var(--fd-primary-hover)] active:bg-[var(--fd-primary-active)]'
            )"
            @click="handleConfirm"
          >
            {{ confirmText }}
          </button>
        </div>
      </AlertDialogContent>
    </AlertDialogPortal>
  </AlertDialogRoot>
</template>
