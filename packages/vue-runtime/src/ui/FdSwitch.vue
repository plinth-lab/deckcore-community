<script setup lang="ts">
import { computed, useAttrs } from 'vue'
import { SwitchRoot, SwitchThumb } from 'reka-ui'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdSwitch',
  inheritAttrs: false
})

const model = defineModel<boolean | string | number>({ default: false })

const {
  activeValue = true,
  inactiveValue = false,
  activeText = '',
  inactiveText = '',
  disabled = false,
  size = 'md',
  ariaLabel
} = defineProps<{
  activeValue?: boolean | string | number
  inactiveValue?: boolean | string | number
  activeText?: string
  inactiveText?: string
  disabled?: boolean
  size?: 'sm' | 'md'
  ariaLabel?: string
}>()

const emit = defineEmits<{
  change: [value: boolean | string | number]
}>()

const attrs = useAttrs()

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})

const checked = computed(() => model.value === activeValue)

function handleUpdate(next: boolean) {
  const mapped = next ? activeValue : inactiveValue
  model.value = mapped
  emit('change', mapped)
}

const statusLabel = computed(() => (checked.value ? activeText : inactiveText))
const resolvedAriaLabel = computed(() => ariaLabel ?? (attrs['aria-label'] as string | undefined) ?? (statusLabel.value || undefined))
</script>

<template>
  <span :class="cn('fd-ui-switch inline-flex items-center gap-1.5 align-middle', attrs.class as string | undefined)">
    <SwitchRoot
      v-bind="passthroughAttrs"
      :model-value="checked"
      :disabled="disabled"
      :aria-label="resolvedAriaLabel"
      :class="cn(
        'box-border m-0 p-0.5 relative inline-flex shrink-0 items-center rounded-full border-0 transition-colors duration-150 cursor-pointer',
        'focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
        'disabled:cursor-not-allowed disabled:opacity-50',
        size === 'sm' ? 'h-4 w-7' : 'h-5 w-9',
        checked ? 'bg-[var(--fd-primary)]' : 'bg-[var(--fd-border-strong)]'
      )"
      @update:model-value="handleUpdate"
    >
      <SwitchThumb
        :class="cn(
          'pointer-events-none block rounded-full bg-white shadow-sm transition-transform duration-150',
          size === 'sm'
            ? (checked ? 'h-3 w-3 translate-x-3' : 'h-3 w-3 translate-x-0')
            : (checked ? 'h-4 w-4 translate-x-4' : 'h-4 w-4 translate-x-0')
        )"
      />
    </SwitchRoot>
    <span v-if="statusLabel || $slots.default" class="text-[length:var(--fd-font-size-sm)] text-[var(--fd-text-primary)] select-none">
      <slot>{{ statusLabel }}</slot>
    </span>
  </span>
</template>
