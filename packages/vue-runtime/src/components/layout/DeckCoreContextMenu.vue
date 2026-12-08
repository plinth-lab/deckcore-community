<template>
  <div
    v-show="visible"
    class="fd-context-menu"
    :style="{ left: position.x + 'px', top: position.y + 'px' }"
    @click.stop
    @contextmenu.prevent.stop
  >
    <template v-if="source === 'menu'">
      <button v-if="!isPinned" class="fd-context-menu__item" type="button" @click="$emit('command', 'pinMenu')">置顶到顶部</button>
      <template v-else>
        <button class="fd-context-menu__item" type="button" @click="$emit('command', 'unpinMenu')">取消置顶</button>
        <button v-if="canMovePinnedTop" class="fd-context-menu__item" type="button" @click="$emit('command', 'pinMenuTop')">移到最前</button>
      </template>
      <button class="fd-context-menu__item fd-context-menu__split" type="button" @click="$emit('command', 'newWindowNoSearch')">不带搜索新窗口打开</button>
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'newWindowWithSearch')">带搜索新窗口打开</button>
    </template>
    <template v-if="source !== 'menu' && isExistingTab">
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'refresh')">刷新</button>
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'closeOther')">关闭其他</button>
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'closeLeft')">关闭左侧</button>
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'closeRight')">关闭右侧</button>
      <button v-if="canShare" class="fd-context-menu__item" type="button" @click="$emit('command', 'shareSearch')">分享搜索条件</button>
      <button class="fd-context-menu__item fd-context-menu__split" type="button" @click="$emit('command', 'newWindow')">新窗口打开</button>
    </template>
    <template v-else-if="source !== 'menu'">
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'openTab')">打开标签</button>
      <button class="fd-context-menu__item" type="button" @click="$emit('command', 'newWindow')">新窗口打开</button>
    </template>
  </div>
</template>

<script setup lang="ts">
/* Context-menu commands are emitted to the shell; this component never mutates tab state itself. */
import type { ContextMenuPosition } from './types'

defineOptions({ name: 'DeckCoreContextMenu' })

defineProps<{
  visible: boolean
  position: ContextMenuPosition
  isExistingTab: boolean
  source: 'tab' | 'menu'
  canShare?: boolean
  isPinned?: boolean
  canMovePinnedTop?: boolean
}>()

defineEmits<{
  (event: 'command', command: 'refresh' | 'closeOther' | 'closeLeft' | 'closeRight' | 'newWindow' | 'newWindowNoSearch' | 'newWindowWithSearch' | 'openTab' | 'shareSearch' | 'pinMenu' | 'pinMenuTop' | 'unpinMenu'): void
}>()
</script>

<style scoped>
.fd-context-menu {
  position: fixed;
  z-index: 9999;
  min-width: 128px;
  padding: 4px 0;
  background: var(--fd-surface-elevated, var(--fd-bg-elevated, #fff));
  border: 1px solid var(--fd-glass-border, var(--fd-border-default, #e5e7eb));
  border-radius: var(--fd-radius-md, 6px);
  box-shadow: var(--fd-shadow-popover, 0 8px 24px rgba(15, 23, 42, 0.14));
  backdrop-filter: var(--fd-glass-blur-strong, none);
  -webkit-backdrop-filter: var(--fd-glass-blur-strong, none);
}

.fd-context-menu button {
  width: 100%;
  height: 34px;
  padding: 0 14px;
  border: 0;
  color: var(--fd-text-primary, #303133);
  background: transparent;
  cursor: pointer;
  text-align: left;
  transition: background-color 0.14s ease, color 0.14s ease;
}

.fd-context-menu button:hover {
  background: var(--fd-bg-subtle, #f5f7fa);
  color: var(--accent-foreground, var(--fd-primary));
}

.fd-context-menu__split {
  border-top: 1px solid var(--fd-border-subtle, #f0f2f5) !important;
}
</style>
