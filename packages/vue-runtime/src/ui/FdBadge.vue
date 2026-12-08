<script setup lang="ts">
import { computed, useAttrs, useSlots } from 'vue'
import { cva, type VariantProps } from 'class-variance-authority'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdBadge',
  inheritAttrs: false
})

const badgeVariants = cva(
  'fd-ui-badge box-border inline-flex items-center justify-center font-sans font-semibold leading-none whitespace-nowrap rounded-full',
  {
    variants: {
      variant: {
        default: 'bg-[var(--fd-bg-subtle)] text-[var(--fd-text-secondary)] border border-solid border-[var(--fd-border-default)]',
        primary: 'bg-[var(--fd-primary)] text-[var(--fd-primary-foreground)]',
        success: 'bg-[var(--fd-success)] text-[var(--fd-success-foreground)]',
        warning: 'bg-[var(--fd-warning)] text-[var(--fd-warning-foreground)]',
        danger: 'bg-[var(--fd-danger)] text-[var(--fd-danger-foreground)]',
        info: 'bg-[var(--fd-info)] text-[var(--fd-info-foreground)]'
      }
    },
    defaultVariants: {
      variant: 'danger'
    }
  }
)

type BadgeVariants = VariantProps<typeof badgeVariants>

const {
  value,
  max = 99,
  dot = false,
  hidden = false,
  variant = 'danger'
} = defineProps<{
  value?: number | string
  max?: number
  dot?: boolean
  hidden?: boolean
  variant?: BadgeVariants['variant']
}>()

const attrs = useAttrs()
const slots = useSlots()

const hasWrapperContent = computed(() => Boolean(slots.default))

const displayValue = computed(() => {
  if (dot) return ''
  if (typeof value === 'number' && typeof max === 'number' && value > max) {
    return `${max}+`
  }
  return value !== undefined && value !== null ? String(value) : ''
})

const showIndicator = computed(() => !hidden && (dot || displayValue.value !== ''))
</script>

<template>
  <span v-if="hasWrapperContent" v-bind="attrs" :class="cn('relative inline-flex align-middle', attrs.class as string | undefined)">
    <slot />
    <sup
      v-if="showIndicator"
      :class="cn(
        badgeVariants({ variant }),
        'pointer-events-none absolute -top-1 -right-1 z-[1] translate-x-1/4 -translate-y-1/4 ring-2 ring-[var(--fd-bg-surface)]',
        dot ? 'h-2 w-2 p-0' : 'min-w-[16px] h-4 px-1 text-[10px] tabular-nums'
      )"
    >
      {{ displayValue }}
    </sup>
  </span>
  <span
    v-else-if="showIndicator"
    v-bind="attrs"
    :class="cn(
      badgeVariants({ variant }),
      dot ? 'h-2 w-2 p-0' : 'min-w-[18px] h-[18px] px-1.5 text-[11px] tabular-nums',
      attrs.class as string | undefined
    )"
  >
    {{ displayValue }}
  </span>
</template>
