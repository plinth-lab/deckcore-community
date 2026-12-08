import type { FlowDeskOption } from '../schema/types'

let measureContext: CanvasRenderingContext2D | null | undefined

function textWidth(label: string, font: string) {
  if (measureContext === undefined) {
    measureContext = /jsdom/i.test(navigator.userAgent)
      ? null
      : document.createElement('canvas').getContext('2d')
  }
  if (measureContext) {
    measureContext.font = font || '14px Arial, sans-serif'
    return measureContext.measureText(label).width
  }
  return Array.from(label).reduce((width, character) => width + (character.codePointAt(0)! <= 0x7f ? 7 : 14), 0)
}

/**
 * Size an open option panel from its rendered labels, never from the full dataset.
 * Scroll and virtual-row mutations share one animation frame; newly encountered
 * labels can grow the panel without changing options or resetting scroll. The
 * caller owns the high-water width and schema/viewport cap. Cleanup cancels queued
 * work so a closed or replaced panel cannot write stale measurements.
 */
export function observeOptionPanelWidth(
  panel: HTMLElement,
  onMeasure: (width: number, viewportWidth: number) => void
): () => void {
  let frame: number | undefined
  let disposed = false
  const measure = () => {
    frame = undefined
    if (disposed || !panel.isConnected) return
    let width = 0
    panel.querySelectorAll<HTMLElement>(
      '.fd-option-row__label, .fd-tree-select__node, .fd-virtual-tree-select__node'
    ).forEach((label) => {
      const style = getComputedStyle(label)
      const pinWidth = label.closest('.fd-option-row')?.querySelector('.fd-option-pin') ? 24 : 0
      // Reserve xm-select's compact item margins/padding, a scrollbar and both borders.
      width = Math.max(width, textWidth(label.textContent || '', style.font) + 30 + pinWidth)
    })
    onMeasure(Math.ceil(width), document.documentElement.clientWidth || window.innerWidth)
  }
  const schedule = () => {
    if (!disposed && frame === undefined) frame = requestAnimationFrame(measure)
  }
  const observer = new MutationObserver(schedule)
  observer.observe(panel, { childList: true, subtree: true, characterData: true })
  panel.addEventListener('scroll', schedule, { capture: true, passive: true })
  window.addEventListener('resize', schedule, { passive: true })
  schedule()
  return () => {
    disposed = true
    observer.disconnect()
    panel.removeEventListener('scroll', schedule, true)
    window.removeEventListener('resize', schedule)
    if (frame !== undefined) cancelAnimationFrame(frame)
  }
}

/**
 * Before a virtual panel mounts, its rows are absent and an observer cannot
 * size it. Measure the option model instead so even the first long label gets
 * room; rendering observers may still grow the panel after filters appear.
 */
export function measureOptionPanelWidth(
  options: FlowDeskOption[],
  { indent = 12, pinnable = false } = {}
): number {
  const hasChildren = options.some((opt) => Array.isArray(opt?.children) && opt.children.length > 0)
  const chromeWidth = hasChildren ? 92 : 40
  let width = 0
  const visit = (items: FlowDeskOption[], depth: number) => {
    items.forEach((option) => {
      if (!option) return
      width = Math.max(
        width,
        textWidth(option.label || '', '13px -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif')
          + chromeWidth
          + (pinnable ? 24 : 0)
          + depth * indent
      )
      if (option.children?.length) {
        visit(option.children, depth + 1)
      }
    })
  }
  visit(options, 0)
  return Math.ceil(width)
}
