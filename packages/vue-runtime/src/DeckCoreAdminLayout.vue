<template>
  <div ref="adminRef" class="fd-admin">
    <DeckCoreVisualFxLayer />
    <DeckCoreSidebar
      ref="sidebarRef"
      :menus="menus"
      :active-tab-id="activeSidebarMenuId"
      :collapsed="!isMobileViewport && sidebarCollapsed"
      :mobile="isMobileViewport"
      :open="mobileSidebarOpen"
      :open-submenus="openSubmenus"
      :pinned-menu-ids="pinnedMenuIds"
      :username="username"
      @open-menu="openTab"
      @open-menu-window="openMenuInNewWindow"
      @context-menu="showMenuContext"
      @toggle-submenu="toggleSubmenu"
      @user-command="handleUserCommand"
      @unpin-menu="handleUnpinMenu"
      @open-search="openCommandPalette('commands')"
    />
    <div
      v-if="isMobileViewport && mobileSidebarOpen"
      class="fd-admin__sidebar-backdrop"
      @click="mobileSidebarOpen = false"
    ></div>

    <main class="fd-admin__main">
      <header
        class="fd-admin__topbar"
        :class="{ 'fd-admin__topbar--tabs-hidden': isMobileViewport && mobileChromeHidden }"
      >
        <FdButton
          data-fd-sidebar-toggle
          size="icon"
          class="fd-admin__icon-btn rounded-full !h-[26px] !w-[26px]"
          :aria-label="sidebarToggleLabel"
          :title="sidebarToggleLabel"
          @click="toggleSidebar"
        >
          <component :is="sidebarToggleIcon" :size="14" aria-hidden="true" />
        </FdButton>
        <DeckCoreAppSwitcher
          v-if="bootstrap.portalMeta"
          :portal-meta="bootstrap.portalMeta"
        />
        <DeckCoreTabs
          v-show="!isMobileViewport || !mobileChromeHidden"
          :tabs="tabs"
          :active-tab-id="activeTabId"
          @activate="activateTab"
          @close="closeTab"
          @context-menu="showTabContext"
          @reorder="reorderTabs"
          @tear-preview="handleTabTearPreview"
          @tear-off="handleTabTearOff"
          @background-click="hideContextMenu"
        />
        <FdButton
          class="fd-admin__toolbox-btn !h-[26px]"
          data-fd-doc-center-btn
          data-dc-prewarm="doc-center"
          size="sm"
          title="文档中心（多级文档树、飞书风编辑、历史版本与权限申请）"
          @pointerenter="prewarmChunk('doc-center')"
          @click="openDocCenter"
        >
          文档中心
        </FdButton>
        <FdButton
          class="fd-admin__toolbox-btn !h-[26px]"
          data-fd-data-export-btn
          data-dc-prewarm="data-export"
          size="sm"
          title="数据导出申请与 AI 辅助查询"
          @pointerenter="prewarmChunk('data-export')"
          @click="openDataExport"
        >
          数据导出
        </FdButton>
        <FdBadge
          :value="unreadNotificationCount"
          :hidden="unreadNotificationCount === 0"
          :max="99"
          class="fd-admin__notify-badge"
        >
          <FdButton
            class="fd-admin__icon-btn rounded-full !h-[26px] !w-[26px]"
            data-fd-notify-btn
            data-dc-prewarm="notification-drawer"
            size="icon"
            aria-label="消息中心"
            title="消息中心（站内通知、飞书同步开关、文档与导出审批）"
            @pointerenter="prewarmChunk('notification-drawer')"
            @click="openNotifications"
          >
            <Bell :size="14" aria-hidden="true" />
          </FdButton>
        </FdBadge>
        <FdButton
          class="fd-admin__icon-btn rounded-full !h-[26px] !w-[26px]"
          data-fd-toolbox-toggle
          data-dc-prewarm="dev-toolbox"
          size="icon"
          aria-label="磐台 DeckCore 离线工具工作台"
          title="磐台 DeckCore 离线工具工作台（JSON / 时间戳 / Crontab / 账号分表定位 / 编解码·JWT / URL / 业务正则 / 列表·随机MD5）"
          @pointerenter="prewarmChunk('dev-toolbox')"
          @click="openToolbox"
        >
          <Wrench :size="14" aria-hidden="true" />
        </FdButton>
        <DeckCoreThemeSwitcher
          ref="themeSwitcherRef"
          :bootstrap-theme="bootstrap.theme"
          @open-workshop="openThemeWorkshop"
        />
      </header>

      <section class="fd-admin__content">
        <DeckCoreTabErrorBoundary
          v-if="activeTab"
          :tab-id="activeTab.id"
          :tab-title="activeTab.name"
          :tab-path="activeTab.path"
        >
          <KeepAlive :max="12">
            <component
              :is="currentComponent"
              :key="activeTabRenderKey"
              v-bind="currentComponentProps"
              @update-filters="updateFilters"
              @refresh-tab="refreshCustomTab"
              @open-tab="openSchemaTab"
              @open-edit-tab="openEditTab"
              @open-schema-tab="openSchemaTab"
              @open-schema-form-tab="openSchemaFormTab"
              @open-form-ext-tab="openFormExtTab"
              @mobile-chrome-change="setMobileChromeHidden"
            />
          </KeepAlive>
        </DeckCoreTabErrorBoundary>
        <CustomPageHost
          v-else-if="bootstrap.homeCustomPageKey"
          :key="homeTab.renderKey"
          :tab="homeTab"
          :is-active="isHomeActive"
          @update-filters="updateHomeFilters"
          @refresh-tab="refreshHome"
          @open-tab="openSchemaTab"
        />
        <div v-if="showWatermark" class="fd-admin__watermark" :style="watermarkStyle"></div>
        <DeckCoreViewportLayer
          ref="viewportLayerRef"
          :windows="detachedWindows"
          :external-drag-point="tabTearDragPoint"
          @focus="focusViewportWindow"
          @update-window="updateViewportWindow"
          @dock="dockViewportWindow"
          @close="closeViewportWindow"
          @tile-grid="tileViewportGrid"
        >
          <template #window-content="{ tab }">
            <DeckCoreTabErrorBoundary :tab-id="tab.id" :tab-title="tab.name" :tab-path="tab.path">
              <component
                :is="resolveTabComponent(tab)"
                v-if="resolveTabComponent(tab)"
                :key="`vp:${tab.id}:${tab.renderKey || 0}`"
                v-bind="resolveTabComponentProps(tab)"
                @update-filters="updateFilters"
                @refresh-tab="refreshCustomTab"
                @open-tab="openSchemaTab"
                @open-edit-tab="openEditTab"
                @open-schema-tab="openSchemaTab"
                @open-schema-form-tab="openSchemaFormTab"
                @open-form-ext-tab="openFormExtTab"
              />
            </DeckCoreTabErrorBoundary>
          </template>
        </DeckCoreViewportLayer>
      </section>
    </main>

    <div
      v-if="contextMenuVisible"
      class="fd-admin__context-backdrop"
      @click="hideContextMenu"
      @contextmenu.prevent="hideContextMenu"
    ></div>
    <DeckCoreContextMenu
      :visible="contextMenuVisible"
      :position="contextMenuPosition"
      :is-existing-tab="isExistingTab"
      :source="contextMenuSource"
      :can-share="canShareContext"
      :is-pinned="isContextMenuPinned"
      :can-move-pinned-top="canMoveContextMenuPinnedTop"
      @command="handleContextCommand"
    />
    <DeckCoreAuthGuard
      :status-api="bootstrap.auth?.statusApi"
      :login-url="bootstrap.auth?.loginUrl"
      :poll-interval-ms="bootstrap.auth?.pollIntervalMs"
      :current-subject-cache-key="bootstrap.user?.subjectCacheKey"
      :feishu-app-id="bootstrap.auth?.feishuAppId"
      :feishu-in-app-login-api="bootstrap.auth?.feishuInAppLoginApi"
    />
    <DeckCoreNotificationDrawer
      v-if="notifyMounted"
      v-model:visible="notifyVisible"
      @unread-change="unreadNotificationCount = $event"
      @navigate="handleNotificationNavigate"
    />
    <DeckCoreCommandPalette
      v-if="commandPaletteMounted"
      v-model:visible="commandPaletteVisible"
      v-model:mode="commandPaletteMode"
      :items="commandPaletteItems"
      :menus="menus"
      @select="handleCommandPaletteSelect"
      @save-workspace="saveWorkspaceByName"
      @delete-workspace="deleteWorkspaceById"
    />
    <DeckCoreChangePasswordDialog
      v-if="changePasswordMounted"
      v-model:visible="changePasswordVisible"
      :api="bootstrap.portalMeta?.changePasswordApi"
      :username="username"
      :forced="changePasswordForced"
      @changed="handlePasswordChanged"
    />
  </div>
</template>

<script setup lang="ts">
/* The shell owns menu/tab/session state and keeps page components isolated from auth and navigation persistence. */
import { computed, defineAsyncComponent, markRaw, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { Bell, Menu, PanelLeftClose, PanelLeftOpen, Search, Wrench } from 'lucide-vue-next'
import { FdBadge, FdButton, provideFlowDeskLocale } from './ui'
import DeckCoreContextMenu from './components/layout/DeckCoreContextMenu.vue'
import DeckCoreAuthGuard from './components/auth/DeckCoreAuthGuard.vue'
import DeckCoreSidebar from './components/layout/DeckCoreSidebar.vue'
import DeckCoreTabErrorBoundary from './components/layout/DeckCoreTabErrorBoundary.vue'
import DeckCoreTabs from './components/layout/DeckCoreTabs.vue'
import DeckCoreThemeSwitcher from './components/layout/DeckCoreThemeSwitcher.vue'
import DeckCoreAppSwitcher from './components/layout/DeckCoreAppSwitcher.vue'
import DeckCoreViewportLayer from './components/layout/DeckCoreViewportLayer.vue'
import type { FlowDeskMenuItem, FlowDeskTabItem } from './components/layout/types'
import { useAdminDetachedViewports } from './composables/useAdminDetachedViewports'
import { useAdminNotifications } from './composables/useAdminNotifications'
import { useAdminCommandPalette } from './composables/useAdminCommandPalette'
import { useAdminContextMenu } from './composables/useAdminContextMenu'
import IframePageHost from './pages/IframePageHost.vue'
import SchemaPageHost from './pages/SchemaPageHost.vue'
import CustomPageHost from './pages/CustomPageHost.vue'
import { hasCustomPage } from './custom-pages/registry'
import { defineResilientAsyncComponent } from './services/resilientAsyncComponent'
import { observePrewarmTriggers, prewarmChunk, startAdminChunkPrewarm } from './services/chunkPrewarmer'
import { flowDeskMessage, flowDeskToast } from './services/flowDeskAlert'
import { publishAuthRestored } from './services/authSync'
import { readFlowDeskBootstrap, reloadFlowDeskBootstrap } from './bootstrap'
import { flowDeskErrorMessage, isAuthExpiredError, requestJson } from './services/http'
import { loadPageSessionTabs, savePageSessionTabs } from './runtime/session/storage'
import { useMobileViewport } from './runtime/viewport/useMobileViewport'
import {
  loadLocalPinnedMenuIds,
  loadRemotePinnedMenuIds,
  pinMenuIdToTop,
  saveLocalPinnedMenuIds,
  saveRemotePinnedMenuIds,
  unpinMenuId
} from './services/menuPins'
import {
  adminShellUrl,
  buildAdminTabUrlForTarget,
  cleanAdminAddressBar,
  currentRoutePath,
  findMenuByPath,
  findMenuPathById,
  hasMenuChildren as hasChildren,
  isPlainRecord as isRecord,
  migrateLegacyTabId,
  normalizeStoredTabsList,
  shareRouteForTab
} from './runtime/shell/adminNavigation'
import {
  copyTextToClipboard as copyText,
  createWatermarkDataUrl,
  formatWatermarkTime,
  setNewAdminMode
} from './runtime/shell/watermark'
import { getFlowDeskThemeState, isDarkThemePreset } from './theme/themeRuntime'
import DeckCoreVisualFxLayer from './components/layout/DeckCoreVisualFxLayer.vue'

const DeckCoreNotificationDrawer = defineResilientAsyncComponent(
  () => import('./components/layout/DeckCoreNotificationDrawer.vue'),
  '消息通知',
  'overlay'
)
const DeckCoreCommandPalette = defineResilientAsyncComponent(
  () => import('./components/layout/DeckCoreCommandPalette.vue'),
  '功能搜索',
  'overlay'
)
const DeckCoreChangePasswordDialog = defineResilientAsyncComponent(
  () => import('./components/auth/DeckCoreChangePasswordDialog.vue'),
  '修改密码',
  'overlay'
)

const changePasswordMounted = ref(false)
const changePasswordVisible = ref(false)
const changePasswordForced = ref(false)

function openChangePasswordDialog(forced = false) {
  changePasswordMounted.value = true
  changePasswordForced.value = forced
  changePasswordVisible.value = true
}

function handlePasswordChanged() {
  changePasswordForced.value = false
  if (bootstrap.portalMeta) {
    bootstrap.portalMeta.mustChangePassword = false
  }
}

function openWorkspacePortal() {
  if (bootstrap.homeCustomPageKey) {
    activeTabId.value = ''
    saveTabsToStorage()
    return
  }
  const target = bootstrap.portalMeta?.portalUrl || bootstrap.portalMeta?.hubUrl || '/'
  window.location.href = target
}

defineOptions({ name: 'DeckCoreAdminLayout' })

provideFlowDeskLocale()

const {
  notifyMounted,
  notifyVisible,
  unreadNotificationCount,
  handleNotificationNavigate,
  startNotificationPolling,
  stopNotificationPolling,
  bindNotificationEvents,
  unbindNotificationEvents
} = useAdminNotifications({
  openDocCenter,
  openDataExport,
  openTaskCenter
})

function openNotifications() {
  openTab({
    id: 'flowdesk.notifications',
    name: '消息中心',
    path: '/flowdesk/notifications',
    contentType: 'custom',
    customPageKey: 'flowdesk.notifications'
  }, false)
}

function openToolbox() {
  openTab({
    id: 'flowdesk.dev-toolbox',
    name: '安全工具箱',
    path: '/flowdesk/dev-toolbox',
    contentType: 'custom',
    customPageKey: 'flowdesk.dev-toolbox'
  }, false)
}

function openThemeWorkshop() {
  openTab({
    id: 'flowdesk.theme-workshop',
    name: '主题工坊',
    path: '/flowdesk/theme-workshop',
    contentType: 'custom',
    customPageKey: 'flowdesk.theme-workshop'
  }, false)
}

function openDocCenter() {
  openTab({
    id: 'flowdesk.doc-center',
    name: '文档中心',
    path: '/flowdesk/doc-center',
    contentType: 'custom',
    customPageKey: 'flowdesk.doc-center'
  }, false)
}

function openDataExport() {
  openTab({
    id: 'flowdesk.data-export',
    name: '数据导出',
    path: '/flowdesk/data-export',
    contentType: 'custom',
    customPageKey: 'flowdesk.data-export'
  }, false)
}

function openTaskCenter() {
  openTab({
    id: 'flowdesk.task-center',
    name: '任务中心',
    path: '/flowdesk/task-center',
    contentType: 'custom',
    customPageKey: 'flowdesk.task-center'
  }, false)
}

const tabs = ref<FlowDeskTabItem[]>([])
const adminRef = ref<HTMLElement | null>(null)
const sidebarRef = ref<{ clearMenuKeyword: () => void } | null>(null)
const themeSwitcherRef = ref<{ open: () => void } | null>(null)
const activeTabId = ref('')
const sidebarCollapsed = ref(false)
const mobileSidebarOpen = ref(false)
const mobileChromeHidden = ref(false)
const isMobileViewport = useMobileViewport()
let refreshSeed = Date.now()
const bootstrap = reactive(readFlowDeskBootstrap())
const menus = ref<FlowDeskMenuItem[]>(bootstrap.menus?.length ? bootstrap.menus : [])
const openSubmenus = ref<string[]>(defaultOpenSubmenus())
const username = computed(() => bootstrap.user?.username || '用户')
const pinnedMenuScope = computed(() => {
  const userObj = bootstrap.user as unknown as {
    subjectCacheKey?: string
    aucUsername?: string
    username?: string
  } | undefined
  return String(userObj?.subjectCacheKey || userObj?.aucUsername || userObj?.username || 'default').trim() || 'default'
})
const pinnedMenuIds = ref<string[]>(loadLocalPinnedMenuIds(pinnedMenuScope.value))

const {
  contextMenuVisible,
  contextMenuPosition,
  contextMenuSource,
  isContextMenuPinned,
  canMoveContextMenuPinnedTop,
  isExistingTab,
  canShareContext,
  showTabContext,
  showMenuContext,
  hideContextMenu,
  handleContextCommand
} = useAdminContextMenu({
  tabs,
  activeTabId,
  pinnedMenuIds,
  openTab,
  handlePinMenu,
  handleUnpinMenu,
  buildAdminTabUrl,
  buildShareUrl,
  nextRefreshKey,
  saveTabsToStorage
})
let pinnedMenuSyncSeq = 0

async function syncPinnedMenusFromServer(scope = pinnedMenuScope.value) {
  const seq = ++pinnedMenuSyncSeq
  const localIds = loadLocalPinnedMenuIds(scope)
  pinnedMenuIds.value = localIds
  const remoteIds = await loadRemotePinnedMenuIds(scope)
  if (seq !== pinnedMenuSyncSeq || scope !== pinnedMenuScope.value) {
    return
  }
  if (remoteIds !== null) {
    if (remoteIds.length > 0 || localIds.length === 0) {
      pinnedMenuIds.value = remoteIds
      saveLocalPinnedMenuIds(scope, remoteIds)
    } else {
      void saveRemotePinnedMenuIds(scope, localIds)
    }
  }
}

function updatePinnedMenus(nextIds: string[]) {
  const scope = pinnedMenuScope.value
  pinnedMenuIds.value = nextIds
  saveLocalPinnedMenuIds(scope, nextIds)
  void saveRemotePinnedMenuIds(scope, nextIds)
}

function handlePinMenu(menuId: string) {
  updatePinnedMenus(pinMenuIdToTop(pinnedMenuIds.value, menuId))
}

function handleUnpinMenu(menuId: string) {
  updatePinnedMenus(unpinMenuId(pinnedMenuIds.value, menuId))
}
const isAdminUser = computed(() => {
  const userObj = bootstrap.user as unknown as {
    roles?: Array<string | number>
    roleTags?: string[]
    isAdmin?: boolean
    username?: string
    subjectCacheKey?: string
  } | undefined
  if (userObj?.isAdmin) return true
  if (Array.isArray(userObj?.roleTags) && userObj.roleTags.includes('admin')) return true
  if (Array.isArray(userObj?.roles) && userObj.roles.some((r) => String(r) === '1' || String(r).toLowerCase() === 'admin')) return true
  const uname = String(userObj?.username || '').trim().toLowerCase()
  const skey = String(userObj?.subjectCacheKey || '').trim().toLowerCase()
  if (uname === 'local' || uname === '本地用户' || skey === 'local' || skey === 'user:local') return true
  return false
})

const isTechOrAdminUser = computed(() => {
  if (isAdminUser.value) return true
  const userObj = bootstrap.user as unknown as { roleTags?: string[] } | undefined
  return Array.isArray(userObj?.roleTags) && userObj.roleTags.includes('tech')
})
const watermarkNow = ref(new Date())
let watermarkTimer = 0
let authRestoreSequence = 0
let authRestoreAbortController: AbortController | null = null

const activeTab = computed(() => tabs.value.find((tab) => tab.id === activeTabId.value))
// The home page shares the custom-page context but is not a persisted or closable menu tab.
const homeTab = computed<FlowDeskTabItem>(() => ({
  id: '__home__', name: '首页', path: '/flowdesk', contentType: 'custom',
  customPageKey: bootstrap.homeCustomPageKey || '', filters: homeFilters.value,
  refreshKey: homeRefreshKey.value, renderKey: homeRefreshKey.value
}))
const homeFilters = ref<Record<string, unknown>>({})
const homeRefreshKey = ref(0)
function isHomeActive() { return !activeTab.value }
function updateHomeFilters(_tabId: string, filters: Record<string, unknown>) { homeFilters.value = filters }
function refreshHome() { homeRefreshKey.value += 1 }

const sidebarToggleIcon = computed(() => isMobileViewport.value ? Menu : sidebarCollapsed.value ? PanelLeftOpen : PanelLeftClose)
const sidebarToggleLabel = computed(() => isMobileViewport.value
  ? (mobileSidebarOpen.value ? '关闭菜单' : '打开菜单')
  : (sidebarCollapsed.value ? '展开菜单' : '折叠菜单'))
const activeSidebarMenuId = computed(() => sidebarMenuIdForTab(activeTabId.value))
const activeTabRenderKey = computed(() => {
  const tab = activeTab.value
  if (!tab) {
    return ''
  }
  return tab.contentType === 'custom' ? `${tab.id}:${tab.renderKey || 0}` : tab.id
})
function resolveTabComponent(tab: FlowDeskTabItem | undefined) {
  if (!tab) {
    return null
  }
  if (tab.schemaApi || tab.id.startsWith('edit:')) {
    return markRaw(SchemaPageHost)
  }
  if (tab.contentType === 'iframe' || tab.iframeUrl) {
    return markRaw(IframePageHost)
  }
  if (tab.contentType === 'custom') {
    return markRaw(CustomPageHost)
  }
  return null
}

function resolveTabComponentProps(tab: FlowDeskTabItem | undefined) {
  if (!tab) {
    return {}
  }
  if (tab.contentType === 'custom') {
    return {
      tab,
      menu: findMenuById(tab.id, menus.value) || undefined,
      isActive: () => activeTabId.value === tab.id || detachedWindows.value.some((w) => w.tab.id === tab.id)
    }
  }
  return {
    tab,
    subjectCacheKey: bootstrap.user?.subjectCacheKey || '',
    ...(tab.schemaApi || tab.id.startsWith('edit:') ? {
      mobileChromeHidden: mobileChromeHidden.value
    } : {})
  }
}

const {
  viewportLayerRef,
  detachedWindows,
  tabTearDragPoint,
  handleTabTearPreview,
  handleTabTearOff,
  focusViewportWindow,
  updateViewportWindow,
  dockViewportWindow,
  closeViewportWindow,
  tileViewportGrid
} = useAdminDetachedViewports({
  tabs,
  activeTabId,
  saveTabsToStorage
})

const currentComponent = computed(() => resolveTabComponent(activeTab.value))
const currentComponentProps = computed(() => resolveTabComponentProps(activeTab.value))
const themeState = getFlowDeskThemeState()
const watermarkMode = computed<'light' | 'dark'>(() =>
  isDarkThemePreset(themeState.value.preset) ? 'dark' : 'light'
)
const watermarkText = computed(() => `${formatWatermarkTime(watermarkNow.value)}&    ${username.value}`)
const watermarkStyle = computed(() => ({
  backgroundImage: `url("${createWatermarkDataUrl(watermarkText.value, watermarkMode.value)}")`
}))
const showWatermark = computed(() => {
  const tab = activeTab.value
  return Boolean(tab && tab.contentType !== 'iframe' && !tab.iframeUrl)
})

watch(isMobileViewport, () => {
  mobileSidebarOpen.value = false
  mobileChromeHidden.value = false
})

watch(activeTabId, () => {
  mobileChromeHidden.value = false
})

watch(pinnedMenuScope, (scope) => {
  void syncPinnedMenusFromServer(scope)
})

const {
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
} = useAdminCommandPalette({
  tabs,
  menus,
  activeTabId,
  activeTab,
  subjectScope: pinnedMenuScope,
  activateTab,
  openTab,
  openThemeWorkshop,
  openToolbox,
  restoreWorkspace: (preset) => {
    const normalized = normalizeStoredTabs(JSON.stringify(preset.tabs))
    if (normalized.length === 0) {
      flowDeskToast.warning(`工作区「${preset.name}」中的菜单已无权访问或已失效`)
      return
    }
    tabs.value = normalized.map((item) => ({
      ...item,
      refreshKey: nextRefreshKey()
    }))
    activeTabId.value = tabs.value.some((t) => t.id === preset.activeTabId)
      ? preset.activeTabId
      : tabs.value[0].id
    saveTabsToStorage()
    flowDeskToast.success(`已恢复工作区「${preset.name}」（${tabs.value.length} 个标签）`)
  }
})

let stopPrewarmObserver: (() => void) | null = null

onMounted(() => {
  setNewAdminMode(true)
  startAdminChunkPrewarm()
  stopPrewarmObserver = observePrewarmTriggers(adminRef.value)
  void syncPinnedMenusFromServer(pinnedMenuScope.value)
  // Notify any other open FlowDesk tabs (or opener window from popup/bridge login) that a valid
  // authenticated session is active so blocked auth-expired dialogs recover immediately.
  if (bootstrap.user?.subjectCacheKey) {
    publishAuthRestored({
      authenticated: true,
      subjectCacheKey: bootstrap.user.subjectCacheKey,
      sessionRevision: bootstrap.user.sessionRevision || ''
    })
    try {
      if (window.opener && !window.opener.closed) {
        window.opener.postMessage({ type: 'flowdesk-auth-restored' }, window.location.origin)
      }
    } catch (_error) {
      // Ignore cross-origin opener access errors.
    }
  }
  window.addEventListener('flowdesk:auth-restored', handleAuthRestored)
  window.addEventListener('keydown', handleGlobalCommandShortcut, true)
  bindNotificationEvents()
  void initializeAdmin()
})

function buildNormalizedMenus(rawMenus?: FlowDeskMenuItem[]): FlowDeskMenuItem[] {
  const baseMenus = rawMenus?.length ? rawMenus.map((m) => ({
    ...m,
    children: Array.isArray(m.children) ? [...m.children] : []
  })) : []
  const sysMenu = baseMenus.find((m) => m.id === 'flowdesk-system' || m.name === '系统配置')
  if (isTechOrAdminUser.value || sysMenu) {
    const devMenuItems: FlowDeskMenuItem[] = [
      {
        id: 'flowdesk.task-center',
        name: '任务中心',
        path: '/flowdesk/task-center',
        contentType: 'custom' as const,
        customPageKey: 'flowdesk.task-center'
      }
    ]
    if (sysMenu) {
      const existingIds = new Set((sysMenu.children || []).map((c) => c.id))
      const appended = devMenuItems.filter((item) => !existingIds.has(item.id))
      if (appended.length > 0) {
        sysMenu.children = [...(sysMenu.children || []), ...appended]
      }
    } else {
      baseMenus.push({
        id: 'flowdesk-system',
        name: '系统配置',
        icon: 'layui-icon-set',
        path: '',
        children: devMenuItems
      })
    }
  }
  return baseMenus
}

async function initializeAdmin() {
  // Restore the menu index before normalizing persisted tabs. Extension tabs
  // use their source menu for permission and metadata resolution.
  menus.value = buildNormalizedMenus(bootstrap.menus)
  loadTabsFromStorage()
  const urlParams = new URLSearchParams(window.location.search)
  const docDeepLinkId = Number(urlParams.get('doc') || 0)
  const exportDeepLinkId = Number(urlParams.get('export_id') || 0)
  if (docDeepLinkId > 0) {
    try {
      sessionStorage.setItem('__fd_doc_deeplink', JSON.stringify({
        id: docDeepLinkId,
        token: urlParams.get('token') || ''
      }))
    } catch {
      // Ignore storage quota errors.
    }
    openDocCenter()
  } else if (exportDeepLinkId > 0) {
    try {
      sessionStorage.setItem('__fd_export_deeplink', JSON.stringify({
        id: exportDeepLinkId
      }))
    } catch {
      // Ignore storage quota errors.
    }
    openDataExport()
  }
  const restoredShare = (docDeepLinkId > 0 || exportDeepLinkId > 0) ? true : await openInitialShareFromUrl()
  if (!restoredShare) {
    openInitialTabFromUrl()
    openInitialTabFromBootstrap()
  }
  revealSidebarMenuForTab(activeTabId.value)
  cleanAdminAddressBar()
  document.addEventListener('click', hideContextMenu)
  watermarkTimer = window.setInterval(() => {
    if (document.hidden) return
    watermarkNow.value = new Date()
  }, 60000)
  startNotificationPolling(30000)
  if (bootstrap.portalMeta?.mustChangePassword) {
    openChangePasswordDialog(true)
  }
}

onUnmounted(() => {
  stopPrewarmObserver?.()
  stopPrewarmObserver = null
  authRestoreSequence += 1
  authRestoreAbortController?.abort()
  authRestoreAbortController = null
  window.removeEventListener('flowdesk:auth-restored', handleAuthRestored)
  window.removeEventListener('keydown', handleGlobalCommandShortcut, true)
  unbindNotificationEvents()
  document.removeEventListener('click', hideContextMenu)
  stopNotificationPolling()
  if (watermarkTimer) {
    window.clearInterval(watermarkTimer)
  }
})

async function handleAuthRestored(event: Event) {
  const requestSequence = ++authRestoreSequence
  authRestoreAbortController?.abort()
  const abortController = new AbortController()
  authRestoreAbortController = abortController
  const restored = (event as CustomEvent<{ subjectCacheKey?: string; sessionRevision?: string }>).detail || {}
  const prevSubject = bootstrap.user?.subjectCacheKey || ''
  let refreshedBootstrap: typeof bootstrap | null = null

  try {
    refreshedBootstrap = await reloadFlowDeskBootstrap('', abortController.signal)
    if (requestSequence !== authRestoreSequence) {
      return
    }
  } catch (_error) {
    if (requestSequence !== authRestoreSequence || abortController.signal.aborted) {
      return
    }
  } finally {
    if (authRestoreAbortController === abortController) {
      authRestoreAbortController = null
    }
  }

  const nextSubject = refreshedBootstrap?.user?.subjectCacheKey || restored.subjectCacheKey || prevSubject
  const accountSwitched = Boolean(prevSubject && nextSubject && prevSubject !== nextSubject)

  if (refreshedBootstrap) {
    Object.keys(bootstrap).forEach((key) => delete (bootstrap as Record<string, unknown>)[key])
    Object.assign(bootstrap, refreshedBootstrap)
    window.__FLOWDESK_BOOTSTRAP__ = bootstrap
    menus.value = buildNormalizedMenus(bootstrap.menus)
  } else {
    bootstrap.user = {
      ...(bootstrap.user || {}),
      subjectCacheKey: nextSubject,
      sessionRevision: restored.sessionRevision || bootstrap.user?.sessionRevision || ''
    }
    window.__FLOWDESK_BOOTSTRAP__ = bootstrap
  }

  // Only reset tabs/windows when the user switched to a DIFFERENT account (or no tabs exist).
  // For same-account session recovery, keep open tabs, detached windows, and unsaved edits intact!
  if (accountSwitched || tabs.value.length === 0) {
    tabs.value = []
    detachedWindows.value = []
    activeTabId.value = ''
    await nextTick()
    loadTabsFromStorage()
    openInitialTabFromUrl()
    openInitialTabFromBootstrap()
    revealSidebarMenuForTab(activeTabId.value)
  }
}

function openMenuInNewWindow(menu: FlowDeskMenuItem) {
  window.open(buildAdminTabUrl(menu), '_blank')
}

function openTab(
  menu: FlowDeskMenuItem,
  resetFilters = true,
  initialFilters?: Record<string, unknown>
) {
  const contentType = menu.contentType || (menu.iframeUrl ? 'iframe' : 'schema')
  const existing = tabs.value.find((tab) => tab.id === menu.id)
  const nextFilters = initialFilters ? { ...initialFilters } : {}
  if (existing) {
    if (resetFilters || initialFilters) {
      existing.filters = nextFilters
      existing.refreshMode = initialFilters ? 'search' : 'schema'
      existing.refreshKey = nextRefreshKey()
      if (contentType === 'schema') {
        existing.renderKey = nextRefreshKey()
        existing.bootstrapSchema = undefined
      }
    }
    existing.schemaApi = menu.schemaApi
    existing.contentType = contentType
    existing.iframeUrl = menu.iframeUrl
    existing.customPageKey = menu.customPageKey
    if (!resetFilters && !initialFilters) {
      existing.bootstrapSchema = bootstrapSchema(menu.id)
    }
    activeTabId.value = existing.id
  } else {
    tabs.value.push({
      id: menu.id,
      name: menu.name,
      path: menu.path,
      schemaApi: menu.schemaApi,
      contentType,
      iframeUrl: menu.iframeUrl,
      customPageKey: menu.customPageKey,
      bootstrapSchema: bootstrapSchema(menu.id),
      kind: 'menu',
      filters: nextFilters,
      refreshKey: nextRefreshKey(),
      renderKey: 0,
      refreshMode: 'schema'
    })
    activeTabId.value = menu.id
  }
  saveTabsToStorage()
  if (isMobileViewport.value) {
    mobileSidebarOpen.value = false
  }
}

function activateTab(tabId: string) {
  revealSidebarMenuForTab(tabId)
  if (activeTabId.value === tabId) {
    const tab = tabs.value.find((item) => item.id === tabId)
    if (tab) {
      tab.refreshMode = 'search'
      tab.refreshKey = nextRefreshKey()
      saveTabsToStorage()
    }
    return
  }
  activeTabId.value = tabId
  saveTabsToStorage()
}

function revealSidebarMenuForTab(tabId: string) {
  const menuId = sidebarMenuIdForTab(tabId)
  if (menuId) {
    sidebarRef.value?.clearMenuKeyword()
    openSubmenus.value = findMenuPathById(menus.value, menuId)
    void nextTick(() => {
      adminRef.value
        ?.querySelector<HTMLElement>('.fd-sidebar__item.active')
        ?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
    })
  }
}

function sidebarMenuIdForTab(tabId: string): string {
  const tab = tabs.value.find((item) => item.id === tabId)
  if (!tab) {
    return ''
  }
  const isEditTab = tab.kind === 'edit' || tab.id.startsWith('edit:')
  const isFormExtTab = tab.id.startsWith('formExt:')
  if (!isEditTab && !isFormExtTab) {
    return findMenuById(tab.id, menus.value) ? tab.id : ''
  }
  const sourceTabId = typeof tab.filters?.sourceTabId === 'string' ? tab.filters.sourceTabId : ''
  if (sourceTabId && findMenuById(sourceTabId, menus.value)) {
    return sourceTabId
  }
  const targetMenuId = tab.id.split(':')[1] || ''
  return targetMenuId && findMenuById(targetMenuId, menus.value) ? targetMenuId : ''
}

function closeTab(tabId: string) {
  const index = tabs.value.findIndex((tab) => tab.id === tabId)
  if (index < 0) {
    return
  }

  tabs.value.splice(index, 1)
  if (activeTabId.value === tabId) {
    activeTabId.value = tabs.value[Math.min(index, tabs.value.length - 1)]?.id || ''
  }
  saveTabsToStorage()
}

function reorderTabs(fromIndex: number, toIndex: number) {
  if (fromIndex === toIndex || fromIndex < 0 || toIndex < 0) {
    return
  }
  const [tab] = tabs.value.splice(fromIndex, 1)
  if (tab) {
    tabs.value.splice(toIndex, 0, tab)
    saveTabsToStorage()
  }
}

function toggleSubmenu(menuId: string) {
  if (openSubmenus.value.includes(menuId)) {
    openSubmenus.value = openSubmenus.value.filter((id) => id !== menuId && !isMenuDescendant(menuId, id, menus.value))
    return
  }
  openSubmenus.value = findMenuPathById(menus.value, menuId)
}

function toggleSidebar() {
  if (isMobileViewport.value) {
    mobileChromeHidden.value = false
    mobileSidebarOpen.value = !mobileSidebarOpen.value
    return
  }
  sidebarCollapsed.value = !sidebarCollapsed.value
}

function setMobileChromeHidden(hidden: boolean) {
  mobileChromeHidden.value = isMobileViewport.value && hidden
}

function handleUserCommand(command: string) {
  if (command === 'profile') {
    themeSwitcherRef.value?.open()
    return
  }
  if (command === 'theme-workshop') {
    openThemeWorkshop()
    return
  }
  if (command === 'classic') {
    setNewAdminMode(false)
    window.location.href = bootstrap.user?.legacyUrl || '/?flowdesk_old=1'
    return
  }
  if (command === 'password') {
    if (bootstrap.portalMeta?.changePasswordApi) {
      openChangePasswordDialog(false)
      return
    }
    if (bootstrap.user?.changePasswordUrl) {
      window.location.href = bootstrap.user.changePasswordUrl
      return
    }
  }
  if (command === 'logout') {
    void performLogout()
    return
  }
  flowDeskMessage.info(`点击了：${command}`)
}

async function performLogout() {
  const logoutApi = bootstrap.portalMeta?.logoutApi
  if (logoutApi) {
    try {
      const res = await requestJson<{ loginUrl?: string }>(logoutApi, {
        method: 'POST',
        body: {}
      })
      window.location.assign(res?.loginUrl || bootstrap.auth?.loginUrl || '/deckcore/auth/login')
      return
    } catch (_error) {
      window.location.assign(bootstrap.auth?.loginUrl || '/deckcore/auth/login')
      return
    }
  }
  if (bootstrap.user?.logoutUrl) {
    window.location.href = bootstrap.user.logoutUrl
    return
  }
  window.location.assign(bootstrap.auth?.loginUrl || '/deckcore/auth/login')
}

function findAnyTab(tabId: string): FlowDeskTabItem | undefined {
  return tabs.value.find((item) => item.id === tabId)
    || detachedWindows.value.find((w) => w.tab.id === tabId)?.tab
}

function updateFilters(tabId: string, filters: Record<string, unknown>) {
  const tab = findAnyTab(tabId)
  if (tab) {
    tab.filters = filters
    saveTabsToStorage()
  }
}

function refreshCustomTab(tabId: string) {
  const tab = findAnyTab(tabId)
  if (!tab) {
    return
  }
  tab.refreshMode = 'search'
  tab.refreshKey = nextRefreshKey()
  tab.renderKey = nextRefreshKey()
  saveTabsToStorage()
}

function openEditTab(payload: {
  sourceTabId?: string
  title: string
  formKey: string
  rowKey: string
  row: Record<string, unknown>
}) {
  const sourceTabId = payload.sourceTabId || activeTabId.value
  const tabId = `edit:${sourceTabId}:${payload.formKey}:${payload.rowKey}`
  const sourceTab = findAnyTab(sourceTabId)
  const existing = findAnyTab(tabId)
  if (existing) {
    existing.name = payload.title
    existing.filters = {
      __fd_edit_form_key: payload.formKey,
      __fd_edit_row_key: payload.rowKey,
      __fd_edit_row: payload.row,
      sourceTabId
    }
    existing.schemaApi = sourceTab?.schemaApi
    existing.bootstrapSchema = sourceTab?.bootstrapSchema
    existing.refreshMode = 'search'
    existing.refreshKey = nextRefreshKey()
    activeTabId.value = tabId
    saveTabsToStorage()
    return
  }

  const sourceIndex = tabs.value.findIndex((tab) => tab.id === sourceTabId)
  const nextTab: FlowDeskTabItem = {
    id: tabId,
    name: payload.title,
    path: `/edit/${payload.formKey}/${payload.rowKey}`,
    schemaApi: sourceTab?.schemaApi,
    bootstrapSchema: sourceTab?.bootstrapSchema,
    kind: 'edit',
    filters: {
      __fd_edit_form_key: payload.formKey,
      __fd_edit_row_key: payload.rowKey,
      __fd_edit_row: payload.row,
      sourceTabId
    },
    refreshKey: nextRefreshKey(),
    refreshMode: 'search'
  }
  tabs.value.splice(sourceIndex >= 0 ? sourceIndex + 1 : tabs.value.length, 0, nextTab)
  activeTabId.value = tabId
  saveTabsToStorage()
}

function openFormExtTab(payload: {
  sourceTabId?: string
  title: string
  schemaApi: string
}) {
  const sourceTabId = payload.sourceTabId || activeTabId.value
  const tabId = `formExt:${sourceTabId}`
  const existing = tabs.value.find((tab) => tab.id === tabId)
  const tab: FlowDeskTabItem = existing || {
    id: tabId,
    name: payload.title,
    path: '/form-ext',
    schemaApi: payload.schemaApi,
    contentType: 'schema',
    filters: { sourceTabId },
    refreshKey: nextRefreshKey(),
    renderKey: 0,
    refreshMode: 'schema',
    kind: 'menu'
  }
  tab.filters = { ...(tab.filters || {}), sourceTabId }
  tab.name = payload.title
  tab.schemaApi = payload.schemaApi
  tab.refreshMode = 'schema'
  tab.refreshKey = nextRefreshKey()
  tab.renderKey = nextRefreshKey()
  tab.bootstrapSchema = undefined
  const sourceIndex = tabs.value.findIndex((tab) => tab.id === sourceTabId)
  if (!existing) {
    tabs.value.splice(sourceIndex >= 0 ? sourceIndex + 1 : tabs.value.length, 0, tab)
  }
  activeTabId.value = tab.id
  saveTabsToStorage()
}

function openSchemaTab(payload: {
  sourceTabId?: string
  tabId: string
  title?: string
  filters?: Record<string, unknown>
  replaceFilters?: boolean
  autoSearch?: boolean
}) {
  const menu = findMenuById(payload.tabId, menus.value)
  if (!menu || hasChildren(menu)) {
    flowDeskMessage.warning('目标功能不存在')
    return
  }
  openTab(menu, false)
  const targetTab = tabs.value.find((tab) => tab.id === menu.id)
  if (!targetTab) {
    return
  }
  const targetFilters = isRecord(payload.filters) ? payload.filters : {}
  if (payload.replaceFilters === true) {
    targetTab.filters = { ...targetFilters }
  } else if (Object.keys(targetFilters).length > 0) {
    targetTab.filters = { ...targetTab.filters, ...targetFilters }
  }
  if (payload.autoSearch === true) {
    targetTab.refreshMode = 'search'
    targetTab.refreshKey = nextRefreshKey()
  }
  saveTabsToStorage()
}

function openSchemaFormTab(payload: {
  sourceTabId?: string
  tabId: string
  title: string
  formKey: string
  rowKey: string
  row: Record<string, unknown>
}) {
  const menu = findMenuById(payload.tabId, menus.value)
  if (!menu || hasChildren(menu)) {
    flowDeskMessage.warning('目标表单不存在')
    return
  }

  const rowKey = payload.rowKey || String(Date.now())
  const tabId = `edit:${menu.id}:${payload.formKey}:${rowKey}`
  const existing = tabs.value.find((tab) => tab.id === tabId)
  const filters = {
    __fd_edit_form_key: payload.formKey,
    __fd_edit_row_key: rowKey,
    __fd_edit_row: payload.row,
    sourceTabId: payload.sourceTabId || activeTabId.value
  }
  if (existing) {
    existing.name = payload.title
    existing.filters = filters
    existing.schemaApi = menu.schemaApi
    existing.bootstrapSchema = bootstrapSchema(menu.id)
    existing.refreshMode = 'search'
    existing.refreshKey = nextRefreshKey()
    activeTabId.value = tabId
    saveTabsToStorage()
    return
  }

  const sourceIndex = tabs.value.findIndex((tab) => tab.id === (payload.sourceTabId || activeTabId.value))
  const nextTab: FlowDeskTabItem = {
    id: tabId,
    name: payload.title,
    path: `/edit/${menu.id}/${payload.formKey}/${rowKey}`,
    schemaApi: menu.schemaApi,
    bootstrapSchema: bootstrapSchema(menu.id),
    kind: 'edit',
    filters,
    refreshKey: nextRefreshKey(),
    refreshMode: 'search'
  }
  tabs.value.splice(sourceIndex >= 0 ? sourceIndex + 1 : tabs.value.length, 0, nextTab)
  activeTabId.value = tabId
  saveTabsToStorage()
}

function saveTabsToStorage(syncUrl = true) {
  savePageSessionTabs(sessionStorage, bootstrap.user?.subjectCacheKey || '', tabs.value, activeTabId.value)
  if (syncUrl) {
    syncActiveMenuTabToUrl()
  }
}

function syncActiveMenuTabToUrl() {
  const tab = activeTab.value
  if (!tab || tab.kind !== 'menu') {
    return
  }
  const nextUrl = adminShellUrl()
  if (nextUrl === window.location.href) {
    return
  }
  window.history.replaceState(window.history.state, '', nextUrl)
}

function loadTabsFromStorage() {
  const stored = loadPageSessionTabs(sessionStorage, bootstrap.user?.subjectCacheKey || '')
  const savedActiveTab = migrateLegacyTabId(stored.activeTabId)
  tabs.value = normalizeStoredTabs(JSON.stringify(stored.tabs))
  if (savedActiveTab && tabs.value.some((tab) => tab.id === savedActiveTab)) {
    activeTabId.value = savedActiveTab
  } else {
    activeTabId.value = ''
  }
  saveTabsToStorage(false)
}

function normalizeStoredTabs(savedTabs: string | null): FlowDeskTabItem[] {
  return normalizeStoredTabsList(savedTabs, menus.value, bootstrapSchema, nextRefreshKey)
    .filter((tab) => tab.contentType !== 'custom' || !tab.customPageKey || hasCustomPage(tab.customPageKey))
}

function nextRefreshKey() {
  refreshSeed = Math.max(Date.now(), refreshSeed + 1)
  return refreshSeed
}

function bootstrapSchema(tabId: string) {
  return bootstrap.schemas?.[tabId]
}

const RESERVED_DEEP_LINK_PARAMS = new Set([
  'tab',
  'share',
  'fd_share',
  'doc',
  'export_id',
  'token',
  'ticket',
  'sso_ticket',
  'returnUrl',
  'redirect',
  'flowdesk_old'
])

/** Extract menu search filters carried in Feishu / shared deep-link query strings. */
function extractDeepLinkFilters(searchParams: URLSearchParams): Record<string, unknown> {
  const filters: Record<string, unknown> = {}
  const rawJsonFilters = searchParams.get('filters')
  if (rawJsonFilters) {
    try {
      const parsed = JSON.parse(rawJsonFilters)
      if (isRecord(parsed)) {
        Object.assign(filters, parsed)
      }
    } catch {
      // Ignore malformed JSON filters parameter and fall back to individual query keys.
    }
  }
  const seenKeys = new Set<string>()
  searchParams.forEach((_val, key) => {
    if (seenKeys.has(key) || key === 'filters' || RESERVED_DEEP_LINK_PARAMS.has(key)) {
      return
    }
    seenKeys.add(key)
    const values = searchParams.getAll(key).filter((item) => item !== '')
    if (values.length > 1) {
      filters[key] = values
    } else if (values.length === 1) {
      filters[key] = values[0]
    }
  })
  return filters
}

function openInitialTabFromUrl() {
  const currentUrl = new URL(window.location.href)
  const urlFilters = extractDeepLinkFilters(currentUrl.searchParams)
  const hasUrlFilters = Object.keys(urlFilters).length > 0
  const tabId = migrateLegacyTabId(currentUrl.searchParams.get('tab') || '')
  if (!tabId) {
    const menu = findMenuByPath(currentRoutePath(), menus.value)
      || findMenuByPath(currentUrl.pathname, menus.value)
    if (menu && !hasChildren(menu)) {
      openTab(menu, false, hasUrlFilters ? urlFilters : undefined)
    }
    return
  }
  const menu = findMenuById(tabId, menus.value)
  if (menu && !hasChildren(menu)) {
    openTab(menu, false, hasUrlFilters ? urlFilters : undefined)
  }
}

function openInitialTabFromBootstrap() {
  if (activeTabId.value) {
    return
  }
  const tabId = migrateLegacyTabId(bootstrap.activeTabId || '')
  if (!tabId) {
    return
  }
  const menu = findMenuById(tabId, menus.value)
  if (menu && !hasChildren(menu)) {
    openTab(menu, false)
  }
}

async function openInitialShareFromUrl() {
  const currentUrl = new URL(window.location.href)
  const token = currentUrl.searchParams.get('share') || currentUrl.searchParams.get('fd_share') || ''
  if (!token) {
    return false
  }

  try {
    const share = await requestJson<{
      tabId?: string
      route?: string
      filters?: Record<string, unknown>
    }>('/api/flowdesk/admin/shareSearch', {
      params: { token }
    })
    const tabId = migrateLegacyTabId(share.tabId || '')
    const menu = (tabId ? findMenuById(tabId, menus.value) : null)
      || (share.route ? findMenuByPath(share.route, menus.value) : null)
    if (!menu || hasChildren(menu)) {
      flowDeskMessage.warning('分享目标功能不存在')
      return false
    }
    openTab(menu, false)
    const tab = tabs.value.find((item) => item.id === menu.id)
    if (tab) {
      tab.filters = isRecord(share.filters) ? share.filters : {}
      tab.refreshMode = 'search'
      tab.refreshKey = nextRefreshKey()
      activeTabId.value = tab.id
      saveTabsToStorage(false)
    }
    return true
  } catch (error) {
    if (!isAuthExpiredError(error)) {
      flowDeskMessage.error(flowDeskErrorMessage(error, '分享链接已失效'))
    }
    return false
  }
}

function buildAdminTabUrl(target: string | FlowDeskMenuItem | FlowDeskTabItem) {
  return buildAdminTabUrlForTarget(target, menus.value, tabs.value, findMenuById)
}

function buildShareUrl(tab: FlowDeskTabItem, token: string) {
  const url = new URL(buildAdminTabUrl(tab))
  url.searchParams.set('share', token)
  return url.toString()
}

function defaultOpenSubmenus() {
  return []
}

function isMenuDescendant(parentId: string, childId: string, menuItems: FlowDeskMenuItem[]) {
  const parent = findMenuById(parentId, menuItems)
  if (!parent) {
    return false
  }
  return Boolean(findMenuById(childId, parent.children || []))
}

/** Resolve resource actions within granted menus, preferring exact AUC identities over aliases. */
function findMenuById(menuId: string, menuItems: FlowDeskMenuItem[]): FlowDeskMenuItem | null {
  function find(items: FlowDeskMenuItem[], field: 'id' | 'resourceMenuId'): FlowDeskMenuItem | null {
    for (const menu of items) {
      if (menu[field] === menuId) {
        return menu
      }
      const child = find(menu.children || [], field)
      if (child) {
        return child
      }
    }
    return null
  }
  return find(menuItems, 'id') || find(menuItems, 'resourceMenuId')
}
</script>

<style scoped src="./DeckCoreAdminLayout.css"></style>
