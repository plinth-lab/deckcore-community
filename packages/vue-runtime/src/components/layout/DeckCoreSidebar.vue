<script setup lang="ts">
/* Sidebar visibility is permission-filtered by the host; this view only handles expansion and selection events. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { ChevronsUpDown, History, KeyRound, LogOut, Palette, Search, SlidersHorizontal } from 'lucide-vue-next'
import { readFlowDeskBootstrap } from '../../bootstrap'
import { formatShortcutBinding, GLOBAL_SEARCH_SHORTCUT, isMacPlatform } from '../../services/commandShortcuts'
import { prewarmChunk } from '../../services/chunkPrewarmer'
import DeckCoreSidebarMenu from './DeckCoreSidebarMenu.vue'
import { resolvePinnedMenus } from '../../services/menuPins'
import type { FlowDeskMenuItem } from './types'

defineOptions({ name: 'DeckCoreSidebar' })

const bootstrapConfig = computed(() => readFlowDeskBootstrap())
const brandTitle = computed(() => bootstrapConfig.value.title?.trim() || '磐台 DeckCore')
const showLegacyEntry = computed(() => Boolean(bootstrapConfig.value.user?.legacyUrl))
const showChangePassword = computed(
  () => Boolean(bootstrapConfig.value.user?.changePasswordUrl || bootstrapConfig.value.portalMeta?.changePasswordApi)
)
const userInitial = computed(() => {
  const name = props.username.trim()
  return name ? name.slice(0, 1).toUpperCase() : 'U'
})

const props = withDefaults(defineProps<{
  menus: FlowDeskMenuItem[]
  activeTabId: string
  collapsed: boolean
  mobile: boolean
  open: boolean
  openSubmenus: string[]
  username: string
  pinnedMenuIds?: string[]
}>(), {
  pinnedMenuIds: () => []
})

const emit = defineEmits<{
  (event: 'open-menu', menu: FlowDeskMenuItem, resetFilters: boolean): void
  (event: 'open-menu-window', menu: FlowDeskMenuItem): void
  (event: 'context-menu', mouseEvent: MouseEvent, menu: FlowDeskMenuItem): void
  (event: 'toggle-submenu', menuId: string): void
  (event: 'user-command', command: string): void
  (event: 'unpin-menu', menuId: string): void
  (event: 'open-search'): void
}>()

const searchShortcutText = formatShortcutBinding(GLOBAL_SEARCH_SHORTCUT, isMacPlatform())

function selectUserCommand(command: string) {
  userDropdownVisible.value = false
  emit('user-command', command)
}

function handleDocumentClick(event: MouseEvent) {
  if (userDropdownVisible.value && !userDropdownRoot.value?.contains(event.target as Node)) {
    userDropdownVisible.value = false
  }
}

onMounted(() => {
  document.addEventListener('click', handleDocumentClick)
})

onBeforeUnmount(() => {
  document.removeEventListener('click', handleDocumentClick)
})

function forwardOpenMenu(menu: FlowDeskMenuItem, resetFilters: boolean) {
  emit('open-menu', menu, resetFilters)
}

function forwardContextMenu(event: MouseEvent, menu: FlowDeskMenuItem) {
  emit('context-menu', event, menu)
}

function handlePinnedClick(event: MouseEvent, menu: FlowDeskMenuItem) {
  if (event.metaKey || event.ctrlKey) {
    emit('open-menu-window', menu)
    return
  }
  forwardOpenMenu(menu, true)
}

const userDropdownRoot = ref<HTMLElement | null>(null)
const userDropdownVisible = ref(false)
const pinnedEntries = computed(() => resolvePinnedMenus(props.menus, props.pinnedMenuIds))

function clearMenuKeyword() {
  // Search is unified into the global Command Palette (Cmd/Ctrl+Shift+F).
}

defineExpose({ clearMenuKeyword })
</script>

<template>
  <aside
    class="fd-sidebar"
    :class="{ collapsed, mobile, 'mobile-open': mobile && open }"
    :aria-hidden="mobile && !open"
  >
    <div class="fd-sidebar__brand" :title="brandTitle">
      <svg
        class="fd-sidebar__brand-mark"
        viewBox="0 0 28 28"
        fill="none"
        aria-hidden="true"
      >
        <path d="M4 6h20v5H4zM7 13h14v5H7zM4 20h20v3H4z" fill="currentColor" />
      </svg>
      <span v-show="!collapsed" class="fd-sidebar__brand-title">{{ brandTitle }}</span>
    </div>

    <div class="fd-sidebar__search">
      <button
        type="button"
        class="fd-sidebar__search-btn"
        data-fd-cmd-trigger
        data-dc-prewarm="command-palette"
        :title="`功能搜索（${searchShortcutText}）`"
        :aria-label="`功能搜索（${searchShortcutText}）`"
        @pointerenter="prewarmChunk('command-palette')"
        @focus="prewarmChunk('command-palette')"
        @click="emit('open-search')"
      >
        <Search :size="13" aria-hidden="true" />
        <span v-show="!collapsed" class="fd-sidebar__search-label">功能搜索</span>
        <kbd v-show="!collapsed" class="fd-sidebar__search-kbd">{{ searchShortcutText }}</kbd>
      </button>
    </div>

    <nav class="fd-sidebar__menu">
      <div
        v-if="pinnedEntries.length"
        class="fd-sidebar__pinned"
        data-fd-pinned-menus
      >
        <div v-show="!collapsed" class="fd-sidebar__pinned-header">
          <span>常用置顶</span>
        </div>
        <div
          v-for="entry in pinnedEntries"
          :key="`pin:${entry.menu.id}`"
          class="fd-sidebar__pinned-row"
        >
          <button
            class="fd-sidebar__item fd-sidebar__pinned-item"
            :class="{ active: activeTabId === entry.menu.id }"
            type="button"
            :title="entry.breadcrumb"
            @click="handlePinnedClick($event, entry.menu)"
            @contextmenu.prevent.stop="forwardContextMenu($event, entry.menu)"
          >
            <span class="fd-sidebar__item-main">
              <span class="fd-sidebar__icon fd-sidebar__pinned-icon" aria-hidden="true">
                <svg
                  viewBox="0 0 16 16"
                  width="12"
                  height="12"
                  fill="currentColor"
                >
                  <path d="M9.828.722a.5.5 0 0 1 .354.146l4.95 4.95a.5.5 0 0 1 0 .707c-.48.48-1.072.588-1.503.588-.177 0-.335-.018-.46-.039l-3.134 3.134a6 6 0 0 1 .16 1.013c.046.702-.032 1.687-.72 2.375a.5.5 0 0 1-.707 0l-2.829-2.828-3.182 3.182c-.195.195-1.219.902-1.414.707s.512-1.22.707-1.414l3.182-3.182-2.828-2.829a.5.5 0 0 1 0-.707c.688-.688 1.673-.767 2.375-.72a6 6 0 0 1 1.013.16l3.134-3.133a3 3 0 0 1-.04-.461c0-.43.108-1.022.589-1.503a.5.5 0 0 1 .353-.146" />
                </svg>
              </span>
              <span v-show="!collapsed" class="fd-sidebar__label">
                {{ entry.menu.name }}
                <span v-if="entry.duplicateName && entry.parentName" class="fd-sidebar__pinned-parent">{{ entry.parentName }}</span>
              </span>
            </span>
          </button>
          <button
            v-show="!collapsed"
            class="fd-sidebar__unpin-btn"
            type="button"
            title="取消置顶"
            aria-label="取消置顶"
            @click.stop="emit('unpin-menu', entry.menu.id)"
          >×</button>
        </div>
      </div>

      <DeckCoreSidebarMenu
        :menus="menus"
        :active-tab-id="activeTabId"
        :collapsed="collapsed"
        :open-submenus="openSubmenus"
        :pinned-menu-ids="pinnedMenuIds"
        @open-menu="forwardOpenMenu"
        @open-menu-window="$emit('open-menu-window', $event)"
        @context-menu="forwardContextMenu"
        @toggle-submenu="$emit('toggle-submenu', $event)"
      />
    </nav>

    <div
      ref="userDropdownRoot"
      class="fd-sidebar__user"
    >
      <button
        class="fd-sidebar__user-info"
        :class="{ 'is-open': userDropdownVisible }"
        type="button"
        :aria-label="`${username}，账号设置`"
        aria-haspopup="menu"
        :aria-expanded="userDropdownVisible"
        @click="userDropdownVisible = !userDropdownVisible"
        @keydown.escape.prevent="userDropdownVisible = false"
      >
        <span class="fd-sidebar__user-avatar" aria-hidden="true">{{ userInitial }}</span>
        <span v-show="!collapsed" class="fd-sidebar__user-meta">
          <span class="fd-sidebar__user-name">{{ username }}</span>
        </span>
        <ChevronsUpDown
          v-show="!collapsed"
          class="fd-sidebar__user-chevron"
          :size="14"
          aria-hidden="true"
        />
      </button>
      <div v-if="userDropdownVisible" class="fd-sidebar__user-dropdown" role="menu">
        <div class="fd-sidebar__user-header">
          <span class="fd-sidebar__user-avatar fd-sidebar__user-avatar--sm" aria-hidden="true">{{ userInitial }}</span>
          <div class="fd-sidebar__user-header-text">
            <span class="fd-sidebar__user-header-name">{{ username }}</span>
            <span class="fd-sidebar__user-header-sub">当前登录账号</span>
          </div>
        </div>
        <div class="fd-sidebar__user-group">
          <button
            class="fd-sidebar__user-item"
            type="button"
            role="menuitem"
            @click="selectUserCommand('profile')"
          ><SlidersHorizontal :size="15" aria-hidden="true" /><span>外观偏好</span></button>
          <button
            class="fd-sidebar__user-item"
            type="button"
            role="menuitem"
            @click="selectUserCommand('theme-workshop')"
          ><Palette :size="15" aria-hidden="true" /><span>主题工坊</span></button>
          <button
            v-if="showChangePassword"
            class="fd-sidebar__user-item"
            type="button"
            role="menuitem"
            @click="selectUserCommand('password')"
          ><KeyRound :size="15" aria-hidden="true" /><span>修改密码</span></button>
          <button
            v-if="showLegacyEntry"
            class="fd-sidebar__user-item"
            type="button"
            role="menuitem"
            @click="selectUserCommand('classic')"
          ><History :size="15" aria-hidden="true" /><span>返回旧版</span></button>
        </div>
        <div class="fd-sidebar__user-divider" role="separator"></div>
        <div class="fd-sidebar__user-group">
          <button
            class="fd-sidebar__user-item fd-sidebar__user-item--danger"
            type="button"
            role="menuitem"
            @click="selectUserCommand('logout')"
          ><LogOut :size="15" aria-hidden="true" /><span>退出登录</span></button>
        </div>
      </div>
    </div>

  </aside>
</template>



<style scoped>

.fd-sidebar__brand {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 0 0 auto;
  min-height: 52px;
  min-width: 0;
  padding: 8px 12px;
  overflow: hidden;
  border-bottom: 1px solid var(--fd-sidebar-border);
  color: var(--fd-sidebar-text-strong);
}

.fd-sidebar__brand-mark {
  width: 22px;
  height: 24px;
  flex-shrink: 0;
}

.fd-sidebar__brand-title {
  flex: 1 1 auto;
  min-width: 0;
  font-size: 14px;
  font-weight: 700;
  letter-spacing: -0.02em;
  line-height: 1.3;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow: hidden;
  text-overflow: ellipsis;
  word-break: break-word;
}

.fd-sidebar.collapsed .fd-sidebar__brand {
  padding: 0 14px;
}

.fd-sidebar__user-info:focus-visible {
  outline: 2px solid var(--fd-sidebar-active-indicator);
  outline-offset: -3px;
}

.fd-sidebar {
  position: relative;
  z-index: 2;
  flex: 0 0 218px;
  width: 218px;
  height: 100vh;
  min-height: 0;
  /* The nav owns scrolling; the account menu must extend beyond a collapsed rail. */
  overflow: visible;
  color: var(--fd-sidebar-text, rgba(255, 255, 255, 0.8));
  background: var(--fd-surface-sidebar, var(--fd-sidebar-bg, #18202c));
  backdrop-filter: var(--fd-glass-blur, none);
  -webkit-backdrop-filter: var(--fd-glass-blur, none);
  display: flex;
  flex-direction: column;
  transition: width 0.2s ease;
  border-right: 1px solid var(--fd-glass-border, var(--fd-sidebar-border, rgba(255, 255, 255, 0.08)));
}

.fd-sidebar.collapsed {
  flex-basis: 52px;
  width: 52px;
}

.fd-sidebar.mobile {
  position: fixed;
  inset: 0 auto 0 0;
  z-index: 1001;
  width: min(190px, calc(100vw - 24px));
  height: 100dvh;
  flex-basis: auto;
  visibility: hidden;
  pointer-events: none;
  transform: translate3d(-100%, 0, 0);
  transition: transform 0.2s ease, visibility 0.2s ease;
}

.fd-sidebar.mobile.mobile-open {
  visibility: visible;
  pointer-events: auto;
  transform: translate3d(0, 0, 0);
  box-shadow: 14px 0 34px rgba(15, 23, 42, 0.26);
}

.fd-sidebar__user {
  position: relative;
  flex: 0 0 auto;
  margin-top: auto;
  box-sizing: border-box;
  padding: 8px;
  display: flex;
  align-items: center;
  border-top: 1px solid var(--fd-sidebar-divider, rgba(0, 0, 0, 0.14));
}

.fd-sidebar__user-info {
  width: 100%;
  min-height: 38px;
  padding: 5px 8px;
  display: flex;
  align-items: center;
  gap: 9px;
  border: 0;
  border-radius: var(--fd-radius-md, 8px);
  color: inherit;
  background: transparent;
  cursor: pointer;
  transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), color 160ms cubic-bezier(0.22, 1, 0.36, 1);
}

.fd-sidebar__user-info:hover,
.fd-sidebar__user-info.is-open {
  background: var(--fd-sidebar-hover, rgba(255, 255, 255, 0.08));
}

.fd-sidebar__user-avatar {
  flex: 0 0 26px;
  width: 26px;
  height: 26px;
  border-radius: 7px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  font-weight: 700;
  line-height: 1;
  color: var(--fd-primary-foreground, #fff);
  background: var(--fd-primary, #3b5b8a);
}

.fd-sidebar__user-avatar--sm {
  flex: 0 0 28px;
  width: 28px;
  height: 28px;
}

.fd-sidebar__user-meta {
  min-width: 0;
  flex: 1 1 auto;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
}

.fd-sidebar__user-name {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.3;
  color: var(--fd-sidebar-text-strong, #fff);
}

.fd-sidebar__user-chevron {
  flex: 0 0 auto;
  color: var(--fd-sidebar-muted, rgba(255, 255, 255, 0.68));
  transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1);
}

.fd-sidebar__user-info:hover .fd-sidebar__user-chevron,
.fd-sidebar__user-info.is-open .fd-sidebar__user-chevron {
  color: var(--fd-sidebar-text-strong, #fff);
}

.fd-sidebar__user-dropdown {
  position: absolute;
  bottom: calc(100% + 6px);
  left: 8px;
  right: 8px;
  min-width: 174px;
  z-index: 2100;
  padding: 6px;
  border: 1px solid var(--fd-border-default, rgba(148, 163, 184, 0.24));
  border-radius: var(--fd-radius-lg, 10px);
  background: var(--fd-surface-elevated, var(--fd-bg-elevated, #fff));
  backdrop-filter: var(--fd-glass-blur-strong, none);
  -webkit-backdrop-filter: var(--fd-glass-blur-strong, none);
  box-shadow: var(--fd-shadow-popover, 0 10px 28px rgba(15, 23, 42, 0.16));
}

.fd-sidebar__user-header {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 6px 8px 9px;
  margin-bottom: 4px;
  border-bottom: 1px solid var(--fd-border-subtle, rgba(148, 163, 184, 0.16));
}

.fd-sidebar__user-header-text {
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.fd-sidebar__user-header-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.3;
  color: var(--fd-text-primary, #0f172a);
}

.fd-sidebar__user-header-sub {
  font-size: 12px;
  line-height: 1.35;
  color: var(--fd-text-muted, #64748b);
}

.fd-sidebar__user-group {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fd-sidebar__user-divider {
  height: 1px;
  margin: 5px 4px;
  background: var(--fd-border-subtle, rgba(148, 163, 184, 0.16));
}

.fd-sidebar__user-item {
  width: 100%;
  min-height: 34px;
  padding: 6px 10px;
  border: 0;
  border-radius: var(--fd-radius-sm, 6px);
  display: flex;
  align-items: center;
  gap: 9px;
  color: var(--fd-text-primary, #334155);
  background: transparent;
  cursor: pointer;
  font-size: 13px;
  font-weight: 500;
  line-height: 1.3;
  text-align: left;
  transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), color 160ms cubic-bezier(0.22, 1, 0.36, 1);
}

.fd-sidebar__user-item:hover {
  color: var(--fd-primary, #3b5b8a);
  background: var(--fd-bg-subtle, rgba(148, 163, 184, 0.12));
}

.fd-sidebar__user-item--danger:hover {
  color: var(--fd-danger, #dc2626);
  background: var(--fd-danger-soft, rgba(220, 38, 38, 0.1));
}

.fd-sidebar__search {
  flex: 0 0 auto;
  padding: 8px;
  border-bottom: 1px solid var(--fd-sidebar-divider, rgba(0, 0, 0, 0.25));
}

.fd-sidebar__search-btn {
  width: 100%;
  height: 30px;
  padding: 0 9px;
  border-radius: 7px;
  border: 1px solid var(--fd-sidebar-input-border, rgba(255, 255, 255, 0.14));
  background: var(--fd-sidebar-input-bg, rgba(255, 255, 255, 0.08));
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.72));
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 12.5px;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
}

.fd-sidebar.collapsed .fd-sidebar__search-btn {
  padding: 0;
  justify-content: center;
}

.fd-sidebar__search-btn:hover {
  border-color: var(--fd-primary, #6366f1);
  background: var(--fd-sidebar-hover, rgba(255, 255, 255, 0.13));
  color: var(--fd-sidebar-text-strong, #ffffff);
}

.fd-sidebar__search-label {
  flex: 1 1 auto;
  text-align: left;
  white-space: nowrap;
}

.fd-sidebar__search-kbd {
  flex: 0 0 auto;
  padding: 1px 5px;
  border-radius: 4px;
  border: 1px solid rgba(255, 255, 255, 0.16);
  background: rgba(0, 0, 0, 0.18);
  font-family: var(--fd-font-mono, monospace);
  font-size: 10.5px;
  line-height: 1.3;
  color: inherit;
}

.fd-sidebar__menu {
  min-height: 0;
  flex: 1;
  overflow-y: auto;
  overflow-x: hidden;
  scrollbar-width: none;
  padding: 5px 0;
}

.fd-sidebar__menu::-webkit-scrollbar {
  width: 0;
  height: 0;
  display: none;
}

.fd-sidebar__empty {
  padding: 14px 12px;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.62));
  font-size: 13px;
  text-align: center;
}

.fd-sidebar__item,
.fd-sidebar :deep(.fd-sidebar__item) {
  width: 100%;
  border: 0;
  color: inherit;
  background: transparent;
  cursor: pointer;
  text-align: left;
  transition: background 0.16s ease, color 0.16s ease;
}

.fd-sidebar__item,
.fd-sidebar :deep(.fd-sidebar__item) {
  min-height: 50px;
  padding: 0 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.fd-sidebar__item-main,
.fd-sidebar :deep(.fd-sidebar__item-main) {
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 10px;
}

.fd-sidebar__item:hover,
.fd-sidebar :deep(.fd-sidebar__item:hover) {
  background: var(--fd-sidebar-hover, rgba(255, 255, 255, 0.07));
}

.fd-sidebar__item.active,
.fd-sidebar :deep(.fd-sidebar__item.active) {
  color: var(--fd-sidebar-active-text, #fff);
  background: var(--fd-sidebar-active-bg, var(--fd-primary));
  box-shadow: inset 3px 0 0 var(--fd-sidebar-active-indicator, #5eead4);
  font-weight: 500;
}

.fd-sidebar__icon,
.fd-sidebar :deep(.fd-sidebar__icon) {
  width: 18px;
  min-width: 18px;
  text-align: center;
}

.fd-sidebar__text-icon,
.fd-sidebar :deep(.fd-sidebar__text-icon) {
  font-size: 13px;
  line-height: 1;
  color: var(--fd-sidebar-text, rgba(219, 229, 243, 0.92));
}

.fd-sidebar__bullet,
.fd-sidebar :deep(.fd-sidebar__bullet) {
  font-size: 14px;
  line-height: 1;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.68));
}

.fd-sidebar :deep(.fd-sidebar__submenu) {
  background: var(--fd-sidebar-submenu-bg, rgba(0, 0, 0, 0.2));
}

.fd-sidebar :deep(.fd-sidebar__label) {
  min-width: 0;
  white-space: normal;
  word-break: break-word;
  line-height: 1.35;
}

.fd-sidebar :deep(.fd-sidebar__arrow) {
  padding-left: 8px;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.68));
  font-size: 13px;
}

.fd-sidebar.collapsed .fd-sidebar__item,
.fd-sidebar.collapsed :deep(.fd-sidebar__item) {
  padding-left: 0;
  padding-right: 0;
  justify-content: center;
}

.fd-sidebar.collapsed .fd-sidebar__item-main,
.fd-sidebar.collapsed :deep(.fd-sidebar__item-main) {
  width: 18px;
  gap: 0;
  justify-content: center;
}

.fd-sidebar.collapsed .fd-sidebar__item.active,
.fd-sidebar.collapsed :deep(.fd-sidebar__item.active) {
  box-shadow: none;
}

.fd-sidebar.collapsed .fd-sidebar__user-info {
  justify-content: center;
  padding: 5px;
}

.fd-sidebar.collapsed .fd-sidebar__user-dropdown {
  left: 8px;
  right: auto;
  width: 184px;
}

.fd-sidebar__pinned {
  margin-bottom: 6px;
  padding-bottom: 6px;
  border-bottom: 1px solid var(--fd-sidebar-border, rgba(255, 255, 255, 0.1));
}

.fd-sidebar__pinned-header {
  padding: 4px 14px 4px;
  font-size: 13px;
  letter-spacing: 0.4px;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.5));
  user-select: none;
}

.fd-sidebar__pinned-row {
  position: relative;
  display: flex;
  align-items: center;
}

.fd-sidebar__pinned-item {
  min-height: 38px !important;
  padding-right: 28px !important;
}

.fd-sidebar__pinned-icon {
  color: var(--fd-sidebar-pin-accent, #5eead4);
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.fd-sidebar__pinned-item.active .fd-sidebar__pinned-icon {
  color: var(--fd-sidebar-active-text, #fff);
}

.fd-sidebar__pinned-parent {
  margin-left: 5px;
  font-size: 13px;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.5));
}

.fd-sidebar__pinned-item.active .fd-sidebar__pinned-parent {
  color: var(--fd-sidebar-active-text, rgba(255, 255, 255, 0.78));
  opacity: 0.8;
}

.fd-sidebar__unpin-btn {
  position: absolute;
  right: 6px;
  top: 50%;
  transform: translateY(-50%);
  width: 20px;
  height: 20px;
  padding: 0;
  border: 0;
  border-radius: 3px;
  color: var(--fd-sidebar-muted, rgba(219, 229, 243, 0.58));
  background: transparent;
  font-size: 14px;
  line-height: 1;
  cursor: pointer;
  opacity: 0;
  transition: opacity 0.14s ease, color 0.14s ease, background 0.14s ease;
}

.fd-sidebar__pinned-row:hover .fd-sidebar__unpin-btn,
.fd-sidebar__unpin-btn:focus-visible {
  opacity: 1;
}

.fd-sidebar__unpin-btn:hover {
  color: var(--fd-sidebar-text-strong, #fff);
  background: var(--fd-sidebar-hover, rgba(255, 255, 255, 0.14));
}

.fd-sidebar :deep(.fd-sidebar__pin-mark) {
  flex: 0 0 auto;
  margin-left: 6px;
  color: var(--fd-sidebar-pin-accent, rgba(95, 184, 120, 0.85));
  display: inline-flex;
  align-items: center;
}

.fd-sidebar :deep(.fd-sidebar__item.active .fd-sidebar__pin-mark) {
  color: var(--fd-sidebar-active-text, rgba(255, 255, 255, 0.9));
}

.fd-sidebar.collapsed .fd-sidebar__pinned-item {
  padding-right: 0 !important;
}
</style>
