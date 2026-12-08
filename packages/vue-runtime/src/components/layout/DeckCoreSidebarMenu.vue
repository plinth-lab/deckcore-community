<template>
  <template v-for="menu in menus" :key="menu.id">
    <div v-if="hasChildren(menu)" class="fd-sidebar__group">
      <button
        class="fd-sidebar__item"
        :class="{ 'fd-sidebar__item--parent': depth > 0 }"
        type="button"
        :title="collapsed ? menu.name : ''"
        :style="itemStyle"
        @click="$emit('toggle-submenu', menu.id)"
      >
        <span class="fd-sidebar__item-main">
          <span class="fd-sidebar__icon">
            <i v-if="iconIsGlyph(resolvedIcon(menu))" :class="iconClasses(resolvedIcon(menu))"></i>
            <span v-else class="fd-sidebar__bullet">•</span>
          </span>
          <span v-show="!collapsed" class="fd-sidebar__label">{{ menu.name }}</span>
        </span>
        <span v-show="!collapsed" class="fd-sidebar__arrow">{{ openSubmenus.includes(menu.id) ? '▼' : '▶' }}</span>
      </button>
      <div v-show="openSubmenus.includes(menu.id) && !collapsed" class="fd-sidebar__submenu">
        <DeckCoreSidebarMenu
          :menus="menu.children || []"
          :active-tab-id="activeTabId"
          :collapsed="collapsed"
          :open-submenus="openSubmenus"
          :pinned-menu-ids="pinnedMenuIds"
          :depth="depth + 1"
          @open-menu="forwardOpenMenu"
          @open-menu-window="emit('open-menu-window', $event)"
          @context-menu="forwardContextMenu"
          @toggle-submenu="$emit('toggle-submenu', $event)"
        />
      </div>
    </div>
    <button
      v-else
      class="fd-sidebar__item"
      :class="{ active: activeTabId === menu.id }"
      type="button"
      :title="collapsed ? menu.name : ''"
      :style="itemStyle"
      @click="handleLeafClick($event, menu)"
      @contextmenu.prevent.stop="$emit('context-menu', $event, menu)"
    >
      <span class="fd-sidebar__item-main">
        <span v-show="!collapsed" class="fd-sidebar__label">{{ menu.name }}</span>
      </span>
      <span v-if="!collapsed && isPinned(menu.id)" class="fd-sidebar__pin-mark" title="已置顶（右键可取消）" aria-hidden="true">
        <svg viewBox="0 0 16 16" width="11" height="11" fill="currentColor">
          <path d="M9.828.722a.5.5 0 0 1 .354.146l4.95 4.95a.5.5 0 0 1 0 .707c-.48.48-1.072.588-1.503.588-.177 0-.335-.018-.46-.039l-3.134 3.134a6 6 0 0 1 .16 1.013c.046.702-.032 1.687-.72 2.375a.5.5 0 0 1-.707 0l-2.829-2.828-3.182 3.182c-.195.195-1.219.902-1.414.707s.512-1.22.707-1.414l3.182-3.182-2.828-2.829a.5.5 0 0 1 0-.707c.688-.688 1.673-.767 2.375-.72a6 6 0 0 1 1.013.16l3.134-3.133a3 3 0 0 1-.04-.461c0-.43.108-1.022.589-1.503a.5.5 0 0 1 .353-.146" />
        </svg>
      </span>
    </button>
  </template>
</template>

<script setup lang="ts">
/* Menu recursion preserves active-path state while allowing collapsed groups to reopen on refresh. */
import { computed } from 'vue'
import type { FlowDeskMenuItem } from './types'

defineOptions({ name: 'DeckCoreSidebarMenu' })

const props = withDefaults(defineProps<{
  menus: FlowDeskMenuItem[]
  activeTabId: string
  collapsed: boolean
  openSubmenus: string[]
  pinnedMenuIds?: string[]
  depth?: number
}>(), {
  pinnedMenuIds: () => [],
  depth: 0
})

const pinnedIdSet = computed(() => new Set(props.pinnedMenuIds || []))

function isPinned(menuId: string) {
  return pinnedIdSet.value.has(menuId)
}

const emit = defineEmits<{
  (event: 'open-menu', menu: FlowDeskMenuItem, resetFilters: boolean): void
  (event: 'open-menu-window', menu: FlowDeskMenuItem): void
  (event: 'context-menu', mouseEvent: MouseEvent, menu: FlowDeskMenuItem): void
  (event: 'toggle-submenu', menuId: string): void
}>()

const itemStyle = computed(() => props.collapsed
  ? {}
  : { paddingLeft: `${14 + props.depth * 16}px` })

function hasChildren(menu: FlowDeskMenuItem) {
  return Array.isArray(menu.children) && menu.children.length > 0
}

/**
 * Keep the navigation readable when AUC has no icon for a group or leaf.
 * The fallback is based on the stable Chinese menu label and stays in this
 * presentation layer, so permission and menu ownership remain AUC-controlled.
 */
function resolvedIcon(menu: FlowDeskMenuItem) {
  if (menu.icon) {
    return menu.icon
  }
  const name = menu.name || ''
  if (name.includes('系统') || name.includes('配置')) {
    return 'layui-icon-set'
  }
  if (name.includes('客服') || name.includes('用户')) {
    return 'layui-icon-service'
  }
  if (name.includes('英雄') || name.includes('游戏')) {
    return 'layui-icon-console'
  }
  if (name.includes('日志')) {
    return 'layui-icon-log'
  }
  if (name.includes('报表') || name.includes('数据')) {
    return 'layui-icon-chart-screen'
  }
  return 'layui-icon-file'
}

/** Whether an icon value is a glyph font class (layui/fa) that should render as `<i>`. */
function iconIsGlyph(icon: string | undefined) {
  return (icon || '').startsWith('layui-icon-') || (icon || '').startsWith('fa-')
}

/** Resolve a glyph font class list; `fa-*` uses FontAwesome, everything else uses layui. */
function iconClasses(icon: string | undefined) {
  return (icon || '').startsWith('fa-') ? ['fa', icon || ''] : ['layui-icon', icon || '']
}

/**
 * Ctrl/Cmd click is the browser-native expectation for opening a navigation in a
 * new tab, so it must be forwarded before the shell treats it as a normal open.
 */
function handleLeafClick(event: MouseEvent, menu: FlowDeskMenuItem) {
  if (event.metaKey || event.ctrlKey) {
    emit('open-menu-window', menu)
    return
  }
  emit('open-menu', menu, true)
}

function forwardOpenMenu(menu: FlowDeskMenuItem, resetFilters: boolean) {
  emit('open-menu', menu, resetFilters)
}

function forwardContextMenu(event: MouseEvent, menu: FlowDeskMenuItem) {
  emit('context-menu', event, menu)
}
</script>
