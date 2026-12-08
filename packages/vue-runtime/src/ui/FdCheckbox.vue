<script setup lang="ts">
/** Accessible tri-state checkbox supporting checked, unchecked, and indeterminate values. */
import { computed, useAttrs } from 'vue'
import { CheckboxIndicator, CheckboxRoot } from 'reka-ui'
import { Check, Minus } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdCheckbox',
  inheritAttrs: false
})

const model = defineModel<boolean | 'indeterminate'>({ default: false })

const {
  label = '',
  disabled = false,
  size = 'md'
} = defineProps<{
  label?: string
  disabled?: boolean
  size?: 'sm' | 'md'
}>()

const emit = defineEmits<{
  change: [value: boolean | 'indeterminate']
}>()

const attrs = useAttrs()

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})

const checkedState = computed(() => model.value === true || model.value === 'indeterminate')

function handleUpdate(next: boolean | 'indeterminate') {
  model.value = next
  emit('change', next)
}
</script>

<template>
  <label
    :class="cn(
      'fd-ui-checkbox inline-flex items-center gap-1.5 font-sans text-[length:var(--fd-font-size-sm)] text-[var(--fd-text-secondary)] select-none',
      disabled ? 'cursor-not-allowed opacity-55' : 'cursor-pointer',
      attrs.class as string | undefined
    )"
  >
    <CheckboxRoot
      v-bind="passthroughAttrs"
      :model-value="model"
      :disabled="disabled"
      :class="cn(
        'box-border m-0 p-0 inline-flex shrink-0 items-center justify-center rounded-[var(--fd-radius-xs)]',
        'border border-solid transition-colors duration-150',
        'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
        size === 'sm' ? 'h-3.5 w-3.5' : 'h-3.5 w-3.5',
        checkedState
          ? 'bg-[var(--fd-primary)] border-[var(--fd-primary)] text-[var(--fd-primary-foreground)]'
          : 'bg-[var(--fd-bg-surface)] border-[var(--fd-border-default)] hover:border-[var(--fd-primary)]'
      )"
      @update:model-value="handleUpdate"
    >
      <CheckboxIndicator class="inline-flex items-center justify-center text-current">
        <Minus
          v-if="model === 'indeterminate'"
          :size="size === 'sm' ? 10 : 12"
          :stroke-width="2.5"
          aria-hidden="true"
        />
        <Check
          v-else
          :size="size === 'sm' ? 10 : 12"
          :stroke-width="2.5"
          aria-hidden="true"
        />
      </CheckboxIndicator>
    </CheckboxRoot>
    <span v-if="label || $slots.default" class="leading-snug">
      <slot>{{ label }}</slot>
    </span>
  </label>
</template>
