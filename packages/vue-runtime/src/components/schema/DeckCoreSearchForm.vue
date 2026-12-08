<template>
  <section
    ref="searchPanelRef"
    class="fd-search-panel"
    :style="{ '--fd-search-row-width': `${searchMaxRowWidth}px` }"
  >
    <div class="fd-search-form">
      <div v-for="(row, rowIndex) in layoutRows" :key="rowIndex" class="fd-search-form__row">
        <div
          v-for="(item, itemIndex) in row"
          :key="item.key"
          class="fd-search-form__item"
          :class="[`fd-search-form__item--span-${item.colspan}`, { 'fd-search-form__item--checkbox-group': isCheckboxGroup(item.field) }]"
          :data-fd-search-key="item.field.key"
          :style="fieldItemStyle(item, row, itemIndex)"
          @pointerdown.capture="retryRemoteOptions(item.field)"
        >
          <span
            v-if="fieldLabel(item.field) || fieldHelp(item.field)"
            class="fd-search-form__label"
            :title="fieldLabel(item.field) || undefined"
          >
            <span v-if="fieldLabel(item.field)" class="fd-search-form__label-text">{{ fieldLabel(item.field) }}</span>
            <FdTooltip
              v-if="fieldHelp(item.field)"
              :content="fieldHelp(item.field)"
              side="top"
            >
              <span class="fd-help-icon fd-search-form__hint"><Info :size="13" /></span>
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
              <div class="fd-select-panel__toolbar" @pointerdown.stop @mousedown.stop @click.stop>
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
                @contextmenu.prevent.stop="openOptionCopyMenu($event, data, item.field)" v-option-row="optionRowBindings(item.field, data)"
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

          <FdVirtualTreeSelect
            v-else-if="isTreeSelect(item.field)"
            class="fd-search-select fd-search-select--single-line"
            :class="{ 'fd-search-select--empty': isEmptySelectValue(item.field) }"
            data-fd-single-line-select="true"
            data-fd-empty-hint-anchor="start"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="selectModelValue(item.field)"
            :data="treeSelectOptions(item.field)"
            :popper-class="selectPopperClass(item.field)"
            :popper-style="selectPopperStyle(item.field)"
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
            @visible-change="handleSelectVisibleChange(item.field, $event)"
          >
            <template #header>
              <div class="fd-select-panel__toolbar" @pointerdown.stop @mousedown.stop @click.stop>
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
            <template #default="{ data }">
              <span
                class="fd-tree-select__node"
                @click.stop.prevent="handleTreeSelectNodeClick(item.field, data)"
                @pointerdown.right.prevent.stop="openOptionCopyMenu($event, data, item.field)"
                @mousedown.right.prevent.stop="openOptionCopyMenu($event, data, item.field)"
                @contextmenu.prevent.stop="openOptionCopyMenu($event, data, item.field)" v-option-row="optionRowBindings(item.field, data)"
              >
                {{ data.label }}
              </span>
            </template>
            <template v-if="!isEmptySelectValue(item.field)" #tag>
              <span
                class="fd-select-display"
                :data-fd-select-key="item.field.key"
              >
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
            v-else-if="usesVirtualSelect(item.field)"
            class="fd-search-select fd-search-select--single-line fd-search-select--virtual"
            :class="{ 'fd-search-select--empty': isEmptySelectValue(item.field) }"
            :style="isEmptySelectValue(item.field) ? { '--fd-empty-select-selection-gap': '0px' } : undefined"
            data-fd-single-line-select="true"
            data-fd-empty-hint-anchor="start"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="selectModelValue(item.field)"
            :options="virtualSelectOptions(item.field)"
            :multiple="isMultiValueField(item.field)"
            :item-height="32"
            :placeholder="fieldPlaceholder(item.field, '请选择')"
            :filterable="false"
            :filter-method="virtualSelectFilterMethod(item.field)"
            :loading="sharedLookupLoading(item.field)"
            :popper-class="selectPopperClass(item.field)"
            :popper-style="selectPopperStyle(item.field)"
            clearable
            collapse-tags
            :max-collapse-tags="1"
            @update:model-value="setSelectFilter(item.field, $event)"
            @visible-change="handleSelectVisibleChange(item.field, $event)"
          >
            <template #header>
              <div class="fd-select-panel__toolbar" @pointerdown.stop @mousedown.stop @click.stop>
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
                  @click.stop="handleOptionTextClick(item.field, option as FlowDeskOption)"
                  @mousedown.right.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)"
                  @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)" v-option-row="optionRowBindings(item.field, option as FlowDeskOption)"
                >{{ option.label }}</span>
              </span>
            </template>
            <template v-if="isMultiValueField(item.field)" #tag>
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

          <FdVirtualSelect
            v-else-if="isSelect(item.field)"
            class="fd-search-select fd-search-select--single-line"
            :class="{ 'fd-search-select--empty': isEmptySelectValue(item.field) }"
            data-fd-single-line-select="true"
            data-fd-empty-hint-anchor="start"
            :id="fieldInputId(item.field.key)"
            :name="fieldInputName(item.field.key)"
            :model-value="selectModelValue(item.field)"
            :options="selectDropdownOptions(item.field)"
            :placeholder="fieldPlaceholder(item.field, '请选择')"
            :multiple="isMultiValueField(item.field)"
            :filterable="false"
            :filter-method="selectFilterMethod(item.field)"
            :popper-class="selectPopperClass(item.field)"
            :popper-style="selectPopperStyle(item.field)"
            clearable
            collapse-tags
            :max-collapse-tags="1"
            @update:model-value="setSelectFilter(item.field, $event)"
            @visible-change="handleSelectVisibleChange(item.field, $event)"
          >
            <template #header>
              <div class="fd-select-panel__toolbar" @pointerdown.stop @mousedown.stop @click.stop>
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
                  :data-fd-option-owner="safeDomKey(item.field.key)"
                  :data-fd-option-value="String(option.value)"
                  @click.stop="handleOptionTextClick(item.field, option as FlowDeskOption)"
                  @mousedown.right.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)"
                  @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, item.field)"
                  v-option-row="optionRowBindings(item.field, option as FlowDeskOption)"
                >{{ option.label }}</span>
              </span>
            </template>
            <template v-if="isMultiValueField(item.field) && !isEmptySelectValue(item.field)" #tag>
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
              class="fd-search-form__date-picker"
              style="width: 100%; min-width: 0"
              :class="datePickerClasses"
              :data-fd-search-key="item.field.key"
              data-fd-editable="true"
              :data-fd-value-format="dateValueFormat(item.field)"
              @input.capture="handleDateNativeInput(item.field, 0, $event)"
            >
              <FdDatePicker
                :key="rangePickerKey(item.field, 0)"
                :show-week-number="isWeekPicker(item.field)"
                hide-icon
                :id="rangeInputId(item.field.key, 'start')"
                :name="rangeInputName(item.field.key, 'start')"
                :model-value="rangeValue(item.field.key, 0)"
                :type="datePickerType(item.field)"
                :format="dateDisplayFormat(item.field)"
                :value-format="dateValueFormat(item.field)"
                :placeholder="rangePlaceholder(item.field, 0)"
                :show-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                :range-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                editable
                :clearable="false"
                @update:model-value="setRange(item.field.key, 0, normalizeDateRangeInput(item.field, $event))"
                @select-range="setDateRangeShortcut(item.field, $event)"
                @change="handleDatePickerChange(item.field, 0, $event)"
                @visible-change="handleDatePickerVisibleChange"
                @blur="setRange(item.field.key, 0, normalizeDateRangeInput(item.field, rangeValue(item.field.key, 0)))"
              />
            </div>
            <div
              class="fd-search-form__date-picker"
              style="width: 100%; min-width: 0"
              :class="datePickerClasses"
              :data-fd-search-key="item.field.key"
              data-fd-editable="true"
              :data-fd-value-format="dateValueFormat(item.field)"
              @input.capture="handleDateNativeInput(item.field, 1, $event)"
            >
              <FdDatePicker
                :key="rangePickerKey(item.field, 1)"
                :show-week-number="isWeekPicker(item.field)"
                hide-icon
                :id="rangeInputId(item.field.key, 'end')"
                :name="rangeInputName(item.field.key, 'end')"
                :model-value="rangeValue(item.field.key, 1)"
                :type="datePickerType(item.field)"
                :format="dateDisplayFormat(item.field)"
                :value-format="dateValueFormat(item.field)"
                :placeholder="rangePlaceholder(item.field, 1)"
                :show-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                :range-shortcuts="datePickerType(item.field) === 'date' || datePickerType(item.field) === 'datetime'"
                editable
                :clearable="false"
                @update:model-value="setRange(item.field.key, 1, normalizeDateRangeInput(item.field, $event))"
                @select-range="setDateRangeShortcut(item.field, $event)"
                @change="handleDatePickerChange(item.field, 1, $event)"
                @visible-change="handleDatePickerVisibleChange"
                @blur="setRange(item.field.key, 1, normalizeDateRangeInput(item.field, rangeValue(item.field.key, 1)))"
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

          <span v-else-if="item.field.type === 'sliderRange'" :id="fieldInputId(item.field.key)" class="fd-search-form__control-anchor"></span>
        </div>
      </div>
    </div>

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
        class="fd-tool-control fd-column-select fd-column-select--fixed-width fd-search-select fd-search-select--single-line"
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
          <div class="fd-select-panel__toolbar" @pointerdown.stop @mousedown.stop @click.stop>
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
          <ChevronDown :size="12" class="fd-toolbar-dropdown-icon" aria-hidden="true" />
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
      :pinned="Boolean(optionMenuField && isOptionPinned(optionMenuField, { value: optionCopyMenu.value, label: optionCopyMenu.label }))"
      :actions="optionCopyMenuActions"
    />
  </section>
</template>

<script setup lang="ts">
import { vOptionRow, type OptionRowBinding } from '../../directives/optionRow'
/* Search controls stay in one fixed-width panel; this component emits values and never queries data directly. */
import { Bookmark, ChevronDown, Download, FileText, Info, LayoutGrid, RotateCcw, Search } from 'lucide-vue-next'
import { FdButton, FdCheckbox, FdDatePicker, FdDropdown, FdInput, FdPopover, FdSelect, FdSwitch, FdTooltip, FdVirtualSelect, FdVirtualTreeSelect } from '../../ui'
import DeckCoreOptionCopyMenu from './DeckCoreOptionCopyMenu.vue'
import { hasOpenFlowDeskDialog } from '../../services/keyboardScope'
import { computed, markRaw, nextTick, onActivated, onBeforeUnmount, onDeactivated, onMounted, reactive, ref, shallowRef, watch } from 'vue'
import type { FlowDeskAction, FlowDeskColumn, FlowDeskFilter, FlowDeskOption, FlowDeskPageSchema, FlowDeskSearchPreset } from '../../schema/types'
import {
  listRegisteredToolbarWidgets,
  type FlowDeskToolbarWidget
} from '../../sdk/pluginRegistry'
import { flowDeskErrorMessage, isAuthExpiredError } from '../../services/http'
import { flowDeskConfirm, flowDeskMessage } from '../../services/flowDeskAlert'
import { loadRemoteOptions as loadSharedRemoteOptions } from '../../services/remoteOptions'
import { readFlowDeskBootstrap } from '../../bootstrap'
import { SelectorNotCacheableError } from '../../services/versionedSelectorOptions'
import { OptionStore } from '../../runtime/options/OptionStore'
import { measureOptionPanelWidth, observeOptionPanelWidth } from '../../services/optionPanelWidth'
import {
  cascadingOptionsForField,
  pruneInvalidCascadingValues
} from '../../services/cascadingOptions'
import type { CascadingOptionIndex, CascadingOptionLevel } from '../../services/cascadingOptions'
import {
  buildSharedLookupCacheKey,
  clearSharedLookupCacheForSubject,
  getCachedSharedLookupIndex,
  loadSharedLookupCached
} from '../../services/sharedLookupCache'
import {
  convertGranularityValue,
  isDateRange,
  normalizeDateRangeInputValue,
  parseGranularityDate,
  resolveDateDisplayFormat,
  resolveDatePickerType,
  resolveDateValueFormat,
  resolveRangePlaceholder
} from '../../services/searchFormDateHelpers'
import {
  buttonType,
  hasOptionValue,
  isCheckboxGroup,
  isMultiValueField,
  isOptionAbortError,
  isSharedLookup,
  isText,
  mergeOptionValues,
  normalizeCascadeOptionRows,
  normalizeOptionItems,
  optionValueSignature,
  selectedOptionValues,
  sharedLookupLevels
} from '../../services/searchFormOptionHelpers'
import {
  loadOrderedPinnedOptions,
  loadPinnedOptionValues,
  togglePinnedOptionValue
} from '../../services/optionPins'
import { sortOptionItems } from '../../services/optionSort'
import {
  buildSearchLayoutRows,
  type FlowDeskSearchLayoutItem
} from '../../services/searchLayout'
import {
  FD_SELECT_ALL_VALUE,
  buildSelectDisplayState,
  buildVisibleSelectDisplayItems,
  flattenOptions,
  hasExclusionValues,
  hasSelectAllValue,
  isExcludedSelectValue,
  moveDisabledOptionsLast,
  nextMultiSelectValues,
  normalizeSelectValues,
  optionMatchesQuery,
  optionTreeSignature,
  retainDisabledOptionValues,
  toggleMultiSelectNodeValue
} from '../../services/selectDisplay'
import {
  usesVirtualOptions,
  virtualMultiSelectUpdate,
  virtualMultiSelectModel
} from '../../services/virtualOptions'
import { OptionDataRuntime } from '../../runtime/options/OptionDataRuntime'
import {
  SelectControlRuntime,
  treeDefaultExpandAll,
  treeDefaultExpandedKeys
} from '../../runtime/options/SelectControlRuntime'
import { useSearchCheckboxGroup } from '../../composables/useSearchCheckboxGroup'
import { useSearchColumnSelect } from '../../composables/useSearchColumnSelect'
import { useSearchOptionCopyMenu } from '../../composables/useSearchOptionCopyMenu'
import { useSearchReportGranularity } from '../../composables/useSearchReportGranularity'
import { useSearchFormDateRange } from '../../composables/useSearchFormDateRange'
import { useSearchFormLayoutAndShortcuts } from '../../composables/useSearchFormLayoutAndShortcuts'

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

const openVirtualTreePopovers = ref<Record<string, boolean>>({})

const {
  searchPanelRef,
  searchMaxRowWidth,
  layoutRows,
  scheduleSearchMaxRowWidth,
  cancelScheduledSearchMaxRowWidth,
  updateSearchMaxRowWidth,
  blurActiveSearchControl,
  bindSearchInteractions,
  unbindSearchInteractions,
  stopSelectorRefreshTimer
} = useSearchFormLayoutAndShortcuts({
  filters: () => props.filters,
  searchWidth: () => props.searchWidth,
  openVirtualTreePopovers,
  setSelectQuery,
  detachOptionPanelWidth,
  closeVirtualTreePopoverOnOutside,
  onSearch: () => emit('search'),
  onSelectorRefreshTick: () => {
    props.filters.forEach((field) => {
      const key = optionRequestKey(field)
      if (remoteOptions.value[key] && sessionSelectorSubject(field) && !optionStore.isNonCacheable(key)) {
        void loadSessionSelector(field, key, true).catch(() => { /* Existing options survive transient refresh failures. */ })
      }
    })
  },
  isDisposed: () => searchFormDisposed
})

onMounted(() => {
  scheduleSearchMaxRowWidth()
  bindSearchInteractions()
})

onActivated(() => {
  scheduleSearchMaxRowWidth()
  bindSearchInteractions()
})

onDeactivated(() => {
  cancelScheduledSearchMaxRowWidth()
  unbindSearchInteractions()
})

watch([() => props.searchWidth, () => props.filters], () => {
  scheduleSearchMaxRowWidth()
}, { flush: 'post' })

const presetPopoverOpen = ref(false)
const presetName = ref('')
const presetIncludeLayout = ref(true)
const presetInputRef = ref()
const columnPinField: FlowDeskFilter = { key: '__columns', type: 'multiSelect' }
const {
  optionMenuHost,
  optionMenuField,
  optionCopyMenu,
  openOptionCopyMenu,
  closeOptionCopyMenu,
  optionCopyMenuActions,
  disposeOptionCopyMenu
} = useSearchOptionCopyMenu({
  onTogglePin: (field, option) => toggleOptionPin(field, option)
})
// Flat remote options can also contain tens of thousands of entries (e.g. campaigns/ads).
// Keep both flat and cascading option snapshots non-reactive via shallowRef + markRaw.
const remoteOptions = shallowRef<Record<string, FlowDeskOption[]>>({})
// Shared lookup indexes are compact, immutable, and cached across tabs via sharedLookupCache.
// Keep the local shallow map free of Vue deep proxies and discard raw 100k+ row arrays.
const remoteCascadeIndexes = shallowRef<Record<string, CascadingOptionIndex>>({})

function setRemoteOptions(requestKey: string, items: FlowDeskOption[]) {
  remoteOptions.value = {
    ...remoteOptions.value,
    [requestKey]: markRaw(items)
  }
}

function deleteRemoteOptions(requestKey: string) {
  if (!Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)) {
    return
  }
  const next = { ...remoteOptions.value }
  delete next[requestKey]
  remoteOptions.value = next
}
const remoteCascadeReady = ref<Record<string, boolean>>({})
const remoteCascadeLoading = ref<Record<string, boolean>>({})
const sharedLookupRowVersions = new Map<string, number>()
const sharedLookupRequestGenerations = new Map<string, number>()

let searchFormDisposed = false
const remoteOptionPending: Partial<Record<string, Promise<void>>> = {}
const remoteOptionAbortControllers = new Map<string, AbortController>()

const optionStore = new OptionStore({ runtime: props.optionDataRuntime })
const optionDataRuntime = optionStore.runtime
const sharedLookupSelectAllIntents = new Map<string, Set<string>>()
const selectControlRuntime = new SelectControlRuntime()
const virtualTreeRefs = new Map<string, VirtualTreeInstance>()
const virtualTreeRefSetters = new Map<string, (instance: unknown) => void>()
const virtualTreeSyncRevisions = new Map<string, number>()
const virtualSelectQueries = selectControlRuntime.queries
const selectSearchRefs = new Map<string, { focus?: () => void }>()
const optionPinRevision = ref(0)
const nestedOptionItemsCache = new WeakMap<object, boolean>()
// Render only a bounded virtual option stream. The full shared source remains
// available for search/select-all; scrolling the empty boundary expands the window.
const INCREMENTAL_OPTION_INITIAL = 500
const INCREMENTAL_OPTION_STEP = 500
const incrementalOptionLimits = reactive<Record<string, number>>({})
const incrementalOptionScrollBindings = new Map<string, {
  popper: HTMLElement
  handler: (event: Event) => void
}>()

// Option resolution is invoked once per render for every select/checkbox field. For
// option-pinning fields it re-reads localStorage and re-sorts on each call. Cache the
// resolved options per field key, invalidating only when a remote option chunk, a
// cascade chunk or the pin revision changes. Shared-lookup (cascade) fields depend on
// live props.values; their resolved source identity is cached separately below.
const filterOptionsCache = new Map<string, { epoch: string, options: FlowDeskOption[] }>()
// Replacing a snapshot does not change the number of remote keys; bump this to invalidate rendered options.
const optionSnapshotRevision = ref(0)
// Cascade resolution already returns a stable array per ancestor selection. Cache
// the ordered result by that identity, scope and pin revision; each field retains
// only its latest source, including while a streaming source is being replaced.
const pinnedOptionsCache = new Map<string, {
  source: FlowDeskOption[]
  scope: string
  revision: number
  complete: boolean
  options: FlowDeskOption[]
}>()
const sharedLookupOptionsCache = new Map<string, { options: FlowDeskOption[] }>()
const sharedLookupIndexIdentity = new WeakMap<CascadingOptionIndex, number>()
let sharedLookupIndexIdentityNext = 0
const emptyCascadingIndex: CascadingOptionIndex = { rows: [], levels: [] }
const filterOptionsEpoch = computed(() => {
  let remoteKeys = 0
  for (const key in remoteOptions.value) {
    if (Object.prototype.hasOwnProperty.call(remoteOptions.value, key)) remoteKeys += 1
  }
  let cascadeKeys = 0
  for (const key in remoteCascadeIndexes.value) {
    if (Object.prototype.hasOwnProperty.call(remoteCascadeIndexes.value, key)) cascadeKeys += 1
  }
  // Static options can be replaced by props.filters without a remote request. Include
  // their tree signature so caches and Element Plus receive the replacement immediately.
  const staticOptionsSignature = props.filters
    .filter((field) => !isSharedLookup(field) && !field.optionsApi)
    .map((field) => `${field.key}:${optionTreeSignature(Array.isArray(field.options)
      ? field.options
      : field.options?.items || [])}`)
    .join('|')
  return `${remoteKeys}:${cascadeKeys}:${optionPinRevision.value}:${optionSnapshotRevision.value}:${staticOptionsSignature}`
})


// Memoize per-field lookups used in every render path. Plain functions that call
// props.filters.find / Set(name) on each render force the date picker and option
// dropdowns to re-derive state and re-init Element widgets on every reactive tick.
const filterByKey = computed(() => {
  const map = new Map<string, FlowDeskFilter>()
  props.filters.forEach((field) => {
    if (!map.has(field.key)) {
      map.set(field.key, field)
    }
  })
  return map
})

const dependencySignatures = new Map<string, string>()
const DEFAULT_VIRTUAL_OPTION_THRESHOLD = 200
const treeSelectProps = {
  label: 'label',
  value: 'value',
  children: 'children',
  disabled: 'disabled'
}
type VirtualTreeInstance = {
  setCheckedKeys: (keys: Array<string | number>) => void
}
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
const middleToolbarActions = computed(() => (props.toolbarActions || []).filter((action) => action.type !== 'export' && action.key !== 'export'))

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

function toggleSearchCheckboxOption(field: FlowDeskFilter, optionValue: string | number, checked: boolean) {
  const current = [...checkboxGroupValue(field)]
  const key = String(optionValue)
  const next = checked
    ? (current.some((v) => String(v) === key) ? current : [...current, optionValue])
    : current.filter((v) => String(v) !== key)
  setCheckboxGroupFilter(field, next)
}

function toolbarButtonVariant(action: FlowDeskAction): 'default' | 'primary' | 'danger' | 'secondary' {
  const t: string = buttonType(action)
  if (t === 'primary') return 'primary'
  if (t === 'danger') return 'danger'
  if (t === 'success' || t === 'warning') return 'secondary'
  return 'default'
}

/** Keeps batch commands inert until the table has a concrete selection. */
function isToolbarActionDisabled(action: FlowDeskAction) {
  return action.enabled === false || props.loading === true || (action.requiresSelection === true && !props.selectedRowCount)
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
const datePickerClasses = 'fd-search-form__date-picker--no-prefix'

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

const reconciledFullySelectedFilterKeys = computed(() => props.filters
  .filter((field) => isMultiValueField(field) && !isCheckboxGroup(field))
  .filter((field) => {
    if (!fullySelectedFilterStateReady(field)) {
      return semanticFullySelectedFilterKeys().has(field.key)
    }
    const value = props.values[field.key]
    if (hasExclusionValues(value)) {
      return false
    }
    const options = filterOptions(field)
    return options.length > 0 && buildSelectDisplayState(value, options).allSelected
  })
  .map((field) => field.key))

watch(
  () => reconciledFullySelectedFilterKeys.value.join('|'),
  () => {
    emit('fully-selected-keys-change', reconciledFullySelectedFilterKeys.value.slice())
  },
  { immediate: true }
)

function fullySelectedFilterStateReady(field: FlowDeskFilter) {
  if (selectedOptionValues(props.values[field.key]).length === 0) {
    return true
  }
  const requestKey = optionRequestKey(field)
  if (isSharedLookup(field)) {
    return remoteCascadeReady.value[requestKey] === true
  }
  if (field.optionsApi) {
    return Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)
  }
  return true
}

function semanticFullySelectedFilterKeys() {
  return new Set((props.fullySelectedFilterKeys || []).map(String).filter(Boolean))
}

function emitWithoutSemanticFullySelectedKey(fieldKey: string) {
  const current = semanticFullySelectedFilterKeys()
  if (!current.delete(fieldKey)) {
    return
  }
  emit('fully-selected-keys-change', Array.from(current))
}

watch(
  () => optionSubjectKey(),
  (_nextSubject, previousSubject) => {
    optionStore.resetSubject(previousSubject)
    clearSharedLookupCacheForSubject(previousSubject)
    remoteOptions.value = {}
    remoteCascadeIndexes.value = {}
    remoteCascadeReady.value = {}
    remoteCascadeLoading.value = {}
    invalidateSharedLookupRequests()
    sharedLookupRowVersions.clear()
    sharedLookupOptionsCache.clear()
    Object.keys(remoteOptionPending).forEach((key) => delete remoteOptionPending[key])
    sharedLookupSelectAllIntents.clear()
    selectControlRuntime.clearTreeOptions()
    dependencySignatures.clear()
    props.filters.forEach((field) => detachIncrementalOptionScroll(field.key))
    optionPanelWidthDisposers.forEach((dispose) => dispose())
    optionPanelWidthDisposers.clear()
    optionPanelInitialWidthCache.clear()
    Object.keys(observedOptionWidths).forEach((key) => delete observedOptionWidths[key])
    Object.keys(incrementalOptionLimits).forEach((key) => delete incrementalOptionLimits[key])
  }
)

onBeforeUnmount(() => {
  searchFormDisposed = true
  cancelScheduledSearchMaxRowWidth()
  stopSelectorRefreshTimer()
  unbindSearchInteractions()
  optionPanelWidthDisposers.forEach((dispose) => dispose())
  optionPanelWidthDisposers.clear()
  optionPanelInitialWidthCache.clear()
  props.filters.forEach((field) => detachIncrementalOptionScroll(field.key))
  disposeOptionCopyMenu()
  invalidateSharedLookupRequests()
  optionStore.dispose()
})

watch(
  () => props.filters.map((field) => `${field.key}:${optionRequestKey(field)}`).join('|'),
  () => {
    props.filters.forEach((field) => {
      const signature = optionDependencySignature(field)
      const previous = dependencySignatures.get(field.key)
      dependencySignatures.set(field.key, signature)
      if (previous !== undefined && previous !== signature && field.remoteOnDependencyChange === true) {
        if (isMultiValueField(field)) {
          commitMultiSelectInteraction(field, [], false)
        } else {
          emit('set-filter', field.key, '')
        }
      }
      // On-open option sources are driven by visible-change, not schema mount.
      if (field.remoteOnOpen === true) {
        return
      }
      loadRemoteOptions(field)
    })
  },
  { immediate: true }
)

watch(
  () => props.remoteOptionPrefetchReady,
  (ready) => {
    if (ready === false) {
      return
    }
    props.filters.forEach((field) => {
      if (isDeferredRemoteOptions(field)) {
        loadRemoteOptions(field)
      }
    })
  }
)

watch(
  () => sharedLookupGroups().map((group) => {
    const valueSignatures: Record<string, string> = {}
    group.levels.forEach((level) => {
      valueSignatures[level.fieldKey] = optionValueSignature(props.values[level.fieldKey])
    })
    return { ...group, valueSignatures }
  }),
  (groups, previousGroups) => {
    groups.forEach((group) => {
      reconcileSharedLookupSelectAllIntents(group.requestKey, group.levels)
      if (remoteCascadeReady.value[group.requestKey] !== true) {
        return
      }
      const previous = previousGroups?.find((item) => item.requestKey === group.requestKey)
      const changed = group.levels.find((level) => group.valueSignatures[level.fieldKey] !== previous?.valueSignatures[level.fieldKey])
      if (!changed) {
        return
      }
      const index = sharedLookupIndexFor(group.requestKey, group.levels)
      const updates = pruneInvalidCascadingValues(index, props.values, group.levels, changed.fieldKey)
      Object.entries(updates).forEach(([fieldKey, value]) => emit('set-filter', fieldKey, value))
    })
  },
  { deep: true }
)

watch(
  virtualTreeControlSignature,
  () => {
    props.filters.forEach((field) => {
      if (usesVirtualTreeSelect(field)) {
        scheduleVirtualTreeCheckedSync(field.key)
      }
    })
  },
  { flush: 'post' }
)

function isSelect(field: FlowDeskFilter) {
  return (field.type === 'select' || field.type === 'multiSelect') && !hasNestedOptions(field)
}

function isTreeSelect(field: FlowDeskFilter) {
  return field.type === 'treeSelect'
    || ((field.type === 'select' || field.type === 'multiSelect') && hasNestedOptions(field))
}

function usesVirtualTreeSelect(field: FlowDeskFilter) {
  // All tree selectors use one virtual popover so node clicks stay predictable
  // and do not close the dropdown after updating a multi-select value.
  return isTreeSelect(field)
}

function hasNestedOptions(field: FlowDeskFilter) {
  return hasNestedOptionItems(rawFilterOptions(field))
}

function usesVirtualSelect(field: FlowDeskFilter) {
  if (!isSelect(field) && !isMultiValueField(field)) {
    return false
  }
  if (isTreeSelect(field)) {
    return false
  }
  // Shared lookups start empty and stream thousands of rows. Keep the renderer
  // stable from the first open; switching to the virtual component after the
  // first chunk arrives would unmount the dropdown the user just opened.
  if (isSharedLookup(field)) {
    return true
  }
  return usesVirtualOptions(field, filterOptions(field))
}

const observedOptionWidths = reactive<Record<string, number>>({})
const optionPanelWidthDisposers = new Map<string, () => void>()
const optionPanelInitialWidthCache = new Map<string, {
  source: FlowDeskOption[]
  pinnable: boolean
  width: number
}>()
const optionPanelViewportWidth = ref(typeof window === 'undefined' ? 1024 : window.innerWidth)

function optionPanelMaxWidth(field: FlowDeskFilter) {
  const viewportLimit = Math.max(120, optionPanelViewportWidth.value - 24)
  const configured = Number(field.optionPanel?.maxWidth)
  return Number.isFinite(configured) && configured > 0
    ? Math.min(viewportLimit, Math.max(120, configured))
    : viewportLimit
}

function virtualTreePopoverWidth(field: FlowDeskFilter) {
  const options = filterOptions(field)
  const pinnable = optionPinningEnabled(field) && !hasNestedOptions(field)
  let cached = optionPanelInitialWidthCache.get(field.key)
  if (!cached || cached.source !== options || cached.pinnable !== pinnable) {
    const measuredOptions = isSharedLookup(field)
      ? options.slice(0, INCREMENTAL_OPTION_INITIAL)
      : options
    cached = { source: options, pinnable, width: measureOptionPanelWidth(measuredOptions, { pinnable }) }
    optionPanelInitialWidthCache.set(field.key, cached)
  }
  return Math.min(
    optionPanelMaxWidth(field),
    Math.max(Number(field.width || 150), cached.width, observedOptionWidths[field.key] || 0)
  )
}

/** Observe only mounted option rows; width changes never replace the option source. */
function attachOptionPanelWidth(field: FlowDeskFilter, popperClass: string) {
  detachOptionPanelWidth(field.key)
  const panel = document.querySelector<HTMLElement>(`.${popperClass.split(' ').pop()}`)
  if (!panel) return
  optionPanelWidthDisposers.set(field.key, observeOptionPanelWidth(panel, (width, viewportWidth) => {
    optionPanelViewportWidth.value = viewportWidth
    observedOptionWidths[field.key] = Math.max(observedOptionWidths[field.key] || 0, width)
  }))
}

function detachOptionPanelWidth(fieldKey: string) {
  optionPanelWidthDisposers.get(fieldKey)?.()
  optionPanelWidthDisposers.delete(fieldKey)
}

function selectPopperClass(field: FlowDeskFilter) {
  const mode = isMultiValueField(field) ? 'multi' : 'single'
  return `fd-select-options-popper fd-select-options-popper--${mode} fd-select-options-popper--${safeDomKey(field.key)}`
}

function virtualTreePopperClass(field: FlowDeskFilter) {
  return `fd-virtual-tree-select-popper fd-virtual-tree-select-popper--${safeDomKey(field.key)}`
}

function virtualTreePopoverVisible(field: FlowDeskFilter) {
  return openVirtualTreePopovers.value[field.key] === true
}

function setVirtualTreePopoverVisible(field: FlowDeskFilter, visible: boolean) {
  openVirtualTreePopovers.value = {
    ...openVirtualTreePopovers.value,
    [field.key]: visible
  }
  if (visible) {
    void nextTick(() => {
      attachOptionPanelWidth(field, virtualTreePopperClass(field))
      focusSelectSearch(field)
    })
  } else {
    setSelectQuery(field, '')
    detachOptionPanelWidth(field.key)
    blurActiveSearchControl()
  }
}

function toggleVirtualTreePopover(field: FlowDeskFilter) {
  setVirtualTreePopoverVisible(field, !virtualTreePopoverVisible(field))
}

function closeVirtualTreePopoverOnOutside(event: PointerEvent) {
  if (!Object.values(openVirtualTreePopovers.value).some(Boolean)) {
    return
  }
  const path = typeof event.composedPath === 'function' ? event.composedPath() : []
  const target = event.target
  if (!(target instanceof Element) && path.length === 0) {
    return
  }
  const insideFlowDeskTree = path.some((entry) => (
    entry instanceof Element
    && entry.matches('.fd-virtual-tree-select__trigger, .fd-virtual-tree-select-popper, .fd-option-copy-menu')
  ))
  if (insideFlowDeskTree || (target instanceof Element && target.closest('.fd-virtual-tree-select__trigger, .fd-virtual-tree-select-popper, .fd-option-copy-menu'))) {
    return
  }
  openVirtualTreePopovers.value = {}
  props.filters.forEach((field) => {
    setSelectQuery(field, '')
    detachOptionPanelWidth(field.key)
  })
  blurActiveSearchControl()
}

function selectPopperStyle(field: FlowDeskFilter) {
  const width = virtualTreePopoverWidth(field)
  const triggerEl = searchPanelRef.value?.querySelector<HTMLElement>(
    `[data-fd-search-key="${safeDomKey(field.key)}"] .fd-ui-select-trigger, [data-fd-search-key="${safeDomKey(field.key)}"] .fd-ui-vselect`
  )
  const triggerWidth = triggerEl ? Math.ceil(triggerEl.getBoundingClientRect().width) : 0
  const maxWidth = optionPanelMaxWidth(field)
  const effectiveMinWidth = Math.min(maxWidth, Math.max(Number(field.width || 150), width, triggerWidth))
  return {
    minWidth: `${effectiveMinWidth}px`,
    maxWidth: `${maxWidth}px`
  }
}

function virtualTreeOptions(field: FlowDeskFilter) {
  return selectControlRuntime.filteredTreeOptions(
    field.key,
    filterOptions(field),
    true,
    selectedOptionKeys(field)
  )
}

function setVirtualTreeQuery(field: FlowDeskFilter, value: unknown) {
  selectControlRuntime.setQuery(field.key, value)
}

function setVirtualTreeQueryFromEvent(field: FlowDeskFilter, event: Event) {
  const target = event.target
  setVirtualTreeQuery(field, target instanceof HTMLInputElement ? target.value : '')
}

function selectQuery(field: FlowDeskFilter) {
  return selectControlRuntime.query(field.key)
}

function setSelectQuery(field: FlowDeskFilter, value: unknown) {
  if (isSharedLookup(field) && selectControlRuntime.query(field.key) !== String(value || '')) {
    incrementalOptionLimits[field.key] = INCREMENTAL_OPTION_INITIAL
  }
  selectControlRuntime.setQuery(field.key, value)
}

function selectSearchRefSetter(fieldKey: string) {
  return (instance: unknown) => {
    if (instance && typeof instance === 'object') {
      selectSearchRefs.set(fieldKey, instance as { focus?: () => void })
    } else {
      selectSearchRefs.delete(fieldKey)
    }
  }
}

function focusSelectSearch(field: FlowDeskFilter) {
  void nextTick(() => {
    const focusNativeInput = () => {
    const poppers = document.querySelectorAll<HTMLElement>(
      `.${selectPopperClass(field).split(' ').pop()}, .${virtualTreePopperClass(field).split(' ').pop()}`
    )
    const popper = Array.from(poppers).find((item) => item.getBoundingClientRect().width > 0)
    const nativeInput = popper?.querySelector<HTMLInputElement>('.fd-select-panel__search input')
    if (nativeInput) {
      nativeInput.focus()
      return true
    }
    const input = selectSearchRefs.get(field.key)
    if (input && typeof input.focus === 'function') {
      input.focus()
      return true
    }
    return false
    }
    focusNativeInput()
    window.setTimeout(focusNativeInput, 80)
  })
}

function virtualTreeCheckedKeys(field: FlowDeskFilter) {
  const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
  return state.allSelected
    ? [FD_SELECT_ALL_VALUE, ...state.values]
    : state.values
}

function virtualTreeControlSignature() {
  return props.filters.flatMap((field) => {
    const options = filterOptions(field)
    if (!isTreeSelect(field)) {
      return []
    }
    return [`${field.key}:${optionValueSignature(props.values[field.key])}:${optionTreeSignature(options)}`]
  }).join('|')
}

function virtualTreeRefSetter(fieldKey: string) {
  const cached = virtualTreeRefSetters.get(fieldKey)
  if (cached) {
    return cached
  }
  const setter = (instance: unknown) => setVirtualTreeRef(fieldKey, instance)
  virtualTreeRefSetters.set(fieldKey, setter)
  return setter
}

function setVirtualTreeRef(fieldKey: string, instance: unknown) {
  const tree = instance as VirtualTreeInstance | null
  if (!tree || typeof tree.setCheckedKeys !== 'function') {
    virtualTreeRefs.delete(fieldKey)
    virtualTreeSyncRevisions.set(fieldKey, (virtualTreeSyncRevisions.get(fieldKey) || 0) + 1)
    return
  }
  if (virtualTreeRefs.get(fieldKey) === tree) {
    return
  }
  virtualTreeRefs.set(fieldKey, tree)
  scheduleVirtualTreeCheckedSync(fieldKey)
}

function scheduleVirtualTreeCheckedSync(fieldKey: string) {
  const tree = virtualTreeRefs.get(fieldKey)
  if (!tree) {
    return
  }
  const revision = (virtualTreeSyncRevisions.get(fieldKey) || 0) + 1
  virtualTreeSyncRevisions.set(fieldKey, revision)
  // Two ticks let Element Plus ingest replacement tree data before re-applying external keys.
  void nextTick(() => nextTick(() => {
    if (virtualTreeSyncRevisions.get(fieldKey) !== revision || virtualTreeRefs.get(fieldKey) !== tree) {
      return
    }
    const field = props.filters.find((item) => item.key === fieldKey)
    if (!field || !usesVirtualTreeSelect(field)) {
      return
    }
    tree.setCheckedKeys(virtualTreeCheckedKeys(field))
  }))
}

function virtualTreeExpandedKeys(field: FlowDeskFilter) {
  return selectControlRuntime.expandedTreeKeys(field.key, field, filterOptions(field))
}

function handleVirtualTreeCheck(field: FlowDeskFilter, option: FlowDeskOption) {
  if (!option || typeof option !== 'object') {
    return
  }
  setTreeNodeFilter(field, option)
}

function virtualSelectOptions(field: FlowDeskFilter) {
  // Search scans the complete source, but both empty and filtered projections
  // stay bounded; scrolling expands the matching projection on demand.
  const renderLimit = isSharedLookup(field)
    ? incrementalOptionLimits[field.key] || INCREMENTAL_OPTION_INITIAL
    : 0
  return selectControlRuntime.virtualOptions(
    field.key,
    filterOptions(field),
    isMultiValueField(field),
    renderLimit
  )
}

function virtualSelectFilterMethod(field: FlowDeskFilter) {
  return selectControlRuntime.filterMethod(field.key)
}

function isEmptySelectValue(field: FlowDeskFilter) {
  const value = fieldValue(field.key)
  return value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0)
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

function fieldLabel(field: FlowDeskFilter) {
  return field.label || ''
}

function fieldHelp(field: FlowDeskFilter) {
  return field.help || ''
}

function fieldPlaceholder(field: FlowDeskFilter, fallback: string) {
  if (field.hint) {
    return field.hint
  }
  if (Array.isArray(field.placeholder)) {
    return field.placeholder[0] || fallback
  }
  if (fallback === '请选择' && field.placeholder === '请输入') {
    return fallback
  }
  return field.placeholder || fallback
}

function fieldValue(key: string) {
  return props.values[key]
}

function fieldInputId(key: string) {
  return `fd-search-${safeDomKey(key)}`
}

function fieldInputName(key: string) {
  return `search[${key}]`
}

function rangeInputId(key: string, side: string) {
  return `${fieldInputId(key)}-${side}`
}

function rangeInputName(key: string, side: string) {
  return `${fieldInputName(key)}[${side}]`
}

function safeDomKey(key: string) {
  return key.replace(/[^a-zA-Z0-9_-]/g, '-')
}

function setFilter(key: string, value: unknown) {
  const field = props.filters.find((item) => item.key === key)
  if (field?.forceDefault === true && isEmptyValue(value) && field.defaultValue !== undefined) {
    emit('set-filter', key, cloneDefaultValue(field.defaultValue))
    return
  }
  emit('set-filter', key, value)
}

function setSelectFilter(field: FlowDeskFilter, value: unknown) {
  if (isMultiValueField(field)) {
    if (Array.isArray(value) && value.length === 0) {
      commitMultiSelectInteraction(
        field,
        retainDisabledSelectedValues(
          field,
          field.forceDefault === true && field.defaultValue !== undefined
            ? normalizeDefaultMultiValue(field.defaultValue)
            : []
        ),
        false
      )
      return
    }
    const options = filterOptions(field)
    const nextValue = usesVirtualSelect(field)
      ? virtualMultiSelectUpdate(value, fieldValue(field.key), options)
      : nextMultiSelectValues(value, options, fieldValue(field.key))
    const explicitlySelectedAll = Array.isArray(value)
      && value.some((item) => String(item) === FD_SELECT_ALL_VALUE)
      && hasOptionValue(nextValue)
      && !hasExclusionValues(nextValue)
    commitMultiSelectInteraction(field, retainDisabledSelectedValues(field, nextValue), explicitlySelectedAll)
    return
  }
  emit(
    'set-filter',
    field.key,
    field.forceDefault === true && isEmptyValue(value) && field.defaultValue !== undefined
      ? cloneDefaultValue(field.defaultValue)
      : value
  )
  // P2 fix: close single-select popper after selection by blurring the select input
  nextTick(() => {
    const active = document.activeElement
    if (active instanceof HTMLElement && active.closest('.fd-search-select')) {
      active.blur()
    }
  })
}

/**
 * Handle the label itself as the selection target.
 * Element's option wrapper still owns keyboard and row interactions, while this
 * explicit path keeps clicks on slotted text reliable when a custom row or
 * pin button stops propagation.
 */
function optionRowBindings(field: FlowDeskFilter, option: FlowDeskOption): OptionRowBinding {
  return {
    pinned: isOptionPinned(field, option),
    disabled: !!option.disabled,
    contextmenu: (event) => openOptionCopyMenu(event, option, field),
    select: isMultiValueField(field) ? undefined : () => handleOptionTextClick(field, option)
  }
}

function handleOptionTextClick(field: FlowDeskFilter, option: FlowDeskOption) {
  if (option.disabled) return
  if (isMultiValueField(field)) {
    const nextValue = toggleMultiSelectNodeValue(
      props.values[field.key],
      option,
      filterOptions(field)
    )
    const explicitlySelectedAll = String(option.value) === FD_SELECT_ALL_VALUE
      && nextValue.length > 0
    commitMultiSelectInteraction(field, retainDisabledSelectedValues(field, nextValue), explicitlySelectedAll)
    return
  }
  setSelectFilter(field, String(fieldValue(field.key)) === String(option.value) ? '' : option.value)
}

function isEmptyValue(value: unknown) {
  return value === undefined || value === null || value === ''
    || (Array.isArray(value) && value.length === 0)
}

function cloneDefaultValue(value: unknown): unknown {
  if (Array.isArray(value)) return value.map((item) => cloneDefaultValue(item))
  if (value && typeof value === 'object') return JSON.parse(JSON.stringify(value))
  return value
}

function normalizeDefaultMultiValue(value: unknown): Array<string | number> {
  const values = Array.isArray(value) ? value : [value]
  return values.filter((item) => item !== undefined && item !== null && item !== '')
    .map((item) => item as string | number)
}

function commitMultiSelectInteraction(
  field: FlowDeskFilter,
  nextValue: Array<string | number>,
  explicitlySelectedAll: boolean
) {
  if (explicitlySelectedAll) {
    addSharedLookupSelectAllIntent(field)
  } else {
    clearSharedLookupSelectAllIntent(field)
    if (!fullySelectedFilterStateReady(field)) {
      emitWithoutSemanticFullySelectedKey(field.key)
    }
  }
  emit('set-filter', field.key, nextValue)
}

function selectModelValue(field: FlowDeskFilter) {
  const value = fieldValue(field.key)
  if (isMultiValueField(field)) {
    if (!hasOptionValue(value)) {
      return []
    }
    if (hasSelectAllValue(value) && !hasExclusionValues(value)) {
      return [FD_SELECT_ALL_VALUE]
    }
    const options = filterOptions(field)
    if (usesVirtualSelect(field)) {
      return virtualMultiSelectModel(value, options)
    }
    const state = buildSelectDisplayState(value, options)
    return state.allSelected
      ? [FD_SELECT_ALL_VALUE, ...state.values]
      : state.values
  }
  const matched = flattenOptions(filterOptions(field))
    .find((option) => String(option.value) === String(value))
  return matched ? matched.value : value
}

function selectDisplayLabel(field: FlowDeskFilter) {
  const value = fieldValue(field.key)
  if (!hasOptionValue(value)) {
    return ''
  }
  const matched = flattenOptions(filterOptions(field))
    .find((option) => String(option.value) === String(value))
  return matched?.label || (hasOptionValue(value) ? String(value) : '')
}

function handleSelectVisibleChange(field: FlowDeskFilter, visible: boolean) {
  if (!visible) {
    setSelectQuery(field, '')
    detachOptionPanelWidth(field.key)
    detachIncrementalOptionScroll(field.key)
    blurActiveSearchControl()
    return
  }
  // Shared lookup snapshots can be large; load once on open instead of competing
  // with initial report data, and defer panel width measurement to the next frame
  // so opening the virtual dropdown paints immediately without layout thrashing.
  if (isSharedLookup(field)) {
    loadRemoteOptions(field)
    initializeIncrementalOptionLimit(field)
    void nextTick(() => attachIncrementalOptionScroll(field))
  }
  scheduleSelectDropdownReset(selectPopperClass(field))
  void nextTick(() => {
    focusSelectSearch(field)
    const popperClass = selectPopperClass(field)
    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(() => attachOptionPanelWidth(field, popperClass))
    } else {
      attachOptionPanelWidth(field, popperClass)
    }
  })
}

/** Initialize the first rendered batch without affecting the full option model. */
function initializeIncrementalOptionLimit(field: FlowDeskFilter) {
  if (!isSharedLookup(field)) {
    return
  }
  if (!incrementalOptionLimits[field.key]) {
    incrementalOptionLimits[field.key] = INCREMENTAL_OPTION_INITIAL
  }
}

function expandIncrementalOptionLimit(field: FlowDeskFilter) {
  if (!isSharedLookup(field)) {
    return false
  }
  const current = incrementalOptionLimits[field.key] || INCREMENTAL_OPTION_INITIAL
  const options = filterOptions(field)
  const projection = selectControlRuntime.virtualOptions(field.key, options, isMultiValueField(field), current)
  // A short filtered page is exhausted. A full page may have further matches;
  // one extra expansion at an exact boundary is harmless and avoids truncation.
  if (projection.length < current) {
    return false
  }
  const total = options.length + (isMultiValueField(field) ? 1 : 0)
  if (current >= total) {
    return false
  }
  incrementalOptionLimits[field.key] = Math.min(total, current + INCREMENTAL_OPTION_STEP)
  return true
}

/**
 * Grow the option projection at its boundary while preserving the current viewport.
 * SelectV2 resets scroll after replacing filtered options; restore after its queued
 * reset and notify the virtual list so DOM rows agree with the native offset.
 * Closing/reopening the panel or changing the query cancels a pending restoration.
 */
function attachIncrementalOptionScroll(field: FlowDeskFilter) {
  const popperClass = selectPopperClass(field).split(' ').pop() || ''
  const popper = document.querySelector<HTMLElement>(`.${popperClass}`)
  if (!popper) {
    return
  }
  detachIncrementalOptionScroll(field.key)
  const handler = (event: Event) => {
    const target = event.target
    if (!(target instanceof HTMLElement)) {
      return
    }
    // Empty and short lists can still emit scroll resets. Expand only when the
    // virtual list is actually scrollable and the user has reached its boundary.
    if (target.scrollHeight <= target.clientHeight + 80) {
      return
    }
    const distance = target.scrollHeight - target.scrollTop - target.clientHeight
    if (distance <= 80) {
      const scrollTop = target.scrollTop
      const query = selectControlRuntime.query(field.key)
      if (!expandIncrementalOptionLimit(field)) {
        return
      }
      void nextTick(() => nextTick(() => {
        if (incrementalOptionScrollBindings.get(field.key) !== binding
          || !target.isConnected
          || selectControlRuntime.query(field.key) !== query) {
          return
        }
        target.scrollTop = scrollTop
        target.dispatchEvent(new Event('scroll'))
      }))
    }
  }
  const binding = { popper, handler }
  popper.addEventListener('scroll', handler, { capture: true, passive: true })
  incrementalOptionScrollBindings.set(field.key, binding)
}

function detachIncrementalOptionScroll(fieldKey: string) {
  const binding = incrementalOptionScrollBindings.get(fieldKey)
  if (!binding) {
    return
  }
  binding.popper.removeEventListener('scroll', binding.handler, { capture: true })
  incrementalOptionScrollBindings.delete(fieldKey)
}

function sharedLookupLoading(field: FlowDeskFilter) {
  if (!isSharedLookup(field)) {
    return false
  }
  const requestKey = optionRequestKey(field)
  return remoteCascadeLoading.value[requestKey] === true
    && !remoteCascadeIndexes.value[requestKey]
}

function scheduleSelectDropdownReset(popperClass: string, delayed = false) {
  const reset = () => {
    const selector = `.${popperClass.split(' ').pop()}`
    document.querySelectorAll<HTMLElement>(selector).forEach((popper) => {
      popper.querySelectorAll<HTMLElement>([
        '[role="listbox"]'
      ].join(',')).forEach((element) => {
        element.scrollTop = 0
        element.dispatchEvent(new Event('scroll'))
      })
    })
  }
  nextTick(reset)
  if (delayed) {
    // The column search input is focused again after 80ms; Element Plus may
    // restore the last selected option during that focus, so reset afterwards.
    window.setTimeout(reset, 120)
  }
}

function selectFilterMethod(field: FlowDeskFilter) {
  return (query: string) => {
    const visibleValues = new Set<string>()
    if (isMultiValueField(field)) {
      visibleValues.add(FD_SELECT_ALL_VALUE)
    }
    filterOptions(field).forEach((option) => {
      if (option.children?.length) {
        option.children.forEach((child) => {
          if (optionMatchesQuery(child, query, option.label)) {
            visibleValues.add(String(child.value))
          }
        })
      } else if (optionMatchesQuery(option, query)) {
        visibleValues.add(String(option.value))
      }
    })
    document.querySelectorAll<HTMLElement>(`[data-fd-option-owner="${safeDomKey(field.key)}"]`).forEach((element) => {
      element.hidden = !visibleValues.has(String(element.dataset.fdOptionValue || ''))
    })
  }
}

function treeSelectOptions(field: FlowDeskFilter): FlowDeskOption[] {
  return selectQuery(field).trim()
    ? selectControlRuntime.filteredTreeOptions(field.key, filterOptions(field))
    : selectControlRuntime.treeOptions(filterOptions(field))
}

function handleTreeSelectNodeClick(field: FlowDeskFilter, option: FlowDeskOption) {
  if (!option || typeof option !== 'object') {
    return
  }
  setTreeNodeFilter(field, option)
  if (usesVirtualTreeSelect(field)) {
    setVirtualTreePopoverVisible(field, true)
  }
}

function setTreeNodeFilter(field: FlowDeskFilter, option: FlowDeskOption) {
  const nextValue = toggleMultiSelectNodeValue(props.values[field.key], option, filterOptions(field))
  const explicitlySelectedAll = String(option.value) === FD_SELECT_ALL_VALUE && nextValue.length > 0
  const shouldPreserveUnloadedValues = String(option.value) !== FD_SELECT_ALL_VALUE || explicitlySelectedAll
  commitMultiSelectInteraction(
    field,
    retainDisabledSelectedValues(
      field,
      shouldPreserveUnloadedValues ? preservePendingUnloadedValues(field, nextValue) : nextValue
    ),
    explicitlySelectedAll
  )
}

function clearMultiSelectFilter(field: FlowDeskFilter) {
  const nextValue = retainDisabledSelectedValues(
    field,
    field.forceDefault === true && field.defaultValue !== undefined
      ? normalizeDefaultMultiValue(field.defaultValue)
      : []
  )
  commitMultiSelectInteraction(field, nextValue, false)
  setSelectQuery(field, '')
}

/**
 * Disabled options are mandatory selections supplied by field configuration.
 * Clearing or toggling the selectable portion must retain values that were
 * already selected and marked disabled across every multi-select type.
 */
function retainDisabledSelectedValues(
  field: FlowDeskFilter,
  nextValue: Array<string | number>
): Array<string | number> {
  return retainDisabledOptionValues(props.values[field.key], nextValue, filterOptions(field))
}

function preservePendingUnloadedValues(
  field: FlowDeskFilter,
  nextValue: Array<string | number>
) {
  if (fullySelectedFilterStateReady(field)) {
    return nextValue
  }
  const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
  const loadedValues = new Set(state.allValues.map(String))
  const unloadedValues = state.values.filter((value) => !loadedValues.has(String(value)))
  return mergeOptionValues(nextValue, unloadedValues)
}

function multiSelectDisplayItems(field: FlowDeskFilter) {
  if (!hasOptionValue(props.values[field.key])) {
    return []
  }
  const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
  return state.displayItems
}

function selectDisplayAvailableWidth(field: FlowDeskFilter) {
  const width = Number(field.width || 180)
  if (!Number.isFinite(width) || width <= 0) {
    return 180
  }
  return Math.max(92, Math.min(420, width - 8))
}

function visibleMultiSelectTags(field: FlowDeskFilter) {
  return buildVisibleSelectDisplayItems(
    multiSelectDisplayItems(field),
    selectDisplayAvailableWidth(field)
  ).visibleItems
}

function hiddenMultiSelectTagCount(field: FlowDeskFilter) {
  return buildVisibleSelectDisplayItems(
    multiSelectDisplayItems(field),
    selectDisplayAvailableWidth(field)
  ).hiddenCount
}

function removeMultiSelectTag(field: FlowDeskFilter, removedValues: Array<string | number>) {
  const state = buildSelectDisplayState(props.values[field.key], filterOptions(field))
  // Removing the 'all minus k' exclusion bundle restores the full all selection.
  if (state.allSelected && removedValues.some((value) => isExcludedSelectValue(value))) {
    commitMultiSelectInteraction(field, [FD_SELECT_ALL_VALUE], true)
    return
  }
  const removedSet = new Set(removedValues.map(String))
  commitMultiSelectInteraction(
    field,
    retainDisabledSelectedValues(field, state.values.filter((value) => !removedSet.has(String(value)))),
    false
  )
}

function resolveFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
  const options = rawFilterOptions(field)
  if (options.length === 0) {
    return options
  }
  const scope = optionPinScope()
  const revision = optionPinRevision.value
  const complete = !isSharedLookup(field) || remoteCascadeReady.value[optionRequestKey(field)] === true
  const cached = pinnedOptionsCache.get(field.key)
  if (cached && cached.source === options && cached.scope === scope && cached.revision === revision && cached.complete === complete) {
    return cached.options
  }
  const sorted = sortOptionItems(options, field.optionSort)
  const ordered = moveDisabledOptionsLast(
    loadOrderedPinnedOptions(scope, field.key, sorted, undefined, complete).options
  )
  pinnedOptionsCache.set(field.key, { source: options, scope, revision, complete, options: ordered })
  return ordered
}

function filterOptions(field: FlowDeskFilter): FlowDeskOption[] {
  if (isSharedLookup(field)) {
    return resolveFilterOptions(field)
  }
  const epoch = filterOptionsEpoch.value
  const cached = filterOptionsCache.get(field.key)
  if (cached && cached.epoch === epoch) {
    return cached.options
  }
  const options = resolveFilterOptions(field)
  filterOptionsCache.set(field.key, { epoch, options })
  return options
}

function rawFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
  const requestKey = optionRequestKey(field)
  if (isSharedLookup(field)) {
    return sharedLookupFilterOptions(field)
  }
  if (field.optionsApi && remoteOptions.value[requestKey]) {
    return remoteOptions.value[requestKey]
  }
  if (Array.isArray(field.options)) {
    return field.options
  }
  return field.options?.items || []
}

/**
 * Shared lookup rendering is hot: every search-panel render asks every select for options.
 * Cache by the cascade row set and only the ancestor values that can change this field.
 * The row array reference changes after each option chunk, so progressive loading stays correct.
 */
function sharedLookupFilterOptions(field: FlowDeskFilter): FlowDeskOption[] {
  const requestKey = optionRequestKey(field)
  const levels = sharedLookupLevels(field)
  const index = sharedLookupIndexFor(requestKey, levels)
  const targetIndex = levels.findIndex((level) => level.fieldKey === field.key)
  const ancestors = targetIndex >= 0 ? levels.slice(0, targetIndex) : []
  const dependencySignature = ancestors
    .map((level) => `${level.fieldKey}=${selectedOptionValues(props.values[level.fieldKey]).join(',')}`)
    .join('|')
  const noSelectedAncestors = ancestors.every((level) => !hasOptionValue(props.values[level.fieldKey]))
  if (noSelectedAncestors) {
    return index.allOptions?.get(field.key) || []
  }
  const indexId = sharedLookupIndexId(index)
  const rowsVersion = sharedLookupRowVersions.get(requestKey) || 0
  const cacheKey = `${requestKey}\u0000${field.key}\u0000${indexId}\u0000${rowsVersion}\u0000${dependencySignature}`
  const cached = sharedLookupOptionsCache.get(cacheKey)
  if (cached) {
    return cached.options
  }
  const options = cascadingOptionsForField(
    index,
    field.key,
    props.values,
    levels
  )
  if (sharedLookupOptionsCache.size >= 100) {
    sharedLookupOptionsCache.clear()
  }
  sharedLookupOptionsCache.set(cacheKey, { options })
  return options
}

/**
 * The shared source index is prebuilt once per subject+source and shared across tabs.
 */
function sharedLookupIndexFor(requestKey: string, _levels: CascadingOptionLevel[]): CascadingOptionIndex {
  return remoteCascadeIndexes.value[requestKey] || emptyCascadingIndex
}

function sharedLookupIndexId(index: CascadingOptionIndex) {
  let id = sharedLookupIndexIdentity.get(index)
  if (!id) {
    id = ++sharedLookupIndexIdentityNext
    sharedLookupIndexIdentity.set(index, id)
  }
  return id
}

function selectDropdownOptions(field: FlowDeskFilter) {
  const options = filterOptions(field)
  const query = selectQuery(field).trim()
  const filtered = query
    ? options.flatMap((option) => {
      if (!option.children?.length) {
        return optionMatchesQuery(option, query) ? [option] : []
      }
      const children = option.children.filter((child) =>
        optionMatchesQuery(child, query, option.label))
      return children.length ? [{ ...option, children }] : []
    })
    : options
  return isMultiValueField(field) && filtered.length
    ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...filtered]
    : filtered
}

/**
 * Return concrete option identities that are selected in the current control.
 * The stored model may contain the compact "all" marker or exclusion markers;
 * trigger labels resolve against the full source independently of the query.
 */
function selectedOptionKeys(field: FlowDeskFilter, options = filterOptions(field)): Set<string> {
  // "全选" is a compact semantic value for large sources. Expanding it here
  // would defeat lazy rendering and would make every search result contain
  // thousands of rows. The query itself still returns matching rows.
  if (hasSelectAllValue(props.values[field.key])) {
    return new Set()
  }
  const state = buildSelectDisplayState(props.values[field.key], options)
  const selected = new Set(state.values.map(String))
  state.exclusionValues.forEach((value) => selected.delete(String(value)))
  return selected
}

function optionKey(option: FlowDeskOption, parent?: FlowDeskOption) {
  const prefix = parent ? `${parent.value}:` : ''
  return `${prefix}${option.value}:${option.label}`
}

function loadRemoteOptions(field: FlowDeskFilter) {
  const api = field.optionsApi
  const requestKey = optionRequestKey(field)
  const sharedLookup = isSharedLookup(field)
  const deferredRemoteOptions = isDeferredRemoteOptions(field)
  // Exhaustive sources are released after initial rows settle. A remoteOnOpen
  // source additionally waits for an explicit control-open event.
  if (deferredRemoteOptions && props.remoteOptionPrefetchReady === false) {
    return
  }
  // Do not issue an uncached request while the authenticated subject is still
  // being attached to the page. The schema watcher will retry once the
  // subject/session revision is available; this avoids a duplicate lookup.
  if (field.optionSessionCache && !sessionSelectorSubject(field)
    && readFlowDeskBootstrap().user?.subjectCacheKey && !isSharedLookup(field)) {
    return
  }
  if (sharedLookup && semanticFullySelectedFilterKeys().has(field.key) && hasOptionValue(props.values[field.key])) {
    addSharedLookupSelectAllIntent(field)
  }
  if (
    !api
    || remoteOptionPending[requestKey]
    || remoteOptions.value[requestKey]
    || remoteCascadeIndexes.value[requestKey]
  ) {
    return
  }
  if (sharedLookup) {
    const levels = sharedLookupLevels(field)
    const cachedIndex = getCachedSharedLookupIndex(sharedLookupCacheKey(field, levels))
    if (cachedIndex) {
      publishSharedLookupIndex(requestKey, levels, cachedIndex)
      return
    }
    remoteCascadeReady.value[requestKey] = false
    remoteCascadeLoading.value[requestKey] = true
    sharedLookupRowVersions.set(requestKey, 0)
    sharedLookupOptionsCache.clear()
  }
  const generation = (sharedLookupRequestGenerations.get(requestKey) || 0) + 1
  if (sharedLookup) {
    sharedLookupRequestGenerations.set(requestKey, generation)
  }
  const request = sharedLookup
    ? loadSharedLookupSnapshot(api, requestKey, field, generation)
    : (sessionSelectorSubject(field) && !optionStore.isNonCacheable(requestKey)
        ? loadSessionSelector(field, requestKey)
        : loadOrdinarySelector(field, requestKey))
  const settled = request
    .catch((err) => {
      if (sharedLookup) {
        // An aborted request from a prior subject must not clear its replacement.
        if (!isCurrentSharedLookupRequest(requestKey, generation)) return
        deleteCascadeIndex(requestKey)
        remoteCascadeReady.value[requestKey] = false
        remoteCascadeLoading.value[requestKey] = false
        sharedLookupRowVersions.delete(requestKey)
        sharedLookupOptionsCache.clear()
      } else {
        deleteRemoteOptions(requestKey)
      }
      if (!isAuthExpiredError(err) && !isOptionAbortError(err)) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '加载搜索选项失败'))
      }
    })
    .finally(() => {
      if (remoteOptionPending[requestKey] === settled) delete remoteOptionPending[requestKey]
    })
  remoteOptionPending[requestKey] = settled
}

/** Only a stable authenticated session can persist framework-marked independent options. */
function sessionSelectorSubject(field: FlowDeskFilter): string {
  if (!field.optionSessionCache || !field.optionsApi || isSharedLookup(field)
    || field.remoteOnOpen || field.remoteOnDependencyChange || field.dependsOn?.length) return ''
  const user = readFlowDeskBootstrap().user
  if (!user?.subjectCacheKey || !user.sessionRevision || user.subjectCacheKey !== props.subjectCacheKey) return ''
  return `${user.subjectCacheKey}:${user.sessionRevision}`
}

function publishSelectorOptions(field: FlowDeskFilter, requestKey: string, items: FlowDeskOption[]) {
  if (searchFormDisposed || optionRequestKey(field) !== requestKey) return
  setRemoteOptions(requestKey, items)
  optionSnapshotRevision.value++
  syncSemanticSelectAllValue(field, items)
}

async function loadOrdinarySelector(field: FlowDeskFilter, requestKey: string) {
  const sessionRevision = readFlowDeskBootstrap().user?.sessionRevision
  const items = await loadSharedRemoteOptions(optionDataRuntime, optionSubjectKey(),
    field.optionsApi!, optionDependencyParams(field), normalizeOptionItems)
  if (readFlowDeskBootstrap().user?.sessionRevision === sessionRevision) {
    publishSelectorOptions(field, requestKey, items)
  }
}

/**
 * Reuse a session snapshot without blocking the page; after five minutes the shared
 * cache refreshes it in the background. Partial or unsupported sources revert to the
 * existing paginated runtime, and detached/changed-subject components ignore callbacks.
 */
async function loadSessionSelector(field: FlowDeskFilter, requestKey: string, refreshOnly = false) {
  const subject = sessionSelectorSubject(field)
  if (!subject || !field.optionsApi) return loadOrdinarySelector(field, requestKey)
  const api = field.optionsApi
  const current = () => !searchFormDisposed && optionRequestKey(field) === requestKey
    && sessionSelectorSubject(field) === subject
  const source = field.optionIdentity || api
  await optionStore.loadSnapshot<FlowDeskOption>({
    key: requestKey,
    subscriptionKey: JSON.stringify([subject, source, field.key]),
    api,
    subjectCacheKey: String(props.subjectCacheKey || ''),
    sessionCache: true,
    sourceIdentity: source,
    refreshOnly,
    normalizeItems: normalizeOptionItems,
    isCurrent: current,
    loadFallback: async () => {
      await loadOrdinarySelector(field, requestKey)
      return remoteOptions.value[requestKey] || []
    },
    onUpdate: (items) => {
      publishSelectorOptions(field, requestKey, items)
    },
    onInvalidate: (error) => {
      deleteRemoteOptions(requestKey)
      optionSnapshotRevision.value++
      if (error instanceof SelectorNotCacheableError) {
        void loadOrdinarySelector(field, requestKey).catch(() => { /* The control may retry on demand. */ })
      }
    }
  })
}

function sharedLookupCacheKey(field: FlowDeskFilter, levels = sharedLookupLevels(field)) {
  const sessionRevision = String(readFlowDeskBootstrap().user?.sessionRevision || 'default')
  const sourceKey = String(field.optionSource?.key || field.optionsApi || field.key)
  return buildSharedLookupCacheKey(optionSubjectKey(), sessionRevision, sourceKey, levels)
}

function publishSharedLookupIndex(
  requestKey: string,
  levels: CascadingOptionLevel[],
  index: CascadingOptionIndex
) {
  const rowsVersion = (sharedLookupRowVersions.get(requestKey) || 0) + 1
  setCascadeIndex(requestKey, index)
  sharedLookupRowVersions.set(requestKey, rowsVersion)
  remoteCascadeLoading.value[requestKey] = false
  remoteCascadeReady.value[requestKey] = true
  syncSharedLookupSelectAllValues(requestKey, levels)
  pruneLoadedSharedLookupValues(requestKey, levels)
}

/**
 * Publish one complete, authorized hierarchy atomically. Reuses the module-level
 * shared lookup cache across tabs and close/reopen cycles while discarding raw
 * 100k+ row arrays immediately after streaming index construction.
 */
function loadSharedLookupSnapshot(
  api: string,
  requestKey: string,
  field: FlowDeskFilter,
  generation: number
): Promise<void> {
  if (optionDataRuntime.isRemoteDisabled()) {
    return Promise.resolve()
  }
  const abortController = new AbortController()
  remoteOptionAbortControllers.set(requestKey, abortController)
  const levels = sharedLookupLevels(field)
  const cacheKey = sharedLookupCacheKey(field, levels)
  return (async () => {
    const index = await loadSharedLookupCached({
      cacheKey,
      subjectKey: optionSubjectKey(),
      api,
      levels,
      normalizeLegacyRows: normalizeCascadeOptionRows,
      signal: abortController.signal
    })
    if (searchFormDisposed || !isCurrentSharedLookupRequest(requestKey, generation)) return
    publishSharedLookupIndex(requestKey, levels, index)
  })().finally(() => {
    if (remoteOptionAbortControllers.get(requestKey) === abortController) {
      remoteOptionAbortControllers.delete(requestKey)
    }
  })
}

function isCurrentSharedLookupRequest(requestKey: string, generation: number) {
  return sharedLookupRequestGenerations.get(requestKey) === generation
}

function invalidateSharedLookupRequests() {
  remoteOptionAbortControllers.forEach((controller, requestKey) => {
    sharedLookupRequestGenerations.set(
      requestKey,
      (sharedLookupRequestGenerations.get(requestKey) || 0) + 1
    )
    controller.abort()
  })
  remoteOptionAbortControllers.clear()
}

/** Shallow record replacement keeps compact cascade indexes out of Vue's deep proxy graph. */
function setCascadeIndex(requestKey: string, index: CascadingOptionIndex) {
  remoteCascadeIndexes.value = { ...remoteCascadeIndexes.value, [requestKey]: markRaw(index) }
}

function deleteCascadeIndex(requestKey: string) {
  const next = { ...remoteCascadeIndexes.value }
  delete next[requestKey]
  remoteCascadeIndexes.value = next
}

function isDeferredRemoteOptions(field: FlowDeskFilter) {
  // remoteOnOpen owns its trigger; the prefetch-ready watcher must not start a large
  // shared lookup behind the user's back just because report data has finished loading.
  return field.remoteOnOpen !== true
    && (isSharedLookup(field) || field.deferRemoteOptions === true)
}

function sharedLookupLazyRender(field: FlowDeskFilter) {
  return field.optionSource?.mode === 'sharedLookup' && field.optionSource?.lazyRender === true
}

function retryRemoteOptions(field: FlowDeskFilter) {
  if (!field.optionsApi) {
    return
  }
  const requestKey = optionRequestKey(field)
  const pending = remoteOptionPending[requestKey]
  if (pending) {
    void pending.then(() => retryRemoteOptions(field))
    return
  }
  if (
    isSharedLookup(field)
      ? remoteCascadeReady.value[requestKey] === true
      : Object.prototype.hasOwnProperty.call(remoteOptions.value, requestKey)
  ) {
    return
  }
  loadRemoteOptions(field)
}

function optionDependencyParams(field: FlowDeskFilter) {
  const params: Record<string, unknown> = {}
  ;(field.dependsOn || []).forEach((key) => {
    const value = props.values[key]
    if (value !== undefined && value !== null && value !== '' && (!Array.isArray(value) || value.length > 0)) {
      params[key] = value
    }
  })
  return params
}

function optionDependencySignature(field: FlowDeskFilter) {
  return JSON.stringify(optionDependencyParams(field))
}

function optionRequestKey(field: FlowDeskFilter) {
  const sourceKey = isSharedLookup(field)
    ? `sharedLookup|${field.optionSource?.key || field.optionsApi || field.key}`
    : `${field.optionsApi || ''}|${optionDependencySignature(field)}`
  return `${optionSubjectKey()}|${sourceKey}`
}

function optionSubjectKey(value = props.subjectCacheKey) {
  return String(value || 'anonymous')
}

function sharedLookupGroups() {
  const groups = new Map<string, { requestKey: string; levels: CascadingOptionLevel[] }>()
  props.filters.forEach((field) => {
    if (!isSharedLookup(field)) {
      return
    }
    const requestKey = optionRequestKey(field)
    if (!groups.has(requestKey)) {
      groups.set(requestKey, { requestKey, levels: sharedLookupLevels(field) })
    }
  })
  return Array.from(groups.values())
}

function addSharedLookupSelectAllIntent(field: FlowDeskFilter) {
  if (!isSharedLookup(field)) {
    return
  }
  const requestKey = optionRequestKey(field)
  const fields = sharedLookupSelectAllIntents.get(requestKey) || new Set<string>()
  fields.add(field.key)
  sharedLookupSelectAllIntents.set(requestKey, fields)
}

function syncSemanticSelectAllValue(field: FlowDeskFilter, options: FlowDeskOption[]) {
  if (!semanticFullySelectedFilterKeys().has(field.key) || !hasOptionValue(props.values[field.key])) {
    return
  }
  if (hasSelectAllValue(props.values[field.key])) {
    return
  }
  const next = usesVirtualSelect(field)
    ? [FD_SELECT_ALL_VALUE]
    : buildSelectDisplayState([], options).allValues
  if (optionValueSignature(props.values[field.key]) !== optionValueSignature(next)) {
    emit('set-filter', field.key, next)
  }
}

function clearSharedLookupSelectAllIntent(field: FlowDeskFilter) {
  if (!isSharedLookup(field)) {
    return
  }
  const requestKey = optionRequestKey(field)
  const fields = sharedLookupSelectAllIntents.get(requestKey)
  fields?.delete(field.key)
  if (fields?.size === 0) {
    sharedLookupSelectAllIntents.delete(requestKey)
  }
}

function syncSharedLookupSelectAllValues(requestKey: string, levels: CascadingOptionLevel[]) {
  const fields = sharedLookupSelectAllIntents.get(requestKey)
  if (!fields?.size) {
    return
  }
  const ordered = levels.slice().sort((left, right) => left.level - right.level)
  const index = sharedLookupIndexFor(requestKey, ordered)
  const workingValues = { ...props.values }
  ordered.forEach((level) => {
    if (!fields.has(level.fieldKey)) {
      return
    }
    if (hasSelectAllValue(props.values[level.fieldKey])) {
      // The compact marker already covers later stream frames. Keep source and
      // selection separate, as with the virtual renderer, instead of cloning IDs.
      return
    }
    const available = cascadingOptionsForField(index, level.fieldKey, workingValues, ordered)
      .map((option) => option.value)
    const next = remoteCascadeReady.value[requestKey] === true
      ? available
      : mergeOptionValues(props.values[level.fieldKey], available)
    workingValues[level.fieldKey] = next
    if (optionValueSignature(props.values[level.fieldKey]) !== optionValueSignature(next)) {
      emit('set-filter', level.fieldKey, next)
    }
  })
}

function reconcileSharedLookupSelectAllIntents(requestKey: string, levels: CascadingOptionLevel[]) {
  const fields = sharedLookupSelectAllIntents.get(requestKey)
  if (!fields?.size) {
    return
  }
  const index = sharedLookupIndexFor(requestKey, levels)
  Array.from(fields).forEach((fieldKey) => {
    if (hasSelectAllValue(props.values[fieldKey]) && !hasExclusionValues(props.values[fieldKey])) {
      return
    }
    const available = cascadingOptionsForField(index, fieldKey, props.values, levels)
      .map((option) => String(option.value))
    const selected = new Set(selectedOptionValues(props.values[fieldKey]))
    if (!available.length || !available.every((value) => selected.has(value))) {
      fields.delete(fieldKey)
    }
  })
  if (fields.size === 0) {
    sharedLookupSelectAllIntents.delete(requestKey)
  }
}

function pruneLoadedSharedLookupValues(requestKey: string, levels: CascadingOptionLevel[]) {
  const ordered = levels.slice().sort((left, right) => left.level - right.level)
  const changed = ordered.find((level, index) => index < ordered.length - 1 && hasOptionValue(props.values[level.fieldKey]))
  if (!changed) {
    return
  }
  const index = sharedLookupIndexFor(requestKey, ordered)
  const updates = pruneInvalidCascadingValues(index, props.values, ordered, changed.fieldKey)
  Object.entries(updates).forEach(([fieldKey, value]) => emit('set-filter', fieldKey, value))
}

function optionPinningEnabled(field: FlowDeskFilter) {
  return field.optionPinning?.enabled !== false
}

function optionPinScope() {
  return props.optionPinScope || 'flowdesk-search'
}

function hasNestedOptionItems(options: FlowDeskOption[]) {
  const cached = nestedOptionItemsCache.get(options)
  if (cached !== undefined) {
    return cached
  }
  const hasNested = options.some((option) => Array.isArray(option.children) && option.children.length > 0)
  nestedOptionItemsCache.set(options, hasNested)
  return hasNested
}

function canPinOption(field: FlowDeskFilter, option: FlowDeskOption) {
  return optionPinningEnabled(field)
    && option.value !== FD_SELECT_ALL_VALUE

}

const optionPinMembership = new Map<string, { revision: number; values: Set<string> }>()
function isOptionPinned(field: FlowDeskFilter, option: FlowDeskOption) {
  const key = `${optionPinScope()}:${field.key}`
  let cached = optionPinMembership.get(key)
  if (!cached || cached.revision !== optionPinRevision.value) {
    cached = { revision: optionPinRevision.value, values: new Set(loadPinnedOptionValues(optionPinScope(), field.key).map(String)) }
    optionPinMembership.set(key, cached)
  }
  return cached.values.has(String(option.value))
}

function toggleOptionPin(field: FlowDeskFilter, option: FlowDeskOption) {
  togglePinnedOptionValue(optionPinScope(), field.key, option.value, {
    limit: field.optionPinning?.limit
  })
  optionPinRevision.value += 1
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
</script>

<style scoped src="./DeckCoreSearchForm.css"></style>
