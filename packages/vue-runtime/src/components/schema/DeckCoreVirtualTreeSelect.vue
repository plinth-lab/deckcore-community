<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useVirtualizer } from '@tanstack/vue-virtual'
import { Check, ChevronDown, ChevronRight, Minus } from 'lucide-vue-next'
import { vOptionRow, type OptionRowBinding } from '../../directives/optionRow'
import type { FlowDeskOption } from '../../schema/types'
import { FD_SELECT_ALL_VALUE, buildSelectDisplayState, normalizeTreeSelectValues } from '../../services/selectDisplay'
import { SelectControlRuntime } from '../../runtime/options/SelectControlRuntime'
import { FdPopover } from '../../ui'

defineOptions({ name: 'DeckCoreVirtualTreeSelect' })

type VirtualTreeModelValue = string | number | Array<string | number> | null | undefined

interface FlatNode {
  key: string
  level: number
  hasChildren: boolean
  option: FlowDeskOption
  leafValues: Array<string | number>
}

const props = withDefaults(defineProps<{
  controlKey: string
  inputId?: string
  inputName?: string
  options?: FlowDeskOption[]
  modelValue?: VirtualTreeModelValue
  multiple?: boolean
  disabled?: boolean
  popoverWidth?: number
  placeholder?: string
  defaultExpandedKeys?: Array<string | number>
  defaultExpandAll?: boolean
  optionRowBinding?: (option: FlowDeskOption) => OptionRowBinding
}>(), {
  inputId: '',
  inputName: '',
  options: () => [],
  modelValue: () => [],
  multiple: true,
  disabled: false,
  popoverWidth: 350,
  placeholder: '请选择',
  defaultExpandedKeys: () => [],
  defaultExpandAll: false
})

const emit = defineEmits<{
  'node-click': [option: FlowDeskOption]
  'node-contextmenu': [event: MouseEvent, option: FlowDeskOption]
}>()

const selectControlRuntime = new SelectControlRuntime()
const visible = ref(false)
const listRef = ref<HTMLElement | null>(null)

const query = computed({
  get: () => selectControlRuntime.query(props.controlKey),
  set: (value: string) => selectControlRuntime.setQuery(props.controlKey, value)
})

const treeData = computed<FlowDeskOption[]>(() =>
  selectControlRuntime.filteredTreeOptions(props.controlKey, props.options, props.multiple)
)

const checkedKeySet = computed(() => {
  if (!props.multiple) {
    return new Set(normalizeTreeSelectValues(props.modelValue, props.options).slice(0, 1).map(String))
  }
  const state = buildSelectDisplayState(props.modelValue, props.options)
  const list = state.allSelected ? [FD_SELECT_ALL_VALUE, ...state.values] : state.values
  return new Set(list.map(String))
})

const expandedKeySet = computed(() => {
  const keys = selectControlRuntime.expandedTreeKeys(
    props.controlKey,
    props,
    props.options,
    props.multiple
  )
  return new Set(keys.map(String))
})

function collectLeafValues(opt: FlowDeskOption): Array<string | number> {
  if (Array.isArray(opt.children) && opt.children.length > 0) {
    const out: Array<string | number> = []
    for (const c of opt.children) out.push(...collectLeafValues(c))
    return out
  }
  return opt.disabled ? [] : [opt.value]
}

const flatNodes = computed<FlatNode[]>(() => {
  const out: FlatNode[] = []
  const hasQuery = query.value.trim().length > 0
  const walk = (nodes: FlowDeskOption[], level: number) => {
    for (const opt of nodes) {
      const children = Array.isArray(opt.children) ? opt.children : []
      const hasChildren = children.length > 0
      const key = String(opt.value)
      out.push({
        key,
        level,
        hasChildren,
        option: opt,
        leafValues: collectLeafValues(opt)
      })
      if (hasChildren && (hasQuery || props.defaultExpandAll || expandedKeySet.value.has(key))) {
        walk(children, level + 1)
      }
    }
  }
  walk(treeData.value, 0)
  return out
})

const virtualizer = useVirtualizer(
  computed(() => ({
    count: flatNodes.value.length,
    getScrollElement: () => listRef.value,
    estimateSize: () => 32,
    overscan: 8
  }))
)
const virtualItems = computed(() => virtualizer.value.getVirtualItems())
const totalSize = computed(() => virtualizer.value.getTotalSize())

function hasSelectedValue() {
  const v = props.modelValue
  return !(v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0))
}

function checkState(node: FlatNode): 'checked' | 'indeterminate' | 'unchecked' {
  if (!node.hasChildren || !props.multiple) {
    return checkedKeySet.value.has(node.key) ? 'checked' : 'unchecked'
  }
  if (node.leafValues.length === 0) return 'unchecked'
  let count = 0
  for (const lv of node.leafValues) {
    if (checkedKeySet.value.has(String(lv))) count++
  }
  if (count === 0) return 'unchecked'
  if (count === node.leafValues.length) return 'checked'
  return 'indeterminate'
}

function toggleExpand(node: FlatNode) {
  const isExp = expandedKeySet.value.has(node.key)
  selectControlRuntime.setTreeNodeExpanded(props.controlKey, node.option.value, !isExp)
}

function handleNodeClick(option: FlowDeskOption) {
  if (!props.disabled && option && typeof option === 'object') {
    emit('node-click', option)
  }
}

function handleNodeContextMenu(event: MouseEvent, option: FlowDeskOption) {
  if (!props.disabled && option && typeof option === 'object') {
    emit('node-contextmenu', event, option)
  }
}

watch(visible, (open) => {
  if (open) {
    void nextTick(() => virtualizer.value.measure())
  }
})
</script>

<template>
  <FdPopover
    v-model:open="visible"
    side="bottom"
    align="start"
    :side-offset="4"
    :width="popoverWidth"
    :disabled="disabled"
    content-class="fd-form-virtual-tree-select-popper p-0 overflow-hidden rounded-[var(--fd-radius-md)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] border-[var(--fd-border-default)] shadow-[var(--fd-shadow-md)]"
  >
    <template #trigger>
      <div
        :id="inputId || undefined"
        :name="inputName || undefined"
        class="fd-form-virtual-tree-select__trigger"
        :class="{ 'is-focused': visible, 'is-disabled': disabled }"
        data-fd-virtualized="true"
        :data-fd-virtual-tree-key="controlKey"
        role="combobox"
        :tabindex="disabled ? -1 : 0"
        :aria-label="placeholder"
        :aria-disabled="disabled ? 'true' : 'false'"
        @mousedown.stop
      >
        <slot v-if="hasSelectedValue() && $slots.reference" name="reference" />
        <input
          class="fd-form-virtual-tree-select__search-input"
          :value="query"
          :placeholder="hasSelectedValue() && query === '' ? '' : placeholder"
          :disabled="disabled"
          autocomplete="off"
          @input="query = String(($event.target as HTMLInputElement)?.value || '')"
        />
        <span class="fd-form-virtual-tree-select__arrow" aria-hidden="true">⌄</span>
      </div>
    </template>

    <div
      ref="listRef"
      class="fd-form-virtual-tree-select__panel max-h-[320px] overflow-y-auto p-1"
      @pointerdown.stop
      @mousedown.stop
      @click.stop
    >
      <div :style="{ height: `${totalSize}px`, width: '100%', position: 'relative' }">
        <div
          v-for="vItem in virtualItems"
          :key="`${flatNodes[vItem.index].level}:${flatNodes[vItem.index].key}`"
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
            class="flex items-center gap-1 h-full pr-2 rounded-[var(--fd-radius-xs)] text-[length:var(--fd-font-size-xs)] select-none hover:bg-[var(--fd-bg-subtle)] cursor-pointer"
            :style="{ paddingLeft: `${flatNodes[vItem.index].level * 12 + 6}px` }"
          >
            <button
              v-if="flatNodes[vItem.index].hasChildren"
              type="button"
              aria-label="展开或收起"
              class="inline-flex shrink-0 items-center justify-center w-4 h-4 border-0 bg-transparent p-0 text-[var(--fd-text-muted)] cursor-pointer"
              @click.stop="toggleExpand(flatNodes[vItem.index])"
            >
              <ChevronDown
                v-if="query || defaultExpandAll || expandedKeySet.has(flatNodes[vItem.index].key)"
                :size="12"
              />
              <ChevronRight v-else :size="12" />
            </button>
            <span v-else class="inline-block w-4 shrink-0" />

            <span
              v-if="multiple"
              class="inline-flex shrink-0 items-center justify-center w-3.5 h-3.5 rounded-[3px] border border-solid"
              :class="checkState(flatNodes[vItem.index]) !== 'unchecked'
                ? 'bg-[var(--fd-primary)] border-[var(--fd-primary)] text-white'
                : 'bg-[var(--fd-bg-surface)] border-[var(--fd-border-strong)]'"
              @click.stop="handleNodeClick(flatNodes[vItem.index].option)"
            >
              <Check v-if="checkState(flatNodes[vItem.index]) === 'checked'" :size="10" />
              <Minus v-else-if="checkState(flatNodes[vItem.index]) === 'indeterminate'" :size="10" />
            </span>

            <span
              class="fd-form-virtual-tree-select__node flex-1 min-w-0 truncate"
              v-option-row="(optionRowBinding ? optionRowBinding(flatNodes[vItem.index].option) : undefined) as any"
              @click.stop.prevent="handleNodeClick(flatNodes[vItem.index].option)"
              @contextmenu.prevent.stop="handleNodeContextMenu($event, flatNodes[vItem.index].option)"
            >
              {{ flatNodes[vItem.index].option.label }}
            </span>
          </div>
        </div>
      </div>
    </div>
  </FdPopover>
</template>
