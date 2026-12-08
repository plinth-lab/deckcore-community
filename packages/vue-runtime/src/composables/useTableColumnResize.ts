import { nextTick, type ComputedRef, type Ref } from 'vue'
import type { FlowDeskColumn } from '../schema/types'

export const MIN_RESIZED_COLUMN_WIDTH = 60

export function clampResizedColumnWidth(
  startWidth: number,
  deltaX: number,
  minWidth = MIN_RESIZED_COLUMN_WIDTH
): number {
  return Math.max(minWidth, Math.round(startWidth + deltaX))
}

export interface UseTableColumnResizeOptions {
  tableFrameRef: Ref<HTMLElement | null | undefined>
  resizeGuideRef: Ref<HTMLElement | null | undefined>
  visibleColumns: ComputedRef<FlowDeskColumn[]>
  liveColumnWidths: Ref<Record<string, number>>
  virtualTableEnabled: ComputedRef<boolean>
  getColumnWidth: (column: FlowDeskColumn) => number
  syncTableLayout: () => void
  onColumnWidthChange: (columnKey: string, width: number) => void
}

export function useTableColumnResize(options: UseTableColumnResizeOptions) {
  let resizeFrame = 0
  let pendingResizeWidth = 0
  const resizeState = {
    active: false,
    columnKey: '',
    startX: 0,
    startWidth: 0,
    startGuideX: 0
  }

  function patchResizeHandles() {
    nextTick(() => {
      const root = options.tableFrameRef.value
      if (!root) {
        return
      }
      root.querySelectorAll<HTMLElement>('.caret-wrapper').forEach((caret) => {
        caret.style.width = '0px'
        caret.style.minWidth = '0px'
        caret.style.flexBasis = '0px'
        caret.style.overflow = 'hidden'
        caret.style.cursor = 'pointer'
        caret.querySelectorAll<HTMLElement>('.sort-caret').forEach((nativeCaret) => nativeCaret.remove())
        caret.querySelectorAll<HTMLElement>('.fd-sort-icon').forEach((sortIcon) => sortIcon.remove())
      })
      const headerCells = root.querySelectorAll<HTMLElement>('.fd-dg__header-cell')
      headerCells.forEach((cell) => {
        const columnKey = cell.querySelector<HTMLElement>('[data-fd-column-key]')?.dataset.fdColumnKey
        if (!columnKey || cell.querySelector('.fd-column-resize-handle')) {
          return
        }
        const column = options.visibleColumns.value.find((item) => item.key === columnKey)
        if (!column) {
          return
        }
        const handle = document.createElement('span')
        handle.className = 'fd-column-resize-handle'
        handle.style.right = '-3px'
        handle.dataset.fdColumnKey = columnKey
        handle.addEventListener('mousedown', handleResizePointerDown)
        handle.addEventListener('click', stopColumnResizeClick)
        cell.appendChild(handle)
      })
    })
  }

  function handleResizePointerDown(event: MouseEvent) {
    const target = event.currentTarget as HTMLElement
    const columnKey = target.dataset.fdColumnKey || ''
    if (!columnKey) {
      return
    }
    event.preventDefault()
    event.stopPropagation()
    const column = options.visibleColumns.value.find((item) => item.key === columnKey)
    resizeState.active = true
    resizeState.columnKey = columnKey
    resizeState.startX = event.clientX
    resizeState.startWidth = column ? options.getColumnWidth(column) : 120
    const frameRect = options.tableFrameRef.value?.getBoundingClientRect()
    const targetRect = target.getBoundingClientRect()
    resizeState.startGuideX = Math.max(0, targetRect.right - (frameRect?.left || 0))
    pendingResizeWidth = resizeState.startWidth
    paintResizeGuide()
    document.body.classList.add('fd-column-resizing')
  }

  function stopColumnResizeClick(event: MouseEvent) {
    event.preventDefault()
    event.stopPropagation()
  }

  function handleResizePointerMove(event: MouseEvent) {
    if (!resizeState.active || !resizeState.columnKey) {
      return
    }
    event.preventDefault()
    pendingResizeWidth = clampResizedColumnWidth(resizeState.startWidth, event.clientX - resizeState.startX)
    if (resizeFrame) {
      return
    }
    resizeFrame = window.requestAnimationFrame(() => {
      resizeFrame = 0
      paintResizeGuide()
    })
  }

  function handleResizePointerUp() {
    if (!resizeState.active || !resizeState.columnKey) {
      return
    }
    const columnKey = resizeState.columnKey
    if (resizeFrame) {
      window.cancelAnimationFrame(resizeFrame)
      resizeFrame = 0
    }
    paintResizeGuide()
    const width = commitPendingResizeWidth()
    resizeState.active = false
    resizeState.columnKey = ''
    hideResizeGuide()
    document.body.classList.remove('fd-column-resizing')
    if (Number.isFinite(width)) {
      options.onColumnWidthChange(columnKey, width as number)
    }
  }

  function paintResizeGuide() {
    const guide = options.resizeGuideRef.value
    if (!guide || !resizeState.active || !pendingResizeWidth) {
      return
    }
    const nextX = resizeState.startGuideX + pendingResizeWidth - resizeState.startWidth
    guide.style.display = 'block'
    guide.style.transform = `translate3d(${Math.round(nextX)}px, 0, 0)`
  }

  function hideResizeGuide() {
    const guide = options.resizeGuideRef.value
    if (!guide) {
      return
    }
    guide.style.display = 'none'
    guide.style.transform = ''
  }

  function commitPendingResizeWidth() {
    if (!resizeState.active || !resizeState.columnKey || !pendingResizeWidth) {
      return NaN
    }
    const nextWidth = Math.max(MIN_RESIZED_COLUMN_WIDTH, Math.round(pendingResizeWidth))
    pendingResizeWidth = 0
    if (nextWidth === resizeState.startWidth) {
      return NaN
    }
    options.liveColumnWidths.value = {
      ...options.liveColumnWidths.value,
      [resizeState.columnKey]: nextWidth
    }
    if (!options.virtualTableEnabled.value) {
      options.syncTableLayout()
    }
    return nextWidth
  }

  function resetColumnResize() {
    if (resizeFrame) {
      window.cancelAnimationFrame(resizeFrame)
      resizeFrame = 0
    }
    resizeState.active = false
    resizeState.columnKey = ''
    pendingResizeWidth = 0
    hideResizeGuide()
    document.body.classList.remove('fd-column-resizing')
  }

  return {
    patchResizeHandles,
    handleResizePointerDown,
    stopColumnResizeClick,
    handleResizePointerMove,
    handleResizePointerUp,
    paintResizeGuide,
    hideResizeGuide,
    commitPendingResizeWidth,
    resetColumnResize
  }
}
