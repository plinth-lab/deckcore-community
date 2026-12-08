<template>
  <div class="fd-selection-table" :data-fd-selection-table="props.field.key">
    <div class="fd-selection-table__meta">
      <span>{{ props.rows.length }} 笔订单</span>
      <strong>已选 {{ props.selectedValues.length }} 笔</strong>
    </div>
    <div class="fd-selection-table__scroll" :style="scrollStyle()">
      <table class="fd-selection-table__table" :style="tableStyle()">
        <thead>
          <tr>
            <th class="fd-selection-table__check">
              <FdCheckbox
                :model-value="partiallySelected ? 'indeterminate' : allSelected"
                :disabled="props.disabled || selectableRows.length === 0"
                aria-label="全选订单"
                @update:model-value="toggleAll($event === true)"
              />
            </th>
            <th
              v-for="column in props.columns"
              :key="column.key"
              :style="columnStyle(column)"
            >{{ column.title }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="option in props.rows"
            :key="rowIdentity(option)"
            :data-fd-selection-row="rowIdentity(option)"
            :class="{ 'fd-selection-table__row--disabled': option.disabled }"
          >
            <td class="fd-selection-table__check">
              <FdCheckbox
                :model-value="rowSelected(option)"
                :disabled="props.disabled || option.disabled === true"
                :aria-label="`选择订单 ${optionValue(option)}`"
                @update:model-value="toggleRow(option, $event === true)"
              />
            </td>
            <td
              v-for="column in props.columns"
              :key="column.key"
              :style="columnStyle(column)"
            >
              <FdTag
                v-if="column.type === 'tag'"
                size="sm"
                :variant="tagType(cellText(option, column))"
              >{{ cellText(option, column) }}</FdTag>
              <span v-else :class="{ 'fd-selection-table__money': column.type === 'money' }">
                {{ cellText(option, column) }}
              </span>
            </td>
          </tr>
          <tr v-if="props.rows.length === 0">
            <td class="fd-selection-table__empty" :colspan="props.columns.length + 1">暂无订单</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, type CSSProperties } from 'vue'
import { FdCheckbox, FdTag } from '../../ui'
import type {
  FlowDeskField,
  FlowDeskOption,
  DeckCoreSelectionTableColumn
} from '../../schema/types'

const props = defineProps<{
  field: FlowDeskField
  rows: FlowDeskOption[]
  columns: DeckCoreSelectionTableColumn[]
  selectedValues: unknown[]
  disabled: boolean
}>()

const emit = defineEmits<{
  'update:selectedValues': [value: unknown[]]
}>()

const selectableRows = computed(() => props.rows.filter(option => option.disabled !== true))
const allSelected = computed(() => selectableRows.value.length > 0 && selectableRows.value.every(rowSelected))
const partiallySelected = computed(() => {
  const count = selectableRows.value.filter(rowSelected).length
  return count > 0 && count < selectableRows.value.length
})

function configuredValue(option: FlowDeskOption, key: string) {
  const direct = option as unknown as Record<string, unknown>
  if (Object.prototype.hasOwnProperty.call(direct, key)) return direct[key]
  const additional = option.additional_values || option.additionalValues || {}
  return Object.prototype.hasOwnProperty.call(additional, key) ? additional[key] : option.value
}

function optionValue(option: FlowDeskOption) {
  return configuredValue(option, props.field.selectionTable?.valueField || 'value')
}

function rowIdentity(option: FlowDeskOption) {
  return String(configuredValue(option, props.field.selectionTable?.rowKey || 'value'))
}

function rowSelected(option: FlowDeskOption) {
  return props.selectedValues.some(value => String(value) === String(optionValue(option)))
}

function toggleRow(option: FlowDeskOption, selected: unknown) {
  if (props.disabled || option.disabled === true) return
  const value = optionValue(option)
  const retained = props.selectedValues.filter(item => String(item) !== String(value))
  emit('update:selectedValues', selected === true ? [...retained, value] : retained)
}

function toggleAll(selected: unknown) {
  if (props.disabled) return
  const values = selectableRows.value.map(optionValue)
  const keys = new Set(values.map(String))
  const retained = props.selectedValues.filter(value => !keys.has(String(value)))
  emit('update:selectedValues', selected === true ? [...retained, ...values] : retained)
}

function cellText(option: FlowDeskOption, column: DeckCoreSelectionTableColumn) {
  const value = configuredValue(option, column.key)
  if (value === undefined || value === null || value === '') return '-'
  if (column.type === 'money' && Number.isFinite(Number(value))) {
    return Number(value).toLocaleString('en-US', { minimumFractionDigits: 4, maximumFractionDigits: 4 })
  }
  return String(value)
}

function tagType(value: string) {
  if (value === '已退款') return 'warning'
  if (value === '已占用') return 'info'
  if (value === '正常' || value === '可选') return 'success'
  return 'info'
}

function columnStyle(column: DeckCoreSelectionTableColumn): CSSProperties {
  const width = Math.max(70, Number(column.width || 120))
  return { width: `${width}px`, minWidth: `${width}px`, textAlign: column.align || (column.type === 'money' ? 'right' : 'left') }
}

function scrollStyle(): CSSProperties {
  return { maxHeight: `${Math.max(160, Number(props.field.selectionTable?.maxHeight || 320))}px` }
}

function tableStyle(): CSSProperties {
  const width = props.columns.reduce((total, column) => total + Math.max(70, Number(column.width || 120)), 44)
  return { minWidth: `${width}px` }
}
</script>

<style scoped>
.fd-selection-table {
  display: grid;
  gap: 6px;
  width: 100%;
  min-width: 0;
}

.fd-selection-table__meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 24px;
  color: #667085;
  font-size: 12px;
}

.fd-selection-table__meta strong {
  color: #344054;
  font-weight: 600;
}

.fd-selection-table__scroll {
  width: 100%;
  min-width: 0;
  overflow: auto;
  border: 1px solid #d9dee8;
  border-radius: 6px;
  background: #fff;
}

.fd-selection-table__table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  table-layout: fixed;
  color: #344054;
  font-size: 12px;
}

.fd-selection-table__table th,
.fd-selection-table__table td {
  height: 38px;
  padding: 6px 9px;
  border-right: 1px solid #edf0f5;
  border-bottom: 1px solid #edf0f5;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-selection-table__table th {
  position: sticky;
  top: 0;
  z-index: 1;
  color: #475467;
  background: #f7f8fa;
  font-weight: 600;
}

.fd-selection-table__table th:last-child,
.fd-selection-table__table td:last-child { border-right: 0; }
.fd-selection-table__table tr:last-child td { border-bottom: 0; }
.fd-selection-table__table tbody tr:hover td { background: #f8fbff; }
.fd-selection-table__row--disabled td { color: #98a2b3; background: #fafafa; }

.fd-selection-table__check {
  width: 44px;
  min-width: 44px;
  text-align: center;
}

.fd-selection-table__money { font-variant-numeric: tabular-nums; }

.fd-selection-table__empty {
  height: 72px !important;
  color: #98a2b3;
  text-align: center !important;
}
</style>
