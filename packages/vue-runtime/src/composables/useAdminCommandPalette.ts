/**
 * Admin shell composable for the global Cmd/Ctrl+K command palette,
 * quick actions, and '?' keyboard shortcut cheat-sheet dialog.
 */
import { computed, nextTick, ref, type ComputedRef, type Ref } from 'vue'
import type { FlowDeskMenuItem, FlowDeskTabItem } from '../components/layout/types'
import {
  buildRecentTabCommands,
  flattenMenuCommands,
  isEditableKeyboardTarget,
  type CommandPaletteItem
} from '../services/commandPalette'
import { copyTextToClipboard } from '../runtime/shell/watermark'
import { flowDeskToast } from '../services/flowDeskAlert'
import { createWorkspacePresetStore, type FlowDeskWorkspacePreset } from '../services/workspacePresets'
import {
  formatShortcutBinding,
  GLOBAL_SEARCH_SHORTCUT,
  isMacPlatform,
  matchesShortcutEvent,
  useCommandPaletteShortcut
} from '../services/commandShortcuts'
import type { EntityMenuJumpPayload } from '../services/entityJumpResolver'
import { getFlowDeskThemeState, isDarkThemePreset, selectFlowDeskPreset } from '../theme/themeRuntime'

/**
 * Options injected by the admin shell into `useAdminCommandPalette`.
 */
export interface UseAdminCommandPaletteOptions {
  tabs: Ref<FlowDeskTabItem[]>
  menus: Ref<FlowDeskMenuItem[]>
  activeTabId: Ref<string>
  activeTab: ComputedRef<FlowDeskTabItem | undefined>
  subjectScope?: ComputedRef<string>
  activateTab: (tabId: string) => void
  openTab: (menu: FlowDeskMenuItem, resetFilters?: boolean, initialFilters?: Record<string, unknown>) => void
  openThemeWorkshop: () => void
  openToolbox: () => void
  restoreWorkspace?: (preset: FlowDeskWorkspacePreset) => void
}

/**
 * Manages command palette visibility, searchable command items, selection execution,
 * and global Cmd/Ctrl+K + '?' keyboard shortcut listeners.
 */
export function useAdminCommandPalette(options: UseAdminCommandPaletteOptions) {
  const commandPaletteMounted = ref(false)
  const commandPaletteVisible = ref(false)
  const commandPaletteMode = ref<'commands' | 'shortcuts'>('commands')
  const workspaceStore = computed(() => createWorkspacePresetStore({
    subjectScope: options.subjectScope?.value
  }))
  const workspaceRevision = ref(0)

  const commandShortcut = useCommandPaletteShortcut()
  const isMac = isMacPlatform()
  const commandShortcutLabel = computed(() => formatShortcutBinding(commandShortcut.value, isMac))
  const globalSearchShortcutLabel = formatShortcutBinding(GLOBAL_SEARCH_SHORTCUT, isMac)
  const commandShortcutTooltip = computed(() => {
    const primary = commandShortcutLabel.value
    if (primary === globalSearchShortcutLabel) {
      return `全局命令与编号直达（${primary}）`
    }
    return `全局命令与编号直达（${primary} / ${globalSearchShortcutLabel}）`
  })

  function openCommandPalette(mode: 'commands' | 'shortcuts' = 'commands') {
    commandPaletteMounted.value = true
    commandPaletteMode.value = mode
    commandPaletteVisible.value = true
  }

  const commandPaletteItems = computed<CommandPaletteItem[]>(() => {
    const themeState = getFlowDeskThemeState().value
    const currentlyDark = isDarkThemePreset(themeState.preset)
    const actions: CommandPaletteItem[] = [
      {
        id: 'action:toggle-dark',
        group: 'action',
        title: currentlyDark ? '切换到浅色主题（Light）' : '切换到暗黑主题（Dark）',
        subtitle: '快速切换明暗外观预设',
        keywords: ['theme', 'dark', 'light', 'zhuti', 'anhei']
      },
      {
        id: 'action:theme-workshop',
        group: 'action',
        title: '打开主题工坊（Theme Studio）',
        subtitle: '自定义品牌色、圆角、背景特效与组件展厅',
        keywords: ['theme', 'studio', 'workshop', 'ztgf', 'showcase', 'zujian']
      },
      {
        id: 'action:toolbox',
        group: 'action',
        title: '打开离线工具工作台（DevToolbox）',
        subtitle: 'JSON / 时间戳 / Crontab / 分表定位 / JWT / 正则 / 性能监控',
        keywords: ['toolbox', 'dev', 'json', 'cron', 'gjx']
      },
      {
        id: 'action:refresh-tab',
        group: 'action',
        title: '刷新当前标签页',
        subtitle: '重新挂载并拉取当前页面最新数据',
        keywords: ['refresh', 'reload', 'shuaxin']
      },
      {
        id: 'action:save-workspace',
        group: 'action',
        title: '保存当前打开标签为工作区快照',
        subtitle: `将当前 ${options.tabs.value.length} 个标签页保存为可一键恢复的组合`,
        keywords: ['workspace', 'snapshot', 'preset', 'gongzuoqu', 'kuaizhao']
      },
      {
        id: 'action:shortcuts',
        group: 'action',
        title: '查看全局快捷键速查',
        shortcut: '?',
        keywords: ['shortcut', 'hotkey', 'kuaijiejian']
      }
    ]

    // Touch revision so newly saved workspaces appear immediately in the palette.
    void workspaceRevision.value
    const savedWorkspaces: CommandPaletteItem[] = workspaceStore.value.list().map((preset) => ({
      id: `action:workspace:${preset.id}`,
      group: 'action',
      title: `恢复工作区：${preset.name}`,
      subtitle: `${preset.tabs.length} 个标签页 · 更新于 ${preset.updatedAt.slice(0, 16).replace('T', ' ')}`,
      badge: '工作区',
      keywords: ['workspace', 'preset', 'gongzuoqu', preset.name],
      payload: preset
    }))

    return [
      ...buildRecentTabCommands(options.tabs.value, options.activeTabId.value),
      ...savedWorkspaces,
      ...actions,
      ...flattenMenuCommands(options.menus.value)
    ]
  })

  function handleCommandPaletteSelect(item: CommandPaletteItem) {
    if (item.group === 'recent' && item.payload && typeof item.payload === 'object') {
      const tab = item.payload as FlowDeskTabItem
      options.activateTab(tab.id)
      return
    }
    if (item.group === 'menu' && item.payload && typeof item.payload === 'object') {
      options.openTab(item.payload as FlowDeskMenuItem)
      return
    }
    if (item.group === 'entity' && item.payload && typeof item.payload === 'object') {
      const jump = item.payload as Partial<EntityMenuJumpPayload> & { value?: string }
      if (jump.kind === 'menu-filter-jump' && jump.menu && jump.filterKey && jump.value) {
        options.openTab(jump.menu, true, { [jump.filterKey]: jump.value })
        flowDeskToast.success(`已直达「${jump.menu.name}」并按 ${jump.filterLabel || jump.filterKey} = ${jump.value} 查询`)
        return
      }
      if (jump.value) {
        void copyTextToClipboard(jump.value).then(() => {
          flowDeskToast.success(`已复制业务编号：${jump.value}`)
        })
      }
      return
    }
    switch (item.id) {
      case 'action:toggle-dark': {
        const dark = isDarkThemePreset(getFlowDeskThemeState().value.preset)
        selectFlowDeskPreset(dark ? 'light' : 'dark')
        break
      }
      case 'action:theme-workshop':
        options.openThemeWorkshop()
        break
      case 'action:toolbox':
        options.openToolbox()
        break
      case 'action:refresh-tab':
        if (options.activeTab.value) {
          options.activeTab.value.renderKey = (options.activeTab.value.renderKey || 0) + 1
        }
        break
      case 'action:shortcuts':
        void nextTick(() => openCommandPalette('shortcuts'))
        break
      default:
        if (item.id.startsWith('action:workspace:') && item.payload && options.restoreWorkspace) {
          options.restoreWorkspace(item.payload as FlowDeskWorkspacePreset)
        }
        break
    }
  }

  /** Persists the currently open admin tabs as a named workspace snapshot. */
  function saveWorkspaceByName(rawName: string) {
    if (options.tabs.value.length === 0) {
      flowDeskToast.warning('当前没有打开的标签页可保存')
      return
    }
    const trimmed = rawName.trim()
    if (!trimmed) {
      return
    }
    const saved = workspaceStore.value.save(trimmed, options.tabs.value, options.activeTabId.value)
    workspaceRevision.value += 1
    if (saved.persisted) {
      flowDeskToast.success(`已保存工作区快照「${saved.name}」（${saved.tabs.length} 个标签）`)
    } else {
      flowDeskToast.warning(`工作区「${saved.name}」仅临时保存在当前会话（本地存储不可用）`)
    }
  }

  /** Deletes a saved workspace snapshot by id with one-click Undo restoration. */
  function deleteWorkspaceById(presetId: string) {
    const existing = workspaceStore.value.getById(presetId)
    if (workspaceStore.value.remove(presetId)) {
      workspaceRevision.value += 1
      if (existing) {
        flowDeskToast.undo(
          `已删除工作区「${existing.name}」`,
          () => {
            workspaceStore.value.save(existing.name, existing.tabs, existing.activeTabId)
            workspaceRevision.value += 1
            flowDeskToast.success(`已撤销删除，恢复工作区「${existing.name}」`)
          },
          { label: '撤销', duration: 6000 }
        )
      } else {
        flowDeskToast.success('工作区快照已删除')
      }
    }
  }

  function handleGlobalCommandShortcut(event: KeyboardEvent) {
    // Allow shortcut recorder inside the palette to capture keys without toggling the dialog.
    const targetEl = event.target as HTMLElement | null
    if (targetEl && typeof targetEl.closest === 'function' && targetEl.closest('[data-fd-shortcut-recorder]')) {
      return
    }
    const matchesPrimary = matchesShortcutEvent(event, commandShortcut.value)
    const matchesGlobalSearch = matchesShortcutEvent(event, GLOBAL_SEARCH_SHORTCUT)
    if (matchesPrimary || matchesGlobalSearch) {
      event.preventDefault()
      event.stopPropagation()
      if (commandPaletteVisible.value && commandPaletteMode.value === 'commands') {
        commandPaletteVisible.value = false
      } else {
        openCommandPalette('commands')
      }
      return
    }
    if (
      event.key === '?'
      && !event.metaKey
      && !event.ctrlKey
      && !event.altKey
      && !isEditableKeyboardTarget(event.target)
    ) {
      event.preventDefault()
      openCommandPalette('shortcuts')
    }
  }

  return {
    commandPaletteMounted,
    commandPaletteVisible,
    commandPaletteMode,
    commandPaletteItems,
    commandShortcutLabel,
    commandShortcutTooltip,
    openCommandPalette,
    handleCommandPaletteSelect,
    saveWorkspaceByName,
    deleteWorkspaceById,
    handleGlobalCommandShortcut
  }
}
