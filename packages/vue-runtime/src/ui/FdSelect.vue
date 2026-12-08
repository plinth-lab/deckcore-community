<script setup lang="ts">
import { computed, useAttrs } from 'vue'
import {
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectItemIndicator,
  SelectItemText,
  SelectLabel,
  SelectPortal,
  SelectRoot,
  SelectTrigger,
  SelectValue,
  SelectViewport
} from 'reka-ui'
import { Check, ChevronDown, X } from 'lucide-vue-next'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { cn } from './lib/utils'

defineOptions({
  name: 'FdSelect',
  inheritAttrs: false
})

export interface FdSelectOption {
  label: string
  value: string | number
  disabled?: boolean
  badge?: string
}

export interface FdSelectGroup {
  label: string
  options: readonly FdSelectOption[]
}

const EMPTY_SENTINEL = '__FD_SELECT_EMPTY__'

const model = defineModel<string | number | null | undefined>({ default: '' })

const {
  options = [],
  groups = [],
  placeholder = '请选择',
  disabled = false,
  clearable = false,
  size = 'md',
  to,
  contentClass = ''
} = defineProps<{
  options?: readonly FdSelectOption[]
  groups?: readonly FdSelectGroup[]
  placeholder?: string
  disabled?: boolean
  clearable?: boolean
  size?: 'sm' | 'md' | 'lg'
  to?: string | HTMLElement
  contentClass?: string
}>()

const emit = defineEmits<{
  change: [value: string | number]
  clear: []
}>()

const attrs = useAttrs()
const { portalTarget, zIndex } = useFdOverlayLayer('dropdown', () => to)

const passthroughAttrs = computed(() => {
  const { class: _class, ...rest } = attrs
  return rest
})

const flatOptions = computed<readonly FdSelectOption[]>(() =>
  groups.length > 0 ? groups.flatMap((g) => g.options) : options
)

function encodeValue(val: string | number | null | undefined): string {
  if (val === undefined || val === null) return ''
  if (val === '') {
    return flatOptions.value.some((opt) => opt.value === '') ? EMPTY_SENTINEL : ''
  }
  return String(val)
}

function decodeValue(encoded: string): string | number {
  if (encoded === EMPTY_SENTINEL) return ''
  const matched = flatOptions.value.find((opt) => String(opt.value) === encoded)
  return matched ? matched.value : encoded
}

const internalValue = computed(() => encodeValue(model.value))

const hasClearableValue = computed(() => {
  if (!clearable || disabled) return false
  return model.value !== undefined && model.value !== null && model.value !== ''
})

const selectedLabel = computed(() => {
  const matched = flatOptions.value.find((opt) => encodeValue(opt.value) === internalValue.value)
  return matched?.label ?? ''
})

const sizeClass = computed(() => {
  if (size === 'sm') {
    return 'h-[var(--fd-control-height-sm)] px-1.5 gap-1 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-sm)]'
  }
  if (size === 'lg') {
    return 'h-[var(--fd-control-height-lg)] px-3 text-[length:var(--fd-font-size-md)] rounded-[var(--fd-radius-md)]'
  }
  return 'h-[var(--fd-control-height)] px-[var(--fd-control-px)] text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]'
})

function handleUpdate(next: string) {
  const decoded = decodeValue(next)
  model.value = decoded
  emit('change', decoded)
}

function handleClear(event: MouseEvent) {
  event.preventDefault()
  event.stopPropagation()
  model.value = ''
  emit('clear')
  emit('change', '')
}
</script>

<template>
  <SelectRoot :model-value="internalValue" :disabled="disabled" @update:model-value="handleUpdate">
    <SelectTrigger
      v-bind="passthroughAttrs"
      :class="cn(
        'fd-ui-select-trigger box-border m-0 inline-flex items-center justify-between gap-1.5 w-full min-w-0',
        'bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] font-sans leading-none',
        'border border-solid border-[var(--fd-border-default)] transition-[color,background-color,border-color,box-shadow,opacity] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none cursor-pointer',
        'hover:border-[var(--fd-border-strong)] focus-visible:outline-none focus-visible:border-[var(--fd-primary)] focus-visible:shadow-[var(--fd-focus-ring)]',
        'data-[state=open]:border-[var(--fd-primary)] data-[state=open]:shadow-[var(--fd-focus-ring)]',
        'disabled:cursor-not-allowed disabled:opacity-55 disabled:bg-[var(--fd-bg-subtle)]',
        'data-[placeholder]:text-[var(--fd-text-placeholder)]',
        sizeClass,
        attrs.class as string | undefined
      )"
    >
      <SelectValue :placeholder="placeholder" class="truncate text-left">
        {{ selectedLabel }}
      </SelectValue>
      <span class="inline-flex shrink-0 items-center gap-0.5 text-[var(--fd-text-muted)]">
        <span
          v-if="hasClearableValue"
          role="button"
          tabindex="-1"
          aria-label="清空选择"
          class="inline-flex items-center justify-center rounded-full p-0.5 hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)]"
          @pointerdown.stop.prevent
          @click="handleClear"
        >
          <X :size="12" aria-hidden="true" />
        </span>
        <ChevronDown :size="size === 'sm' ? 12 : 14" class="shrink-0 opacity-75" aria-hidden="true" />
      </span>
    </SelectTrigger>

    <SelectPortal :to="portalTarget">
      <SelectContent
        position="popper"
        :side-offset="4"
        :collision-padding="8"
        :style="{ zIndex }"
        :class="cn(
          'fd-ui-select-content box-border min-w-[var(--reka-select-trigger-width)] max-h-[260px] overflow-hidden',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)] font-sans text-[length:var(--fd-font-size-sm)]',
          'border border-solid border-[var(--fd-border-subtle)] rounded-[var(--fd-radius-md)] shadow-[var(--fd-shadow-popover)]',
          contentClass
        )"
      >
        <SelectViewport class="p-1 max-h-[256px] overflow-y-auto">
          <template v-if="groups.length > 0">
            <SelectGroup v-for="group in groups" :key="group.label" class="mb-1 last:mb-0">
              <SelectLabel class="px-2.5 py-1 text-[length:var(--fd-font-size-xs)] font-medium text-[var(--fd-text-muted)]">
                {{ group.label }}
              </SelectLabel>
              <SelectItem
                v-for="opt in group.options"
                :key="String(opt.value)"
                :value="opt.value === '' ? EMPTY_SENTINEL : String(opt.value)"
                :disabled="opt.disabled"
                class="box-border relative flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-[var(--fd-radius-sm)] outline-none select-none cursor-pointer text-[var(--fd-text-primary)] data-[highlighted]:bg-[var(--fd-primary-soft)] data-[highlighted]:text-[var(--accent-foreground)] data-[state=checked]:font-medium data-[disabled]:pointer-events-none data-[disabled]:opacity-45"
              >
                <span class="min-w-0 flex-1 inline-flex items-center gap-1.5">
                  <SelectItemText class="truncate">{{ opt.label }}</SelectItemText>
                  <span
                    v-if="opt.badge"
                    class="shrink-0 px-1 py-0.5 rounded-[var(--fd-radius-xs)] bg-[var(--fd-primary-soft)] text-[var(--fd-tag-text)] text-[10px] leading-none font-medium"
                  >
                    {{ opt.badge }}
                  </span>
                </span>
                <SelectItemIndicator class="inline-flex shrink-0 items-center text-[var(--accent-foreground)]">
                  <Check :size="13" aria-hidden="true" />
                </SelectItemIndicator>
              </SelectItem>
            </SelectGroup>
          </template>
          <template v-else>
            <SelectItem
              v-for="opt in options"
              :key="String(opt.value)"
              :value="opt.value === '' ? EMPTY_SENTINEL : String(opt.value)"
              :disabled="opt.disabled"
              class="box-border relative flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-[var(--fd-radius-sm)] outline-none select-none cursor-pointer text-[var(--fd-text-primary)] data-[highlighted]:bg-[var(--fd-primary-soft)] data-[highlighted]:text-[var(--accent-foreground)] data-[state=checked]:font-medium data-[disabled]:pointer-events-none data-[disabled]:opacity-45"
            >
              <span class="min-w-0 flex-1 inline-flex items-center gap-1.5">
                <SelectItemText class="truncate">{{ opt.label }}</SelectItemText>
                <span
                  v-if="opt.badge"
                  class="shrink-0 px-1 py-0.5 rounded-[var(--fd-radius-xs)] bg-[var(--fd-primary-soft)] text-[var(--fd-tag-text)] text-[10px] leading-none font-medium"
                >
                  {{ opt.badge }}
                </span>
              </span>
              <SelectItemIndicator class="inline-flex shrink-0 items-center text-[var(--accent-foreground)]">
                <Check :size="13" aria-hidden="true" />
              </SelectItemIndicator>
            </SelectItem>
          </template>
        </SelectViewport>
      </SelectContent>
    </SelectPortal>
  </SelectRoot>
</template>
