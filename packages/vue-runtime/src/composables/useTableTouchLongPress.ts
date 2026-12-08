import { isInteractiveElement } from '../services/tableClipboardAndMenus'

export interface UseTableTouchLongPressOptions {
  delayMs?: number
  moveThresholdPx?: number
  clickSuppressMs?: number
}

export function useTableTouchLongPress(options: UseTableTouchLongPressOptions = {}) {
  const delayMs = options.delayMs ?? 500
  const moveThresholdPx = options.moveThresholdPx ?? 10
  const clickSuppressMs = options.clickSuppressMs ?? 600

  let touchLongPressTimer = 0
  let touchLongPressStart = { x: 0, y: 0 }
  let touchLongPressTriggeredAt = 0
  let touchLongPressAction: (() => void) | null = null

  /** 触点静止 delayMs 才打开菜单；移动超过阈值立即取消，让横向/纵向表格滑动保持原生手感。 */
  function scheduleTouchLongPress(event: PointerEvent, action: () => void) {
    if (event.pointerType === 'mouse' || event.button > 0 || isInteractiveElement(event.target)) {
      return
    }
    cancelTouchLongPress()
    touchLongPressStart = { x: event.clientX, y: event.clientY }
    touchLongPressAction = action
    touchLongPressTimer = window.setTimeout(() => {
      touchLongPressTimer = 0
      touchLongPressTriggeredAt = Date.now()
      touchLongPressAction?.()
      touchLongPressAction = null
      window.getSelection()?.removeAllRanges()
    }, delayMs)
  }

  function handleTouchLongPressMove(event: PointerEvent) {
    if (!touchLongPressTimer) {
      return
    }
    if (Math.hypot(event.clientX - touchLongPressStart.x, event.clientY - touchLongPressStart.y) > moveThresholdPx) {
      cancelTouchLongPress()
    }
  }

  function cancelTouchLongPress() {
    if (touchLongPressTimer) {
      window.clearTimeout(touchLongPressTimer)
    }
    touchLongPressTimer = 0
    touchLongPressAction = null
  }

  function suppressTouchLongPressClick(event: MouseEvent) {
    if (!touchLongPressTriggeredAt || Date.now() - touchLongPressTriggeredAt > clickSuppressMs) {
      return
    }
    event.preventDefault()
    event.stopPropagation()
    touchLongPressTriggeredAt = 0
  }

  return {
    scheduleTouchLongPress,
    handleTouchLongPressMove,
    cancelTouchLongPress,
    suppressTouchLongPressClick
  }
}
