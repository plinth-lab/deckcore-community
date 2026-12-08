import type { FlowDeskColumn } from '../schema/types'

export function columnHint(column: FlowDeskColumn) {
  return column.hint || column.help || ''
}

export function sortable(column: FlowDeskColumn) {
  return column.sort ? 'custom' : false
}

export function isCopyableColumn(column: FlowDeskColumn) {
  if (column.type === 'actions') {
    return false
  }
  return column.copyable !== false
}

export function displayScalePercent(scale: number) {
  return `${Math.round(scale * 100)}%`
}

export function escapeCellSelectorValue(value: string): string {
  if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
    return CSS.escape(value)
  }
  return value.replace(/["\\]/g, '\\$&')
}

export function floatingMenuPosition(x: number, y: number, width: number, height: number) {
  const viewportWidth = Math.max(320, (typeof window !== 'undefined' ? window.innerWidth : 0) || 1280)
  const viewportHeight = Math.max(320, (typeof window !== 'undefined' ? window.innerHeight : 0) || 720)
  return {
    x: Math.max(8, Math.min(x, viewportWidth - width - 8)),
    y: Math.max(8, Math.min(y, viewportHeight - height - 8))
  }
}

export function isInteractiveElement(target: EventTarget | null) {
  return target instanceof Element && Boolean(target.closest('button, input, select, textarea, [role="button"], [contenteditable="true"]'))
}

/** Clipboard API is preferred; the synchronous fallback keeps HTTP/permission-limited pages usable. */
export async function writeClipboardText(text: string) {
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(text)
      return
    } catch {
      // Continue with the legacy path while the click still owns user activation.
    }
  }
  if (!fallbackCopyText(text)) {
    throw new Error('Clipboard write failed')
  }
}

export function fallbackCopyText(text: string) {
  if (typeof document.execCommand !== 'function') {
    return false
  }
  const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null
  const input = document.createElement('textarea')
  input.value = text
  input.readOnly = true
  input.style.position = 'fixed'
  input.style.left = '-9999px'
  input.style.top = '0'
  document.body.appendChild(input)
  input.focus()
  input.select()
  input.setSelectionRange(0, input.value.length)
  let copied = false
  try {
    copied = document.execCommand('copy')
  } catch {
    copied = false
  }
  input.remove()
  activeElement?.focus()
  return copied
}

export function computeExpandedCellPlacement(
  hostRect: { left: number; top: number; bottom: number; width: number; height: number },
  viewportW: number,
  viewportH: number
) {
  const naturalMaxW = Math.min(640, Math.max(240, viewportW - 32))
  let left = Math.max(12, Math.round(hostRect.left))
  const availRight = viewportW - left - 16
  let maxWidth = Math.min(naturalMaxW, Math.max(220, availRight))
  if (availRight < Math.min(360, naturalMaxW)) {
    maxWidth = naturalMaxW
    left = Math.max(12, Math.round(viewportW - maxWidth - 16))
  }
  const naturalMaxH = Math.min(Math.round(viewportH * 0.65), 520)
  let top: number | null = Math.max(12, Math.round(hostRect.top))
  let bottom: number | null = null
  const availBelow = viewportH - top - 16
  let maxHeight = Math.min(naturalMaxH, Math.max(140, availBelow))
  if (availBelow < 160 && hostRect.top > availBelow) {
    // Anchor to hostRect.bottom via CSS `bottom` so short bottom cells grow upward tightly without floating mid-air
    top = null
    bottom = Math.max(12, Math.round(viewportH - hostRect.bottom))
    maxHeight = Math.min(naturalMaxH, Math.max(140, Math.round(hostRect.bottom - 16)))
  }
  return {
    left,
    top,
    bottom,
    minWidth: Math.max(Math.round(hostRect.width), 160),
    maxWidth: Math.round(maxWidth),
    minHeight: Math.max(Math.round(hostRect.height), 32),
    maxHeight: Math.round(maxHeight)
  }
}

/**
 * Builds the table column header context menu model for left/right freeze operations.
 * Supports freezing up to any eligible column (leaving at least one scrollable column)
 * and unfreezing from any currently frozen column rather than only the outermost boundary.
 */
export function computeHeaderMenuModel(params: {
  column: FlowDeskColumn
  columnIndex: number
  visibleCount: number
  activeFreezeLeft: number
  activeFreezeRight: number
  x: number
  y: number
}) {
  const { column, columnIndex, visibleCount, activeFreezeLeft, activeFreezeRight, x, y } = params
  const validIndex = columnIndex >= 0 && columnIndex < visibleCount
  const canFreeze = validIndex
    && columnIndex >= activeFreezeLeft
    && columnIndex + 1 + activeFreezeRight < visibleCount
  const canUnfreeze = validIndex
    && activeFreezeLeft > 0
    && columnIndex < activeFreezeLeft
  const rightBoundaryIndex = visibleCount - activeFreezeRight - 1
  const canFreezeRight = validIndex
    && columnIndex <= rightBoundaryIndex
    && columnIndex > activeFreezeLeft
  const canUnfreezeRight = validIndex
    && activeFreezeRight > 0
    && columnIndex >= visibleCount - activeFreezeRight
  const position = floatingMenuPosition(x, y, 184, 320)
  return {
    visible: true,
    x: position.x,
    y: position.y,
    columnKey: column.key,
    title: column.title,
    infoText: `${column.title}\t${column.key}`,
    canFreeze,
    canUnfreeze,
    canFreezeRight,
    canUnfreezeRight,
    nextFreezeLeft: canFreeze
      ? columnIndex + 1
      : (canUnfreeze ? columnIndex : Math.max(0, activeFreezeLeft - 1)),
    nextFreezeRight: canFreezeRight
      ? visibleCount - columnIndex
      : (canUnfreezeRight ? Math.max(0, visibleCount - columnIndex - 1) : Math.max(0, activeFreezeRight - 1))
  }
}

export function keepLockedColumnKeys(orderKeys: string[], lockedKeys: string[]) {
  if (!lockedKeys.length) {
    return orderKeys
  }
  return [
    ...lockedKeys,
    ...orderKeys.filter((columnKey) => !lockedKeys.includes(columnKey))
  ]
}

export function reorderColumnKeysForDrop(
  currentKeys: string[],
  draggedKey: string,
  targetKey: string,
  position: 'before' | 'after',
  lockedKeys: string[]
): { orderKeys: string[]; changed: boolean } | null {
  const nextKeys = [...currentKeys]
  const fromIndex = nextKeys.indexOf(draggedKey)
  const targetIndex = nextKeys.indexOf(targetKey)
  if (fromIndex < 0 || targetIndex < 0) {
    return null
  }
  const insertIndex = position === 'before' ? targetIndex : targetIndex + 1
  const normalizedInsertIndex = fromIndex < insertIndex ? insertIndex - 1 : insertIndex
  if (fromIndex === normalizedInsertIndex) {
    return {
      orderKeys: keepLockedColumnKeys(nextKeys, lockedKeys),
      changed: false
    }
  }
  const [columnKey] = nextKeys.splice(fromIndex, 1)
  nextKeys.splice(normalizedInsertIndex, 0, columnKey)
  return {
    orderKeys: keepLockedColumnKeys(nextKeys, lockedKeys),
    changed: true
  }
}
