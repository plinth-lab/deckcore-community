<script setup lang="ts">
import { computed, nextTick, ref, useAttrs, watch, type CSSProperties } from 'vue'
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui'
import { useVirtualizer } from '@tanstack/vue-virtual'
import { Check, ChevronDown, ChevronRight, Minus, Search, X } from '@lucide/vue'
import { cn } from './lib/utils'
import { useFdOverlayLayer } from './lib/overlayLayer'

defineOptions({
  name: 'FdVirtualTreeSelect',
  inheritAttrs: false
})

export interface FdTreePropsMap {
  value?: string
  label?: string
  children?: string
  disabled?: string
}

interface FlatTreeNode {
  key: string
  value: string | number
  label: string
  level: number
  disabled: boolean
  hasChildren: boolean
  isLeaf: boolean
  raw: any
  leafValues: Array<string | number>
}

const props = withDefaults(defineProps<{
  modelValue?: unknown
  data?: ReadonlyArray<any>
  props?: FdTreePropsMap | Record<string, unknown> | any
  nodeKey?: string
  multiple?: boolean
  showCheckbox?: boolean
  checkStrictly?: boolean
  clearable?: boolean
  filterable?: boolean
  collapseTags?: boolean
  maxCollapseTags?: number
  defaultExpandAll?: boolean
  defaultExpandedKeys?: ReadonlyArray<string | number>
  disabled?: boolean
  placeholder?: string
  emptyText?: string
  itemHeight?: number
  size?: 'sm' | 'md'
  popperClass?: string
  popperStyle?: string | CSSProperties
  id?: string
  name?: string
  to?: string | HTMLElement
}>(), {
  data: () => [],
  nodeKey: 'value',
  multiple: false,
  showCheckbox: false,
  checkStrictly: false,
  clearable: false,
  filterable: false,
  collapseTags: false,
  maxCollapseTags: 1,
  defaultExpandAll: false,
  disabled: false,
  placeholder: '请选择',
  emptyText: '暂无匹配项',
  itemHeight: 30,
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
const expandedKeys = ref<Set<string>>(new Set((props.defaultExpandedKeys || []).map((k) => String(k))))
const collapsedKeys = ref<Set<string>>(new Set())
const listContainerRef = ref<HTMLElement | null>(null)
const searchInputRef = ref<HTMLInputElement | null>(null)
const contentHeaderRef = ref<HTMLElement | null>(null)
const triggerRef = ref<HTMLElement | null>(null)
const triggerWidth = ref(0)

watch(
  () => props.defaultExpandedKeys,
  (keys) => {
    if (Array.isArray(keys)) {
      expandedKeys.value = new Set(keys.map((k) => String(k)))
      collapsedKeys.value = new Set()
    }
  },
  { deep: false }
)

const valueField = computed(() => props.props?.value || props.nodeKey || 'value')
const labelField = computed(() => props.props?.label || 'label')
const childrenField = computed(() => props.props?.children || 'children')
const disabledField = computed(() => props.props?.disabled || 'disabled')

function collectLeafValues(node: Record<string, unknown>): Array<string | number> {
  const children = node[childrenField.value]
  if (Array.isArray(children) && children.length > 0) {
    const acc: Array<string | number> = []
    for (const child of children as Array<Record<string, unknown>>) {
      acc.push(...collectLeafValues(child))
    }
    return acc
  }
  const disabled = Boolean(node[disabledField.value])
  if (disabled) return []
  const val = node[valueField.value] as string | number | undefined
  return val !== undefined && val !== null ? [val] : []
}

const labelByKey = computed(() => {
  const map = new Map<string, string>()
  const walk = (nodes: ReadonlyArray<Record<string, unknown>>) => {
    for (const n of nodes) {
      const val = n[valueField.value]
      if (val !== undefined && val !== null) {
        map.set(String(val), String(n[labelField.value] ?? val))
      }
      const children = n[childrenField.value]
      if (Array.isArray(children) && children.length > 0) {
        walk(children as Array<Record<string, unknown>>)
      }
    }
  }
  walk(props.data || [])
  return map
})

function filterTree(nodes: ReadonlyArray<Record<string, unknown>>, q: string): Array<Record<string, unknown>> {
  if (!q) return [...nodes]
  const out: Array<Record<string, unknown>> = []
  for (const n of nodes) {
    const label = String(n[labelField.value] ?? '').toLowerCase()
    const val = String(n[valueField.value] ?? '').toLowerCase()
    const rawChildren = Array.isArray(n[childrenField.value])
      ? (n[childrenField.value] as Array<Record<string, unknown>>)
      : []
    const matchedChildren = filterTree(rawChildren, q)
    if (label.includes(q) || val.includes(q) || matchedChildren.length > 0) {
      out.push(
        matchedChildren.length > 0 && !label.includes(q) && !val.includes(q)
          ? { ...n, [childrenField.value]: matchedChildren }
          : n
      )
    }
  }
  return out
}

const fullLeafValuesByKey = computed(() => {
  const map = new Map<string, Array<string | number>>()
  const walk = (nodes: ReadonlyArray<Record<string, unknown>>) => {
    for (const n of nodes) {
      const val = n[valueField.value]
      if (val !== undefined && val !== null) {
        map.set(String(val), collectLeafValues(n))
      }
      const children = n[childrenField.value]
      if (Array.isArray(children) && children.length > 0) {
        walk(children as Array<Record<string, unknown>>)
      }
    }
  }
  walk(props.data || [])
  return map
})

function isBranchExpanded(key: string): boolean {
  if (searchQuery.value.trim()) return true
  if (props.defaultExpandAll) return !collapsedKeys.value.has(key)
  return expandedKeys.value.has(key)
}

const visibleNodes = computed<FlatTreeNode[]>(() => {
  const q = searchQuery.value.trim().toLowerCase()
  const source = filterTree(props.data || [], q)
  const out: FlatTreeNode[] = []
  const walk = (nodes: Array<Record<string, unknown>>, level: number) => {
    for (const n of nodes) {
      const rawVal = n[valueField.value] as string | number
      const key = String(rawVal ?? '')
      const children = Array.isArray(n[childrenField.value])
        ? (n[childrenField.value] as Array<Record<string, unknown>>)
        : []
      const hasChildren = children.length > 0
      out.push({
        key,
        value: rawVal,
        label: String(n[labelField.value] ?? rawVal ?? ''),
        level,
        disabled: Boolean(n[disabledField.value]),
        hasChildren,
        isLeaf: !hasChildren,
        raw: n,
        leafValues: fullLeafValuesByKey.value.get(key) ?? collectLeafValues(n)
      })
      if (hasChildren && isBranchExpanded(key)) {
        walk(children, level + 1)
      }
    }
  }
  walk(source, 0)
  return out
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
    count: visibleNodes.value.length,
    getScrollElement: () => listContainerRef.value,
    estimateSize: () => Math.max(24, props.itemHeight),
    overscan: 8
  }))
)

const virtualItems = computed(() => virtualizer.value.getVirtualItems())
const totalSize = computed(() => virtualizer.value.getTotalSize())

function nodeCheckState(node: FlatTreeNode): 'checked' | 'indeterminate' | 'unchecked' {
  if (!props.multiple || props.checkStrictly || node.isLeaf) {
    return selectedKeySet.value.has(node.key) ? 'checked' : 'unchecked'
  }
  if (node.leafValues.length === 0) return 'unchecked'
  let checkedCount = 0
  for (const lv of node.leafValues) {
    if (selectedKeySet.value.has(String(lv))) checkedCount++
  }
  if (checkedCount === 0) return 'unchecked'
  if (checkedCount === node.leafValues.length) return 'checked'
  return 'indeterminate'
}

function toggleExpand(key: string) {
  if (props.defaultExpandAll) {
    const next = new Set(collapsedKeys.value)
    if (next.has(key)) next.delete(key)
    else next.add(key)
    collapsedKeys.value = next
    return
  }
  const next = new Set(expandedKeys.value)
  if (next.has(key)) next.delete(key)
  else next.add(key)
  expandedKeys.value = next
}

function toggleNode(node: FlatTreeNode) {
  if (node.disabled) return
  if (!props.multiple) {
    if (node.hasChildren && !props.checkStrictly) {
      toggleExpand(node.key)
      return
    }
    emit('update:modelValue', node.value)
    emit('change', node.value)
    handleOpenChange(false)
    return
  }
  if (props.checkStrictly || node.isLeaf) {
    const exists = selectedKeySet.value.has(node.key)
    const next = exists
      ? selectedValues.value.filter((v) => String(v) !== node.key)
      : [...selectedValues.value, node.value]
    emit('update:modelValue', next)
    emit('change', next)
    return
  }
  const state = nodeCheckState(node)
  const leafKeys = new Set(node.leafValues.map((v) => String(v)))
  let next: Array<string | number>
  if (state === 'checked') {
    next = selectedValues.value.filter((v) => !leafKeys.has(String(v)))
  } else {
    const existing = new Set(selectedValues.value.map((v) => String(v)))
    next = [...selectedValues.value]
    for (const lv of node.leafValues) {
      if (!existing.has(String(lv))) {
        next.push(lv)
      }
    }
  }
  emit('update:modelValue', next)
  emit('change', next)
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
    searchQuery.value = ''
  }
}

watch(() => visibleNodes.value.length, () => {
  if (open.value) {
    void nextTick(() => virtualizer.value.measure())
  }
})

const triggerClass = computed(() =>
  cn(
    'fd-ui-vtree box-border inline-flex items-center justify-between gap-1 w-full min-w-0',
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
  const base: CSSProperties = {
    zIndex: zIndex.value,
    minWidth: triggerWidth.value > 0 ? `${Math.max(triggerWidth.value, 220)}px` : '220px'
  }
  if (props.popperStyle && typeof props.popperStyle === 'object') {
    return { ...base, ...props.popperStyle }
  }
  return base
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
          <span v-else-if="!multiple && hasValue" class="truncate text-[var(--fd-text-primary)]">
            {{ singleDisplayLabel }}
          </span>
          <span v-else class="truncate text-[var(--fd-text-placeholder)]">
            {{ placeholder }}
          </span>
        </span>
        <span class="inline-flex shrink-0 items-center gap-0.5 text-[var(--fd-text-muted)]">
          <span
            v-if="clearable && hasValue && !disabled"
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
          'fd-ui-vtree-content box-border overflow-hidden rounded-[var(--fd-radius-lg)]',
          'bg-[var(--fd-bg-elevated)] text-[var(--fd-text-primary)]',
          'border border-solid border-[var(--fd-border-subtle)] shadow-[var(--fd-shadow-popover)]',
          popperClass
        )"
        :style="contentStyle"
        @fd-option-selected="!multiple && handleOpenChange(false)"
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
            v-model="searchQuery"
            type="text"
            placeholder="搜索节点..."
            class="w-full min-w-0 border-0 bg-transparent text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-primary)] placeholder:text-[var(--fd-text-muted)] outline-none"
          />
          <button
            v-if="searchQuery"
            type="button"
            aria-label="清空搜索"
            class="inline-flex items-center justify-center border-0 bg-transparent p-0.5 text-[var(--fd-text-muted)] hover:text-[var(--fd-text-primary)] cursor-pointer"
            @click="searchQuery = ''"
          >
            <X :size="12" aria-hidden="true" />
          </button>
        </div>

        <div
          v-if="visibleNodes.length === 0"
          class="py-6 text-center text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-muted)]"
        >
          {{ emptyText }}
        </div>
        <div
          v-else
          ref="listContainerRef"
          class="max-h-[280px] overflow-y-auto p-1"
          role="tree"
        >
          <div :style="{ height: `${totalSize}px`, width: '100%', position: 'relative' }">
            <div
              v-for="vItem in virtualItems"
              :key="`${visibleNodes[vItem.index].level}:${visibleNodes[vItem.index].key}`"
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
                class="flex items-center gap-1 h-full pr-2 rounded-[var(--fd-radius-xs)] text-[length:var(--fd-font-size-xs)] select-none hover:bg-[var(--fd-bg-subtle)]"
                :class="{
                  'opacity-45 cursor-not-allowed': visibleNodes[vItem.index].disabled,
                  'cursor-pointer': !visibleNodes[vItem.index].disabled
                }"
                :style="{ paddingLeft: `${visibleNodes[vItem.index].level * 16 + 6}px` }"
                @click="visibleNodes[vItem.index].hasChildren && !showCheckbox && !checkStrictly ? toggleExpand(visibleNodes[vItem.index].key) : toggleNode(visibleNodes[vItem.index])"
              >
                <button
                  v-if="visibleNodes[vItem.index].hasChildren"
                  type="button"
                  aria-label="展开或收起"
                  class="inline-flex shrink-0 items-center justify-center w-4 h-4 border-0 bg-transparent p-0 text-[var(--fd-text-muted)] hover:text-[var(--fd-text-primary)] cursor-pointer"
                  @click.stop="toggleExpand(visibleNodes[vItem.index].key)"
                >
                  <ChevronDown
                    v-if="isBranchExpanded(visibleNodes[vItem.index].key)"
                    :size="12"
                    aria-hidden="true"
                  />
                  <ChevronRight v-else :size="12" aria-hidden="true" />
                </button>
                <span v-else class="inline-block w-4 shrink-0" />

                <span
                  v-if="multiple || showCheckbox"
                  class="inline-flex shrink-0 items-center justify-center w-3.5 h-3.5 rounded-[3px] border border-solid transition-colors"
                  :class="nodeCheckState(visibleNodes[vItem.index]) !== 'unchecked'
                    ? 'bg-[var(--fd-primary)] border-[var(--fd-primary)] text-white'
                    : 'bg-[var(--fd-bg-surface)] border-[var(--fd-border-strong)]'"
                  @click.stop="toggleNode(visibleNodes[vItem.index])"
                >
                  <Check v-if="nodeCheckState(visibleNodes[vItem.index]) === 'checked'" :size="10" aria-hidden="true" />
                  <Minus v-else-if="nodeCheckState(visibleNodes[vItem.index]) === 'indeterminate'" :size="10" aria-hidden="true" />
                </span>

                <span class="flex-1 min-w-0 truncate">
                  <slot
                    name="default"
                    :node="{
                      level: visibleNodes[vItem.index].level + 1,
                      isLeaf: visibleNodes[vItem.index].isLeaf,
                      label: visibleNodes[vItem.index].label,
                      data: visibleNodes[vItem.index].raw
                    }"
                    :data="visibleNodes[vItem.index].raw"
                  >
                    {{ visibleNodes[vItem.index].label }}
                  </slot>
                </span>
              </div>
            </div>
          </div>
        </div>
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>
