import { copyTextOffline } from './devToolbox'
import { registerEscapeOverlayHandlers } from './modalStack'
import {
  dismissAllFdToasts,
  handleFdConfirmEscape,
  hasVisibleFdToasts,
  showFdConfirm,
  showFdToast,
  showFdToastPromise,
  type FdToastHandle,
  type FdToastOptions,
  type FdToastPromiseMessages
} from '../ui/overlayHost'
import type { FdConfirmTone } from '../ui/FdConfirm.vue'
import type { FdToastType } from '../ui/FdToastViewport.vue'

export type FlowDeskAlertIcon = FdConfirmTone

export interface FlowDeskAlertOptions {
  icon?: FlowDeskAlertIcon
  confirmButtonText?: string
  cancelButtonText?: string
  danger?: boolean
  closeOnEscape?: boolean
  customClass?: {
    container?: string
    popup?: string
  }
}

export interface FlowDeskAlertResult {
  isConfirmed: boolean
  isDismissed: boolean
}

let overlayHandlersInstalled = false

/** Close all currently visible FlowDesk toasts. Returns true if any toast was dismissed. */
export function closeVisibleFlowDeskToasts(): boolean {
  return dismissAllFdToasts()
}

/** Register Esc priority handling and enable click-to-copy dismissal on FlowDesk toasts. */
export function installGlobalToastClickToCopy() {
  if (overlayHandlersInstalled || typeof document === 'undefined') return
  overlayHandlersInstalled = true
  registerEscapeOverlayHandlers({
    closeVisibleToast: closeVisibleFlowDeskToasts,
    closeVisibleConfirm: handleFdConfirmEscape,
    closeVisibleSwal: handleFdConfirmEscape
  })
}

function showToast(type: FdToastType, message: unknown, duration: number): FdToastHandle {
  installGlobalToastClickToCopy()
  return showFdToast({
    type,
    message: String(message ?? ''),
    duration,
    customClass: 'fd-clickable-toast',
    onClick: (entry) => {
      if (entry.message.trim()) {
        void copyTextOffline(entry.message).then((copied) => {
          showFdToast({
            type: copied ? 'success' : 'warning',
            message: copied ? '已复制' : '复制失败，请手动复制',
            duration: 1000
          })
        })
      }
    }
  })
}

export const flowDeskToast = {
  success: (message: unknown, duration = 1000) => showToast('success', message, duration),
  warning: (message: unknown, duration = 2200) => showToast('warning', message, duration),
  info: (message: unknown, duration = 1800) => showToast('info', message, duration),
  error: (message: unknown, duration = 2600) => showToast('error', message, duration),
  undo: (
    message: unknown,
    onUndo: () => void | Promise<void>,
    options: { label?: string; duration?: number; type?: FdToastType; description?: string } = {}
  ): FdToastHandle => {
    installGlobalToastClickToCopy()
    return showFdToast({
      type: options.type || 'info',
      message: String(message ?? ''),
      description: options.description,
      duration: options.duration ?? 5000,
      undo: {
        label: options.label || '撤销',
        onUndo
      }
    })
  },
  promise: <T>(
    task: Promise<T> | (() => Promise<T>),
    messages: FdToastPromiseMessages<T>,
    options?: Partial<Omit<FdToastOptions, 'message' | 'type' | 'loading'>>
  ): Promise<T> => {
    installGlobalToastClickToCopy()
    return showFdToastPromise(task, messages, options)
  }
}

/** Display a normal FlowDesk message in the shared Reka UI AlertDialog presentation. */
export async function flowDeskAlert(
  message: unknown,
  title = '',
  icon?: FlowDeskAlertIcon,
  options: FlowDeskAlertOptions = {}
): Promise<FlowDeskAlertResult> {
  installGlobalToastClickToCopy()
  const tone = icon || options.icon || 'info'
  const confirmed = await showFdConfirm({
    mode: 'alert',
    tone,
    title: String(title ?? ''),
    message: String(message ?? ''),
    confirmText: options.confirmButtonText || '确定',
    danger: options.danger ?? tone === 'error',
    closeOnEscape: options.closeOnEscape ?? true,
    containerClass: options.customClass?.container,
    contentClass: options.customClass?.popup
  })
  return {
    isConfirmed: confirmed,
    isDismissed: !confirmed
  }
}

/** Show a lightweight 2s success toast (click or Esc to dismiss immediately) instead of a blocking confirmation popup. */
export function flowDeskSuccess(message: unknown, title = '操作成功', duration = 2000): Promise<void> {
  const text = String(message ?? '').trim() || title
  flowDeskToast.success(text, duration)
  return Promise.resolve()
}

export function flowDeskError(message: unknown, title = '操作失败') {
  return flowDeskAlert(message, title, 'error')
}

export function flowDeskWarning(message: unknown, title = '请注意') {
  return flowDeskAlert(message, title, 'warning')
}

export function flowDeskInfo(message: unknown, title = '') {
  return flowDeskAlert(message, title, 'info')
}

export const flowDeskMessage = {
  success: flowDeskSuccess,
  error: flowDeskError,
  warning: flowDeskWarning,
  info: flowDeskInfo
}

/** Ask for confirmation; cancellation resolves false so callers do not need exception handling. */
export async function flowDeskConfirm(
  message: unknown,
  title = '请确认',
  options: FlowDeskAlertOptions = {}
): Promise<boolean> {
  installGlobalToastClickToCopy()
  const tone = options.icon || 'question'
  return showFdConfirm({
    mode: 'confirm',
    tone,
    title: String(title ?? ''),
    message: String(message ?? ''),
    confirmText: options.confirmButtonText || '确定',
    cancelText: options.cancelButtonText || '取消',
    danger: options.danger ?? tone === 'error',
    closeOnEscape: options.closeOnEscape ?? true,
    containerClass: options.customClass?.container,
    contentClass: options.customClass?.popup
  })
}

export { hasVisibleFdToasts }
