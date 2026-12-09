import type { ObjectDirective } from 'vue'

/** Row interactions follow recycled virtual rows; native listeners are removed on unmount. */
export interface OptionRowBinding {
  pinned: boolean
  contextmenu: (event: MouseEvent) => void
  select?: () => void
  disabled?: boolean
}

interface RowState {
  row: HTMLElement
  binding: OptionRowBinding
  contextmenu: (event: MouseEvent) => void
  click: (event: MouseEvent) => void
}
const states = new WeakMap<HTMLElement, RowState>()

/** Bind to the actual option/tree row so padding and checkboxes share the text's context menu. */
export const vOptionRow: ObjectDirective<HTMLElement, OptionRowBinding | undefined> = {
  mounted(element, { value }) {
    if (!value) return
    const row = element
    const state: RowState = {
      row, binding: value,
      contextmenu(event) {
        if (event.type === 'mousedown' && event.button !== 2) return
        event.preventDefault()
        event.stopImmediatePropagation()
        state.binding.contextmenu(event)
      },
      click(event) {
        if (!state.binding.select || state.binding.disabled || event.button !== 0) return
        event.preventDefault()
        event.stopImmediatePropagation()
        state.binding.select()
        // Notify enclosing single-select popovers (FdVirtualSelect / FdVirtualTreeSelect) to close.
        row.dispatchEvent(new CustomEvent('fd-option-selected', { bubbles: true }))
      }
    }
    states.set(element, state)
    row.classList.toggle('fd-option-row--pinned', value.pinned)
    row.classList.toggle('fd-option-row--disabled', value.disabled === true)
    row.dataset.fdOptionMultiple = String(!value.select)
    row.addEventListener('mousedown', state.contextmenu, true)
    row.addEventListener('contextmenu', state.contextmenu, true)
    row.addEventListener('click', state.click, true)
  },
  updated(element, { value }) {
    const state = states.get(element)
    if (!state || !value) return
    state.binding = value
    state.row.classList.toggle('fd-option-row--pinned', value.pinned)
    state.row.classList.toggle('fd-option-row--disabled', value.disabled === true)
    state.row.dataset.fdOptionMultiple = String(!value.select)
  },
  beforeUnmount(element) {
    const state = states.get(element)
    if (!state) return
    state.row.removeEventListener('mousedown', state.contextmenu, true)
    state.row.removeEventListener('contextmenu', state.contextmenu, true)
    state.row.removeEventListener('click', state.click, true)
    state.row.classList.remove('fd-option-row--pinned')
    state.row.classList.remove('fd-option-row--disabled')
    delete state.row.dataset.fdOptionMultiple
    states.delete(element)
  }
}
