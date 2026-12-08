import { computed, reactive } from 'vue'
import type { ComputedRef } from 'vue'

interface DialogResizeState {
  active: boolean
  dragging: boolean
  startX: number
  startY: number
  startLeft: number
  startTop: number
  startWidthDelta: number
  startHeightDelta: number
  left: number
  top: number
  widthDelta: number
  heightDelta: number
}

export interface FormDialogGeometryContext {
  mode: () => 'edit' | 'detail'
  appendTarget: ComputedRef<string | HTMLElement>
  configuredWidth: () => string | number | undefined
  labelWidth: () => string
}

/** Owns dialog sizing, dragging and page-scoped overlay listeners independently of form state. */
export function useFormDialogGeometry(context: FormDialogGeometryContext) {
  const resize = reactive<DialogResizeState>({
    active: false,
    dragging: false,
    startX: 0,
    startY: 0,
    startLeft: 0,
    startTop: 0,
    startWidthDelta: 0,
    startHeightDelta: 0,
    left: 0,
    top: 0,
    widthDelta: 0,
    heightDelta: 0
  })
  const scopedToPage = computed(() => context.appendTarget.value !== 'body')
  const dialogWidth = computed(() => {
    if (scopedToPage.value) return context.mode() === 'detail' ? '82%' : '72%'
    return context.mode() === 'detail' ? '82vw' : '72vw'
  })
  const baseWidth = computed(() => {
    const bounds = viewportBounds()
    const defaultRatio = context.mode() === 'detail' ? 0.82 : 0.72
    const configured = Number(context.configuredWidth() || 0)
    if (bounds.width > 0) return Math.max(bounds.width * defaultRatio, configured)
    if (typeof window === 'undefined') return configured || 860
    return Math.max(window.innerWidth * defaultRatio, configured)
  })
  const style = computed(() => ({
    '--fd-form-label-width': context.labelWidth(),
    '--fd-dialog-width': `${resize.widthDelta}px`,
    '--fd-dialog-height': `${resize.heightDelta}px`,
    left: `${resize.left}px`,
    top: `${resize.top}px`,
    width: `calc(${dialogWidth.value} + ${resize.widthDelta}px)`,
    height: scopedToPage.value ? `calc(95% + ${resize.heightDelta}px)` : `calc(95vh + ${resize.heightDelta}px)`,
    maxWidth: scopedToPage.value ? `calc(100% - ${resize.left}px - 12px)` : `calc(100vw - ${resize.left}px - 5vw)`,
    maxHeight: scopedToPage.value ? `calc(100% - ${resize.top}px - 12px)` : `calc(100vh - ${resize.top}px - 5vh)`
  }))
  let scrollTarget: HTMLElement | null = null

  function viewportBounds() {
    const target = context.appendTarget.value
    if (scopedToPage.value && typeof HTMLElement !== 'undefined' && target instanceof HTMLElement) {
      const rect = target.getBoundingClientRect()
      return { width: rect.width, height: rect.height }
    }
    if (typeof window !== 'undefined') return { width: window.innerWidth, height: window.innerHeight }
    return { width: 0, height: 0 }
  }

  function resetPosition() {
    const bounds = viewportBounds()
    if (bounds.width <= 0 || bounds.height <= 0) return
    resize.left = Math.max(bounds.width * 0.05, Math.round((bounds.width - baseWidth.value) / 2))
    resize.top = Math.max(12, Math.round((bounds.height - bounds.height * 0.95) / 2))
    resize.widthDelta = 0
    resize.heightDelta = 0
  }

  function syncOverlayPosition() {
    const target = context.appendTarget.value
    if (!scopedToPage.value || typeof HTMLElement === 'undefined' || !(target instanceof HTMLElement)) return
    Array.from(target.children).forEach((child) => {
      if (child instanceof HTMLElement && child.classList.contains('fd-form-dialog-overlay')) {
        child.style.transform = `translateY(${target.scrollTop}px)`
      }
    })
  }

  function bindScrollCompensation() {
    const value = context.appendTarget.value
    const target = scopedToPage.value && typeof HTMLElement !== 'undefined' && value instanceof HTMLElement ? value : null
    if (scrollTarget === target) {
      syncOverlayPosition()
      return
    }
    scrollTarget?.removeEventListener('scroll', syncOverlayPosition)
    scrollTarget = target
    scrollTarget?.addEventListener('scroll', syncOverlayPosition, { passive: true })
    syncOverlayPosition()
  }

  function unbindScrollCompensation() {
    scrollTarget?.removeEventListener('scroll', syncOverlayPosition)
    scrollTarget = null
  }

  function startResize(event: PointerEvent) {
    resize.active = true
    resize.startX = event.clientX
    resize.startY = event.clientY
    resize.startWidthDelta = resize.widthDelta
    resize.startHeightDelta = resize.heightDelta
    event.currentTarget instanceof HTMLElement && event.currentTarget.setPointerCapture?.(event.pointerId)
    window.addEventListener('pointermove', moveResize)
    window.addEventListener('pointerup', stopResize)
  }

  function moveResize(event: PointerEvent) {
    if (!resize.active) return
    const bounds = viewportBounds()
    const minimum = Math.min(0, 520 - baseWidth.value)
    const maximum = Math.max(0, bounds.width - resize.left - bounds.width * 0.05 - baseWidth.value)
    resize.widthDelta = Math.min(maximum, Math.max(minimum, resize.startWidthDelta + event.clientX - resize.startX))
    resize.heightDelta = Math.max(-240, resize.startHeightDelta + event.clientY - resize.startY)
  }

  function stopResize() {
    resize.active = false
    window.removeEventListener('pointermove', moveResize)
    window.removeEventListener('pointerup', stopResize)
  }

  function startDrag(event: PointerEvent) {
    const target = event.target
    if (target instanceof HTMLElement && target.closest('button')) return
    resize.dragging = true
    resize.startX = event.clientX
    resize.startY = event.clientY
    resize.startLeft = resize.left
    resize.startTop = resize.top
    window.addEventListener('pointermove', moveDrag)
    window.addEventListener('pointerup', stopDrag)
  }

  function moveDrag(event: PointerEvent) {
    if (!resize.dragging) return
    const bounds = viewportBounds()
    resize.left = Math.min(Math.max(0, bounds.width - 80), Math.max(0, resize.startLeft + event.clientX - resize.startX))
    resize.top = Math.min(Math.max(0, bounds.height - 80), Math.max(0, resize.startTop + event.clientY - resize.startY))
  }

  function stopDrag() {
    resize.dragging = false
    window.removeEventListener('pointermove', moveDrag)
    window.removeEventListener('pointerup', stopDrag)
  }

  function bindDragHandle() {
    const header = document.querySelector<HTMLElement>('.fd-form-dialog .fd-ui-dialog-header')
    if (!header) return
    header.removeEventListener('pointerdown', startDrag)
    header.addEventListener('pointerdown', startDrag)
  }

  function opened() {
    bindScrollCompensation()
    syncOverlayPosition()
    bindDragHandle()
  }

  function dispose() {
    unbindScrollCompensation()
    stopResize()
    stopDrag()
    const header = document.querySelector<HTMLElement>('.fd-form-dialog .fd-ui-dialog-header')
    header?.removeEventListener('pointerdown', startDrag)
  }

  return {
    scopedToPage,
    dialogWidth,
    baseWidth,
    style,
    resize,
    resetPosition,
    syncOverlayPosition,
    startResize,
    opened,
    dispose
  }
}
