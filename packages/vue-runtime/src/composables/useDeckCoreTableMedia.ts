/** Coordinate media thumbnail throttling, cache updates, and media preview navigation. */
import type { ComputedRef, Ref } from 'vue'
import {
  computed,
  h,
  ref,
  type VNode
} from 'vue'
import type { FlowDeskColumn } from '../schema/types'
import type { TableCellFormatCache } from '../services/tableCellFormat'
import {
  buildMediaPreviewCollection,
  buildMediaPreviewMetaBadges,
  videoPreviewThumbSrc,
  type FlowDeskMediaPreviewItem
} from '../services/tableCellFormat'
import { sharedVideoThumbnailCache } from '../services/videoThumbnailCache'
import type { UseDeckCoreTableVirtualRenderingReturn } from './useDeckCoreTableVirtualRendering'

export interface UseDeckCoreTableMediaOptions {
  tableActive: Ref<boolean>
  mediaPreview: Ref<{
    visible: boolean
    title: string
    video: string
    image: string
    detailUrl: string
    needManageId: string
    width: number
    height: number
    duration: number
    size: number
    columnKey: string
    columnTitle: string
    rowIndex: number
  }>
  props: Readonly<{
    rows: Array<Record<string, unknown>>
  }>
  cellFormatCache: TableCellFormatCache
  virtualRendering: Pick<UseDeckCoreTableVirtualRenderingReturn, 'hasMediaColumn' | 'virtualTableEnabled'>
}

export interface UseDeckCoreTableMediaReturn {
  mediaScrolling: Ref<boolean>
  rapidMediaScrolling: Ref<boolean>
  videoFallbackSettling: Ref<boolean>
  videoThumbRevision: Ref<number>
  failedMediaThumbUrls: Ref<Set<string>>
  noteRapidMediaScroll: () => void
  shouldDeferMediaThumb: (url: string) => boolean
  markMediaThumbLoaded: (url: string) => void
  openMediaPreview: (row: Record<string, unknown>, column: FlowDeskColumn) => void
  renderVirtualMediaThumb: (src: string, alt: string, isVideo: boolean) => VNode
  renderMediaPlayBadge: () => VNode
  renderVirtualVideoThumb: (videoUrl: string) => VNode
  stepMediaPreview: (delta: -1 | 1) => void
  mediaPreviewItems: Ref<{
    rowIndex: number
    title: string
    video: string
    image: string
    detailUrl: string
    needManageId: string
    width: number
    height: number
    duration: number
    size: number
  }[]>
  mediaPreviewPosition: ComputedRef<number>
  mediaPreviewMetaBadges: ComputedRef<string[]>
  handleMediaPreviewVideoMeta: (event: Event) => void
  handleMediaPreviewImageLoad: (event: Event) => void
  canStepMediaPreview: (delta: -1 | 1) => boolean
  resetMediaScrolling: () => void
  disposeMediaThumbnails: () => void
}

/**
 * Coordinate media thumbnail throttling, cache updates, and media preview navigation.
 * @param options Preview state, source rows, shared format cache, and table activity/virtualization state.
 * @returns Thumbnail renderers, preview navigation, and explicit scroll/cache cleanup operations.
 */
export function useDeckCoreTableMedia(options: UseDeckCoreTableMediaOptions): UseDeckCoreTableMediaReturn {
  let rapidMediaScrollTimer = 0
  let rapidMediaScrollWindowTimer = 0
  let videoFallbackSettleTimer = 0
  let rapidMediaScrollBurstCount = 0
  let videoThumbNotifyRaf = 0
  const rapidMediaScrolling = ref(false)
  const mediaScrolling = ref(false)
  const videoFallbackSettling = ref(false)
  const videoThumbRevision = ref(0)
  const loadedMediaThumbUrls = new Set<string>()
  const unsubscribeVideoThumbCache = sharedVideoThumbnailCache.subscribe(() => {
    if (!options.virtualRendering.hasMediaColumn.value || !options.tableActive.value || videoThumbNotifyRaf)
      return
    videoThumbNotifyRaf = window.requestAnimationFrame(() => {
      videoThumbNotifyRaf = 0
      videoThumbRevision.value += 1
    })
  })
  const failedMediaThumbUrls = ref<Set<string>>(new Set())
  const mediaPreviewItems = ref<FlowDeskMediaPreviewItem[]>([])

  const mediaPreviewPosition = computed(() => {
    if (!mediaPreviewItems.value.length || options.mediaPreview.value.rowIndex < 0)
      return -1
    return mediaPreviewItems.value.findIndex((item) => item.rowIndex === options.mediaPreview.value.rowIndex)
  })

  const mediaPreviewMetaBadges = computed(() => buildMediaPreviewMetaBadges(options.mediaPreview.value))

  function handleMediaPreviewVideoMeta(event: Event) {
    const video = event.target as HTMLVideoElement | null
    if (!video)
      return
    const nextWidth = video.videoWidth || options.mediaPreview.value.width
    const nextHeight = video.videoHeight || options.mediaPreview.value.height
    const nextDuration = Number.isFinite(video.duration) && video.duration > 0
      ? video.duration
      : options.mediaPreview.value.duration
    options.mediaPreview.value = {
      ...options.mediaPreview.value,
      width: nextWidth,
      height: nextHeight,
      duration: nextDuration
    }
  }

  function handleMediaPreviewImageLoad(event: Event) {
    const img = event.target as HTMLImageElement | null
    if (!img)
      return
    const nextWidth = img.naturalWidth || options.mediaPreview.value.width
    const nextHeight = img.naturalHeight || options.mediaPreview.value.height
    options.mediaPreview.value = {
      ...options.mediaPreview.value,
      width: nextWidth,
      height: nextHeight
    }
  }

  function markMediaThumbLoaded(url: string) {
    if (!url)
      return
    if (loadedMediaThumbUrls.size >= 2000) {
      loadedMediaThumbUrls.clear()
    }
    loadedMediaThumbUrls.add(url)
  }

  function markMediaThumbFailed(url: string) {
    if (!url || failedMediaThumbUrls.value.has(url))
      return
    const next = new Set(failedMediaThumbUrls.value)
    if (next.size >= 1000) {
      next.clear()
    }
    next.add(url)
    failedMediaThumbUrls.value = next
  }

  function shouldDeferMediaThumb(url: string) {
    return rapidMediaScrolling.value && !loadedMediaThumbUrls.has(url)
  }

  function noteRapidMediaScroll() {
    if (!options.virtualRendering.hasMediaColumn.value || !options.virtualRendering.virtualTableEnabled.value) {
      return
    }
    if (!mediaScrolling.value) {
      mediaScrolling.value = true
      sharedVideoThumbnailCache.setPaused(true)
    }
    if (!videoFallbackSettling.value) {
      videoFallbackSettling.value = true
    }
    rapidMediaScrollBurstCount += 1
    if (!rapidMediaScrollWindowTimer) {
      rapidMediaScrollWindowTimer = window.setTimeout(() => {
        rapidMediaScrollWindowTimer = 0
        rapidMediaScrollBurstCount = 0
      }, 90)
    }
    if (rapidMediaScrollBurstCount >= 3 && !rapidMediaScrolling.value) {
      rapidMediaScrolling.value = true
    }
    if (rapidMediaScrollTimer) {
      window.clearTimeout(rapidMediaScrollTimer)
    }
    rapidMediaScrollTimer = window.setTimeout(() => {
      rapidMediaScrollTimer = 0
      rapidMediaScrollBurstCount = 0
      if (rapidMediaScrolling.value) {
        rapidMediaScrolling.value = false
      }
      if (mediaScrolling.value) {
        mediaScrolling.value = false
        sharedVideoThumbnailCache.setPaused(false)
      }
    }, 180)
    if (videoFallbackSettleTimer) {
      window.clearTimeout(videoFallbackSettleTimer)
    }
    videoFallbackSettleTimer = window.setTimeout(() => {
      videoFallbackSettleTimer = 0
      if (videoFallbackSettling.value) {
        videoFallbackSettling.value = false
      }
    }, 320)
  }

  function renderVirtualMediaThumb(src: string, alt: string, isVideo: boolean) {
    if (failedMediaThumbUrls.value.has(src)) {
      return h('span', { class: 'fd-table-media-placeholder fd-table-media-placeholder--fallback' }, isVideo ? '' : '图片')
    }
    if (shouldDeferMediaThumb(src)) {
      return h('span', {
        class: isVideo ? 'fd-table-media-placeholder fd-table-media-placeholder--video' : 'fd-table-media-placeholder',
        'aria-hidden': 'true'
      })
    }
    return h('img', {
      class: 'fd-table-media-thumb',
      src,
      alt,
      width: 68,
      height: 36,
      loading: 'lazy',
      decoding: 'async',
      fetchpriority: 'low',
      referrerpolicy: 'no-referrer',
      onLoad: () => markMediaThumbLoaded(src),
      onError: () => markMediaThumbFailed(src)
    })
  }

  function resolveRegularVideoThumb(videoUrl: string) {
    void videoThumbRevision.value
    return sharedVideoThumbnailCache.resolve(videoUrl)
  }

  function handleVideoThumbImageLoad(videoUrl: string, resolved: {
    kind: string
    src?: string
    isOssSnapshot?: boolean
  }) {
    if (resolved.src) {
      markMediaThumbLoaded(resolved.src)
    }
    if (resolved.isOssSnapshot) {
      sharedVideoThumbnailCache.markOssSnapshotLoaded(videoUrl)
    }
  }

  function handleVideoThumbImageError(videoUrl: string, resolved: {
    kind: string
    src?: string
    isOssSnapshot?: boolean
  }) {
    if (resolved.isOssSnapshot) {
      sharedVideoThumbnailCache.markOssSnapshotFailed(videoUrl)
      return
    }
    if (resolved.src) {
      markMediaThumbFailed(resolved.src)
    }
  }

  function renderVirtualVideoThumb(videoUrl: string) {
    void videoThumbRevision.value
    if (failedMediaThumbUrls.value.has(videoUrl)) {
      return h('span', { class: 'fd-table-media-placeholder fd-table-media-placeholder--video', 'aria-hidden': 'true' })
    }
    const resolved = sharedVideoThumbnailCache.resolve(videoUrl)
    if (resolved.kind === 'image') {
      // Captured in-memory JPEG frames render immediately even during rapid scroll
      // unloaded OSS snapshot URLs defer only during rapid scroll bursts.
      if (resolved.isOssSnapshot && shouldDeferMediaThumb(resolved.src)) {
        return h('span', { class: 'fd-table-media-placeholder fd-table-media-placeholder--video', 'aria-hidden': 'true' })
      }
      return h('img', {
        class: 'fd-table-media-thumb',
        src: resolved.src,
        alt: '视频预览',
        width: 68,
        height: 36,
        loading: 'lazy',
        decoding: 'async',
        fetchpriority: 'low',
        referrerpolicy: 'no-referrer',
        onLoad: () => handleVideoThumbImageLoad(videoUrl, resolved),
        onError: () => handleVideoThumbImageError(videoUrl, resolved)
      })
    }
    if (resolved.kind === 'pending' || mediaScrolling.value || videoFallbackSettling.value || !options.tableActive.value) {
      // Never spin up a raw <video> decoder while scrolling, settling, deactivated, or while capture/probe is pending.
      return h('span', { class: 'fd-table-media-placeholder fd-table-media-placeholder--video', 'aria-hidden': 'true' })
    }
    return h('video', {
      class: 'fd-table-media-thumb fd-table-media-video-thumb',
      src: videoPreviewThumbSrc(videoUrl),
      preload: 'metadata',
      muted: true,
      playsinline: true,
      disablepictureinpicture: true,
      onLoadeddata: () => markMediaThumbLoaded(videoUrl),
      onLoadedmetadata: () => markMediaThumbLoaded(videoUrl),
      onError: () => markMediaThumbFailed(videoUrl)
    })
  }

  function renderMediaPlayBadge() {
    return h('span', { class: 'fd-table-media-play', 'aria-hidden': 'true' }, [
      h('span', { class: 'fd-table-media-play__icon' })
    ])
  }

  function openMediaPreview(row: Record<string, unknown>, column: FlowDeskColumn) {
    const collection = buildMediaPreviewCollection(options.props.rows, row, column, options.cellFormatCache)
    if (!collection) {
      return
    }
    mediaPreviewItems.value = collection.items
    const current = collection.current
    options.mediaPreview.value = {
      visible: true,
      title: current.title,
      video: current.video,
      image: current.image,
      detailUrl: current.detailUrl,
      needManageId: current.needManageId,
      width: current.width,
      height: current.height,
      duration: current.duration,
      size: current.size,
      columnKey: column.key,
      columnTitle: column.title,
      rowIndex: current.rowIndex
    }
  }

  function canStepMediaPreview(delta: -1 | 1): boolean {
    const pos = mediaPreviewPosition.value
    if (pos < 0)
      return false
    const nextPos = pos + delta
    return nextPos >= 0 && nextPos < mediaPreviewItems.value.length
  }

  function stepMediaPreview(delta: -1 | 1) {
    const pos = mediaPreviewPosition.value
    if (pos < 0)
      return
    const next = mediaPreviewItems.value[pos + delta]
    if (!next)
      return
    options.mediaPreview.value = {
      ...options.mediaPreview.value,
      visible: true,
      title: next.title,
      video: next.video,
      image: next.image,
      detailUrl: next.detailUrl,
      needManageId: next.needManageId,
      width: next.width,
      height: next.height,
      duration: next.duration,
      size: next.size,
      rowIndex: next.rowIndex
    }
  }

  function resetMediaScrolling() {
    if (rapidMediaScrollTimer) {
      window.clearTimeout(rapidMediaScrollTimer)
      rapidMediaScrollTimer = 0
    }
    if (rapidMediaScrollWindowTimer) {
      window.clearTimeout(rapidMediaScrollWindowTimer)
      rapidMediaScrollWindowTimer = 0
    }
    if (videoFallbackSettleTimer) {
      window.clearTimeout(videoFallbackSettleTimer)
      videoFallbackSettleTimer = 0
    }
    const wasMediaScrolling = mediaScrolling.value
    rapidMediaScrollBurstCount = 0
    rapidMediaScrolling.value = false
    mediaScrolling.value = false
    videoFallbackSettling.value = false
    if (wasMediaScrolling) {
      sharedVideoThumbnailCache.setPaused(false)
    }
  }

  function disposeMediaThumbnails() {
    unsubscribeVideoThumbCache()
    if (videoThumbNotifyRaf) {
      window.cancelAnimationFrame(videoThumbNotifyRaf)
      videoThumbNotifyRaf = 0
    }
  }

  return {
    mediaScrolling,
    rapidMediaScrolling,
    videoFallbackSettling,
    videoThumbRevision,
    failedMediaThumbUrls,
    noteRapidMediaScroll,
    shouldDeferMediaThumb,
    markMediaThumbLoaded,
    openMediaPreview,
    renderVirtualMediaThumb,
    renderMediaPlayBadge,
    renderVirtualVideoThumb,
    stepMediaPreview,
    mediaPreviewItems,
    mediaPreviewPosition,
    mediaPreviewMetaBadges,
    handleMediaPreviewVideoMeta,
    handleMediaPreviewImageLoad,
    canStepMediaPreview,
    resetMediaScrolling,
    disposeMediaThumbnails
  }
}
