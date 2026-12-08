<template>
  <section class="fd-page">
    <header class="fd-page__header">
      <div>
        <p class="fd-page__eyebrow">磐台 DeckCore</p>
        <h1>{{ schema.page.title }}</h1>
      </div>
      <div class="fd-page__meta">{{ schema.schemaVersion }} · {{ tableKindLabel }}</div>
    </header>

    <section class="fd-filter">
      <label
        v-for="filter in schema.filters"
        :key="filter.key"
        class="fd-field"
        :data-fd-filter="filter.key"
      >
        <span>{{ filter.label }}</span>
        <select
          v-if="filterOptions(filter).length"
          :style="{ width: fieldWidth(filter.width) }"
          :value="filterValue(filter.key)"
          @change="setFilterValue(filter.key, ($event.target as HTMLSelectElement).value)"
        >
          <option value="">全部</option>
          <option v-for="option in filterOptions(filter)" :key="option.value" :value="option.value">
            {{ option.label }}
          </option>
        </select>
        <input
          v-else
          :placeholder="filterPlaceholder(filter.placeholder)"
          :style="{ width: fieldWidth(filter.width) }"
          :value="filterValue(filter.key)"
          @input="setFilterValue(filter.key, ($event.target as HTMLInputElement).value)"
        />
      </label>
      <button
        class="fd-button fd-button--primary"
        type="button"
        data-fd-command="search"
        :disabled="loading"
        @click="emit('search')"
      >
        查询
      </button>
      <button
        class="fd-button"
        type="button"
        data-fd-command="reset"
        :disabled="loading"
        @click="emit('reset')"
      >
        重置
      </button>
    </section>

    <section class="fd-toolbar">
      <button
        v-for="action in toolbarActions"
        :key="action.key"
        class="fd-button"
        :class="{ 'fd-button--primary': action.style === 'primary' }"
        type="button"
        :data-fd-action="action.key"
        :disabled="isActionDisabled(action.key)"
        :title="action.disabledReason || action.audit?.operation || ''"
      >
        {{ action.label }}
      </button>
    </section>

    <section v-if="schema.dataScope?.summary.length" class="fd-scope">
      <span class="fd-scope__label">数据范围</span>
      <span v-for="item in schema.dataScope.summary" :key="item.dimension" class="fd-chip">
        {{ item.label }}: {{ scopeValues(item.values) }}
      </span>
    </section>

    <section
      class="fd-table-wrap"
      :class="{ 'fd-table-wrap--multiline': multilineEnabled }"
      :style="tableWrapStyle"
      data-fd-table-wrap
    >
      <div v-if="error" class="fd-state fd-state--error">{{ error }}</div>
      <div v-else-if="loading" class="fd-state">加载中...</div>
      <table
        class="fd-table"
        :class="{ 'fd-table--multiline': multilineEnabled }"
        :style="tableStyle"
      >
        <thead>
          <tr>
            <th
              v-if="hasMultipleSelection"
              class="fd-table__selection"
              :class="selectionCellClass()"
              :style="selectionCellStyle()"
              data-fd-selection
            >
              <input type="checkbox" aria-label="全选" />
            </th>
            <th
              v-for="(column, columnIndex) in visibleColumns"
              :key="column.key"
              :class="headerCellClass(columnIndex)"
              :style="headerCellStyle(column, columnIndex)"
              :data-fd-column="column.key"
            >
              {{ column.title }}
              <span v-if="column.help" class="fd-help" :title="column.help">?</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!loading && rows.length === 0">
            <td class="fd-empty" :colspan="visibleColumns.length + (hasMultipleSelection ? 1 : 0)">暂无数据</td>
          </tr>
          <tr
            v-for="(row, rowIndex) in rows"
            :key="rowKey(row, rowIndex)"
            :data-fd-row-index="rowIndex"
          >
            <td
              v-if="hasMultipleSelection"
              class="fd-table__selection"
              :class="selectionCellClass(rowIndex)"
              :style="selectionCellStyle(rowIndex)"
              data-fd-selection
            >
              <input type="checkbox" :aria-label="`选择 ${rowLabel(row, rowIndex)}`" />
            </td>
            <td
              v-for="(column, columnIndex) in visibleColumns"
              :key="column.key"
              :class="bodyCellClass(columnIndex, rowIndex)"
              :style="bodyCellStyle(column, columnIndex, rowIndex)"
              :data-fd-column="column.key"
            >
              <template v-if="column.type === 'tag'">
                <span class="fd-tag">{{ rowValue(row, column.key) }}</span>
              </template>
              <template v-else-if="column.type === 'money'">
                {{ money(rowValue(row, column.key)) }}
              </template>
              <template v-else-if="column.type === 'actions'">
                <button
                  v-for="actionKey in column.actions || []"
                  :key="actionKey"
                  class="fd-link-button"
                  type="button"
                  :data-fd-action="actionKey"
                  :disabled="isActionDisabled(actionKey)"
                >
                  {{ actionLabel(actionKey) }}
                </button>
              </template>
              <template v-else-if="canRenderHtml(column)">
                <span class="fd-html-cell" v-html="htmlValue(row, column.key)"></span>
              </template>
              <template v-else>
                <span class="fd-cell-text">{{ rowValue(row, column.key) }}</span>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section class="fd-pagination">
      <span>共 {{ pagination.total }} 条</span>
      <button
        class="fd-button"
        type="button"
        data-fd-command="prev-page"
        :disabled="loading || pagination.page <= 1"
        @click="emit('page', pagination.page - 1)"
      >
        上一页
      </button>
      <span>{{ pagination.page }} / {{ totalPages }}</span>
      <button
        class="fd-button"
        type="button"
        data-fd-command="next-page"
        :disabled="loading || pagination.page >= totalPages"
        @click="emit('page', pagination.page + 1)"
      >
        下一页
      </button>
    </section>

    <div v-if="schema.watermark?.enabled" class="fd-watermark">{{ schema.watermark.text }}</div>
  </section>
</template>

<script setup lang="ts">
/* Root runtime selects the authenticated admin shell or standalone page without owning business data fetching. */
import { computed } from 'vue'
import type { FlowDeskAction, FlowDeskColumn, FlowDeskFilter, FlowDeskOption, FlowDeskPageSchema } from '../schema/types'
import { sanitizeHtml } from '../services/htmlSanitizer'

const props = defineProps<{
  schema: FlowDeskPageSchema
  rows: Array<Record<string, unknown>>
  filters: Record<string, unknown>
  pagination: {
    page: number
    pageSize: number
    total: number
  }
  loading?: boolean
  error?: string
}>()

const emit = defineEmits<{
  (event: 'update:filter', key: string, value: unknown): void
  (event: 'search'): void
  (event: 'reset'): void
  (event: 'page', page: number): void
}>()

const visibleColumns = computed(() => props.schema.table.columns as FlowDeskColumn[])
const toolbarActions = computed(() => props.schema.actions.filter((action) => action.scope === 'toolbar' || action.scope === 'batch'))
const tableKindLabel = computed(() => props.schema.table.kind === 'functional' ? '功能表格' : '数据表格')
const totalPages = computed(() => Math.max(1, Math.ceil(props.pagination.total / props.pagination.pageSize)))
const hasMultipleSelection = computed(() => props.schema.table.selection === 'multiple')
const frozenColumnCount = computed(() => Math.max(0, props.schema.table.freeze?.columns?.left || 0))
const frozenRowCount = computed(() => Math.max(0, props.schema.table.freeze?.rows?.top || 0))
const multilineConfig = computed(() => props.schema.table.layout?.multiline)
const multilineEnabled = computed(() => multilineConfig.value?.enabled === true)
const selectionWidth = 42
const defaultColumnWidth = 120
const headerHeight = 36
const rowMinHeight = computed(() => {
  if (!multilineEnabled.value) {
    return 36
  }
  const lineHeight = multilineConfig.value?.lineHeight || 20
  const minLines = multilineConfig.value?.minLines || 1
  return Math.max(36, lineHeight * minLines + 16)
})
const tableWidth = computed(() => {
  const selection = hasMultipleSelection.value ? selectionWidth : 0
  return visibleColumns.value.reduce((total, column) => total + columnWidth(column), selection)
})
const tableStyle = computed(() => ({
  minWidth: `${tableWidth.value}px`
}))
const tableWrapStyle = computed(() => ({
  '--fd-header-height': `${headerHeight}px`,
  '--fd-row-min-height': `${rowMinHeight.value}px`,
  '--fd-multiline-line-height': `${multilineConfig.value?.lineHeight || 20}px`
}))

function fieldWidth(width?: number | string) {
  if (typeof width === 'number') {
    return `${width}px`
  }
  if (typeof width === 'string') {
    return width
  }
  return '150px'
}

function filterPlaceholder(placeholder?: string | string[]) {
  if (Array.isArray(placeholder)) {
    return placeholder[0] || '请输入'
  }
  return placeholder || '请输入'
}

function filterOptions(filter: FlowDeskFilter): FlowDeskOption[] {
  if (Array.isArray(filter.options)) {
    return filter.options
  }
  return filter.options?.items || []
}

function rowValue(row: Record<string, unknown>, key: string) {
  const value = row[key]
  return value === undefined || value === null || value === '' ? '-' : value
}

function htmlValue(row: Record<string, unknown>, key: string) {
  return sanitizeHtml(rowValue(row, key))
}

function filterValue(key: string) {
  const value = props.filters[key]
  return value === undefined || value === null ? '' : String(value)
}

function setFilterValue(key: string, value: unknown) {
  emit('update:filter', key, value)
}

function rowKey(row: Record<string, unknown>, rowIndex: number) {
  const key = row.id
  if (typeof key === 'string' || typeof key === 'number') {
    return key
  }
  return rowIndex
}

function rowLabel(row: Record<string, unknown>, rowIndex: number) {
  const uid = row.uid
  if (typeof uid === 'string' || typeof uid === 'number') {
    return uid
  }
  return rowIndex + 1
}

function money(value: unknown) {
  const amount = Number(value)
  if (!Number.isFinite(amount)) {
    return '-'
  }
  return amount.toLocaleString('zh-CN', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  })
}

function findAction(actionKey: string): FlowDeskAction | undefined {
  return props.schema.actions.find((action) => action.key === actionKey)
}

function actionLabel(actionKey: string) {
  return findAction(actionKey)?.label || actionKey
}

function isActionDisabled(actionKey: string) {
  const action = findAction(actionKey)
  if (action?.enabled === false) {
    return true
  }
  if (!action?.permission) {
    return false
  }
  return props.schema.permissions[action.permission] !== true
}

function canRenderHtml(column: FlowDeskColumn) {
  return column.type === 'html' && column.html?.mode === 'trusted'
}

function scopeValues(values?: Array<string | number>) {
  return values?.length ? values.join(' / ') : '全部'
}

function columnWidth(column: FlowDeskColumn) {
  return column.width || defaultColumnWidth
}

function isFrozenColumn(columnIndex: number) {
  return columnIndex < frozenColumnCount.value || visibleColumns.value[columnIndex]?.fixed === 'left'
}

function lastFrozenColumnIndex() {
  let lastIndex = -1
  visibleColumns.value.forEach((column, index) => {
    if (index < frozenColumnCount.value || column.fixed === 'left') {
      lastIndex = index
    }
  })
  return lastIndex
}

function isFrozenRow(rowIndex?: number) {
  return typeof rowIndex === 'number' && rowIndex < frozenRowCount.value
}

function frozenColumnLeft(columnIndex: number) {
  let left = hasMultipleSelection.value ? selectionWidth : 0
  for (let index = 0; index < columnIndex; index += 1) {
    left += columnWidth(visibleColumns.value[index])
  }
  return left
}

function frozenRowTop(rowIndex = 0) {
  return headerHeight + rowIndex * rowMinHeight.value
}

function selectionCellClass(rowIndex?: number) {
  return {
    'fd-table__cell--frozen-column': true,
    'fd-table__cell--last-frozen-column': frozenColumnCount.value === 0,
    'fd-table__cell--frozen-row': isFrozenRow(rowIndex),
    'fd-table__cell--multiline': multilineEnabled.value && typeof rowIndex === 'number'
  }
}

function frozenBaseStyle(left: number, rowIndex?: number) {
  const style: Record<string, string | number> = {
    left: `${left}px`
  }
  if (isFrozenRow(rowIndex)) {
    style.top = `${frozenRowTop(rowIndex)}px`
  }
  return style
}

function selectionCellStyle(rowIndex?: number) {
  return {
    ...frozenBaseStyle(0, rowIndex),
    width: `${selectionWidth}px`,
    minWidth: `${selectionWidth}px`
  }
}

function headerCellClass(columnIndex: number) {
  return {
    'fd-table__cell--frozen-column': isFrozenColumn(columnIndex),
    'fd-table__cell--last-frozen-column': columnIndex === lastFrozenColumnIndex()
  }
}

function bodyCellClass(columnIndex: number, rowIndex: number) {
  return {
    'fd-table__cell--frozen-column': isFrozenColumn(columnIndex),
    'fd-table__cell--last-frozen-column': columnIndex === lastFrozenColumnIndex(),
    'fd-table__cell--frozen-row': isFrozenRow(rowIndex),
    'fd-table__cell--multiline': multilineEnabled.value
  }
}

function headerCellStyle(column: FlowDeskColumn, columnIndex: number) {
  return {
    width: `${columnWidth(column)}px`,
    minWidth: `${columnWidth(column)}px`,
    textAlign: column.align || 'left',
    ...(isFrozenColumn(columnIndex) ? frozenBaseStyle(frozenColumnLeft(columnIndex)) : {})
  }
}

function bodyCellStyle(column: FlowDeskColumn, columnIndex: number, rowIndex: number) {
  return {
    width: `${columnWidth(column)}px`,
    minWidth: `${columnWidth(column)}px`,
    textAlign: column.align || 'left',
    ...(isFrozenColumn(columnIndex) ? frozenBaseStyle(frozenColumnLeft(columnIndex), rowIndex) : {}),
    ...(!isFrozenColumn(columnIndex) && isFrozenRow(rowIndex) ? { top: `${frozenRowTop(rowIndex)}px` } : {})
  }
}
</script>
