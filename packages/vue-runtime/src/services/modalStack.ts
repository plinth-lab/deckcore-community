export interface ModalStackRegistration {
  closeOnPressEscape?: boolean
  isVisible?: () => boolean
  close: () => void
}

export interface ModalStackHandle {
  readonly id: number
  zIndex: number
  update: (patch: Partial<ModalStackRegistration>) => void
  bringToFront: () => number
  unregister: () => void
}

interface ModalStackEntry {
  id: number
  zIndex: number
  closeOnPressEscape: boolean
  isVisible: () => boolean
  close: () => void
}

export interface ModalStackEnvironment {
  closeVisibleToast?: () => boolean
  closeVisibleConfirm?: () => boolean
  closeVisibleSwal?: () => boolean
  hasVisibleDropdownPopper?: () => boolean
  hasVisibleNativeDialog?: () => boolean
}

const BASE_Z_INDEX = 60
const Z_INDEX_STEP = 2

export function isDomElementVisible(element: Element | null | undefined): boolean {
  if (!element || typeof window === 'undefined') {
    return false
  }
  if (!element.isConnected || element.closest('[aria-hidden="true"]')) {
    return false
  }
  if (!element.getClientRects().length) {
    return false
  }
  const style = window.getComputedStyle(element)
  return style.display !== 'none' && style.visibility !== 'hidden'
}

function defaultHasVisibleDropdownPopper(): boolean {
  if (typeof document === 'undefined') {
    return false
  }
  const selectors = [
    '.fd-option-copy-menu',
    '.fd-ui-dropdown-content',
    '.fd-ui-context-menu-content',
    '.fd-ui-popover-content'
  ]
  return Array.from(document.querySelectorAll(selectors.join(', '))).some((el) => isDomElementVisible(el))
}

function defaultHasVisibleNativeDialog(): boolean {
  if (typeof document === 'undefined') {
    return false
  }
  return Array.from(document.querySelectorAll('.fd-ui-dialog-content, .fd-ui-drawer-content'))
    .some((el) => isDomElementVisible(el))
}

export function createModalStack(env: ModalStackEnvironment = {}) {
  const stack: ModalStackEntry[] = []
  let seq = 0
  let nextZIndex = BASE_Z_INDEX
  let closeToastHandler: (() => boolean) | undefined = env.closeVisibleToast
  let closeSwalHandler: (() => boolean) | undefined = env.closeVisibleConfirm ?? env.closeVisibleSwal

  function setOverlayHandlers(handlers: {
    closeVisibleToast?: () => boolean
    closeVisibleConfirm?: () => boolean
    closeVisibleSwal?: () => boolean
  }) {
    if (handlers.closeVisibleToast) {
      closeToastHandler = handlers.closeVisibleToast
    }
    const confirmHandler = handlers.closeVisibleConfirm ?? handlers.closeVisibleSwal
    if (confirmHandler) {
      closeSwalHandler = confirmHandler
    }
  }

  function allocateZIndex(): number {
    const z = nextZIndex
    nextZIndex += Z_INDEX_STEP
    return z
  }

  function resetZIndexIfEmpty() {
    if (stack.length === 0) {
      nextZIndex = BASE_Z_INDEX
    }
  }

  function register(options: ModalStackRegistration): ModalStackHandle {
    const entry: ModalStackEntry = {
      id: ++seq,
      zIndex: allocateZIndex(),
      closeOnPressEscape: options.closeOnPressEscape !== false,
      isVisible: options.isVisible || (() => true),
      close: options.close
    }
    stack.push(entry)

    const handle: ModalStackHandle = {
      id: entry.id,
      get zIndex() {
        return entry.zIndex
      },
      set zIndex(value: number) {
        entry.zIndex = value
      },
      update(patch) {
        if (typeof patch.closeOnPressEscape === 'boolean') {
          entry.closeOnPressEscape = patch.closeOnPressEscape
        }
        if (typeof patch.isVisible === 'function') {
          entry.isVisible = patch.isVisible
        }
        if (typeof patch.close === 'function') {
          entry.close = patch.close
        }
      },
      bringToFront() {
        const idx = stack.indexOf(entry)
        if (idx === -1) {
          return entry.zIndex
        }
        if (idx !== stack.length - 1) {
          stack.splice(idx, 1)
          entry.zIndex = allocateZIndex()
          stack.push(entry)
        }
        return entry.zIndex
      },
      unregister() {
        const idx = stack.indexOf(entry)
        if (idx !== -1) {
          stack.splice(idx, 1)
        }
        resetZIndexIfEmpty()
      }
    }

    return handle
  }

  /**
   * Handle Escape with strict top-most-only precedence:
   * 1) Visible toast
   * 2) Visible SweetAlert2 popup
   * 3) Visible dropdown popper (let native dropdown close first, do not close modal)
   * 4) Visible native dialog/drawer (higher z-index than window modals; let it close alone)
   * 5) Highest visible DeckCoreWindowModal in the stack
   */
  function handleEscapeEvent(event: {
    key: string
    defaultPrevented?: boolean
    isComposing?: boolean
    preventDefault: () => void
    stopImmediatePropagation?: () => void
    stopPropagation?: () => void
  }): boolean {
    if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) {
      return false
    }

    if (closeToastHandler?.()) {
      event.preventDefault()
      event.stopImmediatePropagation?.()
      event.stopPropagation?.()
      return true
    }

    if (closeSwalHandler?.()) {
      event.preventDefault()
      event.stopImmediatePropagation?.()
      event.stopPropagation?.()
      return true
    }

    const hasDropdown = env.hasVisibleDropdownPopper ?? defaultHasVisibleDropdownPopper
    if (hasDropdown()) {
      return false
    }

    const hasNativeDialog = env.hasVisibleNativeDialog ?? defaultHasVisibleNativeDialog
    if (hasNativeDialog()) {
      return false
    }

    for (let i = stack.length - 1; i >= 0; i -= 1) {
      const entry = stack[i]
      if (!entry.isVisible()) {
        continue
      }
      if (entry.closeOnPressEscape) {
        entry.close()
        event.preventDefault()
        event.stopImmediatePropagation?.()
        event.stopPropagation?.()
        return true
      }
      // Top-most modal explicitly disabled Escape closing: stop so lower modals never close underneath it.
      return false
    }

    return false
  }

  function size(): number {
    return stack.length
  }

  function snapshot(): Array<{ id: number; zIndex: number }> {
    return stack.map((entry) => ({ id: entry.id, zIndex: entry.zIndex }))
  }

  return {
    register,
    handleEscapeEvent,
    setOverlayHandlers,
    size,
    snapshot
  }
}

const globalModalStack = createModalStack()
let globalEscapeListenerInstalled = false

export function ensureGlobalEscapeCoordinator() {
  if (globalEscapeListenerInstalled || typeof window === 'undefined') {
    return
  }
  globalEscapeListenerInstalled = true
  window.addEventListener('keydown', (event) => {
    globalModalStack.handleEscapeEvent(event)
  }, true)
}

export function registerFlowDeskModal(options: ModalStackRegistration): ModalStackHandle {
  ensureGlobalEscapeCoordinator()
  return globalModalStack.register(options)
}

export function registerEscapeOverlayHandlers(handlers: {
  closeVisibleToast?: () => boolean
  closeVisibleConfirm?: () => boolean
  closeVisibleSwal?: () => boolean
}) {
  ensureGlobalEscapeCoordinator()
  globalModalStack.setOverlayHandlers(handlers)
}
