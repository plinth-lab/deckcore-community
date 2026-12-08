<script setup lang="ts">
/**
 * Compact topbar "Return to Portal" shortcut.
 * Replaces the previous duplicate switcher + portal pair so the topbar stays uncluttered
 * while letting users jump back to the standalone unified Portal in one click.
 */
import { Compass } from 'lucide-vue-next'
import type { FlowDeskPortalMeta } from '../../bootstrap'

defineOptions({ name: 'DeckCoreAppSwitcher' })

const props = defineProps<{
  portalMeta: FlowDeskPortalMeta
}>()

function goPortal() {
  const target = props.portalMeta.portalUrl || props.portalMeta.hubUrl || '/portal'
  window.location.assign(target)
}
</script>

<template>
  <button
    type="button"
    class="dc-app-switcher__portal-btn"
    title="返回统一中控台（切换后台 / 个人中心 / 常用置顶）"
    @click="goPortal"
  >
    <Compass :size="13" aria-hidden="true" />
    <span>返回中控台</span>
  </button>
</template>

<style scoped>
.dc-app-switcher__portal-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
  height: 26px;
  padding: 0 9px;
  border-radius: 7px;
  border: 1px solid var(--fd-border-default);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
}

.dc-app-switcher__portal-btn:hover {
  border-color: var(--fd-primary);
  background: var(--fd-primary-soft);
  color: var(--fd-primary);
}
</style>
