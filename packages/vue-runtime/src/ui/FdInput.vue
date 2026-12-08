<script setup lang="ts">
import { computed, shallowRef, useAttrs, useTemplateRef } from 'vue'
import { cva, type VariantProps } from 'class-variance-authority'
import { X } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdInput',
  inheritAttrs: false
})

const inputShellVariants = cva(
  [
    'fd-ui-input box-border inline-flex items-center gap-1.5 w-full min-w-0',
    'bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] font-sans',
    'border border-solid transition-[color,background-color,border-color,box-shadow,opacity] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none'
  ],
  {
    variants: {
      size: {
        sm: 'h-[var(--fd-control-height-sm)] px-2 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-md)]',
        md: 'h-[var(--fd-control-height)] px-[var(--fd-control-px)] text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]',
        lg: 'h-[var(--fd-control-height-lg)] px-3 text-[length:var(--fd-font-size-md)] rounded-[var(--fd-radius-md)]'
      },
      invalid: {
        true: 'border-[var(--fd-danger)] hover:border-[var(--fd-danger)]',
        false: ''
      },
      disabled: {
        true: 'opacity-60 cursor-not-allowed bg-[var(--fd-bg-subtle)]',
        false: ''
      }
    },
    defaultVariants: {
      size: 'md',
      invalid: false,
      disabled: false
    }
  }
)

type InputVariants = VariantProps<typeof inputShellVariants>

const model = defineModel<string | number | undefined>({ default: '' })

const {
  size = 'md',
  type = 'text',
  placeholder = '',
  disabled = false,
  readonly = false,
  clearable = false,
  invalid = false,
  maxlength,
  showCount = false,
  autocomplete = 'off'
} = defineProps<{
  size?: InputVariants['size']
  type?: string
  placeholder?: string
  disabled?: boolean
  readonly?: boolean
  clearable?: boolean
  invalid?: boolean
  maxlength?: number
  showCount?: boolean
  autocomplete?: string
}>()

const emit = defineEmits<{
  clear: []
  focus: [event: FocusEvent]
  blur: [event: FocusEvent]
  keydown: [event: KeyboardEvent]
}>()

const attrs = useAttrs()
const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const focused = shallowRef(false)
let isComposing = false

const stringValue = computed(() => (model.value === undefined || model.value === null ? '' : String(model.value)))
const canClear = computed(() => clearable && !disabled && !readonly && stringValue.value.length > 0)

const shellClass = computed(() =>
  cn(
    inputShellVariants({ size, invalid, disabled }),
    !invalid && (focused.value
      ? 'border-[var(--fd-primary)] shadow-[var(--fd-focus-ring)]'
      : 'border-[var(--fd-border-default)] hover:border-[var(--fd-border-strong)]'),
    focused.value && invalid && 'shadow-[0_0_0_2px_rgba(220,38,38,0.2)]',
    attrs.class as string | undefined
  )
)

const resolvedAriaInvalid = computed(() => {
  if ('aria-invalid' in attrs) {
    return attrs['aria-invalid'] as 'true' | 'false' | 'grammar' | 'spelling' | undefined
  }
  return invalid ? 'true' : undefined
})

const passthroughAttrs = computed(() => {
  const { class: _class, 'aria-invalid': _ariaInvalid, ...rest } = attrs
  return rest
})

function handleInput(event: Event) {
  if (isComposing || (event as InputEvent).isComposing) return
  const target = event.target as HTMLInputElement
  model.value = target.value
}

function handleCompositionStart() {
  isComposing = true
}

function handleCompositionEnd(event: CompositionEvent) {
  isComposing = false
  const target = event.target as HTMLInputElement
  model.value = target.value
}

function handleClear() {
  model.value = ''
  emit('clear')
  inputEl.value?.focus()
}

function handleFocus(event: FocusEvent) {
  focused.value = true
  emit('focus', event)
}

function handleBlur(event: FocusEvent) {
  focused.value = false
  emit('blur', event)
}

function focus() {
  inputEl.value?.focus()
}

function blur() {
  inputEl.value?.blur()
}

function select() {
  inputEl.value?.select()
}

defineExpose({ focus, blur, select, el: inputEl })
</script>

<template>
  <div :class="shellClass">
    <span v-if="$slots.prefix" class="inline-flex shrink-0 items-center text-[var(--fd-text-muted)]">
      <slot name="prefix" />
    </span>
    <input
      ref="inputEl"
      v-bind="passthroughAttrs"
      :aria-invalid="resolvedAriaInvalid"
      :type="type"
      :value="stringValue"
      :placeholder="placeholder"
      :disabled="disabled"
      :readonly="readonly"
      :maxlength="maxlength"
      :autocomplete="autocomplete"
      class="box-border m-0 p-0 w-full min-w-0 flex-1 border-0 bg-transparent font-sans [font-size:inherit] leading-[1.3] text-[var(--fd-text-secondary)] placeholder:text-[var(--fd-text-placeholder)] outline-none disabled:cursor-not-allowed"
      @compositionstart="handleCompositionStart"
      @compositionend="handleCompositionEnd"
      @input="handleInput"
      @focus="handleFocus"
      @blur="handleBlur"
      @keydown="emit('keydown', $event)"
    />
    <button
      v-if="canClear"
      type="button"
      tabindex="-1"
      aria-label="清空输入"
      class="box-border m-0 p-0.5 inline-flex shrink-0 items-center justify-center rounded-full border-0 bg-transparent text-[var(--fd-text-muted)] hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)] cursor-pointer"
      @mousedown.prevent
      @click="handleClear"
    >
      <X :size="12" aria-hidden="true" />
    </button>
    <span v-if="showCount && maxlength" class="shrink-0 text-[11px] tabular-nums text-[var(--fd-text-muted)]">
      {{ stringValue.length }}/{{ maxlength }}
    </span>
    <span v-if="$slots.suffix" class="inline-flex shrink-0 items-center text-[var(--fd-text-muted)]">
      <slot name="suffix" />
    </span>
  </div>
</template>
