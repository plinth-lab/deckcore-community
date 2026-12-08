import type { Ref } from 'vue'
import type { FlowDeskField } from '../schema/types'

type GridState = { clear: () => void; selections: Record<string, unknown> }
type ContextMenuState = { visible: boolean }

export interface StructuredRowsDismissalContext {
  visible: () => boolean
  body: Ref<HTMLElement | undefined>
  editingCells: Record<string, string>
  selectedCells: Record<string, unknown>
  selectedRows: Record<string, unknown>
  pending: Ref<unknown>
  grid: GridState
  contextMenu: ContextMenuState
  clearRecord: (record: Record<string, unknown>) => void
  clearSelection: () => void
  closeContextMenu: () => void
  escape: (value: string) => string
}

/** Handles document-level exits without owning any structured row values. */
export function useStructuredRowsDismissal(context: StructuredRowsDismissalContext) {
  function handleOutsidePointerDown(event: PointerEvent) {
    const target = event.target
    if (!(target instanceof Element) || target.closest('.fd-option-copy-menu')) return
    if (!target.closest('.fd-structured-rows__table-wrap, .fd-structured-rows__context-menu')) {
      context.grid.clear()
      context.clearRecord(context.selectedCells)
    }
    if (!target.closest('.fd-structured-rows__row-header, .fd-structured-rows__context-menu, .fd-structured-rows__row-resizer')) {
      context.clearRecord(context.selectedRows)
      context.pending.value = null
      context.closeContextMenu()
    }
    Object.entries(context.editingCells).forEach(([fieldKey, cellKey]) => {
      const root = context.body.value?.querySelector<HTMLElement>(`[data-fd-structured-key="${context.escape(fieldKey)}"]`)
      const cell = root?.querySelector<HTMLElement>(`[data-fd-structured-cell="${context.escape(cellKey)}"].is-editing`)
      if (cell?.contains(target)) return
      const controls = cell?.querySelectorAll('[aria-controls], [aria-describedby], [aria-owns]')
      const insideOptions = Array.from(controls || []).some(control => (
        ['aria-controls', 'aria-describedby', 'aria-owns'].some(attribute => (
          (control.getAttribute(attribute) || '').split(/\s+/).some(id => id && document.getElementById(id)?.contains(target))
        ))
      ))
      if (!insideOptions) delete context.editingCells[fieldKey]
    })
  }

  function handleCancelKeydown(event: KeyboardEvent) {
    if (event.key !== 'Escape' || !event.isTrusted || !context.visible()) return
    if (Object.keys(context.editingCells).length) return
    if (!context.pending.value && !Object.keys(context.selectedRows).length
      && !Object.keys(context.grid.selections).length && !context.contextMenu.visible) return
    event.preventDefault()
    event.stopImmediatePropagation()
    context.clearSelection()
  }

  return { handleOutsidePointerDown, handleCancelKeydown }
}
