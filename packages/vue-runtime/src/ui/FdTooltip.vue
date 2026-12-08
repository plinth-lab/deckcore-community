<script setup lang="ts">
import { useAttrs } from 'vue'
import {
  TooltipArrow,
  TooltipContent,
  TooltipPortal,
  TooltipProvider,
  TooltipRoot,
  TooltipTrigger,
  useForwardExpose
} from 'reka-ui'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdTooltip',
  inheritAttrs: false
})

const {
  content = '',
  side = 'top',
  align = 'center',
  sideOffset = 6,
  delayDuration = 180,
  disabled = false,
  to,
  contentClass = ''
} = defineProps<{
  content?: string
  side?: 'top' | 'right' | 'bottom' | 'left'
  align?: 'start' | 'center' | 'end'
  sideOffset?: number
  delayDuration?: number
  disabled?: boolean
  to?: string | HTMLElement
  contentClass?: string
}>()

const attrs = useAttrs()
const { forwardRef } = useForwardExpose()
const { portalTarget, zIndex } = useFdOverlayLayer('tooltip', () => to)
</script>

<template>
  <TooltipProvider :delay-duration="delayDuration">
    <TooltipRoot :disabled="disabled || (!content && !$slots.content)">
      <TooltipTrigger v-bind="attrs" :ref="forwardRef" as-child>
        <slot />
      </TooltipTrigger>
      <TooltipPortal :to="portalTarget">
        <TooltipContent
          :side="side"
          :align="align"
          :side-offset="sideOffset"
          :collision-padding="8"
          :style="{ zIndex }"
          :class="cn(
            'fd-ui-tooltip-content box-border max-w-[320px] px-2.5 py-1.5',
            'bg-[var(--fd-text-primary)] text-[var(--fd-text-inverse)] font-sans text-[length:var(--fd-font-size-xs)] leading-snug',
            'rounded-[var(--fd-radius-sm)] shadow-[var(--fd-shadow-popover)] select-none',
            contentClass
          )"
        >
          <slot name="content">{{ content }}</slot>
          <TooltipArrow class="fill-[var(--fd-text-primary)]" :width="8" :height="4" />
        </TooltipContent>
      </TooltipPortal>
    </TooltipRoot>
  </TooltipProvider>
</template>
