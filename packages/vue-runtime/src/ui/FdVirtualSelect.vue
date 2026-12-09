<script setup lang="ts">
import { computed, nextTick, ref, useAttrs, watch, type CSSProperties } from 'vue'
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui'
import { useVirtualizer } from '@tanstack/vue-virtual'
import { Check, ChevronDown, Loader2, Search, X } from '@lucide/vue'
import { cn } from './lib/utils'
import { useFdOverlayLayer } from './lib/overlayLayer'

defineOptions({
  name: 'FdVirtualSelect',
  inheritAttrs: false
})

export interface FdVirtualSelectOption {
  label?: string
  value?: string | number
  disabled?: boolean
  options?: FdVirtualSelectOption[]
  children?: FdVirtualSelectOption[]
}

interface FlatRow {
  kind: 'group' | 'option'
  key: string
  label: string
  option?: FdVirtualSelectOption
}

const props = withDefaults(defineProps<{
  modelValue?: unknown
  options?: FdVirtualSelectOption[]
  multiple?: boolean
  clearable?: boolean
  filterable?: boolean
  filterMethod?: (query: string) => void
  remote?: boolean
  remoteMethod?: (query: string) => void
  loading?: boolean
  collapseTags?: boolean
  maxCollapseTags?: number
  allowCreate?: boolean
  itemHeight?: number
  disabled?: boolean
  placeholder?: string
  emptyText?: string
  size?: 'sm' | 'md'
  popperClass?: string
  popperStyle?: string | CSSProperties
  id?: string
  name?: string
  to?: string | HTMLElement
}>(), {
  options: () => [],
  multiple: false,
  clearable: false,
  filterable: false,
  remote: false,
  loading: false,
  collapseTags: false,
  maxCollapseTags: 1,
  itemHeight: 30,
  disabled: false,
  placeholder: '请选择',
  emptyText: '暂无匹配选项',
  size: 'md'
})

const emit = defineEmits<{
  'update:modelValue': [value: unknown]
  change: [value: unknown]
  'visible-change': [visible: boolean]
  clear: []
}>()

const attrs = useAttrs()
const { portalTarget, zIndex } = useFdOverlayLayer('dropdown', () => props.to)

const open = ref(false)
const searchQuery = ref('')
const activeIndex = ref(-1)
const listContainerRef = ref<HTMLElement | null>(null)
const searchInputRef = ref<HTMLInputElement | null>(null)
const contentHeaderRef = ref<HTMLElement | null>(null)
const triggerRef = ref<HTMLElement | null>(null)
const triggerWidth = ref(0)

// Flatten options (including option groups via `options` or `children`) and build value -> label lookup
const allLeafOptions = computed<FdVirtualSelectOption[]>(() => {
  const out: FdVirtualSelectOption[] = []
  const visit = (items: FdVirtualSelectOption[]) => {
    for (const item of items) {
      const groupChildren = Array.isArray(item.options)
        ? item.options
        : (Array.isArray(item.children) && item.children.length > 0 ? item.children : null)
      if (groupChildren) {
        visit(groupChildren)
      } else {
        out.push(item)
      }
    }
  }
  visit(props.options || [])
  return out
})

const labelByKey = computed(() => {
  const map = new Map<string, string>()
  for (const item of allLeafOptions.value) {
    if (item.value !== undefined && item.value !== null) {
      map.set(String(item.value), String(item.label ?? item.value))
    }
  }
  return map
})

const flatRows = computed<FlatRow[]>(() => {
  const rawQuery = searchQuery.value.trim()
  const q = (!props.filterMethod && !props.remoteMethod && props.filterable)
    ? rawQuery.toLowerCase()
    : ''
  const rows: FlatRow[] = []
  let idx = 0
  let exactMatch = false
  for (const item of props.options || []) {
    const groupChildren = Array.isArray(item.options)
      ? item.options
      : (Array.isArray(item.children) && item.children.length > 0 ? item.children : null)
    if (groupChildren) {
      const matchedChildren = groupChildren.filter((child) => {
        if (rawQuery && (String(child.value ?? '') === rawQuery || String(child.label ?? '') === rawQuery)) {
          exactMatch = true
        }
        if (!q) return true
        const text = `${child.label ?? ''} ${child.value ?? ''}`.toLowerCase()
        return text.includes(q)
      })
      if (matchedChildren.length > 0) {
        rows.push({
          kind: 'group',
          key: `g:${idx++}:${String(item.label ?? '')}`,
          label: String(item.label ?? '')
        })
        for (const child of matchedChildren) {
          rows.push({
            kind: 'option',
            key: `o:${idx++}:${String(child.value ?? '')}`,
            label: String(child.label ?? child.value ?? ''),
            option: child
          })
        }
      }
    } else {
      if (rawQuery && (String(item.value ?? '') === rawQuery || String(item.label ?? '') === rawQuery)) {
        exactMatch = true
      }
      if (q) {
        const text = `${item.label ?? ''} ${item.value ?? ''}`.toLowerCase()
        if (!text.includes(q)) continue
      }
      rows.push({
        kind: 'option',
        key: `o:${idx++}:${String(item.value ?? '')}`,
        label: String(item.label ?? item.value ?? ''),
        option: item
      })
    }
  }
  if (props.allowCreate && rawQuery && !exactMatch) {
    rows.unshift({
      kind: 'option',
      key: `create:${rawQuery}`,
      label: rawQuery,
      option: { label: rawQuery, value: rawQuery }
    })
  }
  return rows
})

const selectedValues = computed<Array<string | number>>(() => {
  if (props.multiple) {
    return Array.isArray(props.modelValue)
      ? (props.modelValue as Array<string | number>)
      : []
  }
  if (props.modelValue === undefined || props.modelValue === null || props.modelValue === '') {
    return []
  }
  return [props.modelValue as string | number]
})

const selectedKeySet = computed(() => new Set(selectedValues.value.map((v) => String(v))))

const hasValue = computed(() => selectedValues.value.length > 0)

const singleDisplayLabel = computed(() => {
  if (props.multiple || !hasValue.value) return ''
  const key = String(selectedValues.value[0])
  return labelByKey.value.get(key) ?? key
})

const visibleTags = computed(() => {
  const limit = props.collapseTags ? Math.max(1, props.maxCollapseTags) : selectedValues.value.length
  return selectedValues.value.slice(0, limit).map((v) => ({
    value: v,
    label: labelByKey.value.get(String(v)) ?? String(v)
  }))
})

const overflowTagCount = computed(() => {
  if (!props.collapseTags) return 0
  return Math.max(0, selectedValues.value.length - Math.max(1, props.maxCollapseTags))
})

const virtualizer = useVirtualizer(
  computed(() => ({
    count: flatRows.value.length,
    getScrollElement: () => listContainerRef.value,
    estimateSize: () => Math.max(24, props.itemHeight),
    overscan: 8
  }))
)

const virtualItems = computed(() => virtualizer.value.getVirtualItems())
const totalSize = computed(() => virtualizer.value.getTotalSize())

function handleOpenChange(next: boolean) {
  if (props.disabled && next) return
  open.value = next
  emit('visible-change', next)
  if (next) {
    if (triggerRef.value) {
      triggerWidth.value = triggerRef.value.getBoundingClientRect().width
    }
    void nextTick(() => {
      virtualizer.value.measure()
      if (searchInputRef.value) {
        searchInputRef.value.focus()
      } else {
        contentHeaderRef.value?.querySelector<HTMLInputElement>('input')?.focus()
      }
    })
  } else {
    if (searchQuery.value) {
      searchQuery.value = ''
      if (props.remote && props.remoteMethod) props.remoteMethod('')
      else if (props.filterMethod) props.filterMethod('')
    }
    activeIndex.value = -1
  }
}

function handleSearchInput(event: Event) {
  const value = (event.target as HTMLInputElement).value
  searchQuery.value = value
  if (props.remote && props.remoteMethod) {
    props.remoteMethod(value)
  } else if (props.filterMethod) {
    props.filterMethod(value)
  }
}

function isOptionSelected(option: FdVirtualSelectOption): boolean {
  if (option.value === undefined || option.value === null) return false
  return selectedKeySet.value.has(String(option.value))
}

function selectOption(option: FdVirtualSelectOption) {
  if (option.disabled || option.value === undefined) return
  if (props.multiple) {
    const key = String(option.value)
    const exists = selectedKeySet.value.has(key)
    const next = exists
      ? selectedValues.value.filter((v) => String(v) !== key)
      : [...selectedValues.value, option.value]
    emit('update:modelValue', next)
    emit('change', next)
  } else {
    emit('update:modelValue', option.value)
    emit('change', option.value)
    handleOpenChange(false)
  }
}

function removeTag(value: string | number) {
  if (props.disabled) return
  const key = String(value)
  const next = selectedValues.value.filter((v) => String(v) !== key)
  emit('update:modelValue', next)
  emit('change', next)
}

function handleClear() {
  if (props.disabled) return
  const next = props.multiple ? [] : ''
  emit('update:modelValue', next)
  emit('change', next)
  emit('clear')
}

function handleKeydown(event: KeyboardEvent) {
  if (!open.value) {
    if (event.key === 'Enter' || event.key === 'ArrowDown' || event.key === ' ') {
      event.preventDefault()
      handleOpenChange(true)
    }
    return
  }
  if (event.key === 'Escape') {
    event.preventDefault()
    handleOpenChange(false)
    return
  }
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    let next = activeIndex.value + 1
    while (next < flatRows.value.length && flatRows.value[next].kind !== 'option') next++
    if (next < flatRows.value.length) {
      activeIndex.value = next
      virtualizer.value.scrollToIndex(next, { align: 'auto' })
    }
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    let next = activeIndex.value - 1
    while (next >= 0 && flatRows.value[next].kind !== 'option') next--
    if (next >= 0) {
      activeIndex.value = next
      virtualizer.value.scrollToIndex(next, { align: 'auto' })
    }
  } else if (event.key === 'Enter' && activeIndex.value >= 0) {
    const row = flatRows.value[activeIndex.value]
    if (row?.kind === 'option' && row.option) {
      event.preventDefault()
      selectOption(row.option)
    }
  }
}

watch(() => flatRows.value.length, () => {
  if (open.value) {
    void nextTick(() => virtualizer.value.measure())
  }
})

const triggerClass = computed(() =>
  cn(
    'fd-ui-vselect box-border inline-flex items-center justify-between gap-1 w-full min-w-0',
    'bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] font-sans text-left',
    'border border-solid transition-all duration-150 focus:outline-none',
    open.value
      ? 'border-[var(--fd-primary)] shadow-[var(--fd-focus-ring)]'
      : 'border-[var(--fd-border-default)] hover:border-[var(--fd-border-strong)] focus:border-[var(--fd-primary)] focus:shadow-[var(--fd-focus-ring)]',
    props.size === 'sm'
      ? (props.collapseTags || !props.multiple
        ? 'h-[var(--fd-control-height-sm)] px-2 py-0 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-md)]'
        : 'min-h-[var(--fd-control-height-sm)] px-2 py-0.5 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-md)]')
      : (props.collapseTags || !props.multiple
        ? 'h-[var(--fd-control-height)] px-2.5 py-0 text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]'
        : 'min-h-[var(--fd-control-height)] px-2.5 py-0.5 text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]'),
    props.disabled ? 'opacity-60 cursor-not-allowed bg-[var(--fd-bg-subtle)]' : 'cursor-pointer',
    attrs.class as string | undefined
  )
)

const passthroughAttrs = computed(() => {
  const { class: _class, style: _style, ...rest } = attrs
  return rest
})

const contentStyle = computed<CSSProperties>(() => {
  // Sample visible labels so narrow grid cells do not clip long option text inside absolute virtual rows.
  let maxVisualChars = 0
  const sampleLimit = Math.min(flatRows.value.length, 60)
  for (let i = 0; i < sampleLimit; i += 1) {
    const label = flatRows.value[i]?.label || ''
    let units = 0
    for (let j = 0; j < label.length; j += 1) {
      units += label.charCodeAt(j) > 255 ? 1.8 : 1
    }
    if (units > maxVisualChars) {
      maxVisualChars = units
    }
  }
  const estimatedWidth = maxVisualChars > 0 ? Math.ceil(maxVisualChars * 7.5 + 48) : 180
  const baseMinWidth = Math.max(triggerWidth.value > 0 ? triggerWidth.value : 180, Math.min(estimatedWidth, 420), 180)
  const base: CSSProperties = {
    zIndex: zIndex.value,
    minWidth: `${baseMinWidth}px`,
    maxWidth: 'calc(100vw - 24px)'
  }
  if (props.popperStyle && typeof props.popperStyle === 'object') {
    return { ...base, ...props.popperStyle }
  }
  return base
})

defineExpose({
  open: () => handleOpenChange(true),
  close: () => handleOpenChange(false),
  focus: () => triggerRef.value?.focus()
})
</script>

<template>
  <PopoverRoot :open="open" @update:open="handleOpenChange">
    <PopoverTrigger as-child>
      <button
        ref="triggerRef"
        type="button"
        :id="id"
        :name="name"
        :disabled="disabled"
        :class="triggerClass"
        :style="(attrs.style as CSSProperties | undefined)"
        role="combobox"
        :aria-expanded="open"
        data-fd-virtualized="true"
        v-bind="passthroughAttrs"
        @keydown="handleKeydown"
      >
        <span class="flex flex-1 flex-wrap items-center gap-1 min-w-0 overflow-hidden">
          <slot v-if="multiple && hasValue && $slots.tag" name="tag" />
          <template v-else-if="multiple && hasValue">
            <span
              v-for="tag in visibleTags"
              :key="String(tag.value)"
              class="inline-flex items-center gap-0.5 max-w-[140px] h-[18px] px-1.5 rounded-[var(--fd-radius-xs)] bg-[var(--fd-bg-subtle)] text-[var(--fd-text-primary)] text-[11px] leading-none"
            >
              <span class="truncate">{{ tag.label }}</span>
              <span
                v-if="!disabled"
                role="button"
                aria-label="移除"
                class="inline-flex items-center justify-center rounded-full opacity-60 hover:opacity-100 cursor-pointer"
                @click.stop="removeTag(tag.value)"
              >
                <X :size="10" aria-hidden="true" />
              </span>
            </span>
            <span
              v-if="overflowTagCount > 0"
              class="inline-flex items-center h-[18px] px-1.5 rounded-[var(--fd-radius-xs)] bg-[var(--fd-primary-soft)] text-[var(--fd-tag-text)] text-[11px] font-medium leading-none"
            >
              +{{ overflowTagCount }}
            </span>
          </template>
          <span
            v-else-if="!multiple && hasValue"
            class="truncate text-[var(--fd-text-primary)]"
          >
            {{ singleDisplayLabel }}
          </span>
          <span
            v-else
            class="truncate text-[var(--fd-text-placeholder)]"
          >
            {{ placeholder }}
          </span>
        </span>
        <span class="inline-flex shrink-0 items-center gap-0.5 text-[var(--fd-text-muted)]">
          <Loader2 v-if="loading" :size="12" class="animate-spin" aria-hidden="true" />
          <span
            v-else-if="clearable && hasValue && !disabled"
            role="button"
            aria-label="清空"
            class="inline-flex items-center justify-center p-0.5 rounded-full hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)]"
            @click.stop="handleClear"
          >
            <X :size="12" aria-hidden="true" />
          </span>
          <ChevronDown
            :size="13"
            aria-hidden="true"
            class="transition-transform duration-150"
            :class="{ 'rotate-180': open }"
          />
        </span>
      </button>
    </PopoverTrigger>

    <PopoverPortal :to="portalTarget">
      <PopoverContent
        side="bottom"
        align="start"
        :side-offset="4"
        :collision-padding="8"
        :class="cn(
          'fd-ui-vselect-content box-border overflow-hidden rounded-[var(--fd-radius-lg)]',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)]',
          'border border-solid border-[var(--fd-border-subtle)] shadow-[var(--fd-shadow-popover)]',
          popperClass
        )"
        :style="contentStyle"
        @fd-option-selected="!multiple && handleOpenChange(false)"
        @keydown="handleKeydown"
      >
        <div v-if="$slots.header" ref="contentHeaderRef" class="border-0 border-b border-solid border-[var(--fd-border-subtle)] px-3 py-0.5">
          <slot name="header" />
        </div>
        <div
          v-else-if="filterable"
          class="flex items-center gap-1.5 px-2 py-1.5 border-0 border-b border-solid border-[var(--fd-border-subtle)]"
        >
          <Search :size="13" class="shrink-0 text-[var(--fd-text-muted)]" aria-hidden="true" />
          <input
            ref="searchInputRef"
            :value="searchQuery"
            type="text"
            placeholder="搜索选项..."
            class="w-full min-w-0 border-0 bg-transparent text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-primary)] placeholder:text-[var(--fd-text-muted)] outline-none"
            @input="handleSearchInput"
          />
          <button
            v-if="searchQuery"
            type="button"
            aria-label="清空搜索"
            class="inline-flex items-center justify-center border-0 bg-transparent p-0.5 text-[var(--fd-text-muted)] hover:text-[var(--fd-text-primary)] cursor-pointer"
            @click="searchQuery = ''; remote && remoteMethod ? remoteMethod('') : filterMethod?.('')"
          >
            <X :size="12" aria-hidden="true" />
          </button>
        </div>

        <div
          v-if="loading && flatRows.length === 0"
          class="flex items-center justify-center gap-1.5 py-6 text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-muted)]"
        >
          <Loader2 :size="14" class="animate-spin" aria-hidden="true" />
          <span>加载中…</span>
        </div>
        <div
          v-else-if="flatRows.length === 0"
          class="py-6 text-center text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-muted)]"
        >
          {{ emptyText }}
        </div>
        <div
          v-else
          ref="listContainerRef"
          class="max-h-[260px] overflow-y-auto p-1"
          role="listbox"
          :aria-multiselectable="multiple || undefined"
          @mouseleave="activeIndex = -1"
        >
          <div :style="{ height: `${totalSize}px`, width: '100%', position: 'relative' }">
            <div
              v-for="vItem in virtualItems"
              :key="flatRows[vItem.index].key"
              :style="{
                position: 'absolute',
                top: 0,
                left: 0,
                width: '100%',
                height: `${vItem.size}px`,
                transform: `translateY(${vItem.start}px)`
              }"
            >
              <div
                v-if="flatRows[vItem.index].kind === 'group'"
                class="flex items-center h-full px-2 text-[11px] font-semibold text-[var(--fd-text-muted)] select-none"
              >
                {{ flatRows[vItem.index].label }}
              </div>
              <div
                v-else
                role="option"
                :title="flatRows[vItem.index].label"
                :aria-selected="isOptionSelected(flatRows[vItem.index].option!)"
                :aria-disabled="flatRows[vItem.index].option!.disabled || undefined"
                :class="cn(
                  'flex items-center justify-between gap-2 h-full px-2 rounded-[var(--fd-radius-xs)] text-[length:var(--fd-font-size-xs)] select-none',
                  flatRows[vItem.index].option!.disabled
                    ? 'opacity-45 cursor-not-allowed'
                    : 'cursor-pointer',
                  !isOptionSelected(flatRows[vItem.index].option!) && activeIndex === vItem.index && 'bg-[var(--fd-bg-subtle)]',
                  isOptionSelected(flatRows[vItem.index].option!) && 'text-[var(--fd-primary)] font-medium bg-[var(--fd-primary-soft)]'
                )"
                @click="activeIndex = -1; selectOption(flatRows[vItem.index].option!)"
                @mouseenter="activeIndex = vItem.index"
              >
                <span class="flex-1 min-w-0 truncate">
                  <slot name="default" :item="flatRows[vItem.index].option!">
                    {{ flatRows[vItem.index].label }}
                  </slot>
                </span>
                <Check
                  v-if="isOptionSelected(flatRows[vItem.index].option!)"
                  :size="13"
                  class="shrink-0 text-[var(--fd-primary)]"
                  aria-hidden="true"
                />
              </div>
            </div>
          </div>
        </div>
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>
