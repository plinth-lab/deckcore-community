<script setup lang="ts">
import { computed, useAttrs } from 'vue'
import { cva, type VariantProps } from 'class-variance-authority'
import { X } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdTag',
  inheritAttrs: false
})

const tagVariants = cva(
  'fd-ui-tag box-border inline-flex items-center gap-1 font-sans font-medium leading-none whitespace-nowrap border border-solid',
  {
    variants: {
      variant: {
        default: 'bg-[var(--fd-bg-subtle)] text-[var(--fd-text-secondary)] border-[var(--fd-border-default)]',
        primary: 'bg-[var(--fd-primary-soft)] text-[var(--fd-tag-text)] border-transparent',
        success: 'bg-[var(--fd-success-soft)] text-[var(--fd-success-text)] border-transparent',
        warning: 'bg-[var(--fd-warning-soft)] text-[var(--fd-warning-text)] border-transparent',
        danger: 'bg-[var(--fd-danger-soft)] text-[var(--fd-danger-text)] border-transparent',
        info: 'bg-[var(--fd-info-soft)] text-[var(--fd-info-text)] border-transparent',
        outline: 'bg-transparent text-[var(--fd-text-primary)] border-[var(--fd-border-default)]'
      },
      size: {
        sm: 'h-[20px] px-1.5 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-xs)]',
        md: 'h-[24px] px-2 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-sm)]'
      }
    },
    defaultVariants: {
      variant: 'default',
      size: 'md'
    }
  }
)

type TagVariants = VariantProps<typeof tagVariants>

const {
  variant,
  tone,
  size = 'md',
  closable = false
} = defineProps<{
  variant?: TagVariants['variant']
  tone?: TagVariants['variant'] | 'neutral'
  size?: TagVariants['size']
  closable?: boolean
}>()

const emit = defineEmits<{
  close: [event: MouseEvent]
}>()

const attrs = useAttrs()

const resolvedVariant = computed<TagVariants['variant']>(() => {
  if (variant) return variant
  if (tone === 'neutral') return 'default'
  return tone ?? 'default'
})

const tagClass = computed(() =>
  cn(tagVariants({ variant: resolvedVariant.value, size }), attrs.class as string | undefined)
)

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})
</script>

<template>
  <span v-bind="passthroughAttrs" :class="tagClass">
    <slot />
    <button
      v-if="closable"
      type="button"
      aria-label="移除标签"
      class="box-border m-0 p-0.5 inline-flex items-center justify-center rounded-full border-0 bg-transparent text-current opacity-70 hover:opacity-100 cursor-pointer"
      @click.stop="emit('close', $event)"
    >
      <X :size="11" aria-hidden="true" />
    </button>
  </span>
</template>
