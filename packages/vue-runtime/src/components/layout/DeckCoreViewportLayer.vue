<template>
  <div ref="layerRef" class="fd-vlayer">
    <!-- 拖拽贴边 / 悬浮实时发光预览框 -->
    <div
      v-if="ghostRect"
      class="fd-vlayer__ghost"
      :style="{
        left: `${ghostRect.x}px`,
        top: `${ghostRect.y}px`,
        width: `${ghostRect.w}px`,
        height: `${ghostRect.h}px`
      }"
    >
      <span class="fd-vlayer__ghost-label">{{ ghostRect.label }}</span>
    </div>

    <!-- 多视口悬浮 / 贴边窗口（最多 4 个） -->
    <div
      v-for="win in windows"
      :key="win.tab.id"
      class="fd-vwin"
      :class="{
        'is-snapped': win.snap !== 'float',
        'is-active': win.zIndex === maxZIndex,
        'is-moving': activeAction?.id === win.tab.id
      }"
      :style="windowStyle(win)"
      @mousedown="focusWindow(win.tab.id)"
    >
      <div
        class="fd-vwin__bar"
        title="拖拽移动或贴边 · 双击全屏/还原"
        @mousedown="startMove($event, win)"
        @dblclick.prevent="toggleMaximize(win)"
      >
        <div class="fd-vwin__bar-left">
          <span class="fd-vwin__dot" />
          <span class="fd-vwin__title" :title="win.tab.name">{{ win.tab.name }}</span>
          <span v-if="win.snap !== 'float'" class="fd-vwin__snap-pill">{{ snapLabel(win.snap) }}</span>
        </div>
        <div class="fd-vwin__bar-actions" @mousedown.stop>
          <button type="button" class="fd-vwin__btn" title="贴左边 50%" @click="applySnap(win, 'left')">◧</button>
          <button type="button" class="fd-vwin__btn" title="贴右边 50%" @click="applySnap(win, 'right')">◨</button>
          <button type="button" class="fd-vwin__btn" title="自动四分屏排列" @click="$emit('tile-grid')">⊞</button>
          <button type="button" class="fd-vwin__btn" :title="win.snap === 'max' ? '还原悬浮' : '全屏'" @click="toggleMaximize(win)">
            {{ win.snap === 'max' ? '❐' : '□' }}
          </button>
          <button type="button" class="fd-vwin__btn is-dock" title="吸回顶栏标签" @click="$emit('dock', win.tab.id)">⇡</button>
          <button type="button" class="fd-vwin__btn is-close" title="关闭窗口" @click="$emit('close', win.tab.id)">✕</button>
        </div>
      </div>

      <div class="fd-vwin__content">
        <slot name="window-content" :tab="win.tab" />
      </div>

      <!-- 四边与底角缩放手柄 -->
      <template v-if="win.snap !== 'max'">
        <div class="fd-vwin__rz-b" @mousedown.stop.prevent="startResize($event, win, 'b')" />
        <div class="fd-vwin__rz-r" @mousedown.stop.prevent="startResize($event, win, 'r')" />
        <div class="fd-vwin__rz-l" @mousedown.stop.prevent="startResize($event, win, 'l')" />
        <div class="fd-vwin__rz-br" @mousedown.stop.prevent="startResize($event, win, 'br')" />
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import type { FlowDeskTabItem } from './types'

defineOptions({ name: 'DeckCoreViewportLayer' })

export type ViewportSnapMode = 'float' | 'left' | 'right' | 'tl' | 'tr' | 'bl' | 'br' | 'max'

export interface DetachedViewportWindow {
  tab: FlowDeskTabItem
  x: number
  y: number
  w: number
  h: number
  snap: ViewportSnapMode
  zIndex: number
}

const props = defineProps<{
  windows: DetachedViewportWindow[]
  externalDragPoint?: { x: number; y: number } | null
}>()

const emit = defineEmits<{
  (e: 'focus', tabId: string): void
  (e: 'update-window', win: DetachedViewportWindow): void
  (e: 'dock', tabId: string): void
  (e: 'close', tabId: string): void
  (e: 'tile-grid'): void
}>()

const layerRef = ref<HTMLElement | null>(null)
const dragPreviewSnap = ref<ViewportSnapMode | null>(null)
const dragPreviewPoint = ref<{ x: number; y: number } | null>(null)

const activeAction = ref<{
  id: string
  type: 'move' | 'resize'
  dir?: 'b' | 'r' | 'l' | 'br'
  startX: number
  startY: number
  originX: number
  originY: number
  originW: number
  originH: number
} | null>(null)

const maxZIndex = computed(() => {
  return props.windows.reduce((acc, w) => Math.max(acc, w.zIndex), 10)
})

function containerBounds() {
  const rect = layerRef.value?.getBoundingClientRect()
  if (rect && rect.width > 0 && rect.height > 0) {
    return { left: rect.left, top: rect.top, width: rect.width, height: rect.height }
  }
  return { left: 0, top: 44, width: window.innerWidth || 1280, height: (window.innerHeight || 800) - 44 }
}

function detectSnapAtClientPoint(clientX: number, clientY: number): ViewportSnapMode {
  const b = containerBounds()
  const rx = clientX - b.left
  const ry = clientY - b.top
  const edge = 68
  const corner = 110

  if (rx <= corner && ry <= corner) return 'tl'
  if (rx >= b.width - corner && ry <= corner) return 'tr'
  if (rx <= corner && ry >= b.height - corner) return 'bl'
  if (rx >= b.width - corner && ry >= b.height - corner) return 'br'
  if (rx <= edge) return 'left'
  if (rx >= b.width - edge) return 'right'
  if (ry <= 28) return 'max'
  return 'float'
}

function rectForSnap(snap: ViewportSnapMode, point?: { x: number; y: number }): { x: number; y: number; w: number; h: number; label: string } {
  const b = containerBounds()
  const halfW = Math.floor(b.width / 2)
  const halfH = Math.floor(b.height / 2)
  if (snap === 'left') return { x: 0, y: 0, w: halfW, h: b.height, label: '贴左边 50%' }
  if (snap === 'right') return { x: halfW, y: 0, w: b.width - halfW, h: b.height, label: '贴右边 50%' }
  if (snap === 'tl') return { x: 0, y: 0, w: halfW, h: halfH, label: '左上 1/4 视口' }
  if (snap === 'tr') return { x: halfW, y: 0, w: b.width - halfW, h: halfH, label: '右上 1/4 视口' }
  if (snap === 'bl') return { x: 0, y: halfH, w: halfW, h: b.height - halfH, label: '左下 1/4 视口' }
  if (snap === 'br') return { x: halfW, y: halfH, w: b.width - halfW, h: b.height - halfH, label: '右下 1/4 视口' }
  if (snap === 'max') return { x: 0, y: 0, w: b.width, h: b.height, label: '全屏视口' }

  const fw = Math.min(Math.round(b.width * 0.62), 760)
  const fh = Math.min(Math.round(b.height * 0.72), 540)
  const px = point ? Math.max(12, Math.min(b.width - fw - 12, point.x - b.left - Math.round(fw / 2))) : Math.round((b.width - fw) / 2)
  const py = point ? Math.max(12, Math.min(b.height - fh - 12, point.y - b.top - 20)) : Math.round((b.height - fh) / 2)
  return { x: px, y: py, w: fw, h: fh, label: '释放创建悬浮窗' }
}

const ghostRect = computed(() => {
  if (props.externalDragPoint) {
    const snap = detectSnapAtClientPoint(props.externalDragPoint.x, props.externalDragPoint.y)
    return rectForSnap(snap, props.externalDragPoint)
  }
  if (dragPreviewSnap.value && dragPreviewSnap.value !== 'float') {
    return rectForSnap(dragPreviewSnap.value, dragPreviewPoint.value || undefined)
  }
  return null
})

function snapLabel(snap: ViewportSnapMode): string {
  const map: Record<ViewportSnapMode, string> = {
    float: '',
    left: '左半屏',
    right: '右半屏',
    tl: '左上 1/4',
    tr: '右上 1/4',
    bl: '左下 1/4',
    br: '右下 1/4',
    max: '全屏'
  }
  return map[snap] || ''
}

function windowStyle(win: DetachedViewportWindow) {
  if (win.snap === 'left') return { left: '0px', top: '0px', width: '50%', height: '100%', zIndex: win.zIndex }
  if (win.snap === 'right') return { left: '50%', top: '0px', width: '50%', height: '100%', zIndex: win.zIndex }
  if (win.snap === 'tl') return { left: '0px', top: '0px', width: '50%', height: '50%', zIndex: win.zIndex }
  if (win.snap === 'tr') return { left: '50%', top: '0px', width: '50%', height: '50%', zIndex: win.zIndex }
  if (win.snap === 'bl') return { left: '0px', top: '50%', width: '50%', height: '50%', zIndex: win.zIndex }
  if (win.snap === 'br') return { left: '50%', top: '50%', width: '50%', height: '50%', zIndex: win.zIndex }
  if (win.snap === 'max') return { left: '0px', top: '0px', width: '100%', height: '100%', zIndex: win.zIndex }
  return {
    left: `${win.x}px`,
    top: `${win.y}px`,
    width: `${win.w}px`,
    height: `${win.h}px`,
    zIndex: win.zIndex
  }
}

function focusWindow(tabId: string) {
  emit('focus', tabId)
}

function applySnap(win: DetachedViewportWindow, snap: ViewportSnapMode) {
  emit('update-window', { ...win, snap })
}

function toggleMaximize(win: DetachedViewportWindow) {
  emit('update-window', {
    ...win,
    snap: win.snap === 'max' ? 'float' : 'max'
  })
}

function startMove(ev: MouseEvent, win: DetachedViewportWindow) {
  if (ev.button !== 0) return
  focusWindow(win.tab.id)
  const b = containerBounds()
  let curX = win.x
  let curY = win.y
  let curW = win.w
  let curH = win.h
  if (win.snap !== 'float') {
    const r = rectForSnap(win.snap)
    curX = r.x
    curY = r.y
    curW = Math.min(r.w, Math.round(b.width * 0.62))
    curH = Math.min(r.h, Math.round(b.height * 0.72))
  }
  activeAction.value = {
    id: win.tab.id,
    type: 'move',
    startX: ev.clientX,
    startY: ev.clientY,
    originX: curX,
    originY: curY,
    originW: curW,
    originH: curH
  }
  window.addEventListener('mousemove', onMouseMove)
  window.addEventListener('mouseup', onMouseUp)
}

function startResize(ev: MouseEvent, win: DetachedViewportWindow, dir: 'b' | 'r' | 'l' | 'br') {
  if (ev.button !== 0) return
  focusWindow(win.tab.id)
  const r = win.snap === 'float' ? { x: win.x, y: win.y, w: win.w, h: win.h } : rectForSnap(win.snap)
  activeAction.value = {
    id: win.tab.id,
    type: 'resize',
    dir,
    startX: ev.clientX,
    startY: ev.clientY,
    originX: r.x,
    originY: r.y,
    originW: r.w,
    originH: r.h
  }
  window.addEventListener('mousemove', onMouseMove)
  window.addEventListener('mouseup', onMouseUp)
}

function onMouseMove(ev: MouseEvent) {
  const act = activeAction.value
  if (!act) return
  const win = props.windows.find((w) => w.tab.id === act.id)
  if (!win) return
  const b = containerBounds()
  const dx = ev.clientX - act.startX
  const dy = ev.clientY - act.startY

  if (act.type === 'move') {
    const nextX = Math.max(-act.originW + 120, Math.min(b.width - 120, act.originX + dx))
    const nextY = Math.max(0, Math.min(b.height - 40, act.originY + dy))
    dragPreviewSnap.value = detectSnapAtClientPoint(ev.clientX, ev.clientY)
    dragPreviewPoint.value = { x: ev.clientX, y: ev.clientY }
    emit('update-window', {
      ...win,
      snap: 'float',
      x: nextX,
      y: nextY,
      w: act.originW,
      h: act.originH
    })
  } else {
    let nextX = act.originX
    let nextW = act.originW
    let nextH = act.originH
    if (act.dir === 'r' || act.dir === 'br') {
      nextW = Math.max(360, Math.min(b.width - nextX, act.originW + dx))
    }
    if (act.dir === 'l') {
      const clampedDx = Math.min(act.originW - 360, Math.max(-act.originX, dx))
      nextX = act.originX + clampedDx
      nextW = act.originW - clampedDx
    }
    if (act.dir === 'b' || act.dir === 'br') {
      nextH = Math.max(260, Math.min(b.height - act.originY, act.originH + dy))
    }
    emit('update-window', {
      ...win,
      snap: 'float',
      x: nextX,
      y: act.originY,
      w: nextW,
      h: nextH
    })
  }
}

function onMouseUp(ev: MouseEvent) {
  const act = activeAction.value
  if (act && act.type === 'move') {
    const win = props.windows.find((w) => w.tab.id === act.id)
    const snap = detectSnapAtClientPoint(ev.clientX, ev.clientY)
    if (win && snap !== 'float') {
      emit('update-window', { ...win, snap })
    }
  }
  activeAction.value = null
  dragPreviewSnap.value = null
  dragPreviewPoint.value = null
  window.removeEventListener('mousemove', onMouseMove)
  window.removeEventListener('mouseup', onMouseUp)
}

defineExpose({
  detectSnapAtClientPoint,
  rectForSnap
})

onUnmounted(() => {
  window.removeEventListener('mousemove', onMouseMove)
  window.removeEventListener('mouseup', onMouseUp)
})
</script>

<style scoped>
.fd-vlayer {
  position: absolute;
  inset: 0;
  pointer-events: none;
  z-index: 120;
  overflow: hidden;
}

.fd-vlayer__ghost {
  position: absolute;
  z-index: 999;
  border-radius: 10px;
  border: 2px dashed #3370ff;
  background: linear-gradient(135deg, rgba(51, 112, 255, 0.14), rgba(16, 185, 129, 0.12));
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  transition: left 0.12s ease, top 0.12s ease, width 0.12s ease, height 0.12s ease;
  pointer-events: none;
}

.fd-vlayer__ghost-label {
  padding: 6px 14px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.78);
  color: #ffffff;
  font-size: 13px;
  font-weight: 600;
  letter-spacing: 0.3px;
}

.fd-vwin {
  position: absolute;
  pointer-events: auto;
  display: flex;
  flex-direction: column;
  background: var(--fd-surface-elevated, var(--fd-bg-surface, #ffffff));
  border: 1px solid var(--fd-glass-border, var(--fd-border-default, #cbd5e1));
  border-radius: var(--fd-radius-lg, 10px);
  box-shadow: var(--fd-shadow-dialog, 0 14px 36px rgba(15, 23, 42, 0.18));
  backdrop-filter: var(--fd-glass-blur-strong, none);
  -webkit-backdrop-filter: var(--fd-glass-blur-strong, none);
  overflow: hidden;
  transition: box-shadow 0.16s ease, border-color 0.16s ease;
}

.fd-vwin.is-snapped {
  border-radius: var(--fd-radius-sm, 4px);
  box-shadow: var(--fd-shadow-md, 0 6px 20px rgba(15, 23, 42, 0.12));
}

.fd-vwin.is-active {
  border-color: var(--fd-primary, #3370ff);
  box-shadow: var(--fd-shadow-dialog, 0 18px 46px rgba(37, 99, 235, 0.22));
}

.fd-vwin.is-moving {
  user-select: none;
  opacity: 0.94;
}

.fd-vwin__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  height: 36px;
  padding: 0 10px;
  background: var(--fd-surface-subtle, var(--fd-bg-subtle, #f8fafc));
  border-bottom: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e2e8f0));
  cursor: move;
  user-select: none;
  flex-shrink: 0;
}

.fd-vwin.is-active .fd-vwin__bar {
  background: color-mix(in srgb, var(--fd-primary-soft) 55%, var(--fd-surface-subtle, var(--fd-bg-subtle)));
}

.fd-vwin__bar-left {
  display: flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
}

.fd-vwin__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--fd-success, #10b981);
  flex-shrink: 0;
}

.fd-vwin.is-active .fd-vwin__dot {
  background: var(--fd-primary, #3370ff);
}

.fd-vwin__title {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--fd-text-primary, #1e293b);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-vwin__snap-pill {
  font-size: 10px;
  color: var(--fd-tag-text, #2563eb);
  background: var(--fd-tag-bg, #dbeafe);
  padding: 1px 6px;
  border-radius: 999px;
  flex-shrink: 0;
}

.fd-vwin__bar-actions {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
}

.fd-vwin__btn {
  width: 24px;
  height: 24px;
  border: none;
  border-radius: 5px;
  background: transparent;
  color: var(--fd-text-secondary, #475569);
  font-size: 13px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.fd-vwin__btn:hover {
  background: var(--fd-bg-elevated, #e2e8f0);
  color: var(--fd-text-primary, #0f172a);
}

.fd-vwin__btn.is-dock:hover {
  background: var(--fd-primary-soft, #dbeafe);
  color: var(--accent-foreground, #2563eb);
}

.fd-vwin__btn.is-close:hover {
  background: var(--fd-danger-soft, #fee2e2);
  color: var(--fd-danger-text, #dc2626);
}

.fd-vwin__content {
  flex: 1;
  min-height: 0;
  overflow: auto;
  position: relative;
  background: var(--fd-bg-surface, #ffffff);
}

.fd-vwin__rz-b {
  position: absolute;
  left: 8px;
  right: 12px;
  bottom: 0;
  height: 6px;
  cursor: ns-resize;
}

.fd-vwin__rz-r {
  position: absolute;
  top: 36px;
  bottom: 12px;
  right: 0;
  width: 6px;
  cursor: ew-resize;
}

.fd-vwin__rz-l {
  position: absolute;
  top: 36px;
  bottom: 12px;
  left: 0;
  width: 6px;
  cursor: ew-resize;
}

.fd-vwin__rz-br {
  position: absolute;
  right: 0;
  bottom: 0;
  width: 14px;
  height: 14px;
  cursor: nwse-resize;
  background: linear-gradient(135deg, transparent 55%, #cbd5e1 55%, #cbd5e1 72%, transparent 72%, transparent 82%, #94a3b8 82%);
}
</style>
