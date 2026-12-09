<script setup lang="ts">
/** Public search form boundary; composes option, selection, panel and rendering owners. */
import { computed, nextTick, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, watch } from 'vue'
import type {
  FlowDeskAction,
  FlowDeskColumn,
  FlowDeskFilter,
  FlowDeskOption,
  FlowDeskPageSchema,
  FlowDeskSearchPreset
} from '../../schema/types'
import type { OptionDataRuntime } from '../../runtime/options/OptionDataRuntime'
import { vOptionRow, type OptionRowBinding } from '../../directives/optionRow'
import type { FlowDeskSearchLayoutItem } from '../../services/searchLayout'
import { FD_SELECT_ALL_VALUE } from '../../services/selectDisplay'
import { isMultiValueField, isCheckboxGroup } from '../../services/searchFormOptionHelpers'
import { useSearchOptionCopyMenu } from '../../composables/useSearchOptionCopyMenu'
import { useSearchFormLayoutAndShortcuts } from '../../composables/useSearchFormLayoutAndShortcuts'
import { useSearchOptionSource } from './useSearchOptionSource'
import { useSearchSelection } from './useSearchSelection'
import { useSearchSelectPanel } from './useSearchSelectPanel'
import DeckCoreSearchFields from './DeckCoreSearchFields.vue'
import { Bookmark, ChevronDown, Download, FileText, Info, LayoutGrid, RotateCcw, Search } from '@lucide/vue'
import { FdButton, FdCheckbox, FdDropdown, FdInput, FdPopover, FdSwitch, FdTooltip, FdVirtualSelect } from '../../ui'
import { listRegisteredToolbarWidgets, type FlowDeskToolbarWidget } from '../../sdk/pluginRegistry'
import { flowDeskConfirm } from '../../services/flowDeskAlert'
import { buttonType } from '../../services/searchFormOptionHelpers'
import { useSearchColumnSelect } from '../../composables/useSearchColumnSelect'

import DeckCoreOptionCopyMenu from './DeckCoreOptionCopyMenu.vue'

defineOptions({ name: 'DeckCoreSearchForm' })

const props = withDefaults(defineProps<{
  filters: FlowDeskFilter[]
  values: Record<string, unknown>
  loading?: boolean
  columnPrefsEnabled?: boolean
  searchPresetsEnabled?: boolean
  hasDescription?: boolean
  orderedColumns?: FlowDeskColumn[]
  visibleColumnKeys?: string[]
  toolbarActions?: FlowDeskAction[]
  selectedRowCount?: number
  lockedColumnKeys?: string[]
  presetTags?: FlowDeskSearchPreset[]
  activePresetKey?: string
  exportEnabled?: boolean
  exportFormats?: string[]
  reportChartsEnabled?: boolean
  chartOpen?: boolean
  copilotEnabled?: boolean
  optionPinScope?: string
  fullySelectedFilterKeys?: string[]
  subjectCacheKey?: string
  optionDataRuntime?: OptionDataRuntime
  remoteOptionPrefetchReady?: boolean
  searchWidth?: number
  pageSchema?: FlowDeskPageSchema
}>(), {
  remoteOptionPrefetchReady: true
})

const emit = defineEmits<{
  (event: 'set-filter', key: string, value: unknown): void
  (event: 'search'): void
  (event: 'reset'): void
  (event: 'toolbar-action', action: FlowDeskAction): void
  (event: 'column-visible-keys-change', columnKeys: string[]): void
  (event: 'save-search-preset', payload: string | { name: string; includeLayout?: boolean }): void
  (event: 'apply-search-preset', preset: FlowDeskSearchPreset | Record<string, unknown>): void
  (event: 'delete-search-preset', key: string): void
  (event: 'show-table-description'): void
  (event: 'chart-open-change', open: boolean): void
  (event: 'open-copilot'): void
  (event: 'fully-selected-keys-change', keys: string[]): void
}>()

const source = useSearchOptionSource(props, {
  setFilter: (key, value) => emit('set-filter', key, value),
  fullySelectedKeys: (keys) => emit('fully-selected-keys-change', keys)
})
const selection = useSearchSelection(props, source, (key, value) => emit('set-filter', key, value))
// The closures run after setup; layout and dropdowns share the same section lifecycle.
const layout = useSearchFormLayoutAndShortcuts({
  filters: () => props.filters,
  searchWidth: () => props.searchWidth,
  get openVirtualTreePopovers() {
    return panel.openVirtualTreePopovers
  },
  setSelectQuery: (field, value) => panel.setSelectQuery(field, value),
  detachOptionPanelWidth: (key) => panel.detachOptionPanelWidth(key),
  closeVirtualTreePopoverOnOutside: (event) => panel.closeVirtualTreePopoverOnOutside(event),
  onSearch: () => emit('search'),
  onSelectorRefreshTick: source.refreshSessionSelectors,
  isDisposed: source.isDisposed
})
const panel = useSearchSelectPanel(props, source, selection, layout.searchPanelRef, layout.blurActiveSearchControl)
const { searchPanelRef, searchMaxRowWidth, layoutRows } = layout
const {
  optionMenuHost, optionMenuField, optionCopyMenu, openOptionCopyMenu,
  optionCopyMenuActions, disposeOptionCopyMenu
} = useSearchOptionCopyMenu({ onTogglePin: selection.toggleOptionPin })
const { isOptionPinned } = selection

function optionRowBindings(field: FlowDeskFilter, option: FlowDeskOption): OptionRowBinding {
  return {
    pinned: selection.isOptionPinned(field, option),
    disabled: !!option.disabled,
    contextmenu: (event) => openOptionCopyMenu(event, option, field),
    select: isMultiValueField(field) ? undefined : () => selection.handleOptionTextClick(field, option)
  }
}

function activateSearchInteractions() {
  layout.scheduleSearchMaxRowWidth()
  layout.bindSearchInteractions()
}

onMounted(activateSearchInteractions)
onActivated(activateSearchInteractions)
onDeactivated(() => {
  layout.cancelScheduledSearchMaxRowWidth()
  layout.unbindSearchInteractions()
})
watch([() => props.searchWidth, () => props.filters], layout.scheduleSearchMaxRowWidth, { flush: 'post' })
onBeforeUnmount(() => {
  layout.cancelScheduledSearchMaxRowWidth()
  layout.stopSelectorRefreshTimer()
  layout.unbindSearchInteractions()
  disposeOptionCopyMenu()
})
const { selectControlRuntime, selectSearchRefSetter, focusSelectSearch } = panel
const { optionPinRevision, optionPinScope } = selection
const DEFAULT_VIRTUAL_OPTION_THRESHOLD = 200
const beforeToolbarWidgets = computed(() => listRegisteredToolbarWidgets(props.pageSchema, 'before'))
const afterToolbarWidgets = computed(() => listRegisteredToolbarWidgets(props.pageSchema, 'after'))

function resolveToolbarWidgetComponent(widget: FlowDeskToolbarWidget) {
  if (widget.component) {
    return widget.component
  }
  return () => {
    if (!props.pageSchema || !widget.render) {
      return null
    }
    return widget.render({
      schema: props.pageSchema,
      filters: props.values,
      selectedRowCount: props.selectedRowCount || 0,
      loading: Boolean(props.loading)
    })
  }
}
const presetPopoverOpen = ref(false)
const presetName = ref('')
const presetIncludeLayout = ref(true)
const presetInputRef = ref<{ focus?: () => void }>()
const columnPinField: FlowDeskFilter = { key: '__columns', type: 'multiSelect' }
const presetTags = computed(() => (props.presetTags || []).slice(0, 10))
const exportAction = computed<FlowDeskAction>(() => ({
  key: 'export',
  label: '导出',
  scope: 'toolbar',
  type: 'export'
}))
const exportEnabled = computed(() => props.exportEnabled === true)
const exportFormatOptions = computed(() => {
  const formats = (props.exportFormats || ['excel']).map((format) => String(format).toLowerCase())
  const normalized = formats.map((format) => format === 'xlsx' ? 'excel' : format)
  const unique = normalized.filter((format, index) => normalized.indexOf(format) === index)
  const valid = unique.filter((format) => format === 'excel' || format === 'csv')
  // Excel is the stable default and the first visible choice even when a
  // schema was assembled by a legacy caller in CSV-first order.
  const ordered = valid.includes('excel')
    ? ['excel', ...valid.filter((format) => format !== 'excel')]
    : valid
  return (ordered.length ? ordered : ['excel']).map((format) => ({
    value: format,
    label: format === 'csv' ? '导出 CSV' : '导出 Excel'
  }))
})
const middleToolbarActions = computed(() => (props.toolbarActions || [])
  .filter((action) => action.type !== 'export' && action.key !== 'export'))

function handleExportCommand(format: string) {
  emit('toolbar-action', { ...exportAction.value, exportFormat: format })
}

const exportDropdownItems = computed(() => exportFormatOptions.value.map((format) => ({
  key: format.value,
  label: format.label
})))

const flatColumnVirtualOptions = computed(() => {
  const cols = filteredColumnOptions.value.map((column) => ({
    label: column.title,
    value: column.key,
    disabled: isVisibilityLocked(column)
  }))
  return cols.length ? [{ label: '全选', value: '__fd_all__' }, ...cols] : []
})
function toolbarButtonVariant(action: FlowDeskAction): 'default' | 'primary' | 'danger' | 'secondary' {
  const t: string = buttonType(action)
  if (t === 'primary') return 'primary'
  if (t === 'danger') return 'danger'
  if (t === 'success' || t === 'warning') return 'secondary'
  return 'default'
}

/** Keeps batch commands inert until the table has a concrete selection. */
function isToolbarActionDisabled(action: FlowDeskAction) {
  return action.enabled === false
    || props.loading === true
    || (action.requiresSelection === true && !props.selectedRowCount)
}

function toolbarActionDisabledReason(action: FlowDeskAction) {
  if (action.enabled === false) {
    return action.disabledReason || ''
  }
  if (action.requiresSelection === true && !props.selectedRowCount) {
    return action.disabledReason || '请先选择数据'
  }
  return ''
}

const {
  columnSelectModelValue,
  visibleColumnSelectTags,
  hiddenColumnSelectTagCount,
  virtualizeColumnSelect,
  virtualColumnOptions,
  columnSelectQuery,
  filteredColumnOptions,
  virtualColumnOptionsFiltered,
  removeColumnSelectTag,
  isVisibilityLocked,
  emitVisibleColumns,
  setColumnSelectQuery,
  columnSelectFilterMethod,
  handleColumnSelectVisibleChange
} = useSearchColumnSelect({
  getOrderedColumns: () => props.orderedColumns || [],
  getVisibleColumnKeys: () => props.visibleColumnKeys || [],
  getLockedColumnKeys: () => props.lockedColumnKeys || [],
  selectControlRuntime,
  optionPinRevision,
  getOptionPinScope: () => optionPinScope(),
  virtualOptionThreshold: DEFAULT_VIRTUAL_OPTION_THRESHOLD,
  onFocusSelectSearch: (field) => focusSelectSearch(field),
  onVisibleKeysChange: (keys) => emit('column-visible-keys-change', keys)
})
async function deleteSearchPreset(key: string) {
  if (await flowDeskConfirm('确认删除这个组合缓存吗？', '删除组合缓存', {
    icon: 'warning',
    confirmButtonText: '删除'
  })) {
    emit('delete-search-preset', key)
  }
}

async function handlePresetPopoverToggle(open: boolean) {
  presetPopoverOpen.value = open
  if (!open) {
    presetName.value = ''
    return
  }
  presetName.value = ''
  await nextTick()
  presetInputRef.value?.focus?.()
}

function commitSearchPreset() {
  const name = presetName.value.trim()
  if (!name) {
    return
  }
  presetPopoverOpen.value = false
  presetName.value = ''
  emit('save-search-preset', {
    name,
    includeLayout: presetIncludeLayout.value
  })
}

function fieldItemStyle(
  item: FlowDeskSearchLayoutItem,
  row: FlowDeskSearchLayoutItem[] = [],
  itemIndex = 0
) {
  if (isCheckboxGroup(item.field)) {
    const precedingWidth = row
      .slice(0, itemIndex)
      .reduce((sum, prev) => sum + prev.width + 8, 0)
    const remainingBudget = Math.max(220, searchMaxRowWidth.value - precedingWidth)
    const isTrailing = row.length === 0 || itemIndex === row.length - 1
    // Single-row filters can size naturally within the row budget; multi-row trailing checkbox
    // groups wrap cleanly inside remainingBudget instead of pushing horizontal scrollbars.
    if (layoutRows.value.length <= 1) {
      return {
        width: 'auto',
        maxWidth: `${remainingBudget}px`
      }
    }
    return {
      minWidth: `${Math.min(item.width, remainingBudget)}px`,
      width: isTrailing ? 'auto' : `${Math.min(item.width, remainingBudget)}px`,
      maxWidth: `${remainingBudget}px`
    }
  }
  return {
    width: `${item.width}px`
  }
}

source.start()
</script>

<template>
  <section
    ref="searchPanelRef"
    class="fd-search-panel"
    :style="{ '--fd-search-row-width': `${searchMaxRowWidth}px` }"
  >
    <DeckCoreSearchFields
      :filters="filters"
      :values="values"
      :layout-rows="layoutRows"
      :field-item-style="fieldItemStyle"
      :source="source"
      :selection="selection"
      :panel="panel"
      :option-row-bindings="optionRowBindings"
      :open-option-copy-menu="openOptionCopyMenu"
      @set-filter="(key, value) => emit('set-filter', key, value)"
    />
    <div class="fd-search-tools">
      <template
        v-for="widget in beforeToolbarWidgets"
        :key="`sdk-before-${widget.id}`"
      >
        <component
          :is="resolveToolbarWidgetComponent(widget)"
          :schema="pageSchema"
          :filters="values"
          :selected-row-count="selectedRowCount || 0"
          :loading="Boolean(loading)"
        />
      </template>
      <FdVirtualSelect
        v-if="columnPrefsEnabled"
        :class="[
          'fd-tool-control fd-column-select fd-column-select--fixed-width',
          'fd-search-select fd-search-select--single-line'
        ]"
        data-fd-single-line-select="true"
        :model-value="columnSelectModelValue"
        :options="virtualizeColumnSelect ? virtualColumnOptionsFiltered : flatColumnVirtualOptions"
        :item-height="28"
        multiple
        collapse-tags
        :filterable="false"
        :filter-method="columnSelectFilterMethod"
        placeholder="显示列"
        popper-class="fd-select-options-popper fd-select-options-popper--multi fd-select-options-popper--columns"
        @update:model-value="emitVisibleColumns($event as string[])"
        @visible-change="handleColumnSelectVisibleChange"
      >
        <template #header>
          <div
            class="fd-select-panel__toolbar"
            @pointerdown.stop
            @mousedown.stop
            @click.stop
          >
            <FdInput
              :ref="selectSearchRefSetter('__columns')"
              size="sm"
              class="fd-select-panel__search"
              :model-value="columnSelectQuery"
              placeholder="请选择"
              clearable
              @update:model-value="setColumnSelectQuery(String($event ?? ''))"
            />
          </div>
        </template>
        <template #tag>
          <span class="fd-select-display" data-fd-select-key="__columns">
            <span
              v-for="tag in visibleColumnSelectTags"
              :key="tag.label"
              class="fd-select-display__tag"
            >
              <span class="fd-select-display__tag-label">{{ tag.label }}</span>
              <button
                v-if="tag.removable"
                class="fd-select-display__tag-remove"
                type="button"
                :aria-label="`删除${tag.label}`"
                @click.stop.prevent="removeColumnSelectTag(tag.values)"
              >
                ×
              </button>
            </span>
            <span
              v-if="hiddenColumnSelectTagCount > 0"
              class="fd-select-display__tag fd-select-display__tag--more"
            >
              +{{ hiddenColumnSelectTagCount }}
            </span>
          </span>
        </template>
        <template #default="{ item: option }">
          <span
            v-option-row="optionRowBindings(columnPinField, option as FlowDeskOption)"
            class="fd-option-row__label fd-column-option-row"
            @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, columnPinField)"
          >
            <span class="fd-column-option-row__text">{{ option.label }}</span>
            <span
              v-if="option.disabled"
              class="fd-column-lock-hint"
              title="首列已固定冻结，不可隐藏"
            >
              已冻结
            </span>
          </span>
        </template>
      </FdVirtualSelect>

      <FdButton
        v-if="exportEnabled && exportFormatOptions.length <= 1"
        size="sm"
        :disabled="loading"
        @click="handleExportCommand(exportFormatOptions[0]?.value || 'excel')"
      >
        <Download :size="13" aria-hidden="true" />
        <span>导出</span>
      </FdButton>
      <FdDropdown
        v-else-if="exportEnabled"
        :items="exportDropdownItems"
        @select="handleExportCommand(String($event))"
      >
        <FdButton size="sm" :disabled="loading">
          <Download :size="13" aria-hidden="true" />
          <span>导出</span>
          <ChevronDown
            :size="12"
            class="fd-toolbar-dropdown-icon"
            aria-hidden="true"
          />
        </FdButton>
      </FdDropdown>
      <FdButton
        v-if="hasDescription"
        size="sm"
        data-fd-tool="description"
        title="查看页面功能说明"
        @click="$emit('show-table-description')"
      >
        <FileText :size="13" aria-hidden="true" />
        <span class="fd-tool-desc-label">功能说明</span>
      </FdButton>
      <label v-if="reportChartsEnabled" class="fd-report-chart-switch" data-fd-chart-toggle>
        <span>图表</span>
        <FdSwitch
          size="sm"
          :model-value="chartOpen"
          aria-label="显示图表"
          @update:model-value="$emit('chart-open-change', Boolean($event))"
        />
      </label>
      <FdButton
        v-if="copilotEnabled"
        size="sm"
        data-fd-tool="copilot"
        title="打开 AI 副驾驶诊断当前页数据"
        @click="$emit('open-copilot')"
      >
        AI 诊断
      </FdButton>
      <FdButton
        size="sm"
        data-fd-tool="reset"
        :disabled="loading"
        @click="$emit('reset')"
      >
        <RotateCcw :size="13" aria-hidden="true" />
        <span>重置</span>
      </FdButton>
      <FdButton
        size="sm"
        data-fd-tool="search"
        variant="primary"
        :loading="loading"
        @click="$emit('search')"
      >
        <Search :size="13" aria-hidden="true" />
        <span>查询</span>
      </FdButton>

      <div v-if="searchPresetsEnabled" class="fd-search-preset-create">
        <FdPopover
          :open="presetPopoverOpen"
          align="start"
          :width="276"
          @update:open="handlePresetPopoverToggle($event ?? false)"
        >
          <template #trigger>
            <FdButton
              size="sm"
              data-fd-action="start-search-preset"
            >
              <Bookmark :size="13" aria-hidden="true" />
              保存当前筛选
            </FdButton>
          </template>
          <form class="fd-search-preset-popover" @submit.prevent="commitSearchPreset">
            <p class="fd-search-preset-popover__title">保存当前查询方案</p>
            <FdInput
              ref="presetInputRef"
              v-model="presetName"
              name="fd-search-preset-name"
              placeholder="输入名称（同名自动更新）"
              clearable
              :maxlength="60"
            />
            <FdCheckbox
              v-model="presetIncludeLayout"
              label="同时保存列布局、冻结与排序"
            />
            <div class="fd-search-preset-popover__actions">
              <FdButton
                size="xs"
                variant="ghost"
                @click="presetPopoverOpen = false"
              >
                取消
              </FdButton>
              <FdButton
                native-type="submit"
                size="xs"
                variant="primary"
                :disabled="!presetName.trim()"
              >
                保存
              </FdButton>
            </div>
          </form>
        </FdPopover>
        <FdTooltip
          content="保存当前筛选项（不含日期）及可选列布局、冻结与排序；点击标签一键恢复，最多 10 个"
          side="top"
        >
          <span
            class="fd-help-icon fd-search-preset-create__help"
            data-fd-help-owner="search-preset"
          >
            <Info :size="13" />
          </span>
        </FdTooltip>
        <div v-if="presetTags.length" class="fd-search-presets">
          <button
            v-for="preset in presetTags"
            :key="preset.key"
            class="fd-search-preset-tag"
            :class="{ 'is-active': preset.key === activePresetKey }"
            type="button"
            :title="preset.layout ? `${preset.name}（含列布局/冻结快照）` : preset.name"
            @click="$emit('apply-search-preset', preset)"
          >
            <LayoutGrid
              v-if="preset.layout"
              :size="11"
              class="fd-search-preset-tag__layout"
              aria-hidden="true"
            />
            <span class="fd-search-preset-tag__label">{{ preset.name }}</span>
            <span
              class="fd-search-preset-tag__delete"
              role="button"
              tabindex="0"
              aria-label="删除组合缓存"
              @click.stop="deleteSearchPreset(preset.key)"
              @keydown.enter.prevent.stop="deleteSearchPreset(preset.key)"
            >
              ×
            </span>
          </button>
        </div>
      </div>

      <FdButton
        v-for="action in middleToolbarActions"
        :key="action.key"
        size="sm"
        data-fd-tool="action"
        :variant="toolbarButtonVariant(action)"
        :disabled="isToolbarActionDisabled(action)"
        :title="toolbarActionDisabledReason(action)"
        @click="$emit('toolbar-action', action)"
      >
        {{ action.label }}
      </FdButton>
      <template
        v-for="widget in afterToolbarWidgets"
        :key="`sdk-after-${widget.id}`"
      >
        <component
          :is="resolveToolbarWidgetComponent(widget)"
          :schema="pageSchema"
          :filters="values"
          :selected-row-count="selectedRowCount || 0"
          :loading="Boolean(loading)"
        />
      </template>
    </div>
    <DeckCoreOptionCopyMenu
      :visible="optionCopyMenu.visible"
      :x="optionCopyMenu.x"
      :y="optionCopyMenu.y"
      :value="optionCopyMenu.value"
      :label="optionCopyMenu.label"
      :host="optionMenuHost"
      :can-pin="Boolean(optionMenuField) && optionCopyMenu.value !== FD_SELECT_ALL_VALUE"
      :pinned="Boolean(optionMenuField && isOptionPinned(optionMenuField, {
        value: optionCopyMenu.value,
        label: optionCopyMenu.label
      }))"
      :actions="optionCopyMenuActions"
    />
  </section>
</template>

<style scoped src="./DeckCoreSearchForm.css"></style>
