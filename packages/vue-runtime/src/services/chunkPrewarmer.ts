/**
 * Proactive multi-tier JS chunk prewarmer for DeckCore heavy async components.
 *
 * Prewarms heavy modals, drawers, editors, charts, and custom pages in three tiers:
 * 1. Early staged idle prewarm right after admin/portal mount (bounded concurrency = 2).
 * 2. Viewport-entry prewarm via shared IntersectionObserver (latest guarantee: as soon
 *    as an entry trigger scrolls into view, its chunk is warmed).
 * 3. Pointer-hover / keyboard-focus intent prewarm (`prewarmChunk(key)`).
 */
import { resolveCustomPage, hasCustomPage } from '../custom-pages/registry'

export type PrewarmChunkKey =
  | 'schema-page'
  | 'form-dialog'
  | 'command-palette'
  | 'notification-drawer'
  | 'change-password'
  | 'doc-center'
  | 'data-export'
  | 'permission-mindmap'
  | 'dev-toolbox'
  | 'theme-workshop'
  | 'task-center'
  | 'doc-editor'
  | 'copilot-drawer'
  | 'report-chart'
  | 'range-chart'

type ChunkLoader = () => Promise<unknown>

const CHUNK_LOADERS: Record<PrewarmChunkKey, ChunkLoader> = {
  'schema-page': () => import('../components/schema/DeckCoreSchemaPage.vue'),
  'form-dialog': () => import('../components/schema/DeckCoreFormDialog.vue'),
  'command-palette': () => import('../components/layout/DeckCoreCommandPalette.vue'),
  'notification-drawer': () => import('../components/layout/DeckCoreNotificationDrawer.vue'),
  'change-password': () => import('../components/auth/DeckCoreChangePasswordDialog.vue'),
  'doc-center': () => (hasCustomPage('flowdesk.doc-center') ? resolveCustomPage('flowdesk.doc-center') : Promise.resolve()),
  'data-export': () => (hasCustomPage('flowdesk.data-export') ? resolveCustomPage('flowdesk.data-export') : Promise.resolve()),
  'permission-mindmap': () => (hasCustomPage('flowdesk.permission-mindmap') ? resolveCustomPage('flowdesk.permission-mindmap') : Promise.resolve()),
  'dev-toolbox': () => (hasCustomPage('flowdesk.dev-toolbox') ? resolveCustomPage('flowdesk.dev-toolbox') : Promise.resolve()),
  'theme-workshop': () => (hasCustomPage('flowdesk.theme-workshop') ? resolveCustomPage('flowdesk.theme-workshop') : Promise.resolve()),
  'task-center': () => (hasCustomPage('flowdesk.task-center') ? resolveCustomPage('flowdesk.task-center') : Promise.resolve()),
  'doc-editor': () => Promise.resolve(),
  'copilot-drawer': () => Promise.resolve(),
  'report-chart': () => import('../components/schema/DeckCoreReportChartPanel.vue'),
  'range-chart': () => import('../components/schema/DeckCoreRangeChartDialog.vue')
}

const PREWARM_WAVES: ReadonlyArray<ReadonlyArray<PrewarmChunkKey>> = [
  ['schema-page', 'form-dialog', 'command-palette'],
  ['doc-center', 'data-export', 'permission-mindmap', 'notification-drawer', 'dev-toolbox', 'theme-workshop', 'task-center', 'change-password'],
  ['doc-editor', 'copilot-drawer', 'report-chart', 'range-chart']
]

const warmedPromises = new Map<PrewarmChunkKey, Promise<void>>()
let idleScheduleStarted = false

function isSaveDataEnabled(): boolean {
  if (typeof navigator === 'undefined') return false
  const conn = (navigator as Navigator & { connection?: { saveData?: boolean } }).connection
  return Boolean(conn?.saveData)
}

function scheduleIdle(task: () => void, fallbackDelayMs: number) {
  if (typeof window === 'undefined') return
  const ric = (window as Window & {
    requestIdleCallback?: (cb: () => void, opts?: { timeout: number }) => number
  }).requestIdleCallback
  if (typeof ric === 'function') {
    ric(task, { timeout: Math.max(120, fallbackDelayMs + 300) })
  } else {
    window.setTimeout(task, fallbackDelayMs)
  }
}

/** Idempotently prewarm one heavy async JS chunk. Never throws to callers. */
export function prewarmChunk(key: PrewarmChunkKey): Promise<void> {
  const existing = warmedPromises.get(key)
  if (existing) {
    return existing
  }
  const loader = CHUNK_LOADERS[key]
  if (!loader) {
    return Promise.resolve()
  }
  const promise = Promise.resolve()
    .then(() => loader())
    .then(() => undefined)
    .catch(() => {
      // Allow a retry on real user click if a transient network error occurred during prewarm.
      warmedPromises.delete(key)
    })
  warmedPromises.set(key, promise)
  return promise
}

/** Prewarm a list of chunks with bounded concurrency so UI remains 60fps. */
async function prewarmBatch(keys: ReadonlyArray<PrewarmChunkKey>, concurrency = 2): Promise<void> {
  let cursor = 0
  const workers = Array.from({ length: Math.min(concurrency, keys.length) }, async () => {
    while (cursor < keys.length) {
      const nextKey = keys[cursor]
      cursor += 1
      await prewarmChunk(nextKey)
    }
  })
  await Promise.all(workers)
}

/**
 * Start early staged prewarming immediately after shell mount.
 * Safe to call multiple times; runs only once per runtime lifecycle.
 */
export function startAdminChunkPrewarm(): void {
  if (idleScheduleStarted || typeof window === 'undefined' || isSaveDataEnabled()) {
    return
  }
  idleScheduleStarted = true
  // Wave 1 starts right after first paint (~80ms), then Waves 2 & 3 cascade during idle time.
  window.setTimeout(() => {
    scheduleIdle(() => {
      void prewarmBatch(PREWARM_WAVES[0], 2).then(() => {
        scheduleIdle(() => {
          void prewarmBatch(PREWARM_WAVES[1], 2).then(() => {
            scheduleIdle(() => {
              void prewarmBatch(PREWARM_WAVES[2], 2)
            }, 400)
          })
        }, 200)
      })
    }, 80)
  }, 80)
}

/** Map a custom page key (e.g. `flowdesk.doc-center`) to its prewarm chunk key if known. */
export function prewarmCustomPageKey(customPageKey?: string): void {
  const normalized = String(customPageKey || '').trim()
  if (!normalized) return
  if (hasCustomPage(normalized)) {
    void resolveCustomPage(normalized).catch(() => undefined)
  }
}

/**
 * Observe a container and prewarm any `[data-dc-prewarm="<chunkKey>"]` trigger
 * as soon as it enters the viewport (latest-possible prewarm guarantee).
 */
export function observePrewarmTriggers(rootEl: HTMLElement | null): () => void {
  if (!rootEl || typeof window === 'undefined' || typeof IntersectionObserver === 'undefined' || isSaveDataEnabled()) {
    return () => {}
  }
  const observer = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (!entry.isIntersecting) continue
      const key = (entry.target as HTMLElement).dataset.dcPrewarm as PrewarmChunkKey | undefined
      if (key && key in CHUNK_LOADERS) {
        void prewarmChunk(key)
      }
      observer.unobserve(entry.target)
    }
  }, { rootMargin: '80px' })

  const targets = rootEl.querySelectorAll<HTMLElement>('[data-dc-prewarm]')
  targets.forEach((el) => observer.observe(el))
  return () => observer.disconnect()
}
