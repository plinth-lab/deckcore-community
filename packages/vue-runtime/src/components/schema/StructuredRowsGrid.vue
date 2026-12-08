<template>
  <div v-if="visible" ref="viewportElement" class="fd-grid-viewport" :class="{ 'is-fullscreen': fullscreen }">
  <div
    ref="scrollWrapElement"
    class="fd-structured-rows__table-wrap"
    data-fd-structured-scroll
    tabindex="0"
    @scroll.passive="handleTableScroll"
    @click="actions.closeContextMenu(); closeHeaderMenu()"
    @paste.capture="actions.handlePaste(field, $event)"
    @copy="actions.handleCopy(field, $event)"
    @cut="actions.handleCut(field, $event)"
    @keydown.capture="handleGridKeydown"
    @wheel="handleWheel"
  >
    <textarea
      class="fd-structured-rows__grid-input"
      aria-label="表格输入"
      tabindex="-1"
      @input="handleGridInput"
      @compositionend="handleGridCompositionEnd"
    />
    <table class="fd-structured-rows__table" :data-fd-structured-zoom="zoom / 100" :style="{ zoom: zoom / 100 }">
      <colgroup>
        <col class="fd-structured-rows__row-number-column" />
        <col
          v-for="rowField in tableFields"
          :key="rowField.key"
          :style="{ width: `${actions.columnWidth(field, rowField)}px` }"
        />
      </colgroup>
      <thead>
        <tr class="fd-structured-rows__letter-row">
          <th class="fd-structured-rows__corner" aria-label="列标" />
          <th
            v-for="(rowField, columnIndex) in tableFields"
            :key="`letter-${rowField.key}`"
            class="fd-structured-rows__letter-header"
            :class="{
              'is-column-selected': actions.isColumnSelected(field, columnIndex),
              'is-draft-column': actions.isDraftField(rowField)
            }"
            @pointerdown.left.prevent="actions.selectColumn(field, columnIndex, $event)"
            @pointerenter="actions.extendColumn(field, columnIndex, $event)"
            @contextmenu.prevent.stop="openHeaderMenu($event)"
          >
            <span class="fd-structured-rows__letter-label">{{ excelColumnLabel(columnIndex) }}</span>
            <span
              class="fd-structured-rows__column-resizer"
              role="separator"
              :aria-label="`调整${excelColumnLabel(columnIndex)}列宽`"
              @pointerdown.stop.prevent="actions.startColumnResize($event, field, rowField.key)"
            />
          </th>
        </tr>
        <tr class="fd-structured-rows__field-header-row">
          <th
            class="fd-structured-rows__corner fd-structured-rows__header-row-index"
            :class="{ 'is-header-row-selected': actions.isHeaderRowSelected?.(field) }"
            aria-label="选择表头行"
            title="点击选中表头行（可按 ⌘/Ctrl+C 复制）"
            @pointerdown.left.prevent="actions.selectHeaderRow?.(field, $event)"
          >
            表头
          </th>
          <th
            v-for="(rowField, columnIndex) in tableFields"
            :key="rowField.key"
            class="fd-structured-rows__field-header"
            :data-fd-structured-cell="actions.cellKey(-1, rowField.key)"
            :class="{
              'is-column-selected': actions.isColumnSelected(field, columnIndex),
              'is-cell-selected': actions.isCellSelected(field, -1, rowField.key),
              'is-cell-active': selectedCells[field.key]?.rowIndex === -1 && selectedCells[field.key]?.fieldKey === rowField.key,
              'is-cell-copy': pendingCells?.fieldKey === field.key && pendingCells.mode === 'copy'
                && pendingCells.range.top === -1
                && columnIndex >= pendingCells.range.left && columnIndex <= pendingCells.range.right,
              'is-draft-column': actions.isDraftField(rowField)
            }"
            @pointerdown.left="actions.handleCellPointerDown(field, -1, rowField.key, $event)"
            @pointerenter="actions.extendCell(field, -1, rowField.key, $event)"
            @contextmenu.prevent.stop="openHeaderMenu($event)"
          >
            <span class="fd-structured-rows__column-label">{{ actions.isDraftField(rowField) ? '' : rowField.label }}</span>
            <span
              class="fd-structured-rows__column-resizer"
              role="separator"
              :aria-label="`调整${rowField.label || excelColumnLabel(columnIndex)}列宽`"
              @pointerdown.stop.prevent="actions.startColumnResize($event, field, rowField.key)"
            />
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="topSpacerHeight > 0" class="fd-structured-rows__spacer" aria-hidden="true">
          <td :colspan="tableFields.length + 1" :style="{ height: `${topSpacerHeight}px` }" />
        </tr>
        <tr
          v-for="entry in renderedEntries"
          :key="entry.rowIndex"
          :data-fd-structured-row="entry.rowIndex"
          :style="actions.rowHeightStyle(field, entry.rowIndex)"
          :class="{
            'is-row-selected': actions.isRowSelected(field, entry.rowIndex),
            'is-row-pending': pendingRows?.fieldKey === field.key && pendingRows.indices.includes(entry.rowIndex)
          }"
          @contextmenu.prevent.stop="actions.openContextMenu($event, field, entry.rowIndex)"
        >
          <th
            class="fd-structured-rows__row-header"
            scope="row"
            :aria-label="`选择第${entry.rowIndex + 1}行`"
            @pointerdown.left.prevent="startRowSelection(entry.rowIndex, $event)"
            @pointerenter="extendRowSelection(entry.rowIndex, $event)"
          >
            {{ entry.rowIndex + 1 }}
            <span
              v-if="entry.rowIndex < actions.sourceRows(field).length"
              class="fd-structured-rows__row-resizer"
              role="separator"
              :aria-label="`调整第${entry.rowIndex + 1}行高度`"
              @pointerdown.stop.prevent="actions.startRowHeightResize($event, field, entry.rowIndex)"
            />
          </th>
          <td
            v-for="rowField in tableFields"
            :key="rowField.key"
            tabindex="-1"
            :class="{
              'fd-structured-rows__cell--hidden': !actions.isFieldVisible(field, rowField, entry.row),
              'fd-structured-rows__field--error': Boolean(actions.fieldError(field, entry.rowIndex, rowField)),
              'fd-structured-rows__field--auto-height': actions.fieldAutoHeight(rowField),
              'is-editing': actions.isCellEditing(field, entry.rowIndex, rowField.key),
              'is-cell-selected': actions.isCellSelected(field, entry.rowIndex, rowField.key),
              'is-cell-cut': pendingCells?.fieldKey === field.key && pendingCells.mode === 'cut'
                && entry.rowIndex >= pendingCells.range.top && entry.rowIndex <= pendingCells.range.bottom
                && tableFields.indexOf(rowField) >= pendingCells.range.left && tableFields.indexOf(rowField) <= pendingCells.range.right,
              'is-cell-copy': pendingCells?.fieldKey === field.key && pendingCells.mode === 'copy'
                && entry.rowIndex >= pendingCells.range.top && entry.rowIndex <= pendingCells.range.bottom
                && tableFields.indexOf(rowField) >= pendingCells.range.left && tableFields.indexOf(rowField) <= pendingCells.range.right,
              'is-cell-active': selectedCells[field.key]?.rowIndex === entry.rowIndex && selectedCells[field.key]?.fieldKey === rowField.key
            }"
            :data-fd-structured-cell="actions.cellKey(entry.rowIndex, rowField.key)"
            :style="actions.fieldControlStyle(rowField)"
            @pointerdown.left="actions.handleCellPointerDown(field, entry.rowIndex, rowField.key, $event)"
            @pointerenter="actions.extendCell(field, entry.rowIndex, rowField.key, $event)"
            @dblclick.stop="actions.startCellEdit(field, entry.rowIndex, rowField.key)"
          >
            <template v-if="actions.isFieldVisible(field, rowField, entry.row) && !actions.isCellEditing(field, entry.rowIndex, rowField.key)">
              <slot name="cell" :field="field" :row="entry.row" :row-index="entry.rowIndex" :row-field="rowField" />
            </template>
            <slot v-else name="editing-cell" :field="field" :row="entry.row" :row-index="entry.rowIndex" :row-field="rowField" />
            <small v-if="actions.fieldError(field, entry.rowIndex, rowField)" class="fd-structured-rows__field-error">
              {{ actions.fieldError(field, entry.rowIndex, rowField) }}
            </small>
          </td>
        </tr>
        <tr v-if="bottomSpacerHeight > 0" class="fd-structured-rows__spacer" aria-hidden="true">
          <td :colspan="tableFields.length + 1" :style="{ height: `${bottomSpacerHeight}px` }" />
        </tr>
      </tbody>
    </table>
  </div>
  <div class="fd-grid-viewport__controls">
    <button type="button" aria-label="撤销" title="撤销" @click="actions.undo(field)"><RotateCcw :size="14" /></button>
    <button type="button" aria-label="反撤销" title="反撤销" @click="actions.redo(field)"><RotateCw :size="14" /></button>
    <button type="button" aria-label="缩小" title="缩小" @click="setZoom(zoom - 10)"><Minus :size="14" /></button>
    <input v-model.number="zoom" aria-label="缩放比例" title="缩放比例" type="range" min="50" max="200" step="10" />
    <button type="button" aria-label="放大" title="放大" @click="setZoom(zoom + 10)"><Plus :size="14" /></button>
    <button type="button" class="fd-grid-viewport__percent" title="重置缩放" @click="setZoom(100)">{{ zoom }}%</button>
    <button v-if="!fullscreen" type="button" aria-label="全屏" title="全屏" @click="fullscreen = true"><Maximize2 :size="14" /></button>
    <button v-else type="button" aria-label="退出全屏" title="退出全屏" @click="fullscreen = false"><X :size="14" /></button>
    <div v-if="showQuickSearch" class="fd-grid-viewport__search">
      <input
        v-model="searchQuery"
        type="text"
        class="fd-grid-viewport__search-input"
        placeholder="搜索行内容（UID / 设备ID / 归属人…）"
        aria-label="搜索表格行"
        @keydown.stop
      />
      <span class="fd-grid-viewport__search-count">
        {{ searchQuery.trim() ? `${totalVisibleCount} / ${tableRows.length}` : `共 ${tableRows.length} 行` }}
      </span>
      <button v-if="searchQuery" type="button" class="fd-grid-viewport__search-clear" title="清空搜索" @click="searchQuery = ''">×</button>
    </div>
  </div>
  </div>
  <Teleport to="body">
    <div
      v-if="visible && contextMenu.visible && contextMenu.fieldKey === field.key"
      ref="menuElement"
      class="fd-structured-rows__context-menu"
      :style="contextMenuStyle"
      @click.stop
    >
      <slot name="context-menu" :field="field" :row-index="contextMenu.rowIndex" />
    </div>
    <div
      v-if="visible && headerMenu.visible"
      ref="headerMenuElement"
      class="fd-structured-rows__context-menu fd-structured-rows__header-menu"
      :style="{ left: `${headerMenu.x}px`, top: `${headerMenu.y}px` }"
      @click.stop
      @pointerdown.stop
    >
      <button type="button" @click="applyAddExtraColumns(1)">添加 1 列</button>
      <button type="button" @click="applyAddExtraColumns(3)">添加 3 列</button>
      <button type="button" @click="applyAddExtraColumns(5)">添加 5 列</button>
      <div class="fd-structured-rows__menu-custom">
        <input
          v-model.number="customColumnCount"
          type="number"
          min="1"
          max="50"
          aria-label="添加列数"
          @keydown.enter.prevent="applyAddExtraColumns(customColumnCount)"
        />
        <button type="button" @click="applyAddExtraColumns(customColumnCount)">添加列</button>
      </div>
      <button
        v-if="hasRemovableExtraColumns"
        type="button"
        @click="applyTrimEmptyExtraColumns()"
      >
        移除多余空列
      </button>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch, type CSSProperties } from 'vue'
import { Maximize2, Minus, Plus, RotateCcw, RotateCw, X } from 'lucide-vue-next'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../../schema/types'

type StructuredRow = Record<string, unknown>
type StructuredRowsPendingRows = { fieldKey: string; indices: number[]; mode: 'copy' | 'cut' }

export interface StructuredRowsGridActions {
  closeContextMenu: () => void
  handlePaste: (field: FlowDeskField, event: ClipboardEvent) => void
  handleCopy: (field: FlowDeskField, event: ClipboardEvent) => void
  handleCut: (field: FlowDeskField, event: ClipboardEvent) => void
  handleKeydown: (field: FlowDeskField, event: KeyboardEvent) => void
  handleTextInput: (field: FlowDeskField, text: string) => void
  undo: (field: FlowDeskField) => void
  redo: (field: FlowDeskField) => void
  columnWidth: (field: FlowDeskField, rowField: FlowDeskStructuredRowField) => number
  isColumnSelected: (field: FlowDeskField, columnIndex: number) => boolean
  isHeaderRowSelected?: (field: FlowDeskField) => boolean
  selectHeaderRow?: (field: FlowDeskField, event: PointerEvent) => void
  isDraftField: (rowField: FlowDeskStructuredRowField) => boolean
  addExtraColumns: (field: FlowDeskField, count: number) => void
  trimEmptyExtraColumns: (field: FlowDeskField) => void
  selectColumn: (field: FlowDeskField, columnIndex: number, event: PointerEvent) => void
  extendColumn: (field: FlowDeskField, columnIndex: number, event: PointerEvent) => void
  startColumnResize: (event: PointerEvent, field: FlowDeskField, fieldKey: string) => void
  rowHeightStyle: (field: FlowDeskField, rowIndex: number) => CSSProperties
  isRowSelected: (field: FlowDeskField, rowIndex: number) => boolean
  selectRow: (field: FlowDeskField, rowIndex: number, event: PointerEvent) => void
  extendRow: (field: FlowDeskField, rowIndex: number) => void
  openContextMenu: (event: MouseEvent, field: FlowDeskField, rowIndex: number) => void
  isFieldVisible: (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: StructuredRow) => boolean
  fieldError: (field: FlowDeskField, rowIndex: number, rowField: FlowDeskStructuredRowField) => string | undefined
  fieldAutoHeight: (rowField: FlowDeskStructuredRowField) => boolean
  isCellEditing: (field: FlowDeskField, rowIndex: number, fieldKey: string) => boolean
  isCellSelected: (field: FlowDeskField, rowIndex: number, fieldKey: string) => boolean
  cellKey: (rowIndex: number, fieldKey: string) => string
  fieldControlStyle: (rowField: FlowDeskStructuredRowField) => CSSProperties
  handleCellPointerDown: (field: FlowDeskField, rowIndex: number, fieldKey: string, event: PointerEvent) => void
  extendCell: (field: FlowDeskField, rowIndex: number, fieldKey: string, event: PointerEvent) => void
  startCellEdit: (field: FlowDeskField, rowIndex: number, fieldKey: string) => void
  sourceRows: (field: FlowDeskField) => StructuredRow[]
  startRowHeightResize: (event: PointerEvent, field: FlowDeskField, rowIndex: number) => void
}

const props = defineProps<{
  visible: boolean
  field: FlowDeskField
  tableFields: FlowDeskStructuredRowField[]
  tableRows: StructuredRow[]
  pendingRows?: StructuredRowsPendingRows | null
  pendingCells?: { fieldKey: string; mode: 'copy' | 'cut'; range: { top: number; bottom: number; left: number; right: number } } | null
  selectedCells: Record<string, { rowIndex: number; fieldKey: string } | undefined>
  contextMenu: { visible: boolean; fieldKey: string; rowIndex: number }
  contextMenuStyle: Record<string, string>
  actions: StructuredRowsGridActions
}>()
const pendingCells = computed(() => props.pendingCells)

const menuElement = ref<HTMLElement>()
const headerMenuElement = ref<HTMLElement>()
const viewportElement = ref<HTMLElement>()
const scrollWrapElement = ref<HTMLElement>()
const fullscreen = ref(false)
const zoom = ref(100)
const customColumnCount = ref(1)
const headerMenu = reactive({ visible: false, x: 0, y: 0 })

// 纵向虚拟渲染 + 快捷行搜索（行数 > 80 自动启用虚拟滚动，保留真实 rowIndex 不破坏选区/剪贴板/编辑）
const VIRTUAL_THRESHOLD = 80
const ESTIMATED_ROW_HEIGHT = 34
const OVERSCAN_ROWS = 12
const searchQuery = ref('')
const scrollRowAnchor = ref(0)
const scrollViewportHeight = ref(560)
let scrollResizeObserver: ResizeObserver | null = null
let scrollRafId: number | null = null

const showQuickSearch = computed(() => props.tableRows.length > 20 || searchQuery.value.trim() !== '')

const filteredIndices = computed<number[] | null>(() => {
  const kw = searchQuery.value.trim().toLowerCase()
  if (!kw) return null
  const rows = props.tableRows
  const fields = props.tableFields
  const matched: number[] = []
  for (let i = 0; i < rows.length; i++) {
    const row = rows[i]
    let hit = false
    for (let j = 0; j < fields.length; j++) {
      const val = row[fields[j].key]
      if (val !== null && val !== undefined && String(val).toLowerCase().includes(kw)) {
        hit = true
        break
      }
    }
    if (hit) matched.push(i)
  }
  return matched
})

const totalVisibleCount = computed(() => (
  filteredIndices.value === null ? props.tableRows.length : filteredIndices.value.length
))

const isVirtualized = computed(() => totalVisibleCount.value > VIRTUAL_THRESHOLD)

const zoomFactor = computed(() => Math.max(0.5, zoom.value / 100))

// table 自身已应用 CSS zoom，因此 spacer 高度使用未缩放的逻辑行高，滚动换算时只除一次 zoomFactor（避免双重缩放）
const virtualRange = computed(() => {
  const total = totalVisibleCount.value
  if (!isVirtualized.value) {
    return { start: 0, end: total }
  }
  const logicalViewportHeight = scrollViewportHeight.value / zoomFactor.value
  const visibleCount = Math.max(12, Math.ceil(logicalViewportHeight / ESTIMATED_ROW_HEIGHT))
  const maxAnchor = Math.max(0, total - visibleCount)
  const clampedAnchor = Math.max(0, Math.min(scrollRowAnchor.value, maxAnchor))
  const start = Math.max(0, clampedAnchor - OVERSCAN_ROWS)
  const end = Math.min(total, clampedAnchor + visibleCount + OVERSCAN_ROWS)
  return { start, end }
})

const renderedEntries = computed(() => {
  const rows = props.tableRows
  const indices = filteredIndices.value
  const { start, end } = virtualRange.value
  const out: Array<{ row: StructuredRow; rowIndex: number }> = new Array(Math.max(0, end - start))
  if (indices === null) {
    for (let i = start; i < end; i++) {
      out[i - start] = { row: rows[i], rowIndex: i }
    }
  } else {
    for (let i = start; i < end; i++) {
      const rowIndex = indices[i]
      out[i - start] = { row: rows[rowIndex], rowIndex }
    }
  }
  return out
})

const topSpacerHeight = computed(() => {
  if (!isVirtualized.value) return 0
  return virtualRange.value.start * ESTIMATED_ROW_HEIGHT
})

const bottomSpacerHeight = computed(() => {
  if (!isVirtualized.value) return 0
  const remaining = Math.max(0, totalVisibleCount.value - virtualRange.value.end)
  return remaining * ESTIMATED_ROW_HEIGHT
})

function handleTableScroll(event: Event) {
  if (!isVirtualized.value) return
  const el = event.target as HTMLElement | null
  if (!el || scrollRafId !== null) return
  scrollRafId = requestAnimationFrame(() => {
    scrollRafId = null
    const target = scrollWrapElement.value
    if (!target) return
    const scaledRowH = ESTIMATED_ROW_HEIGHT * zoomFactor.value
    const nextAnchor = Math.max(0, Math.floor(target.scrollTop / scaledRowH))
    if (nextAnchor !== scrollRowAnchor.value) {
      scrollRowAnchor.value = nextAnchor
    }
    if (target.clientHeight > 0 && target.clientHeight !== scrollViewportHeight.value) {
      scrollViewportHeight.value = target.clientHeight
    }
  })
}

// 行数缩减或缩放变化时 clamp 锚点与 scrollTop，避免空白视口
watch([totalVisibleCount, zoomFactor], () => {
  const total = totalVisibleCount.value
  const scaledRowH = ESTIMATED_ROW_HEIGHT * zoomFactor.value
  const visibleCount = Math.max(12, Math.ceil(scrollViewportHeight.value / scaledRowH))
  const maxAnchor = Math.max(0, total - visibleCount)
  if (scrollRowAnchor.value > maxAnchor) {
    scrollRowAnchor.value = maxAnchor
    if (scrollWrapElement.value) {
      scrollWrapElement.value.scrollTop = Math.round(maxAnchor * scaledRowH)
    }
  }
})

// 搜索过滤激活时拦截上下方向键，防止选中被过滤隐藏的行
function handleGridKeydown(event: KeyboardEvent) {
  if (filteredIndices.value !== null && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
    const target = event.target as HTMLElement | null
    if (!target?.closest('.fd-structured-rows__table td.is-editing')) {
      const current = props.selectedCells[props.field.key]
      if (current) {
        const pos = filteredIndices.value.indexOf(current.rowIndex)
        const nextPos = event.key === 'ArrowDown' ? pos + 1 : pos - 1
        if (pos >= 0 && nextPos >= 0 && nextPos < filteredIndices.value.length) {
          event.preventDefault()
          event.stopPropagation()
          const nextRowIndex = filteredIndices.value[nextPos]
          props.actions.handleCellPointerDown(props.field, nextRowIndex, current.fieldKey, new PointerEvent('pointerdown'))
          return
        }
        event.preventDefault()
        event.stopPropagation()
        return
      }
    }
  }
  props.actions.handleKeydown(props.field, event)
}

watch(searchQuery, () => {
  scrollRowAnchor.value = 0
  if (scrollWrapElement.value) scrollWrapElement.value.scrollTop = 0
})

watch(() => props.selectedCells[props.field.key]?.rowIndex, activeRowIndex => {
  if (activeRowIndex === undefined || !isVirtualized.value) return
  const el = scrollWrapElement.value
  if (!el) return
  const pos = filteredIndices.value === null ? activeRowIndex : filteredIndices.value.indexOf(activeRowIndex)
  if (pos < 0) return
  const scaledRowH = ESTIMATED_ROW_HEIGHT * zoomFactor.value
  const rowTop = pos * scaledRowH
  const rowBottom = rowTop + scaledRowH
  if (rowTop < el.scrollTop) {
    el.scrollTop = rowTop
    scrollRowAnchor.value = Math.floor(rowTop / scaledRowH)
  } else if (rowBottom > el.scrollTop + el.clientHeight) {
    const nextTop = Math.max(0, rowBottom - el.clientHeight + scaledRowH)
    el.scrollTop = nextTop
    scrollRowAnchor.value = Math.floor(nextTop / scaledRowH)
  }
})

watch(scrollWrapElement, el => {
  scrollResizeObserver?.disconnect()
  scrollResizeObserver = null
  if (!el) return
  if (el.clientHeight > 0) scrollViewportHeight.value = el.clientHeight
  if (typeof ResizeObserver !== 'undefined') {
    scrollResizeObserver = new ResizeObserver(() => {
      if (el.clientHeight > 0) scrollViewportHeight.value = el.clientHeight
    })
    scrollResizeObserver.observe(el)
  }
})
const hasRemovableExtraColumns = computed(() => {
  const businessCount = props.tableFields.filter(item => !props.actions.isDraftField(item)).length
  return props.tableFields.length > Math.max(10, businessCount)
})
let fullscreenOverlay: Element | null = null
let rowSelectionPointer: number | null = null

function excelColumnLabel(index: number) {
  let value = index + 1
  let label = ''
  while (value > 0) {
    const remainder = (value - 1) % 26
    label = String.fromCharCode(65 + remainder) + label
    value = Math.floor((value - 1) / 26)
  }
  return label
}

function closeHeaderMenu() {
  headerMenu.visible = false
}

function openHeaderMenu(event: MouseEvent) {
  if (props.field.disabled || props.field.readonly) return
  props.actions.closeContextMenu()
  customColumnCount.value = 1
  headerMenu.x = event.clientX
  headerMenu.y = event.clientY
  headerMenu.visible = true
}

function applyAddExtraColumns(count: number) {
  props.actions.addExtraColumns(props.field, count)
  closeHeaderMenu()
}

function applyTrimEmptyExtraColumns() {
  props.actions.trimEmptyExtraColumns(props.field)
  closeHeaderMenu()
}

function handleHeaderMenuOutsidePointerDown(event: PointerEvent) {
  if (!headerMenu.visible) return
  const target = event.target as Node | null
  if (target && headerMenuElement.value?.contains(target)) return
  closeHeaderMenu()
}

function handleHeaderMenuEscape(event: KeyboardEvent) {
  if (!headerMenu.visible || event.key !== 'Escape') return
  event.preventDefault()
  event.stopImmediatePropagation()
  closeHeaderMenu()
}

function handleGridInput(event: Event) {
  if ((event as InputEvent).isComposing) return
  const input = event.target as HTMLTextAreaElement
  const text = input.value
  input.value = ''
  if (text) props.actions.handleTextInput(props.field, text)
}

function handleGridCompositionEnd(event: CompositionEvent) {
  const input = event.target as HTMLTextAreaElement
  const text = event.data || input.value
  input.value = ''
  if (text) props.actions.handleTextInput(props.field, text)
}

function setZoom(value: number) {
  zoom.value = Math.max(50, Math.min(200, Math.round(value)))
}

function handleWheel(event: WheelEvent) {
  if ((!event.ctrlKey && !event.metaKey) || !event.deltaY) return
  event.preventDefault()
  setZoom(zoom.value - Math.sign(event.deltaY) * 10)
}

function handleFullscreenEscape(event: KeyboardEvent) {
  if (!fullscreen.value || event.key !== 'Escape') return
  const target = event.target as HTMLElement | null
  if (target?.closest('.fd-structured-rows__table td.is-editing')) return
  event.preventDefault()
  event.stopImmediatePropagation()
  fullscreen.value = false
}

watch(fullscreen, active => {
  if (active) {
    fullscreenOverlay = viewportElement.value?.closest('.fd-form-dialog-overlay') || null
    fullscreenOverlay?.classList.add('fd-grid-fullscreen-overlay')
    window.addEventListener('keydown', handleFullscreenEscape, true)
  } else {
    fullscreenOverlay?.classList.remove('fd-grid-fullscreen-overlay')
    fullscreenOverlay = null
    window.removeEventListener('keydown', handleFullscreenEscape, true)
  }
}, { flush: 'sync' })
watch(() => props.visible, visible => { if (!visible) { fullscreen.value = false; closeHeaderMenu() } })
watch(() => props.contextMenu.visible, visible => { if (visible) closeHeaderMenu() })
watch(() => headerMenu.visible, visible => {
  if (visible) {
    document.addEventListener('pointerdown', handleHeaderMenuOutsidePointerDown, true)
    window.addEventListener('keydown', handleHeaderMenuEscape, true)
  } else {
    document.removeEventListener('pointerdown', handleHeaderMenuOutsidePointerDown, true)
    window.removeEventListener('keydown', handleHeaderMenuEscape, true)
  }
}, { flush: 'sync' })
watch(() => [headerMenu.visible, headerMenu.x, headerMenu.y], async () => {
  if (!props.visible || !headerMenu.visible) return
  await nextTick()
  const menu = headerMenuElement.value
  if (!menu) return
  const rect = menu.getBoundingClientRect()
  menu.style.left = `${Math.max(0, Math.min(headerMenu.x, window.innerWidth - rect.width))}px`
  menu.style.top = `${Math.max(0, Math.min(headerMenu.y, window.innerHeight - rect.height))}px`
}, { flush: 'post' })

function stopRowSelection() {
  rowSelectionPointer = null
  document.removeEventListener('pointerup', stopRowSelection)
  document.removeEventListener('pointercancel', stopRowSelection)
}

function startRowSelection(rowIndex: number, event: PointerEvent) {
  if (rowIndex >= props.actions.sourceRows(props.field).length) return
  stopRowSelection()
  props.actions.selectRow(props.field, rowIndex, event)
  rowSelectionPointer = event.pointerId
  document.addEventListener('pointerup', stopRowSelection)
  document.addEventListener('pointercancel', stopRowSelection)
}

function extendRowSelection(rowIndex: number, event: PointerEvent) {
  if (rowSelectionPointer !== event.pointerId || event.buttons !== 1) return
  props.actions.extendRow(props.field, rowIndex)
}

// The menu is teleported out of transformed dialogs; measure it after rendering
// so pointer coordinates remain viewport-relative and the menu stays on screen.
watch(() => [props.contextMenu.visible, props.contextMenu.fieldKey, props.contextMenuStyle.left, props.contextMenuStyle.top], async () => {
  if (!props.visible || !props.contextMenu.visible || props.contextMenu.fieldKey !== props.field.key) return
  await nextTick()
  const menu = menuElement.value
  if (!menu) return
  const rect = menu.getBoundingClientRect()
  const x = Number.parseFloat(props.contextMenuStyle.left) || 0
  const y = Number.parseFloat(props.contextMenuStyle.top) || 0
  menu.style.left = `${Math.max(0, Math.min(x, window.innerWidth - rect.width))}px`
  menu.style.top = `${Math.max(0, Math.min(y, window.innerHeight - rect.height))}px`
}, { flush: 'post' })

onBeforeUnmount(() => {
  if (scrollRafId !== null) {
    cancelAnimationFrame(scrollRafId)
    scrollRafId = null
  }
  scrollResizeObserver?.disconnect()
  scrollResizeObserver = null
  stopRowSelection()
  closeHeaderMenu()
  document.removeEventListener('pointerdown', handleHeaderMenuOutsidePointerDown, true)
  window.removeEventListener('keydown', handleHeaderMenuEscape, true)
  fullscreenOverlay?.classList.remove('fd-grid-fullscreen-overlay')
  window.removeEventListener('keydown', handleFullscreenEscape, true)
})

// The slot names contain hyphens because they are public template API names.
// Keep the payload open here: vue-tsc currently loses the destructured payload
// type when this SFC is consumed across the component boundary.
defineSlots<Record<string, (props: {
  field: FlowDeskField
  row?: StructuredRow
  rowIndex?: number
  rowField?: FlowDeskStructuredRowField
}) => any>>()
</script>

<style scoped>
:global(.fd-form-dialog-overlay.fd-grid-fullscreen-overlay) { position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; transform: none !important; overflow: visible !important; }
.fd-grid-viewport { width: 100%; min-width: 0; max-width: 100%; box-sizing: border-box; }
.fd-grid-viewport__controls { display: flex; align-items: center; justify-content: flex-start; gap: 5px; padding: 4px 0; }
.fd-grid-viewport__controls button { display: inline-flex; align-items: center; justify-content: center; min-width: 28px; height: 28px; border: 1px solid #d7dee7; border-radius: 4px; background: #fff; color: #344054; cursor: pointer; }
.fd-grid-viewport__controls button:hover { background: #eef5f1; }
.fd-grid-viewport__controls input { width: 100px; accent-color: #217346; }
.fd-grid-viewport__percent { min-width: 48px !important; font-size: 12px; }
.fd-grid-viewport__search { display: inline-flex; align-items: center; gap: 6px; margin-left: auto; }
.fd-grid-viewport__search-input { width: 220px !important; height: 28px; padding: 0 8px; border: 1px solid #d7dee7; border-radius: 4px; font-size: 12px; color: #344054; background: #fff; outline: none; }
.fd-grid-viewport__search-input:focus { border-color: #217346; }
.fd-grid-viewport__search-count { font-size: 12px; color: #667085; white-space: nowrap; }
.fd-grid-viewport__search-clear { min-width: 24px !important; height: 24px !important; font-size: 14px; line-height: 1; }
.fd-structured-rows__spacer td { padding: 0 !important; border: 0 !important; background: transparent !important; pointer-events: none; }
.fd-structured-rows__grid-input { position: absolute; width: 1px; height: 1px; opacity: 0; padding: 0; border: 0; resize: none; }
.fd-grid-viewport.is-fullscreen { position: fixed; inset: 0; z-index: 3000; display: flex; flex-direction: column; padding: 12px; background: #fff; }
.fd-grid-viewport.is-fullscreen .fd-structured-rows__table-wrap { flex: 1; min-height: 0; max-height: none; }
.fd-structured-rows__table-wrap {
  width: 100%;
  max-width: 100%;
  max-height: min(46vh, 460px);
  overflow-x: auto;
  overflow-y: auto;
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
  position: relative;
  isolation: isolate;
  outline: none;
  overscroll-behavior-x: contain;
  overscroll-behavior-y: auto;
}

.fd-structured-rows__table {
  width: max-content;
  min-width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 12px;
  table-layout: fixed;
}

.fd-structured-rows__table th,
.fd-structured-rows__table td {
  box-sizing: border-box;
  min-width: 0;
  padding: 4px;
  border-bottom: 1px solid var(--fd-soft-border);
  border-right: 1px solid var(--fd-soft-border);
  vertical-align: middle;
  overflow: hidden;
  white-space: nowrap;
}

.fd-structured-rows__table th {
  position: relative;
  color: #46566c;
  background: #f7f9fc;
  font-weight: 600;
  text-align: left;
  cursor: cell;
  user-select: none;
}

.fd-structured-rows__letter-row th {
  position: sticky;
  top: 0;
  z-index: 4;
}

.fd-structured-rows__field-header-row th {
  position: sticky;
  top: 24px;
  z-index: 4;
}

.fd-structured-rows__table th.fd-structured-rows__letter-header {
  height: 24px;
  padding: 2px 4px;
  background: #eef0f1;
  color: #555;
  font-weight: 500;
  text-align: center;
  cursor: pointer;
}

.fd-structured-rows__letter-label {
  display: block;
  line-height: 20px;
}

.fd-structured-rows__table th.fd-structured-rows__field-header {
  height: 28px;
}

.fd-structured-rows__table th.fd-structured-rows__field-header.is-draft-column {
  background: #f8fafc;
}

.fd-structured-rows__table th.fd-structured-rows__letter-header.is-column-selected {
  background: #cce5d7;
  color: #14532d;
}

.fd-structured-rows__table th.fd-structured-rows__field-header.is-cell-selected {
  background: #e5f1eb;
  color: #14532d;
}

.fd-structured-rows__table th.fd-structured-rows__field-header.is-cell-active {
  box-shadow: inset 0 0 0 2px #217346;
}

.fd-structured-rows__table th.fd-structured-rows__field-header.is-cell-copy {
  outline: 1px dashed #217346;
  outline-offset: -1px;
}

.fd-structured-rows__column-label {
  display: block;
  overflow: hidden;
  padding-right: 8px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-structured-rows__column-resizer {
  position: absolute;
  top: 0;
  right: -3px;
  bottom: 0;
  z-index: 2;
  width: 7px;
  cursor: col-resize;
}

.fd-structured-rows__column-resizer:hover { background: #93c5fd; }
.fd-structured-rows__table tr:last-child td { border-bottom: 0; }
.fd-structured-rows__table th:last-child,
.fd-structured-rows__table td:last-child { border-right: 0; }

.fd-structured-rows__row-number-column { width: 42px; }
.fd-structured-rows__table .fd-structured-rows__corner,
.fd-structured-rows__table .fd-structured-rows__row-header {
  position: sticky;
  left: 0;
  z-index: 3;
  width: 42px;
  padding: 0;
  overflow: visible;
  background: #eef0f1;
  color: #555;
  font-weight: 400;
  text-align: center;
  user-select: none;
}

.fd-structured-rows__letter-row th.fd-structured-rows__corner {
  top: 0;
  z-index: 6;
}

.fd-structured-rows__field-header-row th.fd-structured-rows__header-row-index {
  top: 24px;
  z-index: 6;
  cursor: pointer;
  font-size: 11px;
  color: #64748b;
}

.fd-structured-rows__field-header-row th.fd-structured-rows__header-row-index.is-header-row-selected {
  background: #cce5d7;
  color: #14532d;
  font-weight: 600;
}
.fd-structured-rows__row-header { cursor: pointer; }
.fd-structured-rows__table tr.is-row-selected .fd-structured-rows__row-header { background: #cce5d7; color: #14532d; }

.fd-structured-rows__row-resizer {
  position: absolute;
  left: 0;
  right: 0;
  bottom: -3px;
  z-index: 4;
  height: 7px;
  cursor: row-resize;
}
.fd-structured-rows__row-resizer:hover { background: #93c5fd; }

.fd-structured-rows__cell-preview {
  display: flex;
  min-height: 20px;
  align-items: center;
  overflow: hidden;
  padding: 2px 6px;
  color: #263445;
  cursor: cell;
  text-overflow: ellipsis;
  white-space: nowrap;
  user-select: none;
}

.fd-structured-rows__table tr.is-row-selected td:not(.is-editing) { background: #e8f3ec; }
.fd-structured-rows__table td.is-cell-cut,
.fd-structured-rows__table td.is-cell-copy { border: 1px dashed #217346; }
.fd-structured-rows__table tr.is-row-pending td { border-top: 1px dashed #217346; border-bottom: 1px dashed #217346; }
.fd-structured-rows__table td.is-editing { padding: 0; background: #fff; box-shadow: inset 0 0 0 2px #217346; }
.fd-structured-rows__table td.is-editing :deep(.fd-form-virtual-tree-select__reference) {
  border: 0;
  border-radius: 0;
  background: transparent;
  box-shadow: none !important;
}

.fd-structured-rows__cell--hidden { background: #f9fafc; }

.fd-structured-rows__context-menu {
  position: fixed;
  z-index: 3500;
  display: flex;
  min-width: 132px;
  flex-direction: column;
  padding: 4px;
  border: 1px solid #d7dee7;
  border-radius: 4px;
  background: #fff;
  box-shadow: 0 8px 24px rgb(15 23 42 / 18%);
}

.fd-structured-rows__context-menu button {
  border: 0;
  padding: 7px 10px;
  background: transparent;
  color: #334155;
  cursor: pointer;
  text-align: left;
  white-space: nowrap;
}

.fd-structured-rows__context-menu button:hover { background: #eff6ff; color: #1d4ed8; }
.fd-structured-rows__menu-custom {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 8px;
  border-top: 1px solid #eef2f7;
  margin-top: 2px;
}
.fd-structured-rows__menu-custom input {
  width: 56px;
  height: 26px;
  padding: 0 6px;
  border: 1px solid #d7dee7;
  border-radius: 4px;
  color: #334155;
  font-size: 12px;
}
.fd-structured-rows__menu-custom button {
  padding: 4px 10px;
  border: 1px solid #d7dee7;
  border-radius: 4px;
  background: #f8fafc;
  font-size: 12px;
}
</style>
