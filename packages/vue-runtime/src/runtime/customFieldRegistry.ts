import { markRaw, type Component } from 'vue'
import PermissionScopeEditor from '../components/permission/PermissionScopeEditor.vue'

const registry = new Map<string, Component>()

export function registerDeckCoreCustomField(key: string, component: Component): void {
  if (!key) return
  registry.set(key, markRaw(component))
}

export function resolveDeckCoreCustomField(key?: string): Component | null {
  if (!key) return null
  return registry.get(key) || null
}

/** @deprecated 兼容别名，请优先使用 registerDeckCoreCustomField */
export const registerFlowDeskCustomField = registerDeckCoreCustomField
/** @deprecated 兼容别名，请优先使用 resolveDeckCoreCustomField */
export const resolveFlowDeskCustomField = resolveDeckCoreCustomField

// Built-in reusable custom form fields
registerFlowDeskCustomField('game-permission-matrix', PermissionScopeEditor)
