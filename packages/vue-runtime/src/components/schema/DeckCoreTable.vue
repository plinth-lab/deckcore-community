<script setup lang="ts">
/**
 * The table stores large result sets by row key and renders only the viewport when virtualization
 * is enabled.  Column measurements are cached after the first mounted render to keep resize and
 * reorder operations from triggering repeated full-table layout work.
 */
import { useDeckCoreTableCellActions } from '../../composables/useDeckCoreTableCellActions'
import { useDeckCoreTableColumns } from '../../composables/useDeckCoreTableColumns'
import { useDeckCoreTableColumnOptions } from '../../composables/useDeckCoreTableColumnOptions'
import { useDeckCoreTableMedia } from '../../composables/useDeckCoreTableMedia'
import { useDeckCoreTableVirtualRendering } from '../../composables/useDeckCoreTableVirtualRendering'
import {
  cloneVNode,
  computed,
  defineComponent,
  h,
  nextTick,
  onActivated,
  onDeactivated,
  onMounted,
  onUnmounted,
  ref,
  watch,
  type PropType,
  type VNode
} from 'vue'
import { FdButton, FdDataGrid, FdPagination } from '../../ui'
import {
  Minus,
  Plus,
  RotateCcw,
  ZoomIn,
  ZoomOut
} from 'lucide-vue-next'
import DeckCoreDetailValue from './DeckCoreDetailValue.vue'
import DeckCoreJsonDiff from './DeckCoreJsonDiff.vue'
import DeckCoreWindowModal from '../layout/DeckCoreWindowModal.vue'
import { flowDeskToast } from '../../services/flowDeskAlert'
import type {
  FlowDeskColumn,
  FlowDeskCellActionPayload,
  FlowDeskEmptyState,
  FlowDeskPageSchema,
  DeckCoreTablePreferences
} from '../../schema/types'
import { actionColumnWidth, fillAvailableColumnWidth, ROW_ACTION_GAP } from '../../services/tableColumnWidth'
import {
  buildRangeChartMatrixFromSelection,
  createTableCellFormatCache,
  isEmptyDetailValue,
  isEmptyTagText,
  isMultiTagCell,
  shouldMapColumnOptions,
  rawCellValue,
  tagListItems,
  type FlowDeskTagSemanticType
} from '../../services/tableCellFormat'
import { computeExpandedCellPlacement, displayScalePercent, escapeCellSelectorValue, sortable } from '../../services/tableClipboardAndMenus'
import type { ReportSortRule } from '../../services/reportRowSort'
import { useTableMetricTooltip } from '../../composables/useTableMetricTooltip'
import { useTableRangeSelection } from '../../composables/useTableRangeSelection'
import { useTableColumnVisuals } from '../../composables/useTableColumnVisuals'
import { useTableTouchLongPress } from '../../composables/useTableTouchLongPress'
import type { RangeChartMatrix } from '../../services/rangeChartBuilder'
import { defineResilientAsyncComponent } from '../../services/resilientAsyncComponent'
import { OptionDataRuntime } from '../../runtime/options/OptionDataRuntime'
import { dataGridRowIdentity } from '../../runtime/grid/DataGridRowStore'
import {
  DEFAULT_DISPLAY_PREFERENCES,
  nextDisplayScale,
  PAGE_SCALES,
  TABLE_FONT_SCALES,
  type FlowDeskDisplayPreferences
} from '../../runtime/preferences/displayPreferences'
const TableV2FixedDir = { LEFT: 'left' as const, RIGHT: 'right' as const }
const TableV2SortOrder = { ASC: 'asc' as const, DESC: 'desc' as const }

const DeckCoreRangeChartDialog = defineResilientAsyncComponent(
  () => import('./DeckCoreRangeChartDialog.vue'),
  '选区图表分析'
)

const VIRTUAL_TABLE_ROW_THRESHOLD = 100
const VIRTUAL_TABLE_COLUMN_THRESHOLD = 20
const VIRTUAL_COMPOSITE_ROW_KEY = '__fd_composite_row_key'

defineOptions({ name: 'DeckCoreTable' })

const props = defineProps<{
  schema: FlowDeskPageSchema
  rows: Array<Record<string, unknown>>
  emptyState?: FlowDeskEmptyState
  pagination: {
    page: number
    pageSize: number
    total: number
    hasMore?: boolean
  }
  preferences?: DeckCoreTablePreferences
  orderedColumns?: FlowDeskColumn[]
  visibleColumnKeys?: string[]
  lockedColumnKeys?: string[]
  temporaryFreezeLeft?: number | null
  temporaryFreezeRight?: number | null
  displayPreferences?: FlowDeskDisplayPreferences
  loading?: boolean
  errorMessage?: string
  forceRegularTable?: boolean
  subjectCacheKey?: string
  optionDataRuntime?: OptionDataRuntime
}>()

const simplePagination = computed(() => props.schema.table.pagination.totalMode === 'none')
const tableRowKey = computed(() => (
  Array.isArray(props.schema.table.rowKey)
    ? (row: Record<string, unknown>) => dataGridRowIdentity(row, props.schema.table.rowKey) || ''
    : props.schema.table.rowKey
))
const virtualTableRowKey = computed(() => (
  Array.isArray(props.schema.table.rowKey) ? VIRTUAL_COMPOSITE_ROW_KEY : props.schema.table.rowKey
))
const normalizedPageSize = computed(() => {
  const n = Number(props.pagination.pageSize)
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 20
})
const normalizedPageSizes = computed(() => {
  const raw = Array.isArray(props.schema.table.pagination.pageSizes) && props.schema.table.pagination.pageSizes.length > 0
    ? props.schema.table.pagination.pageSizes
    : [
      10,
      20,
      50,
      100
    ]
  const nums = raw
    .map((v) => Number(v))
    .filter((v) => Number.isFinite(v) && v > 0)
    .map((v) => Math.trunc(v))
  const cur = normalizedPageSize.value
  if (!nums.includes(cur)) {
    nums.push(cur)
    nums.sort((a, b) => a - b)
  }
  return Array.from(new Set(nums))
})
const simplePaginationTotal = computed(() => (
  (props.pagination.page + (props.pagination.hasMore === true ? 1 : 0)) * normalizedPageSize.value
))
const paginationTotalLabel = computed(() => {
  if (props.loading && props.rows.length === 0) {
    return '加载中…'
  }
  if (props.errorMessage) {
    return '查询失败'
  }
  if (simplePagination.value) {
    if (props.rows.length === 0) {
      return '暂无结果'
    }
    return `本页 ${props.rows.length} 条${props.pagination.hasMore ? '（还有更多）' : ''}`
  }
  return ''
})

const emit = defineEmits<{
  (event: 'retry'): void
  (event: 'quick-filter', payload: { colKey: string; value: string }): void
  (event: 'sort-change', payload: { key: string; order: 'asc' | 'desc' | ''; rules?: ReportSortRule[] }): void
  (event: 'selection-change', rows: Array<Record<string, unknown>>): void
  (event: 'page-change', page: number): void
  (event: 'size-change', pageSize: number): void
  (event: 'row-action', actionKey: string, row: Record<string, unknown>): void
  (event: 'cell-action', payload: FlowDeskCellActionPayload): void
  (event: 'column-visible-keys-change', columnKeys: string[]): void
  (event: 'column-reorder', orderKeys: string[]): void
  (event: 'column-width-change', columnKey: string, width: number): void
  (event: 'column-widths-reset'): void
  (event: 'temporary-freeze-change', leftCount: number): void
  (event: 'temporary-freeze-right-change', rightCount: number): void
  (event: 'display-preferences-change', preferences: FlowDeskDisplayPreferences): void
  (event: 'row-edit-tab', actionKey: string, row: Record<string, unknown>): void
}>()

const tableRef = ref()
const virtualTableRef = ref<{
  scrollToLeft?: (scrollLeft: number) => void
  scrollToRow?: (index: number) => void
  getScrollElement?: () => HTMLElement | null
}>()
const tableFrameRef = ref<HTMLElement | null>(null)
const cellFormatCache = createTableCellFormatCache()

/** Keep keyboard-navigated cells inside the visible unpinned viewport, including virtualized rows. */
function scrollSelectedCellIntoView(coord: { rowIndex: number; colIndex: number; colKey: string }) {
  const root = tableFrameRef.value
  const scrollEl = virtualTableRef.value?.getScrollElement?.()
  if (!root || !scrollEl) {
    syncExpandedCellPopover()
    return
  }
  const adjustViewportToCell = () => {
    const cellEl = root.querySelector<HTMLElement>(
      `.fd-cell[data-fd-row-index="${coord.rowIndex}"][data-fd-column-key="${escapeCellSelectorValue(coord.colKey)}"]`
    )
    const hostCell = cellEl?.closest<HTMLElement>('.fd-dg__cell') || cellEl
    if (!hostCell) {
      return false
    }
    const scrollRect = scrollEl.getBoundingClientRect()
    const headerEl = scrollEl.querySelector<HTMLElement>('.fd-dg__header')
    const fixedRowsEl = scrollEl.querySelector<HTMLElement>('.fd-dg__fixed-rows')
    const topInset = (headerEl?.offsetHeight || virtualHeaderHeight.value) + (fixedRowsEl?.offsetHeight || 0)
    const cellRect = hostCell.getBoundingClientRect()
    if (coord.rowIndex >= virtualFixedRowCount.value) {
      const visibleTop = scrollRect.top + topInset
      const visibleBottom = scrollRect.bottom
      if (cellRect.top < visibleTop) {
        scrollEl.scrollTop = Math.max(0, scrollEl.scrollTop - (visibleTop - cellRect.top))
      } else if (cellRect.bottom > visibleBottom) {
        scrollEl.scrollTop += cellRect.bottom - visibleBottom
      }
    }
    const col = visibleColumnMap.value.get(coord.colKey)
    const colPinned = col ? columns.columnFixed(col, coord.colIndex) : false
    if (!colPinned) {
      let leftPinned = 0
      let rightPinned = 0
      columns.renderedColumns.value.forEach((item, idx) => {
        const pin = columns.columnFixed(item, idx)
        const w = columnWidth(item)
        if (pin === 'left') leftPinned += w
        else if (pin === 'right') rightPinned += w
      })
      const visibleLeft = scrollRect.left + leftPinned
      const visibleRight = scrollRect.right - rightPinned
      if (cellRect.left < visibleLeft) {
        scrollEl.scrollLeft = Math.max(0, scrollEl.scrollLeft - (visibleLeft - cellRect.left))
      } else if (cellRect.right > visibleRight) {
        scrollEl.scrollLeft += cellRect.right - visibleRight
      }
    }
    rangeSelection.syncDomHighlight()
    syncExpandedCellPopover()
    return true
  }

  if (adjustViewportToCell()) {
    return
  }
  if (coord.rowIndex >= virtualFixedRowCount.value) {
    virtualTableRef.value?.scrollToRow?.(coord.rowIndex - virtualFixedRowCount.value)
  }
  if (typeof window !== 'undefined') {
    window.requestAnimationFrame(() => {
      adjustViewportToCell()
    })
  }
}

const rangeSelection = useTableRangeSelection({
  frameRef: tableFrameRef,
  orderedColumnKeys: () => visibleColumnKeysList.value,
  rowCount: () => props.rows.length,
  isSummaryRow: (rowIndex: number) => props.rows[rowIndex]?.__fd_report_row_id === '__sum',
  isSelectableColumn: (colKey: string) => visibleColumnMap.value.get(colKey)?.type !== 'actions',
  cellText: (rowIndex: number, colKey: string) => {
    const row = props.rows[rowIndex]
    const col = visibleColumnMap.value.get(colKey)
    if (!row || !col) return ''
    if (col.type === 'multiline') {
      return metricRows(row, col).map((line) => line.displayValue).join('\n')
    }
    return plainCellText(row, col)
  },
  onCopied: (count) => {
    flowDeskToast.success(count > 1 ? `已复制 ${count} 个单元格（TSV 格式，可直接粘贴到 Excel）` : '已复制到剪贴板', 1000)
  },
  onSummaryCopied: () => {
    flowDeskToast.success('已复制选区统计', 1000)
  },
  onScrollSync: () => {
    syncExpandedCellPopover()
  },
  onFocusMove: (coord) => {
    scrollSelectedCellIntoView(coord)
  }
})

const columnVisuals = useTableColumnVisuals({ rows: () => props.rows })
const filterableColumnKeySet = computed(() => new Set(
  (props.schema.filters || []).map((item) => item.key).filter(Boolean)
))
const rangeStatusBarEnabled = computed(() => {
  const explicit = (props.schema.features as Record<string, unknown> | undefined)?.rangeStatusBar
  if (explicit === true) return true
  if (explicit === false) return false
  // 功能表格默认关闭底部选区统计浮条，数据/报表表格默认开启
  return props.schema.table.kind !== 'functional'
})

const quickFilterCell = computed(() => {
  const cell = rangeSelection.singleSelectedCell.value
  if (!cell?.text.trim()) return null
  if (!filterableColumnKeySet.value.has(cell.colKey)) return null
  const row = props.rows[cell.rowIndex]
  if (!row || row.__fd_report_row_id === '__sum') return null
  const raw = row[cell.colKey]
  const rawValue = (typeof raw === 'string' && raw.trim())
    ? raw.trim()
    : (typeof raw === 'number' && Number.isFinite(raw))
      ? String(raw)
      : cell.text.trim()
  return {
    ...cell,
    rawValue
  }
})

const expandedCell = ref<{
  visible: boolean
  text: string
  left: number
  top: number | null
  bottom: number | null
  minWidth: number
  maxWidth: number
  minHeight: number
  maxHeight: number
}>({
  visible: false,
  text: '',
  left: 0,
  top: 0,
  bottom: null,
  minWidth: 160,
  maxWidth: 560,
  minHeight: 32,
  maxHeight: 260
})

const expandedCellStyle = computed(() => ({
  left: `${expandedCell.value.left}px`,
  ...(expandedCell.value.bottom !== null
    ? { top: 'auto', bottom: `${expandedCell.value.bottom}px` }
    : { top: `${expandedCell.value.top ?? 0}px`, bottom: 'auto' }),
  minWidth: `${expandedCell.value.minWidth}px`,
  maxWidth: `${expandedCell.value.maxWidth}px`,
  minHeight: `${expandedCell.value.minHeight}px`,
  maxHeight: `${expandedCell.value.maxHeight}px`
}))

function handleExpandedCellOutsideClick(event: MouseEvent) {
  if (!expandedCell.value.visible) return
  const target = event.target as HTMLElement | null
  if (!target) {
    hideExpandedCellPopover()
    return
  }
  if (target.closest('.fd-cell-expand-popover')) return
  if (tableFrameRef.value && tableFrameRef.value.contains(target)) return
  hideExpandedCellPopover()
}

function hideExpandedCellPopover() {
  if (expandedCell.value.visible) {
    expandedCell.value.visible = false
  }
}

function syncExpandedCellPopover() {
  const b = rangeSelection.bounds.value
  const root = tableFrameRef.value
  if (
    !tableActive.value
    || !b
    || !root
    || rangeSelection.isDragging.value
    || b.minRow !== b.maxRow
    || b.minCol !== b.maxCol
    || cellDetail.value.visible
    || mediaPreview.value.visible
  ) {
    hideExpandedCellPopover()
    return
  }
  const colKey = visibleColumnKeysList.value[b.minCol]
  const row = props.rows[b.minRow]
  const col = colKey ? visibleColumnMap.value.get(colKey) : undefined
  if (
    !colKey
    || !row
    || !col
    || col.type === 'actions'
    || col.type === 'detail'
    || col.type === 'media'
    || col.type === 'image'
    || col.type === 'email_tags'
  ) {
    hideExpandedCellPopover()
    return
  }
  const cellEl = root.querySelector<HTMLElement>(
    `.fd-cell[data-fd-row-index="${b.minRow}"][data-fd-column-key="${escapeCellSelectorValue(colKey)}"]`
  )
  if (!cellEl) {
    hideExpandedCellPopover()
    return
  }
  const fullText = col.type === 'multiline'
    ? metricRows(row, col).map((line) => line.displayValue).join('\n')
    : plainCellText(row, col)
  const trimmed = fullText.trim()
  if (!trimmed || trimmed === '-') {
    hideExpandedCellPopover()
    return
  }
  const textEl = cellEl.querySelector<HTMLElement>('.fd-cell-text, .fd-table-link') || cellEl
  const hasMultipleLines = fullText.includes('\n')
  const childOverflows = Array.from(
    cellEl.querySelectorAll<HTMLElement>('.fd-cell-text, .fd-table-link, .fd-tag-list, .fd-metric-cell__row, .fd-metric-cell__value, .fd-html-cell, .fd-multiline-line')
  ).some((el) => el.scrollWidth > el.clientWidth + 2 || el.scrollHeight > el.clientHeight + 2)
  const isTruncated = textEl.scrollWidth > textEl.clientWidth + 2
    || textEl.scrollHeight > textEl.clientHeight + 2
    || cellEl.scrollWidth > cellEl.clientWidth + 2
    || cellEl.scrollHeight > cellEl.clientHeight + 2
    || childOverflows
    || (col.type !== 'multiline' && hasMultipleLines)
  if (!isTruncated) {
    hideExpandedCellPopover()
    return
  }
  const hostCell = cellEl.closest<HTMLElement>('.fd-dg__cell') || cellEl
  const hostRect = hostCell.getBoundingClientRect()
  const frameRect = root.getBoundingClientRect()
  const headerRect = root.querySelector<HTMLElement>('.fd-dg__header')?.getBoundingClientRect()
  const bodyTop = headerRect ? headerRect.bottom : frameRect.top
  if (
    hostRect.width <= 0
    || hostRect.height <= 0
    || hostRect.bottom <= bodyTop + 2
    || hostRect.top >= frameRect.bottom - 2
    || hostRect.right <= frameRect.left + 2
    || hostRect.left >= frameRect.right - 2
  ) {
    hideExpandedCellPopover()
    return
  }

  const placement = computeExpandedCellPlacement(
    hostRect,
    window.innerWidth || 1280,
    window.innerHeight || 800
  )

  expandedCell.value = {
    visible: true,
    text: fullText,
    ...placement
  }
}

function copyExpandedCellText() {
  if (!expandedCell.value.text) return
  void copyText(expandedCell.value.text)
}
const rangeChartMounted = ref(false)
const rangeChartVisible = ref(false)
const rangeChartMatrix = ref<RangeChartMatrix>({ headers: [], rowLabels: [], cells: [] })

function openRangeChart() {
  const b = rangeSelection.bounds.value
  if (!b) return
  const matrix = buildRangeChartMatrixFromSelection(
    props.rows,
    visibleColumns.value,
    b,
    columnOptionLabelMaps.value,
    cellFormatCache
  )
  if (!matrix) return
  rangeChartMatrix.value = matrix
  rangeChartMounted.value = true
  rangeChartVisible.value = true
}

const fixedBoundaryVisibility = ref({ left: false, right: false })

const resizeObserver = ref<ResizeObserver | null>(null)
const {
  metricTooltip,
  hasActiveMetricTooltip,
  scheduleMetricTooltip,
  scheduleMetricTooltipOn,
  handleTableMetricMouseOver,
  handleTableMetricMouseOut,
  hideMetricTooltip
} = useTableMetricTooltip({
  estimateTextWidth: (value) => estimateTextWidth(value)
})
const {
  scheduleTouchLongPress,
  handleTouchLongPressMove,
  cancelTouchLongPress,
  suppressTouchLongPressClick
} = useTableTouchLongPress()
let globalListenersBound = false
const virtualViewport = ref({ width: 1200, height: 400 })
const virtualSortBy = ref<{ key: string; order: 'asc' | 'desc' }>({ key: '', order: TableV2SortOrder.ASC })
const sortRules = ref<ReportSortRule[]>([])

let activationSyncRaf = 0
let hasSyncedFixedBoundary = false
let scrollBoundaryRaf = 0
let pendingScrollBoundaryTarget: HTMLElement | null = null
const lastObservedScrollLeft = new WeakMap<HTMLElement, number>()

const headerMenu = ref({
  visible: false,
  x: 0,
  y: 0,
  columnKey: '',
  title: '',
  infoText: '',
  canFreeze: false,
  canUnfreeze: false,
  canFreezeRight: false,
  canUnfreezeRight: false,
  nextFreezeLeft: 0,
  nextFreezeRight: 0
})

const tableActive = ref(true)
const cellDetail = ref({
  visible: false,
  title: '',
  columnKey: '',
  data: undefined as unknown,
  detailMode: 'auto' as 'auto' | 'json' | 'diff',
  before: undefined as unknown,
  after: undefined as unknown
})
const mediaPreview = ref({
  visible: false,
  title: '',
  video: '',
  image: '',
  detailUrl: '',
  needManageId: '',
  width: 0,
  height: 0,
  duration: 0,
  size: 0,
  columnKey: '',
  columnTitle: '',
  rowIndex: -1
})

watch(
  () => [
    rangeSelection.bounds.value?.minRow,
    rangeSelection.bounds.value?.maxRow,
    rangeSelection.bounds.value?.minCol,
    rangeSelection.bounds.value?.maxCol,
    rangeSelection.isDragging.value,
    props.rows,
    cellDetail.value.visible,
    mediaPreview.value.visible
  ],
  () => {
    void nextTick(() => {
      syncExpandedCellPopover()
    })
  }
)

const tableFontScale = computed(() => props.displayPreferences?.tableFontScale || DEFAULT_DISPLAY_PREFERENCES.tableFontScale)
const pageScale = computed(() => props.displayPreferences?.pageScale || DEFAULT_DISPLAY_PREFERENCES.pageScale)
const tablePanelStyle = computed(() => ({
  '--fd-table-font-scale': String(tableFontScale.value),
  '--fd-table-font-size': `${Math.round(13 * tableFontScale.value)}px`,
  '--fd-table-line-height': `${Math.round(24 * tableFontScale.value)}px`,
  '--fd-row-action-gap': `${ROW_ACTION_GAP}px`
}))

const multilineEnabled = computed(() => props.schema.table.layout?.multiline?.enabled === true)

const resolvedColumnWidths = computed(() => {
  // fillAvailableColumnWidth preserves each column's intrinsic width and does not depend on
  // viewport width; avoid reading virtualViewport.width here so container resizes never rebuild virtualColumns.
  return fillAvailableColumnWidth(visibleColumns.value.map((column) => {
    const liveWidth = liveColumnWidths.value[column.key]
    return {
      key: column.key,
      width: intrinsicColumnWidth(column),
      flexible: column.type !== 'actions'
        && !(Number.isFinite(liveWidth) && liveWidth > 0)
    }
  }), 0)
})

/**
 * Memoized cell/header wrappers for Element Plus `el-table-v2`.
 *
 * `el-table-v2` updates a reactive `scrollLeft` ref on every horizontal scroll tick, which
 * re-runs `TableV2Row` and functional `TableV2Cell` across all 60+ columns. Wrapping read-only
 * data cells and headers in lightweight stateful components lets Vue's `shouldUpdateComponent`
 * bail out in O(1) when `(row, column, rowIndex, revision)` are unchanged, eliminating per-frame
 * VNode allocation, `patchStyle` mutations, and Style Recalculations during horizontal scrolling.
 */
const FlowDeskVirtualCell = defineComponent({
  name: 'FlowDeskVirtualCell',
  props: {
    row: { type: Object as PropType<Record<string, unknown>>, required: true },
    column: { type: Object as PropType<FlowDeskColumn>, required: true },
    rowIndex: { type: Number, required: true },
    revision: { type: String, required: true },
    renderCell: {
      type: Function as PropType<(row: Record<string, unknown>, column: FlowDeskColumn, rowIndex: number) => VNode>,
      required: true
    }
  },
  setup(cellProps) {
    return () => {
      void cellProps.revision
      return cellProps.renderCell(cellProps.row, cellProps.column, cellProps.rowIndex)
    }
  }
})

const FlowDeskVirtualHeaderCell = defineComponent({
  name: 'FlowDeskVirtualHeaderCell',
  props: {
    column: { type: Object as PropType<FlowDeskColumn>, required: true },
    columnIndex: { type: Number, required: true },
    revision: { type: String, required: true },
    renderHeader: {
      type: Function as PropType<(column: FlowDeskColumn, columnIndex: number) => VNode>,
      required: true
    }
  },
  setup(headerProps) {
    return () => {
      void headerProps.revision
      return headerProps.renderHeader(headerProps.column, headerProps.columnIndex)
    }
  }
})

const metricColorStyleCache = new Map<string, { color: string }>()
function metricLineColorStyle(color?: string): { color: string } | undefined {
  if (!color) {
    return undefined
  }
  let style = metricColorStyleCache.get(color)
  if (!style) {
    style = Object.freeze({ color })
    metricColorStyleCache.set(color, style)
  }
  return style
}

const staticVirtualCellKey = computed(() => {
  const labelMapKeys = Object.keys(columnOptionLabelMaps.value).length
  return `${cellCopyEnabled.value ? 1 : 0}:${cellContextMenuEnabled.value ? 1 : 0}:${virtualFixedRowCount.value}:${labelMapKeys}`
})

function virtualCellRevision(column: FlowDeskColumn): string {
  const base = staticVirtualCellKey.value
  if (column.type === 'tag' && !column.cellAction) {
    return `${base}:t:${isTagColumnExpanded(column.key) ? 1 : 0}`
  }
  if (column.type === 'media' || column.type === 'image') {
    return `${base}:m:${mediaScrolling.value ? 1 : 0}:${rapidMediaScrolling.value ? 1 : 0}:${videoFallbackSettling.value ? 1 : 0}:${tableActive.value ? 1 : 0}:${videoThumbRevision.value}:${failedMediaThumbUrls.value.size}`
  }
  return base
}

const detailDialogAppendTarget = computed(() => {
  // The schema page can scroll on narrow screens; its content host remains fixed.
  return tableFrameRef.value?.closest('.fd-admin__content')
    || tableFrameRef.value?.closest('.fd-schema-page')
    || tableFrameRef.value?.parentElement
    || undefined
})
const cellCopyEnabled = computed(() => props.schema.table.cell?.copyEnabled !== false)
const cellContextMenuEnabled = computed(() => props.schema.table.cell?.contextMenu !== false && props.schema.table.cell?.copyEnabled !== false)

// Render callbacks read sibling capabilities lazily after setup has initialized them.
const virtualRendering = useDeckCoreTableVirtualRendering({
  props,
  VIRTUAL_TABLE_ROW_THRESHOLD,
  VIRTUAL_TABLE_COLUMN_THRESHOLD,
  multilineEnabled,
  tableFontScale,
  virtualSortBy,
  sortRules,
  columnWidth,
  virtualTableRowKey,
  TableV2FixedDir,
  FlowDeskVirtualHeaderCell,
  FlowDeskVirtualCell,
  virtualCellRevision,
  VIRTUAL_COMPOSITE_ROW_KEY,
  emit,
  TableV2SortOrder,
  intrinsicColumnWidth,
  suppressTouchLongPressClick,
  cellCopyEnabled,
  cellContextMenuEnabled,
  tagMaxVisible,
  isEmptyDetailValue: (row, column) => isEmptyDetailValue(row, column),
  isEmptyTagText,
  renderVirtualVideoThumb: (videoUrl) => renderVirtualVideoThumb(videoUrl),
  renderLiteTagVNode,
  metricLineColorStyle,
  tableRef,
  get columns() {
    return columns
  },
  get cellActions() {
    return cellActions
  },
  get columnOptions() {
    return columnOptions
  },
  get media() {
    return media
  }
})
const {
  hasDynamicRowHeight,
  virtualFixedRowCount,
  isTagColumnExpanded,
  virtualTableEnabled,
  virtualSelectedKeys,
  virtualRowKey,
  emitVirtualSelection,
  virtualRowHeight,
  virtualHeaderHeight,
  virtualFixedRows,
  virtualBodyRows,
  virtualColumns: baseVirtualColumns,
  removeSortRule,
  clearSortRules
} = virtualRendering

const activeSortChips = computed(() => {
  return sortRules.value.map((rule, index) => {
    const col = visibleColumnMap.value.get(rule.key)
      || props.schema.table.columns.find((item) => item.key === rule.key)
    return {
      index: index + 1,
      key: rule.key,
      order: rule.order,
      title: col?.title || rule.key
    }
  })
})

// Decorate the existing renderer so interactive and memoized cells share one treatment.
// cloneVNode merges style props without replacing the renderer's events or DOM structure.
const virtualColumns = computed(() => baseVirtualColumns.value.map((column) => ({
  ...column,
  cellRenderer: (cell: { rowData: Record<string, unknown>; rowIndex: number }) => {
    const vnode = column.cellRenderer(cell)
    const style = columnVisuals.getCellVisualStyle(
      column.key,
      rawCellValue(cell.rowData, column.key),
      cell.rowData.__fd_report_row_id === '__sum'
    )
    return Object.keys(style).length ? cloneVNode(vnode, { style }) : vnode
  }
})))

const columns = useDeckCoreTableColumns({
  props,
  emit,
  tableFrameRef,
  columnWidth,
  syncTableLayout,
  fixedBoundaryVisibility,
  autoColumnWidth,
  syncFixedBoundaryVisibility,
  headerMenu,
  virtualRendering,
  get columnOptions() {
    return columnOptions
  }
})
const {
  visibleColumnKeysList,
  visibleColumnMap,
  visibleColumns,
  liveColumnWidths,
  localResizedColumnKeys,
  scheduleInitialAutoColumnWidths,
  patchResizeHandles,
  handleResizePointerMove,
  handleResizePointerUp,
  resetColumnResize,
  autoMeasuredColumnWidths,
  capAutoColumnWidth,
  estimatedColumnWidthCache,
  estimateTextWidth,
  activeFreezeLeft,
  activeFreezeRight,
  resizeGuideRef,
  rightFixedScrollSpacerWidth,
  fixedBoundaryClassName,
  resetColumnOrder,
  resetColumnWidths,
  applyTemporaryFreeze,
  applyTemporaryFreezeRight,
  clearAllFreeze
} = columns

const columnOptions = useDeckCoreTableColumnOptions({
  props,
  syncTableLayout,
  cellFormatCache,
  columns
})
const {
  metricRows,
  plainCellText,
  columnOptionLabelMaps,
  optionStore,
  optionSubjectKey,
  remoteColumnOptions,
  pendingColumnOptionApis,
  loadVisibleColumnOptions,
  cellActionOptions,
  mediaCell
} = columnOptions

const cellActions = useDeckCoreTableCellActions({
  props,
  tableFrameRef,
  emit,
  headerMenu,
  cellDetail,
  cellContextMenuEnabled,
  suppressTouchLongPressClick,
  cellCopyEnabled,
  scheduleTouchLongPress,
  columnOptions,
  columns
})
const {
  copyText,
  closeFloatingMenus,
  handleCellContextMenu,
  handleCellLongPress,
  handleCellClickCapture,
  visibleRowActionKeys,
  inlineRowActionLimit,
  actionLabel,
  copyMenu,
  rowActionMenu,
  emitRowEditTab
} = cellActions

const media = useDeckCoreTableMedia({
  tableActive,
  mediaPreview,
  props,
  cellFormatCache,
  virtualRendering
})
const {
  mediaScrolling,
  rapidMediaScrolling,
  videoFallbackSettling,
  videoThumbRevision,
  failedMediaThumbUrls,
  noteRapidMediaScroll,
  renderVirtualVideoThumb,
  stepMediaPreview,
  mediaPreviewItems,
  mediaPreviewPosition,
  mediaPreviewMetaBadges,
  handleMediaPreviewVideoMeta,
  handleMediaPreviewImageLoad,
  canStepMediaPreview,
  resetMediaScrolling,
  disposeMediaThumbnails
} = media

watch(
  () => props.preferences?.columns?.widths,
  () => {
    liveColumnWidths.value = {
      ...props.preferences?.columns?.widths
    }
  },
  { immediate: true, deep: true }
)

watch(
  [
    () => visibleColumns.value.map((column) => `${column.key}:${columnWidth(column)}:${column.fixed || ''}`).join('|'),
    () => virtualTableEnabled.value
  ],
  () => {
    nextTick(() => {
      if (virtualTableEnabled.value) {
        syncFixedBoundaryVisibility()
        return
      }
      syncTableLayout()
    })
  }
)

// Ordinary option snapshots use the plain subject plus a revision-qualified source
// key. Dispose that subject on standalone table switches as well as session caches.
watch(
  () => String(props.subjectCacheKey || 'anonymous'),
  (_nextSubject, previousSubject) => {
    optionStore.resetSubject(previousSubject)
    columnVisuals.clearAllVisuals()
  }
)

watch(
  () => optionSubjectKey(),
  (_nextSubject, previousSubject) => {
    optionStore.resetSubject(previousSubject)
    remoteColumnOptions.value = {}
    pendingColumnOptionApis.clear()
  }
)

watch(
  () => visibleColumns.value
    .filter((column) => (shouldMapColumnOptions(column) || column.cellAction?.type === 'select') && Boolean(column.optionsApi || column.cellAction?.optionsApi))
    .map((column) => `${column.key}:${column.optionsApi || column.cellAction?.optionsApi || ''}`)
    .concat(optionSubjectKey())
    .join('|'),
  () => {
    loadVisibleColumnOptions()
  },
  { immediate: true }
)

watch(
  [
    () => props.loading,
    () => visibleColumns.value.map((column) => column.key).sort().join('|'),
    () => props.rows.length > 0
  ],
  () => {
    scheduleInitialAutoColumnWidths()
  },
  { immediate: true }
)

watch(
  () => props.rows,
  (rows) => {
    if (!virtualSelectedKeys.value.size) {
      return
    }
    const available = new Set(rows.map(virtualRowKey))
    const next = new Set(Array.from(virtualSelectedKeys.value).filter((key) => available.has(key)))
    if (next.size !== virtualSelectedKeys.value.size) {
      virtualSelectedKeys.value = next
      emitVirtualSelection()
    }
  }
)

let emptyTableWheelTarget: HTMLElement | null = null

/**
 * Only attach the non-passive wheel interceptor when the table has 0 rows (empty header scroll).
 * Keeping non-passive wheel listeners detached when rows exist lets Chrome scroll on the compositor thread.
 */
function syncEmptyTableWheelListener() {
  const frame = tableFrameRef.value
  const shouldBind = Boolean(frame && tableActive.value && props.rows.length === 0)
  if (emptyTableWheelTarget && (!shouldBind || emptyTableWheelTarget !== frame)) {
    emptyTableWheelTarget.removeEventListener('wheel', handleTableWheel, true)
    emptyTableWheelTarget = null
  }
  if (shouldBind && frame && emptyTableWheelTarget !== frame) {
    frame.addEventListener('wheel', handleTableWheel, { capture: true, passive: false })
    emptyTableWheelTarget = frame
  }
}

watch(
  () => props.rows.length === 0 && tableActive.value,
  () => {
    syncEmptyTableWheelListener()
  }
)

onMounted(() => {
  bindTableGlobalListeners()
  syncEmptyTableWheelListener()
  updateVirtualViewport()
  if (!virtualTableEnabled.value) {
    patchResizeHandles()
    nextTick(syncTableLayout)
  }
  scheduleInitialAutoColumnWidths()
  nextTick(syncFixedBoundaryVisibility)
  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver.value = new ResizeObserver(() => {
      if (!tableActive.value) {
        return
      }
      scheduleViewportActivationSync(false)
    })
    if (tableFrameRef.value) {
      resizeObserver.value.observe(tableFrameRef.value)
    }
  }
})

onActivated(() => {
  tableActive.value = true
  bindTableGlobalListeners()
  syncEmptyTableWheelListener()
  if (tableFrameRef.value) {
    resizeObserver.value?.observe(tableFrameRef.value)
  }
  scheduleViewportActivationSync(false)
})

onDeactivated(() => {
  tableActive.value = false
  cellDetail.value.visible = false
  mediaPreview.value.visible = false
  deactivateTableInteractions()
})

onUnmounted(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', handleMediaPreviewKeydown, true)
  }
  disposeMediaThumbnails()
  optionStore.dispose()
  deactivateTableInteractions()
})

function bindTableGlobalListeners() {
  if (globalListenersBound) {
    return
  }
  document.addEventListener('click', closeFloatingMenus)
  document.addEventListener('mousedown', handleExpandedCellOutsideClick)
  window.addEventListener('resize', syncExpandedCellPopover)
  document.addEventListener('mousemove', handleResizePointerMove, true)
  document.addEventListener('mouseup', handleResizePointerUp, true)
  document.addEventListener('pointermove', handleTouchLongPressMove, true)
  document.addEventListener('pointerup', cancelTouchLongPress, true)
  document.addEventListener('pointercancel', cancelTouchLongPress, true)
  globalListenersBound = true
}

function deactivateTableInteractions() {
  hideMetricTooltip()
  hideExpandedCellPopover()
  if (emptyTableWheelTarget) {
    emptyTableWheelTarget.removeEventListener('wheel', handleTableWheel, true)
    emptyTableWheelTarget = null
  }
  if (globalListenersBound) {
    document.removeEventListener('click', closeFloatingMenus)
    document.removeEventListener('mousedown', handleExpandedCellOutsideClick)
    window.removeEventListener('resize', syncExpandedCellPopover)
    document.removeEventListener('mousemove', handleResizePointerMove, true)
    document.removeEventListener('mouseup', handleResizePointerUp, true)
    document.removeEventListener('pointermove', handleTouchLongPressMove, true)
    document.removeEventListener('pointerup', cancelTouchLongPress, true)
    document.removeEventListener('pointercancel', cancelTouchLongPress, true)
    globalListenersBound = false
  }
  resizeObserver.value?.disconnect()
  if (activationSyncRaf) {
    window.cancelAnimationFrame(activationSyncRaf)
    activationSyncRaf = 0
  }
  if (scrollBoundaryRaf) {
    window.cancelAnimationFrame(scrollBoundaryRaf)
    scrollBoundaryRaf = 0
  }
  pendingScrollBoundaryTarget = null
  resetMediaScrolling()
  resetColumnResize()
  cancelTouchLongPress()
}

function syncTableLayout() {
  if (virtualTableEnabled.value) {
    return
  }
  tableRef.value?.doLayout?.()
  patchResizeHandles()
  nextTick(syncFixedBoundaryVisibility)
}

function resolveVirtualEventCell(event: Event): { row: Record<string, unknown>; column: FlowDeskColumn } | null {
  if (!virtualTableEnabled.value) {
    return null
  }
  const target = event.target
  if (!(target instanceof Element)) {
    return null
  }
  if (target.closest('.fd-table-header-cell')) {
    return null
  }
  const cell = target.closest<HTMLElement>('.fd-cell[data-fd-column-key][data-fd-row-index]')
  if (!cell) {
    return null
  }
  const colKey = cell.dataset.fdColumnKey || ''
  const rowIndex = Number(cell.dataset.fdRowIndex)
  if (!colKey || !Number.isInteger(rowIndex) || rowIndex < 0) {
    return null
  }
  const row = props.rows[rowIndex]
  const column = visibleColumnMap.value.get(colKey)
  if (!row || !column) {
    return null
  }
  return { row, column }
}

function handleVirtualFrameContextMenu(event: MouseEvent) {
  if (!cellContextMenuEnabled.value) {
    return
  }
  const resolved = resolveVirtualEventCell(event)
  if (!resolved) {
    return
  }
  handleCellContextMenu(event, resolved.row, resolved.column)
}

function handleVirtualFramePointerDown(event: PointerEvent) {
  if (!cellContextMenuEnabled.value || event.pointerType === 'mouse') {
    return
  }
  const resolved = resolveVirtualEventCell(event)
  if (!resolved) {
    return
  }
  handleCellLongPress(event, resolved.row, resolved.column)
}

function handleVirtualFrameClickCapture(event: MouseEvent) {
  if (!virtualTableEnabled.value || !cellContextMenuEnabled.value) {
    return
  }
  handleCellClickCapture(event)
}

function handleTableScroll(event: Event) {
  if (hasActiveMetricTooltip()) {
    hideMetricTooltip()
  }
  noteRapidMediaScroll()
  const target = event.target
  if (!(target instanceof HTMLElement)) {
    return
  }
  // Skip layout reads (scrollWidth/clientWidth) on pure vertical scrolling to avoid forced synchronous reflow.
  const currentScrollLeft = target.scrollLeft
  const previousScrollLeft = lastObservedScrollLeft.get(target)
  if (target !== tableFrameRef.value && previousScrollLeft !== undefined && previousScrollLeft === currentScrollLeft) {
    return
  }
  lastObservedScrollLeft.set(target, currentScrollLeft)
  pendingScrollBoundaryTarget = target
  if (scrollBoundaryRaf) {
    return
  }
  scrollBoundaryRaf = window.requestAnimationFrame(() => {
    scrollBoundaryRaf = 0
    const element = pendingScrollBoundaryTarget
    pendingScrollBoundaryTarget = null
    if (!element || !element.isConnected) {
      return
    }
    const maxScrollLeft = Math.max(0, element.scrollWidth - element.clientWidth)
    if (element !== tableFrameRef.value && maxScrollLeft <= 1 && element.scrollLeft <= 1) {
      return
    }
    applyFixedBoundaryVisibility(element)
  })
}

function handleTableWheel(event: WheelEvent) {
  if (props.rows.length > 0) {
    return
  }
  const deltaX = Math.abs(event.deltaX) > 0
    ? event.deltaX
    : (event.shiftKey && Math.abs(event.deltaY) > 0 ? event.deltaY : 0)
  if (!deltaX) {
    return
  }
  const root = tableFrameRef.value
  if (!root) {
    return
  }
  const bodyWrap = root.querySelector<HTMLElement>('.fd-dg__scroll')
  if (!bodyWrap) {
    return
  }
  const maxScrollLeft = Math.max(0, bodyWrap.scrollWidth - bodyWrap.clientWidth)
  if (maxScrollLeft <= 1) {
    return
  }
  const next = Math.max(0, Math.min(maxScrollLeft, bodyWrap.scrollLeft + deltaX))
  event.preventDefault()
  bodyWrap.scrollLeft = next
  applyFixedBoundaryVisibility(bodyWrap)
}

function applyFixedBoundaryVisibility(element: HTMLElement) {
  const maxScrollLeft = Math.max(0, element.scrollWidth - element.clientWidth)
  const hasOverflow = maxScrollLeft > 1
  const nextVisibility = {
    left: hasOverflow && element.scrollLeft > 1,
    right: hasOverflow && element.scrollLeft < maxScrollLeft - 1
  }
  if (nextVisibility.left !== fixedBoundaryVisibility.value.left
    || nextVisibility.right !== fixedBoundaryVisibility.value.right) {
    fixedBoundaryVisibility.value = nextVisibility
  }
}

function syncFixedBoundaryVisibility() {
  const root = tableFrameRef.value
  if (!root || !tableActive.value) {
    return
  }
  const candidates = [
    root,
    ...Array.from(root.querySelectorAll<HTMLElement>(
      '.fd-dg__scroll'
    ))
  ]
  const horizontalScroller = candidates.reduce<HTMLElement>((selected, candidate) => {
    const selectedRange = Math.max(0, selected.scrollWidth - selected.clientWidth)
    const candidateRange = Math.max(0, candidate.scrollWidth - candidate.clientWidth)
    return candidateRange > selectedRange ? candidate : selected
  }, root)
  applyFixedBoundaryVisibility(horizontalScroller)
  hasSyncedFixedBoundary = true
}

function updateVirtualViewport(): boolean {
  const frame = tableFrameRef.value
  if (!frame) {
    return false
  }
  const clientWidth = frame.clientWidth
  const clientHeight = frame.clientHeight
  if (clientWidth <= 0 || clientHeight <= 0) {
    return false
  }
  const width = Math.max(320, clientWidth)
  const height = Math.max(160, clientHeight)
  if (width !== virtualViewport.value.width || height !== virtualViewport.value.height) {
    virtualViewport.value = { width, height }
    return true
  }
  return false
}

/** Coalesce KeepAlive activation and ResizeObserver callbacks into one rAF to prevent forced reflow bursts. */
function scheduleViewportActivationSync(forceBoundarySync = false) {
  if (typeof window === 'undefined' || typeof window.requestAnimationFrame !== 'function') {
    const changed = updateVirtualViewport()
    if (!virtualTableEnabled.value) {
      patchResizeHandles()
    }
    if (changed || forceBoundarySync || !hasSyncedFixedBoundary) {
      syncFixedBoundaryVisibility()
    }
    return
  }
  if (activationSyncRaf) {
    return
  }
  activationSyncRaf = window.requestAnimationFrame(() => {
    activationSyncRaf = 0
    if (!tableActive.value) {
      return
    }
    const changed = updateVirtualViewport()
    if (!virtualTableEnabled.value) {
      patchResizeHandles()
    }
    if (changed || forceBoundarySync || !hasSyncedFixedBoundary) {
      syncFixedBoundaryVisibility()
    }
  })
}

function columnWidth(column: FlowDeskColumn): number {
  return resolvedColumnWidths.value[column.key] || intrinsicColumnWidth(column)
}

function intrinsicColumnWidth(column: FlowDeskColumn): number {
  const liveWidth = liveColumnWidths.value[column.key]
  const autoWidth = autoColumnWidth(column)
  const configuredWidth = Number.isFinite(column.width) && column.width && column.width > 0
    ? Math.round(column.width)
    : 0
  const cachedWidth = Number.isFinite(liveWidth) && liveWidth > 0 ? Math.round(liveWidth) : 0
  const resizedKeys = props.preferences?.columns?.resizedKeys || []
  const hasUserWidth = resizedKeys.includes(column.key) || localResizedColumnKeys.value.has(column.key)
  // 只有用户主动拖拽过的列宽才优先于声明宽度与自动内容测量，避免历史偏好缓存锁死列宽。
  if (cachedWidth > 0 && hasUserWidth) {
    return Math.max(column.type === 'actions' ? 40 : 48, cachedWidth)
  }
  if (configuredWidth > 0) {
    return configuredWidth
  }
  if (autoWidth > 0) {
    return autoWidth
  }
  return column.type === 'actions' ? 40 : 48
}

function autoColumnWidth(column: FlowDeskColumn) {
  // 工单等页面的可见动作随状态变化；只保留用户主动拖拽的宽度，
  // 不沿用首次自动测量或旧缓存为已不可用的按钮预留空间。
  if (column.type === 'actions') {
    return estimateAutoColumnWidth(column, props.rows)
  }
  const cachedWidth = autoMeasuredColumnWidths.value[column.key]
  if (Number.isFinite(cachedWidth) && cachedWidth > 0) {
    return capAutoColumnWidth(cachedWidth, column.type === 'actions' ? 40 : 48, column.maxWidth)
  }
  if (typeof estimatedColumnWidthCache !== 'undefined' && Array.isArray(props.rows)) {
    let rowCache = estimatedColumnWidthCache.get(props.rows)
    if (!rowCache) {
      rowCache = new Map<string, number>()
      estimatedColumnWidthCache.set(props.rows, rowCache)
    }
    const cacheKey = `${column.key}:${column.type}:${column.maxWidth || 0}`
    const cachedEstimate = rowCache.get(cacheKey)
    if (cachedEstimate !== undefined) {
      return cachedEstimate
    }
    const computedEstimate = estimateAutoColumnWidth(column, props.rows)
    rowCache.set(cacheKey, computedEstimate)
    return computedEstimate
  }
  return estimateAutoColumnWidth(column, props.rows)
}

function estimateAutoColumnWidth(column: FlowDeskColumn, rows: Array<Record<string, unknown>>) {
  // Bound estimation to a strided sample so 50k+ row reports never freeze the main thread.
  let sampledRows = rows
  if (rows.length > 200) {
    const headCount = 120
    const tailBudget = 80
    const remaining = rows.length - headCount
    const stride = Math.max(1, Math.floor(remaining / tailBudget))
    const picked: Array<Record<string, unknown>> = rows.slice(0, headCount)
    for (let index = headCount; index < rows.length && picked.length < 200; index += stride) {
      picked.push(rows[index])
    }
    sampledRows = picked
  }
  if (column.type === 'actions') {
    const rowWidths = sampledRows.map((row) => {
      const labels = visibleRowActionKeys(row, column).slice(0, inlineRowActionLimit(column)).map(actionLabel)
      if (visibleRowActionKeys(row, column).length > inlineRowActionLimit(column)) {
        labels.push('更多')
      }
      return actionColumnWidth(labels, estimateTextWidth)
    })
    return capAutoColumnWidth(Math.max(
      actionColumnWidth([], estimateTextWidth),
      ...rowWidths
    ), 40)
  }
  if (column.type === 'media' || column.type === 'image') {
    const headerWidth = Math.ceil(estimateTextWidth(column.title) * 1.04)
      + (sortable(column) ? 18 : 0)
      + (column.hint || column.help ? 19 : 0)
      + 16
    return capAutoColumnWidth(Math.max(headerWidth, 96), 68, column.maxWidth)
  }
  if (column.type === 'tag' && !column.cellAction) {
    const headerWidth = Math.ceil(estimateTextWidth(column.title) * 1.04)
      + (column.sort ? 16 : 0)
      + (column.hint || column.help ? 19 : 0)
    const limit = tagMaxVisible(column)
    const showAll = limit === 0 || isTagColumnExpanded(column.key)
    const TAG_PILL_CHROME = 16 // 7px left/right padding + 1px left/right border
    const TAG_PILL_GAP = 6
    const capHint = Number.isFinite(column.maxWidth) && column.maxWidth && column.maxWidth > 0
      ? Math.round(column.maxWidth)
      : (Number(props.schema?.table?.layout?.autoWidthMax) || 300)
    let maxRowWidth = 0
    for (let i = 0; i < sampledRows.length; i += 1) {
      const row = sampledRows[i]
      let rowWidth = 0
      if (isMultiTagCell(row, column)) {
        const allItems = tagListItems(row, column)
        if (allItems.length > 0) {
          const visible = showAll ? allItems : allItems.slice(0, limit)
          const hiddenCount = showAll ? 0 : Math.max(0, allItems.length - limit)
          for (let j = 0; j < visible.length; j += 1) {
            rowWidth += Math.ceil(estimateTextWidth(visible[j].label)) + TAG_PILL_CHROME
          }
          let pillCount = visible.length
          if (hiddenCount > 0) {
            rowWidth += Math.ceil(estimateTextWidth(`+${hiddenCount}`)) + 14
            pillCount += 1
          }
          rowWidth += Math.max(0, pillCount - 1) * TAG_PILL_GAP
        }
      } else {
        const text = plainCellText(row, column)
        if (!isEmptyTagText(text)) {
          rowWidth = Math.ceil(estimateTextWidth(text)) + TAG_PILL_CHROME + 2
        }
      }
      if (rowWidth > maxRowWidth) {
        maxRowWidth = rowWidth
        if (maxRowWidth + 14 >= capHint) {
          break
        }
      }
    }
    return capAutoColumnWidth(
      Math.max(headerWidth, maxRowWidth) + 14 + (virtualTableEnabled.value ? 1 : 0),
      48,
      column.maxWidth
    )
  }
  // Editable selects display option labels, even when the column format is key.
  // Include all choices so selecting a longer label does not resize the table.
  // Multiline labels live in hover/copy text; only the values are painted in
  // cells. Measuring the descriptive labels would override compact DOM widths.
  const samples = column.type === 'detail'
    ? ['详情']
    : column.cellAction?.type === 'select'
      ? cellActionOptions(column).map((option) => option.label).concat(sampledRows.map((row) => plainCellText(row, column)))
      : column.type === 'multiline'
        ? sampledRows.flatMap((row) => metricRows(row, column).map((line) => line.value))
        : sampledRows.map((row) => plainCellText(row, column))
  const headerWidth = Math.ceil(estimateTextWidth(column.title) * 1.04)
    + (column.sort ? 16 : 0)
    + (column.hint || column.help ? 19 : 0)
  const controlWidth = column.cellAction?.type === 'select'
    ? 40
    : column.cellAction?.type === 'switch'
      ? 36
      : column.cellAction?.type === 'edit'
        ? 27
        : column.type === 'tag'
          ? 20
          : 0
  const capHint = Number.isFinite(column.maxWidth) && column.maxWidth && column.maxWidth > 0
    ? Math.round(column.maxWidth)
    : (Number(props.schema?.table?.layout?.autoWidthMax) || 300)
  let maxTextWidth = 0
  for (let i = 0; i < samples.length; i += 1) {
    const w = estimateTextWidth(samples[i])
    if (w > maxTextWidth) {
      maxTextWidth = w
      if (maxTextWidth + controlWidth + 12 >= capHint) {
        break
      }
    }
  }
  return capAutoColumnWidth(
    Math.max(headerWidth, maxTextWidth + controlWidth) + 12 + (virtualTableEnabled.value ? 1 : 0),
    48,
    column.maxWidth
  )
}

function renderLiteTagVNode(
  label: string,
  type: FlowDeskTagSemanticType,
  extraClass?: string,
  key?: string
) {
  const tagClass = extraClass
    ? `el-tag el-tag--small el-tag--light el-tag--${type} ${extraClass}`
    : `el-tag el-tag--small el-tag--light el-tag--${type}`
  return h('span', key !== undefined ? { key, class: tagClass } : { class: tagClass }, [
    h('span', { class: 'el-tag__content' }, label)
  ])
}

/** Only show Excel-style data bar / heatmap options for columns carrying numeric data. */
function canUseColumnVisuals(columnKey: string): boolean {
  if (!columnKey) return false
  const column = visibleColumns.value.find((item) => item.key === columnKey)
  if (!column) return false
  const nonNumericTypes = new Set([
    'tag', 'status', 'actions', 'detail', 'link', 'html',
    'image', 'media', 'email_tags', 'date', 'datetime'
  ])
  if (nonNumericTypes.has(String(column.type || ''))) return false
  if (column.cellAction?.type === 'switch' || column.cellAction?.type === 'select') return false
  const numericTypes = new Set(['number', 'money', 'percent', 'metric', 'multiline'])
  if (numericTypes.has(String(column.type || ''))) return true
  if (columnKey === 'id' || /_id$/i.test(columnKey)) return false
  return columnVisuals.hasNumericValues(columnKey)
}

function tagMaxVisible(column: FlowDeskColumn) {
  const raw = column.tag?.maxVisible
  if (raw === 0) {
    return 0
  }
  const configured = Number(raw)
  return Number.isFinite(configured) && configured >= 1 ? Math.floor(configured) : 2
}

function handleMediaPreviewKeydown(event: KeyboardEvent) {
  if (!mediaPreview.value.visible || !tableActive.value) return
  if (event.defaultPrevented || event.isComposing || event.metaKey || event.ctrlKey || event.altKey) return
  const target = event.target
  if (target instanceof Element && target.closest('input, textarea, select, [contenteditable="true"]')) {
    return
  }
  if (event.key === 'ArrowUp') {
    event.preventDefault()
    event.stopPropagation()
    stepMediaPreview(-1)
  } else if (event.key === 'ArrowDown') {
    event.preventDefault()
    event.stopPropagation()
    stepMediaPreview(1)
  }
}

watch(
  () => mediaPreview.value.visible && tableActive.value,
  (active) => {
    if (typeof window === 'undefined') return
    if (active) {
      window.addEventListener('keydown', handleMediaPreviewKeydown, true)
    } else {
      window.removeEventListener('keydown', handleMediaPreviewKeydown, true)
    }
  },
  { immediate: true }
)

function adjustDisplayScale(key: keyof FlowDeskDisplayPreferences, direction: -1 | 1) {
  const preferences = {
    tableFontScale: tableFontScale.value,
    pageScale: pageScale.value
  }
  const scales = key === 'tableFontScale' ? TABLE_FONT_SCALES : PAGE_SCALES
  preferences[key] = nextDisplayScale(preferences[key], direction, scales)
  emit('display-preferences-change', preferences)
}

function resetDisplayPreferences() {
  emit('display-preferences-change', { ...DEFAULT_DISPLAY_PREFERENCES })
}

function cellClassName({ column }: { column?: { property?: string } }) {
  if (!column?.property) {
    return ''
  }
  const classes: string[] = []
  if (multilineEnabled.value) {
    classes.push('fd-table__cell--multiline')
  }
  if (isTagColumnExpanded(column.property)) {
    classes.push('fd-table__cell--tag-expanded')
  }
  return classes.join(' ')
}

function headerCellClassName({ column }: { column?: { property?: string } }) {
  return column?.property ? `fd-table__header-cell fd-table__header-cell--${column.property}` : ''
}
</script>

<template>
  <section
    class="fd-table-panel"
    :style="tablePanelStyle"
  >
    <div
      v-if="activeSortChips.length > 0"
      class="fd-multi-sort-bar"
      data-fd-multi-sort-bar
    >
      <span class="fd-multi-sort-bar__label">
        {{ activeSortChips.length > 1 ? '多列排序' : '当前排序' }}：
      </span>
      <span
        v-for="chip in activeSortChips"
        :key="chip.key"
        class="fd-multi-sort-chip"
      >
        <span v-if="activeSortChips.length > 1" class="fd-multi-sort-chip__idx">{{ chip.index }}</span>
        <span>{{ chip.title }}</span>
        <span class="fd-multi-sort-chip__dir">{{ chip.order === 'asc' ? '↑' : '↓' }}</span>
        <button
          type="button"
          class="fd-multi-sort-chip__remove"
          :aria-label="`移除 ${chip.title} 排序`"
          @click="removeSortRule(chip.key)"
        >
          ×
        </button>
      </span>
      <button
        type="button"
        class="fd-multi-sort-bar__clear"
        @click="clearSortRules"
      >
        清空排序
      </button>
    </div>
    <div
      ref="tableFrameRef"
      class="fd-table-frame fd-scroll-boundary"
      :style="{ '--fd-table-fixed-right-width': `${rightFixedScrollSpacerWidth}px` }"
      @mouseover.capture="handleTableMetricMouseOver"
      @mouseout.capture="handleTableMetricMouseOut"
      @contextmenu="handleVirtualFrameContextMenu"
      @pointerdown="handleVirtualFramePointerDown"
      @click.capture="handleVirtualFrameClickCapture"
      @scroll.capture="handleTableScroll"
    >
      <FdDataGrid
        ref="virtualTableRef"
        class="fd-table fd-table-v2"
        :class="[fixedBoundaryClassName, { 'fd-table--multiline': multilineEnabled }]"
        :columns="virtualColumns"
        :data="virtualBodyRows"
        :fixed-data="virtualFixedRows"
        :row-height="virtualRowHeight"
        :estimated-row-height="hasDynamicRowHeight ? virtualRowHeight : undefined"
        :header-height="virtualHeaderHeight"
        :row-key="virtualTableRowKey"
        :row-class="({ rowData }) => rowData.__fd_report_row_id === '__sum' ? 'fd-table-row--summary' : ''"
        :loading="loading"
      >
        <template #empty>
          <div v-if="loading" class="fd-table-empty" data-fd-loading-state role="status">
            <strong>正在加载数据…</strong>
          </div>
          <div
            v-else-if="errorMessage"
            class="fd-table-empty fd-table-empty--error"
            data-fd-error-state
            role="alert"
          >
            <strong>查询失败</strong>
            <span>{{ errorMessage }}</span>
            <FdButton size="sm" variant="primary" @click="emit('retry')">重新查询</FdButton>
          </div>
          <div v-else class="fd-table-empty" data-fd-empty-state>
            <strong>{{ emptyState?.title || '暂无数据' }}</strong>
            <span v-if="emptyState?.description">{{ emptyState.description }}</span>
          </div>
        </template>
      </FdDataGrid>
      <div
        ref="resizeGuideRef"
        data-fd-column-resize-guide
        class="fd-column-resize-guide"
        aria-hidden="true"
      ></div>
    </div>

    <div
      v-if="metricTooltip.visible"
      data-fd-metric-tooltip
      class="fd-metric-tooltip"
      :class="`fd-metric-tooltip--${metricTooltip.placement}`"
      role="tooltip"
      :style="{ left: `${metricTooltip.left}px`, top: `${metricTooltip.top}px` }"
    >
      {{ metricTooltip.text }}
    </div>

    <div
      v-if="rangeStatusBarEnabled && rangeSelection.summary.value.cellCount > 0"
      class="fd-range-status-bar"
      data-fd-range-status
    >
      <template v-if="rangeSelection.textSelectCell.value">
        <span class="fd-range-status-bar__text">局部文本选择模式（可拖选部分内容复制，Esc 退出）</span>
      </template>
      <template v-else>
        <span class="fd-range-status-bar__text">
          已选 <strong>{{ rangeSelection.summary.value.cellCount }}</strong> 格
        </span>
        <span v-if="rangeSelection.summary.value.numericCount > 0" class="fd-range-status-bar__stat">
          求和 <strong>{{ rangeSelection.summary.value.sum }}</strong>
          · 均值 <strong>{{ rangeSelection.summary.value.avg }}</strong>
          · 最小 <strong>{{ rangeSelection.summary.value.min }}</strong>
          · 最大 <strong>{{ rangeSelection.summary.value.max }}</strong>
          <template v-if="rangeSelection.excludedSummaryRows.value">（已排除总计行）</template>
        </span>
        <button
          v-if="rangeSelection.summary.value.chartableCount > 0"
          type="button"
          class="fd-range-status-bar__btn fd-range-status-bar__btn--primary"
          data-fd-range-chart-btn
          @click="openRangeChart"
        >
          选区作图
        </button>
        <button
          type="button"
          class="fd-range-status-bar__btn"
          @click="rangeSelection.copySummaryStats()"
        >
          复制统计
        </button>
        <button
          type="button"
          class="fd-range-status-bar__btn"
          @click="rangeSelection.copySelection()"
        >
          复制 TSV
        </button>
      </template>
      <button
        v-if="quickFilterCell"
        type="button"
        class="fd-range-status-bar__btn"
        @click="emit('quick-filter', { colKey: quickFilterCell.colKey, value: quickFilterCell.rawValue })"
      >
        按此值筛选
      </button>
      <button
        type="button"
        class="fd-range-status-bar__close"
        aria-label="清除选区"
        @click="rangeSelection.clearSelection()"
      >
        ×
      </button>
    </div>

    <div
      v-if="expandedCell.visible"
      class="fd-cell-expand-popover"
      :style="expandedCellStyle"
      @mousedown.stop
      @click.stop
    >
      <div class="fd-cell-expand-popover__content">{{ expandedCell.text }}</div>
      <button
        type="button"
        class="fd-cell-expand-popover__copy"
        title="复制完整内容"
        @click.stop="copyExpandedCellText"
      >
        复制
      </button>
    </div>

    <DeckCoreRangeChartDialog
      v-if="rangeChartMounted"
      v-model:visible="rangeChartVisible"
      :matrix="rangeChartMatrix"
    />

    <div v-if="schema.table.pagination.mode === 'server'" class="fd-pagination">
      <span v-if="simplePagination" data-fd-simple-page>第 {{ pagination.page }} 页</span>
      <FdPagination
        :current-page="pagination.page"
        :page-size="normalizedPageSize"
        :page-sizes="normalizedPageSizes"
        :total="simplePagination ? simplePaginationTotal : pagination.total"
        :total-label="paginationTotalLabel"
        @current-change="$emit('page-change', $event)"
        @size-change="$emit('size-change', $event)"
      />
    </div>

    <div
      v-if="copyMenu.visible"
      class="fd-floating-menu fd-cell-copy-menu"
      :style="{ left: copyMenu.x + 'px', top: copyMenu.y + 'px' }"
      @click.stop
    >
      <button
        v-if="copyMenu.copyAvailable && copyMenu.url"
        data-fd-copy-command="url"
        type="button"
        @click="copyText(copyMenu.url)"
      >
        复制 URL
      </button>
      <button
        v-if="copyMenu.copyAvailable"
        data-fd-copy-command="text"
        type="button"
        @click="copyText(copyMenu.text)"
      >
        复制文本
      </button>
      <div class="fd-cell-copy-menu__divider"></div>
      <div class="fd-cell-copy-menu__setting">
        <span>表格字体</span>
        <div class="fd-cell-copy-menu__stepper">
          <button
            type="button"
            data-fd-display-command="font-decrease"
            aria-label="缩小表格字体"
            :disabled="tableFontScale <= TABLE_FONT_SCALES[0]"
            @click="adjustDisplayScale('tableFontScale', -1)"
          >
            <Minus :size="13" />
          </button>
          <span>{{ displayScalePercent(tableFontScale) }}</span>
          <button
            type="button"
            data-fd-display-command="font-increase"
            aria-label="放大表格字体"
            :disabled="tableFontScale >= TABLE_FONT_SCALES[TABLE_FONT_SCALES.length - 1]"
            @click="adjustDisplayScale('tableFontScale', 1)"
          >
            <Plus :size="13" />
          </button>
        </div>
      </div>
      <div class="fd-cell-copy-menu__setting">
        <span>页面缩放</span>
        <div class="fd-cell-copy-menu__stepper">
          <button
            type="button"
            data-fd-display-command="page-decrease"
            aria-label="缩小页面"
            :disabled="pageScale <= PAGE_SCALES[0]"
            @click="adjustDisplayScale('pageScale', -1)"
          >
            <ZoomOut :size="13" />
          </button>
          <span>{{ displayScalePercent(pageScale) }}</span>
          <button
            type="button"
            data-fd-display-command="page-increase"
            aria-label="放大页面"
            :disabled="pageScale >= PAGE_SCALES[PAGE_SCALES.length - 1]"
            @click="adjustDisplayScale('pageScale', 1)"
          >
            <ZoomIn :size="13" />
          </button>
        </div>
      </div>
      <button
        class="fd-cell-copy-menu__reset"
        type="button"
        data-fd-display-command="reset"
        @click="resetDisplayPreferences"
      >
        <RotateCcw :size="13" />
        <span>恢复默认显示</span>
      </button>
    </div>

    <div
      v-if="headerMenu.visible"
      data-fd-header-menu
      class="fd-floating-menu fd-header-menu"
      :style="{ left: headerMenu.x + 'px', top: headerMenu.y + 'px' }"
      @click.stop
    >
      <button
        type="button"
        data-fd-header-command="copy-title"
        @click="copyText(headerMenu.title)"
      >
        复制列名
      </button>
      <button
        type="button"
        data-fd-header-command="copy-key"
        @click="copyText(headerMenu.columnKey)"
      >
        复制字段key
      </button>
      <button
        type="button"
        data-fd-header-command="copy-info"
        @click="copyText(headerMenu.infoText)"
      >
        复制字段信息
      </button>
      <div v-if="canUseColumnVisuals(headerMenu.columnKey)" class="fd-header-menu__divider" role="separator" />
      <button
        v-if="canUseColumnVisuals(headerMenu.columnKey)"
        type="button"
        role="menuitemcheckbox"
        class="fd-header-menu__visual"
        :aria-checked="columnVisuals.getColumnVisualMode(headerMenu.columnKey) === 'dataBar'"
        @click="columnVisuals.toggleColumnVisual(headerMenu.columnKey, 'dataBar')"
      >
        <span>列数据条</span>
        <span class="fd-header-menu__check" aria-hidden="true">
          {{ columnVisuals.getColumnVisualMode(headerMenu.columnKey) === 'dataBar' ? '✓' : '' }}
        </span>
      </button>
      <button
        v-if="canUseColumnVisuals(headerMenu.columnKey)"
        type="button"
        role="menuitemcheckbox"
        class="fd-header-menu__visual"
        :aria-checked="columnVisuals.getColumnVisualMode(headerMenu.columnKey) === 'heatmap'"
        @click="columnVisuals.toggleColumnVisual(headerMenu.columnKey, 'heatmap')"
      >
        <span>热力色阶</span>
        <span class="fd-header-menu__check" aria-hidden="true">
          {{ columnVisuals.getColumnVisualMode(headerMenu.columnKey) === 'heatmap' ? '✓' : '' }}
        </span>
      </button>
      <button
        v-if="headerMenu.canFreeze"
        data-fd-header-command="freeze"
        type="button"
        @click="applyTemporaryFreeze(headerMenu.nextFreezeLeft)"
      >
        {{ headerMenu.nextFreezeLeft > activeFreezeLeft + 1 ? `冻结到此列（前 ${headerMenu.nextFreezeLeft} 列）` : '冻结到此列' }}
      </button>
      <button
        v-if="headerMenu.canUnfreeze"
        data-fd-header-command="freeze"
        type="button"
        @click="applyTemporaryFreeze(headerMenu.nextFreezeLeft)"
      >
        {{ activeFreezeLeft - headerMenu.nextFreezeLeft > 1 ? '取消此列及后续冻结' : '取消此列冻结' }}
      </button>
      <button
        v-if="headerMenu.canFreezeRight"
        data-fd-header-command="freeze-right"
        type="button"
        @click="applyTemporaryFreezeRight(headerMenu.nextFreezeRight)"
      >
        {{ headerMenu.nextFreezeRight > activeFreezeRight + 1 ? `冻结到右侧（后 ${headerMenu.nextFreezeRight} 列）` : '冻结到右侧' }}
      </button>
      <button
        v-if="headerMenu.canUnfreezeRight"
        data-fd-header-command="freeze-right"
        type="button"
        @click="applyTemporaryFreezeRight(headerMenu.nextFreezeRight)"
      >
        {{ activeFreezeRight - headerMenu.nextFreezeRight > 1 ? '取消此列及左侧冻结' : '取消右侧冻结' }}
      </button>
      <button
        v-if="activeFreezeLeft > 0 || activeFreezeRight > 0"
        data-fd-header-command="unfreeze-all"
        type="button"
        @click="clearAllFreeze"
      >
        取消所有冻结
      </button>
      <button
        type="button"
        data-fd-header-command="reset-order"
        @click="resetColumnOrder"
      >
        重置列顺序
      </button>
      <button
        type="button"
        data-fd-header-command="reset-widths"
        @click="resetColumnWidths"
      >
        重置列宽
      </button>
    </div>

    <div
      v-if="rowActionMenu.visible"
      class="fd-floating-menu fd-row-action-menu"
      :style="{ left: rowActionMenu.x + 'px', top: rowActionMenu.y + 'px' }"
      @click.stop
    >
      <button
        type="button"
        data-fd-row-command="edit-tab"
        @click="emitRowEditTab"
      >
        打开到标签
      </button>
    </div>

    <DeckCoreWindowModal
      v-if="tableActive"
      v-model="cellDetail.visible"
      :title="cellDetail.title"
      width="86%"
      height="84%"
      :close-on-click-modal="true"
    >
      <DeckCoreDetailValue
        v-if="cellDetail.detailMode !== 'diff'"
        :value="cellDetail.data"
        :diff="cellDetail.columnKey === 'changeData'"
        :mode="cellDetail.detailMode"
      />
      <DeckCoreJsonDiff v-else :before="cellDetail.before" :after="cellDetail.after" />
    </DeckCoreWindowModal>

    <DeckCoreWindowModal
      v-if="tableActive"
      v-model="mediaPreview.visible"
      :title="mediaPreview.title"
      width="90%"
      height="94%"
      box-class="fd-media-preview-modal"
      :close-on-click-modal="true"
    >
      <div class="fd-media-preview">
        <div class="fd-media-preview__stage">
          <video
            v-if="mediaPreview.visible && mediaPreview.video"
            :key="`video:${mediaPreview.rowIndex}:${mediaPreview.video}`"
            class="fd-media-preview__video"
            :src="mediaPreview.video"
            :poster="mediaPreview.image || undefined"
            controls
            autoplay
            playsinline
            preload="metadata"
            @loadedmetadata="handleMediaPreviewVideoMeta"
          />
          <img
            v-else-if="mediaPreview.visible && mediaPreview.image"
            :key="`image:${mediaPreview.rowIndex}:${mediaPreview.image}`"
            class="fd-media-preview__image"
            :src="mediaPreview.image"
            :alt="mediaPreview.title"
            referrerpolicy="no-referrer"
            @load="handleMediaPreviewImageLoad"
          />
        </div>
        <div class="fd-media-preview__footer">
          <div v-if="mediaPreviewItems.length > 1" class="fd-media-preview__nav">
            <button
              type="button"
              class="fd-media-preview__nav-btn"
              :disabled="!canStepMediaPreview(-1)"
              title="上一行素材（快捷键 ↑）"
              @click="stepMediaPreview(-1)"
            >
              ↑ 上一行
            </button>
            <span class="fd-media-preview__counter">
              {{ mediaPreviewPosition + 1 }} / {{ mediaPreviewItems.length }}
            </span>
            <button
              type="button"
              class="fd-media-preview__nav-btn"
              :disabled="!canStepMediaPreview(1)"
              title="下一行素材（快捷键 ↓）"
              @click="stepMediaPreview(1)"
            >
              下一行 ↓
            </button>
            <span class="fd-media-preview__nav-hint">键盘 ↑ / ↓ 切换</span>
          </div>
          <div v-if="mediaPreviewMetaBadges.length" class="fd-media-preview__meta">
            <span
              v-for="badge in mediaPreviewMetaBadges"
              :key="badge"
              class="fd-media-preview__meta-tag"
            >
              {{ badge }}
            </span>
          </div>
          <div class="fd-media-preview__links">
            <a
              v-if="mediaPreview.video"
              class="fd-table-link"
              :href="mediaPreview.video"
              target="_blank"
              rel="noopener noreferrer"
            >
              新窗口打开视频
            </a>
            <a
              v-if="mediaPreview.image"
              class="fd-table-link"
              :href="mediaPreview.image"
              target="_blank"
              rel="noopener noreferrer"
            >
              新窗口打开图片
            </a>
          </div>
        </div>
      </div>
    </DeckCoreWindowModal>
  </section>
</template>


<style scoped src="./DeckCoreTable.css"></style>
