<script setup lang="ts">
/** Virtual spreadsheet preview with filtering, indexed multi-sort and pinned columns. */
import { computed, onBeforeUnmount, onMounted, reactive, ref, shallowRef, toRaw, watch, type CSSProperties } from 'vue'
import { FdButton, FdInput, FdSelect } from '../../ui'
import { Pin } from 'lucide-vue-next'
import { useFdOverlayLayer } from '../../ui/lib/overlayLayer'
import {
  createExcelSortKeyCache,
  toggleExcelFrozenColumns,
  toggleExcelSortRule,
  type ExcelSortRule
} from '../../services/excelPreviewSort'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import { loadExcelRuntime } from '../../services/excelRuntimeLoader'
import {
  buildExcelTsvFromRange,
  computeExcelSelectionStats,
  computeVisibleExcelIndices,
  excelColLetter,
  formatAggNum,
  formatCellText,
  inferExcelColumnMeta,
  type CellRange,
  type ColType,
  type ColumnFilter,
  type DistinctEntry,
  type FilterOp
} from '../../services/excelPreviewHelpers'

const props = withDefaults(defineProps<{
  columns: readonly string[]
  rows: readonly (readonly unknown[])[]
  totalRows?: number
  truncated?: boolean
  exportFilename?: string
  downloadOriginal?: () => void | Promise<void>
  /** Optional portal override for hosts with a dedicated overlay mount. */
  filterPortalTo?: string | HTMLElement
}>(), {
  totalRows: 0,
  truncated: false,
  exportFilename: '数据预览导出'
})

const ROW_NUM_WIDTH = 54
const BASE_ROW_HEIGHT = 30
const OVERSCAN = 8

const FILTER_OP_OPTIONS = [
  { value: 'contains', label: '包含' },
  { value: 'not_contains', label: '不包含' },
  { value: 'equals', label: '等于' },
  { value: 'empty', label: '为空' },
  { value: 'not_empty', label: '非空' }
]

const rootEl = ref<HTMLElement | null>(null)
const { portalTarget: filterPortalTarget } = useFdOverlayLayer(
  'popover',
  () => props.filterPortalTo,
  () => rootEl.value
)
const scrollWrapEl = ref<HTMLElement | null>(null)

const searchInput = ref('')
const debouncedSearch = ref('')
let searchTimer: number | null = null
watch(searchInput, (val) => {
  if (searchTimer !== null) window.clearTimeout(searchTimer)
  searchTimer = window.setTimeout(() => {
    debouncedSearch.value = val.trim().toLowerCase()
    scrollTop.value = 0
    if (scrollWrapEl.value) scrollWrapEl.value.scrollTop = 0
  }, 180)
})

const frozenColCount = ref(0)
const zoom = ref(100)
const exportingView = ref(false)

function adjustZoom(delta: number) {
  zoom.value = Math.max(70, Math.min(140, zoom.value + delta))
}

const effectiveRowHeight = computed(() => Math.max(22, Math.round(BASE_ROW_HEIGHT * (zoom.value / 100))))

// Column types & widths (inferred once per dataset)
const colTypes = ref<ColType[]>([])
const colWidths = ref<number[]>([])

function inferColumnMeta() {
  const { types, widths } = inferExcelColumnMeta(props.columns, props.rows)
  colTypes.value = types
  colWidths.value = widths
}

// Filters & sort state
const sortRules = shallowRef<ExcelSortRule[]>([])
// Preview datasets are replaced as a whole. Avoid deep proxy reads in the hot
// scan and retain column keys across direction, filter and priority changes.
const getSortKeys = computed(() => createExcelSortKeyCache(toRaw(props.rows)))
const colFilters = ref<Record<number, ColumnFilter>>({})

const activeFilterCount = computed(() => Object.keys(colFilters.value).length)
const hasActiveFilterOrSort = computed(() => (
  activeFilterCount.value > 0 || sortRules.value.length > 0 || debouncedSearch.value !== ''
))

function isColFiltered(colIdx: number): boolean {
  return !!colFilters.value[colIdx]
}

function resetFiltersAndSearch() {
  colFilters.value = {}
  searchInput.value = ''
  debouncedSearch.value = ''
  selection.value = null
}

function clearSort() {
  sortRules.value = []
  selection.value = null
}

function toggleSort(colIdx: number, event: MouseEvent) {
  sortRules.value = toggleExcelSortRule(sortRules.value, colIdx, event.shiftKey)
  selection.value = null
}

function sortLabel(colIdx: number): string {
  const priority = sortRules.value.findIndex((rule) => rule.col === colIdx)
  if (priority < 0) return '⇅'
  const arrow = sortRules.value[priority].dir === 'asc' ? '↑' : '↓'
  return sortRules.value.length > 1 ? `${arrow}${priority + 1}` : arrow
}

function toggleFreeze(colIdx: number) {
  frozenColCount.value = toggleExcelFrozenColumns(frozenColCount.value, colIdx)
}

// Compute filtered & sorted row indices (fast integer array, never clones row payloads)
const visibleIndices = computed<number[]>(() => computeVisibleExcelIndices({
  rows: toRaw(props.rows),
  colCount: props.columns.length,
  colTypes: colTypes.value,
  colFilters: colFilters.value,
  searchQuery: debouncedSearch.value,
  sortRules: sortRules.value,
  getSortKeys: getSortKeys.value
}))

// Virtual scroll geometry
const scrollTop = ref(0)
const viewportHeight = ref(520)
let scrollRaf = 0

function onScroll() {
  if (scrollRaf) return
  scrollRaf = window.requestAnimationFrame(() => {
    scrollRaf = 0
    const el = scrollWrapEl.value
    if (!el) return
    scrollTop.value = el.scrollTop
    if (el.clientHeight > 0 && el.clientHeight !== viewportHeight.value) {
      viewportHeight.value = el.clientHeight
    }
  })
}

const virtualWindow = computed(() => {
  const total = visibleIndices.value.length
  const rowH = effectiveRowHeight.value
  const visibleCount = Math.max(15, Math.ceil(viewportHeight.value / rowH))
  const start = Math.max(0, Math.floor(scrollTop.value / rowH) - OVERSCAN)
  const end = Math.min(total, start + visibleCount + OVERSCAN * 2)
  return { start, end }
})

const renderedRows = computed(() => {
  const { start, end } = virtualWindow.value
  const indices = visibleIndices.value
  const data = props.rows
  const out: Array<{ viewIdx: number; row: readonly unknown[] }> = []
  for (let i = start; i < end; i++) {
    out.push({ viewIdx: i, row: data[indices[i]] })
  }
  return out
})

const topSpacerHeight = computed(() => virtualWindow.value.start * effectiveRowHeight.value)
const bottomSpacerHeight = computed(() => (
  Math.max(0, visibleIndices.value.length - virtualWindow.value.end) * effectiveRowHeight.value
))

const totalTableWidth = computed(() => {
  let w = ROW_NUM_WIDTH
  for (let i = 0; i < props.columns.length; i++) {
    w += colWidths.value[i] || 130
  }
  return w
})

const frozenOffsets = computed<number[]>(() => {
  const offsets: number[] = []
  let left = ROW_NUM_WIDTH
  for (let i = 0; i < props.columns.length; i++) {
    offsets.push(left)
    left += colWidths.value[i] || 130
  }
  return offsets
})

function frozenColStyle(colIdx: number): CSSProperties | undefined {
  if (colIdx >= frozenColCount.value) return undefined
  return { left: `${frozenOffsets.value[colIdx] || ROW_NUM_WIDTH}px` }
}

// Column width resize
let resizeColIdx = -1
let resizeStartX = 0
let resizeStartW = 130

function startColResize(colIdx: number, ev: PointerEvent) {
  resizeColIdx = colIdx
  resizeStartX = ev.clientX
  resizeStartW = colWidths.value[colIdx] || 130
  window.addEventListener('pointermove', onResizeMove)
  window.addEventListener('pointerup', stopColResize)
}

function onResizeMove(ev: PointerEvent) {
  if (resizeColIdx < 0) return
  const next = Math.max(64, Math.min(600, Math.round(resizeStartW + (ev.clientX - resizeStartX))))
  const updated = [...colWidths.value]
  updated[resizeColIdx] = next
  colWidths.value = updated
}

function stopColResize() {
  resizeColIdx = -1
  window.removeEventListener('pointermove', onResizeMove)
  window.removeEventListener('pointerup', stopColResize)
}

// Rectangular range selection + TSV copy + live aggregations
const selection = ref<CellRange | null>(null)
const isDraggingSelection = ref(false)

const normalizedRange = computed(() => {
  const s = selection.value
  if (!s) return null
  return {
    rMin: Math.min(s.r1, s.r2),
    rMax: Math.max(s.r1, s.r2),
    cMin: Math.min(s.c1, s.c2),
    cMax: Math.max(s.c1, s.c2)
  }
})

function onCellPointerDown(viewIdx: number, colIdx: number, ev: PointerEvent) {
  rootEl.value?.focus({ preventScroll: true })
  if (ev.shiftKey && selection.value) {
    selection.value = { ...selection.value, r2: viewIdx, c2: colIdx }
    return
  }
  selection.value = { r1: viewIdx, c1: colIdx, r2: viewIdx, c2: colIdx }
  isDraggingSelection.value = true
}

function onCellPointerEnter(viewIdx: number, colIdx: number) {
  if (!isDraggingSelection.value || !selection.value) return
  selection.value = { ...selection.value, r2: viewIdx, c2: colIdx }
}

function onPointerUp() {
  isDraggingSelection.value = false
}

function selectRow(viewIdx: number, ev: MouseEvent) {
  if (props.columns.length === 0) return
  rootEl.value?.focus({ preventScroll: true })
  if (ev.shiftKey && selection.value) {
    selection.value = { ...selection.value, r2: viewIdx, c1: 0, c2: props.columns.length - 1 }
    return
  }
  selection.value = { r1: viewIdx, c1: 0, r2: viewIdx, c2: props.columns.length - 1 }
}

function selectColumn(colIdx: number, ev: MouseEvent) {
  if (visibleIndices.value.length === 0) return
  rootEl.value?.focus({ preventScroll: true })
  const lastRow = visibleIndices.value.length - 1
  if (ev.shiftKey && selection.value) {
    selection.value = { r1: 0, r2: lastRow, c1: selection.value.c1, c2: colIdx }
    return
  }
  selection.value = { r1: 0, r2: lastRow, c1: colIdx, c2: colIdx }
}

function selectAllVisible() {
  if (visibleIndices.value.length === 0 || props.columns.length === 0) return
  rootEl.value?.focus({ preventScroll: true })
  selection.value = {
    r1: 0,
    c1: 0,
    r2: visibleIndices.value.length - 1,
    c2: props.columns.length - 1
  }
}

function isCellSelected(viewIdx: number, colIdx: number): boolean {
  const r = normalizedRange.value
  if (!r) return false
  return viewIdx >= r.rMin && viewIdx <= r.rMax && colIdx >= r.cMin && colIdx <= r.cMax
}

function isAnchorCell(viewIdx: number, colIdx: number): boolean {
  const s = selection.value
  return !!s && s.r1 === viewIdx && s.c1 === colIdx
}

function isRowSelected(viewIdx: number): boolean {
  const r = normalizedRange.value
  return !!r && viewIdx >= r.rMin && viewIdx <= r.rMax
}

function isColSelected(colIdx: number): boolean {
  const r = normalizedRange.value
  return !!r && colIdx >= r.cMin && colIdx <= r.cMax
}

const selectionStats = computed(() => computeExcelSelectionStats(
  normalizedRange.value,
  visibleIndices.value,
  props.rows,
  colTypes.value
))

function buildSelectedTsv(): { text: string; count: number } | null {
  const r = normalizedRange.value
  if (!r) return null
  const result = buildExcelTsvFromRange(r, visibleIndices.value, props.rows)
  if ('tooLarge' in result) {
    flowDeskMessage.warning('单次复制单元格过多，请点击右上角「导出当前筛选视图」下载 Excel')
    return null
  }
  return result
}

function onRootCopy(ev: ClipboardEvent) {
  const target = ev.target as HTMLElement | null
  if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')) {
    return
  }
  const built = buildSelectedTsv()
  if (!built) return
  ev.preventDefault()
  if (ev.clipboardData) {
    ev.clipboardData.setData('text/plain', built.text)
  } else if (navigator.clipboard?.writeText) {
    void navigator.clipboard.writeText(built.text)
  }
  flowDeskMessage.success(built.count > 1 ? `已复制 ${built.count} 个单元格（可直接粘贴到 Excel）` : '已复制单元格')
}

function onRootKeydown(ev: KeyboardEvent) {
  const target = ev.target as HTMLElement | null
  if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')) {
    return
  }
  if ((ev.metaKey || ev.ctrlKey) && ev.key.toLowerCase() === 'a') {
    ev.preventDefault()
    selectAllVisible()
  }
}

// Column filter popover
const filterPopover = reactive({
  open: false,
  colIdx: -1,
  top: 0,
  left: 0
})
const popoverDraft = reactive<{
  op: FilterOp
  keyword: string
  min: string
  max: string
  selectedValues: Set<string> | null
}>({
  op: 'contains',
  keyword: '',
  min: '',
  max: '',
  selectedValues: null
})
const popoverDistinctValues = ref<DistinctEntry[]>([])
const popoverDistinctTruncated = ref(false)
const popoverValueSearch = ref('')

const matchedPopoverValues = computed(() => {
  const q = popoverValueSearch.value.trim().toLowerCase()
  if (!q) return popoverDistinctValues.value
  return popoverDistinctValues.value.filter((e) => e.label.toLowerCase().includes(q))
})

function openFilterPopover(colIdx: number, ev: MouseEvent) {
  const rect = (ev.currentTarget as HTMLElement).getBoundingClientRect()
  const popWidth = 296
  const popHeight = 420
  filterPopover.colIdx = colIdx
  filterPopover.left = Math.max(12, Math.min(window.innerWidth - popWidth - 12, rect.right - popWidth))
  filterPopover.top = Math.max(12, Math.min(window.innerHeight - popHeight - 12, rect.bottom + 6))

  const existing = colFilters.value[colIdx]
  popoverDraft.op = existing ? existing.op : 'contains'
  popoverDraft.keyword = existing ? existing.keyword : ''
  popoverDraft.min = existing ? existing.min : ''
  popoverDraft.max = existing ? existing.max : ''
  popoverDraft.selectedValues = existing?.selectedValues ? new Set(existing.selectedValues) : null
  popoverValueSearch.value = ''

  // Build frequency map of distinct values in this column (scans raw rows quickly)
  const counts = new Map<string, number>()
  const data = props.rows
  for (let r = 0; r < data.length; r++) {
    const raw = data[r][colIdx]
    const s = raw === null || raw === undefined ? '' : String(raw)
    counts.set(s, (counts.get(s) || 0) + 1)
  }
  const entries: DistinctEntry[] = []
  counts.forEach((count, value) => {
    entries.push({ value, label: value === '' ? '（空）' : value, count })
  })
  entries.sort((a, b) => b.count - a.count || a.label.localeCompare(b.label, 'zh-CN'))
  popoverDistinctTruncated.value = entries.length > 200
  popoverDistinctValues.value = entries.slice(0, 200)
  filterPopover.open = true
}

function closeFilterPopover() {
  filterPopover.open = false
}

function togglePopoverValue(val: string) {
  if (popoverDraft.selectedValues === null) {
    const all = new Set(popoverDistinctValues.value.map((e) => e.value))
    all.delete(val)
    popoverDraft.selectedValues = all
  } else {
    const next = new Set(popoverDraft.selectedValues)
    if (next.has(val)) next.delete(val)
    else next.add(val)
    popoverDraft.selectedValues = next
  }
}

function selectAllPopoverValues() {
  popoverDraft.selectedValues = null
}

function clearPopoverValues() {
  popoverDraft.selectedValues = new Set()
}

function applyPopoverSort(dir: 'asc' | 'desc' | 'none') {
  const col = filterPopover.colIdx
  if (dir === 'none') {
    sortRules.value = sortRules.value.filter((rule) => rule.col !== col)
  } else if (sortRules.value.some((rule) => rule.col === col)) {
    sortRules.value = sortRules.value.map((rule) => rule.col === col ? { col, dir } : rule)
  } else {
    sortRules.value = [...sortRules.value, { col, dir }]
  }
  selection.value = null
  closeFilterPopover()
}

function clearCurrentColFilter() {
  const next = { ...colFilters.value }
  delete next[filterPopover.colIdx]
  colFilters.value = next
  closeFilterPopover()
}

function applyCurrentColFilter() {
  const colIdx = filterPopover.colIdx
  const hasCond = popoverDraft.op === 'empty'
    || popoverDraft.op === 'not_empty'
    || popoverDraft.keyword.trim() !== ''
  const hasRange = popoverDraft.min.trim() !== '' || popoverDraft.max.trim() !== ''
  const hasValues = popoverDraft.selectedValues !== null

  const next = { ...colFilters.value }
  if (!hasCond && !hasRange && !hasValues) {
    delete next[colIdx]
  } else {
    next[colIdx] = {
      op: popoverDraft.op,
      keyword: popoverDraft.keyword,
      min: popoverDraft.min,
      max: popoverDraft.max,
      selectedValues: popoverDraft.selectedValues ? new Set(popoverDraft.selectedValues) : null
    }
  }
  colFilters.value = next
  selection.value = null
  scrollTop.value = 0
  if (scrollWrapEl.value) scrollWrapEl.value.scrollTop = 0
  closeFilterPopover()
}

// Export currently filtered & sorted view to .xlsx using lazy xlsx runtime
async function exportFilteredXlsx() {
  if (exportingView.value || visibleIndices.value.length === 0) return
  exportingView.value = true
  try {
    const XLSX = await loadExcelRuntime()
    const indices = visibleIndices.value
    const data = props.rows
    const aoa: unknown[][] = [Array.from(props.columns)]
    for (let i = 0; i < indices.length; i++) {
      aoa.push(Array.from(data[indices[i]]))
    }
    const ws = XLSX.utils.aoa_to_sheet(aoa)
    const wb = XLSX.utils.book_new()
    XLSX.utils.book_append_sheet(wb, ws, 'Sheet1')
    const baseName = (props.exportFilename || '数据预览导出').replace(/\.(?:xlsx|xls|csv|zip)$/i, '')
    const suffix = hasActiveFilterOrSort.value ? '_筛选视图' : ''
    const outBuf = XLSX.write(wb, { bookType: 'xlsx', type: 'array', compression: true })
    const blob = new Blob([outBuf], {
      type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `${baseName}${suffix}.xlsx`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    flowDeskMessage.success(`已导出 ${indices.length.toLocaleString()} 行到 Excel`)
  } catch (err) {
    flowDeskMessage.error(`导出失败：${err instanceof Error ? err.message : String(err)}`)
  } finally {
    exportingView.value = false
  }
}

watch(
  () => [props.columns, props.rows],
  () => {
    inferColumnMeta()
    colFilters.value = {}
    sortRules.value = []
    frozenColCount.value = 0
    searchInput.value = ''
    debouncedSearch.value = ''
    selection.value = null
    scrollTop.value = 0
    if (scrollWrapEl.value) scrollWrapEl.value.scrollTop = 0
  },
  { immediate: true }
)

onMounted(() => {
  if (scrollWrapEl.value && scrollWrapEl.value.clientHeight > 0) {
    viewportHeight.value = scrollWrapEl.value.clientHeight
  }
  window.addEventListener('pointerup', onPointerUp)
})

onBeforeUnmount(() => {
  if (searchTimer !== null) window.clearTimeout(searchTimer)
  if (scrollRaf) window.cancelAnimationFrame(scrollRaf)
  stopColResize()
  window.removeEventListener('pointerup', onPointerUp)
})
</script>

<template>
  <div
    ref="rootEl"
    class="fd-xl-preview"
    tabindex="0"
    @keydown="onRootKeydown"
    @copy="onRootCopy"
  >
    <!-- 顶部 Excel 工具栏 -->
    <div class="fd-xl-preview__toolbar">
      <div class="fd-xl-preview__toolbar-left">
        <FdInput
          v-model="searchInput"
          size="sm"
          clearable
          placeholder="全表搜索关键词…"
          class="fd-xl-preview__search"
        />
        <button
          v-if="sortRules.length > 0"
          type="button"
          class="fd-xl-preview__sort-pill"
          @click="clearSort"
        >
          已按 {{ sortRules.length }} 列排序 · 清除
        </button>
        <FdButton
          v-if="activeFilterCount > 0 || debouncedSearch"
          size="sm"
          variant="secondary"
          @click="resetFiltersAndSearch"
        >
          清除筛选
        </FdButton>
      </div>

      <div class="fd-xl-preview__toolbar-right">
        <div class="fd-xl-preview__zoom">
          <button
            type="button"
            class="fd-xl-preview__zoom-btn"
            title="缩小"
            @click="adjustZoom(-10)"
          >
            −
          </button>
          <span class="fd-xl-preview__zoom-val">{{ zoom }}%</span>
          <button
            type="button"
            class="fd-xl-preview__zoom-btn"
            title="放大"
            @click="adjustZoom(10)"
          >
            +
          </button>
        </div>
        <FdButton
          v-if="downloadOriginal"
          size="sm"
          variant="secondary"
          @click="downloadOriginal()"
        >
          下载原文件
        </FdButton>
        <FdButton
          v-if="!downloadOriginal || hasActiveFilterOrSort"
          size="sm"
          variant="secondary"
          :loading="exportingView"
          :disabled="visibleIndices.length === 0"
          @click="exportFilteredXlsx"
        >
          {{ hasActiveFilterOrSort ? '导出当前筛选 (.xlsx)' : '导出当前表 (.xlsx)' }}
        </FdButton>
      </div>
    </div>

    <!-- 虚拟滚动 Excel 主体 -->
    <div
      ref="scrollWrapEl"
      class="fd-xl-preview__scroll"
      @scroll="onScroll"
      @pointerup="onPointerUp"
    >
      <div
        v-if="columns.length === 0"
        class="fd-xl-preview__empty"
      >
        暂无数据
      </div>

      <table
        v-else
        class="fd-xl-preview__table"
        :style="{ width: `${totalTableWidth}px`, fontSize: `max(11px, calc(var(--fd-font-size-sm, 13px) * ${zoom / 100}))` }"
      >
        <colgroup>
          <col :style="{ width: `${ROW_NUM_WIDTH}px` }" />
          <col
            v-for="(_, colIdx) in columns"
            :key="colIdx"
            :style="{ width: `${colWidths[colIdx] || 130}px` }"
          />
        </colgroup>

        <thead>
          <!-- Excel 列标行：A, B, C... -->
          <tr class="fd-xl-preview__letters-row">
            <th
              class="fd-xl-preview__corner"
              title="全选当前视图 (Cmd/Ctrl + A)"
              @click="selectAllVisible"
            >
              ◢
            </th>
            <th
              v-for="(_, colIdx) in columns"
              :key="'let_' + colIdx"
              class="fd-xl-preview__letter-cell"
              :class="{
                'is-frozen': colIdx < frozenColCount,
                'is-frozen-edge': colIdx === frozenColCount - 1,
                'is-col-selected': isColSelected(colIdx)
              }"
              :style="frozenColStyle(colIdx)"
              @click="selectColumn(colIdx, $event)"
            >
              <span>{{ excelColLetter(colIdx) }}</span>
              <span
                class="fd-xl-preview__resizer"
                @pointerdown.stop.prevent="startColResize(colIdx, $event)"
              />
            </th>
          </tr>

          <!-- 字段名 + 排序 + 列筛选行 -->
          <tr class="fd-xl-preview__header-row">
            <th class="fd-xl-preview__rownum-head">#</th>
            <th
              v-for="(colName, colIdx) in columns"
              :key="'hdr_' + colIdx"
              class="fd-xl-preview__head-cell"
              :class="{
                'is-frozen': colIdx < frozenColCount,
                'is-frozen-edge': colIdx === frozenColCount - 1,
                'is-sorted': sortRules.some((rule) => rule.col === colIdx),
                'is-filtered': isColFiltered(colIdx)
              }"
              :style="frozenColStyle(colIdx)"
            >
              <div class="fd-xl-preview__head-inner">
                <button
                  type="button"
                  class="fd-xl-preview__head-title"
                  :title="`${colName}：点击排序，Shift+点击多列排序`"
                  @click="toggleSort(colIdx, $event)"
                >
                  <span class="fd-xl-preview__head-text">{{ colName }}</span>
                  <span class="fd-xl-preview__sort-icon">
                    {{ sortLabel(colIdx) }}
                  </span>
                </button>
                <button
                  type="button"
                  class="fd-xl-preview__pin-btn"
                  :class="{ 'is-active': colIdx < frozenColCount }"
                  :aria-pressed="colIdx < frozenColCount"
                  :aria-label="`冻结至「${colName}」 / 取消冻结`"
                  title="冻结至此列 / 取消冻结"
                  @click.stop="toggleFreeze(colIdx)"
                >
                  <Pin :size="12" aria-hidden="true" />
                </button>
                <button
                  type="button"
                  class="fd-xl-preview__filter-btn"
                  :class="{ 'is-active': isColFiltered(colIdx) }"
                  :title="`筛选「${colName}」`"
                  @click.stop="openFilterPopover(colIdx, $event)"
                >
                  ⏷
                </button>
              </div>
              <span
                class="fd-xl-preview__resizer"
                @pointerdown.stop.prevent="startColResize(colIdx, $event)"
              />
            </th>
          </tr>
        </thead>

        <tbody>
          <tr v-if="topSpacerHeight > 0" class="fd-xl-preview__spacer" aria-hidden="true">
            <td :colspan="columns.length + 1" :style="{ height: `${topSpacerHeight}px` }" />
          </tr>

          <tr
            v-for="item in renderedRows"
            :key="item.viewIdx"
            class="fd-xl-preview__data-row"
            :style="{ height: `${effectiveRowHeight}px` }"
          >
            <td
              class="fd-xl-preview__rownum"
              :class="{ 'is-row-selected': isRowSelected(item.viewIdx) }"
              @click="selectRow(item.viewIdx, $event)"
            >
              {{ item.viewIdx + 1 }}
            </td>
            <td
              v-for="(_, colIdx) in columns"
              :key="colIdx"
              class="fd-xl-preview__cell"
              :class="{
                'is-num': colTypes[colIdx] === 'number',
                'is-frozen': colIdx < frozenColCount,
                'is-frozen-edge': colIdx === frozenColCount - 1,
                'is-selected': isCellSelected(item.viewIdx, colIdx),
                'is-anchor': isAnchorCell(item.viewIdx, colIdx)
              }"
              :style="frozenColStyle(colIdx)"
              :title="formatCellText(item.row[colIdx])"
              @pointerdown.left="onCellPointerDown(item.viewIdx, colIdx, $event)"
              @pointerenter="onCellPointerEnter(item.viewIdx, colIdx)"
            >
              {{ formatCellText(item.row[colIdx]) }}
            </td>
          </tr>

          <tr v-if="bottomSpacerHeight > 0" class="fd-xl-preview__spacer" aria-hidden="true">
            <td :colspan="columns.length + 1" :style="{ height: `${bottomSpacerHeight}px` }" />
          </tr>

          <tr v-if="visibleIndices.length === 0">
            <td :colspan="columns.length + 1" class="fd-xl-preview__no-match">
              当前筛选条件下无匹配数据
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- 底部 Excel 状态栏（行数 + 框选实时聚合：计数/非空/求和/均值/最小/最大） -->
    <div class="fd-xl-preview__status">
      <div class="fd-xl-preview__status-left">
        <span>
          <slot v-if="visibleIndices.length === rows.length" name="row-count">
            共 <strong>{{ rows.length.toLocaleString() }}</strong> 行
          </slot>
          <template v-else>
            已筛选 <strong>{{ visibleIndices.length.toLocaleString() }}</strong> / {{ rows.length.toLocaleString() }} 行
          </template>
        </span>
        <span>· {{ columns.length }} 列</span>
        <span v-if="truncated">
          当前预览前 {{ rows.length.toLocaleString() }} / 完整 {{ totalRows.toLocaleString() }} 行
        </span>
        <span class="fd-xl-preview__status-tip">拖拽框选单元格可自动统计，Cmd/Ctrl+C 复制 TSV 粘贴到 Excel</span>
      </div>

      <div v-if="selectionStats" class="fd-xl-preview__status-right">
        <span>计数：<strong>{{ selectionStats.cellCount.toLocaleString() }}</strong></span>
        <span>非空：<strong>{{ selectionStats.nonEmpty.toLocaleString() }}</strong></span>
        <template v-if="selectionStats.numCount > 0">
          <span>求和：<strong>{{ formatAggNum(selectionStats.sum) }}</strong></span>
          <span>均值：<strong>{{ formatAggNum(selectionStats.avg) }}</strong></span>
          <span>最小：<strong>{{ formatAggNum(selectionStats.min) }}</strong></span>
          <span>最大：<strong>{{ formatAggNum(selectionStats.max) }}</strong></span>
        </template>
      </div>
    </div>

    <!-- 列头筛选面板跟随局部主题边界；全局宿主继续挂载到 body。 -->
    <Teleport :to="filterPortalTarget">
      <div
        v-if="filterPopover.open"
        class="fd-xl-filter-backdrop"
        @pointerdown.self="closeFilterPopover"
      >
        <div
          class="fd-xl-filter-pop"
          :style="{ top: `${filterPopover.top}px`, left: `${filterPopover.left}px` }"
          @pointerdown.stop
        >
          <div class="fd-xl-filter-pop__head">
            <span class="fd-xl-filter-pop__title">筛选：{{ columns[filterPopover.colIdx] }}</span>
            <span class="fd-xl-filter-pop__type">
              {{ colTypes[filterPopover.colIdx] === 'number' ? '数值列' : (colTypes[filterPopover.colIdx] === 'date' ? '日期列' : '文本列') }}
            </span>
          </div>

          <div class="fd-xl-filter-pop__quick-sort">
            <FdButton size="sm" @click="applyPopoverSort('asc')">升序 ▲</FdButton>
            <FdButton size="sm" @click="applyPopoverSort('desc')">降序 ▼</FdButton>
            <FdButton
              v-if="sortRules.some((rule) => rule.col === filterPopover.colIdx)"
              size="sm"
              variant="link"
              @click="applyPopoverSort('none')"
            >
              取消排序
            </FdButton>
          </div>

          <!-- 条件筛选 -->
          <div class="fd-xl-filter-pop__sec">
            <div class="fd-xl-filter-pop__label">文本条件</div>
            <div class="fd-xl-filter-pop__cond">
              <FdSelect
                v-model="popoverDraft.op"
                size="sm"
                :options="FILTER_OP_OPTIONS"
                style="width: 96px"
              />
              <FdInput
                v-if="popoverDraft.op !== 'empty' && popoverDraft.op !== 'not_empty'"
                v-model="popoverDraft.keyword"
                size="sm"
                clearable
                placeholder="输入筛选值…"
              />
            </div>
          </div>

          <!-- 数值 / 日期范围 -->
          <div v-if="colTypes[filterPopover.colIdx] !== 'text'" class="fd-xl-filter-pop__sec">
            <div class="fd-xl-filter-pop__label">
              {{ colTypes[filterPopover.colIdx] === 'number' ? '数值区间' : '日期区间' }}
            </div>
            <div class="fd-xl-filter-pop__range">
              <FdInput
                v-model="popoverDraft.min"
                size="sm"
                clearable
                :placeholder="colTypes[filterPopover.colIdx] === 'number' ? '最小值 (≥)' : '起始 (≥)'"
              />
              <span>~</span>
              <FdInput
                v-model="popoverDraft.max"
                size="sm"
                clearable
                :placeholder="colTypes[filterPopover.colIdx] === 'number' ? '最大值 (≤)' : '截止 (≤)'"
              />
            </div>
          </div>

          <!-- 去重值多选（Top 200 高频值） -->
          <div class="fd-xl-filter-pop__sec">
            <div class="fd-xl-filter-pop__val-head">
              <span class="fd-xl-filter-pop__label">
                按值勾选（{{ popoverValueSearch ? matchedPopoverValues.length : popoverDistinctValues.length }} 项{{ popoverDistinctTruncated ? '，展示高频前 200 项' : '' }}）
              </span>
              <div class="fd-xl-filter-pop__val-ops">
                <button type="button" @click="selectAllPopoverValues">全选</button>
                <button type="button" @click="clearPopoverValues">清空</button>
              </div>
            </div>
            <FdInput
              v-model="popoverValueSearch"
              size="sm"
              clearable
              placeholder="搜索候选项…"
              style="margin-bottom: 6px"
            />
            <div class="fd-xl-filter-pop__val-list">
              <label
                v-for="entry in matchedPopoverValues"
                :key="entry.value"
                class="fd-xl-filter-pop__val-item"
              >
                <input
                  type="checkbox"
                  :checked="popoverDraft.selectedValues === null || popoverDraft.selectedValues.has(entry.value)"
                  @change="togglePopoverValue(entry.value)"
                />
                <span class="fd-xl-filter-pop__val-text" :title="entry.label">{{ entry.label }}</span>
                <span class="fd-xl-filter-pop__val-cnt">{{ entry.count.toLocaleString() }}</span>
              </label>
            </div>
          </div>

          <div class="fd-xl-filter-pop__foot">
            <FdButton size="sm" @click="clearCurrentColFilter">清除本列</FdButton>
            <div class="fd-xl-filter-pop__foot-right">
              <FdButton size="sm" @click="closeFilterPopover">取消</FdButton>
              <FdButton size="sm" variant="primary" @click="applyCurrentColFilter">应用筛选</FdButton>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped src="./ExcelPreviewGrid.css"></style>
<style src="./ExcelPreviewGrid.popover.css"></style>
