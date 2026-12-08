<template>
  <div class="fd-pmatrix" @mouseup="endBrush" @mouseleave="endBrush">
    <div class="fd-pmatrix__bar">
      <div class="fd-pmatrix__bar-left">
        <FdInput
          v-model="keyword"
          size="sm"
          clearable
          placeholder="搜索母游戏 / 子游戏（支持名称或 ID）…"
          class="w-[250px]"
        />
        <FdCheckbox
          :model-value="showId"
          size="sm"
          label="显示 ID"
          @update:model-value="showId = $event === true"
        />
      </div>
      <div class="fd-pmatrix__stats">
        <template v-if="appScopeMode === 'all'">
          <span>母游戏全权（含新子包）：<strong>{{ fullMotherCount }}</strong></span>
          <span v-if="partialMotherCount > 0">排除部分子包：<strong>{{ partialMotherCount }}</strong></span>
        </template>
        <template v-else-if="appScopeMode === 'explicit'">
          <span v-if="lockedFullMotherCount > 0">当前子包全选（不含新子包）：<strong>{{ lockedFullMotherCount }}</strong></span>
          <span v-if="partialMotherCount > 0">部分当前子包（不含新子包）：<strong>{{ partialMotherCount }}</strong></span>
          <span v-if="lockedFullMotherCount === 0 && partialMotherCount === 0">当前子游戏：<strong>0</strong></span>
        </template>
        <template v-else>
          <span>全权母游戏：<strong>{{ fullMotherCount }}</strong></span>
          <span v-if="partialMotherCount > 0">部分权限：<strong>{{ partialMotherCount }}</strong></span>
        </template>
        <span>无权限：<strong>{{ deniedMotherCount }}</strong></span>
        <span v-if="!readonly" class="fd-pmatrix__tip">单击切换 · Shift连选 · 按住拖选</span>
      </div>
      <div v-if="!readonly" class="fd-pmatrix__ops">
        <FdButton size="sm" @click="selectAllVisible">全选当前</FdButton>
        <FdButton size="sm" @click="clearAll">清空</FdButton>
      </div>
    </div>

    <div class="fd-pmatrix__scroll">
      <!-- 有权限分组：全权母游戏（不展开子游戏）+ 部分权限母游戏（同行右侧展示子游戏，有权限在前） -->
      <div v-if="activeRows.length > 0" class="fd-pmatrix__section">
        <div class="fd-pmatrix__section-title">
          已授权游戏（{{ activeRows.length }}）
        </div>
        <div class="fd-pmatrix__rows">
          <div
            v-for="row in activeRows"
            :key="row.group.mother_id"
            class="fd-pmatrix__row"
            :class="{
              'is-full': row.state === 'full',
              'is-locked-full': row.state === 'locked_full',
              'is-partial': row.state === 'partial'
            }"
          >
            <button
              type="button"
              class="fd-pmatrix__chip is-mother"
              :class="{
                'is-lit': row.state === 'full',
                'is-locked-full': row.state === 'locked_full',
                'is-partial': row.state === 'partial' && appScopeMode !== 'explicit',
                'is-partial-locked': row.state === 'partial' && appScopeMode === 'explicit',
                'is-readonly': readonly
              }"
              :title="`${row.group.mother_id} · ${row.group.mother_name}（右键可复制）`"
              @mousedown.prevent="onChipMouseDown('mother', row.group.mother_id, $event)"
              @mouseenter="onChipMouseEnter('mother', row.group.mother_id)"
              @contextmenu.prevent.stop="openMotherContextMenu(row.group, $event)"
            >
              <span class="fd-pmatrix__m-tag">母</span>
              <span v-if="showId" class="fd-pmatrix__chip-id">{{ row.group.mother_id }}</span>
              <span class="fd-pmatrix__chip-name">{{ row.group.mother_name }}</span>
            </button>

            <!-- 母游戏全部权限（自动含未来新子包）：不再冗余展开子游戏，明确标明全权 -->
            <div v-if="row.state === 'full' && readonly" class="fd-pmatrix__full-hint">
              <span class="fd-pmatrix__mode-pill is-inherit">母游戏全部权限</span>
              <span>{{ row.group.apps.length > 0 ? `含当前全部 ${row.group.apps.length} 个及未来新子游戏` : '整组有效（含未来新子游戏）' }}</span>
            </div>

            <!-- 仅当前子游戏权限或存在排除子包（或编辑模式）：同行右侧明确标明模式并展示子游戏 -->
            <div v-else-if="row.sortedApps.length > 0" class="fd-pmatrix__sub-wrap">
              <span class="fd-pmatrix__sep" aria-hidden="true">›</span>
              <div class="fd-pmatrix__apps">
                <span
                  v-if="readonly && row.modeTag"
                  class="fd-pmatrix__mode-pill"
                  :class="row.modeTagTone"
                >
                  {{ row.modeTag }}
                </span>
                <button
                  v-for="app in row.sortedApps"
                  :key="app.app_id"
                  type="button"
                  class="fd-pmatrix__app-pill"
                  :class="{ 'is-lit': app.lit, 'is-readonly': readonly }"
                  :title="`子游戏 · ${app.app_id} · ${app.app_name}（右键可复制）`"
                  @mousedown.prevent="onChipMouseDown('app', app.app_id, $event)"
                  @mouseenter="onChipMouseEnter('app', app.app_id)"
                  @contextmenu.prevent.stop="openAppContextMenu(app, $event)"
                >
                  <span class="fd-pmatrix__app-check">{{ app.lit ? '✓' : '' }}</span>
                  <span v-if="showId" class="fd-pmatrix__chip-id">{{ app.app_id }}</span>
                  <span class="fd-pmatrix__chip-name">{{ app.app_name }}</span>
                </button>
                <div v-if="!readonly" class="fd-pmatrix__row-ops">
                  <FdButton variant="link" size="xs" @click="toggleGroupApps(row.group, true)">全选</FdButton>
                  <FdButton variant="ghost" size="xs" @click="toggleGroupApps(row.group, false)">清空</FdButton>
                </div>
              </div>
            </div>
            <div v-else-if="row.state === 'locked_full' && readonly" class="fd-pmatrix__full-hint">
              <span class="fd-pmatrix__mode-pill is-locked">仅当前子游戏</span>
              <span>当前无子游戏（不含未来新子游戏）</span>
            </div>
          </div>
        </div>
      </div>

      <!-- 无权限母游戏：紧凑暗灰流式标签，不展开无权限子游戏 -->
      <div v-if="deniedRows.length > 0" class="fd-pmatrix__section">
        <div class="fd-pmatrix__section-title is-dim">
          无权限母游戏（{{ deniedRows.length }}）
        </div>
        <div class="fd-pmatrix__dim-grid">
          <button
            v-for="row in deniedRows"
            :key="row.group.mother_id"
            type="button"
            class="fd-pmatrix__chip is-dim"
            :class="{ 'is-readonly': readonly }"
            :title="`${row.group.mother_id} · ${row.group.mother_name}${row.group.apps.length ? `（${row.group.apps.length} 个子游戏）` : ''}（右键可复制）`"
            @mousedown.prevent="onChipMouseDown('mother', row.group.mother_id, $event)"
            @mouseenter="onChipMouseEnter('mother', row.group.mother_id)"
            @contextmenu.prevent.stop="openMotherContextMenu(row.group, $event)"
          >
            <span v-if="showId" class="fd-pmatrix__chip-id">{{ row.group.mother_id }}</span>
            <span class="fd-pmatrix__chip-name">{{ row.group.mother_name }}</span>
          </button>
        </div>
      </div>

      <div v-if="activeRows.length === 0 && deniedRows.length === 0" class="fd-pmatrix__empty">
        暂无匹配的正式母游戏/子游戏
      </div>
    </div>

    <!-- 右键复制菜单 -->
    <Teleport to="body">
      <div
        v-if="copyMenu.visible"
        ref="copyMenuRef"
        class="fd-pmatrix-ctx"
        :style="{ left: `${copyMenu.left}px`, top: `${copyMenu.top}px` }"
        @mousedown.stop
        @contextmenu.prevent
      >
        <div class="fd-pmatrix-ctx__header">{{ copyMenu.title }}</div>
        <button
          v-for="item in copyMenu.items"
          :key="item.label"
          type="button"
          class="fd-pmatrix-ctx__item"
          @click="handleCopyMenuItem(item)"
        >
          <span class="fd-pmatrix-ctx__label">{{ item.label }}</span>
          <span class="fd-pmatrix-ctx__preview">{{ item.preview }}</span>
        </button>
      </div>
    </Teleport>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { FdButton, FdCheckbox, FdInput } from '../../ui'
import { copyTextOffline } from '../../services/devToolbox'
import { flowDeskToast } from '../../services/flowDeskAlert'

defineOptions({ name: 'PermissionMatrixPanel' })

export interface GameTreeNode {
  mother_id: string
  mother_name: string
  apps: Array<{ app_id: string; app_name: string }>
}

interface DecoratedRow {
  group: GameTreeNode
  state: 'full' | 'locked_full' | 'partial' | 'none'
  modeTag: string
  modeTagTone: 'is-inherit' | 'is-locked' | ''
  sortedApps: Array<{ app_id: string; app_name: string; lit: boolean }>
}

const props = withDefaults(defineProps<{
  tree: GameTreeNode[]
  selectedMotherIds: string[]
  selectedAppIds: string[]
  readonly?: boolean
  /** When true (default in permission detail), app permissions intersect with mother permissions. */
  intersectMotherAndApp?: boolean
  /** Distinguishes mother-full inheritance ('all') vs explicit current-app whitelist ('explicit'); 'auto' keeps legacy behavior. */
  appScopeMode?: 'all' | 'explicit' | 'auto'
}>(), {
  readonly: false,
  intersectMotherAndApp: true,
  appScopeMode: 'auto'
})

const emit = defineEmits<{
  (e: 'update:selectedMotherIds', val: string[]): void
  (e: 'update:selectedAppIds', val: string[]): void
}>()

const keyword = ref('')
const showId = ref(false)
const motherSet = computed(() => new Set(props.selectedMotherIds))
const appSet = computed(() => new Set(props.selectedAppIds))

const filteredTree = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  if (!kw) return props.tree
  return props.tree
    .map((g) => {
      const motherHit = g.mother_id.toLowerCase().includes(kw) || g.mother_name.toLowerCase().includes(kw)
      const matchedApps = g.apps.filter(
        (a) => a.app_id.toLowerCase().includes(kw) || a.app_name.toLowerCase().includes(kw)
      )
      if (motherHit) return g
      if (matchedApps.length > 0) return { ...g, apps: matchedApps }
      return null
    })
    .filter((x): x is GameTreeNode => x !== null)
})

const fullGroupMap = computed(() => new Map(props.tree.map((g) => [g.mother_id, g])))

const decoratedRows = computed<DecoratedRow[]>(() => {
  return filteredTree.value.map((group) => {
    const fullGroup = fullGroupMap.value.get(group.mother_id) || group
    const motherOn = motherSet.value.has(group.mother_id)
    const isAppLit = (appId: string) => (props.intersectMotherAndApp ? (motherOn && appSet.value.has(appId)) : appSet.value.has(appId))
    const appsWithLit = group.apps.map((a) => ({
      ...a,
      lit: isAppLit(a.app_id)
    }))
    // Sort apps: authorized first, unauthorized second
    const sortedApps = [...appsWithLit].sort((a, b) => Number(b.lit) - Number(a.lit))
    // Always compute full/partial status against the full unfiltered mother group
    const totalApps = fullGroup.apps.length
    const litAppCount = fullGroup.apps.filter((a) => isAppLit(a.app_id)).length
    const excludedCount = Math.max(0, totalApps - litAppCount)

    let state: 'full' | 'locked_full' | 'partial' | 'none' = 'none'
    let modeTag = ''
    let modeTagTone: 'is-inherit' | 'is-locked' | '' = ''

    if (motherOn) {
      if (props.appScopeMode === 'explicit') {
        if (totalApps === 0 || litAppCount === totalApps) {
          state = 'locked_full'
          modeTag = `仅当前全部 ${totalApps} 个子游戏（不含新子包）`
          modeTagTone = 'is-locked'
        } else {
          state = 'partial'
          modeTag = `仅当前 ${litAppCount}/${totalApps} 个子游戏（不含新子包）`
          modeTagTone = 'is-locked'
        }
      } else if (totalApps === 0 || litAppCount === totalApps) {
        state = 'full'
      } else {
        state = 'partial'
        if (props.appScopeMode === 'all') {
          modeTag = `排除 ${excludedCount} 个子包（新子包自动生效）`
          modeTagTone = 'is-inherit'
        }
      }
    } else if (!props.intersectMotherAndApp && litAppCount > 0) {
      state = 'partial'
      if (props.appScopeMode === 'explicit') {
        modeTag = `仅当前 ${litAppCount}/${totalApps} 个子游戏（不含新子包）`
        modeTagTone = 'is-locked'
      }
    }

    return { group, state, modeTag, modeTagTone, sortedApps }
  })
})

const activeRows = computed(() => {
  const rank = { full: 0, locked_full: 1, partial: 2, none: 3 }
  return decoratedRows.value
    .filter((r) => r.state !== 'none')
    .sort((a, b) => rank[a.state] - rank[b.state])
})

const deniedRows = computed(() => decoratedRows.value.filter((r) => r.state === 'none'))
const fullMotherCount = computed(() => decoratedRows.value.filter((r) => r.state === 'full').length)
const lockedFullMotherCount = computed(() => decoratedRows.value.filter((r) => r.state === 'locked_full').length)
const partialMotherCount = computed(() => decoratedRows.value.filter((r) => r.state === 'partial').length)
const deniedMotherCount = computed(() => deniedRows.value.length)

const flatMotherIds = computed(() => [
  ...activeRows.value.map((r) => r.group.mother_id),
  ...deniedRows.value.map((r) => r.group.mother_id)
])
const flatAppIds = computed(() => activeRows.value.flatMap((r) => r.sortedApps.map((a) => a.app_id)))

let brushing = false
let brushKind: 'mother' | 'app' | '' = ''
let brushTargetState = true
let lastClickedMother = ''
let lastClickedApp = ''

function setIds(kind: 'mother' | 'app', ids: string[], on: boolean) {
  const next = new Set(kind === 'mother' ? props.selectedMotherIds : props.selectedAppIds)
  for (const id of ids) {
    if (on) next.add(id)
    else next.delete(id)
  }
  if (kind === 'mother') {
    emit('update:selectedMotherIds', Array.from(next))
    // Keep child apps synchronized when toggling mother chips in editable mode
    const nextApps = new Set(props.selectedAppIds)
    for (const mid of ids) {
      const group = fullGroupMap.value.get(mid)
      if (!group) continue
      for (const app of group.apps) {
        if (on) nextApps.add(app.app_id)
        else nextApps.delete(app.app_id)
      }
    }
    emit('update:selectedAppIds', Array.from(nextApps))
  } else {
    emit('update:selectedAppIds', Array.from(next))
  }
}

function onChipMouseDown(kind: 'mother' | 'app', id: string, ev: MouseEvent) {
  if (props.readonly || ev.button !== 0) return
  const currentSet = kind === 'mother' ? motherSet.value : appSet.value
  const targetOn = !currentSet.has(id)

  if (ev.shiftKey) {
    const list = kind === 'mother' ? flatMotherIds.value : flatAppIds.value
    const anchor = kind === 'mother' ? lastClickedMother : lastClickedApp
    const i1 = list.indexOf(anchor)
    const i2 = list.indexOf(id)
    if (i1 >= 0 && i2 >= 0) {
      const [from, to] = i1 <= i2 ? [i1, i2] : [i2, i1]
      setIds(kind, list.slice(from, to + 1), targetOn)
      if (kind === 'mother') lastClickedMother = id
      else lastClickedApp = id
      return
    }
  }

  brushing = true
  brushKind = kind
  brushTargetState = targetOn
  if (kind === 'mother') lastClickedMother = id
  else lastClickedApp = id
  setIds(kind, [id], targetOn)
}

function onChipMouseEnter(kind: 'mother' | 'app', id: string) {
  if (!brushing || props.readonly || brushKind !== kind) return
  setIds(kind, [id], brushTargetState)
}

function endBrush() {
  brushing = false
  brushKind = ''
}

function toggleGroupApps(group: GameTreeNode, on: boolean) {
  setIds('app', group.apps.map((a) => a.app_id), on)
}

function selectAllVisible() {
  setIds('mother', flatMotherIds.value, true)
  setIds('app', filteredTree.value.flatMap((g) => g.apps.map((a) => a.app_id)), true)
}

function clearAll() {
  emit('update:selectedMotherIds', [])
  emit('update:selectedAppIds', [])
}

interface CopyMenuItem {
  label: string
  text: string
  preview: string
}
const copyMenuRef = ref<HTMLElement | null>(null)
const copyMenu = ref<{
  visible: boolean
  left: number
  top: number
  title: string
  items: CopyMenuItem[]
}>({
  visible: false,
  left: 0,
  top: 0,
  title: '',
  items: []
})

function closeCopyMenu() {
  if (copyMenu.value.visible) {
    copyMenu.value.visible = false
  }
}

function positionCopyMenu(ev: MouseEvent, itemCount: number) {
  const menuW = 240
  const menuH = 34 + itemCount * 32
  const left = Math.max(8, Math.min(ev.clientX, (window.innerWidth || 1280) - menuW - 8))
  const top = Math.max(8, Math.min(ev.clientY, (window.innerHeight || 800) - menuH - 8))
  return { left, top }
}

function openMotherContextMenu(group: GameTreeNode, ev: MouseEvent) {
  const items: CopyMenuItem[] = [
    { label: '复制名称', text: group.mother_name, preview: group.mother_name },
    { label: '复制 ID', text: group.mother_id, preview: group.mother_id },
    { label: '复制 ID + 名称', text: `${group.mother_id} ${group.mother_name}`, preview: `${group.mother_id} ${group.mother_name}` }
  ]
  if (group.apps.length > 0) {
    const appIds = group.apps.map((a) => a.app_id).join(',')
    items.push({ label: `复制全部子游戏 ID (${group.apps.length})`, text: appIds, preview: appIds })
  }
  const { left, top } = positionCopyMenu(ev, items.length)
  copyMenu.value = { visible: true, left, top, title: `母游戏 · ${group.mother_name}`, items }
}

function openAppContextMenu(app: { app_id: string; app_name: string }, ev: MouseEvent) {
  const items: CopyMenuItem[] = [
    { label: '复制名称', text: app.app_name, preview: app.app_name },
    { label: '复制 ID', text: app.app_id, preview: app.app_id },
    { label: '复制 ID + 名称', text: `${app.app_id} ${app.app_name}`, preview: `${app.app_id} ${app.app_name}` }
  ]
  const { left, top } = positionCopyMenu(ev, items.length)
  copyMenu.value = { visible: true, left, top, title: `子游戏 · ${app.app_id}`, items }
}

async function handleCopyMenuItem(item: CopyMenuItem) {
  closeCopyMenu()
  const ok = await copyTextOffline(item.text)
  if (ok) {
    flowDeskToast.success(`已复制：${item.text.length > 48 ? `${item.text.slice(0, 48)}…` : item.text}`)
  } else {
    flowDeskToast.error('复制失败，请手动复制')
  }
}

function onDocMouseDown(ev: MouseEvent) {
  if (!copyMenu.value.visible) return
  const target = ev.target as Node | null
  if (copyMenuRef.value && target && copyMenuRef.value.contains(target)) return
  closeCopyMenu()
}

function onDocKeyDown(ev: KeyboardEvent) {
  if (ev.key === 'Escape' && copyMenu.value.visible) {
    ev.preventDefault()
    ev.stopImmediatePropagation()
    closeCopyMenu()
  }
}

onMounted(() => {
  document.addEventListener('mousedown', onDocMouseDown)
  window.addEventListener('keydown', onDocKeyDown, true)
})

onUnmounted(() => {
  document.removeEventListener('mousedown', onDocMouseDown)
  window.removeEventListener('keydown', onDocKeyDown, true)
})
</script>

<style scoped>
.fd-pmatrix {
  display: flex;
  flex-direction: column;
  gap: 8px;
  flex: 1;
  min-height: 0;
  user-select: none;
}

.fd-pmatrix__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  flex-shrink: 0;
}

.fd-pmatrix__bar-left {
  display: flex;
  align-items: center;
  gap: 10px;
}

.fd-pmatrix__stats {
  display: flex;
  align-items: center;
  gap: 12px;
  font-size: 12px;
  color: var(--fd-text-secondary, #4b5563);
}

.fd-pmatrix__tip {
  color: var(--fd-text-muted, #9ca3af);
  font-size: 11px;
}

.fd-pmatrix__ops {
  display: flex;
  align-items: center;
  gap: 6px;
}

.fd-pmatrix__scroll {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding-right: 4px;
}

.fd-pmatrix__section {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fd-pmatrix__section-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-foreground, #0f766e);
  padding: 0 2px;
}

.fd-pmatrix__section-title.is-dim {
  color: var(--fd-text-muted, #64748b);
  font-weight: 500;
}

.fd-pmatrix__rows {
  display: flex;
  flex-direction: column;
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  border-radius: 8px;
  background: var(--fd-bg-surface, #ffffff);
  overflow: hidden;
}

.fd-pmatrix__row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 5px 8px;
  border-bottom: 1px solid var(--fd-border-subtle, #f1f5f9);
}

.fd-pmatrix__row:last-child {
  border-bottom: none;
}

.fd-pmatrix__row.is-full {
  background: color-mix(in srgb, var(--fd-primary-soft, #e6f4f1) 45%, var(--fd-bg-surface, #ffffff));
  align-items: center;
}

.fd-pmatrix__row.is-locked-full {
  background: color-mix(in srgb, var(--fd-info-soft, #eff6ff) 55%, var(--fd-bg-surface, #ffffff));
}

.fd-pmatrix__full-hint {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--fd-text-secondary, #475569);
}

.fd-pmatrix__mode-pill {
  display: inline-flex;
  align-items: center;
  height: 20px;
  padding: 0 7px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
  white-space: nowrap;
  flex-shrink: 0;
}

.fd-pmatrix__mode-pill.is-inherit {
  background: var(--fd-tag-bg, #e6f4f1);
  color: var(--fd-tag-text, #0f766e);
  border: 1px solid color-mix(in srgb, var(--fd-primary, #0f766e) 30%, transparent);
}

.fd-pmatrix__mode-pill.is-locked {
  background: var(--fd-info-soft, #eff6ff);
  color: var(--fd-info-text, #1d4ed8);
  border: 1px solid color-mix(in srgb, var(--fd-info, #1d4ed8) 32%, transparent);
}

.fd-pmatrix__sub-wrap {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: flex-start;
  gap: 6px;
}

.fd-pmatrix__sep {
  color: var(--fd-text-muted, #94a3b8);
  font-size: 15px;
  font-weight: 700;
  line-height: 24px;
  flex-shrink: 0;
}

.fd-pmatrix__apps {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
  padding: 3px 7px;
  border-radius: 6px;
  background: var(--fd-bg-subtle, #f8fafc);
  border: 1px solid var(--fd-border-subtle, #eef2f7);
}

.fd-pmatrix__m-tag {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 15px;
  height: 15px;
  border-radius: 3px;
  font-size: 10px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.22);
  color: inherit;
}

.fd-pmatrix__chip.is-mother.is-partial .fd-pmatrix__m-tag {
  background: var(--fd-primary, #0f766e);
  color: var(--fd-primary-foreground, #ffffff);
}

.fd-pmatrix__chip.is-mother.is-locked-full .fd-pmatrix__m-tag,
.fd-pmatrix__chip.is-mother.is-partial-locked .fd-pmatrix__m-tag {
  background: var(--fd-info, #2563eb);
  color: var(--fd-info-foreground, #ffffff);
}

.fd-pmatrix__app-pill {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  height: 22px;
  padding: 0 9px;
  border-radius: 999px;
  border: 1px dashed var(--fd-border-default, #cbd5e1);
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-muted, #94a3b8);
  font-size: 12px;
  font-weight: 400;
  line-height: 1;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
}

.fd-pmatrix__app-pill.is-readonly {
  cursor: default;
}

.fd-pmatrix__app-pill.is-lit {
  border-style: solid;
  border-color: color-mix(in srgb, var(--fd-primary, #0f766e) 35%, transparent);
  background: var(--fd-primary-soft, #e6f4f1);
  color: var(--accent-foreground, #0f766e);
  font-weight: 500;
}

.fd-pmatrix__app-check {
  font-size: 11px;
  font-weight: 700;
}

.fd-pmatrix__row-ops {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-left: 4px;
}

.fd-pmatrix__dim-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  padding: 8px;
  border: 1px solid var(--fd-border-subtle, #e5e7eb);
  border-radius: 8px;
  background: var(--fd-bg-subtle, #fafafa);
}

.fd-pmatrix__chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 24px;
  padding: 0 8px;
  border-radius: 5px;
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  background: var(--fd-bg-subtle, #f3f4f6);
  color: var(--fd-text-muted, #94a3b8);
  font-size: 12px;
  line-height: 1;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
  transition: background-color 0.12s ease, border-color 0.12s ease, color 0.12s ease;
}

.fd-pmatrix__chip.is-readonly {
  cursor: default;
}

.fd-pmatrix__chip.is-mother {
  font-weight: 600;
}

.fd-pmatrix__chip.is-lit {
  background: var(--fd-primary-soft, #e6f4f1);
  border-color: color-mix(in srgb, var(--fd-primary, #0f766e) 35%, transparent);
  color: var(--accent-foreground, #0f766e);
}

.fd-pmatrix__chip.is-mother.is-lit {
  background: var(--fd-primary, #0f766e);
  border-color: var(--fd-primary, #0f766e);
  color: var(--fd-primary-foreground, #ffffff);
}

.fd-pmatrix__chip.is-mother.is-partial {
  background: var(--fd-primary-soft, #f0fdfa);
  border-color: var(--fd-primary, #0f766e);
  color: var(--accent-foreground, #0f766e);
}

.fd-pmatrix__chip.is-mother.is-locked-full {
  background: var(--fd-info-soft, #eff6ff);
  border-color: var(--fd-info, #2563eb);
  color: var(--fd-info-text, #1d4ed8);
}

.fd-pmatrix__chip.is-mother.is-partial-locked {
  background: var(--fd-bg-subtle, #f8fafc);
  border: 1px dashed var(--fd-info, #3b82f6);
  color: var(--fd-info-text, #1d4ed8);
}

.fd-pmatrix__chip.is-dim {
  background: var(--fd-bg-subtle, #f8fafc);
  border-color: var(--fd-border-subtle, #e2e8f0);
  color: var(--fd-text-muted, #94a3b8);
}

.fd-pmatrix__chip-id {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 11px;
  opacity: 0.8;
}

.fd-pmatrix__empty {
  text-align: center;
  padding: 24px;
  color: var(--fd-text-muted, #9ca3af);
  font-size: 12px;
}

.fd-pmatrix-ctx {
  position: fixed;
  z-index: 9999;
  min-width: 220px;
  max-width: 300px;
  background: var(--fd-bg-elevated, #ffffff);
  border: 1px solid var(--fd-border-default, #d5e0ec);
  border-radius: 8px;
  box-shadow: var(--fd-shadow-popover, 0 10px 28px rgba(15, 23, 42, 0.16));
  padding: 4px;
  box-sizing: border-box;
  user-select: none;
}

.fd-pmatrix-ctx__header {
  padding: 5px 8px 4px;
  font-size: 11px;
  font-weight: 600;
  color: var(--fd-text-muted, #64748b);
  border-bottom: 1px solid var(--fd-border-subtle, #eef2f7);
  margin-bottom: 3px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-pmatrix-ctx__item {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 6px 8px;
  border: none;
  border-radius: 5px;
  background: transparent;
  color: var(--fd-text-primary, #1e293b);
  font-size: 12px;
  line-height: 1.25;
  text-align: left;
  cursor: pointer;
}

.fd-pmatrix-ctx__item:hover {
  background: var(--fd-primary-soft, #f0fdfa);
  color: var(--accent-foreground, #0f766e);
}

.fd-pmatrix-ctx__label {
  flex-shrink: 0;
  font-weight: 500;
}

.fd-pmatrix-ctx__preview {
  font-size: 11px;
  color: var(--fd-text-muted, #94a3b8);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 120px;
}
</style>
