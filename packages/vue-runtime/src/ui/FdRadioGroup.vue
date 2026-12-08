<script setup lang="ts">
import { computed, useAttrs } from 'vue'
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdRadioGroup',
  inheritAttrs: false
})

export interface FdRadioOption {
  label: string
  value: string | number
  disabled?: boolean
}

const model = defineModel<string | number>({ default: '' })

const {
  options = [],
  variant = 'default',
  size = 'md',
  disabled = false,
  orientation = 'horizontal'
} = defineProps<{
  options?: readonly FdRadioOption[]
  variant?: 'default' | 'button'
  size?: 'sm' | 'md'
  disabled?: boolean
  orientation?: 'horizontal' | 'vertical'
}>()

const emit = defineEmits<{
  change: [value: string | number]
}>()

const attrs = useAttrs()

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})

const internalValue = computed(() => String(model.value ?? ''))

function handleUpdate(next: unknown) {
  const serialized = next === null || next === undefined ? '' : String(next)
  const matched = options.find((opt) => String(opt.value) === serialized)
  const resolved = matched ? matched.value : serialized
  model.value = resolved
  emit('change', resolved)
}
</script>

<template>
  <RadioGroupRoot
    v-bind="passthroughAttrs"
    :model-value="internalValue"
    :disabled="disabled"
    :orientation="orientation"
    :class="cn(
      'fd-ui-radio-group inline-flex flex-wrap',
      orientation === 'vertical' ? 'flex-col gap-2' : 'items-center',
      variant === 'button'
        ? 'gap-0.5 p-0.5 rounded-[var(--fd-radius-md)] bg-[var(--fd-bg-subtle)] border border-solid border-[var(--fd-border-subtle)]'
        : 'gap-3',
      attrs.class as string | undefined
    )"
    @update:model-value="handleUpdate"
  >
    <template v-if="variant === 'button'">
      <RadioGroupItem
        v-for="opt in options"
        :key="String(opt.value)"
        :value="String(opt.value)"
        :disabled="disabled || opt.disabled"
        :class="cn(
          'box-border m-0 inline-flex items-center justify-center whitespace-nowrap font-sans font-medium select-none cursor-pointer transition-[color,background-color,border-color,box-shadow,opacity] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none',
          'border-0 rounded-[var(--fd-radius-sm)] bg-transparent text-[var(--fd-text-secondary)] hover:text-[var(--fd-text-primary)]',
          'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
          'disabled:pointer-events-none disabled:opacity-45',
          'data-[state=checked]:bg-[var(--fd-primary)] data-[state=checked]:text-[var(--fd-primary-foreground)] data-[state=checked]:shadow-[var(--fd-shadow-sm)]',
          size === 'sm'
            ? 'h-[var(--fd-control-height-sm)] px-2 text-[length:var(--fd-font-size-xs)]'
            : 'h-[calc(var(--fd-control-height)-4px)] px-2.5 text-[length:var(--fd-font-size-sm)]'
        )"
      >
        {{ opt.label }}
      </RadioGroupItem>
    </template>
    <template v-else>
      <label
        v-for="opt in options"
        :key="String(opt.value)"
        :class="cn(
          'inline-flex items-center gap-1.5 font-sans text-[length:var(--fd-font-size-sm)] text-[var(--fd-text-primary)] select-none',
          disabled || opt.disabled ? 'cursor-not-allowed opacity-55' : 'cursor-pointer'
        )"
      >
        <RadioGroupItem
          :value="String(opt.value)"
          :disabled="disabled || opt.disabled"
          class="box-border m-0 p-0 inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full border border-solid border-[var(--fd-border-strong)] bg-[var(--fd-bg-surface)] data-[state=checked]:border-[var(--fd-primary)] focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]"
        >
          <RadioGroupIndicator class="flex items-center justify-center">
            <span class="block h-2 w-2 rounded-full bg-[var(--fd-primary)]" />
          </RadioGroupIndicator>
        </RadioGroupItem>
        <span>{{ opt.label }}</span>
      </label>
    </template>
  </RadioGroupRoot>
</template>
