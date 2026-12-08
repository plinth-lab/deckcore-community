/** Coordinate column ordering, freezing, resizing, and cached DOM/text width measurements. */
import type { ComputedRef, Ref } from 'vue'
import { computed, nextTick, ref } from 'vue'
import { useTableColumnDrag } from '../composables/useTableColumnDrag'
import { useTableColumnResize } from '../composables/useTableColumnResize'
import type { FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'
import { renderedColumnContentWidth } from '../services/tableColumnWidth'
import type { UseDeckCoreTableColumnOptionsReturn } from './useDeckCoreTableColumnOptions'
import type { UseDeckCoreTableVirtualRenderingReturn } from './useDeckCoreTableVirtualRendering'

export interface UseDeckCoreTableColumnsOptions {
  props: Readonly<{
    schema: FlowDeskPageSchema
    rows: Array<Record<string, unknown>>
    orderedColumns?: FlowDeskColumn[]
    visibleColumnKeys?: string[]
    lockedColumnKeys?: string[]
    temporaryFreezeLeft?: number | null
    temporaryFreezeRight?: number | null
    loading?: boolean
  }>
  emit: {
    (event: 'column-reorder', orderKeys: string[]): void
    (event: 'column-width-change', columnKey: string, width: number): void
    (event: 'column-widths-reset'): void
    (event: 'temporary-freeze-change', leftCount: number): void
    (event: 'temporary-freeze-right-change', rightCount: number): void
  }
  tableFrameRef: Ref<HTMLElement | null>
  columnWidth: (column: FlowDeskColumn) => number
  syncTableLayout: () => void
  fixedBoundaryVisibility: Ref<{
    left: boolean
    right: boolean
  }>
  autoColumnWidth: (column: FlowDeskColumn) => number
  syncFixedBoundaryVisibility: () => void
  headerMenu: Ref<{
    visible: boolean
    x: number
    y: number
    columnKey: string
    title: string
    infoText: string
    canFreeze: boolean
    canUnfreeze: boolean
    canFreezeRight: boolean
    canUnfreezeRight: boolean
    nextFreezeLeft: number
    nextFreezeRight: number
  }>
  virtualRendering: Pick<UseDeckCoreTableVirtualRenderingReturn, 'virtualTableEnabled'>
  columnOptions: Pick<UseDeckCoreTableColumnOptionsReturn, 'hasPendingInitialColumnOptions'>
}

export interface UseDeckCoreTableColumnsReturn {
  visibleColumnKeysList: ComputedRef<string[]>
  visibleColumnMap: ComputedRef<Map<string, FlowDeskColumn>>
  visibleColumns: ComputedRef<FlowDeskColumn[]>
  liveColumnWidths: Ref<Record<string, number>>
  localResizedColumnKeys: Ref<Set<string>>
  draggedColumnKey: Ref<string>
  dropIndicator: Ref<{
    key: string
    position: "before" | "after"
  } | null>
  canDragHeader: (column: FlowDeskColumn, columnIndex: number) => boolean
  renderedColumns: ComputedRef<FlowDeskColumn[]>
  columnFixed: (column: FlowDeskColumn, columnIndex: number) => "left" | "right" | undefined
  scheduleInitialAutoColumnWidths: () => void
  patchResizeHandles: () => void
  handleResizePointerMove: (event: MouseEvent) => void
  handleResizePointerUp: () => void
  resetColumnResize: () => void
  autoMeasuredColumnWidths: Ref<Record<string, number>>
  capAutoColumnWidth: (width: number, minimumWidth?: number, columnMaxWidth?: number) => number
  estimatedColumnWidthCache: WeakMap<Record<string, unknown>[], Map<string, number>>
  estimateTextWidth: (value: unknown) => number
  selectionColumnFixed: ComputedRef<"left" | undefined>
  handleResizePointerDown: (event: MouseEvent) => void
  stopColumnResizeClick: (event: MouseEvent) => void
  canDragColumn: (column: FlowDeskColumn, columnIndex: number) => boolean
  startColumnDrag: (event: DragEvent, columnKey: string) => void
  cancelColumnDrag: () => void
  previewColumnDrop: (event: DragEvent, targetColumnKey: string) => void
  dropColumn: (event: DragEvent, targetColumnKey: string) => void
  activeFreezeLeft: ComputedRef<number>
  activeFreezeRight: ComputedRef<number>
  resizeGuideRef: Ref<HTMLElement | null>
  rightFixedScrollSpacerWidth: ComputedRef<number>
  fixedBoundaryClassName: ComputedRef<string>
  resetColumnOrder: () => void
  resetColumnWidths: () => void
  applyTemporaryFreeze: (leftCount: number) => void
  applyTemporaryFreezeRight: (rightCount: number) => void
  clearAllFreeze: () => void
}

/**
 * Coordinate column ordering, freezing, resizing, and cached DOM/text width measurements.
 * @param options Column preferences, table DOM refs, rendering/option state, and layout/event callbacks.
 * @returns Ordered and frozen columns, resize handlers, and cached width measurement operations.
 */
export function useDeckCoreTableColumns(options: UseDeckCoreTableColumnsOptions): UseDeckCoreTableColumnsReturn {
  let textMeasurementContext: CanvasRenderingContext2D | null | undefined
  let cachedTableFontEl: HTMLElement | null = null
  let cachedTableFont = '13px sans-serif'
  const textWidthCache = new Map<string, number>()
  const resizeGuideRef = ref<HTMLElement | null>(null)
  const liveColumnWidths = ref<Record<string, number>>({})
  const localResizedColumnKeys = ref<Set<string>>(new Set())
  const autoMeasuredColumnWidths = ref<Record<string, number>>({})
  let initialAutoWidthScheduled = false
  let autoWidthMeasureRetryCount = 0
  const estimatedColumnWidthCache = new WeakMap<Array<Record<string, unknown>>, Map<string, number>>()

  const freezeOverrideActive = computed(() => options.props.temporaryFreezeLeft !== null && options.props.temporaryFreezeLeft !== undefined
    || options.props.temporaryFreezeRight !== null && options.props.temporaryFreezeRight !== undefined)

  // 页面默认最多冻结首列；表头菜单产生的临时冻结是用户主动操作，不受此限制。
  const activeFreezeLeft = computed(() => {
    if (options.props.temporaryFreezeLeft !== null && options.props.temporaryFreezeLeft !== undefined) {
      return Math.max(0, options.props.temporaryFreezeLeft)
    }
    return Math.min(1, Math.max(0, options.props.schema.table.freeze?.columns?.left || 0))
  })

  const baseOrderedColumns = computed(() => options.props.orderedColumns?.length ? options.props.orderedColumns : options.props.schema.table.columns)
  const {
    draggedColumnKey,
    previewOrderKeys,
    committedOrderKeys,
    dropIndicator,
    canDragColumn,
    canDragHeader,
    startColumnDrag,
    previewColumnDrop,
    dropColumn,
    cancelColumnDrag,
    keepLockedColumns
  } = useTableColumnDrag({
    getSchema: () => options.props.schema,
    activeFreezeLeft,
    baseOrderedColumns,
    getVisibleColumns: () => visibleColumns.value,
    onColumnReorder: (nextOrderKeys) => options.emit('column-reorder', nextOrderKeys)
  })

  const displayedOrderedColumns = computed(() => {
    const activeOrderKeys = previewOrderKeys.value.length ? previewOrderKeys.value : committedOrderKeys.value
    if (!activeOrderKeys.length) {
      return baseOrderedColumns.value
    }
    const columnMap = new Map(options.props.schema.table.columns.map((column) => [column.key, column]))
    const ordered = activeOrderKeys
      .map((key) => columnMap.get(key))
      .filter((column): column is FlowDeskColumn => Boolean(column))
    const missing = options.props.schema.table.columns.filter((column) => !activeOrderKeys.includes(column.key))
    return [...ordered, ...missing]
  })

  const visibleColumns = computed(() => {
    const fallbackKeys = options.props.schema.table.columns.map((column) => column.key)
    const visibleSet = new Set(options.props.visibleColumnKeys?.length ? options.props.visibleColumnKeys : fallbackKeys)
    const lockedColumnKeys = options.props.lockedColumnKeys || []
    lockedColumnKeys.forEach((columnKey) => visibleSet.add(columnKey))
    options.props.schema.table.columns
      .filter((column) => column.type === 'actions')
      .forEach((column) => visibleSet.add(column.key))
    return displayedOrderedColumns.value.filter((column) => visibleSet.has(column.key))
  })
  const {
    patchResizeHandles,
    handleResizePointerDown,
    stopColumnResizeClick,
    handleResizePointerMove,
    handleResizePointerUp,
    resetColumnResize
  } = useTableColumnResize({
    tableFrameRef: options.tableFrameRef,
    resizeGuideRef,
    visibleColumns,
    liveColumnWidths,
    virtualTableEnabled: options.virtualRendering.virtualTableEnabled,
    getColumnWidth: (column) => options.columnWidth(column),
    syncTableLayout: options.syncTableLayout,
    onColumnWidthChange: (columnKey, width) => {
      const nextKeys = new Set(localResizedColumnKeys.value)
      nextKeys.add(columnKey)
      localResizedColumnKeys.value = nextKeys
      options.emit('column-width-change', columnKey, width)
    }
  })

  const visibleColumnMap = computed(() => {
    const map = new Map<string, FlowDeskColumn>()
    const cols = visibleColumns.value
    for (let i = 0; i < cols.length; i += 1) {
      map.set(cols[i].key, cols[i])
    }
    return map
  })

  const visibleColumnKeysList = computed(() => visibleColumns.value.map((col) => col.key))

  const fixedRightColumnCount = computed(() => {
    let count = 0
    for (let index = visibleColumns.value.length - 1; index >= 0; index--) {
      if (visibleColumns.value[index]?.fixed !== 'right') {
        break
      }
      count += 1
    }
    return count
  })

  const baseFreezeRight = computed(() => {
    return Math.max(options.props.schema.table.freeze?.columns?.right || 0, fixedRightColumnCount.value)
  })

  const activeFreezeRight = computed(() => {
    return options.props.temporaryFreezeRight ?? baseFreezeRight.value
  })

  const selectionColumnFixed = computed(() => {
    if (!freezeOverrideActive.value) {
      return 'left'
    }
    return activeFreezeLeft.value > 0 ? 'left' : undefined
  })
  const rightFixedScrollSpacerWidth = computed<number>(() => {
    if (activeFreezeRight.value <= 0) {
      return 0
    }
    return visibleColumns.value
      .slice(Math.max(0, visibleColumns.value.length - activeFreezeRight.value))
      .reduce((width, column) => width + options.columnWidth(column), 0)
  })
  const renderedColumns = computed<FlowDeskColumn[]>(() => {
    return visibleColumns.value
  })

  const fixedBoundaryClassName = computed(() => {
    const directions = renderedColumns.value.map((column, columnIndex) => columnFixed(column, columnIndex))
    const hasFixedLeft = selectionColumnFixed.value === 'left' || directions.includes('left')
    const hasFixedRight = directions.includes('right')
    return [
      hasFixedLeft && options.fixedBoundaryVisibility.value.left ? 'fd-table--has-fixed-left' : '',
      hasFixedRight && options.fixedBoundaryVisibility.value.right ? 'fd-table--has-fixed-right' : ''
    ].filter(Boolean).join(' ')
  })

  /**
  * Reads only the cells that are currently mounted by the table. Virtual tables
  * therefore measure their visible window, while the non-virtual table measures
  * every rendered row. The result is cached by scheduleInitialAutoColumnWidths
  * and is deliberately never refreshed for an existing column.
  */
  function renderedAutoColumnWidth(column: FlowDeskColumn, contentWidth: number) {
    if (contentWidth <= 0) {
      return 0
    }
    // 虚拟表使用 border-box，右边框也占用内容预算；普通列保留左右共10px留白。
    // Element Plus 的表头还会为单元格边框和 flex 舍入消耗少量空间；表头
    // 内容必须完整显示，不能因为刚好卡在自然宽度上被压成省略号。
    const headerSafety = 2
    const cellSafety = 10
    return capAutoColumnWidth(contentWidth + cellSafety + headerSafety + (options.virtualRendering.virtualTableEnabled.value ? 1 : 0), column.type === 'actions' ? 40 : 48, column.maxWidth)
  }

  /**
  * 一次遍历统计所有可见列“表头+单元格”的最大内容宽，避免宽表在初始列宽测量时
  * 对每一列重复 querySelectorAll 全表扫描（列数多时开销显著）。
  */
  function collectAutoColumnContentWidths(): {
    keys: Set<string>
    cells: Set<string>
    widths: Map<string, number>
  } {
    const root = options.tableFrameRef.value
    const keys = new Set<string>()
    const cells = new Set<string>()
    const widths = new Map<string, number>()
    if (!root) {
      return { keys, cells, widths }
    }
    const tableFont = resolveTableFont(root)
    root.querySelectorAll<HTMLElement>('[data-fd-column-key]').forEach((element) => {
      const columnKey = element.dataset.fdColumnKey
      if (!columnKey) {
        return
      }
      keys.add(columnKey)
      const isHeader = element.classList.contains('fd-table-header-cell')
      const isCell = element.classList.contains('fd-cell')
      if (!isHeader && !isCell) {
        return
      }
      if (isCell) {
        cells.add(columnKey)
      }
      const width = renderedColumnContentWidth(element, tableFont)
      if (Number.isFinite(width)) {
        widths.set(columnKey, Math.max(widths.get(columnKey) || 0, width))
      }
    })
    return { keys, cells, widths }
  }

  function capAutoColumnWidth(width: number, minimumWidth = 48, columnMaxWidth?: number) {
    const tableMax = Number(options.props.schema.table.layout?.autoWidthMax) || 300
    const explicitMax = Number.isFinite(columnMaxWidth) && columnMaxWidth && columnMaxWidth > 0
      ? Math.round(columnMaxWidth)
      : tableMax
    const maximumWidth = Math.max(minimumWidth, explicitMax)
    return Math.min(maximumWidth, Math.max(minimumWidth, Math.ceil(width)))
  }

  function scheduleInitialAutoColumnWidths() {
    if (initialAutoWidthScheduled
      || options.props.loading
      || options.columnOptions.hasPendingInitialColumnOptions()) {
      return
    }
    initialAutoWidthScheduled = true
    nextTick(() => {
      initialAutoWidthScheduled = false
      if (options.props.loading || options.columnOptions.hasPendingInitialColumnOptions()) {
        return
      }
      const root = options.tableFrameRef.value
      if (!root) {
        // The immediate watcher runs during setup, before the table frame is
        // mounted. Leave the cache untouched so onMounted can measure it.
        return
      }
      const { keys: renderedColumnKeys, cells: renderedCellKeys, widths: autoWidths } = collectAutoColumnContentWidths()
      const waitingForRenderedCells = options.props.rows.length > 0 && (options.virtualRendering.virtualTableEnabled.value
        ? renderedCellKeys.size === 0
        : visibleColumns.value.some((column) => !renderedCellKeys.has(column.key)))
      const waitingForHeaders = options.virtualRendering.virtualTableEnabled.value
        ? renderedColumnKeys.size === 0
        : visibleColumns.value.some((column) => !renderedColumnKeys.has(column.key))
      if (waitingForHeaders || waitingForRenderedCells) {
        // Element Plus can mount the table body one tick after the frame. Retry
        // a small, bounded number of times instead of caching estimates first.
        if (autoWidthMeasureRetryCount < 4) {
          autoWidthMeasureRetryCount += 1
          nextTick(scheduleInitialAutoColumnWidths)
          return
        }
      }
      autoWidthMeasureRetryCount = 0
      const initialWidths: Record<string, number> = {
        ...autoMeasuredColumnWidths.value
      }
      let changed = false
      visibleColumns.value.forEach((column) => {
        const measuredWidth = renderedAutoColumnWidth(column, autoWidths.get(column.key) || 0)
        const estimatedWidth = options.autoColumnWidth(column)
        const candidateWidth = options.props.rows.length === 0 && measuredWidth > 0
          ? measuredWidth
          : Math.max(measuredWidth, estimatedWidth)
        const existingWidth = initialWidths[column.key] || 0
        // 允许后续查询出现更宽数据时单调扩宽，避免首次短样本把列宽永久锁窄。
        if (candidateWidth > existingWidth) {
          initialWidths[column.key] = candidateWidth
          changed = true
        }
      })
      if (!changed) {
        return
      }
      autoMeasuredColumnWidths.value = initialWidths
      nextTick(options.syncFixedBoundaryVisibility)
      if (!options.virtualRendering.virtualTableEnabled.value) {
        nextTick(options.syncTableLayout)
      }
    })
  }

  /** Resolve the table font once per mounted table frame to avoid forcing layout per cell. */
  function resolveTableFont(table: HTMLElement | null): string {
    if (!table) {
      return '13px sans-serif'
    }
    if (cachedTableFontEl === table && cachedTableFont) {
      return cachedTableFont
    }
    cachedTableFontEl = table
    cachedTableFont = window.getComputedStyle(table).font || '13px sans-serif'
    textWidthCache.clear()
    return cachedTableFont
  }

  /** Measure every loaded row in the table font, including virtualized rows. */
  function estimateTextWidth(value: unknown) {
    const text = String(value ?? '')
    if (text === '') {
      return 0
    }
    if (textMeasurementContext === undefined) {
      textMeasurementContext = typeof CanvasRenderingContext2D === 'undefined'
        ? null : document.createElement('canvas').getContext('2d')
    }
    if (textMeasurementContext) {
      const font = resolveTableFont(options.tableFrameRef.value)
      const cached = textWidthCache.get(text)
      if (cached !== undefined) {
        return cached
      }
      if (textMeasurementContext.font !== font) {
        textMeasurementContext.font = font
      }
      const width = Math.ceil(Math.max(0, ...text.split(/\r?\n/).map(line => textMeasurementContext!.measureText(line).width)))
      if (textWidthCache.size >= 4000) {
        textWidthCache.clear()
      }
      textWidthCache.set(text, width)
      return width
    }
    return text
      .split(/\r?\n/)
      .reduce((maxWidth, line) => {
        const width = Array.from(line).reduce((sum, char) => {
          if (/[\u4e00-\u9fff\u3000-\u303f\uff00-\uffef]/.test(char)) {
            return sum + 14
          }
          if (/[A-Z0-9]/.test(char)) {
            return sum + 8
          }
          return sum + 7
        }, 0)
        return Math.max(maxWidth, width)
      }, 0)
  }

  function columnFixed(column: FlowDeskColumn, columnIndex: number) {
    if (columnIndex < activeFreezeLeft.value) {
      return 'left'
    }
    if (activeFreezeRight.value > 0 && columnIndex >= renderedColumns.value.length - activeFreezeRight.value) {
      return 'right'
    }
    if (freezeOverrideActive.value) {
      return undefined
    }
    // 左冻结统一由 activeFreezeLeft 控制，避免旧 schema 的 fixedLeft 把任意列
    // 固定在左侧；右侧操作列仍可通过 fixedRight 保持可见。
    if (column.fixed === 'right') {
      return 'right'
    }
    return undefined
  }

  function tableColumnCellClass(column: FlowDeskColumn, columnIndex: number) {
    const classes: string[] = []
    if (column.type === 'actions') {
      classes.push('fd-table-column--actions')
    }
    if (columnIndex === 0) {
      classes.push('fd-table-default-frozen-column')
    }
    if (column.type === 'actions' && columnFixed(column, columnIndex) === 'right') {
      classes.push('fd-table-default-fixed-right-column')
    }
    return classes.join(' ')
  }

  function resetColumnOrder() {
    const defaultOrderKeys = keepLockedColumns(options.props.schema.table.columns.map((column) => column.key))
    committedOrderKeys.value = defaultOrderKeys
    options.emit('column-reorder', defaultOrderKeys)
    options.headerMenu.value.visible = false
  }

  function resetColumnWidths() {
    liveColumnWidths.value = {}
    localResizedColumnKeys.value = new Set()
    options.emit('column-widths-reset')
    options.headerMenu.value.visible = false
    nextTick(options.syncTableLayout)
  }

  function applyTemporaryFreeze(leftCount: number) {
    options.emit('temporary-freeze-change', leftCount)
    options.headerMenu.value.visible = false
    nextTick(options.syncTableLayout)
  }

  function applyTemporaryFreezeRight(rightCount: number) {
    options.emit('temporary-freeze-right-change', rightCount)
    options.headerMenu.value.visible = false
    nextTick(options.syncTableLayout)
  }

  function clearAllFreeze() {
    options.emit('temporary-freeze-change', 0)
    options.emit('temporary-freeze-right-change', 0)
    options.headerMenu.value.visible = false
    nextTick(options.syncTableLayout)
  }

  return {
    visibleColumnKeysList,
    visibleColumnMap,
    visibleColumns,
    liveColumnWidths,
    localResizedColumnKeys,
    draggedColumnKey,
    dropIndicator,
    canDragHeader,
    renderedColumns,
    columnFixed,
    scheduleInitialAutoColumnWidths,
    patchResizeHandles,
    handleResizePointerMove,
    handleResizePointerUp,
    resetColumnResize,
    autoMeasuredColumnWidths,
    capAutoColumnWidth,
    estimatedColumnWidthCache,
    estimateTextWidth,
    selectionColumnFixed,
    handleResizePointerDown,
    stopColumnResizeClick,
    canDragColumn,
    startColumnDrag,
    cancelColumnDrag,
    previewColumnDrop,
    dropColumn,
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
  }
}
