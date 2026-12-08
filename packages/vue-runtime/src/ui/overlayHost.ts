/** Shared notification timers and confirmation lifecycle, mounted in an isolated Vue host. */
import { createApp, defineComponent, h, shallowRef, type App } from 'vue'
import FdConfirm, { type FdConfirmMode, type FdConfirmTone } from './FdConfirm.vue'
import FdToastViewport, { type FdToastEntry, type FdToastType } from './FdToastViewport.vue'
import { getTopModalZIndex } from './lib/overlayLayer'

/** Notification content, actions and timer/callback policy. */
export interface FdToastOptions {
  type?: FdToastType
  message: string
  description?: string
  action?: FdToastEntry['action']
  undo?: FdToastEntry['undo']
  loading?: boolean
  duration?: number
  customClass?: string
  onClick?: (entry: FdToastEntry) => void
  onClose?: () => void
}

/** Stable identity and explicit dismissal for one notification. */
export interface FdToastHandle {
  id: string
  close: () => void
}

/** Presentation and dismissal policy for the active confirmation dialog. */
export interface FdConfirmOptions {
  mode?: FdConfirmMode
  tone?: FdConfirmTone
  title?: string
  message: string
  confirmText?: string
  cancelText?: string
  danger?: boolean
  closeOnEscape?: boolean
  containerClass?: string
  contentClass?: string
}

interface InternalToastRecord extends FdToastEntry {
  duration: number
  remaining: number
  startedAt: number
  paused: boolean
  timerId?: ReturnType<typeof setTimeout>
  onClick?: (entry: FdToastEntry) => void
  onClose?: () => void
}

interface ActiveConfirmRecord {
  id: number
  options: FdConfirmOptions
  resolve?: (confirmed: boolean) => void
}

const toastsState = shallowRef<InternalToastRecord[]>([])
const confirmState = shallowRef<ActiveConfirmRecord>({
  id: 0,
  options: { message: '' }
})
const confirmOpen = shallowRef(false)

let toastSeq = 0
let confirmSeq = 0
let hostApp: App<Element> | null = null
let hostElement: HTMLElement | null = null

function ensureOverlayHostMounted() {
  if (typeof document === 'undefined') {
    return
  }
  if (hostApp && hostElement?.isConnected) {
    return
  }
  if (hostApp) {
    hostApp.unmount()
    hostApp = null
    hostElement = null
  }
  const container = document.createElement('div')
  container.setAttribute('data-fd-ui-overlay-host', 'true')
  document.body.appendChild(container)
  hostElement = container

  const OverlayHost = defineComponent({
    name: 'FdOverlayHost',
    setup() {
      return () => {
        const topModalZ = getTopModalZIndex()
        return [
          h(FdToastViewport, {
            toasts: toastsState.value,
            zIndex: Math.max(2600, topModalZ + 40),
            onClickToast: (entry: FdToastEntry) => {
              const record = toastsState.value.find((item) => item.id === entry.id)
              record?.onClick?.(entry)
              dismissFdToast(entry.id)
            },
            onDismiss: (id: string) => {
              dismissFdToast(id)
            },
            onPause: (id: string) => {
              pauseToastTimer(id)
            },
            onResume: (id: string) => {
              resumeToastTimer(id)
            }
          }),
          h(FdConfirm, {
            key: confirmState.value.id,
            open: confirmOpen.value,
            'onUpdate:open': (next: boolean) => {
              confirmOpen.value = next
            },
            mode: confirmState.value.options.mode ?? 'confirm',
            tone: confirmState.value.options.tone ?? 'question',
            title: confirmState.value.options.title ?? '',
            message: confirmState.value.options.message,
            confirmText: confirmState.value.options.confirmText ?? '确定',
            cancelText: confirmState.value.options.cancelText ?? '取消',
            danger: confirmState.value.options.danger ?? false,
            closeOnEscape: confirmState.value.options.closeOnEscape ?? true,
            zIndex: Math.max(2400, topModalZ + 20),
            containerClass: confirmState.value.options.containerClass ?? '',
            contentClass: confirmState.value.options.contentClass ?? '',
            onConfirm: () => resolveActiveConfirm(true),
            onCancel: () => resolveActiveConfirm(false)
          })
        ]
      }
    }
  })

  hostApp = createApp(OverlayHost)
  hostApp.mount(container)
}

function clearToastTimer(record: InternalToastRecord) {
  if (record.timerId !== undefined) {
    clearTimeout(record.timerId)
    record.timerId = undefined
  }
}

function scheduleToastTimer(record: InternalToastRecord, delay: number) {
  clearToastTimer(record)
  if (delay <= 0) return
  record.startedAt = Date.now()
  record.remaining = delay
  record.timerId = setTimeout(() => {
    dismissFdToast(record.id)
  }, delay)
}

function pauseToastTimer(id: string) {
  const record = toastsState.value.find((item) => item.id === id)
  if (!record) return
  record.paused = true
  if (record.duration <= 0 || record.timerId === undefined) return
  clearToastTimer(record)
  const elapsed = Date.now() - record.startedAt
  record.remaining = Math.max(200, record.remaining - elapsed)
}

function resumeToastTimer(id: string) {
  const record = toastsState.value.find((item) => item.id === id)
  if (!record) return
  record.paused = false
  if (record.duration <= 0 || record.timerId !== undefined) return
  scheduleToastTimer(record, record.remaining)
}

function defaultToastDuration(options: Partial<FdToastOptions>): number {
  if (typeof options.duration === 'number' && Number.isFinite(options.duration)) {
    return Math.max(0, options.duration)
  }
  if (options.loading || options.type === 'loading') return 0
  return options.undo ? 5000 : 2000
}

/** Show a toast; progress waits indefinitely and undo defaults to a five-second window. */
export function showFdToast(options: FdToastOptions): FdToastHandle {
  const id = `fd-toast-${++toastSeq}`
  const duration = defaultToastDuration(options)
  const record: InternalToastRecord = {
    id,
    type: options.type || 'info',
    message: String(options.message ?? ''),
    customClass: options.customClass,
    description: options.description,
    action: options.action,
    undo: options.undo,
    loading: options.loading,
    duration,
    remaining: duration,
    startedAt: Date.now(),
    paused: false,
    onClick: options.onClick,
    onClose: options.onClose
  }

  ensureOverlayHostMounted()
  toastsState.value = [...toastsState.value, record]
  if (typeof document !== 'undefined' && duration > 0) {
    scheduleToastTimer(record, duration)
  }

  return {
    id,
    close: () => dismissFdToast(id)
  }
}

/** Update a visible toast in place and restart its timer when its lifecycle changes. */
export function updateFdToast(id: string, patch: Partial<FdToastOptions>): boolean {
  const record = toastsState.value.find((item) => item.id === id)
  if (!record) return false
  const next = { ...record, ...patch, id }
  next.message = String(next.message ?? '')
  next.type = next.type ?? 'info'
  if ('type' in patch && !('loading' in patch)) {
    next.loading = next.type === 'loading'
  }
  const lifecycleChanged = 'duration' in patch || 'loading' in patch || 'type' in patch || 'undo' in patch
  if (lifecycleChanged) {
    clearToastTimer(record)
    // A loading -> settled transition must drop the old persistent duration.
    next.duration = defaultToastDuration({ ...next, duration: patch.duration })
    next.remaining = next.duration
    next.timerId = undefined
  }
  toastsState.value = toastsState.value.map((item) => item.id === id ? next : item)
  if (lifecycleChanged && !next.paused && typeof document !== 'undefined') {
    scheduleToastTimer(next, next.duration)
  }
  return true
}

/** Messages may derive settled copy from the task result or rejection. */
export interface FdToastPromiseMessages<T> {
  loading: string
  success: string | ((value: T) => string)
  error: string | ((error: unknown) => string)
}

function resolvePromiseMessage<T>(
  message: string | ((value: T) => string),
  value: T,
  fallback: string
): string {
  try {
    return typeof message === 'function' ? message(value) : message
  } catch {
    // Presentation callbacks must not replace the task result or strand a loading toast.
    return fallback
  }
}

/** Track a promise with one stable toast, preserving its result or original rejection. */
export async function showFdToastPromise<T>(
  task: Promise<T> | (() => Promise<T>),
  messages: FdToastPromiseMessages<T>,
  options: Partial<Omit<FdToastOptions, 'message' | 'type' | 'loading'>> = {}
): Promise<T> {
  const handle = showFdToast({ ...options, message: messages.loading, type: 'loading', loading: true, duration: 0 })
  let result: T
  try {
    result = await (typeof task === 'function' ? task() : task)
  } catch (error) {
    const message = resolvePromiseMessage(messages.error, error, '操作失败')
    updateFdToast(handle.id, { type: 'error', loading: false, message, duration: options.duration })
    throw error
  }
  const message = resolvePromiseMessage(messages.success, result, '操作成功')
  updateFdToast(handle.id, { type: 'success', loading: false, message, duration: options.duration })
  return result
}

/** Dismiss one notification and release its timer. */
export function dismissFdToast(id: string): boolean {
  const index = toastsState.value.findIndex((item) => item.id === id)
  if (index === -1) return false
  const [removed] = toastsState.value.slice(index, index + 1)
  clearToastTimer(removed)
  toastsState.value = toastsState.value.filter((item) => item.id !== id)
  removed.onClose?.()
  return true
}

/** Dismiss all notifications, tolerating consumer cleanup failures. */
export function dismissAllFdToasts(): boolean {
  if (toastsState.value.length === 0) return false
  const current = toastsState.value
  toastsState.value = []
  for (const record of current) {
    clearToastTimer(record)
    try {
      record.onClose?.()
    } catch {
      // Ignore cleanup callback errors.
    }
  }
  return true
}

/** Report whether any notification remains in the host. */
export function hasVisibleFdToasts(): boolean {
  return toastsState.value.length > 0
}

function resolveActiveConfirm(confirmed: boolean) {
  const resolver = confirmState.value.resolve
  confirmOpen.value = false
  if (resolver) {
    confirmState.value = { ...confirmState.value, resolve: undefined }
    resolver(confirmed)
  }
}

/** Replace the active confirmation and resolve its predecessor as cancelled. */
export function showFdConfirm(options: FdConfirmOptions): Promise<boolean> {
  if (typeof document === 'undefined') {
    return Promise.resolve(false)
  }
  ensureOverlayHostMounted()
  if (confirmState.value.resolve) {
    resolveActiveConfirm(false)
  }
  return new Promise<boolean>((resolve) => {
    confirmState.value = {
      id: ++confirmSeq,
      options,
      resolve
    }
    confirmOpen.value = true
  })
}

/** Report whether a confirmation is awaiting an answer. */
export function hasVisibleFdConfirm(): boolean {
  return Boolean(confirmOpen.value && confirmState.value.resolve)
}

/** Cancel the visible confirmation if its escape policy allows it. */
export function closeVisibleFdConfirm(): boolean {
  if (!hasVisibleFdConfirm()) return false
  if (confirmState.value.options.closeOnEscape === false) {
    return false
  }
  resolveActiveConfirm(false)
  return true
}

/** Handle capture-phase Escape for active confirm dialogs while respecting closeOnEscape: false. */
export function handleFdConfirmEscape(): boolean {
  if (!hasVisibleFdConfirm()) return false
  if (confirmState.value.options.closeOnEscape === false) {
    // Consume Escape so underlying modals or Reka handlers cannot close beneath a locked confirm.
    return true
  }
  resolveActiveConfirm(false)
  return true
}

/** Release host state, timers and DOM for isolated component tests. */
export function unmountFdOverlayHostForTests() {
  dismissAllFdToasts()
  resolveActiveConfirm(false)
  if (hostApp) {
    hostApp.unmount()
    hostApp = null
  }
  if (hostElement) {
    hostElement.remove()
    hostElement = null
  }
}
