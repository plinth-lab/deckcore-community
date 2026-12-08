/** Excel-style table range selection, numeric analysis and offline clipboard actions. */
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, type Ref } from 'vue'
import { copyTextOffline } from '../services/devToolbox'
import { hasOpenFlowDeskDialog } from '../services/keyboardScope'

/** Tracks the most recently interacted table instance so Cmd/Ctrl+A targets only the active table. */
let nextTableSelectionToken = 0
let activeTableSelectionToken = 0

/** A visible table cell coordinate used to anchor a rectangular selection. */
export interface TableRangeCellCoord {
  rowIndex: number
  colIndex: number
  colKey: string
}

/** Text cardinality and finite numeric aggregates for the selected rectangle. */
export interface TableRangeSummary {
  cellCount: number
  numericCount: number
  chartableCount: number
  sum: number
  avg: number
  min: number | null
  max: number | null
  distinctCount: number
}

/** Table accessors and optional clipboard/scroll feedback hooks. */
export interface UseTableRangeSelectionOptions {
  frameRef: Ref<HTMLElement | null>
  orderedColumnKeys: () => string[]
  rowCount?: () => number
  isSummaryRow?: (rowIndex: number) => boolean
  isSelectableColumn?: (colKey: string) => boolean
  cellText: (rowIndex: number, colKey: string) => string
  onCopied?: (cellCount: number) => void
  onSummaryCopied?: () => void
  onScrollSync?: () => void
  onFocusMove?: (coord: TableRangeCellCoord) => void
}

function escapeAttrSelector(value: string): string {
  if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
    return CSS.escape(value)
  }
  return value.replace(/["\\]/g, '\\$&')
}

/** Preserve native copying and higher-priority editors or dialogs. */
export function shouldInterceptRangeCopy(params: {
  hasBounds: boolean
  hasHigherModalOpen: boolean
  isEditableTarget: boolean
  nativeSelectionText: string
}): boolean {
  if (!params.hasBounds) return false
  if (params.hasHigherModalOpen) return false
  if (params.isEditableTarget) return false
  if (params.nativeSelectionText.length > 0) return false
  return true
}

const INTERACTIVE_SELECTOR = [
  'a',
  'button',
  'input',
  'select',
  'textarea',
  '.fd-inline-cell-edit__trigger',
  '.fd-cell-detail-trigger',
  '.fd-cell--actions',
  '[role="button"]'
].join(', ')

/** Parse a single finite numeric cell, allowing currency prefixes and grouping commas. */
export function parseNumericCell(raw: string): number | null {
  const text = String(raw || '').trim()
  if (!text || text === '-') return null
  // 多行指标单元格不混入单值求和
  if (text.includes('\n')) return null
  let candidate = text
  if (candidate.startsWith('$') || candidate.startsWith('¥')) {
    candidate = candidate.slice(1).trim()
  }
  if (candidate.endsWith('%')) {
    return null
  }
  const normalized = candidate.replace(/,/g, '')
  if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(normalized)) {
    return null
  }
  const num = Number(normalized)
  return Number.isFinite(num) ? num : null
}

/** 判断单元格是否包含可作图数值（支持百分比与多行指标单元格）。 */
function hasChartableNumber(raw: string): boolean {
  const lines = String(raw || '').split('\n')
  for (const line of lines) {
    const trimmed = line.trim()
    if (!trimmed || trimmed === '-') continue
    let candidate = trimmed.endsWith('%') ? trimmed.slice(0, -1).trim() : trimmed
    if (candidate.startsWith('$') || candidate.startsWith('¥')) {
      candidate = candidate.slice(1).trim()
    }
    const normalized = candidate.replace(/,/g, '')
    if (/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(normalized) && Number.isFinite(Number(normalized))) {
      return true
    }
  }
  return false
}

/**
 * 为 DeckCoreTable 提供类 Excel / AG Grid 的只读单元格框选、双击局部选文本与 TSV 复制能力。
 *
 * 严格遵循交互优先级：单元格内链接、按钮、行内编辑、开关、下拉与详情入口永远优先，
 * 不被选区拦截；仅对普通数据单元格启用单击选格、拖拽/Shift 矩形框选和双击局部文本选择。
 */
export function useTableRangeSelection(options: UseTableRangeSelectionOptions) {
  const instanceToken = ++nextTableSelectionToken
  const anchor = ref<TableRangeCellCoord | null>(null)
  const focus = ref<TableRangeCellCoord | null>(null)
  const textSelectCell = ref<{ rowIndex: number; colKey: string } | null>(null)
  const isDragging = ref(false)
  let dragging = false

  const bounds = computed(() => {
    if (!anchor.value || !focus.value) return null
    return {
      minRow: Math.min(anchor.value.rowIndex, focus.value.rowIndex),
      maxRow: Math.max(anchor.value.rowIndex, focus.value.rowIndex),
      minCol: Math.min(anchor.value.colIndex, focus.value.colIndex),
      maxCol: Math.max(anchor.value.colIndex, focus.value.colIndex)
    }
  })

  const summary = computed<TableRangeSummary>(() => {
    const b = bounds.value
    if (!b) {
      return {
        cellCount: 0, numericCount: 0, chartableCount: 0,
        sum: 0, avg: 0, min: null, max: null, distinctCount: 0
      }
    }
    const keys = options.orderedColumnKeys()
    let cellCount = 0
    let numericCount = 0
    let chartableCount = 0
    let sum = 0
    let min: number | null = null
    let max: number | null = null
    const distinctTexts = new Set<string>()
    let hasDetailRow = false
    if (typeof options.isSummaryRow === 'function') {
      for (let r = b.minRow; r <= b.maxRow; r += 1) {
        if (!options.isSummaryRow(r)) {
          hasDetailRow = true
          break
        }
      }
    }
    for (let r = b.minRow; r <= b.maxRow; r += 1) {
      const skipNumericForSummary = hasDetailRow && typeof options.isSummaryRow === 'function' && options.isSummaryRow(r)
      for (let c = b.minCol; c <= b.maxCol; c += 1) {
        const key = keys[c]
        if (!key) continue
        cellCount += 1
        const text = options.cellText(r, key)
        if (text.trim()) distinctTexts.add(text)
        if (skipNumericForSummary) continue
        if (hasChartableNumber(text)) {
          chartableCount += 1
        }
        const num = parseNumericCell(text)
        if (num !== null) {
          numericCount += 1
          sum += num
          min = min === null ? num : Math.min(min, num)
          max = max === null ? num : Math.max(max, num)
        }
      }
    }
    return {
      cellCount,
      numericCount,
      chartableCount,
      sum: Number(sum.toFixed(4)),
      avg: numericCount > 0 ? Number((sum / numericCount).toFixed(4)) : 0,
      min,
      max,
      distinctCount: distinctTexts.size
    }
  })

  const excludedSummaryRows = computed<boolean>(() => {
    const b = bounds.value
    if (!b || typeof options.isSummaryRow !== 'function') return false
    let hasDetail = false
    let hasSummary = false
    for (let r = b.minRow; r <= b.maxRow; r += 1) {
      if (options.isSummaryRow(r)) hasSummary = true
      else hasDetail = true
      if (hasDetail && hasSummary) return true
    }
    return false
  })

  const singleSelectedCell = computed(() => {
    const b = bounds.value
    if (!b || b.minRow !== b.maxRow || b.minCol !== b.maxCol) return null
    const colKey = options.orderedColumnKeys()[b.minCol]
    if (!colKey) return null
    return { rowIndex: b.minRow, colKey, text: options.cellText(b.minRow, colKey) }
  })

  function resolveCellFromTarget(target: EventTarget | null): { element: HTMLElement; coord: TableRangeCellCoord } | null {
    if (!(target instanceof Element)) return null
    if (target.closest(INTERACTIVE_SELECTOR)) return null
    if (target.closest('thead, th, .fd-table-header-cell')) return null
    let cell = target.closest<HTMLElement>('.fd-cell[data-fd-column-key][data-fd-row-index]')
    if (!cell) {
      // 点击或拖拽落到单元格的留白区域时，也能准确命中所在单元格
      const hostCell = target.closest<HTMLElement>('.fd-dg__cell')
      cell = hostCell?.querySelector<HTMLElement>('.fd-cell[data-fd-column-key][data-fd-row-index]') || null
    }
    if (!cell || cell.classList.contains('fd-cell--actions')) return null
    const colKey = cell.dataset.fdColumnKey || ''
    const rowIndex = Number(cell.dataset.fdRowIndex)
    if (!colKey || !Number.isInteger(rowIndex) || rowIndex < 0) return null
    const colIndex = options.orderedColumnKeys().indexOf(colKey)
    if (colIndex < 0) return null
    return { element: cell, coord: { rowIndex, colIndex, colKey } }
  }

  const RANGE_CELL_CLASSES = [
    'fd-td--range-selected',
    'fd-td--range-top',
    'fd-td--range-bottom',
    'fd-td--range-left',
    'fd-td--range-right',
    'fd-td--text-select'
  ]

  const highlightedCells = new Set<HTMLElement>()
  const highlightedHostCells = new Set<HTMLElement>()

  function clearTrackedHighlights() {
    for (const el of highlightedCells) {
      el.classList.remove('fd-cell--range-selected', 'fd-cell--text-select')
    }
    highlightedCells.clear()
    for (const el of highlightedHostCells) {
      el.classList.remove(...RANGE_CELL_CLASSES)
    }
    highlightedHostCells.clear()
  }

  function applyRangeHighlightToCell(
    el: HTMLElement,
    r: number,
    c: number,
    b: { minRow: number; maxRow: number; minCol: number; maxCol: number }
  ) {
    el.classList.add('fd-cell--range-selected')
    highlightedCells.add(el)
    const hostCell = el.closest<HTMLElement>('.fd-dg__cell')
    if (hostCell) {
      hostCell.classList.add('fd-td--range-selected')
      if (r === b.minRow) hostCell.classList.add('fd-td--range-top')
      if (r === b.maxRow) hostCell.classList.add('fd-td--range-bottom')
      if (c === b.minCol) hostCell.classList.add('fd-td--range-left')
      if (c === b.maxCol) hostCell.classList.add('fd-td--range-right')
      highlightedHostCells.add(hostCell)
    }
  }

  /** 通过轻量 DOM class 同步选区高亮，拖拽与滚动期间零全表扫描、零 Vue 重渲染。 */
  function syncDomHighlight() {
    const root = options.frameRef.value
    if (!root) return
    const b = bounds.value
    const keys = options.orderedColumnKeys()
    const ts = textSelectCell.value

    // 最常见场景（单格选中，无局部选文本）：若当前高亮 DOM 节点仍连接且坐标未变，滚动期零 DOM 写入直接返回
    if (b && !ts && b.minRow === b.maxRow && b.minCol === b.maxCol && highlightedCells.size === 1) {
      const targetKey = keys[b.minCol]
      const onlyCell = highlightedCells.values().next().value as HTMLElement | undefined
      if (
        onlyCell
        && onlyCell.isConnected
        && Number(onlyCell.dataset.fdRowIndex) === b.minRow
        && onlyCell.dataset.fdColumnKey === targetKey
      ) {
        return
      }
    }

    clearTrackedHighlights()

    if (b) {
      const rowSpan = b.maxRow - b.minRow + 1
      const colSpan = b.maxCol - b.minCol + 1
      const totalCells = rowSpan * colSpan

      if (totalCells === 1) {
        const key = keys[b.minCol]
        if (key) {
          const el = root.querySelector<HTMLElement>(
            `.fd-cell[data-fd-row-index="${b.minRow}"][data-fd-column-key="${escapeAttrSelector(key)}"]`
          )
          if (el) {
            applyRangeHighlightToCell(el, b.minRow, b.minCol, b)
          }
        }
      } else if (rowSpan <= 30) {
        const colIndexMap = new Map<string, number>()
        for (let c = b.minCol; c <= b.maxCol; c += 1) {
          const key = keys[c]
          if (key) colIndexMap.set(key, c)
        }
        for (let r = b.minRow; r <= b.maxRow; r += 1) {
          const rowCells = root.querySelectorAll<HTMLElement>(`.fd-cell[data-fd-row-index="${r}"]`)
          rowCells.forEach((el) => {
            const k = el.dataset.fdColumnKey || ''
            const c = colIndexMap.get(k)
            if (c !== undefined) {
              applyRangeHighlightToCell(el, r, c, b)
            }
          })
        }
      } else {
        const colIndexMap = new Map<string, number>()
        for (let c = b.minCol; c <= b.maxCol; c += 1) {
          const key = keys[c]
          if (key) colIndexMap.set(key, c)
        }
        root.querySelectorAll<HTMLElement>('.fd-cell[data-fd-column-key][data-fd-row-index]').forEach((el) => {
          const r = Number(el.dataset.fdRowIndex)
          const k = el.dataset.fdColumnKey || ''
          const c = colIndexMap.get(k)
          if (c !== undefined && r >= b.minRow && r <= b.maxRow) {
            applyRangeHighlightToCell(el, r, c, b)
          }
        })
      }
    }
    if (ts) {
      const el = root.querySelector<HTMLElement>(
        `.fd-cell[data-fd-row-index="${ts.rowIndex}"][data-fd-column-key="${escapeAttrSelector(ts.colKey)}"]`
      )
      if (el) {
        el.classList.add('fd-cell--text-select')
        highlightedCells.add(el)
        const hostCell = el.closest<HTMLElement>('.fd-dg__cell')
        if (hostCell) {
          hostCell.classList.add('fd-td--text-select')
          highlightedHostCells.add(hostCell)
        }
      }
    }
  }

  function clearSelection() {
    anchor.value = null
    focus.value = null
    textSelectCell.value = null
    dragging = false
    isDragging.value = false
    setDraggingClass(false)
    syncDomHighlight()
  }

  function buildSelectedTsv(): string {
    const b = bounds.value
    if (!b) return ''
    const keys = options.orderedColumnKeys()
    const lines: string[] = []
    for (let r = b.minRow; r <= b.maxRow; r += 1) {
      const cols: string[] = []
      for (let c = b.minCol; c <= b.maxCol; c += 1) {
        const key = keys[c]
        if (!key) continue
        const raw = options.cellText(r, key)
        // Excel TSV 标准：含换行或制表符的值用双引号包裹
        cols.push(/[\t\r\n"]/.test(raw) ? `"${raw.replace(/"/g, '""')}"` : raw)
      }
      lines.push(cols.join('\t'))
    }
    return lines.join('\n')
  }

  async function copySelection(): Promise<boolean> {
    const tsv = buildSelectedTsv()
    if (!tsv) return false
    const ok = await copyTextOffline(tsv)
    if (ok && options.onCopied) {
      options.onCopied(summary.value.cellCount)
    }
    return ok
  }

  /** Copy the current aggregates, notifying the caller only after clipboard success. */
  async function copySummaryStats(): Promise<boolean> {
    const stats = summary.value
    if (!stats.cellCount) return false
    const text = [
      `计数: ${stats.cellCount}`,
      `数值: ${stats.numericCount}`,
      `求和: ${stats.sum}`,
      `均值: ${stats.numericCount ? stats.avg : '—'}`,
      `最小: ${stats.min ?? '—'}`,
      `最大: ${stats.max ?? '—'}`
    ].join(' | ')
    const ok = await copyTextOffline(text)
    if (ok) options.onSummaryCopied?.()
    return ok
  }

  let scrollSyncRaf = 0

  function scheduleScrollHighlightSync() {
    if (!bounds.value && !textSelectCell.value) return
    if (scrollSyncRaf) return
    scrollSyncRaf = window.requestAnimationFrame(() => {
      scrollSyncRaf = 0
      syncDomHighlight()
      options.onScrollSync?.()
    })
  }

  function setDraggingClass(active: boolean) {
    isDragging.value = active
    const root = options.frameRef.value
    if (!root) return
    root.classList.toggle('fd-table-frame--range-dragging', active)
  }

  function handleMouseDown(event: MouseEvent) {
    if (event.button !== 0) return
    if (event.target instanceof Element && event.target.closest('.fd-range-status-bar, .fd-cell-expand-popover')) {
      return
    }
    const resolved = resolveCellFromTarget(event.target)
    if (!resolved) {
      clearSelection()
      return
    }
    // 当前格正处于双击局部选文本态时，允许原生鼠标拖选部分文字，不触发框选
    if (
      textSelectCell.value
      && textSelectCell.value.rowIndex === resolved.coord.rowIndex
      && textSelectCell.value.colKey === resolved.coord.colKey
    ) {
      return
    }
    // Blur any active editable control before preventing mousedown default so inline editors exit cleanly.
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    if (
      activeEl instanceof HTMLElement
      && isEditableTarget(activeEl)
      && !(event.target instanceof Node && activeEl.contains(event.target))
    ) {
      activeEl.blur()
    }
    // 阻止浏览器默认文字拖选，保证鼠标拖拽进入干净的类 Excel 矩形框选
    activeTableSelectionToken = instanceToken
    event.preventDefault()
    window.getSelection()?.removeAllRanges()
    textSelectCell.value = null
    if (event.shiftKey && anchor.value) {
      focus.value = resolved.coord
      syncDomHighlight()
      return
    }
    anchor.value = resolved.coord
    focus.value = resolved.coord
    dragging = true
    setDraggingClass(true)
    syncDomHighlight()
  }

  function handleMouseMove(event: MouseEvent) {
    if (!dragging || !anchor.value) return
    event.preventDefault()
    const resolved = resolveCellFromTarget(event.target)
    if (!resolved) return
    if (
      focus.value
      && focus.value.rowIndex === resolved.coord.rowIndex
      && focus.value.colIndex === resolved.coord.colIndex
    ) {
      return
    }
    focus.value = resolved.coord
    syncDomHighlight()
  }

  function handleMouseUp() {
    if (!dragging) return
    dragging = false
    isDragging.value = false
    setDraggingClass(false)
  }

  function handleDoubleClick(event: MouseEvent) {
    const resolved = resolveCellFromTarget(event.target)
    if (!resolved) return
    dragging = false
    isDragging.value = false
    setDraggingClass(false)
    anchor.value = resolved.coord
    focus.value = resolved.coord
    textSelectCell.value = { rowIndex: resolved.coord.rowIndex, colKey: resolved.coord.colKey }
    syncDomHighlight()
  }

  const EDITABLE_OR_POPOVER_SELECTOR = 'input, textarea, select, [contenteditable="true"], [contenteditable=""], .fd-cell-expand-popover'
  const MODAL_SELECTOR = '.fd-wmodal__overlay, .fd-wmodal__box, .fd-report-chart__workspace--modal, .fd-ui-confirm-content, .fd-ui-dialog-content, .fd-ui-drawer-content, [role="dialog"], [role="alertdialog"], [aria-modal="true"]'

  function isEditableTarget(node: EventTarget | null): boolean {
    if (!(node instanceof Element)) return false
    return Boolean(node.closest(EDITABLE_OR_POPOVER_SELECTOR))
  }

  function hasHigherOpenModal(root: HTMLElement): boolean {
    const ownOverlay = root.closest('.fd-wmodal__overlay, .fd-ui-dialog-content, .fd-ui-drawer-content')
    if (!ownOverlay) {
      return hasOpenFlowDeskDialog()
    }
    const overlays = Array.from(document.querySelectorAll(
      '.fd-wmodal__overlay, .fd-report-chart__workspace--modal, .fd-ui-confirm-content, .fd-ui-dialog-content, .fd-ui-drawer-content'
    )).filter((el) => {
      if (el === ownOverlay || el.contains(ownOverlay)) return false
      if (el.closest('[aria-hidden="true"]') || !el.getClientRects().length) return false
      const style = window.getComputedStyle(el)
      return style.display !== 'none' && style.visibility !== 'hidden'
    })
    if (!overlays.length) return false
    const ownZ = Number.parseInt(window.getComputedStyle(ownOverlay).zIndex || '0', 10) || 0
    return overlays.some((el) => {
      const z = Number.parseInt(window.getComputedStyle(el).zIndex || '0', 10) || 0
      return z >= ownZ
    })
  }

  function isTargetInsideOtherModal(node: EventTarget | null, root: HTMLElement): boolean {
    if (!(node instanceof Element)) return false
    const modal = node.closest(MODAL_SELECTOR)
    if (!modal) return false
    return !modal.contains(root)
  }

  function resolveTotalRowCount(): number {
    let totalRows = typeof options.rowCount === 'function' ? Number(options.rowCount() || 0) : 0
    if (totalRows <= 0 && options.frameRef.value) {
      const cells = options.frameRef.value.querySelectorAll<HTMLElement>('[data-fd-row-index], [data-row-index]')
      let maxRow = -1
      cells.forEach((cell) => {
        const rawIdx = cell.dataset.fdRowIndex ?? cell.dataset.rowIndex ?? '-1'
        const idx = Number.parseInt(rawIdx, 10)
        if (Number.isFinite(idx) && idx > maxRow) {
          maxRow = idx
        }
      })
      totalRows = maxRow + 1
    }
    return totalRows
  }

  function findSelectableColumnIndex(cols: string[], startIndex: number, step: -1 | 1): number {
    for (let index = startIndex + step; index >= 0 && index < cols.length; index += step) {
      if (!options.isSelectableColumn || options.isSelectableColumn(cols[index])) {
        return index
      }
    }
    return -1
  }

  function moveSelectionByArrow(
    direction: 'ArrowUp' | 'ArrowDown' | 'ArrowLeft' | 'ArrowRight',
    extendRange: boolean
  ): boolean {
    const base = focus.value || anchor.value
    if (!base) {
      return false
    }
    const cols = options.orderedColumnKeys()
    const totalRows = resolveTotalRowCount()
    if (!cols.length || totalRows <= 0) {
      return false
    }
    const resolvedColIndex = cols.indexOf(base.colKey)
    const baseColIndex = resolvedColIndex >= 0
      ? resolvedColIndex
      : Math.min(cols.length - 1, Math.max(0, base.colIndex))
    let nextRow = Math.min(totalRows - 1, Math.max(0, base.rowIndex))
    let nextCol = baseColIndex
    if (direction === 'ArrowUp') {
      nextRow = Math.max(0, nextRow - 1)
    } else if (direction === 'ArrowDown') {
      nextRow = Math.min(totalRows - 1, nextRow + 1)
    } else if (direction === 'ArrowLeft') {
      const candidate = findSelectableColumnIndex(cols, baseColIndex, -1)
      if (candidate >= 0) nextCol = candidate
    } else if (direction === 'ArrowRight') {
      const candidate = findSelectableColumnIndex(cols, baseColIndex, 1)
      if (candidate >= 0) nextCol = candidate
    }
    const nextCoord: TableRangeCellCoord = {
      rowIndex: nextRow,
      colIndex: nextCol,
      colKey: cols[nextCol]
    }
    activeTableSelectionToken = instanceToken
    textSelectCell.value = null
    if (extendRange) {
      if (!anchor.value) {
        anchor.value = { rowIndex: base.rowIndex, colIndex: baseColIndex, colKey: cols[baseColIndex] }
      }
      focus.value = nextCoord
    } else {
      anchor.value = nextCoord
      focus.value = nextCoord
    }
    window.getSelection()?.removeAllRanges()
    syncDomHighlight()
    options.onFocusMove?.(nextCoord)
    return true
  }

  function selectAllCells(): boolean {
    const cols = options.orderedColumnKeys()
    if (!cols.length) {
      return false
    }
    const totalRows = resolveTotalRowCount()
    if (totalRows <= 0) {
      return false
    }
    textSelectCell.value = null
    anchor.value = { rowIndex: 0, colIndex: 0, colKey: cols[0] }
    focus.value = { rowIndex: totalRows - 1, colIndex: cols.length - 1, colKey: cols[cols.length - 1] }
    window.getSelection()?.removeAllRanges()
    syncDomHighlight()
    return true
  }

  function handleKeyDown(event: KeyboardEvent) {
    if (event.defaultPrevented) return
    const root = options.frameRef.value
    // 跳过 KeepAlive 失活标签页或隐藏表格，避免跨标签拦截快捷键
    if (!root || !root.isConnected || root.offsetParent === null) return

    const higherModalOpen = hasHigherOpenModal(root)
      || isTargetInsideOtherModal(event.target, root)
      || isTargetInsideOtherModal(document.activeElement, root)
    if (higherModalOpen) {
      return
    }

    const editable = isEditableTarget(event.target) || isEditableTarget(document.activeElement)
    if (event.key === 'Escape' && (bounds.value || textSelectCell.value)) {
      if (editable && !(event.target instanceof Element && event.target.closest('.fd-cell-expand-popover'))) {
        return
      }
      clearSelection()
      return
    }
    if (
      (event.key === 'ArrowUp' || event.key === 'ArrowDown' || event.key === 'ArrowLeft' || event.key === 'ArrowRight')
      && !event.metaKey
      && !event.ctrlKey
      && !event.altKey
      && !event.isComposing
    ) {
      if (
        bounds.value
        && !editable
        && !textSelectCell.value
        && (activeTableSelectionToken === 0 || activeTableSelectionToken === instanceToken)
      ) {
        if (moveSelectionByArrow(event.key, event.shiftKey)) {
          event.preventDefault()
        }
      }
      return
    }
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'a') {
      if (
        bounds.value
        && !editable
        && !textSelectCell.value
        && (activeTableSelectionToken === 0 || activeTableSelectionToken === instanceToken)
      ) {
        if (selectAllCells()) {
          event.preventDefault()
        }
      }
      return
    }
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'c') {
      const nativeSelected = window.getSelection()?.toString() || ''
      if (!shouldInterceptRangeCopy({
        hasBounds: Boolean(bounds.value),
        hasHigherModalOpen: higherModalOpen,
        isEditableTarget: editable,
        nativeSelectionText: nativeSelected
      })) {
        return
      }
      event.preventDefault()
      void copySelection()
    }
  }

  let listenersBound = false

  function bindListeners() {
    if (listenersBound) return
    const root = options.frameRef.value
    if (!root) return
    listenersBound = true
    root.addEventListener('mousedown', handleMouseDown)
    root.addEventListener('dblclick', handleDoubleClick)
    root.addEventListener('scroll', scheduleScrollHighlightSync, true)
    window.addEventListener('mousemove', handleMouseMove)
    window.addEventListener('mouseup', handleMouseUp)
    window.addEventListener('keydown', handleKeyDown)
  }

  function unbindListeners() {
    if (!listenersBound) return
    listenersBound = false
    const root = options.frameRef.value
    if (root) {
      root.removeEventListener('mousedown', handleMouseDown)
      root.removeEventListener('dblclick', handleDoubleClick)
      root.removeEventListener('scroll', scheduleScrollHighlightSync, true)
      root.classList.remove('fd-table-frame--range-dragging')
    }
    if (scrollSyncRaf) {
      window.cancelAnimationFrame(scrollSyncRaf)
      scrollSyncRaf = 0
    }
    dragging = false
    isDragging.value = false
    window.removeEventListener('mousemove', handleMouseMove)
    window.removeEventListener('mouseup', handleMouseUp)
    window.removeEventListener('keydown', handleKeyDown)
  }

  onMounted(bindListeners)
  onActivated(() => {
    bindListeners()
    scheduleScrollHighlightSync()
  })
  onDeactivated(unbindListeners)
  onBeforeUnmount(unbindListeners)

  return {
    bounds,
    summary,
    excludedSummaryRows,
    singleSelectedCell,
    copySummaryStats,
    textSelectCell,
    isDragging,
    clearSelection,
    selectAllCells,
    copySelection,
    syncDomHighlight
  }
}
