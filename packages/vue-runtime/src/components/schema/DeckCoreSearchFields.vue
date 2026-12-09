<script setup lang="ts">
/** Schema field rendering and date/checkbox input coordination. */
import { vOptionRow, type OptionRowBinding } from '../../directives/optionRow'
import { Info } from '@lucide/vue'
import {
  FdCheckbox,
  FdDatePicker,
  FdInput,
  FdSelect,
  FdSwitch,
  FdTooltip,
  FdVirtualSelect,
  FdVirtualTreeSelect
} from '../../ui'

import type { FlowDeskFilter, FlowDeskOption } from '../../schema/types'

import { isDateRange } from '../../services/searchFormDateHelpers'
import { isCheckboxGroup, isMultiValueField, isText } from '../../services/searchFormOptionHelpers'

import { type FlowDeskSearchLayoutItem } from '../../services/searchLayout'

import { treeDefaultExpandAll } from '../../runtime/options/SelectControlRuntime'
import { useSearchCheckboxGroup } from '../../composables/useSearchCheckboxGroup'

import { useSearchReportGranularity } from '../../composables/useSearchReportGranularity'
import { useSearchFormDateRange } from '../../composables/useSearchFormDateRange'

import type { SearchOptionSource } from './useSearchOptionSource'
import type { SearchSelection } from './useSearchSelection'
import { safeDomKey, type SearchSelectPanel } from './useSearchSelectPanel'

const props = defineProps<{
  filters: FlowDeskFilter[]
  values: Record<string, unknown>
  layoutRows: FlowDeskSearchLayoutItem[][]
  fieldItemStyle: (item: FlowDeskSearchLayoutItem, row: FlowDeskSearchLayoutItem[], index: number) => {
    width: string
    minWidth?: string
    maxWidth?: string
  }
  source: SearchOptionSource
  selection: SearchSelection
  panel: SearchSelectPanel
  optionRowBindings: (field: FlowDeskFilter, option: FlowDeskOption) => OptionRowBinding
  openOptionCopyMenu: (event: MouseEvent | PointerEvent, option: FlowDeskOption, field: FlowDeskFilter) => void
}>()
const emit = defineEmits<{
  (event: 'set-filter', key: string, value: unknown): void
}>()
const {
  filterByKey, isSelect, usesVirtualTreeSelect, usesVirtualSelect,
  retryRemoteOptions, sharedLookupLoading
} = props.source
const {
  fieldLabel, fieldHelp, fieldPlaceholder, fieldInputId, fieldInputName, rangeInputId, rangeInputName,
  filterOptions, fieldValue, setFilter, setSelectFilter, selectModelValue, handleOptionTextClick,
  setTreeNodeFilter, visibleMultiSelectTags, hiddenMultiSelectTagCount, removeMultiSelectTag
} = props.selection
const {
  virtualTreeOptions, virtualTreePopperClass, virtualTreePopoverWidth, virtualTreeExpandedKeys,
  setVirtualTreePopoverVisible, isEmptySelectValue, selectSearchRefSetter, selectQuery, setSelectQuery,
  selectPopperClass, selectPopperStyle, handleSelectVisibleChange,
  virtualSelectOptions, virtualSelectFilterMethod, selectDropdownOptions, selectFilterMethod
} = props.panel
const treeSelectProps = {
  label: 'label',
  value: 'value',
  children: 'children',
  disabled: 'disabled'
}
const datePickerClasses = 'fd-search-form__date-picker--no-prefix'
function toggleSearchCheckboxOption(field: FlowDeskFilter, optionValue: string | number, checked: boolean) {
  const current = [...checkboxGroupValue(field)]
  const key = String(optionValue)
  const next = checked
    ? (current.some((v) => String(v) === key) ? current : [...current, optionValue])
    : current.filter((v) => String(v) !== key)
  setCheckboxGroupFilter(field, next)
}
const {
  reportGranularityEnabled,
  reportGranularityOptions,
  reportGranularityForTarget,
  timeDimensionFamily,
  reportGranularityValue,
  setReportGranularity,
  activeFieldGranularity
} = useSearchReportGranularity({
  getFilters: () => props.filters,
  getValues: () => props.values,
  onConvertRangeValue: (field, previous, next) => convertGranularityRangeValue(field, previous, next),
  onSetFilter: (key, value) => emit('set-filter', key, value)
})

const {
  checkboxGroupValue,
  checkboxGroupOptions,
  setCheckboxGroupFilter
} = useSearchCheckboxGroup({
  getFilters: () => props.filters,
  getFieldValue: (key) => fieldValue(key),
  getFilterOptions: (field) => filterOptions(field),
  getReportGranularityForTarget: (target) => reportGranularityForTarget(target),
  getReportGranularityValue: (field) => reportGranularityValue(field),
  getTimeDimensionFamily: (target) => timeDimensionFamily(target),
  onSetFilter: (key, value) => setFilter(key, value)
})
function handleTreeSelectNodeClick(field: FlowDeskFilter, option: FlowDeskOption) {
  if (!option || typeof option !== 'object') {
    return
  }
  setTreeNodeFilter(field, option)
  if (usesVirtualTreeSelect(field)) {
    setVirtualTreePopoverVisible(field, true)
  }
}
function optionKey(option: FlowDeskOption, parent?: FlowDeskOption) {
  const prefix = parent ? `${parent.value}:` : ''
  return `${prefix}${option.value}:${option.label}`
}
const {
  rangeValue,
  setRange,
  handleDatePickerChange,
  handleDatePickerVisibleChange,
  handleDateNativeInput,
  rangePlaceholder,
  normalizeDateRangeInput,
  rangePickerKey,
  isWeekPicker,
  datePickerType,
  dateDisplayFormat,
  dateValueFormat,
  convertGranularityRangeValue
} = useSearchFormDateRange({
  values: () => props.values,
  filterByKey,
  reportGranularityEnabled,
  reportGranularityValue,
  activeFieldGranularity,
  setFilter: (key, value) => emit('set-filter', key, value)
})

function setDateRangeShortcut(field: FlowDeskFilter, range: [string, string]) {
  setFilter(field.key, [
    normalizeDateRangeInput(field, range[0]),
    normalizeDateRangeInput(field, range[1])
  ])
}

</script>

<template>
    <div class="fd-search-form">
      <div v-for="(row, rowIndex) in layoutRows" :key="rowIndex" class="fd-search-form__row">
        <div
          v-for="(item, itemIndex) in row"
          :key="item.key"
          class="fd-search-form__item"
          :class="[
            `fd-search-form__item--span-${item.colspan}`,
            { 'fd-search-form__item--checkbox-group': isCheckboxGroup(item.field) }
          ]"
          :data-fd-search-key="item.field.key"
          :style="fieldItemStyle(item, row, itemIndex)"
          @pointerdown.capture="retryRemoteOptions(item.field)"
        >
          <span
            v-if="fieldLabel(item.field) || fieldHelp(item.field)"
            class="fd-search-form__label"
            :title="fieldLabel(item.field) || undefined"
          >
            <span v-if="fieldLabel(item.field)" class="fd-search-form__label-text">
              {{ fieldLabel(item.field) }}
            </span>
            <FdTooltip
              v-if="fieldHelp(item.field)"
              :content="fieldHelp(item.field)"
              side="top"
            >
              <span class="fd-help-icon fd-search-form__hint">
                <Info :size="13" />
              </span>
            </FdTooltip>
          </span>

          <FdInput
            v-if="isText(item.field)"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="String(selectModelValue(item.field) ?? '')"
            :placeholder="fieldPlaceholder(item.field, '请输入')"
            clearable
            @update:model-value="setFilter(item.field.key, $event)"
          />

          <FdVirtualTreeSelect
            v-else-if="usesVirtualTreeSelect(item.field)"
            class="fd-search-select fd-search-select--single-line"
            :class="{ 'fd-search-select--empty': isEmptySelectValue(item.field) }"
            data-fd-single-line-select="true"
            data-fd-empty-hint-anchor="start"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="selectModelValue(item.field)"
            :data="virtualTreeOptions(item.field)"
            :popper-class="virtualTreePopperClass(item.field)"
            :popper-style="{ width: `${virtualTreePopoverWidth(item.field)}px` }"
            :props="treeSelectProps"
            node-key="value"
            :placeholder="fieldPlaceholder(item.field, '请选择')"
            multiple
            show-checkbox
            clearable
            filterable
            collapse-tags
            :max-collapse-tags="1"
            :default-expand-all="treeDefaultExpandAll(item.field)"
            :default-expanded-keys="virtualTreeExpandedKeys(item.field)"
            @update:model-value="setSelectFilter(item.field, $event)"
            @visible-change="setVirtualTreePopoverVisible(item.field, $event)"
          >
            <template #header>
              <div
                class="fd-select-panel__toolbar"
                @pointerdown.stop
                @mousedown.stop
                @click.stop
              >
                <FdInput
                  :ref="selectSearchRefSetter(item.field.key)"
                  size="sm"
                  class="fd-select-panel__search"
                  :name="`fd-search-${item.field.key}-query`"
                  :model-value="selectQuery(item.field)"
                  placeholder="请选择"
                  clearable
                  @update:model-value="setSelectQuery(item.field, String($event ?? ''))"
                />
              </div>
            </template>
            <template #default="{ data }">
              <span
                class="fd-virtual-tree-select__node"
                @click.stop.prevent="handleTreeSelectNodeClick(item.field, data)"
                @pointerdown.right.prevent.stop="openOptionCopyMenu($event, data, item.field)"
                @mousedown.right.prevent.stop="openOptionCopyMenu($event, data, item.field)"
                @contextmenu.prevent.stop="openOptionCopyMenu($event, data, item.field)"
                v-option-row="optionRowBindings(item.field, data)"
              >
                {{ data.label }}
              </span>
            </template>
            <template v-if="!isEmptySelectValue(item.field)" #tag>
              <span class="fd-select-display" :data-fd-select-key="item.field.key">
                <span
                  v-for="tag in visibleMultiSelectTags(item.field)"
                  :key="tag.label"
                  class="fd-select-display__tag"
                >
                  <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                  <button
                    class="fd-select-display__tag-remove"
                    type="button"
                    :aria-label="`删除${tag.label}`"
                    @click.stop.prevent="removeMultiSelectTag(item.field, tag.values)"
                  >
                    ×
                  </button>
                </span>
                <span
                  v-if="hiddenMultiSelectTagCount(item.field) > 0"
                  class="fd-select-display__tag fd-select-display__tag--more"
                >
                  +{{ hiddenMultiSelectTagCount(item.field) }}
                </span>
              </span>
            </template>
          </FdVirtualTreeSelect>

          <FdVirtualSelect
            v-else-if="usesVirtualSelect(item.field) || isSelect(item.field)"
            :key="usesVirtualSelect(item.field) ? 'virtual' : 'flat'"
            class="fd-search-select fd-search-select--single-line"
            :class="{
              'fd-search-select--virtual': usesVirtualSelect(item.field),
              'fd-search-select--empty': isEmptySelectValue(item.field)
            }"
            :style="usesVirtualSelect(item.field) && isEmptySelectValue(item.field)
              ? { '--fd-empty-select-selection-gap': '0px' }
              : undefined"
            data-fd-single-line-select="true"
            data-fd-empty-hint-anchor="start"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="selectModelValue(item.field)"
            :options="usesVirtualSelect(item.field)
              ? virtualSelectOptions(item.field)
              : selectDropdownOptions(item.field)"
            :multiple="isMultiValueField(item.field)"
            :item-height="usesVirtualSelect(item.field) ? 32 : undefined"
            :placeholder="fieldPlaceholder(item.field, '请选择')"
            :filterable="false"
            :filter-method="usesVirtualSelect(item.field)
              ? virtualSelectFilterMethod(item.field)
              : selectFilterMethod(item.field)"
            :loading="usesVirtualSelect(item.field) ? sharedLookupLoading(item.field) : undefined"
            :popper-class="selectPopperClass(item.field)"
            :popper-style="selectPopperStyle(item.field)"
            clearable
            collapse-tags
            :max-collapse-tags="1"
            @update:model-value="setSelectFilter(item.field, $event)"
            @visible-change="handleSelectVisibleChange(item.field, $event)"
          >
            <template #header>
              <div
                class="fd-select-panel__toolbar"
                @pointerdown.stop
                @mousedown.stop
                @click.stop
              >
                <FdInput
                  :ref="selectSearchRefSetter(item.field.key)"
                  size="sm"
                  class="fd-select-panel__search"
                  :model-value="selectQuery(item.field)"
                  placeholder="请选择"
                  clearable
                  @update:model-value="setSelectQuery(item.field, String($event ?? ''))"
                />
              </div>
            </template>
            <template #default="{ item: option }">
              <span class="fd-option-row">
                <span
                  class="fd-option-row__label"
                  :data-fd-option-owner="usesVirtualSelect(item.field) ? undefined : safeDomKey(item.field.key)"
                  :data-fd-option-value="usesVirtualSelect(item.field) ? undefined : String(option.value)"
                  @click.stop="handleOptionTextClick(item.field, option as FlowDeskOption)"
                  @mousedown.right.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)"
                  @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)"
                  v-option-row="optionRowBindings(item.field, option as FlowDeskOption)"
                >{{ option.label }}</span>
              </span>
            </template>
            <template
              v-if="isMultiValueField(item.field)
                && (usesVirtualSelect(item.field) || !isEmptySelectValue(item.field))"
              #tag
            >
              <span class="fd-select-display" :data-fd-select-key="item.field.key">
                <span
                  v-for="tag in visibleMultiSelectTags(item.field)"
                  :key="tag.label"
                  class="fd-select-display__tag"
                >
                  <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                  <button
                    class="fd-select-display__tag-remove"
                    type="button"
                    :aria-label="`删除${tag.label}`"
                    @click.stop.prevent="removeMultiSelectTag(item.field, tag.values)"
                  >
                    ×
                  </button>
                </span>
                <span
                  v-if="hiddenMultiSelectTagCount(item.field) > 0"
                  class="fd-select-display__tag fd-select-display__tag--more"
                >
                  +{{ hiddenMultiSelectTagCount(item.field) }}
                </span>
              </span>
            </template>
          </FdVirtualSelect>

          <div
            v-else-if="isDateRange(item.field)"
            class="fd-search-form__range fd-search-form__range--date"
            :class="{ 'fd-search-form__range--with-granularity': reportGranularityEnabled(item.field) }"
          >
            <div
              v-for="(side, index) in ['start', 'end']"
              :key="side"
              class="fd-search-form__date-picker"
              style="width: 100%; min-width: 0"
              :class="datePickerClasses"
              :data-fd-search-key="item.field.key"
              data-fd-editable="true"
              :data-fd-value-format="dateValueFormat(item.field)"
              @input.capture="handleDateNativeInput(item.field, index, $event)"
            >
              <FdDatePicker
                :key="rangePickerKey(item.field, index)"
                :show-week-number="isWeekPicker(item.field)"
                hide-icon
                :id="rangeInputId(item.field.key, side)"
                :name="rangeInputName(item.field.key, side)"
                :model-value="rangeValue(item.field.key, index)"
                :type="datePickerType(item.field)"
                :format="dateDisplayFormat(item.field)"
                :value-format="dateValueFormat(item.field)"
                :placeholder="rangePlaceholder(item.field, index)"
                :show-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                :range-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                editable
                :clearable="false"
                @update:model-value="setRange(item.field.key, index, normalizeDateRangeInput(item.field, $event))"
                @select-range="setDateRangeShortcut(item.field, $event)"
                @change="handleDatePickerChange(item.field, index, $event)"
                @visible-change="handleDatePickerVisibleChange"
                @blur="setRange(item.field.key, index,
                  normalizeDateRangeInput(item.field, rangeValue(item.field.key, index)))"
              />
            </div>
            <FdSelect
              v-if="reportGranularityEnabled(item.field)"
              class="fd-report-granularity"
              data-fd-report-granularity="true"
              :model-value="reportGranularityValue(item.field)"
              :options="reportGranularityOptions(item.field)"
              :clearable="false"
              @update:model-value="setReportGranularity(item.field, String($event ?? ''))"
            />
          </div>

          <div v-else-if="item.field.type === 'numberRange'" class="fd-search-form__range">
            <FdInput
              class="fd-search-form__number-input"
              :id="rangeInputId(item.field.key, 'min')"
              :name="rangeInputName(item.field.key, 'min')"
              :model-value="String(rangeValue(item.field.key, 0) ?? '')"
              placeholder="最小值"
              type="number"
              :clearable="false"
              @update:model-value="setRange(item.field.key, 0, $event)"
            />
            <FdInput
              class="fd-search-form__number-input"
              :id="rangeInputId(item.field.key, 'max')"
              :name="rangeInputName(item.field.key, 'max')"
              :model-value="String(rangeValue(item.field.key, 1) ?? '')"
              placeholder="最大值"
              type="number"
              :clearable="false"
              @update:model-value="setRange(item.field.key, 1, $event)"
            />
          </div>

          <div
            v-else-if="isCheckboxGroup(item.field)"
            class="fd-search-checkbox-group"
            role="group"
          >
            <FdCheckbox
              v-for="option in checkboxGroupOptions(item.field)"
              :key="optionKey(option)"
              :model-value="checkboxGroupValue(item.field).some((v) => String(v) === String(option.value))"
              :label="option.label"
              @update:model-value="toggleSearchCheckboxOption(item.field, option.value, $event === true)"
            />
          </div>

          <div v-else-if="item.field.type === 'switch'" class="fd-search-form__switch">
            <FdSwitch
              size="sm"
              :id="fieldInputId(item.field.key)"
              :name="fieldInputName(item.field.key)"
              :model-value="Boolean(fieldValue(item.field.key))"
              @update:model-value="setFilter(item.field.key, $event)"
            />
          </div>

          <span
            v-else-if="item.field.type === 'sliderRange'"
            :id="fieldInputId(item.field.key)"
            class="fd-search-form__control-anchor"
          ></span>
        </div>
      </div>
    </div>

</template>

<!-- Parent scope reaches only this root. Recompile the unchanged selector source here
     so field descendants and slotted option/tag nodes retain their original styling. -->
<style scoped src="./DeckCoreSearchForm.css"></style>
