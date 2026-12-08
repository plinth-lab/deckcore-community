<script setup lang="ts">
import { computed, useAttrs } from 'vue'
import { cva, type VariantProps } from 'class-variance-authority'
import FdSpinner from './FdSpinner.vue'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdButton',
  inheritAttrs: false
})

const buttonVariants = cva(
  [
    'fd-ui-button relative box-border m-0 inline-flex items-center justify-center gap-1.5',
    'whitespace-nowrap select-none font-sans font-medium leading-none',
    'border border-solid transition-colors duration-150 cursor-pointer',
    'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
    'disabled:pointer-events-none disabled:opacity-50'
  ],
  {
    variants: {
      variant: {
        default: [
          'bg-[var(--fd-bg-surface)] dark:bg-[var(--fd-bg-elevated)] text-[var(--fd-text-secondary)] dark:text-[var(--fd-text-primary)] font-normal border-[var(--fd-border-default)]',
          'hover:bg-[var(--fd-bg-subtle)] dark:hover:bg-[var(--fd-tab-hover-bg)] hover:border-[var(--fd-border-strong)] hover:text-[var(--fd-text-primary)]',
          'active:bg-[var(--fd-border-subtle)]'
        ],
        primary: [
          'bg-[var(--fd-primary)] text-[var(--fd-primary-foreground)] border-transparent',
          'hover:bg-[var(--fd-primary-hover)] active:bg-[var(--fd-primary-active)]'
        ],
        secondary: [
          'bg-[var(--fd-primary-soft)] text-[var(--accent-foreground)] border-transparent',
          'hover:bg-[var(--fd-primary)] hover:text-[var(--fd-primary-foreground)]'
        ],
        ghost: [
          'bg-transparent text-[var(--fd-text-secondary)] border-transparent',
          'hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)]'
        ],
        danger: [
          'bg-[var(--fd-danger)] text-[var(--fd-danger-foreground)] border-transparent',
          'hover:bg-[var(--fd-danger-hover)] active:bg-[var(--fd-danger-active)]'
        ],
        link: [
          'bg-transparent text-[var(--accent-foreground)] border-transparent px-1 h-auto',
          'hover:text-[var(--accent-foreground-hover)] hover:underline'
        ]
      },
      size: {
        xs: 'h-[var(--fd-control-height-sm)] px-2 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-sm)]',
        sm: 'h-[var(--fd-control-height)] px-[var(--fd-control-px)] text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]',
        md: 'h-[var(--fd-control-height)] px-[var(--fd-control-px)] text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]',
        lg: 'h-[var(--fd-control-height-lg)] px-4 text-[length:var(--fd-font-size-md)] rounded-[var(--fd-radius-md)]',
        icon: 'h-[var(--fd-control-height)] w-[var(--fd-control-height)] p-0 text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]'
      },
      block: {
        true: 'w-full',
        false: ''
      }
    },
    defaultVariants: {
      variant: 'default',
      size: 'md',
      block: false
    }
  }
)

type ButtonVariants = VariantProps<typeof buttonVariants>

const {
  variant = 'default',
  size = 'md',
  block = false,
  loading = false,
  disabled = false,
  nativeType = 'button'
} = defineProps<{
  variant?: ButtonVariants['variant']
  size?: ButtonVariants['size']
  block?: boolean
  loading?: boolean
  disabled?: boolean
  nativeType?: 'button' | 'submit' | 'reset'
}>()

const emit = defineEmits<{
  click: [event: MouseEvent]
}>()

const attrs = useAttrs()

const buttonClass = computed(() =>
  cn(buttonVariants({ variant, size, block }), loading && 'relative cursor-wait', attrs.class as string | undefined)
)

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})

function handleClick(event: MouseEvent) {
  if (disabled || loading) {
    event.preventDefault()
    return
  }
  emit('click', event)
}
</script>

<template>
  <button
    v-bind="passthroughAttrs"
    :type="nativeType"
    :disabled="disabled || loading"
    :aria-busy="loading || undefined"
    :data-fd-button-variant="variant"
    :class="buttonClass"
    @click="handleClick"
  >
    <span
      class="inline-flex items-center justify-center gap-1.5"
      :class="loading ? 'invisible' : ''"
    >
      <slot />
    </span>
    <span
      v-if="loading"
      class="pointer-events-none absolute inset-0 inline-flex items-center justify-center"
      aria-hidden="true"
    >
      <FdSpinner size="sm" />
    </span>
  </button>
</template>
