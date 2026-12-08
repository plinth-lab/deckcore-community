<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue'
import {
  PopoverArrow,
  PopoverContent,
  PopoverPortal,
  PopoverRoot,
  PopoverTrigger
} from 'reka-ui'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({ name: 'FdPopover' })

const openProp = defineModel<boolean | undefined>('open', { default: undefined })

const {
  side = 'bottom',
  align = 'center',
  sideOffset = 6,
  showArrow = false,
  width,
  modal = false,
  disabled = false,
  to,
  contentClass = ''
} = defineProps<{
  side?: 'top' | 'right' | 'bottom' | 'left'
  align?: 'start' | 'center' | 'end'
  sideOffset?: number
  showArrow?: boolean
  width?: string | number
  modal?: boolean
  disabled?: boolean
  to?: string | HTMLElement
  contentClass?: string
}>()

const { portalTarget, zIndex } = useFdOverlayLayer('popover', () => to)
const internalOpen = shallowRef(false)

watch(
  () => openProp.value,
  (next) => {
    if (typeof next === 'boolean') {
      internalOpen.value = disabled ? false : next
    }
  },
  { immediate: true }
)

watch(
  () => disabled,
  (isDisabled) => {
    if (isDisabled) {
      internalOpen.value = false
      if (typeof openProp.value === 'boolean' && openProp.value) {
        openProp.value = false
      }
    }
  }
)

const resolvedOpen = computed({
  get: () => {
    if (disabled) return false
    return typeof openProp.value === 'boolean' ? openProp.value : internalOpen.value
  },
  set: (val: boolean) => {
    const next = disabled ? false : val
    internalOpen.value = next
    if (typeof openProp.value === 'boolean' && openProp.value !== next) {
      openProp.value = next
    }
  }
})

const contentStyle = computed(() => ({
  zIndex: zIndex.value,
  ...(width !== undefined ? { width: typeof width === 'number' ? `${width}px` : width } : {})
}))
</script>

<template>
  <PopoverRoot v-model:open="resolvedOpen" :modal="modal">
    <PopoverTrigger as-child>
      <slot name="trigger" />
    </PopoverTrigger>
    <PopoverPortal :to="portalTarget">
      <PopoverContent
        :side="side"
        :align="align"
        :side-offset="sideOffset"
        :collision-padding="8"
        :style="contentStyle"
        :class="cn(
          'fd-ui-popover-content box-border min-w-[160px] p-3',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)] font-sans text-[length:var(--fd-font-size-sm)]',
          'border border-solid border-[var(--fd-border-subtle)] rounded-[var(--fd-radius-md)] shadow-[var(--fd-shadow-popover)]',
          'focus:outline-none',
          contentClass
        )"
      >
        <slot :close="() => { resolvedOpen = false }" />
        <PopoverArrow v-if="showArrow" class="fill-[var(--fd-bg-elevated)]" :width="10" :height="5" />
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>
