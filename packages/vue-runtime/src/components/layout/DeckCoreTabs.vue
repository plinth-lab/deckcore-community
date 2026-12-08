<template>
  <div
    ref="tabsBarRef"
    class="fd-tabs"
    :class="`fd-tabs--tier-${shrinkTier}`"
    data-fd-overflow="horizontal-scroll"
    @click="handleBackgroundClick"
    @wheel="handleWheel"
    @scroll.passive="hideHoverCard"
    @mouseleave="scheduleHideHoverCard(true)"
  >
    <div
      v-for="(tab, index) in displayTabs"
      :key="tab.id"
      class="fd-tabs__item"
      :class="{
        active: activeTabId === tab.id,
        'fd-tabs__item--dragging': draggedTabId === tab.id,
        'fd-tabs__item--drop-before': dropIndicator?.id === tab.id && dropIndicator.position === 'before',
        'fd-tabs__item--drop-after': dropIndicator?.id === tab.id && dropIndicator.position === 'after'
      }"
      draggable="true"
      :aria-label="tab.name"
      @mouseenter="handleTabMouseEnter($event, tab)"
      @mouseleave="scheduleHideHoverCard(false)"
      @click="$emit('activate', tab.id)"
      @contextmenu.prevent.stop="handleTabContextMenu($event, tab)"
      @dragstart="startDrag($event, tab.id)"
      @drag="onDragging($event, tab)"
      @dragover.prevent="previewDrop($event, tab.id)"
      @drop.prevent="dropTab"
      @dragend="finishDrag($event, tab)"
    >
      <span class="fd-tabs__label">{{ formatTabLabel(tab.name) }}</span>
      <span
        class="fd-tabs__close"
        role="button"
        tabindex="-1"
        aria-label="关闭标签页"
        @click.stop="handleTabClose(tab.id)"
      >
        <X :size="12" aria-hidden="true" />
      </span>
    </div>

    <Teleport to="body">
      <div
        v-if="hoverCard.visible"
        ref="hoverCardRef"
        class="fd-tab-hover-card"
        :class="{ 'is-active': hoverCard.isActive }"
        :style="{ left: `${hoverCard.left}px`, top: `${hoverCard.top}px` }"
        role="tooltip"
      >
        <div class="fd-tab-hover-card__title-row">
          <span class="fd-tab-hover-card__dot" aria-hidden="true" />
          <span class="fd-tab-hover-card__title">{{ hoverCard.title }}</span>
          <span v-if="hoverCard.isActive" class="fd-tab-hover-card__badge">当前</span>
        </div>
        <div class="fd-tab-hover-card__hint">拖拽换顺序 · 往下拖出悬浮窗 · 右键更多</div>
      </div>
    </Teleport>
  </div>
</template>

<script setup lang="ts">
/* Tabs shrink uniformly by width tier (full -> 双字... -> 双字. -> 单.) and scroll horizontally when ultra-crowded. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { X } from 'lucide-vue-next'
import type { FlowDeskTabItem } from './types'

type TabShrinkTier = 'full' | 'two-ellipsis' | 'two-dot' | 'one-dot'

defineOptions({ name: 'DeckCoreTabs' })

const props = defineProps<{
  tabs: FlowDeskTabItem[]
  activeTabId: string
}>()

const emit = defineEmits<{
  (event: 'activate', tabId: string): void
  (event: 'close', tabId: string): void
  (event: 'context-menu', mouseEvent: MouseEvent, tab: FlowDeskTabItem): void
  (event: 'reorder', fromIndex: number, toIndex: number): void
  (event: 'tear-preview', point: { x: number; y: number } | null): void
  (event: 'tear-off', payload: { tab: FlowDeskTabItem; x: number; y: number }): void
  (event: 'background-click'): void
}>()

const tabsBarRef = ref<HTMLElement | null>(null)
const hoverCardRef = ref<HTMLElement | null>(null)
const tabsBarWidth = ref(0)
const draggedTabId = ref('')
const previewTabs = ref<FlowDeskTabItem[]>([])
const lastDropTarget = ref('')
const dropIndicator = ref<{ id: string; position: 'before' | 'after' } | null>(null)
let lastValidDragPoint: { x: number; y: number } | null = null
let droppedInsideBar = false
let resizeObserver: ResizeObserver | null = null

const hoverCard = ref({
  visible: false,
  tabId: '',
  title: '',
  isActive: false,
  left: 0,
  top: 0
})
let hoverShowTimer = 0
let hoverHideTimer = 0

function clearHoverTimers() {
  if (hoverShowTimer) {
    window.clearTimeout(hoverShowTimer)
    hoverShowTimer = 0
  }
  if (hoverHideTimer) {
    window.clearTimeout(hoverHideTimer)
    hoverHideTimer = 0
  }
}

function hideHoverCard() {
  clearHoverTimers()
  if (hoverCard.value.visible) {
    hoverCard.value.visible = false
    hoverCard.value.tabId = ''
  }
}

function scheduleHideHoverCard(immediate: boolean) {
  if (hoverShowTimer) {
    window.clearTimeout(hoverShowTimer)
    hoverShowTimer = 0
  }
  if (hoverHideTimer) {
    window.clearTimeout(hoverHideTimer)
    hoverHideTimer = 0
  }
  if (immediate) {
    hideHoverCard()
    return
  }
  // Brief grace period keeps the card steady while the cursor crosses the 4px gap between tabs.
  hoverHideTimer = window.setTimeout(() => {
    hoverHideTimer = 0
    hideHoverCard()
  }, 75)
}

function computeHoverCardPosition(anchorEl: HTMLElement) {
  const rect = anchorEl.getBoundingClientRect()
  const viewportWidth = window.innerWidth || document.documentElement.clientWidth || 1280
  const estimatedWidth = hoverCardRef.value?.offsetWidth || 236
  const left = Math.max(8, Math.min(viewportWidth - estimatedWidth - 8, Math.round(rect.left)))
  const top = Math.round(rect.bottom + 6)
  return { left, top }
}

function showHoverCardFor(anchorEl: HTMLElement, tab: FlowDeskTabItem) {
  if (draggedTabId.value || !anchorEl.isConnected) {
    return
  }
  const { left, top } = computeHoverCardPosition(anchorEl)
  hoverCard.value = {
    visible: true,
    tabId: tab.id,
    title: tab.name,
    isActive: props.activeTabId === tab.id,
    left,
    top
  }
  // Re-clamp once the card has rendered its actual width (for long titles near the right edge).
  void nextTick(() => {
    if (!hoverCard.value.visible || hoverCard.value.tabId !== tab.id || !anchorEl.isConnected) {
      return
    }
    const clamped = computeHoverCardPosition(anchorEl)
    if (clamped.left !== hoverCard.value.left || clamped.top !== hoverCard.value.top) {
      hoverCard.value.left = clamped.left
      hoverCard.value.top = clamped.top
    }
  })
}

function handleTabMouseEnter(event: MouseEvent, tab: FlowDeskTabItem) {
  if (draggedTabId.value) {
    return
  }
  const anchorEl = event.currentTarget as HTMLElement | null
  if (!anchorEl) {
    return
  }
  clearHoverTimers()
  // Once the card is already visible, switch immediately (0ms) as the pointer glides across tabs.
  if (hoverCard.value.visible) {
    showHoverCardFor(anchorEl, tab)
    return
  }
  hoverShowTimer = window.setTimeout(() => {
    hoverShowTimer = 0
    showHoverCardFor(anchorEl, tab)
  }, 120)
}

function handleTabContextMenu(event: MouseEvent, tab: FlowDeskTabItem) {
  hideHoverCard()
  emit('context-menu', event, tab)
}

function handleTabClose(tabId: string) {
  hideHoverCard()
  emit('close', tabId)
}

const displayTabs = computed(() => previewTabs.value.length ? previewTabs.value : props.tabs)

function estimateLabelWidth(text: string): number {
  let width = 0
  for (const ch of Array.from(text)) {
    // ASCII characters are narrower than CJK characters.
    width += ch.charCodeAt(0) <= 0x7f ? 7.5 : 13.5
  }
  return width
}

const shrinkTier = computed<TabShrinkTier>(() => {
  // Keep full readable labels and rely on horizontal scrolling so multi-tab workspaces never collapse to 1-char stubs.
  return 'full'
})

function formatTabLabel(name: string): string {
  const raw = String(name || '').trim()
  if (!raw || shrinkTier.value === 'full') {
    return raw
  }
  const chars = Array.from(raw)
  if (shrinkTier.value === 'two-ellipsis') {
    return chars.length > 2 ? `${chars.slice(0, 2).join('')}...` : raw
  }
  if (shrinkTier.value === 'two-dot') {
    return chars.length > 2 ? `${chars.slice(0, 2).join('')}.` : raw
  }
  return chars.length > 1 ? `${chars.slice(0, 1).join('')}.` : raw
}

function updateTabsBarWidth() {
  tabsBarWidth.value = tabsBarRef.value?.clientWidth ?? 0
}

onMounted(() => {
  updateTabsBarWidth()
  if (typeof window !== 'undefined') {
    window.addEventListener('blur', hideHoverCard)
  }
  if (typeof ResizeObserver !== 'undefined' && tabsBarRef.value) {
    resizeObserver = new ResizeObserver(() => {
      updateTabsBarWidth()
    })
    resizeObserver.observe(tabsBarRef.value)
  }
})

onBeforeUnmount(() => {
  hideHoverCard()
  if (typeof window !== 'undefined') {
    window.removeEventListener('blur', hideHoverCard)
  }
  resizeObserver?.disconnect()
  resizeObserver = null
})

watch(
  () => props.tabs,
  () => {
    if (!draggedTabId.value) {
      previewTabs.value = []
    }
  },
  { deep: true }
)

function startDrag(event: DragEvent, tabId: string) {
  hideHoverCard()
  draggedTabId.value = tabId
  previewTabs.value = [...props.tabs]
  lastDropTarget.value = ''
  lastValidDragPoint = null
  droppedInsideBar = false
  event.dataTransfer?.setData('text/plain', tabId)
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
  }
}

function isTearOffY(clientY: number): boolean {
  const bottom = tabsBarRef.value?.getBoundingClientRect().bottom ?? 48
  return clientY > bottom + 38
}

function onDragging(event: DragEvent, _tab: FlowDeskTabItem) {
  if (!draggedTabId.value) return
  if (event.clientX === 0 && event.clientY === 0) return
  lastValidDragPoint = { x: event.clientX, y: event.clientY }
  if (isTearOffY(event.clientY)) {
    emit('tear-preview', { x: event.clientX, y: event.clientY })
  } else {
    emit('tear-preview', null)
  }
}

function previewDrop(event: DragEvent, targetTabId: string) {
  if (!draggedTabId.value || draggedTabId.value === targetTabId) {
    return
  }
  const targetElement = event.currentTarget as HTMLElement
  const rect = targetElement.getBoundingClientRect()
  const position: 'before' | 'after' = event.clientX < rect.left + rect.width / 2 ? 'before' : 'after'
  const signature = `${targetTabId}:${position}`
  if (lastDropTarget.value === signature) {
    return
  }
  const targetPreviewIndex = previewTabs.value.findIndex((tab) => tab.id === targetTabId)
  const fromPreviewIndex = previewTabs.value.findIndex((tab) => tab.id === draggedTabId.value)
  if (fromPreviewIndex < 0 || targetPreviewIndex < 0) {
    return
  }
  const insertIndex = position === 'before' ? targetPreviewIndex : targetPreviewIndex + 1
  const normalizedInsertIndex = fromPreviewIndex < insertIndex ? insertIndex - 1 : insertIndex
  if (fromPreviewIndex === normalizedInsertIndex) {
    dropIndicator.value = { id: targetTabId, position }
    lastDropTarget.value = signature
    return
  }
  const nextTabs = [...previewTabs.value]
  const [tab] = nextTabs.splice(fromPreviewIndex, 1)
  if (tab) {
    nextTabs.splice(normalizedInsertIndex, 0, tab)
    previewTabs.value = nextTabs
    dropIndicator.value = { id: targetTabId, position }
    lastDropTarget.value = signature
  }
}

function dropTab() {
  if (!draggedTabId.value) {
    return
  }
  droppedInsideBar = true
  const fromIndex = props.tabs.findIndex((tab) => tab.id === draggedTabId.value)
  const previewIndex = previewTabs.value.findIndex((tab) => tab.id === draggedTabId.value)
  if (fromIndex >= 0 && previewIndex >= 0) {
    emit('reorder', fromIndex, previewIndex)
  }
  cancelDrag()
}

function finishDrag(event: DragEvent, tab: FlowDeskTabItem) {
  const pt = (event.clientX > 0 || event.clientY > 0)
    ? { x: event.clientX, y: event.clientY }
    : lastValidDragPoint
  if (!droppedInsideBar && pt && isTearOffY(pt.y)) {
    emit('tear-off', { tab, x: pt.x, y: pt.y })
  }
  cancelDrag()
}

function cancelDrag() {
  draggedTabId.value = ''
  previewTabs.value = []
  lastDropTarget.value = ''
  dropIndicator.value = null
  lastValidDragPoint = null
  droppedInsideBar = false
  emit('tear-preview', null)
}

watch(
  () => props.activeTabId,
  async () => {
    if (hoverCard.value.visible) {
      hoverCard.value.isActive = hoverCard.value.tabId === props.activeTabId
    }
    await nextTick()
    const activeEl = tabsBarRef.value?.querySelector('.fd-tabs__item.active') as HTMLElement | null
    activeEl?.scrollIntoView({ behavior: 'smooth', inline: 'nearest', block: 'nearest' })
  }
)

function handleWheel(event: WheelEvent) {
  const el = tabsBarRef.value
  if (!el || el.scrollWidth <= el.clientWidth) return
  const delta = Math.abs(event.deltaX) > Math.abs(event.deltaY) ? event.deltaX : event.deltaY
  if (delta !== 0) {
    event.preventDefault()
    el.scrollLeft += delta
  }
}

function handleBackgroundClick(event: MouseEvent) {
  if (event.target === event.currentTarget) {
    emit('background-click')
  }
}
</script>

<style scoped>
.fd-tabs {
  flex: 1;
  display: flex;
  align-items: center;
  min-width: 0;
  height: 36px;
  gap: 5px;
  overflow-x: auto;
  overflow-y: hidden;
  scrollbar-width: none;
  -ms-overflow-style: none;
  overscroll-behavior-inline: contain;
}

.fd-tabs::-webkit-scrollbar {
  display: none;
  width: 0;
  height: 0;
}

.fd-tabs__item {
  position: relative;
  height: 32px;
  min-width: 84px;
  max-width: 176px;
  padding: 0 10px;
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 6px;
  color: var(--fd-tab-text, var(--fd-text-secondary));
  background: var(--fd-tab-bg, var(--fd-bg-subtle));
  border: 1px solid var(--fd-border-default, var(--fd-border));
  border-radius: var(--fd-radius-sm, 5px);
  cursor: pointer;
  white-space: nowrap;
  overflow: hidden;
  transition: background 0.16s ease, color 0.16s ease, border-color 0.16s ease, transform 0.18s ease, opacity 0.18s ease, margin 0.18s ease;
}

.fd-tabs__label {
  min-width: 0;
  flex: 1 1 auto;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-tabs__item:hover {
  background: var(--fd-tab-hover-bg, var(--fd-bg-subtle));
  border-color: var(--fd-border-strong, var(--fd-border-default));
  color: var(--fd-text-primary);
}

.fd-tabs__item.active {
  flex-shrink: 0;
  min-width: 84px;
  color: var(--fd-primary-foreground, #fff);
  background: var(--fd-primary);
  border-color: var(--fd-primary);
}

.fd-tabs--tier-two-ellipsis .fd-tabs__item,
.fd-tabs--tier-two-dot .fd-tabs__item,
.fd-tabs--tier-one-dot .fd-tabs__item {
  flex: 0 0 auto;
  min-width: 0;
  max-width: none;
}

.fd-tabs--tier-two-ellipsis .fd-tabs__item,
.fd-tabs--tier-two-dot .fd-tabs__item {
  padding: 0 7px;
  gap: 4px;
}

.fd-tabs--tier-one-dot .fd-tabs__item {
  padding: 0 6px;
  gap: 3px;
}

.fd-tabs--tier-two-ellipsis .fd-tabs__label,
.fd-tabs--tier-two-dot .fd-tabs__label,
.fd-tabs--tier-one-dot .fd-tabs__label {
  overflow: visible;
  text-overflow: clip;
}

.fd-tabs__item--dragging {
  opacity: 0.62;
  transform: translateY(-2px);
}

.fd-tabs__item--drop-before::before,
.fd-tabs__item--drop-after::after {
  content: "";
  position: absolute;
  top: 5px;
  bottom: 5px;
  width: 2px;
  border-radius: 2px;
  background: var(--fd-primary);
}

.fd-tabs__item--drop-before::before {
  left: -4px;
}

.fd-tabs__item--drop-after::after {
  right: -4px;
}

.fd-tabs__close {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
}

.fd-tabs__close:hover {
  color: var(--fd-danger-text, #dc2626);
}
</style>

<style>
.fd-tab-hover-card {
  position: fixed;
  z-index: 3200;
  min-width: 140px;
  max-width: 300px;
  padding: 8px 11px;
  background: var(--fd-surface-elevated, var(--fd-bg-elevated, #ffffff));
  border: 1px solid var(--fd-glass-border, var(--fd-border-default, rgba(15, 23, 42, 0.11)));
  border-radius: 8px;
  box-shadow: var(--fd-shadow-popover, 0 10px 26px -6px rgba(15, 23, 42, 0.18));
  backdrop-filter: var(--fd-glass-blur-strong, none);
  -webkit-backdrop-filter: var(--fd-glass-blur-strong, none);
  pointer-events: none;
  user-select: none;
  transition: left 0.12s cubic-bezier(0.2, 0, 0, 1), top 0.12s cubic-bezier(0.2, 0, 0, 1);
}

.fd-tab-hover-card__title-row {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.fd-tab-hover-card__dot {
  flex: 0 0 auto;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--fd-text-muted, #94a3b8);
}

.fd-tab-hover-card.is-active .fd-tab-hover-card__dot {
  background: var(--fd-primary, #0f766e);
}

.fd-tab-hover-card__title {
  font-size: 13px;
  font-weight: 600;
  line-height: 1.35;
  color: var(--fd-text-primary, #0f172a);
  word-break: break-word;
}

.fd-tab-hover-card__badge {
  flex: 0 0 auto;
  padding: 0 5px;
  font-size: 10px;
  line-height: 16px;
  font-weight: 500;
  color: var(--fd-tag-text, #115e59);
  background: var(--fd-primary-soft, rgba(15, 118, 110, 0.12));
  border-radius: 4px;
}

.fd-tab-hover-card__hint {
  margin-top: 3px;
  padding-left: 12px;
  font-size: 11px;
  line-height: 1.3;
  color: var(--fd-text-muted, #64748b);
  white-space: nowrap;
}
</style>
