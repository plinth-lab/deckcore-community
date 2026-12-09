<script setup lang="ts">
/** Structured row controls and host-action coordination, including validated bulk imports. */
import { ChevronDown, Plus } from '@lucide/vue'
import { FdButton, FdRadioGroup, FdVirtualSelect, FdVirtualTreeSelect } from '../../ui'
import { computed, shallowRef, type MaybeRef } from 'vue'
import { vOptionRow } from '../../directives/optionRow'
import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../../schema/types'
import type { RowRecord } from '../../services/structuredRows'
import DeckCoreStructuredRowsCardList, { type StructuredRowsCardListActions } from './DeckCoreStructuredRowsCardList.vue'
import DeckCoreStructuredRowsConfig, { type StructuredRowsConfigActions } from './DeckCoreStructuredRowsConfig.vue'
import DeckCoreStructuredRowsTextEditor from './DeckCoreStructuredRowsTextEditor.vue'
import DeckCoreJsonEditor from './DeckCoreJsonEditor.vue'
import DeckCoreVirtualTreeSelect from './DeckCoreVirtualTreeSelect.vue'
import ExcelGrid from '../excel/ExcelGrid.vue'
import DeckCoreSmartPasteModal from './DeckCoreSmartPasteModal.vue'
import { type StructuredRowsGridActions } from './StructuredRowsGrid.vue'

// vue-tsc 3.1 cannot retain destructured slot props for this cross-SFC grid
// boundary. The grid's own props/actions remain typed; only its template slot
// surface is relaxed at the consumption site.
const StructuredRowsGridTemplate = ExcelGrid as any

type TemplateSuggestion = { value: string; label: string }
type TemplateSuggestionCallback = (items: TemplateSuggestion[]) => void
type StructuredRowsPendingRows = { fieldKey: string; indices: number[]; mode: 'copy' | 'cut' }
type StructuredRowsContextMenu = { visible: boolean; fieldKey: string; rowIndex: number }
type StructuredRow = Record<string, unknown>

export interface StructuredRowsFieldActions {
  [key: string]: any
  structuredRowsConfigActions: StructuredRowsConfigActions
  structuredRowsCardListActions: StructuredRowsCardListActions
  structuredRowsGridActions: StructuredRowsGridActions
  structuredRowDrag: { fieldKey: string; rowIndex: number; overKey: string }
  structuredRowsPendingRows: MaybeRef<StructuredRowsPendingRows | null>
  structuredRowsPendingCells: MaybeRef<unknown>
  structuredRowsSelectedCells: unknown
  structuredRowsContextMenu: MaybeRef<StructuredRowsContextMenu>
  structuredRowsContextMenuStyle: MaybeRef<Record<string, string>>
  structuredRowsTreeProps: unknown
}

const props = defineProps<{
  field: FlowDeskField
  actions: StructuredRowsFieldActions
}>()

const {
  structuredRowsMode,
  setStructuredRowsMode,
  structuredRowsFixed,
  addStructuredRow,
  structuredRowsConfigActions,
  isStructuredRowsReady,
  structuredRowsRows,
  structuredRowDrag,
  structuredRowsCardListActions,
  structuredRowsTableFields,
  structuredRowsTableRows,
  structuredRowsPendingRows,
  structuredRowsPendingCells,
  structuredRowsSelectedCells,
  structuredRowsContextMenu,
  structuredRowsContextMenuStyle,
  structuredRowsGridActions,
  isStructuredRowFieldVisible,
  isStructuredRowCellEditing,
  structuredRowsCellPreview,
  structuredRowsCellValue,
  structuredRowUsesVirtualTreeSelect,
  structuredRowUsesVirtualSelect,
  structuredRowVirtualSelectKey,
  fieldOptionRowBindings,
  structuredRowsInputName,
  structuredRowSelectValue,
  structuredRowOptions,
  structuredRowFieldDisabled,
  virtualTreePopoverWidth,
  selectPlaceholder,
  treeDefaultExpandedKeys,
  treeDefaultExpandAll,
  handleStructuredRowTreeNodeClick,
  openOptionCopyMenu,
  structuredRowSelectDisplayItems,
  visibleStructuredRowSelectTags,
  removeStructuredRowSelectTag,
  hiddenStructuredRowSelectTagCount,
  structuredRowSelectedLabel,
  isStructuredRowTreeSelect,
  structuredRowVirtualSelectValue,
  virtualSelectOptions,
  virtualSelectFilterMethod,
  updateStructuredRowsVirtualSelectCell,
  structuredRowTreeOptions,
  updateStructuredRowsSelectCell,
  isStructuredRowSelect,
  updateStructuredRowsCell,
  structuredRowInputMultiline,
  templateFieldSuggestions,
  insertPendingStructuredRows,
  insertStructuredRow,
  copyStructuredRow,
  cutStructuredRow,
  removeStructuredRow,
  closeStructuredRowsContextMenu,
  structuredRowsText,
  fieldInputId,
  fieldInputName,
  updateStructuredRows,
  structuredRowsMeta,
  structuredRowsTreeProps: structuredRowTreeProps
} = props.actions

const field = props.field
const smartPasteVisible = shallowRef(false)
const smartPasteColumns = computed<FlowDeskStructuredRowField[]>(() => (
  field.structuredRows?.fields.filter(column => column.type !== 'hidden')
    ?? structuredRowsTableFields(field)
))

/** Keep imports on host mutation paths for row cleaning, option loading and undo history. */
function importStructuredRows(rows: RowRecord[], mode: 'append' | 'replace') {
  if (field.disabled || field.readonly || structuredRowsFixed(field) || !rows.length) return
  const columns = smartPasteColumns.value
  if (mode === 'replace') {
    for (let index = structuredRowsRows(field).length - 1; index >= 0; index -= 1) {
      removeStructuredRow(field, index)
    }
  }
  const ordered: FlowDeskStructuredRowField[] = []
  const visited = new Set<string>()
  function visit(column: FlowDeskStructuredRowField) {
    if (visited.has(column.key)) return
    visited.add(column.key)
    // Visibility is cleaned after each host update, so populate controlling cells first.
    const dependencies = [
      ...(column.dependsOn ?? []),
      ...(column.visibleWhen?.conditions.map(condition => condition.field) ?? [])
    ]
    for (const key of dependencies) {
      const dependency = columns.find(item => item.key === key)
      if (dependency) visit(dependency)
    }
    ordered.push(column)
  }
  columns.forEach(visit)
  for (const row of rows) {
    const index = structuredRowsRows(field).length
    addStructuredRow(field)
    for (const column of ordered) {
      if (Object.prototype.hasOwnProperty.call(row, column.key)) {
        updateStructuredRowsCell(field, index, column.key, row[column.key])
      }
    }
  }
}

// vue-tsc 3.1 does not expose aliases from the grid's v-slot destructuring
// in template scope. These declarations are shadowed by the runtime slot
// bindings and only keep the generated template type-checkable.
const currentRowIndex = 0
const currentRow = {} as StructuredRow
const currentRowField = {} as FlowDeskStructuredRowField
</script>

<template>
                <div
                  class="fd-structured-rows"
                  :data-fd-structured-key="field.key"
                >
                  <DeckCoreSmartPasteModal
                    v-model:visible="smartPasteVisible"
                    :columns="smartPasteColumns"
                    :existing-count="structuredRowsRows(field).length"
                    @import-rows="importStructuredRows"
                  />
                  <div class="fd-structured-rows__toolbar">
                    <div class="fd-structured-rows__toolbar-actions">
                      <FdRadioGroup
                        :model-value="structuredRowsMode(field) === 'csv' ? 'json' : structuredRowsMode(field)"
                        variant="button"
                        size="sm"
                        :disabled="field.disabled || field.readonly"
                        :options="structuredRowsFixed(field)
                          ? [{ label: '表格模式', value: 'table' }]
                          : [{ label: '表格模式', value: 'table' }, { label: 'JSON', value: 'json' }]"
                        @update:model-value="setStructuredRowsMode(field, $event)"
                      />
                      <FdButton
                        v-if="!structuredRowsFixed(field) && structuredRowsMode(field) === 'table'"
                        size="sm"
                        :disabled="field.disabled || field.readonly"
                        @click="addStructuredRow(field)"
                      >
                        <Plus :size="13" aria-hidden="true" />
                        <span>添加行</span>
                      </FdButton>
                      <FdButton
                        v-if="!structuredRowsFixed(field) && structuredRowsMode(field) === 'table'"
                        size="sm"
                        :disabled="field.disabled || field.readonly"
                        @click="smartPasteVisible = true"
                      >
                        Excel 批量导入
                      </FdButton>
                    </div>
                  </div>
                  <div v-if="structuredRowsMode(field) === 'table'" class="fd-structured-rows__grid-hint">
                    单击选择 · 双击编辑 · Shift 连选 · ⌘/Ctrl+A 全选 · 支持 Excel 粘贴
                  </div>
                  <DeckCoreStructuredRowsConfig :field="field" :actions="structuredRowsConfigActions" />

                  <div v-if="!isStructuredRowsReady(field)" class="fd-structured-rows__loading">
                    正在加载 {{ structuredRowsRows(field).length }} 行配置...
                  </div>

                  <DeckCoreStructuredRowsCardList
                    v-else-if="structuredRowsMode(field) === 'card'"
                    :field="field"
                    :rows="structuredRowsRows(field)"
                    :drag="structuredRowDrag"
                    :actions="structuredRowsCardListActions"
                  >
                    <template v-slot:field="{ field: rowOwner, row: currentRow, rowIndex: currentRowIndex, rowField: currentRowField }">
                          <DeckCoreVirtualTreeSelect
                            v-if="structuredRowUsesVirtualTreeSelect(currentRowField, currentRow)"
                            :control-key="structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField)"
                            :option-row-binding="(option: FlowDeskOption) => fieldOptionRowBindings(currentRowField, option)"
                            :input-name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                            :options="structuredRowOptions(currentRowField, currentRow)"
                            :multiple="currentRowField.multiple === true"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            :popover-width="virtualTreePopoverWidth(currentRowField)"
                            :placeholder="selectPlaceholder(currentRowField)"
                            :default-expanded-keys="treeDefaultExpandedKeys(currentRowField)"
                            :default-expand-all="treeDefaultExpandAll(currentRowField)"
                            @node-click="handleStructuredRowTreeNodeClick(field, currentRowIndex, currentRowField, currentRow, $event)"
                            @node-contextmenu="(event: MouseEvent, option: FlowDeskOption) => openOptionCopyMenu(event, option, currentRowField)"
                          >
                            <template #reference>
                              <span
                                v-if="currentRowField.multiple === true && !structuredRowSelectDisplayItems(currentRowField, currentRow).length"
                                class="fd-form-virtual-tree-select__placeholder"
                              >请选择</span>
                              <span
                                v-else-if="currentRowField.multiple === true"
                                class="fd-select-display"
                                :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`"
                              >
                                <span
                                  v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                  :key="tag.label"
                                  class="fd-select-display__tag"
                                >
                                  <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                  <button
                                    class="fd-select-display__tag-remove"
                                    type="button"
                                    :aria-label="`删除${tag.label}`"
                                    @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                  >×</button>
                                </span>
                                <span
                                  v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                  class="fd-select-display__tag fd-select-display__tag--more"
                                >+{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}</span>
                              </span>
                              <span v-else class="fd-form-virtual-tree-select__value">
                                {{ structuredRowSelectedLabel(currentRowField, currentRow) }}
                              </span>
                            </template>
                          </DeckCoreVirtualTreeSelect>
                          <FdVirtualSelect
                            v-else-if="isStructuredRowTreeSelect(currentRowField, currentRow) && structuredRowUsesVirtualSelect(currentRowField, currentRow)"
                            class="fd-form-select fd-form-select--virtual"
                            :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :model-value="structuredRowVirtualSelectValue(currentRowField, currentRow)"
                            :options="virtualSelectOptions(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField), structuredRowOptions(currentRowField, currentRow), currentRowField.multiple === true)"
                            :filter-method="virtualSelectFilterMethod(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField))"
                            :placeholder="selectPlaceholder(currentRowField)"
                            :multiple="currentRowField.multiple === true"
                            clearable
                            filterable
                            collapse-tags
                            :max-collapse-tags="1"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            style="width: 100%"
                            @update:model-value="updateStructuredRowsVirtualSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                          >
                            <template v-if="currentRowField.multiple === true && structuredRowSelectDisplayItems(currentRowField, currentRow).length" #tag>
                              <span class="fd-select-display" :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`">
                                <span
                                  v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                  :key="tag.label"
                                  class="fd-select-display__tag"
                                >
                                  <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                  <button
                                    class="fd-select-display__tag-remove"
                                    type="button"
                                    :aria-label="`删除${tag.label}`"
                                    @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                  >
                                    ×
                                  </button>
                                </span>
                                <span
                                  v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                  class="fd-select-display__tag fd-select-display__tag--more"
                                >
                                  +{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}
                                </span>
                              </span>
                            </template>
                          </FdVirtualSelect>
                          <FdVirtualTreeSelect
                            v-else-if="isStructuredRowTreeSelect(currentRowField, currentRow)"
                            class="fd-form-select fd-form-select--tree"
                            :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                            :data="structuredRowTreeOptions(currentRowField, currentRow)"
                            :props="structuredRowTreeProps"
                            :placeholder="selectPlaceholder(currentRowField)"
                            node-key="value"
                            :multiple="currentRowField.multiple === true"
                            show-checkbox
                            clearable
                            filterable
                            collapse-tags
                            :max-collapse-tags="1"
                            :default-expand-all="treeDefaultExpandAll(currentRowField)"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            @update:model-value="updateStructuredRowsSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                          >
                            <template #default="{ data }">
                              <span
                                class="fd-form-tree-select__node"
                                @click.stop.prevent="handleStructuredRowTreeNodeClick(field, currentRowIndex, currentRowField, currentRow, data as FlowDeskOption)"
                                @contextmenu.prevent.stop="openOptionCopyMenu($event, data as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, data as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(data.value) ? '' : data.value))"
                              >
                                {{ data.label }}
                              </span>
                            </template>
                            <template v-if="currentRowField.multiple === true && structuredRowSelectDisplayItems(currentRowField, currentRow).length" #tag>
                              <span class="fd-select-display" :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`">
                                <span
                                  v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                  :key="tag.label"
                                  class="fd-select-display__tag"
                                >
                                  <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                  <button
                                    class="fd-select-display__tag-remove"
                                    type="button"
                                    :aria-label="`删除${tag.label}`"
                                    @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                  >
                                    ×
                                  </button>
                                </span>
                                <span
                                  v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                  class="fd-select-display__tag fd-select-display__tag--more"
                                >
                                  +{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}
                                </span>
                              </span>
                            </template>
                          </FdVirtualTreeSelect>
                          <FdVirtualSelect
                            v-else-if="isStructuredRowSelect(currentRowField, currentRow) && structuredRowUsesVirtualSelect(currentRowField, currentRow)"
                            class="fd-form-select fd-form-select--virtual"
                            :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :model-value="structuredRowVirtualSelectValue(currentRowField, currentRow)"
                            :options="virtualSelectOptions(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField), structuredRowOptions(currentRowField, currentRow), currentRowField.multiple === true)"
                            :filter-method="virtualSelectFilterMethod(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField))"
                            :placeholder="selectPlaceholder(currentRowField)"
                            :multiple="currentRowField.multiple === true"
                            clearable
                            filterable
                            :allow-create="currentRowField.freeInput === true"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            style="width: 100%"
                            @update:model-value="updateStructuredRowsVirtualSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                          >
                            <template #default="{ item: option }">
                              <span class="fd-option-row__label" @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, option as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(option.value) ? '' : option.value))">{{ option.label }}</span>
                            </template>
                          </FdVirtualSelect>
                          <FdVirtualSelect
                            v-else-if="isStructuredRowSelect(currentRowField, currentRow)"
                            class="fd-form-select"
                            :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                            :options="structuredRowOptions(currentRowField, currentRow)"
                            :placeholder="selectPlaceholder(currentRowField)"
                            :multiple="currentRowField.multiple === true"
                            clearable
                            filterable
                            :allow-create="currentRowField.freeInput === true"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            style="width: 100%"
                            @update:model-value="updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, $event)"
                          >
                            <template #default="{ item: option }">
                              <span class="fd-option-row__label" @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, option as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(option.value) ? '' : option.value))">{{ option.label }}</span>
                            </template>
                          </FdVirtualSelect>
                          <DeckCoreStructuredRowsTextEditor v-else
                            :row-field="currentRowField"
                            :input-name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                            :value="structuredRowsCellValue(currentRow[currentRowField.key], currentRowField)"
                            :multiline="structuredRowInputMultiline(currentRowField) === true"
                            :disabled="structuredRowFieldDisabled(field, currentRowField)"
                            :fetch-suggestions="(query: string, cb: TemplateSuggestionCallback) => templateFieldSuggestions(currentRowField, currentRow, query, cb)"
                            @update:value="updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, $event)"
                            @select="(item: TemplateSuggestion) => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, item.value)"
                          />
                    </template>
                  </DeckCoreStructuredRowsCardList>

                  <StructuredRowsGridTemplate
                    v-if="isStructuredRowsReady(field) && structuredRowsMode(field) === 'table'"
                    :visible="true"
                    :field="field"
                    :table-fields="structuredRowsTableFields(field)"
                    :table-rows="structuredRowsTableRows(field)"
                    :pending-rows="structuredRowsPendingRows"
                    :pending-cells="structuredRowsPendingCells"
                    :selected-cells="structuredRowsSelectedCells"
                    :context-menu="structuredRowsContextMenu"
                    :context-menu-style="structuredRowsContextMenuStyle"
                    :actions="structuredRowsGridActions"
                  >
                    <!-- @vue-ignore: vue-tsc loses the slot payload across this SFC boundary. -->
                    <template v-slot:cell="{ field: rowOwner, row: currentRow, rowIndex: currentRowIndex, rowField: currentRowField }">
                      <template v-if="isStructuredRowFieldVisible(field, currentRowField, currentRow) && !isStructuredRowCellEditing(field, currentRowIndex, currentRowField.key)">
                        <div
                          class="fd-structured-rows__cell-preview"
                          :class="{
                            'fd-structured-rows__cell-preview--select': isStructuredRowSelect(currentRowField, currentRow) || isStructuredRowTreeSelect(currentRowField, currentRow),
                            'is-disabled': structuredRowFieldDisabled(field, currentRowField)
                          }"
                          :title="structuredRowsCellPreview(currentRow[currentRowField.key], currentRowField, currentRow)"
                        >
                          <span class="fd-structured-rows__cell-preview-text">
                            {{ structuredRowsCellPreview(currentRow[currentRowField.key], currentRowField, currentRow) || ' ' }}
                          </span>
                          <button
                            v-if="(isStructuredRowSelect(currentRowField, currentRow) || isStructuredRowTreeSelect(currentRowField, currentRow)) && !structuredRowFieldDisabled(field, currentRowField)"
                            type="button"
                            class="fd-structured-rows__cell-trigger"
                            tabindex="-1"
                            :aria-label="`展开${currentRowField.label || currentRowField.key}选项`"
                            @pointerdown.stop
                            @click.stop.prevent="structuredRowsGridActions.startCellEdit(field, currentRowIndex, currentRowField.key)"
                          >
                            <ChevronDown :size="13" aria-hidden="true" />
                          </button>
                        </div>
                      </template>
                    </template>
                    <!-- @vue-ignore: vue-tsc loses the slot payload across this SFC boundary. -->
                    <template v-slot:editing-cell="{ field: rowOwner, row: currentRow, rowIndex: currentRowIndex, rowField: currentRowField }">
                      <template v-if="isStructuredRowFieldVisible(field, currentRowField, currentRow)">
                              <DeckCoreVirtualTreeSelect
                                v-if="structuredRowUsesVirtualTreeSelect(currentRowField, currentRow)"
                                :control-key="structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField)"
                            :option-row-binding="(option: FlowDeskOption) => fieldOptionRowBindings(currentRowField, option)"
                                :input-name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                                :options="structuredRowOptions(currentRowField, currentRow)"
                                :multiple="currentRowField.multiple === true"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                :popover-width="virtualTreePopoverWidth(currentRowField)"
                                :placeholder="selectPlaceholder(currentRowField)"
                                :default-expanded-keys="treeDefaultExpandedKeys(currentRowField)"
                                :default-expand-all="treeDefaultExpandAll(currentRowField)"
                                @node-click="handleStructuredRowTreeNodeClick(field, currentRowIndex, currentRowField, currentRow, $event)"
                                @node-contextmenu="(event: MouseEvent, option: FlowDeskOption) => openOptionCopyMenu(event, option, currentRowField)"
                              >
                                <template #reference>
                                  <span
                                    v-if="currentRowField.multiple === true && !structuredRowSelectDisplayItems(currentRowField, currentRow).length"
                                    class="fd-form-virtual-tree-select__placeholder"
                                  >请选择</span>
                                  <span
                                    v-else-if="currentRowField.multiple === true"
                                    class="fd-select-display"
                                    :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`"
                                  >
                                    <span
                                      v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                      :key="tag.label"
                                      class="fd-select-display__tag"
                                    >
                                      <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                      <button
                                        class="fd-select-display__tag-remove"
                                        type="button"
                                        :aria-label="`删除${tag.label}`"
                                        @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                      >×</button>
                                    </span>
                                    <span
                                      v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                      class="fd-select-display__tag fd-select-display__tag--more"
                                    >+{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}</span>
                                  </span>
                                  <span v-else class="fd-form-virtual-tree-select__value">
                                    {{ structuredRowSelectedLabel(currentRowField, currentRow) }}
                                  </span>
                                </template>
                              </DeckCoreVirtualTreeSelect>
                              <FdVirtualSelect
                                v-else-if="isStructuredRowTreeSelect(currentRowField, currentRow) && structuredRowUsesVirtualSelect(currentRowField, currentRow)"
                                class="fd-form-select fd-form-select--virtual"
                                :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :model-value="structuredRowVirtualSelectValue(currentRowField, currentRow)"
                                :options="virtualSelectOptions(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField), structuredRowOptions(currentRowField, currentRow), currentRowField.multiple === true)"
                                :filter-method="virtualSelectFilterMethod(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField))"
                                :placeholder="selectPlaceholder(currentRowField)"
                                :multiple="currentRowField.multiple === true"
                                clearable
                                filterable
                                collapse-tags
                                :max-collapse-tags="1"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                style="width: 100%"
                                @update:model-value="updateStructuredRowsVirtualSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                              >
                                <template v-if="currentRowField.multiple === true && structuredRowSelectDisplayItems(currentRowField, currentRow).length" #tag>
                                  <span class="fd-select-display" :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`">
                                    <span
                                      v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                      :key="tag.label"
                                      class="fd-select-display__tag"
                                    >
                                      <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                      <button
                                        class="fd-select-display__tag-remove"
                                        type="button"
                                        :aria-label="`删除${tag.label}`"
                                        @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                      >
                                        ×
                                      </button>
                                    </span>
                                    <span
                                      v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                      class="fd-select-display__tag fd-select-display__tag--more"
                                    >
                                      +{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}
                                    </span>
                                  </span>
                                </template>
                              </FdVirtualSelect>
                              <FdVirtualTreeSelect
                                v-else-if="isStructuredRowTreeSelect(currentRowField, currentRow)"
                                class="fd-form-select fd-form-select--tree"
                                :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                                :data="structuredRowTreeOptions(currentRowField, currentRow)"
                                :props="structuredRowTreeProps"
                                :placeholder="selectPlaceholder(currentRowField)"
                                node-key="value"
                                :multiple="currentRowField.multiple === true"
                                show-checkbox
                                clearable
                                filterable
                                collapse-tags
                                :max-collapse-tags="1"
                                :default-expand-all="treeDefaultExpandAll(currentRowField)"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                @update:model-value="updateStructuredRowsSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                              >
                                <template #default="{ data }">
                                  <span
                                    class="fd-form-tree-select__node"
                                    @click.stop.prevent="handleStructuredRowTreeNodeClick(field, currentRowIndex, currentRowField, currentRow, data as FlowDeskOption)"
                                    @contextmenu.prevent.stop="openOptionCopyMenu($event, data as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, data as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(data.value) ? '' : data.value))"
                                  >
                                    {{ data.label }}
                                  </span>
                                </template>
                                <template v-if="currentRowField.multiple === true && structuredRowSelectDisplayItems(currentRowField, currentRow).length" #tag>
                                  <span class="fd-select-display" :data-fd-select-key="`${field.key}.${currentRowIndex}.${currentRowField.key}`">
                                    <span
                                      v-for="tag in visibleStructuredRowSelectTags(currentRowField, currentRow)"
                                      :key="tag.label"
                                      class="fd-select-display__tag"
                                    >
                                      <span class="fd-select-display__tag-label">{{ tag.label }}</span>
                                      <button
                                        class="fd-select-display__tag-remove"
                                        type="button"
                                        :aria-label="`删除${tag.label}`"
                                        @click.stop.prevent="removeStructuredRowSelectTag(field, currentRowIndex, currentRowField, currentRow, tag.values)"
                                      >
                                        ×
                                      </button>
                                    </span>
                                    <span
                                      v-if="hiddenStructuredRowSelectTagCount(currentRowField, currentRow) > 0"
                                      class="fd-select-display__tag fd-select-display__tag--more"
                                    >
                                      +{{ hiddenStructuredRowSelectTagCount(currentRowField, currentRow) }}
                                    </span>
                                  </span>
                                </template>
                              </FdVirtualTreeSelect>
                              <FdVirtualSelect
                                v-else-if="isStructuredRowSelect(currentRowField, currentRow) && structuredRowUsesVirtualSelect(currentRowField, currentRow)"
                                class="fd-form-select fd-form-select--virtual"
                                :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :model-value="structuredRowVirtualSelectValue(currentRowField, currentRow)"
                                :options="virtualSelectOptions(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField), structuredRowOptions(currentRowField, currentRow), currentRowField.multiple === true)"
                                :filter-method="virtualSelectFilterMethod(structuredRowVirtualSelectKey(field, currentRowIndex, currentRowField))"
                                :placeholder="selectPlaceholder(currentRowField)"
                                :multiple="currentRowField.multiple === true"
                                clearable
                                filterable
                                :allow-create="currentRowField.freeInput === true"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                style="width: 100%"
                                @update:model-value="updateStructuredRowsVirtualSelectCell(field, currentRowIndex, currentRowField, currentRow, $event)"
                              >
                                <template #default="{ item: option }">
                                  <span class="fd-option-row__label" @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, option as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(option.value) ? '' : option.value))">{{ option.label }}</span>
                                </template>
                              </FdVirtualSelect>
                              <FdVirtualSelect
                                v-else-if="isStructuredRowSelect(currentRowField, currentRow)"
                                class="fd-form-select"
                                :name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :model-value="structuredRowSelectValue(currentRow[currentRowField.key], currentRowField, structuredRowOptions(currentRowField, currentRow))"
                                :options="structuredRowOptions(currentRowField, currentRow)"
                                :placeholder="selectPlaceholder(currentRowField)"
                                :multiple="currentRowField.multiple === true"
                                clearable
                                filterable
                                :allow-create="currentRowField.freeInput === true"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                style="width: 100%"
                                @update:model-value="updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, $event)"
                              >
                                <template #default="{ item: option }">
                                  <span class="fd-option-row__label" @contextmenu.prevent.stop="openOptionCopyMenu($event, option as FlowDeskOption, currentRowField)" v-option-row="fieldOptionRowBindings(currentRowField, option as FlowDeskOption, currentRowField.multiple ? undefined : () => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, String(currentRow[currentRowField.key]) === String(option.value) ? '' : option.value))">{{ option.label }}</span>
                                </template>
                              </FdVirtualSelect>
                              <DeckCoreStructuredRowsTextEditor v-else
                                :row-field="currentRowField"
                                :input-name="structuredRowsInputName(field.key, currentRowIndex, currentRowField.key)"
                                :value="structuredRowsCellValue(currentRow[currentRowField.key], currentRowField)"
                                :multiline="structuredRowInputMultiline(currentRowField) === true"
                                :disabled="structuredRowFieldDisabled(field, currentRowField)"
                                :fetch-suggestions="(query: string, cb: TemplateSuggestionCallback) => templateFieldSuggestions(currentRowField, currentRow, query, cb)"
                                @update:value="updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, $event)"
                                @select="(item: TemplateSuggestion) => updateStructuredRowsCell(field, currentRowIndex, currentRowField.key, item.value)"
                              />
                            </template>
                    </template>
                    <!-- @vue-ignore: vue-tsc loses the slot payload across this SFC boundary. -->
                    <template v-slot:context-menu="{ field: rowOwner, rowIndex: currentRowIndex }">
                      <button v-if="structuredRowsPendingRows?.fieldKey === field.key" type="button"
                        @click="insertPendingStructuredRows(field, currentRowIndex)">
                        {{ structuredRowsPendingRows?.mode === 'cut' ? '插入已剪切的单元格' : '插入已复制的单元格' }}
                      </button>
                      <button type="button" @click="insertStructuredRow(field, currentRowIndex)">上方插入行</button>
                      <button type="button" @click="insertStructuredRow(field, currentRowIndex + 1)">下方插入行</button>
                      <button type="button" @click="copyStructuredRow(field, currentRowIndex)">复制整行</button>
                      <button type="button" @click="cutStructuredRow(field, currentRowIndex)">剪切整行</button>
                      <button type="button" @click="removeStructuredRow(field, currentRowIndex); closeStructuredRowsContextMenu()">删除行</button>
                    </template>
                  </StructuredRowsGridTemplate>

                  <DeckCoreJsonEditor
                    v-if="isStructuredRowsReady(field) && (structuredRowsMode(field) === 'json' || structuredRowsMode(field) === 'csv')"
                    :input-id="fieldInputId(field.key)"
                    :input-name="fieldInputName(field.key)"
                    :model-value="structuredRowsText(field)"
                    expect="rowArray"
                    :rows="8"
                    :disabled="field.disabled || field.readonly"
                    placeholder='[\n  {\n    "key": "value"\n  }\n]'
                    hint="标准 JSON 对象数组编辑器：支持一键格式化与实时语法校验，校验通过后自动与「表格模式」双向同步；复杂嵌套配置建议独立拆分。"
                    @update:model-value="updateStructuredRows(field, $event)"
                  />
                  <div v-if="isStructuredRowsReady(field)" class="fd-structured-rows__meta">
                    {{ structuredRowsMeta(field) }}
                  </div>
                </div>
</template>
