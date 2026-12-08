<script setup lang="ts">
/**
 * DeckCore Standalone Unified Workspace Portal (`mount({ el: '#app', portal: true })`).
 * Top-level launchpad independent of any backend's admin sidebar:
 * Login -> Portal (/portal) -> Enter Hub (/deckcore) or any authorized Spoke (SSO).
 * Includes favorite backend pinning, personal center (bound accounts, per-backend role tags
 * & granular permissions), password change/reset, Feishu dry-run sync, and live theme switching.
 */
import { computed, onMounted, ref } from 'vue'
import {
  ArrowRight,
  CheckCircle2,
  Compass,
  Gamepad2,
  GitFork,
  KeyRound,
  Layers,
  Lock,
  LogOut,
  Pin,
  PinOff,
  RefreshCw,
  Search,
  Server,
  ShieldCheck,
  Sparkles,
  UserCheck,
  Users,
  X
} from 'lucide-vue-next'
import { requestJson } from '../../services/http'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import { startAdminChunkPrewarm } from '../../services/chunkPrewarmer'
import {
  getFlowDeskThemeState,
  selectFlowDeskPreset,
  type FlowDeskThemePreset
} from '../../theme/themeRuntime'
import DeckCoreThemeSwitcher from '../layout/DeckCoreThemeSwitcher.vue'
import DeckCoreVisualFxLayer from '../layout/DeckCoreVisualFxLayer.vue'
import DeckCoreChangePasswordDialog from '../auth/DeckCoreChangePasswordDialog.vue'
import './DeckCorePortalApp.css'

defineOptions({ name: 'DeckCorePortalApp' })

interface PortalMenuPermission {
  menu_id: string
  menu_name: string
  capabilities: string[]
}

interface PortalPermissionGroup {
  group: string
  menus: PortalMenuPermission[]
}

interface PortalAppItem {
  node_key: string
  node_name: string
  description?: string
  base_url?: string
  health_label?: string
  health_tag?: string
  role_keys?: string[]
  role_names?: string[]
  extra_grants?: string[]
  extra_denies?: string[]
  expires_at?: number | null
  pending_count?: number
  menu_count?: number
  launch_url?: string
  is_hub?: boolean
  permission_groups?: PortalPermissionGroup[]
}

interface PortalIdentityBinding {
  provider: string
  label: string
  bound: boolean
  subject?: string
  hint?: string
}

interface PortalUserInfo {
  username?: string
  nickname?: string
  email?: string
  status?: number
  last_login_at?: string
  external_provider?: string
  external_subject?: string
  must_change_password?: boolean
  bindings?: PortalIdentityBinding[]
}

interface PortalPayload {
  user?: PortalUserInfo
  apps?: PortalAppItem[]
  canAccessHubAdmin?: boolean
}

interface DirectoryDiffItem {
  username: string
  nickname?: string
  dept?: string
  department?: string
  roles?: string[]
  mapped_roles?: string[]
  reason?: string
}

interface FeishuPreviewResponse {
  toAdd?: DirectoryDiffItem[]
  toUpdate?: DirectoryDiffItem[]
  toDisable?: DirectoryDiffItem[]
}

const QUICK_THEMES: ReadonlyArray<{ preset: FlowDeskThemePreset; label: string; dot: string }> = [
  { preset: 'slate-pro', label: '青瓷亮', dot: '#0f766e' },
  { preset: 'warm-ivory', label: '暖象牙', dot: '#b45309' },
  { preset: 'graphite-night', label: '石墨暗', dot: '#38bdf8' },
  { preset: 'midnight-indigo', label: '深空靛', dot: '#818cf8' }
]

const CAPABILITY_BADGE: Record<string, { label: string; cls: string }> = {
  read: { label: '只读', cls: 'is-read' },
  write: { label: '写入', cls: 'is-write' },
  export: { label: '导出', cls: 'is-export' },
  sensitive: { label: '敏感', cls: 'is-sensitive' }
}

const themeState = getFlowDeskThemeState()

const activeView = ref<'apps' | 'profile'>('apps')
const loading = ref(true)
const errorText = ref('')
const portal = ref<PortalPayload>({})
const searchQuery = ref('')
const pinnedKeys = ref<string[]>([])
const expandedProfileNodes = ref<Record<string, boolean>>({})

// Modals
const changePwdOpen = ref(false)
const changePwdForced = ref(false)
const resetModalOpen = ref(false)
const resetChannel = ref<'feishu' | 'email' | 'totp'>('feishu')
const resetStep = ref<'request' | 'confirm'>('request')
const resetToken = ref('')
const resetOtp = ref('')
const resetDemoOtpHint = ref('')
const resetNewPassword = ref('')
const resetStatusMsg = ref('')
const resetSubmitting = ref(false)

// Feishu dry-run modal
const feishuModalOpen = ref(false)
const feishuLoading = ref(false)
const feishuSyncing = ref(false)
const feishuDiff = ref<FeishuPreviewResponse | null>(null)
const selectedFeishuUsers = ref<string[]>([])

const username = computed(() => portal.value.user?.username || '')
const displayName = computed(() => portal.value.user?.nickname || username.value || '工作台成员')
const userInitial = computed(() => displayName.value.trim().slice(0, 1).toUpperCase() || 'D')
const canManageHub = computed(() => portal.value.canAccessHubAdmin === true)
const allApps = computed(() => portal.value.apps || [])

const pinStorageKey = computed(() => `deckcore.portal.pins.${username.value || 'default'}`)

function loadPinnedKeys() {
  if (typeof window === 'undefined') return
  try {
    const raw = window.localStorage.getItem(pinStorageKey.value)
    const parsed = raw ? JSON.parse(raw) : []
    pinnedKeys.value = Array.isArray(parsed) ? parsed.map(String) : []
  } catch {
    pinnedKeys.value = []
  }
}

function savePinnedKeys() {
  if (typeof window === 'undefined') return
  try {
    window.localStorage.setItem(pinStorageKey.value, JSON.stringify(pinnedKeys.value))
  } catch {
    // Ignore storage quota errors.
  }
}

function isPinned(nodeKey: string): boolean {
  return pinnedKeys.value.includes(nodeKey)
}

function togglePin(nodeKey: string) {
  if (isPinned(nodeKey)) {
    pinnedKeys.value = pinnedKeys.value.filter((k) => k !== nodeKey)
    flowDeskMessage.info('已取消置顶')
  } else {
    pinnedKeys.value = [nodeKey, ...pinnedKeys.value]
    flowDeskMessage.success('已置顶到常用后台')
  }
  savePinnedKeys()
}

const filteredApps = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return allApps.value
  return allApps.value.filter((app) =>
    app.node_name.toLowerCase().includes(q)
    || app.node_key.toLowerCase().includes(q)
    || (app.description || '').toLowerCase().includes(q)
    || (app.role_names || []).some((r) => r.toLowerCase().includes(q))
  )
})

const pinnedApps = computed(() => {
  const map = new Map(filteredApps.value.map((a) => [a.node_key, a]))
  return pinnedKeys.value.map((k) => map.get(k)).filter((x): x is PortalAppItem => Boolean(x))
})

const regularApps = computed(() => {
  const pinSet = new Set(pinnedKeys.value)
  return filteredApps.value.filter((a) => !pinSet.has(a.node_key))
})

const totalRolesCount = computed(() => {
  const set = new Set<string>()
  for (const app of allApps.value) {
    for (const r of app.role_names || []) {
      set.add(`${app.node_key}:${r}`)
    }
  }
  return set.size
})

const totalMenusCount = computed(() =>
  allApps.value.reduce((sum, a) => sum + Number(a.menu_count || 0), 0)
)

const identityBindings = computed<PortalIdentityBinding[]>(() => {
  if (portal.value.user?.bindings?.length) {
    return portal.value.user.bindings
  }
  const extProvider = portal.value.user?.external_provider || ''
  const extSub = portal.value.user?.external_subject || ''
  return [
    { provider: 'local', label: '本地账号密码', bound: true, subject: username.value || '-', hint: '支持图形/滑块人机校验登录' },
    { provider: 'feishu', label: '飞书 SSO', bound: extProvider === 'feishu', subject: extProvider === 'feishu' ? extSub : '', hint: '企业飞书扫码与客户端免登' },
    { provider: 'wecom', label: '企业微信', bound: extProvider === 'wecom', subject: extProvider === 'wecom' ? extSub : '', hint: '企微组织架构联合身份' },
    { provider: 'dingtalk', label: '钉钉 SSO', bound: extProvider === 'dingtalk', subject: extProvider === 'dingtalk' ? extSub : '', hint: '钉钉企业组织认证' },
    { provider: 'oidc', label: 'OIDC / 统一 IdP', bound: extProvider === 'oidc', subject: extProvider === 'oidc' ? extSub : '', hint: '标准 OpenID Connect 身份源' }
  ]
})

function iconForApp(nodeKey: string) {
  if (nodeKey === 'control-hub') return Layers
  if (nodeKey.includes('ua')) return Compass
  if (nodeKey.includes('liveops') || nodeKey.includes('game')) return Gamepad2
  return Server
}

function accentForApp(nodeKey: string) {
  if (nodeKey === 'control-hub') return 'hub'
  if (nodeKey.includes('ua')) return 'ua'
  if (nodeKey.includes('liveops') || nodeKey.includes('game')) return 'liveops'
  return 'default'
}

function switchQuickTheme(preset: FlowDeskThemePreset) {
  selectFlowDeskPreset(preset)
}

function toggleProfileNode(nodeKey: string) {
  expandedProfileNodes.value = {
    ...expandedProfileNodes.value,
    [nodeKey]: !expandedProfileNodes.value[nodeKey]
  }
}

function formatExpiry(ts?: number | null): string {
  if (!ts) return ''
  try {
    return new Date(ts * 1000).toLocaleString('zh-CN')
  } catch {
    return String(ts)
  }
}

async function loadPortal() {
  loading.value = true
  errorText.value = ''
  try {
    const res = await requestJson<PortalPayload>('/api/hub/portal/apps')
    portal.value = res || {}
    loadPinnedKeys()
    const nextExpanded: Record<string, boolean> = {}
    for (const app of res?.apps || []) {
      nextExpanded[app.node_key] = expandedProfileNodes.value[app.node_key] ?? true
    }
    expandedProfileNodes.value = nextExpanded
    if (res?.user?.must_change_password) {
      changePwdForced.value = true
      changePwdOpen.value = true
    }
  } catch (err) {
    errorText.value = err instanceof Error ? err.message : '加载统一中控台失败'
  } finally {
    loading.value = false
  }
}

function enterApp(app: PortalAppItem) {
  const target = app.launch_url || (app.node_key === 'control-hub' ? '/deckcore' : app.base_url)
  if (!target) {
    flowDeskMessage.warning('该后台尚未配置访问入口')
    return
  }
  window.open(target, '_blank', 'noopener')
}

function openHubShortcut(tabId: string) {
  window.open(`/deckcore?tab=${encodeURIComponent(tabId)}`, '_blank', 'noopener')
}

async function handleLogout() {
  try {
    const res = await requestJson<{ loginUrl?: string }>('/api/deckcore/auth/logout', {
      method: 'POST',
      body: {}
    })
    window.location.assign(res?.loginUrl || '/deckcore/auth/login')
  } catch {
    window.location.assign('/deckcore/auth/login')
  }
}

function openChangePasswordModal() {
  changePwdForced.value = false
  changePwdOpen.value = true
}

function openSelfResetModal() {
  resetModalOpen.value = true
  resetStep.value = 'request'
  resetChannel.value = portal.value.user?.external_provider === 'feishu' ? 'feishu' : 'email'
  resetToken.value = ''
  resetOtp.value = ''
  resetDemoOtpHint.value = ''
  resetNewPassword.value = ''
  resetStatusMsg.value = ''
}

async function submitResetRequest() {
  resetSubmitting.value = true
  resetStatusMsg.value = ''
  try {
    const res = await requestJson<{ requestId?: string; demoOtp?: string; message?: string }>(
      '/api/deckcore/auth/reset/request',
      {
        method: 'POST',
        body: { username: username.value, channel: resetChannel.value }
      }
    )
    resetToken.value = res.requestId || ''
    resetDemoOtpHint.value = res.demoOtp || ''
    resetStatusMsg.value = res.message || '验证码已发送，请在 10 分钟内完成重置'
    resetStep.value = 'confirm'
  } catch (err) {
    resetStatusMsg.value = err instanceof Error ? err.message : '发送重置验证码失败'
  } finally {
    resetSubmitting.value = false
  }
}

async function submitResetConfirm() {
  if (!resetNewPassword.value || resetNewPassword.value.length < 8) {
    resetStatusMsg.value = '新密码须不少于 8 位并包含字母与数字'
    return
  }
  resetSubmitting.value = true
  resetStatusMsg.value = ''
  try {
    await requestJson('/api/deckcore/auth/reset/confirm', {
      method: 'POST',
      body: {
        username: username.value,
        requestId: resetToken.value,
        token: resetToken.value,
        otp: resetOtp.value.trim(),
        newPassword: resetNewPassword.value
      }
    })
    flowDeskMessage.success('密码重置成功，请使用新密码重新登录')
    resetModalOpen.value = false
    window.location.assign('/deckcore/auth/login')
  } catch (err) {
    resetStatusMsg.value = err instanceof Error ? err.message : '验证码无效或已过期'
  } finally {
    resetSubmitting.value = false
  }
}

async function openFeishuPreview() {
  feishuModalOpen.value = true
  feishuLoading.value = true
  feishuDiff.value = null
  selectedFeishuUsers.value = []
  try {
    const res = await requestJson<FeishuPreviewResponse>('/api/hub/directory/feishu/preview', {
      method: 'POST',
      body: {}
    })
    feishuDiff.value = res || {}
    selectedFeishuUsers.value = [
      ...(res?.toAdd || []).map((i) => i.username),
      ...(res?.toUpdate || []).map((i) => i.username),
      ...(res?.toDisable || []).map((i) => i.username)
    ]
  } catch (err) {
    flowDeskMessage.error(err instanceof Error ? err.message : '拉取飞书通讯录预览失败')
    feishuModalOpen.value = false
  } finally {
    feishuLoading.value = false
  }
}

function toggleFeishuUser(uname: string) {
  if (selectedFeishuUsers.value.includes(uname)) {
    selectedFeishuUsers.value = selectedFeishuUsers.value.filter((x) => x !== uname)
  } else {
    selectedFeishuUsers.value = [...selectedFeishuUsers.value, uname]
  }
}

async function confirmFeishuSync() {
  if (!selectedFeishuUsers.value.length) {
    flowDeskMessage.warning('请至少勾选一个待同步成员')
    return
  }
  feishuSyncing.value = true
  try {
    await requestJson('/api/hub/directory/feishu/sync', {
      method: 'POST',
      body: { selected: selectedFeishuUsers.value }
    })
    flowDeskMessage.success('飞书通讯录同步完成，已写入审计日志')
    feishuModalOpen.value = false
    await loadPortal()
  } catch (err) {
    flowDeskMessage.error(err instanceof Error ? err.message : '执行飞书通讯录同步失败')
  } finally {
    feishuSyncing.value = false
  }
}

onMounted(() => {
  void loadPortal()
  startAdminChunkPrewarm()
})
</script>

<template>
  <div class="dc-portal-app">
    <DeckCoreVisualFxLayer />
    <div class="dc-portal-app__grid-bg" aria-hidden="true"></div>
    <div class="dc-portal-app__orb dc-portal-app__orb--a" aria-hidden="true"></div>
    <div class="dc-portal-app__orb dc-portal-app__orb--b" aria-hidden="true"></div>

    <!-- Standalone Top Navigation Chrome -->
    <header class="dc-portal-app__topbar">
      <div class="dc-portal-app__topbar-inner">
        <div class="dc-portal-app__brand">
          <div class="dc-portal-app__monogram" aria-hidden="true">
            <svg viewBox="0 0 28 28" width="18" height="18" fill="none">
              <path d="M4 5.5h20v4.5H4zM7 12.5h14v4.5H7zM4 19.5h20V23H4z" fill="currentColor" />
            </svg>
          </div>
          <div class="dc-portal-app__brand-text">
            <strong>磐台 DeckCore · 统一中控台</strong>
            <span>WORKSPACE LAUNCHPAD & IDENTITY CENTER</span>
          </div>
        </div>

        <nav class="dc-portal-app__nav" aria-label="中控台视图切换">
          <button
            type="button"
            class="dc-portal-app__nav-btn"
            :class="{ 'is-active': activeView === 'apps' }"
            @click="activeView = 'apps'"
          >
            <Layers :size="14" />
            <span>应用工作台</span>
          </button>
          <button
            type="button"
            class="dc-portal-app__nav-btn"
            :class="{ 'is-active': activeView === 'profile' }"
            @click="activeView = 'profile'"
          >
            <UserCheck :size="14" />
            <span>个人中心与权限</span>
          </button>
        </nav>

        <div class="dc-portal-app__tools">
          <div class="dc-portal-app__quick-themes" role="group" aria-label="快捷主题">
            <button
              v-for="item in QUICK_THEMES"
              :key="item.preset"
              type="button"
              class="dc-portal-app__theme-pill"
              :class="{ 'is-active': themeState.preset === item.preset }"
              @click="switchQuickTheme(item.preset)"
            >
              <span class="dc-portal-app__theme-dot" :style="{ background: item.dot }"></span>
              <span>{{ item.label }}</span>
            </button>
          </div>
          <DeckCoreThemeSwitcher />
          <button
            type="button"
            class="dc-portal-app__icon-pill"
            title="修改登录密码"
            @click="openChangePasswordModal"
          >
            <KeyRound :size="13" />
            <span>修改密码</span>
          </button>
          <button
            type="button"
            class="dc-portal-app__user-pill"
            title="查看个人中心与各后台权限"
            @click="activeView = 'profile'"
          >
            <span class="dc-portal-app__avatar-sm">{{ userInitial }}</span>
            <span>{{ displayName }}</span>
          </button>
          <button
            type="button"
            class="dc-portal-app__logout-btn"
            title="退出登录"
            @click="handleLogout"
          >
            <LogOut :size="14" />
          </button>
        </div>
      </div>
    </header>

    <!-- Main Standalone Content Container -->
    <main class="dc-portal-app__main">
      <!-- Error Banner -->
      <div v-if="errorText" class="dc-portal-app__error" role="alert">
        <span>{{ errorText }}</span>
        <button type="button" class="dc-portal-app__btn" @click="loadPortal">重试</button>
      </div>

      <!-- VIEW 1: WORKSPACE APPS LAUNCHPAD -->
      <template v-else-if="activeView === 'apps'">
        <section class="dc-portal-app__hero">
          <div class="dc-portal-app__hero-copy">
            <div class="dc-portal-app__eyebrow">
              <Sparkles :size="13" />
              <span>统一身份联邦已就绪 · 选择要进入的业务或管理后台</span>
            </div>
            <h1>你好，{{ displayName }}</h1>
            <p>
              当前账号已授权 <strong>{{ allApps.length }}</strong> 个后台系统、<strong>{{ totalRolesCount }}</strong> 项角色身份与
              <strong>{{ totalMenusCount }}</strong> 个功能菜单；可将高频后台置顶以便一键直达。
            </p>
          </div>

          <div class="dc-portal-app__hero-controls">
            <div class="dc-portal-app__search">
              <Search :size="14" />
              <input
                v-model="searchQuery"
                type="text"
                placeholder="搜索后台名称、标识或角色..."
              />
            </div>
            <div class="dc-portal-app__hero-btns">
              <button
                v-if="canManageHub"
                type="button"
                class="dc-portal-app__btn dc-portal-app__btn--primary"
                @click="openHubShortcut('hub-permission-mindmap')"
              >
                <GitFork :size="14" />
                <span>权限思维导图</span>
              </button>
              <button
                v-if="canManageHub"
                type="button"
                class="dc-portal-app__btn"
                @click="openFeishuPreview"
              >
                <Users :size="14" />
                <span>飞书通讯录同步</span>
              </button>
              <button type="button" class="dc-portal-app__btn" :disabled="loading" @click="loadPortal">
                <RefreshCw :size="14" :class="{ 'is-spin': loading }" />
                <span>刷新</span>
              </button>
            </div>
          </div>
        </section>

        <!-- Pinned Favorite Backends -->
        <section v-if="pinnedApps.length" class="dc-portal-app__section">
          <div class="dc-portal-app__section-head">
            <h2><Pin :size="15" /> 常用置顶（{{ pinnedApps.length }}）</h2>
            <span>点击卡片直接进入 · 点击图钉取消置顶</span>
          </div>
          <div class="dc-portal-app__grid">
            <article
              v-for="app in pinnedApps"
              :key="`pin:${app.node_key}`"
              role="button"
              tabindex="0"
              class="dc-portal-app__card is-pinned"
              :class="`is-${accentForApp(app.node_key)}`"
              @click="enterApp(app)"
              @keydown.enter.self.prevent="enterApp(app)"
              @keydown.space.self.prevent="enterApp(app)"
            >
              <div class="dc-portal-app__card-icon">
                <component :is="iconForApp(app.node_key)" :size="22" />
              </div>
              <div class="dc-portal-app__card-body">
                <h3>{{ app.node_name }}</h3>
                <div class="dc-portal-app__card-roles">
                  <span v-for="role in (app.role_names || []).slice(0, 3)" :key="role" class="dc-portal-app__role-tag">
                    <ShieldCheck :size="11" />
                    <span>{{ role }}</span>
                  </span>
                </div>
              </div>
              <button
                type="button"
                class="dc-portal-app__pin-btn is-pinned"
                title="取消置顶"
                aria-label="取消置顶"
                @click.stop="togglePin(app.node_key)"
              >
                <PinOff :size="13" />
              </button>
            </article>
          </div>
        </section>

        <!-- All Other Authorized Backends -->
        <section class="dc-portal-app__section">
          <div class="dc-portal-app__section-head">
            <h2>{{ pinnedApps.length ? '其他后台' : '全部已授权后台' }}（{{ regularApps.length }}）</h2>
            <span>点击卡片直接进入 · 点击右上角图钉可置顶常用后台</span>
          </div>

          <div v-if="loading && !allApps.length" class="dc-portal-app__grid">
            <div v-for="i in 3" :key="i" class="dc-portal-app__card dc-portal-app__card--skeleton"></div>
          </div>

          <div v-else-if="!regularApps.length && !pinnedApps.length" class="dc-portal-app__empty">
            未找到匹配的应用后台
          </div>

          <div v-else class="dc-portal-app__grid">
            <article
              v-for="app in regularApps"
              :key="app.node_key"
              role="button"
              tabindex="0"
              class="dc-portal-app__card"
              :class="`is-${accentForApp(app.node_key)}`"
              @click="enterApp(app)"
              @keydown.enter.self.prevent="enterApp(app)"
              @keydown.space.self.prevent="enterApp(app)"
            >
              <div class="dc-portal-app__card-icon">
                <component :is="iconForApp(app.node_key)" :size="22" />
              </div>
              <div class="dc-portal-app__card-body">
                <h3>{{ app.node_name }}</h3>
                <div class="dc-portal-app__card-roles">
                  <span v-for="role in (app.role_names || []).slice(0, 3)" :key="role" class="dc-portal-app__role-tag">
                    <ShieldCheck :size="11" />
                    <span>{{ role }}</span>
                  </span>
                </div>
              </div>
              <button
                type="button"
                class="dc-portal-app__pin-btn"
                title="置顶到常用后台"
                aria-label="置顶到常用后台"
                @click.stop="togglePin(app.node_key)"
              >
                <Pin :size="13" />
              </button>
            </article>
          </div>
        </section>
      </template>

      <!-- VIEW 2: PERSONAL CENTER & PERMISSIONS -->
      <template v-else>
        <section class="dc-portal-app__profile-top">
          <!-- Account Summary & Password Controls -->
          <div class="dc-portal-app__panel">
            <div class="dc-portal-app__panel-head">
              <div class="dc-portal-app__profile-id">
                <span class="dc-portal-app__avatar-lg">{{ userInitial }}</span>
                <div>
                  <h2>{{ displayName }}</h2>
                  <p>{{ username }} · {{ portal.user?.email || '未配置企业邮箱' }}</p>
                </div>
              </div>
              <span class="dc-portal-app__health is-success">
                <span class="dc-portal-app__dot"></span>
                <span>账号正常</span>
              </span>
            </div>

            <div class="dc-portal-app__kv-grid">
              <div>
                <span>当前登录方式</span>
                <strong>统一会话联邦（Fail-Closed）</strong>
              </div>
              <div>
                <span>最近登录时间</span>
                <strong>{{ portal.user?.last_login_at || '本次会话' }}</strong>
              </div>
              <div>
                <span>已授权后台数</span>
                <strong>{{ allApps.length }} 个系统</strong>
              </div>
              <div>
                <span>总有效菜单数</span>
                <strong>{{ totalMenusCount }} 个菜单</strong>
              </div>
            </div>

            <div class="dc-portal-app__panel-actions">
              <button
                type="button"
                class="dc-portal-app__btn dc-portal-app__btn--primary"
                @click="changePwdForced = false; changePwdOpen = true"
              >
                <KeyRound :size="14" />
                <span>修改登录密码</span>
              </button>
              <button type="button" class="dc-portal-app__btn" @click="openSelfResetModal">
                <Lock :size="14" />
                <span>通过绑定凭据重置密码</span>
              </button>
            </div>
          </div>

          <!-- Bound Enterprise Accounts -->
          <div class="dc-portal-app__panel">
            <div class="dc-portal-app__panel-head">
              <div>
                <h3>已绑定身份账号</h3>
                <p>用于统一单点登录与自助找回/重置密码核验</p>
              </div>
            </div>
            <ul class="dc-portal-app__bindings">
              <li v-for="item in identityBindings" :key="item.provider">
                <div>
                  <strong>{{ item.label }}</strong>
                  <span>{{ item.bound ? (item.subject || item.hint) : item.hint }}</span>
                </div>
                <span class="dc-portal-app__bind-pill" :class="{ 'is-bound': item.bound }">
                  <CheckCircle2 v-if="item.bound" :size="12" />
                  <span>{{ item.bound ? '已绑定' : '未绑定' }}</span>
                </span>
              </li>
            </ul>
          </div>
        </section>

        <!-- Per-Backend Role Tags & Granular Permissions -->
        <section class="dc-portal-app__section">
          <div class="dc-portal-app__section-head">
            <h2>各后台角色标签与实际生效权限</h2>
            <span>按拒绝优先（Deny-First）实时计算你当前在每个后台拥有的菜单与读写导出权限</span>
          </div>

          <div class="dc-portal-app__perm-list">
            <article v-for="app in allApps" :key="`perm:${app.node_key}`" class="dc-portal-app__perm-card">
              <header class="dc-portal-app__perm-head" @click="toggleProfileNode(app.node_key)">
                <div class="dc-portal-app__perm-left">
                  <div class="dc-portal-app__card-icon">
                    <component :is="iconForApp(app.node_key)" :size="18" />
                  </div>
                  <div>
                    <div class="dc-portal-app__perm-title-row">
                      <h3>{{ app.node_name }}</h3>
                      <span class="dc-portal-app__card-key">{{ app.node_key }}</span>
                    </div>
                    <div class="dc-portal-app__card-roles">
                      <span v-for="role in (app.role_names || [])" :key="role" class="dc-portal-app__role-tag">
                        <ShieldCheck :size="11" />
                        <span>{{ role }}</span>
                      </span>
                      <span v-if="app.expires_at" class="dc-portal-app__expiry-tag">
                        临时加权到期：{{ formatExpiry(app.expires_at) }}
                      </span>
                    </div>
                  </div>
                </div>
                <div class="dc-portal-app__perm-right">
                  <span class="dc-portal-app__menu-count">{{ app.menu_count || 0 }} 个已授权菜单</span>
                  <button type="button" class="dc-portal-app__launch" @click.stop="enterApp(app)">
                    <span>进入后台</span>
                    <ArrowRight :size="13" />
                  </button>
                </div>
              </header>

              <div v-if="expandedProfileNodes[app.node_key]" class="dc-portal-app__perm-body">
                <div v-if="app.extra_denies?.length" class="dc-portal-app__deny-banner">
                  <strong>显式拒绝（Deny-First 覆盖）：</strong>
                  <span>{{ app.extra_denies.join(' · ') }}</span>
                </div>

                <div v-if="!app.permission_groups?.length" class="dc-portal-app__empty-sm">
                  暂无细粒度菜单能力目录（请先在总控探活拉取目录）
                </div>

                <div v-else class="dc-portal-app__perm-groups">
                  <div v-for="grp in app.permission_groups" :key="grp.group" class="dc-portal-app__perm-group">
                    <h4>{{ grp.group }}</h4>
                    <ul>
                      <li v-for="menu in grp.menus" :key="menu.menu_id">
                        <span class="dc-portal-app__perm-menu-name">{{ menu.menu_name }}</span>
                        <div class="dc-portal-app__cap-pills">
                          <span
                            v-for="cap in menu.capabilities"
                            :key="cap"
                            class="dc-portal-app__cap-pill"
                            :class="CAPABILITY_BADGE[cap]?.cls || 'is-read'"
                          >
                            {{ CAPABILITY_BADGE[cap]?.label || cap }}
                          </span>
                        </div>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>
            </article>
          </div>
        </section>
      </template>
    </main>

    <!-- Change Password Modal -->
    <DeckCoreChangePasswordDialog
      v-model:visible="changePwdOpen"
      api="/api/deckcore/auth/change-password"
      :username="username"
      :forced="changePwdForced"
      @changed="changePwdForced = false"
    />

    <!-- Self-Service Reset Password Modal -->
    <div
      v-if="resetModalOpen"
      class="dc-portal-app__modal-mask"
      role="dialog"
      aria-modal="true"
      @click.self="resetModalOpen = false"
    >
      <div class="dc-portal-app__modal">
        <header class="dc-portal-app__modal-head">
          <div>
            <h3>通过绑定凭据重置密码</h3>
            <p>向已绑定渠道下发 6 位一次性验证码，完成后自动轮换会话凭据</p>
          </div>
          <button type="button" class="dc-portal-app__modal-close" @click="resetModalOpen = false">
            <X :size="16" />
          </button>
        </header>
        <div class="dc-portal-app__modal-body">
          <div v-if="resetStatusMsg" class="dc-portal-app__notice">
            {{ resetStatusMsg }}
            <strong v-if="resetDemoOtpHint">（演示验证码：{{ resetDemoOtpHint }}）</strong>
          </div>
          <template v-if="resetStep === 'request'">
            <label class="dc-portal-app__field">
              <span>选择验证渠道</span>
              <select v-model="resetChannel" class="dc-portal-app__input">
                <option value="feishu">已绑定飞书安全通知</option>
                <option value="email">已绑定企业邮箱</option>
                <option value="totp">动态口令 TOTP</option>
              </select>
            </label>
          </template>
          <template v-else>
            <label class="dc-portal-app__field">
              <span>6 位验证码</span>
              <input v-model="resetOtp" type="text" class="dc-portal-app__input" placeholder="请输入 6 位验证码" />
            </label>
            <label class="dc-portal-app__field">
              <span>新密码</span>
              <input v-model="resetNewPassword" type="password" class="dc-portal-app__input" placeholder="至少 8 位，需含字母和数字" />
            </label>
          </template>
        </div>
        <footer class="dc-portal-app__modal-foot">
          <button type="button" class="dc-portal-app__btn" @click="resetModalOpen = false">取消</button>
          <button
            v-if="resetStep === 'request'"
            type="button"
            class="dc-portal-app__btn dc-portal-app__btn--primary"
            :disabled="resetSubmitting"
            @click="submitResetRequest"
          >
            {{ resetSubmitting ? '发送中...' : '发送验证码' }}
          </button>
          <button
            v-else
            type="button"
            class="dc-portal-app__btn dc-portal-app__btn--primary"
            :disabled="resetSubmitting"
            @click="submitResetConfirm"
          >
            {{ resetSubmitting ? '提交中...' : '确认重置密码' }}
          </button>
        </footer>
      </div>
    </div>

    <!-- Feishu Dry-Run Sync Modal -->
    <div
      v-if="feishuModalOpen"
      class="dc-portal-app__modal-mask"
      role="dialog"
      aria-modal="true"
      @click.self="feishuModalOpen = false"
    >
      <div class="dc-portal-app__modal">
        <header class="dc-portal-app__modal-head">
          <div>
            <h3>飞书组织架构同步预览（Dry-Run）</h3>
            <p>勾选确认后再写入全局目录并自动吊销离职成员会话</p>
          </div>
          <button type="button" class="dc-portal-app__modal-close" @click="feishuModalOpen = false">
            <X :size="16" />
          </button>
        </header>
        <div v-if="feishuLoading" class="dc-portal-app__modal-loading">正在拉取组织差异...</div>
        <div v-else-if="feishuDiff" class="dc-portal-app__modal-body">
          <div class="dc-portal-app__diff-group">
            <h4>新增入职账号（{{ feishuDiff.toAdd?.length || 0 }}）</h4>
            <p v-if="!feishuDiff.toAdd?.length" class="dc-portal-app__diff-empty">无新增成员</p>
            <ul v-else class="dc-portal-app__diff-list">
              <li v-for="item in feishuDiff.toAdd" :key="item.username">
                <input type="checkbox" :checked="selectedFeishuUsers.includes(item.username)" @change="toggleFeishuUser(item.username)" />
                <strong>{{ item.nickname || item.username }}</strong>
                <span>{{ item.username }} · {{ item.dept || '默认部门' }}</span>
              </li>
            </ul>
          </div>
          <div class="dc-portal-app__diff-group">
            <h4>资料更新（{{ feishuDiff.toUpdate?.length || 0 }}）</h4>
            <p v-if="!feishuDiff.toUpdate?.length" class="dc-portal-app__diff-empty">无变更</p>
            <ul v-else class="dc-portal-app__diff-list">
              <li v-for="item in feishuDiff.toUpdate" :key="item.username">
                <input type="checkbox" :checked="selectedFeishuUsers.includes(item.username)" @change="toggleFeishuUser(item.username)" />
                <strong>{{ item.nickname || item.username }}</strong>
                <span>{{ item.dept || '属性更新' }}</span>
              </li>
            </ul>
          </div>
          <div class="dc-portal-app__diff-group is-danger">
            <h4>离职停用并吊销会话（{{ feishuDiff.toDisable?.length || 0 }}）</h4>
            <p v-if="!feishuDiff.toDisable?.length" class="dc-portal-app__diff-empty">无待停用账号</p>
            <ul v-else class="dc-portal-app__diff-list">
              <li v-for="item in feishuDiff.toDisable" :key="item.username">
                <input type="checkbox" :checked="selectedFeishuUsers.includes(item.username)" @change="toggleFeishuUser(item.username)" />
                <strong>{{ item.nickname || item.username }}</strong>
                <span>{{ item.reason || '已离职' }}</span>
              </li>
            </ul>
          </div>
        </div>
        <footer class="dc-portal-app__modal-foot">
          <button type="button" class="dc-portal-app__btn" @click="feishuModalOpen = false">取消</button>
          <button
            type="button"
            class="dc-portal-app__btn dc-portal-app__btn--primary"
            :disabled="feishuLoading || feishuSyncing"
            @click="confirmFeishuSync"
          >
            {{ feishuSyncing ? '同步中...' : '确认执行同步' }}
          </button>
        </footer>
      </div>
    </div>
  </div>
</template>
