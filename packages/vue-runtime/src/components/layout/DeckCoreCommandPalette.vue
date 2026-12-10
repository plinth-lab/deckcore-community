<script setup lang="ts">
/**
 * Global Cmd/Ctrl+K command palette, inline workspace snapshot saver/deleter,
 * and '?' keyboard shortcut cheat-sheet dialog.
 */
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, watch } from 'vue'
import {
  Command,
  CornerDownLeft,
  Hash,
  History,
  Keyboard,
  LayoutGrid,
  Search,
  Sparkles,
  Trash2,
  X
} from '@lucide/vue'
import { FdButton, FdDialog, FdInput, FdSelect, FdTag } from '../../ui'
import {
  FLOWDESK_SHORTCUTS,
  filterCommandPaletteItems,
  type CommandPaletteGroup,
  type CommandPaletteItem
} from '../../services/commandPalette'
import type { FlowDeskMenuItem } from './types'
import {
  ENTITY_FIELD_METAS,
  removeCustomEntityAlias,
  resolvePermittedEntityJumpCommands,
  saveCustomEntityAlias,
  useCustomEntityAliases,
  type EntityFieldKind
} from '../../services/entityJumpResolver'
import {
  captureShortcutFromEvent,
  formatShortcutBinding,
  formatShortcutKeycaps,
  GLOBAL_SEARCH_SHORTCUT,
  isMacPlatform,
  resetCommandPaletteShortcut,
  saveCommandPaletteShortcut,
  useCommandPaletteShortcut
} from '../../services/commandShortcuts'
import { flowDeskToast } from '../../services/flowDeskAlert'

defineOptions({ name: 'DeckCoreCommandPalette' })

const props = withDefaults(defineProps<{
  visible: boolean
  mode?: 'commands' | 'shortcuts'
  items: ReadonlyArray<CommandPaletteItem>
  menus?: ReadonlyArray<FlowDeskMenuItem>
}>(), {
  mode: 'commands'
})

const emit = defineEmits<{
  'update:visible': [value: boolean]
  'update:mode': [value: 'commands' | 'shortcuts']
  select: [item: CommandPaletteItem]
  'save-workspace': [name: string]
  'delete-workspace': [presetId: string]
}>()

const query = shallowRef('')
const activeIndex = shallowRef(0)
const searchInputRef = shallowRef<HTMLInputElement | null>(null)
const listRef = shallowRef<HTMLElement | null>(null)
const savingWorkspace = shallowRef(false)
const commandResultListId = `fd-cmd-list-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`
const workspaceNameDraft = shallowRef('')
const workspaceInputRef = shallowRef<{ focus?: () => void } | null>(null)
const recordingShortcut = shallowRef(false)
const commandShortcut = useCommandPaletteShortcut()
const isMac = isMacPlatform()
const customAliases = useCustomEntityAliases()
const aliasPrefixDraft = shallowRef('')
const aliasFieldDraft = shallowRef<EntityFieldKind>('role_id')
const entityFieldSelectOptions = ENTITY_FIELD_METAS.map((meta) => ({
  label: `${meta.label}（内置 ${meta.defaultPrefixes[0]}:）`,
  value: meta.fieldType
}))

function handleAddCustomAlias() {
  const saved = saveCustomEntityAlias(aliasPrefixDraft.value, aliasFieldDraft.value)
  if (!saved) {
    flowDeskToast.warning('前缀仅支持 1~16 位字母、数字、下划线或短横线')
    return
  }
  aliasPrefixDraft.value = ''
  const fieldLabel = ENTITY_FIELD_METAS.find((m) => m.fieldType === saved.fieldType)?.label || saved.fieldType
  flowDeskToast.success(`已添加自定义标签：${saved.prefix}: → ${fieldLabel}`)
}

function handleRemoveCustomAlias(prefix: string) {
  if (removeCustomEntityAlias(prefix)) {
    flowDeskToast.info(`已移除自定义标签：${prefix}:`)
  }
}

function fieldLabelForType(fieldType: EntityFieldKind): string {
  return ENTITY_FIELD_METAS.find((m) => m.fieldType === fieldType)?.label || fieldType
}

const primaryShortcutKeycaps = computed(() => formatShortcutKeycaps(commandShortcut.value, isMac))
const globalSearchKeycaps = formatShortcutKeycaps(GLOBAL_SEARCH_SHORTCUT, isMac)

const platformShortcuts = computed(() => {
  const modKey = isMac ? '⌘' : 'Ctrl'
  return [
    {
      keys: primaryShortcutKeycaps.value,
      description: '打开全局命令面板（搜菜单、编号直达、切主题、工作区）',
      scope: '全局（可自定义）'
    },
    {
      keys: globalSearchKeycaps,
      description: '全局搜索 / 业务编号直达（同命令面板）',
      scope: '全局'
    },
    ...FLOWDESK_SHORTCUTS.slice(1).map((item) => ({
      ...item,
      keys: item.keys.map((key) => key.replace('⌘/Ctrl', modKey))
    }))
  ]
})

function handleShortcutRecordKeydown(event: KeyboardEvent) {
  if (!recordingShortcut.value) {
    return
  }
  event.preventDefault()
  event.stopPropagation()
  if (event.key === 'Escape') {
    recordingShortcut.value = false
    return
  }
  const captured = captureShortcutFromEvent(event)
  if (!captured) {
    return
  }
  const saved = saveCommandPaletteShortcut(captured)
  recordingShortcut.value = false
  flowDeskToast.success(`已将命令面板快捷键修改为 ${formatShortcutBinding(saved, isMac)}`)
}

watch(recordingShortcut, (active) => {
  if (typeof window === 'undefined') {
    return
  }
  if (active) {
    window.addEventListener('keydown', handleShortcutRecordKeydown, true)
  } else {
    window.removeEventListener('keydown', handleShortcutRecordKeydown, true)
  }
})

watch(() => props.visible, (open) => {
  if (!open) {
    recordingShortcut.value = false
  }
})

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', handleShortcutRecordKeydown, true)
  }
})

function handleResetShortcut() {
  const restored = resetCommandPaletteShortcut()
  recordingShortcut.value = false
  flowDeskToast.success(`已恢复默认快捷键：${formatShortcutBinding(restored, isMac)}`)
}

const filteredItems = computed(() => {
  // Touch customAliases so newly added prefix aliases immediately take effect in search results.
  const activeAliases = customAliases.value
  return filterCommandPaletteItems(
    props.items,
    query.value,
    50,
    props.menus ? (q) => resolvePermittedEntityJumpCommands(q, props.menus || [], 10, activeAliases) : undefined
  )
})

const GROUP_LABELS: Record<CommandPaletteGroup, string> = {
  entity: '业务编号直达',
  recent: '最近标签页',
  menu: '导航菜单',
  action: '快捷动作'
}

const groupedSections = computed(() => {
  const order: CommandPaletteGroup[] = ['entity', 'recent', 'action', 'menu']
  const buckets = new Map<CommandPaletteGroup, CommandPaletteItem[]>()
  for (const item of filteredItems.value) {
    const list = buckets.get(item.group) || []
    list.push(item)
    buckets.set(item.group, list)
  }
  let displayIndex = 0
  return order
    .filter((group) => (buckets.get(group)?.length || 0) > 0)
    .map((group) => ({
      group,
      label: GROUP_LABELS[group],
      entries: (buckets.get(group) || []).map((item) => ({
        item,
        flatIndex: displayIndex++
      }))
    }))
})

const displayedItems = computed(() =>
  groupedSections.value.flatMap((section) => section.entries.map((entry) => entry.item))
)

function commandOptionDomId(flatIndex: number): string {
  return `${commandResultListId}-option-${flatIndex}`
}

const activeCommandOptionId = computed(() => {
  if (props.mode !== 'commands' || savingWorkspace.value || displayedItems.value.length === 0) {
    return undefined
  }
  return commandOptionDomId(activeIndex.value)
})

watch(
  () => props.visible,
  (open) => {
    if (open) {
      query.value = ''
      activeIndex.value = 0
      savingWorkspace.value = false
      workspaceNameDraft.value = ''
      if (props.mode === 'commands') {
        void nextTick(() => {
          searchInputRef.value?.focus()
        })
      }
    }
  }
)

watch(
  () => props.mode,
  (nextMode) => {
    if (props.visible && nextMode === 'commands') {
      void nextTick(() => {
        searchInputRef.value?.focus()
      })
    }
  }
)

watch(displayedItems, (list) => {
  if (activeIndex.value >= list.length) {
    activeIndex.value = 0
  }
})

function close() {
  emit('update:visible', false)
}

function switchMode(nextMode: 'commands' | 'shortcuts') {
  emit('update:mode', nextMode)
}

function selectItem(item: CommandPaletteItem) {
  if (item.id === 'action:save-workspace') {
    savingWorkspace.value = true
    workspaceNameDraft.value = ''
    void nextTick(() => {
      workspaceInputRef.value?.focus?.()
    })
    return
  }
  emit('select', item)
  close()
}

function submitSaveWorkspace() {
  const trimmed = workspaceNameDraft.value.trim()
  if (!trimmed) {
    return
  }
  emit('save-workspace', trimmed)
  savingWorkspace.value = false
  workspaceNameDraft.value = ''
  close()
}

function cancelSaveWorkspace() {
  savingWorkspace.value = false
  workspaceNameDraft.value = ''
  void nextTick(() => {
    searchInputRef.value?.focus()
  })
}

const existingWorkspaceNames = computed(() => new Set(
  props.items
    .filter((item) => item.id.startsWith('action:workspace:'))
    .map((item) => item.title.replace(/^切换工作区：/, '').trim())
    .filter(Boolean)
))

const isUpdatingExistingWorkspace = computed(() => (
  existingWorkspaceNames.value.has(workspaceNameDraft.value.trim())
))

function isWorkspaceItem(item: CommandPaletteItem): boolean {
  return item.id.startsWith('action:workspace:')
}

function deleteWorkspaceItem(item: CommandPaletteItem) {
  const presetId = item.id.slice('action:workspace:'.length)
  if (presetId) {
    emit('delete-workspace', presetId)
  }
}

function scrollActiveIntoView() {
  void nextTick(() => {
    const el = listRef.value?.querySelector<HTMLElement>('[data-fd-cmd-active="true"]')
    el?.scrollIntoView({ block: 'nearest' })
  })
}

function handleKeydown(event: KeyboardEvent) {
  if (props.mode !== 'commands') {
    return
  }
  if (event.isComposing || event.keyCode === 229) {
    return
  }
  const total = displayedItems.value.length
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    if (total > 0) {
      activeIndex.value = (activeIndex.value + 1) % total
      scrollActiveIntoView()
    }
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    if (total > 0) {
      activeIndex.value = (activeIndex.value - 1 + total) % total
      scrollActiveIntoView()
    }
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const current = displayedItems.value[activeIndex.value]
    if (current) {
      selectItem(current)
    }
  }
}

function groupIcon(group: CommandPaletteGroup) {
  if (group === 'entity') return Hash
  if (group === 'recent') return History
  if (group === 'action') return Sparkles
  return LayoutGrid
}
</script>

<template>
  <FdDialog
    :open="visible"
    :title="mode === 'shortcuts' ? '快捷键速查' : '全局命令面板'"
    width="600px"
    :show-close="false"
    body-class="!p-0"
    content-class="fd-cmd-dialog"
    @update:open="emit('update:visible', $event)"
  >
    <template #header>
      <div class="fd-cmd__header">
        <div v-if="mode === 'commands'" class="fd-cmd__search-bar">
          <Search :size="15" class="fd-cmd__search-icon" aria-hidden="true" />
          <input
            ref="searchInputRef"
            v-model="query"
            type="text"
            class="fd-cmd__input"
            placeholder="搜索菜单（拼音首字母）、最近标签或快捷动作..."
            aria-label="全局命令搜索"
            :aria-controls="commandResultListId"
            :aria-activedescendant="activeCommandOptionId"
            data-fd-cmd-input
            @keydown="handleKeydown"
          >
          <button
            v-if="query"
            type="button"
            class="fd-cmd__clear"
            aria-label="清空搜索"
            @click="query = ''"
          >
            <X :size="13" aria-hidden="true" />
          </button>
        </div>
        <div v-else class="fd-cmd__shortcuts-title">
          <Keyboard :size="16" aria-hidden="true" />
          <span>全局快捷键速查</span>
        </div>

        <div class="fd-cmd__mode-tabs">
          <button
            type="button"
            class="fd-cmd__mode-btn"
            :class="{ 'is-active': mode === 'commands' }"
            data-fd-cmd-tab-commands
            @click="switchMode('commands')"
          >
            <Command :size="12" aria-hidden="true" />
            <span>命令</span>
          </button>
          <button
            type="button"
            class="fd-cmd__mode-btn"
            :class="{ 'is-active': mode === 'shortcuts' }"
            data-fd-cmd-tab-shortcuts
            @click="switchMode('shortcuts')"
          >
            <Keyboard :size="12" aria-hidden="true" />
            <span>快捷键</span>
          </button>
        </div>
      </div>
    </template>

    <div
      v-if="mode === 'commands' && savingWorkspace"
      class="fd-cmd__workspace-form"
      data-fd-cmd-workspace-form
    >
      <form class="fd-cmd__workspace-inner" @submit.prevent="submitSaveWorkspace">
        <p class="fd-cmd__workspace-title">保存当前打开标签为工作区快照</p>
        <FdInput
          ref="workspaceInputRef"
          v-model="workspaceNameDraft"
          placeholder="输入工作区名称（如：每日早会巡检）"
          clearable
          :maxlength="60"
        />
        <div class="fd-cmd__workspace-actions">
          <FdButton
            size="sm"
            variant="ghost"
            @click="cancelSaveWorkspace"
          >
            返回
          </FdButton>
          <FdButton
            native-type="submit"
            size="sm"
            variant="primary"
            :disabled="!workspaceNameDraft.trim()"
          >
            {{ isUpdatingExistingWorkspace ? '更新已有快照' : '保存快照' }}
          </FdButton>
        </div>
      </form>
    </div>

    <div
      v-else-if="mode === 'commands'"
      :id="commandResultListId"
      ref="listRef"
      class="fd-cmd__list"
      role="listbox"
      aria-label="命令搜索结果"
      data-fd-cmd-list
    >
      <template v-if="groupedSections.length > 0">
        <div v-for="section in groupedSections" :key="section.group" class="fd-cmd__section">
          <div class="fd-cmd__section-title">{{ section.label }}</div>
          <button
            v-for="entry in section.entries"
            :id="commandOptionDomId(entry.flatIndex)"
            :key="entry.item.id"
            type="button"
            role="option"
            tabindex="-1"
            class="fd-cmd__item"
            :class="{ 'is-active': entry.flatIndex === activeIndex }"
            :aria-selected="entry.flatIndex === activeIndex"
            :data-fd-cmd-active="entry.flatIndex === activeIndex ? 'true' : undefined"
            :data-fd-cmd-item="entry.item.id"
            @mouseenter="activeIndex = entry.flatIndex"
            @click="selectItem(entry.item)"
          >
            <component
              :is="groupIcon(entry.item.group)"
              :size="14"
              class="fd-cmd__item-icon"
              aria-hidden="true"
            />
            <span class="fd-cmd__item-main">
              <span class="fd-cmd__item-title">{{ entry.item.title }}</span>
              <span v-if="entry.item.subtitle" class="fd-cmd__item-sub">{{ entry.item.subtitle }}</span>
            </span>
            <FdTag v-if="entry.item.badge" size="sm" variant="outline">{{ entry.item.badge }}</FdTag>
            <span
              v-if="isWorkspaceItem(entry.item)"
              role="button"
              tabindex="0"
              class="fd-cmd__item-delete"
              aria-label="删除工作区快照"
              title="删除此工作区快照"
              data-fd-cmd-delete-workspace
              @click.stop="deleteWorkspaceItem(entry.item)"
              @keydown.enter.prevent.stop="deleteWorkspaceItem(entry.item)"
            >
              <Trash2 :size="13" aria-hidden="true" />
            </span>
            <kbd v-if="entry.item.shortcut" class="fd-cmd__kbd">{{ entry.item.shortcut }}</kbd>
            <CornerDownLeft
              v-else-if="entry.flatIndex === activeIndex && !isWorkspaceItem(entry.item)"
              :size="13"
              class="fd-cmd__enter-hint"
              aria-hidden="true"
            />
          </button>
        </div>
      </template>
      <div v-else class="fd-cmd__empty" data-fd-cmd-empty>
        未找到匹配「{{ query }}」的菜单或命令
      </div>
    </div>

    <div v-else class="fd-cmd__shortcuts-list" data-fd-cmd-shortcuts>
      <div
        class="fd-cmd__shortcut-customizer"
        data-fd-shortcut-recorder
        tabindex="-1"
        @keydown="handleShortcutRecordKeydown"
      >
        <div class="fd-cmd__shortcut-desc">
          <span class="fd-cmd__shortcut-text">自定义「打开命令面板」快捷键</span>
          <span class="fd-cmd__shortcut-scope">
            {{ recordingShortcut ? '请直接按下组合键（需含 Ctrl/⌘/Alt），按 Esc 取消…' : '支持按个人习惯修改，自动适配 Mac / Windows 显示' }}
          </span>
        </div>
        <div class="fd-cmd__shortcut-custom-actions">
          <FdButton
            size="xs"
            :variant="recordingShortcut ? 'primary' : 'secondary'"
            data-fd-shortcut-record-btn
            @click="recordingShortcut = !recordingShortcut"
          >
            {{ recordingShortcut ? '正在录制…' : '修改快捷键' }}
          </FdButton>
          <FdButton
            size="xs"
            variant="ghost"
            data-fd-shortcut-reset-btn
            @click="handleResetShortcut"
          >
            恢复默认
          </FdButton>
        </div>
      </div>
      <div class="fd-cmd__alias-panel" data-fd-alias-manager>
        <div class="fd-cmd__shortcut-desc">
          <span class="fd-cmd__shortcut-text">自定义编号搜索前缀标签</span>
          <span class="fd-cmd__shortcut-scope">
            内置支持 uid / oid / psn / rid / rnm / aid / mid / did / em，可自定义简写（如 r: → 角色 ID）
          </span>
        </div>
        <form class="fd-cmd__alias-form" @submit.prevent="handleAddCustomAlias">
          <FdInput
            v-model="aliasPrefixDraft"
            size="sm"
            placeholder="前缀（如 rid / rnm）"
            :maxlength="16"
            class="fd-cmd__alias-input"
          />
          <FdSelect
            v-model="aliasFieldDraft"
            size="sm"
            :options="entityFieldSelectOptions"
            class="fd-cmd__alias-select"
          />
          <FdButton
            native-type="submit"
            size="sm"
            variant="primary"
            :disabled="!aliasPrefixDraft.trim()"
          >
            添加标签
          </FdButton>
        </form>
        <div v-if="customAliases.length > 0" class="fd-cmd__alias-chips">
          <span
            v-for="alias in customAliases"
            :key="alias.prefix"
            class="fd-cmd__alias-chip"
          >
            <code>{{ alias.prefix }}:</code>
            <span>→ {{ fieldLabelForType(alias.fieldType) }}</span>
            <button
              type="button"
              class="fd-cmd__alias-remove"
              :aria-label="`删除标签 ${alias.prefix}`"
              @click="handleRemoveCustomAlias(alias.prefix)"
            >
              ×
            </button>
          </span>
        </div>
      </div>
      <div
        v-for="item in platformShortcuts"
        :key="item.description"
        class="fd-cmd__shortcut-row"
      >
        <div class="fd-cmd__shortcut-desc">
          <span class="fd-cmd__shortcut-text">{{ item.description }}</span>
          <span class="fd-cmd__shortcut-scope">{{ item.scope }}</span>
        </div>
        <div class="fd-cmd__shortcut-keys">
          <kbd v-for="k in item.keys" :key="k" class="fd-cmd__kbd">{{ k }}</kbd>
        </div>
      </div>
    </div>

    <template #footer>
      <div class="fd-cmd__footer">
        <span class="fd-cmd__hint">
          <kbd class="fd-cmd__kbd">↑</kbd>
          <kbd class="fd-cmd__kbd">↓</kbd>
          选择
        </span>
        <span class="fd-cmd__hint">
          <kbd class="fd-cmd__kbd">Enter</kbd>
          执行
        </span>
        <span class="fd-cmd__hint">
          <kbd class="fd-cmd__kbd">Esc</kbd>
          关闭
        </span>
        <button
          type="button"
          class="fd-cmd__hint fd-cmd__hint--right fd-cmd__hint-btn"
          @click="switchMode(mode === 'shortcuts' ? 'commands' : 'shortcuts')"
        >
          {{ mode === 'shortcuts' ? '返回命令搜索' : '查看 / 自定义快捷键' }}
        </button>
      </div>
    </template>
  </FdDialog>
</template>

<style scoped>
.fd-cmd__header {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 2px 0;
}

.fd-cmd__search-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;
  min-width: 0;
}

.fd-cmd__search-icon {
  color: var(--fd-text-muted, #64748b);
  flex-shrink: 0;
}

.fd-cmd__input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--fd-text-primary, #0f172a);
  font-size: 14px;
  line-height: 1.5;
}

.fd-cmd__input::placeholder {
  color: var(--fd-text-muted, #94a3b8);
}

.fd-cmd__clear {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border: 0;
  border-radius: 999px;
  background: var(--fd-bg-subtle, #f1f5f9);
  color: var(--fd-text-secondary, #475569);
  cursor: pointer;
}

.fd-cmd__shortcuts-title {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;
  font-size: 14px;
  font-weight: 600;
  color: var(--fd-text-primary, #0f172a);
}

.fd-cmd__mode-tabs {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  padding: 2px;
  border-radius: 6px;
  background: var(--fd-bg-subtle, #f1f5f9);
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  flex-shrink: 0;
}

.fd-cmd__mode-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 24px;
  padding: 0 8px;
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: var(--fd-text-secondary, #475569);
  font-size: 12px;
  cursor: pointer;
}

.fd-cmd__mode-btn.is-active {
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-primary, #0f766e);
  font-weight: 600;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}

.fd-cmd__list {
  max-height: 380px;
  overflow-y: auto;
  padding: 8px;
}

.fd-cmd__section + .fd-cmd__section {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--fd-border-subtle, #e2e8f0);
}

.fd-cmd__section-title {
  padding: 4px 10px 6px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.04em;
  color: var(--fd-text-muted, #64748b);
}

.fd-cmd__item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 8px 10px;
  border: 1px solid transparent;
  border-radius: 6px;
  background: transparent;
  color: var(--fd-text-primary, #0f172a);
  text-align: left;
  cursor: pointer;
  transition: background-color 0.1s ease, border-color 0.1s ease;
}

.fd-cmd__item.is-active {
  background: var(--fd-primary-soft, rgba(15, 118, 110, 0.1));
  border-color: var(--fd-primary-border, rgba(15, 118, 110, 0.25));
}

.fd-cmd__item-icon {
  color: var(--fd-text-muted, #64748b);
  flex-shrink: 0;
}

.fd-cmd__item.is-active .fd-cmd__item-icon {
  color: var(--fd-primary, #0f766e);
}

.fd-cmd__item-main {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1;
}

.fd-cmd__item-title {
  font-size: 13px;
  font-weight: 500;
  color: var(--fd-text-primary, #0f172a);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-cmd__item-sub {
  font-size: 11px;
  color: var(--fd-text-muted, #64748b);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-cmd__enter-hint {
  color: var(--fd-primary, #0f766e);
  flex-shrink: 0;
}

.fd-cmd__empty {
  padding: 36px 16px;
  text-align: center;
  font-size: 13px;
  color: var(--fd-text-muted, #64748b);
}

.fd-cmd__shortcuts-list {
  padding: 10px 14px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 380px;
  overflow-y: auto;
}

.fd-cmd__shortcut-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 8px 10px;
  border-radius: 6px;
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  background: var(--fd-bg-subtle, #f8fafc);
}

.fd-cmd__shortcut-desc {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.fd-cmd__shortcut-text {
  font-size: 13px;
  color: var(--fd-text-primary, #0f172a);
}

.fd-cmd__shortcut-scope {
  font-size: 11px;
  color: var(--fd-text-muted, #64748b);
}

.fd-cmd__shortcut-keys {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
}

.fd-cmd__footer {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  font-size: 11px;
  color: var(--fd-text-muted, #64748b);
}

.fd-cmd__hint {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.fd-cmd__hint--right {
  margin-left: auto;
}

.fd-cmd__kbd {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 20px;
  padding: 0 5px;
  border-radius: 4px;
  border: 1px solid var(--fd-border-default, #cbd5e1);
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-secondary, #475569);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 11px;
  line-height: 1;
}

.fd-cmd__item-delete {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border-radius: 4px;
  color: var(--fd-text-muted, #64748b);
  cursor: pointer;
  flex-shrink: 0;
  transition: color 0.12s ease, background-color 0.12s ease;
}

.fd-cmd__item-delete:hover {
  color: var(--fd-danger, #dc2626);
  background: color-mix(in srgb, var(--fd-danger, #dc2626) 12%, transparent);
}

.fd-cmd__workspace-form {
  padding: 18px 20px;
}

.fd-cmd__workspace-inner {
  display: grid;
  gap: 12px;
}

.fd-cmd__workspace-title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-cmd__workspace-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.fd-cmd__shortcut-customizer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 12px;
  margin-bottom: 8px;
  border-radius: 8px;
  border: 1px solid color-mix(in srgb, var(--fd-primary) 28%, var(--fd-border));
  background: color-mix(in srgb, var(--fd-primary) 6%, var(--fd-surface-muted));
}

.fd-cmd__shortcut-custom-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.fd-cmd__hint-btn {
  border: 0;
  background: transparent;
  padding: 2px 6px;
  border-radius: 4px;
  cursor: pointer;
  color: var(--fd-primary);
  font-size: 12px;
}

.fd-cmd__hint-btn:hover {
  background: color-mix(in srgb, var(--fd-primary) 10%, transparent);
}

.fd-cmd__alias-panel {
  display: grid;
  gap: 8px;
  padding: 10px 12px;
  margin-bottom: 10px;
  border-radius: 8px;
  border: 1px solid var(--fd-border);
  background: var(--fd-surface-muted);
}

.fd-cmd__alias-form {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.fd-cmd__alias-input {
  width: 136px;
}

.fd-cmd__alias-select {
  flex: 1 1 180px;
  min-width: 160px;
}

.fd-cmd__alias-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.fd-cmd__alias-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 999px;
  border: 1px solid var(--fd-border);
  background: var(--fd-surface);
  font-size: 12px;
  color: var(--fd-text-primary);
}

.fd-cmd__alias-remove {
  border: 0;
  background: transparent;
  color: var(--fd-text-muted);
  cursor: pointer;
  padding: 0 2px;
  font-size: 13px;
  line-height: 1;
}

.fd-cmd__alias-remove:hover {
  color: var(--fd-danger);
}
</style>
