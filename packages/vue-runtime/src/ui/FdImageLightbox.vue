<script setup lang="ts">
/** 可缩放、旋转和拖拽的媒体灯箱；浮层与键盘监听随打开状态清理。 */
import { computed, nextTick, onBeforeUnmount, shallowRef, watch } from 'vue'
import {
  getTopModalZIndex,
  useFdOverlayLayer as useBaseOverlayLayer,
  useProvideFdModalLayer
} from './lib/overlayLayer'

defineOptions({ name: 'FdImageLightbox' })

/** 一张预览图片的地址、可访问文本和可选元信息。 */
export interface FdLightboxImage {
  src: string
  alt?: string
  title?: string
  width?: number
  height?: number
  sizeText?: string
}

const open = defineModel<boolean>('open', { default: false })
const index = defineModel<number>('index', { default: 0 })
const props = withDefaults(defineProps<{
  images?: readonly FdLightboxImage[]
  src?: string
  minScale?: number
  maxScale?: number
  loop?: boolean
}>(), {
  images: () => [],
  minScale: 0.25,
  maxScale: 6,
  loop: true
})
const dialog = shallowRef<HTMLElement>()
const scale = shallowRef(1)
const rotation = shallowRef(0)
const panX = shallowRef(0)
const panY = shallowRef(0)
const naturalWidth = shallowRef(0)
const naturalHeight = shallowRef(0)
const failed = shallowRef(false)
const images = computed<readonly FdLightboxImage[]>(() => props.images.length ? props.images : props.src ? [{ src: props.src }] : [])
const safeIndex = computed(() => Math.min(Math.max(0, Math.trunc(index.value) || 0), Math.max(0, images.value.length - 1)))
const current = computed(() => images.value[safeIndex.value])
const bounds = computed(() => {
  const min = Number.isFinite(props.minScale) && props.minScale > 0 ? props.minScale : 0.25
  const max = Number.isFinite(props.maxScale) && props.maxScale >= min ? props.maxScale : Math.max(min, 6)
  return { min, max }
})

// 旧 overlay helper 未声明 modal；在本组件适配并使用既有 modal 注册表管理叠层。
function useFdOverlayLayer(_kind: 'modal') {
  const base = useBaseOverlayLayer('popover')
  const modal = useProvideFdModalLayer(() => open.value, dialog)
  return { zIndex: computed(() => Math.max(modal.modalZIndex.value, base.zIndex.value + 8)) }
}

const { zIndex } = useFdOverlayLayer('modal')
let drag: { id: number; x: number; y: number; startX: number; startY: number } | undefined
let previousFocus: HTMLElement | null = null

function reset() {
  scale.value = Math.min(bounds.value.max, Math.max(bounds.value.min, 1))
  rotation.value = 0
  panX.value = 0
  panY.value = 0
  drag = undefined
}

function zoom(factor: number) {
  scale.value = Math.min(bounds.value.max, Math.max(bounds.value.min, scale.value * factor))
}

function switchImage(delta: number) {
  const count = images.value.length
  if (!count) return
  const next = safeIndex.value + delta
  index.value = props.loop ? (next + count) % count : Math.max(0, Math.min(count - 1, next))
}

function handleLoad(event: Event) {
  const image = event.target as HTMLImageElement
  naturalWidth.value = image.naturalWidth
  naturalHeight.value = image.naturalHeight
}

function pointerDown(event: PointerEvent) {
  if (event.button !== 0 || drag) return
  const target = event.currentTarget as HTMLElement
  drag = { id: event.pointerId, x: event.clientX, y: event.clientY, startX: panX.value, startY: panY.value }
  // 分离的 DOM 节点及部分 WebView 不支持捕获，仍允许本节点内拖动。
  try {
    target.setPointerCapture?.(event.pointerId)
  } catch {
    // 图片切换与浏览器派发 pointerdown 之间可能发生节点移除。
  }
}

function pointerMove(event: PointerEvent) {
  if (!drag || drag.id !== event.pointerId) return
  panX.value = drag.startX + event.clientX - drag.x
  panY.value = drag.startY + event.clientY - drag.y
}

function pointerUp(event: PointerEvent) {
  if (!drag || drag.id !== event.pointerId) return
  drag = undefined
  const target = event.currentTarget as HTMLElement
  if (target.hasPointerCapture?.(event.pointerId)) target.releasePointerCapture(event.pointerId)
}

function handleKey(event: KeyboardEvent) {
  if (!open.value || getTopModalZIndex() > zIndex.value) return
  if (event.key === 'Tab') {
    const controls = dialog.value?.querySelectorAll<HTMLElement>('button:not(:disabled)')
    if (!controls?.length) return
    const first = controls[0]
    const last = controls[controls.length - 1]
    if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog.value)) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && (document.activeElement === last || document.activeElement === dialog.value)) {
      event.preventDefault()
      first.focus()
    }
    return
  }
  if (!['Escape', 'ArrowLeft', 'ArrowRight', '+', '=', '-', '0'].includes(event.key)) return
  event.preventDefault()
  event.stopImmediatePropagation()
  if (event.key === 'Escape') open.value = false
  if (event.key === 'ArrowLeft') switchImage(-1)
  if (event.key === 'ArrowRight') switchImage(1)
  if (event.key === '+' || event.key === '=') zoom(1.25)
  if (event.key === '-') zoom(0.8)
  if (event.key === '0') reset()
}

watch([current, open, bounds], () => {
  reset()
  naturalWidth.value = 0
  naturalHeight.value = 0
  failed.value = false
}, { immediate: true })

watch(open, async (visible) => {
  window.removeEventListener('keydown', handleKey, true)
  if (visible) {
    previousFocus = document.activeElement as HTMLElement | null
    window.addEventListener('keydown', handleKey, true)
    await nextTick()
    if (open.value) dialog.value?.focus()
  } else {
    previousFocus?.focus()
  }
}, { immediate: true })

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKey, true)
  if (open.value) previousFocus?.focus()
})
</script>

<template>
  <Teleport to="body">
    <section
      v-if="open"
      ref="dialog"
      role="dialog"
      aria-modal="true"
      :aria-label="current?.title || '图片预览'"
      tabindex="-1"
      class="fd-ui-image-lightbox"
      :style="{ zIndex }"
    >
      <header class="lightbox-toolbar">
        <div class="lightbox-caption">
          <strong>{{ current?.title || current?.alt || '图片预览' }}</strong>
          <span>{{ safeIndex + (images.length ? 1 : 0) }} / {{ images.length }}</span>
          <span v-if="naturalWidth || current?.width">
            {{ naturalWidth || current?.width }} × {{ naturalHeight || current?.height }}
          </span>
          <span v-if="current?.sizeText">{{ current.sizeText }}</span>
        </div>
        <button type="button" aria-label="缩小" @click="zoom(0.8)">−</button>
        <output aria-label="缩放比例">{{ Math.round(scale * 100) }}%</output>
        <button type="button" aria-label="放大" @click="zoom(1.25)">+</button>
        <button type="button" aria-label="重置 1:1" @click="reset">1:1</button>
        <button type="button" aria-label="向左旋转" @click="rotation -= 90">↶</button>
        <button type="button" aria-label="向右旋转" @click="rotation += 90">↷</button>
        <button type="button" aria-label="关闭预览" @click="open = false">✕</button>
      </header>
      <div
        class="lightbox-stage"
        @wheel.prevent="zoom($event.deltaY < 0 ? 1.1 : 1 / 1.1)"
        @pointerdown="pointerDown"
        @pointermove="pointerMove"
        @pointerup="pointerUp"
        @pointercancel="pointerUp"
        @lostpointercapture="drag = undefined"
      >
        <img
          v-if="current && !failed"
          :key="current.src"
          :src="current.src"
          :alt="current.alt || current.title || '预览图片'"
          :draggable="false"
          class="lightbox-image"
          :style="{ transform: `translate(${panX}px, ${panY}px) rotate(${rotation}deg) scale(${scale})` }"
          @load="handleLoad"
          @error="failed = true"
        />
        <p v-else role="status">{{ failed ? '图片加载失败' : '没有可预览的图片' }}</p>
      </div>
      <nav v-if="images.length > 1" class="lightbox-navigation" aria-label="切换图片">
        <button
          type="button"
          aria-label="上一张"
          :disabled="!loop && safeIndex === 0"
          @click="switchImage(-1)"
        >
          ←
        </button>
        <div class="lightbox-thumbnails">
          <button
            v-for="(image, imageIndex) in images"
            :key="`${imageIndex}:${image.src}`"
            type="button"
            :aria-label="`查看第 ${imageIndex + 1} 张`"
            :aria-pressed="safeIndex === imageIndex"
            @click="index = imageIndex"
          >
            <img :src="image.src" :alt="image.alt || ''" draggable="false" />
          </button>
        </div>
        <button
          type="button"
          aria-label="下一张"
          :disabled="!loop && safeIndex === images.length - 1"
          @click="switchImage(1)"
        >
          →
        </button>
      </nav>
    </section>
  </Teleport>
</template>

<style scoped>
.fd-ui-image-lightbox {
  position: fixed;
  inset: 0;
  display: flex;
  flex-direction: column;
  outline: none;
  background: var(--fd-media-backdrop, rgb(8 12 20 / 96%));
  color: var(--fd-media-foreground, var(--fd-primary-foreground));
}

.lightbox-toolbar,
.lightbox-navigation {
  z-index: 1;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 12px 16px;
  background: var(--fd-bg-elevated);
  color: var(--fd-text-primary);
}

.lightbox-toolbar {
  flex-wrap: wrap;
}

.lightbox-caption {
  flex: 1;
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 12px;
  font-size: 12px;
}

.lightbox-caption span {
  color: var(--fd-text-muted);
}

button {
  flex-shrink: 0;
  min-width: 32px;
  min-height: 32px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  cursor: pointer;
}

button:focus-visible,
button[aria-pressed='true'] {
  outline: 2px solid var(--fd-primary);
  outline-offset: 2px;
}

button:disabled {
  opacity: 0.4;
  cursor: default;
}

.lightbox-stage {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 0;
  overflow: hidden;
  touch-action: none;
  cursor: grab;
}

.lightbox-stage:active {
  cursor: grabbing;
}

.lightbox-image {
  flex-shrink: 0;
  max-width: none;
  max-height: none;
  user-select: none;
  pointer-events: none;
}

.lightbox-navigation {
  justify-content: center;
}

.lightbox-thumbnails {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  padding: 4px;
}

.lightbox-thumbnails img {
  display: block;
  width: 44px;
  height: 36px;
  object-fit: cover;
  border-radius: var(--fd-radius-xs);
}
</style>
