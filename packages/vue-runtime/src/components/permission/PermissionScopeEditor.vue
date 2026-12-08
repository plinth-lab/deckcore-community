<template>
  <div class="fd-pscope" @mouseup="endBrush" @mouseleave="endBrush">
    <!-- 顶部控制条 -->
    <div class="fd-pscope__head">
      <div class="fd-pscope__head-left">
        <label class="fd-pscope__switch-label">
          <FdSwitch
            :model-value="isAllGamesUnrestricted"
            :disabled="readonly || disabled"
            size="sm"
            @update:model-value="toggleAllGames(Boolean($event))"
          />
          <span>全部游戏不限制</span>
        </label>
        <div
          class="fd-pscope__mode-seg"
          :class="{ 'is-disabled': readonly || disabled || isAllGamesUnrestricted }"
          role="radiogroup"
          aria-label="子游戏授权模式"
        >
          <button
            type="button"
            class="fd-pscope__mode-btn"
            :class="{ 'is-active is-inherit': effectiveAppMode === 'all' }"
            :disabled="readonly || disabled || isAllGamesUnrestricted"
            title="授权选中母游戏下全部子游戏，未来新建子游戏自动生效（可单独排除个别子游戏）"
            @click="switchAppMode('all')"
          >
            母游戏全部权限
          </button>
          <button
            type="button"
            class="fd-pscope__mode-btn"
            :class="{ 'is-active is-locked': effectiveAppMode === 'explicit' }"
            :disabled="readonly || disabled || isAllGamesUnrestricted"
            title="仅授权当前勾选的子游戏白名单，未来新建子游戏不会自动生效"
            @click="switchAppMode('explicit')"
          >
            仅当前子游戏
          </button>
        </div>
        <span class="fd-pscope__summary" :class="{ 'is-locked': effectiveAppMode === 'explicit' && !isAllGamesUnrestricted }">{{ effectiveSummary }}</span>
        <FdButton
          v-if="!readonly && !disabled"
          class="fd-pscope__regroup-btn"
          size="sm"
          :variant="pendingMoveCount > 0 ? 'secondary' : 'default'"
          :disabled="pendingMoveCount === 0"
          @click="confirmRegroup"
        >
          确认归类<span v-if="pendingMoveCount > 0" class="fd-pscope__regroup-num">({{ pendingMoveCount }})</span>
        </FdButton>
      </div>

      <div class="fd-pscope__head-right">
        <FdInput
          v-model="keyword"
          size="sm"
          clearable
          placeholder="搜索游戏名称或 ID…"
          class="w-[210px]"
        />
        <FdCheckbox
          :model-value="showId"
          size="sm"
          label="显示 ID"
          @update:model-value="showId = $event === true"
        />
        <FdButton v-if="!readonly && !disabled" size="sm" @click="selectAllVisible">全选当前</FdButton>
        <FdButton v-if="!readonly && !disabled" size="sm" @click="clearAll">清空</FdButton>
      </div>
    </div>

    <div v-if="!readonly && !disabled" class="fd-pscope__hint">
      模式说明：<strong>母游戏全部权限</strong>（深青实心）自动包含未来新子游戏，可点右侧「&gt;」单独排除子包；<strong>仅当前子游戏</strong>（蓝框锁定）仅限当前勾选子包，新子游戏不自动生效。单击切换 · Shift 连选 · 拖选 · 右键复制。
    </div>

    <div v-if="loading" class="fd-pscope__loading">正在加载正式游戏树…</div>

    <div v-else class="fd-pscope__body" @scroll="closePopover">
      <!-- 已授权游戏区 -->
      <div v-if="topRows.length > 0" class="fd-pscope__section">
        <div class="fd-pscope__section-title">
          已授权游戏（当前亮 {{ topLitCount }} / {{ topRows.length }}）
        </div>
        <div class="fd-pscope__chip-grid is-active-zone">
          <div
            v-for="row in topRows"
            :key="row.group.mother_id"
            class="fd-pscope__mchip"
            :class="{
              'is-full': row.state === 'full_inherit',
              'is-partial': row.state === 'partial_inherit',
              'is-locked-full': row.state === 'locked_full',
              'is-partial-locked': row.state === 'partial_locked',
              'is-none': row.state === 'none',
              'is-open': popoverMotherId === row.group.mother_id,
              'is-readonly': readonly || disabled
            }"
          >
            <button
              type="button"
              class="fd-pscope__mchip-main"
              :title="row.tooltip"
              @mousedown.prevent="onMotherDown(row.group.mother_id, $event)"
              @mouseenter="onMotherEnter(row.group.mother_id)"
              @contextmenu.prevent.stop="openMotherContextMenu(row.group, $event)"
            >
              <span v-if="showId" class="fd-pscope__chip-id">{{ row.group.mother_id }}</span>
              <span class="fd-pscope__m-name">{{ row.group.mother_name }}</span>
            </button>
            <button
              v-if="row.group.apps.length > 0"
              type="button"
              class="fd-pscope__mchip-sub"
              :title="row.subTooltip"
              @mousedown.stop
              @click.stop="togglePopover(row.group, $event)"
            >
              <span class="fd-pscope__count">{{ row.badgeText }}</span>
              <svg
                class="fd-pscope__chevron"
                :class="{ 'is-open': popoverMotherId === row.group.mother_id }"
                viewBox="0 0 12 12"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <path d="M4.5 2.5L8 6l-3.5 3.5" />
              </svg>
            </button>
          </div>
        </div>
      </div>

      <!-- 无权限母游戏区 -->
      <div v-if="bottomRows.length > 0" class="fd-pscope__section">
        <div class="fd-pscope__section-title is-dim">
          无权限母游戏（{{ bottomRows.length }}<template v-if="bottomLitCount > 0"> · 本次新选 <strong class="fd-pscope__added-num">{{ bottomLitCount }}</strong></template>）
        </div>
        <div class="fd-pscope__chip-grid is-dim-zone">
          <div
            v-for="row in bottomRows"
            :key="row.group.mother_id"
            class="fd-pscope__mchip"
            :class="{
              'is-full': row.state === 'full_inherit',
              'is-partial': row.state === 'partial_inherit',
              'is-locked-full': row.state === 'locked_full',
              'is-partial-locked': row.state === 'partial_locked',
              'is-none': row.state === 'none',
              'is-open': popoverMotherId === row.group.mother_id,
              'is-readonly': readonly || disabled
            }"
          >
            <button
              type="button"
              class="fd-pscope__mchip-main"
              :title="row.tooltip"
              @mousedown.prevent="onMotherDown(row.group.mother_id, $event)"
              @mouseenter="onMotherEnter(row.group.mother_id)"
              @contextmenu.prevent.stop="openMotherContextMenu(row.group, $event)"
            >
              <span v-if="showId" class="fd-pscope__chip-id">{{ row.group.mother_id }}</span>
              <span class="fd-pscope__m-name">{{ row.group.mother_name }}</span>
            </button>
            <button
              v-if="row.group.apps.length > 0"
              type="button"
              class="fd-pscope__mchip-sub"
              :title="row.subTooltip"
              @mousedown.stop
              @click.stop="togglePopover(row.group, $event)"
            >
              <span class="fd-pscope__count">{{ row.badgeText }}</span>
              <svg
                class="fd-pscope__chevron"
                :class="{ 'is-open': popoverMotherId === row.group.mother_id }"
                viewBox="0 0 12 12"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <path d="M4.5 2.5L8 6l-3.5 3.5" />
              </svg>
            </button>
          </div>
        </div>
      </div>

      <div v-if="topRows.length === 0 && bottomRows.length === 0" class="fd-pscope__empty">
        暂无匹配的正式母游戏/子游戏
      </div>
    </div>

    <!-- 悬浮子游戏微调浮层（自动定位在母游戏标签下方或上方，始终带 ID 显示） -->
    <Teleport to="body">
      <div
        v-if="activePopoverRow"
        ref="popoverRef"
        class="fd-pscope-pop"
        :style="popoverStyle"
        @mousedown.stop
        @mouseup="endBrush"
        @mouseleave="endBrush"
      >
        <div class="fd-pscope-pop__head">
          <div class="fd-pscope-pop__title">
            <span class="fd-pscope-pop__mtag">母</span>
            <strong>{{ activePopoverRow.group.mother_name }}</strong>
            <span class="fd-pscope-pop__mid">{{ activePopoverRow.group.mother_id }}</span>
            <span class="fd-pscope-pop__stat">{{ activePopoverRow.litCount }}/{{ activePopoverRow.group.apps.length }}</span>
            <span
              class="fd-pscope-pop__mode"
              :class="effectiveAppMode === 'all' ? 'is-inherit' : 'is-locked'"
            >
              {{ activePopoverRow.modeBadge }}
            </span>
          </div>
          <div class="fd-pscope-pop__ops">
            <button
              v-if="!readonly && !disabled"
              type="button"
              class="fd-pscope-pop__btn"
              @click="setAllGroupApps(activePopoverRow.group, true)"
            >
              全选
            </button>
            <button
              v-if="!readonly && !disabled"
              type="button"
              class="fd-pscope-pop__btn"
              @click="setAllGroupApps(activePopoverRow.group, false)"
            >
              清空
            </button>
            <button
              type="button"
              class="fd-pscope-pop__close"
              title="关闭"
              @click="closePopover"
            >
              ×
            </button>
          </div>
        </div>

        <div class="fd-pscope-pop__list">
          <button
            v-for="app in activePopoverRow.apps"
            :key="app.app_id"
            type="button"
            class="fd-pscope-pop__app"
            :class="{ 'is-lit': app.lit, 'is-readonly': readonly || disabled }"
            :title="`${app.app_id} · ${app.app_name}（右键可复制）`"
            @mousedown.prevent="onAppDown(activePopoverRow.group, app.app_id, $event)"
            @mouseenter="onAppEnter(activePopoverRow.group, app.app_id)"
            @contextmenu.prevent.stop="openAppContextMenu(app, $event)"
          >
            <span class="fd-pscope-pop__check">{{ app.lit ? '✓' : '' }}</span>
            <span class="fd-pscope-pop__aid">{{ app.app_id }}</span>
            <span class="fd-pscope-pop__aname">{{ app.app_name }}</span>
          </button>
        </div>
      </div>
    </Teleport>

    <!-- 右键复制菜单 -->
    <Teleport to="body">
      <div
        v-if="copyMenu.visible"
        ref="copyMenuRef"
        class="fd-pscope-ctx"
        :style="{ left: `${copyMenu.left}px`, top: `${copyMenu.top}px` }"
        @mousedown.stop
        @contextmenu.prevent
      >
        <div class="fd-pscope-ctx__header">{{ copyMenu.title }}</div>
        <button
          v-for="item in copyMenu.items"
          :key="item.label"
          type="button"
          class="fd-pscope-ctx__item"
          @click="handleCopyMenuItem(item)"
        >
          <span class="fd-pscope-ctx__label">{{ item.label }}</span>
          <span class="fd-pscope-ctx__preview">{{ item.preview }}</span>
        </button>
      </div>
    </Teleport>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import type { GameTreeNode } from './PermissionMatrixPanel.vue'
import { FdButton, FdCheckbox, FdInput, FdSwitch } from '../../ui'
import { copyTextOffline } from '../../services/devToolbox'
import { flowDeskToast } from '../../services/flowDeskAlert'
import { fetchPermissionGameTree, peekCachedPermissionGameTree } from '../../services/permissionGameTree'
import {
  computeCopyMenuPosition,
  isTruthyFlag,
  toStringList,
  type CopyMenuItem,
  type MotherChipState
} from '../../services/permissionScopeHelpers'

defineOptions({ name: 'PermissionScopeEditor' })

const props = withDefaults(defineProps<{
  formValues?: Record<string, unknown>
  readonly?: boolean
  disabled?: boolean
}>(), {
  readonly: false,
  disabled: false
})

const emit = defineEmits<{
  (e: 'update:form-field', key: string, value: unknown): void
}>()

const gameTree = ref<GameTreeNode[]>(peekCachedPermissionGameTree())
const loading = ref(false)
const keyword = ref('')
const showId = ref(false)
const anchoredTopIds = ref<Set<string>>(new Set())
const anchorInitialized = ref(false)
const hasUserEdited = ref(false)

// Floating sub-app popover state
const popoverMotherId = ref('')
const popoverRef = ref<HTMLElement | null>(null)
const popoverPos = ref<{ left: number; top: number; placement: 'bottom' | 'top' }>({
  left: 0,
  top: 0,
  placement: 'bottom'
})

const motherAll = computed(() => isTruthyFlag(props.formValues?.scope_all__mother_id))
const appAll = computed(() => isTruthyFlag(props.formValues?.scope_all__app_id))
const motherValues = computed(() => toStringList(props.formValues?.scope_values__mother_id))
const motherDenied = computed(() => toStringList(props.formValues?.scope_denied__mother_id))
const appValues = computed(() => toStringList(props.formValues?.scope_values__app_id))
const appDenied = computed(() => toStringList(props.formValues?.scope_denied__app_id))

/**
 * Preferred sub-app mode when account currently has zero game permissions (no mother or app selected yet).
 * Defaults to 'all' (母游戏全部权限) so newly granted mothers auto-inherit future sub-apps unless admin chooses 'explicit'.
 */
const preferredEmptyAppMode = ref<'all' | 'explicit'>('all')

const hasAnyConfiguredGameScope = computed(() => (
  motherAll.value
  || appAll.value
  || motherValues.value.length > 0
  || appValues.value.length > 0
))

const effectiveAppMode = computed<'all' | 'explicit'>(() => {
  if (isAllGamesUnrestricted.value) return 'all'
  if (appAll.value) return 'all'
  if (!hasAnyConfiguredGameScope.value) return preferredEmptyAppMode.value
  return 'explicit'
})

const allTreeMotherIds = computed(() => gameTree.value.map((g) => g.mother_id))
const allTreeMotherSet = computed(() => new Set(allTreeMotherIds.value))
const allTreeAppIds = computed(() => gameTree.value.flatMap((g) => g.apps.map((a) => a.app_id)))
const allTreeAppSet = computed(() => new Set(allTreeAppIds.value))

const effectiveMotherSet = computed(() => {
  if (motherAll.value) {
    const deny = new Set(motherDenied.value)
    return new Set(allTreeMotherIds.value.filter((id) => !deny.has(id)))
  }
  return new Set(motherValues.value)
})

const effectiveAppSet = computed(() => {
  if (appAll.value) {
    const deny = new Set(appDenied.value)
    return new Set(allTreeAppIds.value.filter((id) => !deny.has(id)))
  }
  return new Set(appValues.value)
})

const isAllGamesUnrestricted = computed(() => motherAll.value && appAll.value && motherDenied.value.length === 0 && appDenied.value.length === 0)

/** Mother IDs that have either direct mother authorization OR (in explicit app mode) at least one authorized child app. */
const effectiveAuthorizedMotherSet = computed(() => {
  const result = new Set(effectiveMotherSet.value)
  if (!appAll.value) {
    for (const g of gameTree.value) {
      if (!result.has(g.mother_id) && g.apps.some((a) => effectiveAppSet.value.has(a.app_id))) {
        result.add(g.mother_id)
      }
    }
  }
  return result
})

const scopeHydrationSignature = computed(() => JSON.stringify([
  motherAll.value,
  appAll.value,
  motherValues.value,
  motherDenied.value,
  appValues.value,
  appDenied.value
]))

// Right-click copy menu state (must initialize before immediate watchers call closePopover -> closeCopyMenu).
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

function captureAnchor() {
  anchoredTopIds.value = new Set(effectiveAuthorizedMotherSet.value)
  anchorInitialized.value = true
}

watch(
  () => props.formValues?.subject_key,
  () => {
    hasUserEdited.value = false
    preferredEmptyAppMode.value = 'all'
    if (gameTree.value.length > 0) {
      captureAnchor()
      closePopover()
    }
  },
  { immediate: true }
)

watch(
  () => [gameTree.value.length, scopeHydrationSignature.value],
  () => {
    if (gameTree.value.length > 0 && !hasUserEdited.value) {
      captureAnchor()
    }
  },
  { immediate: true }
)

const filteredTree = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  if (!kw) return gameTree.value
  return gameTree.value
    .map((g) => {
      const mHit = g.mother_id.toLowerCase().includes(kw) || g.mother_name.toLowerCase().includes(kw)
      const matchedApps = g.apps.filter(
        (a) => a.app_id.toLowerCase().includes(kw) || a.app_name.toLowerCase().includes(kw)
      )
      if (mHit) return g
      if (matchedApps.length > 0) return { ...g, apps: matchedApps }
      return null
    })
    .filter((x): x is GameTreeNode => x !== null)
})

const fullGroupMap = computed(() => new Map(gameTree.value.map((g) => [g.mother_id, g])))

const decoratedRows = computed(() => {
  const inheritMode = effectiveAppMode.value === 'all'
  return filteredTree.value.map((group) => {
    // Always compute permission state and counts against the full unfiltered mother group
    // so searching a single sub-app never falsely displays a partial mother as full-inherit.
    const fullGroup = fullGroupMap.value.get(group.mother_id) || group
    const motherOn = effectiveMotherSet.value.has(group.mother_id)
    const isAppLit = (appId: string) => (appAll.value
      ? (motherOn && effectiveAppSet.value.has(appId))
      : effectiveAppSet.value.has(appId))
    const apps = group.apps.map((a) => ({
      ...a,
      lit: isAppLit(a.app_id)
    }))
    const total = fullGroup.apps.length
    const litCount = fullGroup.apps.filter((a) => isAppLit(a.app_id)).length
    const excludedCount = Math.max(0, total - litCount)
    let state: MotherChipState = 'none'
    let badgeText = `0/${total}`
    let tooltip = `${group.mother_id} · ${group.mother_name} — 无权限（右键可复制）`
    let subTooltip = `点击展开微调子游戏（0/${total}）`

    if (motherOn) {
      if (inheritMode) {
        if (total === 0 || litCount === total) {
          state = 'full_inherit'
          badgeText = total > 0 ? `全权·${total}` : '全权'
          tooltip = `${group.mother_id} · ${group.mother_name} — 母游戏全部权限（含当前 ${total} 个及未来新子游戏，右键可复制）`
          subTooltip = `母游戏全部权限（含当前 ${total} 个及未来新子游戏）· 点击可单独排除子游戏`
        } else {
          state = 'partial_inherit'
          badgeText = `${litCount}/${total} 排${excludedCount}`
          tooltip = `${group.mother_id} · ${group.mother_name} — 母游戏权限（已排除 ${excludedCount} 个子游戏，未来新子游戏仍自动生效，右键可复制）`
          subTooltip = `母游戏权限（已排除 ${excludedCount} 个，新子游戏自动生效）· 点击微调子游戏`
        }
      } else {
        if (total > 0 && litCount === total) {
          state = 'locked_full'
          badgeText = `仅当前 ${total}/${total}`
          tooltip = `${group.mother_id} · ${group.mother_name} — 仅当前子游戏权限（已选当前全部 ${total} 个，未来新建子游戏不会自动生效，右键可复制）`
          subTooltip = `仅当前子游戏权限（已选当前全部 ${total} 个，不含未来新子游戏）· 点击微调子游戏`
        } else {
          state = 'partial_locked'
          badgeText = `仅当前 ${litCount}/${total}`
          tooltip = `${group.mother_id} · ${group.mother_name} — 仅当前子游戏权限（已选 ${litCount}/${total} 个，未来新建子游戏不会自动生效，右键可复制）`
          subTooltip = `仅当前子游戏权限（已选 ${litCount}/${total} 个，不含未来新子游戏）· 点击微调子游戏`
        }
      }
    } else if (!appAll.value && litCount > 0) {
      state = 'partial_locked'
      badgeText = `仅当前 ${litCount}/${total}`
      tooltip = `${group.mother_id} · ${group.mother_name} — 仅当前子游戏权限（已选 ${litCount}/${total} 个，不含未来新子游戏，右键可复制）`
      subTooltip = `仅当前子游戏权限（已选 ${litCount}/${total} 个，不含未来新子游戏）· 点击微调子游戏`
    }

    return { group: fullGroup, state, apps, litCount, badgeText, tooltip, subTooltip }
  })
})

const topRows = computed(() => {
  if (!anchorInitialized.value) {
    return decoratedRows.value.filter((r) => r.state !== 'none')
  }
  return decoratedRows.value.filter((r) => anchoredTopIds.value.has(r.group.mother_id))
})

const bottomRows = computed(() => {
  if (!anchorInitialized.value) {
    return decoratedRows.value.filter((r) => r.state === 'none')
  }
  return decoratedRows.value.filter((r) => !anchoredTopIds.value.has(r.group.mother_id))
})

const topLitCount = computed(() => topRows.value.filter((r) => r.state !== 'none').length)
const bottomLitCount = computed(() => bottomRows.value.filter((r) => r.state !== 'none').length)

const pendingMoveCount = computed(() => {
  if (!anchorInitialized.value) return 0
  let count = 0
  for (const id of allTreeMotherIds.value) {
    const wasTop = anchoredTopIds.value.has(id)
    const nowOn = effectiveAuthorizedMotherSet.value.has(id)
    if (wasTop !== nowOn) count++
  }
  return count
})

function confirmRegroup() {
  captureAnchor()
  closePopover()
}

const activePopoverRow = computed(() => {
  if (!popoverMotherId.value) return null
  const group = gameTree.value.find((g) => g.mother_id === popoverMotherId.value)
  if (!group) return null
  const motherOn = effectiveMotherSet.value.has(group.mother_id)
  const apps = group.apps.map((a) => ({
    ...a,
    lit: appAll.value
      ? (motherOn && effectiveAppSet.value.has(a.app_id))
      : effectiveAppSet.value.has(a.app_id)
  }))
  const litCount = apps.filter((a) => a.lit).length
  const excludedCount = Math.max(0, group.apps.length - litCount)
  let modeBadge = '仅当前子游戏 · 不含新子包'
  if (effectiveAppMode.value === 'all') {
    if (!motherOn) modeBadge = '母游戏全权模式 · 勾选后自动含新子包'
    else if (excludedCount > 0) modeBadge = `已排除 ${excludedCount} 个 · 新子包自动生效`
    else modeBadge = '母游戏全部权限 · 新子包自动生效'
  }
  return { group, apps, litCount, modeBadge }
})

const popoverStyle = computed(() => {
  const { left, top, placement } = popoverPos.value
  return placement === 'top'
    ? { left: `${left}px`, bottom: `${window.innerHeight - top}px` }
    : { left: `${left}px`, top: `${top}px` }
})

function togglePopover(group: GameTreeNode, ev: MouseEvent) {
  if (popoverMotherId.value === group.mother_id) {
    closePopover()
    return
  }
  const trigger = (ev.currentTarget as HTMLElement | null)?.closest('.fd-pscope__mchip') as HTMLElement | null
  const rect = (trigger || (ev.currentTarget as HTMLElement)).getBoundingClientRect()
  const popWidth = 420
  const estimatedHeight = Math.min(280, 52 + Math.ceil(group.apps.length / 2) * 34)
  const spaceBelow = window.innerHeight - rect.bottom
  const placement: 'bottom' | 'top' = spaceBelow < estimatedHeight + 16 && rect.top > estimatedHeight + 16 ? 'top' : 'bottom'
  const left = Math.max(12, Math.min(rect.left, window.innerWidth - popWidth - 12))
  const top = placement === 'bottom' ? rect.bottom + 6 : rect.top - 6
  popoverPos.value = { left, top, placement }
  popoverMotherId.value = group.mother_id
}

function closeCopyMenu() {
  if (copyMenu.value.visible) {
    copyMenu.value.visible = false
  }
}

function positionCopyMenu(ev: MouseEvent, itemCount: number) {
  return computeCopyMenuPosition(ev.clientX, ev.clientY, itemCount)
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
  copyMenu.value = {
    visible: true,
    left,
    top,
    title: `母游戏 · ${group.mother_name}`,
    items
  }
}

function openAppContextMenu(app: { app_id: string; app_name: string }, ev: MouseEvent) {
  const items: CopyMenuItem[] = [
    { label: '复制名称', text: app.app_name, preview: app.app_name },
    { label: '复制 ID', text: app.app_id, preview: app.app_id },
    { label: '复制 ID + 名称', text: `${app.app_id} ${app.app_name}`, preview: `${app.app_id} ${app.app_name}` }
  ]
  const { left, top } = positionCopyMenu(ev, items.length)
  copyMenu.value = {
    visible: true,
    left,
    top,
    title: `子游戏 · ${app.app_id}`,
    items
  }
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

function closePopover() {
  popoverMotherId.value = ''
  closeCopyMenu()
}

function onDocMouseDown(ev: MouseEvent) {
  const target = ev.target as Node | null
  if (copyMenu.value.visible && (!copyMenuRef.value || !target || !copyMenuRef.value.contains(target))) {
    closeCopyMenu()
  }
  if (!popoverMotherId.value) return
  if (copyMenuRef.value && target && copyMenuRef.value.contains(target)) return
  if (popoverRef.value && target && popoverRef.value.contains(target)) return
  closePopover()
}

function onDocKeyDown(ev: KeyboardEvent) {
  if (ev.key === 'Escape') {
    if (copyMenu.value.visible) {
      ev.preventDefault()
      ev.stopImmediatePropagation()
      closeCopyMenu()
      return
    }
    if (popoverMotherId.value) {
      ev.preventDefault()
      ev.stopImmediatePropagation()
      closePopover()
    }
  }
}

const effectiveSummary = computed(() => {
  if (isAllGamesUnrestricted.value) return '全部正式游戏有效（含新游戏与新子包）'
  let fullInherit = 0
  let partialInherit = 0
  let lockedFull = 0
  let lockedPartial = 0
  let totalApps = 0
  const inheritMode = effectiveAppMode.value === 'all'
  for (const g of gameTree.value) {
    const motherOn = effectiveMotherSet.value.has(g.mother_id)
    const lit = g.apps.filter((a) => (appAll.value ? (motherOn && effectiveAppSet.value.has(a.app_id)) : effectiveAppSet.value.has(a.app_id))).length
    if (!motherOn && lit === 0) continue
    totalApps += lit
    if (inheritMode) {
      if (motherOn && (g.apps.length === 0 || lit === g.apps.length)) fullInherit++
      else partialInherit++
    } else {
      if (motherOn && g.apps.length > 0 && lit === g.apps.length) lockedFull++
      else lockedPartial++
    }
  }
  if (fullInherit === 0 && partialInherit === 0 && lockedFull === 0 && lockedPartial === 0) {
    return '当前未授权任何游戏'
  }
  if (inheritMode) {
    const parts: string[] = []
    if (fullInherit > 0) parts.push(`${fullInherit} 个母游戏全权`)
    if (partialInherit > 0) parts.push(`${partialInherit} 个排除部分子包`)
    return `母游戏全权（含新子包）：${parts.join(' + ')}`
  }
  const lockedMothers = lockedFull + lockedPartial
  return `仅当前子游戏（不含新子包）：${lockedMothers} 个母游戏下 ${totalApps} 个子包`
})

function commitGameScope(
  nextMothers: Set<string>,
  nextApps: Set<string>,
  useAllMotherMode?: boolean,
  explicitAppMode?: 'all' | 'explicit'
) {
  hasUserEdited.value = true
  const legacyMothers = motherValues.value.filter((id) => !allTreeMotherSet.value.has(id))
  const legacyApps = appValues.value.filter((id) => !allTreeAppSet.value.has(id))
  const legacyMotherDenied = motherDenied.value.filter((id) => !allTreeMotherSet.value.has(id))
  const legacyAppDenied = appDenied.value.filter((id) => !allTreeAppSet.value.has(id))
  const allMothersOn = useAllMotherMode === true || (motherAll.value && useAllMotherMode !== false)
  const targetAppMode: 'all' | 'explicit' = useAllMotherMode === true
    ? 'all'
    : (explicitAppMode ?? effectiveAppMode.value)
  preferredEmptyAppMode.value = targetAppMode

  if (allMothersOn) {
    const visibleDenied = allTreeMotherIds.value.filter((id) => !nextMothers.has(id))
    const denied = Array.from(new Set([...legacyMotherDenied, ...visibleDenied]))
    emit('update:form-field', 'scope_all__mother_id', '1')
    emit('update:form-field', 'scope_values__mother_id', [])
    emit('update:form-field', 'scope_denied__mother_id', denied)
  } else {
    emit('update:form-field', 'scope_all__mother_id', '0')
    emit('update:form-field', 'scope_values__mother_id', Array.from(new Set([...legacyMothers, ...nextMothers])))
    emit('update:form-field', 'scope_denied__mother_id', [])
  }

  const uncheckedOfAuthorized: string[] = []
  const authorizedApps: string[] = []
  for (const g of gameTree.value) {
    if (!nextMothers.has(g.mother_id)) continue
    for (const a of g.apps) {
      if (nextApps.has(a.app_id)) authorizedApps.push(a.app_id)
      else uncheckedOfAuthorized.push(a.app_id)
    }
  }

  if (nextMothers.size === 0 && !allMothersOn) {
    emit('update:form-field', 'scope_all__app_id', '0')
    emit('update:form-field', 'scope_values__app_id', [])
    emit('update:form-field', 'scope_denied__app_id', [])
  } else if (targetAppMode === 'all') {
    // 母游戏全部权限模式：新子包自动继承；仅将手动取消的子包写入 deny_values。
    const denied = Array.from(new Set([...legacyAppDenied, ...uncheckedOfAuthorized]))
    emit('update:form-field', 'scope_all__app_id', '1')
    emit('update:form-field', 'scope_values__app_id', [])
    emit('update:form-field', 'scope_denied__app_id', denied)
  } else {
    // 仅当前子游戏模式：严格锁定为显式子游戏白名单，即使当前全选也绝不自动转为 app_id=all。
    emit('update:form-field', 'scope_all__app_id', '0')
    emit('update:form-field', 'scope_values__app_id', Array.from(new Set([...legacyApps, ...authorizedApps])))
    emit('update:form-field', 'scope_denied__app_id', [])
  }
}

function switchAppMode(mode: 'all' | 'explicit') {
  if (props.readonly || props.disabled || isAllGamesUnrestricted.value) return
  if (effectiveAppMode.value === mode) return
  preferredEmptyAppMode.value = mode
  if (!hasAnyConfiguredGameScope.value) {
    return
  }
  const currentMothers = new Set(effectiveAuthorizedMotherSet.value)
  const currentApps = new Set<string>()
  for (const g of gameTree.value) {
    if (!currentMothers.has(g.mother_id)) continue
    const motherOn = effectiveMotherSet.value.has(g.mother_id)
    for (const a of g.apps) {
      const lit = appAll.value
        ? (motherOn && effectiveAppSet.value.has(a.app_id))
        : effectiveAppSet.value.has(a.app_id)
      if (lit) currentApps.add(a.app_id)
    }
  }
  commitGameScope(currentMothers, currentApps, undefined, mode)
}

function toggleAllGames(val: boolean | string | number) {
  if (props.readonly || props.disabled) return
  if (Boolean(val)) {
    commitGameScope(new Set(allTreeMotherIds.value), new Set(allTreeAppIds.value), true, 'all')
  } else {
    commitGameScope(new Set(effectiveMotherSet.value), new Set(effectiveAppSet.value), false, 'all')
  }
}

function setMotherIds(ids: string[], on: boolean) {
  const nextM = new Set(effectiveAuthorizedMotherSet.value)
  const nextA = new Set(effectiveAppSet.value)
  const groupById = new Map(gameTree.value.map((g) => [g.mother_id, g]))
  for (const mid of ids) {
    const g = groupById.get(mid)
    if (on) {
      nextM.add(mid)
      if (g) g.apps.forEach((a) => nextA.add(a.app_id))
    } else {
      nextM.delete(mid)
      if (g) g.apps.forEach((a) => nextA.delete(a.app_id))
    }
  }
  commitGameScope(nextM, nextA)
}

function setAllGroupApps(group: GameTreeNode, on: boolean) {
  if (props.readonly || props.disabled) return
  setAppIds(group, group.apps.map((a) => a.app_id), on)
}

function setAppIds(group: GameTreeNode, appIds: string[], on: boolean) {
  const nextM = new Set(effectiveAuthorizedMotherSet.value)
  const nextA = new Set(effectiveAppSet.value)
  // If mother wasn't enabled yet and we are turning on specific sub-apps, clear sibling apps first so only chosen sub-apps light up
  const wasMotherOn = nextM.has(group.mother_id)
  if (on && !wasMotherOn) {
    group.apps.forEach((a) => nextA.delete(a.app_id))
  }
  for (const aid of appIds) {
    if (on) nextA.add(aid)
    else nextA.delete(aid)
  }
  const anyLit = group.apps.some((a) => nextA.has(a.app_id))
  if (on) {
    nextM.add(group.mother_id)
  } else if (!anyLit) {
    nextM.delete(group.mother_id)
  }
  commitGameScope(nextM, nextA)
}

const flatMotherIds = computed(() => [
  ...topRows.value.map((r) => r.group.mother_id),
  ...bottomRows.value.map((r) => r.group.mother_id)
])

let brushing = false
let brushKind: 'mother' | 'app' | '' = ''
let brushTargetOn = true
let brushGroup: GameTreeNode | null = null
let lastMotherId = ''
let lastAppId = ''

function onMotherDown(mid: string, ev: MouseEvent) {
  if (props.readonly || props.disabled || ev.button !== 0) return
  const targetOn = !effectiveMotherSet.value.has(mid)
  if (ev.shiftKey && lastMotherId) {
    const i1 = flatMotherIds.value.indexOf(lastMotherId)
    const i2 = flatMotherIds.value.indexOf(mid)
    if (i1 >= 0 && i2 >= 0) {
      const [from, to] = i1 <= i2 ? [i1, i2] : [i2, i1]
      setMotherIds(flatMotherIds.value.slice(from, to + 1), targetOn)
      lastMotherId = mid
      return
    }
  }
  brushing = true
  brushKind = 'mother'
  brushTargetOn = targetOn
  lastMotherId = mid
  setMotherIds([mid], targetOn)
}

function onMotherEnter(mid: string) {
  if (!brushing || brushKind !== 'mother' || props.readonly || props.disabled) return
  setMotherIds([mid], brushTargetOn)
}

function onAppDown(group: GameTreeNode, aid: string, ev: MouseEvent) {
  if (props.readonly || props.disabled || ev.button !== 0) return
  const currentlyLit = appAll.value
    ? (effectiveMotherSet.value.has(group.mother_id) && effectiveAppSet.value.has(aid))
    : effectiveAppSet.value.has(aid)
  const targetOn = !currentlyLit
  if (ev.shiftKey && lastAppId) {
    const ids = group.apps.map((a) => a.app_id)
    const i1 = ids.indexOf(lastAppId)
    const i2 = ids.indexOf(aid)
    if (i1 >= 0 && i2 >= 0) {
      const [from, to] = i1 <= i2 ? [i1, i2] : [i2, i1]
      setAppIds(group, ids.slice(from, to + 1), targetOn)
      lastAppId = aid
      return
    }
  }
  brushing = true
  brushKind = 'app'
  brushGroup = group
  brushTargetOn = targetOn
  lastAppId = aid
  setAppIds(group, [aid], targetOn)
}

function onAppEnter(group: GameTreeNode, aid: string) {
  if (!brushing || brushKind !== 'app' || brushGroup?.mother_id !== group.mother_id || props.readonly || props.disabled) return
  setAppIds(group, [aid], brushTargetOn)
}

function endBrush() {
  brushing = false
  brushKind = ''
  brushGroup = null
}

function selectAllVisible() {
  setMotherIds(flatMotherIds.value, true)
}

function clearAll() {
  commitGameScope(new Set(), new Set(), false)
}

async function loadTree() {
  const cached = peekCachedPermissionGameTree()
  if (cached.length > 0) {
    gameTree.value = cached
    captureAnchor()
    return
  }
  loading.value = true
  try {
    const list = await fetchPermissionGameTree()
    gameTree.value = list
    captureAnchor()
  } catch {
    gameTree.value = []
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  void loadTree()
  document.addEventListener('mousedown', onDocMouseDown)
  window.addEventListener('keydown', onDocKeyDown, true)
})

onUnmounted(() => {
  document.removeEventListener('mousedown', onDocMouseDown)
  window.removeEventListener('keydown', onDocKeyDown, true)
})
</script>

<style scoped src="./PermissionScopeEditor.css"></style>
<style src="./PermissionScopeEditor.popover.css"></style>
