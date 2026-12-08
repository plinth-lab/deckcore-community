/** Cross-tab authentication recovery notifications for same-origin FlowDesk pages. */
export interface FlowDeskAuthRestoredDetail {
  authenticated?: boolean
  subjectCacheKey?: string
  sessionRevision?: string
  [key: string]: unknown
}

const CHANNEL_NAME = 'flowdesk-auth'
const STORAGE_KEY = '__flowdesk_auth_restored__'
const MESSAGE_TYPE = 'flowdesk-auth-restored'

interface AuthRestoredMessage {
  type: typeof MESSAGE_TYPE
  eventId: string
  detail: FlowDeskAuthRestoredDetail
  timestamp: number
}

/**
 * Publish a successful login to other same-origin tabs.
 *
 * BroadcastChannel is preferred because it does not leave state in storage.
 * The storage event is a compatibility fallback for older browsers and is
 * intentionally written with a unique id so every successful login is observed.
 */
export function publishAuthRestored(detail: FlowDeskAuthRestoredDetail = {}) {
  if (typeof window === 'undefined') {
    return
  }
  const message: AuthRestoredMessage = {
    type: MESSAGE_TYPE,
    eventId: `${Date.now()}-${Math.random().toString(36).slice(2)}`,
    detail,
    timestamp: Date.now()
  }
  const channel = createChannel()
  if (channel) {
    channel.postMessage(message)
    channel.close()
  }
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(message))
  } catch (_error) {
    // Private browsing and storage-disabled environments can reject writes.
  }
}

/**
 * Listen for recovery notifications from another tab.
 *
 * The callback is invoked only for messages emitted by another browsing
 * context. The caller owns the local `flowdesk:auth-restored` event so a
 * single tab does not process its own recovery twice.
 */
export function subscribeAuthRestored(
  callback: (detail: FlowDeskAuthRestoredDetail) => void
) {
  if (typeof window === 'undefined') {
    return () => undefined
  }
  const channel = createChannel()
  const seen = new Set<string>()
  const handleMessage = (value: unknown) => {
    const message = normalizeMessage(value)
    if (!message || seen.has(message.eventId)) {
      return
    }
    seen.add(message.eventId)
    if (seen.size > 20) {
      seen.delete(seen.values().next().value as string)
    }
    callback(message.detail)
  }
  const handleStorage = (event: StorageEvent) => {
    if (event.key === STORAGE_KEY && event.newValue) {
      try {
        handleMessage(JSON.parse(event.newValue))
      } catch (_error) {
        // Ignore malformed cross-tab values.
      }
    }
  }
  if (channel) {
    channel.addEventListener('message', (event) => handleMessage(event.data))
  }
  window.addEventListener('storage', handleStorage)
  return () => {
    channel?.close()
    window.removeEventListener('storage', handleStorage)
  }
}

function createChannel(): BroadcastChannel | null {
  if (typeof window === 'undefined' || typeof window.BroadcastChannel !== 'function') {
    return null
  }
  try {
    return new window.BroadcastChannel(CHANNEL_NAME)
  } catch (_error) {
    return null
  }
}

function normalizeMessage(value: unknown): AuthRestoredMessage | null {
  if (!value || typeof value !== 'object') {
    return null
  }
  const candidate = value as Partial<AuthRestoredMessage>
  if (candidate.type !== MESSAGE_TYPE || typeof candidate.eventId !== 'string') {
    return null
  }
  if (!candidate.detail || typeof candidate.detail !== 'object') {
    return null
  }
  return {
    type: MESSAGE_TYPE,
    eventId: candidate.eventId,
    detail: candidate.detail as FlowDeskAuthRestoredDetail,
    timestamp: typeof candidate.timestamp === 'number' ? candidate.timestamp : Date.now()
  }
}
