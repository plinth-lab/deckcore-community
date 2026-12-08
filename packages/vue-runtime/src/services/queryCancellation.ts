const ACTIVE_QUERY_KEY = 'flowdesk:active-query-request-id'
const CANCEL_API = '/api/flowdesk/query/cancel'

function activeQueryStorageKey(scopeKey?: string) {
  const normalized = String(scopeKey || '').trim()
  return normalized ? `${ACTIVE_QUERY_KEY}:${normalized}` : ACTIVE_QUERY_KEY
}

/** Create an opaque request ID shared by query registration and cancellation. */
export function createQueryRequestId() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `fd-${Date.now()}-${Math.random().toString(36).slice(2, 14)}`
}

/**
 * Serializes server-query replacement so a rapid third search cannot start while
 * the first query is still being cancelled. Claiming is synchronous; only the
 * newest claim receives a lease after the complete predecessor-cancellation chain.
 */
export class ServerQueryHandoff {
  private activeRequestId = ''
  private generation = 0
  private cancellationTail: Promise<void> = Promise.resolve()

  constructor(
    private readonly requestIdFactory: () => string = createQueryRequestId,
    private readonly scopeKey = ''
  ) {}

  async replace(cancel: (requestId: string) => Promise<void> = cancelServerQuery) {
    const previousRequestId = this.activeRequestId
    const requestId = this.requestIdFactory()
    const generation = ++this.generation
    this.activeRequestId = requestId
    markActiveQuery(requestId, this.scopeKey)

    const cancellation = this.cancellationTail
      .catch(() => undefined)
      .then(() => previousRequestId ? cancel(previousRequestId) : undefined)
      .then(() => undefined, () => undefined)
    this.cancellationTail = cancellation
    await cancellation

    if (generation !== this.generation || this.activeRequestId !== requestId) {
      clearActiveQuery(requestId, this.scopeKey)
      return null
    }
    return requestId
  }

  current() {
    return this.activeRequestId
  }

  release(requestId: string) {
    clearActiveQuery(requestId, this.scopeKey)
    if (this.activeRequestId === requestId) {
      this.activeRequestId = ''
    }
  }
}

/** Mark the newest browser query for the current tab/page scope; a later query on the same scope makes this one stale. */
export function markActiveQuery(requestId: string, scopeKey = '') {
  if (typeof sessionStorage !== 'undefined' && requestId) {
    sessionStorage.setItem(activeQueryStorageKey(scopeKey), requestId)
  }
}

/** Clear only the matching active request so a stale completion cannot clear a newer query. */
export function clearActiveQuery(requestId: string, scopeKey = '') {
  if (typeof sessionStorage === 'undefined') {
    return
  }
  const storageKey = activeQueryStorageKey(scopeKey)
  if (sessionStorage.getItem(storageKey) === requestId) {
    sessionStorage.removeItem(storageKey)
  }
}

/** Best-effort cancel the previously active server query in the same scope before starting a replacement. */
export async function cancelStaleQuery(scopeKey = '') {
  if (typeof sessionStorage === 'undefined') {
    return
  }
  const storageKey = activeQueryStorageKey(scopeKey)
  const requestId = sessionStorage.getItem(storageKey) || ''
  if (!requestId) {
    return
  }
  await cancelServerQuery(requestId)
  clearActiveQuery(requestId, scopeKey)
}

/** Ask the server to cancel an owner-scoped database query; response sequencing still guards UI state. */
export async function cancelServerQuery(requestId: string) {
  if (!requestId) {
    return
  }
  try {
    await fetch(CANCEL_API, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ requestId }),
      keepalive: true
    })
  } catch (_error) {
    // Cancellation is best effort; response sequencing still protects the UI.
  }
}

/** Send cancellation during page unload when normal fetch completion is unreliable. */
export function beaconCancelServerQuery(requestId: string) {
  if (!requestId) {
    return false
  }
  const body = JSON.stringify({ requestId })
  if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
    return navigator.sendBeacon(CANCEL_API, new Blob([body], { type: 'application/json' }))
  }
  void cancelServerQuery(requestId)
  return false
}
