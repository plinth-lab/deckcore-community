<template>
  <span ref="anchorRef" class="fd-wmodal__anchor" aria-hidden="true" />
  <Teleport :to="teleportTarget || 'body'" :disabled="!teleportTarget">
    <div
      v-if="modelValue"
      ref="overlayRef"
      class="fd-wmodal__overlay"
      :class="{ 'fd-wmodal__overlay--fullscreen': isFullscreen }"
      :style="{ zIndex: modalZIndex }"
      @mousedown.self="onBackdropClick"
    >
    <div
      ref="boxRef"
      class="fd-wmodal__box"
      :class="[{ 'is-fullscreen': isFullscreen, 'is-dragging': dragging || resizing }, boxClass]"
      :style="boxStyle"
      role="dialog"
      aria-modal="true"
      :aria-labelledby="titleId"
      tabindex="-1"
      @keydown="handleTabKeydown"
    >
      <!-- 顶部标题栏：拖拽移动 + 双击内容区全屏 -->
      <div
        class="fd-wmodal__header"
        title="拖拽移动窗口 · 双击内容区全屏/还原"
        @mousedown="startMove"
        @dblclick.prevent="toggleFullscreen"
      >
        <div class="fd-wmodal__title-wrap">
          <span :id="titleId" class="fd-wmodal__title">{{ title }}</span>
          <span class="fd-wmodal__hint">拖动移动 · 双击全屏 · 拖边缩放</span>
        </div>
        <div class="fd-wmodal__controls" @mousedown.stop>
          <button
            type="button"
            class="fd-wmodal__ctrl-btn"
            :title="isFullscreen ? '还原窗口' : '内容区全屏'"
            @click="toggleFullscreen"
          >
            <svg v-if="!isFullscreen" class="fd-wmodal__ctrl-svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
              <rect x="2.5" y="2.5" width="11" height="11" rx="1.5" />
            </svg>
            <svg v-else class="fd-wmodal__ctrl-svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
              <rect x="4.5" y="2.5" width="9" height="9" rx="1.2" />
              <path d="M11.5 11.5v1.5a1 1 0 0 1-1 1h-7a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1H4.5" />
            </svg>
          </button>
          <button
            type="button"
            class="fd-wmodal__ctrl-btn is-close"
            title="关闭"
            @click="closeModal"
          >
            <svg class="fd-wmodal__ctrl-svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">
              <path d="M3.5 3.5l9 9M12.5 3.5l-9 9" />
            </svg>
          </button>
        </div>
      </div>

      <!-- 按钮栏：统一放在标题下方，置顶且居中 -->
      <div v-if="$slots.actions" class="fd-wmodal__actions">
        <slot name="actions" />
      </div>

      <!-- 内容区：高度自动填满 -->
      <div class="fd-wmodal__body">
        <slot />
      </div>

      <!-- 底部/右侧/左侧/右下角缩放手柄 -->
      <template v-if="!isFullscreen">
        <div class="fd-wmodal__resize-b" title="拖拽调整高度" @mousedown.stop.prevent="startResize($event, 'b')" />
        <div class="fd-wmodal__resize-r" title="拖拽调整宽度" @mousedown.stop.prevent="startResize($event, 'r')" />
        <div class="fd-wmodal__resize-l" title="拖拽调整宽度" @mousedown.stop.prevent="startResize($event, 'l')" />
        <div class="fd-wmodal__resize-br" title="拖拽缩放窗口" @mousedown.stop.prevent="startResize($event, 'br')">
          <svg viewBox="0 0 12 12" class="fd-wmodal__resize-svg" aria-hidden="true">
            <path d="M10.5 3.5L3.5 10.5M10.5 7.5L7.5 10.5" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" />
          </svg>
        </div>
      </template>
    </div>
  </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue'
import { isDomElementVisible, registerFlowDeskModal, type ModalStackHandle } from '../../services/modalStack'

defineOptions({ name: 'DeckCoreWindowModal' })

const props = withDefaults(defineProps<{
  modelValue: boolean
  title?: string
  width?: number | string
  height?: number | string
  minWidth?: number
  minHeight?: number
  fullscreen?: boolean
  closeOnClickModal?: boolean
  closeOnPressEscape?: boolean
  boxClass?: string | Record<string, boolean> | Array<string | Record<string, boolean>>
}>(), {
  title: '',
  width: 680,
  height: '82%',
  minWidth: 420,
  minHeight: 320,
  fullscreen: false,
  closeOnClickModal: false,
  closeOnPressEscape: true,
  boxClass: ''
})

const emit = defineEmits<{
  (e: 'update:modelValue', val: boolean): void
  (e: 'opened'): void
  (e: 'closed'): void
}>()

const anchorRef = ref<HTMLElement | null>(null)
const teleportTarget = ref<HTMLElement | null>(null)
const overlayRef = ref<HTMLElement | null>(null)
const boxRef = ref<HTMLElement | null>(null)
const isFullscreen = ref(false)
const dragging = ref(false)
const resizing = ref(false)
const modalZIndex = ref(60)
const titleId = `fd-wmodal-title-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`
const FOCUSABLE_SELECTOR = [
  'a[href]',
  'area[href]',
  'button:not([disabled])',
  'input:not([disabled]):not([type="hidden"])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  'iframe',
  'object',
  'embed',
  '[contenteditable="true"]',
  '[tabindex]:not([tabindex="-1"])'
].join(',')
let modalStackHandle: ModalStackHandle | null = null
let previouslyFocusedElement: HTMLElement | null = null

function resolveTeleportTarget() {
  const anchor = anchorRef.value
  if (!anchor) return
  const schemaPage = anchor.closest('.fd-schema-page') as HTMLElement | null
  // When mounted inside a nested container (e.g. .fd-schema-page__content inside DeckCoreTable),
  // teleport up to the tab's .fd-schema-page so the overlay sits above the search bar and fills
  // the full content area height while staying scoped to that KeepAlive tab.
  if (schemaPage && anchor.parentElement !== schemaPage) {
    teleportTarget.value = schemaPage
  } else {
    teleportTarget.value = null
  }
}

onMounted(() => {
  resolveTeleportTarget()
})

function captureFocusOrigin() {
  if (typeof document === 'undefined') return
  const active = document.activeElement
  previouslyFocusedElement = active instanceof HTMLElement ? active : null
}

function focusModalContainer() {
  boxRef.value?.focus({ preventScroll: true })
}

function restoreFocusOrigin() {
  const target = previouslyFocusedElement
  previouslyFocusedElement = null
  if (!target || !target.isConnected || typeof target.focus !== 'function') return
  target.focus({ preventScroll: true })
}

function getFocusableElements(): HTMLElement[] {
  const root = boxRef.value
  if (!root) return []
  return Array.from(root.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter((element) => (
    !element.hasAttribute('hidden')
    && element.getAttribute('aria-hidden') !== 'true'
  ))
}

function handleTabKeydown(event: KeyboardEvent) {
  if (event.key !== 'Tab' || !props.modelValue) return
  const focusable = getFocusableElements()
  if (focusable.length === 0) {
    event.preventDefault()
    focusModalContainer()
    return
  }
  const activeIndex = focusable.indexOf(document.activeElement as HTMLElement)
  if (event.shiftKey) {
    if (activeIndex <= 0) {
      event.preventDefault()
      focusable[focusable.length - 1]?.focus()
    }
    return
  }
  if (activeIndex === -1 || activeIndex === focusable.length - 1) {
    event.preventDefault()
    focusable[0]?.focus()
  }
}

function syncModalStackRegistration(open: boolean) {
  if (open) {
    if (!modalStackHandle) {
      modalStackHandle = registerFlowDeskModal({
        closeOnPressEscape: props.closeOnPressEscape,
        isVisible: () => Boolean(props.modelValue) && isDomElementVisible(overlayRef.value),
        close: () => closeModal()
      })
      modalZIndex.value = modalStackHandle.zIndex
    } else {
      modalStackHandle.update({ closeOnPressEscape: props.closeOnPressEscape })
      modalZIndex.value = modalStackHandle.bringToFront()
    }
  } else if (modalStackHandle) {
    modalStackHandle.unregister()
    modalStackHandle = null
  }
}

const posX = ref(0)
const posY = ref(0)
const winW = ref(680)
const winH = ref(520)

function hostSize(): { w: number; h: number } {
  const rect = overlayRef.value?.getBoundingClientRect()
  if (rect && rect.width > 0 && rect.height > 0) {
    return { w: Math.round(rect.width), h: Math.round(rect.height) }
  }
  return { w: Math.max(600, (window.innerWidth || 1280) - 220), h: Math.max(460, (window.innerHeight || 800) - 60) }
}

function parseDim(val: number | string, containerSize: number, fallback: number): number {
  if (typeof val === 'number' && Number.isFinite(val)) return val
  const s = String(val || '').trim()
  if (s.endsWith('vh') || s.endsWith('vw') || s.endsWith('%')) {
    const pct = parseFloat(s)
    if (Number.isFinite(pct)) return Math.round((containerSize * pct) / 100)
  }
  const px = parseFloat(s)
  return Number.isFinite(px) && px > 0 ? px : fallback
}

function initGeometry() {
  const { w: cw, h: ch } = hostSize()
  const maxW = Math.max(320, cw - 24)
  const maxH = Math.max(260, ch - 24)
  const targetW = Math.min(maxW, Math.max(Math.min(props.minWidth, maxW), parseDim(props.width, cw, 680)))
  const targetH = Math.min(maxH, Math.max(Math.min(props.minHeight, maxH), parseDim(props.height, ch, Math.round(ch * 0.82))))
  winW.value = targetW
  winH.value = targetH
  posX.value = Math.max(12, Math.round((cw - targetW) / 2))
  posY.value = Math.max(12, Math.round((ch - targetH) / 2))
}

watch(
  () => props.modelValue,
  (open, prevOpen) => {
    if (open) {
      resolveTeleportTarget()
    }
    syncModalStackRegistration(open)
    if (open) {
      captureFocusOrigin()
      isFullscreen.value = !!props.fullscreen
      nextTick(() => {
        initGeometry()
        focusModalContainer()
        emit('opened')
      })
    } else if (prevOpen) {
      emit('closed')
      void nextTick(restoreFocusOrigin)
    }
  },
  { immediate: true }
)

watch(
  () => props.closeOnPressEscape,
  (enabled) => {
    modalStackHandle?.update({ closeOnPressEscape: enabled })
  }
)

watch(
  () => props.fullscreen,
  (val) => {
    if (props.modelValue) {
      isFullscreen.value = !!val
    }
  }
)

watch(
  () => props.width,
  () => {
    if (props.modelValue && !isFullscreen.value) {
      nextTick(() => {
        const { w: cw } = hostSize()
        const maxW = Math.max(320, cw - 24)
        const targetW = Math.min(maxW, Math.max(Math.min(props.minWidth, maxW), parseDim(props.width, cw, winW.value)))
        winW.value = targetW
        posX.value = Math.max(12, Math.min(posX.value, cw - targetW - 12))
      })
    }
  }
)

const boxStyle = computed(() => {
  if (isFullscreen.value) {
    return {
      left: '0px',
      top: '0px',
      width: '100%',
      height: '100%'
    }
  }
  return {
    left: `${posX.value}px`,
    top: `${posY.value}px`,
    width: `${winW.value}px`,
    height: `${winH.value}px`
  }
})

let startX = 0
let startY = 0
let originX = 0
let originY = 0
let originW = 0
let originH = 0
let resizeDir: 'b' | 'r' | 'l' | 'br' | '' = ''

function startMove(ev: MouseEvent) {
  if (isFullscreen.value || ev.button !== 0) return
  dragging.value = true
  startX = ev.clientX
  startY = ev.clientY
  originX = posX.value
  originY = posY.value
  window.addEventListener('mousemove', onMouseMove)
  window.addEventListener('mouseup', onMouseUp)
}

function startResize(ev: MouseEvent, dir: 'b' | 'r' | 'l' | 'br') {
  if (isFullscreen.value || ev.button !== 0) return
  resizing.value = true
  resizeDir = dir
  startX = ev.clientX
  startY = ev.clientY
  originX = posX.value
  originY = posY.value
  originW = winW.value
  originH = winH.value
  window.addEventListener('mousemove', onMouseMove)
  window.addEventListener('mouseup', onMouseUp)
}

function onMouseMove(ev: MouseEvent) {
  const { w: cw, h: ch } = hostSize()
  const dx = ev.clientX - startX
  const dy = ev.clientY - startY

  if (dragging.value) {
    posX.value = Math.max(-winW.value + 120, Math.min(cw - 120, originX + dx))
    posY.value = Math.max(0, Math.min(ch - 40, originY + dy))
  } else if (resizing.value) {
    const minW = Math.min(props.minWidth, Math.max(300, cw - 20))
    const minH = Math.min(props.minHeight, Math.max(240, ch - 20))
    if (resizeDir === 'r' || resizeDir === 'br') {
      winW.value = Math.max(minW, Math.min(cw - posX.value - 6, originW + dx))
    }
    if (resizeDir === 'l') {
      const clampedDx = Math.min(originW - minW, Math.max(-originX + 6, dx))
      posX.value = originX + clampedDx
      winW.value = originW - clampedDx
    }
    if (resizeDir === 'b' || resizeDir === 'br') {
      winH.value = Math.max(minH, Math.min(ch - posY.value - 6, originH + dy))
    }
  }
}

function onMouseUp() {
  dragging.value = false
  resizing.value = false
  resizeDir = ''
  window.removeEventListener('mousemove', onMouseMove)
  window.removeEventListener('mouseup', onMouseUp)
}

function toggleFullscreen() {
  isFullscreen.value = !isFullscreen.value
}

function closeModal() {
  emit('update:modelValue', false)
}

function onBackdropClick() {
  if (props.closeOnClickModal) {
    closeModal()
  }
}

onUnmounted(() => {
  syncModalStackRegistration(false)
  onMouseUp()
  restoreFocusOrigin()
})
</script>

<style scoped>
.fd-wmodal__anchor {
  display: none;
}

/* Container-scoped overlay: never covers sidebar menu or top tab bar, stays alive with KeepAlive tab, moves into floating viewport windows */
.fd-wmodal__overlay {
  position: absolute;
  inset: 0;
  z-index: 60;
  background: var(--fd-bg-overlay, rgba(15, 23, 42, 0.34));
  backdrop-filter: blur(1.5px);
  overflow: hidden;
}

.fd-wmodal__box {
  position: absolute;
  display: flex;
  flex-direction: column;
  background: var(--fd-surface-elevated, var(--fd-bg-surface, #ffffff));
  border-radius: var(--fd-radius-lg, 12px);
  border: 1px solid var(--fd-glass-border, var(--fd-border-default, #e2e8f0));
  box-shadow: var(--fd-shadow-dialog, 0 20px 50px rgba(15, 23, 42, 0.18));
  backdrop-filter: var(--fd-glass-blur-strong, none);
  -webkit-backdrop-filter: var(--fd-glass-blur-strong, none);
  overflow: hidden;
  transition: box-shadow 0.16s ease;
}

.fd-wmodal__box.is-fullscreen {
  border-radius: 0;
  border: none;
  box-shadow: none;
}

.fd-wmodal__box.is-dragging {
  user-select: none;
  box-shadow: var(--fd-shadow-dialog, 0 24px 56px rgba(15, 23, 42, 0.3));
}

.fd-wmodal__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  height: 38px;
  padding: 0 12px;
  background: var(--fd-surface-subtle, var(--fd-bg-subtle, #f8fafc));
  border-bottom: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
  cursor: move;
  user-select: none;
  flex-shrink: 0;
}

.fd-wmodal__title-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.fd-wmodal__title {
  font-size: 14px;
  font-weight: 600;
  color: var(--fd-text-primary, #111827);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-wmodal__hint {
  font-size: 11px;
  color: var(--fd-text-muted, #94a3b8);
  white-space: nowrap;
}

.fd-wmodal__controls {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
}

.fd-wmodal__ctrl-btn {
  width: 28px;
  height: 28px;
  border: none;
  border-radius: var(--fd-radius-md, 6px);
  background: transparent;
  color: var(--fd-text-muted, #64748b);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: background 0.14s ease, color 0.14s ease;
}

.fd-wmodal__ctrl-svg {
  width: 15px;
  height: 15px;
  display: block;
}

.fd-wmodal__ctrl-btn:hover {
  background: var(--fd-bg-elevated, #e2e8f0);
  color: var(--fd-text-primary, #0f172a);
}

.fd-wmodal__ctrl-btn.is-close:hover {
  background: var(--fd-danger-soft, #fee2e2);
  color: var(--fd-danger-text, #dc2626);
}

.fd-wmodal__actions {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 5px 14px;
  background: var(--fd-surface-subtle, var(--fd-bg-surface, #ffffff));
  border-bottom: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
  box-shadow: var(--fd-shadow-sm, 0 4px 10px -2px rgba(15, 23, 42, 0.08));
  flex-shrink: 0;
}

.fd-wmodal__actions :deep(.fd-form-footer),
.fd-wmodal__actions :deep(.fd-form-dialog__footer) {
  padding: 0 !important;
  margin: 0 !important;
  border: none !important;
  background: transparent !important;
  box-shadow: none !important;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
}

.fd-wmodal__body {
  flex: 1;
  min-height: 0;
  overflow: auto;
  display: flex;
  flex-direction: column;
  padding: 14px 18px;
  box-sizing: border-box;
}

.fd-wmodal__resize-b {
  position: absolute;
  left: 10px;
  right: 14px;
  bottom: 0;
  height: 6px;
  cursor: ns-resize;
}

.fd-wmodal__resize-r {
  position: absolute;
  top: 38px;
  bottom: 14px;
  right: 0;
  width: 6px;
  cursor: ew-resize;
}

.fd-wmodal__resize-l {
  position: absolute;
  top: 38px;
  bottom: 14px;
  left: 0;
  width: 6px;
  cursor: ew-resize;
}

.fd-wmodal__resize-br {
  position: absolute;
  right: 2px;
  bottom: 2px;
  width: 14px;
  height: 14px;
  cursor: nwse-resize;
  color: #cbd5e1;
  display: flex;
  align-items: center;
  justify-content: center;
  transition: color 0.14s ease;
}

.fd-wmodal__resize-br:hover {
  color: #64748b;
}

.fd-wmodal__resize-svg {
  width: 11px;
  height: 11px;
  display: block;
}
</style>
