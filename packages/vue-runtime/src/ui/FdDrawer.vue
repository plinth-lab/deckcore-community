<script setup lang="ts">
import { computed, useAttrs, useTemplateRef } from 'vue'
import {
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogOverlay,
  DialogPortal,
  DialogRoot,
  DialogTitle,
  DialogTrigger,
  VisuallyHidden
} from 'reka-ui'
import { X } from 'lucide-vue-next'
import { useProvideFdModalLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdDrawer',
  inheritAttrs: false
})

const open = defineModel<boolean>('open', { default: false })

const {
  title = '',
  description = '',
  side = 'right',
  size = '460px',
  closeOnClickOutside = true,
  closeOnEscape = true,
  showClose = true,
  to = 'body',
  overlayClass = '',
  contentClass = ''
} = defineProps<{
  title?: string
  description?: string
  side?: 'right' | 'left' | 'top' | 'bottom'
  size?: string | number
  closeOnClickOutside?: boolean
  closeOnEscape?: boolean
  showClose?: boolean
  to?: string | HTMLElement
  overlayClass?: string
  contentClass?: string
}>()

const emit = defineEmits<{
  close: []
}>()

const attrs = useAttrs()
const portalHost = useTemplateRef<HTMLElement>('portalHost')
const portalHostRef = computed(() => portalHost.value ?? undefined)
const { modalZIndex } = useProvideFdModalLayer(() => open.value, portalHostRef)

const passthroughAttrs = computed(() => {
  const { class: _class, style: _style, ...rest } = attrs
  return rest
})

const resolvedSize = computed(() => (typeof size === 'number' ? `${size}px` : size))

const sizeStyle = computed(() => {
  const dimension = side === 'left' || side === 'right'
    ? { width: resolvedSize.value, maxWidth: 'calc(100vw - 24px)' }
    : { height: resolvedSize.value, maxHeight: 'calc(100vh - 24px)' }
  return [
    { ...dimension, zIndex: modalZIndex.value },
    attrs.style as Record<string, string> | string | undefined
  ]
})

const sidePositionClass = computed(() => {
  switch (side) {
    case 'left':
      return 'top-0 bottom-0 left-0 border-0 border-r'
    case 'top':
      return 'top-0 left-0 right-0 border-0 border-b'
    case 'bottom':
      return 'bottom-0 left-0 right-0 border-0 border-t'
    case 'right':
    default:
      return 'top-0 bottom-0 right-0 border-0 border-l'
  }
})

function handleUpdateOpen(next: boolean) {
  open.value = next
  if (!next) {
    emit('close')
  }
}

function onInteractOutside(event: Event) {
  if (!closeOnClickOutside) {
    event.preventDefault()
  }
}

function onEscapeKeyDown(event: KeyboardEvent) {
  if (!closeOnEscape) {
    event.preventDefault()
  }
}
</script>

<template>
  <DialogRoot :open="open" @update:open="handleUpdateOpen">
    <DialogTrigger v-if="$slots.trigger" as-child>
      <slot name="trigger" />
    </DialogTrigger>
    <DialogPortal :to="to">
      <DialogOverlay
        :style="{ zIndex: modalZIndex }"
        :class="cn(
          'fd-ui-drawer-overlay fixed inset-0 bg-[var(--fd-bg-overlay)] backdrop-blur-[1px]',
          overlayClass
        )"
      />
      <DialogContent
        v-bind="passthroughAttrs"
        :style="sizeStyle"
        :class="cn(
          'fd-ui-drawer-content fixed box-border flex flex-col',
          'bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] font-sans',
          'border-solid border-[var(--fd-border-subtle)] shadow-[var(--fd-shadow-dialog)] focus:outline-none',
          sidePositionClass,
          contentClass,
          attrs.class as string | undefined
        )"
        @pointer-down-outside="onInteractOutside"
        @interact-outside="onInteractOutside"
        @escape-key-down="onEscapeKeyDown"
      >
        <div class="flex min-h-0 flex-1 flex-col overflow-hidden">
          <div
            v-if="title || $slots.header || showClose"
            class="fd-ui-drawer-header flex shrink-0 items-start justify-between gap-3 px-[var(--fd-dialog-padding)] py-3 border-0 border-b border-solid border-[var(--fd-border-subtle)]"
          >
            <div class="min-w-0 flex-1">
              <template v-if="$slots.header">
                <VisuallyHidden>
                  <DialogTitle>{{ title || '抽屉' }}</DialogTitle>
                  <DialogDescription>{{ description || title || '抽屉内容' }}</DialogDescription>
                </VisuallyHidden>
                <slot name="header" :title="title" :description="description" />
              </template>
              <template v-else>
                <DialogTitle v-if="title" class="m-0 text-[length:var(--fd-font-size-md)] font-semibold leading-snug text-[var(--fd-text-primary)]">
                  {{ title }}
                </DialogTitle>
                <VisuallyHidden v-else>
                  <DialogTitle>抽屉</DialogTitle>
                </VisuallyHidden>
                <DialogDescription v-if="description" class="mt-1 mb-0 text-[length:var(--fd-font-size-xs)] leading-normal text-[var(--fd-text-muted)]">
                  {{ description }}
                </DialogDescription>
                <VisuallyHidden v-else>
                  <DialogDescription>{{ title || '抽屉内容' }}</DialogDescription>
                </VisuallyHidden>
              </template>
            </div>
            <DialogClose
              v-if="showClose"
              aria-label="关闭"
              class="box-border m-0 p-1 inline-flex shrink-0 items-center justify-center rounded-[var(--fd-radius-sm)] border-0 bg-transparent text-[var(--fd-text-muted)] hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)] cursor-pointer focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]"
            >
              <X :size="15" aria-hidden="true" />
            </DialogClose>
          </div>
          <template v-else>
            <VisuallyHidden>
              <DialogTitle>抽屉</DialogTitle>
              <DialogDescription>抽屉内容</DialogDescription>
            </VisuallyHidden>
          </template>

          <div class="min-h-0 flex-1 overflow-auto p-[var(--fd-dialog-padding)] text-[length:var(--fd-font-size-sm)]">
            <slot />
          </div>

          <div
            v-if="$slots.footer"
            class="fd-ui-drawer-footer flex shrink-0 items-center justify-end gap-2 px-[var(--fd-dialog-padding)] py-2.5 bg-[var(--fd-bg-subtle)] border-0 border-t border-solid border-[var(--fd-border-subtle)]"
          >
            <slot name="footer" />
          </div>
        </div>
        <div ref="portalHost" class="fd-ui-overlay-portal" />
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
