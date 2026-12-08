export interface FlowDeskVersionManifest {
  version: string
  builtAt?: string
}

export interface FlowDeskVersionUpdateInfo {
  currentVersion: string
  latestVersion: string
  builtAt?: string
}

export type FlowDeskVersionCheckStatus =
  | 'up-to-date'
  | 'update-available'
  | 'initialized'
  | 'skipped-hidden'
  | 'skipped-no-baseline'
  | 'error'

export interface FlowDeskVersionCheckResult {
  status: FlowDeskVersionCheckStatus
  hasUpdate: boolean
  currentVersion: string
  latestVersion: string
  builtAt?: string
  notified: boolean
}

export interface FlowDeskVisibilitySource {
  readonly hidden: boolean
  addEventListener: (type: 'visibilitychange', listener: () => void) => void
  removeEventListener: (type: 'visibilitychange', listener: () => void) => void
}

export interface FlowDeskVersionTimerAdapter {
  setInterval: (handler: () => void, timeout: number) => ReturnType<typeof setInterval>
  clearInterval: (id: ReturnType<typeof setInterval>) => void
}

export interface FlowDeskVersionCheckerOptions {
  /** Version manifest URL; defaults to '/static/flowdesk/version.json'. */
  manifestUrl?: string
  /** Current runtime version. When omitted, reads runtime script `?v=` or adopts first fetched manifest. */
  currentVersion?: string
  /** Polling interval in milliseconds when page is visible; defaults to 5 minutes. */
  intervalMs?: number
  /** Trigger an immediate check inside start() when the page is visible; defaults to true. */
  checkOnStart?: boolean
  /** Trigger an immediate check when switching from hidden back to visible; defaults to true. */
  checkOnVisible?: boolean
  /** Invoked at most once per discovered newer version. */
  onUpdateAvailable?: (info: FlowDeskVersionUpdateInfo) => void
  /** Injectable fetch implementation for testing or custom transports. */
  fetchImpl?: typeof fetch
  /** Injectable document-like visibility source; pass null to disable visibility tracking. */
  visibilitySource?: FlowDeskVisibilitySource | null
  /** Injectable interval functions for deterministic timer testing. */
  timers?: FlowDeskVersionTimerAdapter
  /** Timestamp generator for cache-busting query parameters. */
  now?: () => number
}

export interface FlowDeskVersionChecker {
  start: () => void
  stop: () => void
  checkNow: (options?: { skipIfHidden?: boolean }) => Promise<FlowDeskVersionCheckResult>
  resetNotifications: () => void
  isRunning: () => boolean
  isPaused: () => boolean
  getCurrentVersion: () => string
  getLatestVersion: () => string
}

export const DEFAULT_FLOWDESK_VERSION_MANIFEST_URL = '/static/flowdesk/version.json'
export const DEFAULT_FLOWDESK_VERSION_INTERVAL_MS = 5 * 60 * 1000

/** Parse and validate a `version.json` payload, returning null on invalid or missing version fields. */
export function parseVersionManifest(payload: unknown): FlowDeskVersionManifest | null {
  if (!payload || typeof payload !== 'object' || Array.isArray(payload)) {
    return null
  }
  const record = payload as Record<string, unknown>
  const version = typeof record.version === 'string' ? record.version.trim() : ''
  if (!version) {
    return null
  }
  const builtAt = typeof record.builtAt === 'string' && record.builtAt.trim()
    ? record.builtAt.trim()
    : undefined
  return {
    version,
    ...(builtAt ? { builtAt } : {})
  }
}

/** Append a cache-busting query parameter to the manifest URL. */
export function buildVersionManifestUrl(manifestUrl: string, timestamp: number): string {
  const base = manifestUrl || DEFAULT_FLOWDESK_VERSION_MANIFEST_URL
  const sep = base.includes('?') ? '&' : '?'
  return `${base}${sep}t=${encodeURIComponent(String(timestamp))}`
}

/** Read the currently loaded FlowDesk asset version from `<meta name="flowdesk-version">` or entry script `?v=`. */
export function resolveFlowDeskRuntimeVersion(doc?: Document | null): string {
  const targetDoc = doc === undefined ? (typeof document !== 'undefined' ? document : null) : doc
  if (!targetDoc) {
    return ''
  }

  const meta = typeof targetDoc.querySelector === 'function'
    ? targetDoc.querySelector('meta[name="flowdesk-version"]')
    : null
  const metaVersion = meta?.getAttribute?.('content')?.trim() || ''
  if (metaVersion) {
    return metaVersion
  }

  const scripts = targetDoc.scripts ? Array.from(targetDoc.scripts) : []
  const baseHref = typeof window !== 'undefined' && window.location?.href
    ? window.location.href
    : 'https://flowdesk.local/'
  for (let i = scripts.length - 1; i >= 0; i -= 1) {
    const src = scripts[i]?.getAttribute?.('src') || ''
    if (!src) {
      continue
    }
    try {
      const url = new URL(src, baseHref)
      if (/\/flowdesk\.(?:umd|es)\.js$/i.test(url.pathname)) {
        const versionParam = url.searchParams.get('v')?.trim() || ''
        if (versionParam) {
          return versionParam
        }
      }
    } catch {
      // Ignore malformed script URLs.
    }
  }
  return ''
}

/**
 * Create a lightweight front-end version update checker that compares `version.json`
 * against the active runtime version, deduplicates update notifications, degrades silently
 * on network/parse failures, and pauses polling while the document is hidden.
 */
export function createFlowDeskVersionChecker(
  options: FlowDeskVersionCheckerOptions = {}
): FlowDeskVersionChecker {
  const manifestUrl = options.manifestUrl || DEFAULT_FLOWDESK_VERSION_MANIFEST_URL
  const intervalMs = Math.max(1000, Number(options.intervalMs ?? DEFAULT_FLOWDESK_VERSION_INTERVAL_MS))
  const checkOnStart = options.checkOnStart !== false
  const checkOnVisible = options.checkOnVisible !== false
  const fetchFn = options.fetchImpl ?? (typeof fetch === 'function' ? fetch : undefined)
  const visibilitySource: FlowDeskVisibilitySource | null =
    options.visibilitySource !== undefined
      ? options.visibilitySource
      : (typeof document !== 'undefined' ? document : null)
  const timerAdapter: FlowDeskVersionTimerAdapter = options.timers ?? {
    setInterval: (handler, timeout) => globalThis.setInterval(handler, timeout),
    clearInterval: (id) => globalThis.clearInterval(id)
  }
  const nowFn = options.now ?? (() => Date.now())

  let baselineVersion = (options.currentVersion ?? resolveFlowDeskRuntimeVersion()).trim()
  let latestVersion = baselineVersion
  const notifiedVersions = new Set<string>()

  let started = false
  let timerId: ReturnType<typeof setInterval> | null = null
  let inFlightCheck: Promise<FlowDeskVersionCheckResult> | null = null
  let activeAbortController: AbortController | null = null

  function isHidden(): boolean {
    return Boolean(visibilitySource?.hidden)
  }

  function clearPollingTimer() {
    if (timerId !== null) {
      timerAdapter.clearInterval(timerId)
      timerId = null
    }
  }

  function ensurePollingTimer() {
    if (!started || isHidden() || timerId !== null) {
      return
    }
    timerId = timerAdapter.setInterval(() => {
      void checkNow({ skipIfHidden: true })
    }, intervalMs)
  }

  function handleVisibilityChange() {
    if (!started) {
      return
    }
    if (isHidden()) {
      clearPollingTimer()
      if (activeAbortController) {
        activeAbortController.abort()
        activeAbortController = null
      }
      return
    }
    ensurePollingTimer()
    if (checkOnVisible) {
      void checkNow({ skipIfHidden: true })
    }
  }

  async function runSingleCheck(skipIfHidden: boolean): Promise<FlowDeskVersionCheckResult> {
    if (skipIfHidden && isHidden()) {
      return {
        status: 'skipped-hidden',
        hasUpdate: false,
        currentVersion: baselineVersion,
        latestVersion,
        notified: false
      }
    }

    if (!fetchFn) {
      return {
        status: 'error',
        hasUpdate: false,
        currentVersion: baselineVersion,
        latestVersion,
        notified: false
      }
    }

    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null
    activeAbortController = controller

    try {
      const response = await fetchFn(buildVersionManifestUrl(manifestUrl, nowFn()), {
        method: 'GET',
        cache: 'no-store',
        credentials: 'same-origin',
        ...(controller ? { signal: controller.signal } : {})
      })
      if (!response || !response.ok) {
        return {
          status: 'error',
          hasUpdate: false,
          currentVersion: baselineVersion,
          latestVersion,
          notified: false
        }
      }

      const payload: unknown = await response.json()
      const manifest = parseVersionManifest(payload)
      if (!manifest) {
        return {
          status: 'error',
          hasUpdate: false,
          currentVersion: baselineVersion,
          latestVersion,
          notified: false
        }
      }

      latestVersion = manifest.version

      if (!baselineVersion) {
        baselineVersion = manifest.version
        return {
          status: 'initialized',
          hasUpdate: false,
          currentVersion: baselineVersion,
          latestVersion: manifest.version,
          builtAt: manifest.builtAt,
          notified: false
        }
      }

      if (manifest.version === baselineVersion) {
        return {
          status: 'up-to-date',
          hasUpdate: false,
          currentVersion: baselineVersion,
          latestVersion: manifest.version,
          builtAt: manifest.builtAt,
          notified: false
        }
      }

      let notified = false
      if (!notifiedVersions.has(manifest.version)) {
        notifiedVersions.add(manifest.version)
        notified = true
        options.onUpdateAvailable?.({
          currentVersion: baselineVersion,
          latestVersion: manifest.version,
          builtAt: manifest.builtAt
        })
      }

      return {
        status: 'update-available',
        hasUpdate: true,
        currentVersion: baselineVersion,
        latestVersion: manifest.version,
        builtAt: manifest.builtAt,
        notified
      }
    } catch {
      // Network errors, offline states, aborts and malformed JSON degrade silently.
      return {
        status: 'error',
        hasUpdate: false,
        currentVersion: baselineVersion,
        latestVersion,
        notified: false
      }
    } finally {
      if (activeAbortController === controller) {
        activeAbortController = null
      }
    }
  }

  function checkNow(callOptions: { skipIfHidden?: boolean } = {}): Promise<FlowDeskVersionCheckResult> {
    if (callOptions.skipIfHidden && isHidden()) {
      return Promise.resolve({
        status: 'skipped-hidden',
        hasUpdate: false,
        currentVersion: baselineVersion,
        latestVersion,
        notified: false
      })
    }
    if (inFlightCheck) {
      return inFlightCheck
    }
    inFlightCheck = runSingleCheck(Boolean(callOptions.skipIfHidden)).finally(() => {
      inFlightCheck = null
    })
    return inFlightCheck
  }

  function start() {
    if (started) {
      return
    }
    started = true
    visibilitySource?.addEventListener('visibilitychange', handleVisibilityChange)
    if (!isHidden()) {
      ensurePollingTimer()
      if (checkOnStart) {
        void checkNow({ skipIfHidden: true })
      }
    }
  }

  function stop() {
    if (!started && timerId === null) {
      return
    }
    started = false
    clearPollingTimer()
    visibilitySource?.removeEventListener('visibilitychange', handleVisibilityChange)
    if (activeAbortController) {
      activeAbortController.abort()
      activeAbortController = null
    }
  }

  function resetNotifications() {
    notifiedVersions.clear()
  }

  return {
    start,
    stop,
    checkNow,
    resetNotifications,
    isRunning: () => started && timerId !== null,
    isPaused: () => started && timerId === null && isHidden(),
    getCurrentVersion: () => baselineVersion,
    getLatestVersion: () => latestVersion
  }
}
