/**
 * 3-tier video thumbnail resolver & in-memory frame cache for high-FPS virtual tables.
 *
 * Why: Virtual tables recycle DOM nodes on scroll. Mounting raw `<video>` elements inside
 * recycled rows destroys and recreates browser media decoders on every pass.
 *
 * Strategy:
 * 1) Tier 1 (Zero `<video>`): For hosts supporting Aliyun OSS video snapshot
 *    (`?x-oss-process=video/snapshot,t_100,f_jpg,w_160,m_fast`), serve a tiny cached JPEG `<img>`.
 *    Support is probed lazily once per origin (known `.aliyuncs.com` hosts skip probing).
 * 2) Tier 2 (Single-shot offscreen capture): For non-OSS hosts that allow CORS, decode each
 *    unique video ONCE in a throttled (max 2 concurrent) idle queue, draw a tiny 136x72 JPEG
 *    frame into an in-memory LRU cache, and render pure `<img>` on all subsequent scrolls.
 * 3) Tier 3 (Idle `<video>` fallback): When neither OSS snapshot nor CORS capture works,
 *    caller renders `<video preload="metadata">` ONLY while scrolling is idle.
 */

export type VideoThumbResolution =
  | { kind: 'image'; src: string; isOssSnapshot: boolean }
  | { kind: 'video-fallback' }
  | { kind: 'pending' }

const MAX_CACHED_FRAMES = 400
const MAX_CONCURRENT_CAPTURES = 2
const CAPTURE_WIDTH = 136
const CAPTURE_HEIGHT = 72
const CAPTURE_TIMEOUT_MS = 6000
const OSS_SNAPSHOT_QUERY = 'x-oss-process=video/snapshot,t_100,f_jpg,w_160,m_fast'

export function buildOssSnapshotUrl(videoUrl: string): string | null {
  const trimmed = String(videoUrl || '').trim()
  if (!trimmed || !/^https?:\/\//i.test(trimmed)) return null
  if (trimmed.includes('x-oss-process=')) return null
  const hashIndex = trimmed.indexOf('#')
  const base = hashIndex >= 0 ? trimmed.slice(0, hashIndex) : trimmed
  // Signed URLs (e.g. OSS/S3/COS pre-signed query params) reject appended query parameters.
  if (base.includes('?')) return null
  if (!/\.(mp4|mov|webm|m4v|mkv)$/i.test(base)) return null
  return `${base}?${OSS_SNAPSHOT_QUERY}`
}

export function extractOrigin(url: string): string {
  try {
    return new URL(url).origin.toLowerCase()
  } catch {
    return ''
  }
}

export function isKnownOssHost(origin: string): boolean {
  return /\.aliyuncs\.com$/i.test(origin)
}

export function createVideoThumbnailCache() {
  // LRU cache: videoUrl -> data:image/jpeg;base64,...
  const capturedFrames = new Map<string, string>()
  // Per-origin capability cache: undefined = unknown, true = supported, false = unsupported
  const ossSupportByOrigin = new Map<string, boolean>()
  // Ensure at most one OSS snapshot probe is in-flight per unknown origin so 15+ visible rows
  // never simultaneously download full MP4 files when a CDN strips ?x-oss-process query params.
  const ossProbingUrlByOrigin = new Map<string, string>()
  const corsCaptureByOrigin = new Map<string, boolean>()
  // Individual URL failures for OSS snapshot or capture
  const failedOssUrls = new Set<string>()
  const failedCaptureUrls = new Set<string>()
  // Pending / active capture tracking
  const pendingQueue: string[] = []
  const queuedSet = new Set<string>()
  const activeSet = new Set<string>()
  const listeners = new Set<() => void>()

  let paused = false
  let sharedCanvas: HTMLCanvasElement | null = null

  function notify() {
    for (const listener of listeners) {
      listener()
    }
  }

  function rememberFrame(videoUrl: string, dataUrl: string) {
    if (capturedFrames.has(videoUrl)) {
      capturedFrames.delete(videoUrl)
    } else if (capturedFrames.size >= MAX_CACHED_FRAMES) {
      const oldestKey = capturedFrames.keys().next().value
      if (oldestKey !== undefined) {
        capturedFrames.delete(oldestKey)
      }
    }
    capturedFrames.set(videoUrl, dataUrl)
  }

  function getCachedFrame(videoUrl: string): string | undefined {
    const hit = capturedFrames.get(videoUrl)
    if (hit) {
      // Touch LRU order
      capturedFrames.delete(videoUrl)
      capturedFrames.set(videoUrl, hit)
    }
    return hit
  }

  function resolve(videoUrl: string): VideoThumbResolution {
    if (!videoUrl) return { kind: 'video-fallback' }

    // 1) Already captured in memory -> instant <img> even during rapid scrolling
    const cached = getCachedFrame(videoUrl)
    if (cached) {
      return { kind: 'image', src: cached, isOssSnapshot: false }
    }

    const origin = extractOrigin(videoUrl)
    const ossUrl = buildOssSnapshotUrl(videoUrl)
    if (ossUrl && origin && !failedOssUrls.has(videoUrl)) {
      const support = ossSupportByOrigin.get(origin)
      if (support === true || (support === undefined && isKnownOssHost(origin))) {
        return { kind: 'image', src: ossUrl, isOssSnapshot: true }
      }
      if (support === undefined) {
        // Optimistically probe OSS snapshot with at most ONE URL per unknown origin.
        const probingUrl = ossProbingUrlByOrigin.get(origin)
        if (!probingUrl || probingUrl === videoUrl) {
          ossProbingUrlByOrigin.set(origin, videoUrl)
          return { kind: 'image', src: ossUrl, isOssSnapshot: true }
        }
        return { kind: 'pending' }
      }
    }

    // 2) If CORS frame capture hasn't been ruled out for this origin/URL, queue background capture
    if (origin && corsCaptureByOrigin.get(origin) !== false && !failedCaptureUrls.has(videoUrl)) {
      enqueueCapture(videoUrl)
      return { kind: 'pending' }
    }

    // 3) Fallback to idle-only <video> element
    return { kind: 'video-fallback' }
  }

  function markOssSnapshotLoaded(videoUrl: string) {
    const origin = extractOrigin(videoUrl)
    if (origin) {
      const wasUnknown = ossSupportByOrigin.get(origin) !== true
      ossSupportByOrigin.set(origin, true)
      ossProbingUrlByOrigin.delete(origin)
      if (wasUnknown) {
        notify()
      }
    }
  }

  function markOssSnapshotFailed(videoUrl: string) {
    failedOssUrls.add(videoUrl)
    const origin = extractOrigin(videoUrl)
    if (origin) {
      if (ossProbingUrlByOrigin.get(origin) === videoUrl) {
        ossProbingUrlByOrigin.delete(origin)
      }
      if (ossSupportByOrigin.get(origin) !== true) {
        // Only mark origin unsupported if we haven't previously confirmed it works on this origin.
        ossSupportByOrigin.set(origin, false)
      }
    }
    if (origin && corsCaptureByOrigin.get(origin) !== false && !failedCaptureUrls.has(videoUrl)) {
      enqueueCapture(videoUrl)
    }
    notify()
  }

  function enqueueCapture(videoUrl: string) {
    if (
      typeof document === 'undefined'
      || capturedFrames.has(videoUrl)
      || failedCaptureUrls.has(videoUrl)
      || queuedSet.has(videoUrl)
      || activeSet.has(videoUrl)
    ) {
      return
    }
    const origin = extractOrigin(videoUrl)
    if (origin && corsCaptureByOrigin.get(origin) === false) {
      return
    }
    // Prioritize most recently requested (currently visible in viewport) videos
    queuedSet.add(videoUrl)
    pendingQueue.unshift(videoUrl)
    if (pendingQueue.length > 60) {
      const dropped = pendingQueue.pop()
      if (dropped) queuedSet.delete(dropped)
    }
    pumpQueue()
  }

  function setPaused(nextPaused: boolean) {
    if (paused === nextPaused) return
    paused = nextPaused
    if (!paused) {
      pumpQueue()
    }
  }

  function pumpQueue() {
    if (paused || typeof document === 'undefined') return
    while (activeSet.size < MAX_CONCURRENT_CAPTURES && pendingQueue.length > 0) {
      const nextUrl = pendingQueue.shift()!
      queuedSet.delete(nextUrl)
      if (capturedFrames.has(nextUrl) || failedCaptureUrls.has(nextUrl)) {
        continue
      }
      const origin = extractOrigin(nextUrl)
      if (origin && corsCaptureByOrigin.get(origin) === false) {
        continue
      }
      activeSet.add(nextUrl)
      void captureSingleFrame(nextUrl, origin)
    }
  }

  function captureSingleFrame(videoUrl: string, origin: string): Promise<void> {
    return new Promise((resolveDone) => {
      const video = document.createElement('video')
      video.crossOrigin = 'anonymous'
      video.muted = true
      video.playsInline = true
      video.preload = 'metadata'

      let settled = false
      const cleanup = () => {
        if (settled) return
        settled = true
        window.clearTimeout(timer)
        video.onloadedmetadata = null
        video.onseeked = null
        video.onloadeddata = null
        video.onerror = null
        try {
          video.pause()
          video.removeAttribute('src')
          video.load()
        } catch {
          // Ignore teardown errors.
        }
        activeSet.delete(videoUrl)
        pumpQueue()
        resolveDone()
      }

      const fail = (disableOriginCors: boolean) => {
        failedCaptureUrls.add(videoUrl)
        if (disableOriginCors && origin && corsCaptureByOrigin.get(origin) !== true) {
          corsCaptureByOrigin.set(origin, false)
        }
        cleanup()
        notify()
      }

      const captureCanvas = () => {
        if (settled) return
        const vw = video.videoWidth
        const vh = video.videoHeight
        if (!vw || !vh) {
          fail(false)
          return
        }
        try {
          if (!sharedCanvas) {
            sharedCanvas = document.createElement('canvas')
            sharedCanvas.width = CAPTURE_WIDTH
            sharedCanvas.height = CAPTURE_HEIGHT
          }
          const ctx = sharedCanvas.getContext('2d')
          if (!ctx) {
            fail(false)
            return
          }
          // Center-crop cover into 136x72 thumbnail
          const scale = Math.max(CAPTURE_WIDTH / vw, CAPTURE_HEIGHT / vh)
          const drawW = vw * scale
          const drawH = vh * scale
          const dx = (CAPTURE_WIDTH - drawW) / 2
          const dy = (CAPTURE_HEIGHT - drawH) / 2
          ctx.clearRect(0, 0, CAPTURE_WIDTH, CAPTURE_HEIGHT)
          ctx.drawImage(video, dx, dy, drawW, drawH)
          const dataUrl = sharedCanvas.toDataURL('image/jpeg', 0.72)
          if (dataUrl && dataUrl.startsWith('data:image/')) {
            if (origin) corsCaptureByOrigin.set(origin, true)
            rememberFrame(videoUrl, dataUrl)
            cleanup()
            notify()
            return
          }
          fail(false)
        } catch {
          // SecurityError (tainted canvas) means server lacks CORS headers for canvas capture
          fail(true)
        }
      }

      const timer = window.setTimeout(() => fail(false), CAPTURE_TIMEOUT_MS)

      video.onloadedmetadata = () => {
        if (settled) return
        const targetTime = Number.isFinite(video.duration) && video.duration > 0.2 ? 0.1 : 0
        if (targetTime > 0) {
          try {
            video.currentTime = targetTime
          } catch {
            captureCanvas()
          }
        }
      }
      video.onseeked = captureCanvas
      video.onloadeddata = () => {
        if (settled) return
        if (!Number.isFinite(video.duration) || video.duration <= 0.2) {
          captureCanvas()
        }
      }
      video.onerror = () => {
        // Most often caused by missing Access-Control-Allow-Origin when crossOrigin="anonymous" is set.
        fail(true)
      }

      video.src = videoUrl
    })
  }

  function subscribe(listener: () => void): () => void {
    listeners.add(listener)
    return () => {
      listeners.delete(listener)
    }
  }

  function stats() {
    return {
      cachedFrames: capturedFrames.size,
      ossOrigins: Object.fromEntries(ossSupportByOrigin.entries()),
      corsOrigins: Object.fromEntries(corsCaptureByOrigin.entries())
    }
  }

  return {
    resolve,
    markOssSnapshotLoaded,
    markOssSnapshotFailed,
    setPaused,
    subscribe,
    rememberFrame,
    stats
  }
}

export const sharedVideoThumbnailCache = createVideoThumbnailCache()
