<script setup lang="ts">
/**
 * DeckCore Enterprise Login Stage (`mount({ el: '#app', login: true })`).
 * Fully reactive to all 12 DeckCore light/dark themes, brand colors, and visual FX layers.
 * Supports dual graphic/slider SVG captcha, federated SSO (Hub / Feishu / WeCom / OIDC),
 * demo role presets, dual-track password recovery, and forced password rotation.
 */
import { computed, onMounted, ref } from 'vue'
import {
  ArrowRight,
  CheckCircle2,
  Eye,
  EyeOff,
  Fingerprint,
  KeyRound,
  Lock,
  RefreshCw,
  ShieldCheck,
  SlidersHorizontal,
  Sparkles,
  User,
  X
} from 'lucide-vue-next'
import { requestJson } from '../../services/http'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import {
  getFlowDeskThemeState,
  isDarkThemePreset,
  selectFlowDeskPreset,
  type FlowDeskThemePreset
} from '../../theme/themeRuntime'
import DeckCoreThemeSwitcher from '../layout/DeckCoreThemeSwitcher.vue'
import DeckCoreVisualFxLayer from '../layout/DeckCoreVisualFxLayer.vue'
import DeckCoreChangePasswordDialog from './DeckCoreChangePasswordDialog.vue'
import './DeckCoreLoginApp.css'

defineOptions({ name: 'DeckCoreLoginApp' })

interface SsoProviderConfig {
  key: string
  label: string
  description?: string
  url?: string
  mode?: 'redirect' | 'demo'
}

interface DemoAccountConfig {
  username: string
  password: string
  label: string
  role?: string
  badge?: string
}

interface DeckCoreLoginConfig {
  title?: string
  subtitle?: string
  brandName?: string
  nodeKey?: string
  returnUrl?: string
  captchaApi?: string
  captchaMode?: 'graphic' | 'slider'
  captchaRequired?: boolean
  loginApi?: string
  ssoDemoApi?: string
  resetRequestApi?: string
  resetConfirmApi?: string
  changePasswordApi?: string
  hubLoginUrl?: string
  ssoProviders?: Array<SsoProviderConfig | string>
  demoAccounts?: DemoAccountConfig[]
}

interface CaptchaPayload {
  challengeId: string
  mode: 'graphic' | 'slider'
  svg: string
  pieceSvg?: string
  width?: number
  height?: number
  targetY?: number
  pieceWidth?: number
  pieceBoxSize?: number
  pieceOffsetX?: number
  pieceOffsetY?: number
  tolerance?: number
  minDurationMs?: number
}

interface LoginResponse {
  authenticated?: boolean
  redirectUrl?: string
  redirect?: string
  mustChangePassword?: boolean
  user?: {
    username?: string
    nickname?: string
  }
}

declare global {
  interface Window {
    __DECKCORE_LOGIN_CONFIG__?: DeckCoreLoginConfig
  }
}

const SSO_META: Record<string, { label: string; description: string; color: string }> = {
  hub_sso: { label: '通过统一总控 SSO 登录', description: '跳转磐台总控中心签发短效单次免密票据', color: 'var(--fd-primary)' },
  hub: { label: '通过统一总控 SSO 登录', description: '跳转磐台总控中心签发短效单次免密票据', color: 'var(--fd-primary)' },
  feishu: { label: '飞书扫码', description: '企业飞书 OAuth 2.0 扫码认证与组织绑定', color: '#00d6b9' },
  feishu_in_app: { label: '飞书客户端', description: '飞书桌面端 / 移动端 JSAPI 内嵌免密登录', color: '#3370ff' },
  wecom: { label: '企业微信', description: '企业微信工作台扫码与成员单点认证', color: '#2b7de9' },
  dingtalk: { label: '钉钉 SSO', description: '钉钉企业组织架构 OAuth 单点认证', color: '#0089ff' },
  oidc: { label: 'OIDC / IdP', description: '标准 OpenID Connect（Keycloak / Okta / Authing）', color: '#f59e0b' },
  external: { label: '宿主外接会话', description: '复用企业现有业务系统登录态无缝桥接', color: '#10b981' }
}

const QUICK_THEMES: ReadonlyArray<{ preset: FlowDeskThemePreset; label: string; dot: string }> = [
  { preset: 'slate-pro', label: '青瓷亮', dot: '#0f766e' },
  { preset: 'warm-ivory', label: '暖象牙', dot: '#b45309' },
  { preset: 'graphite-night', label: '石墨暗', dot: '#38bdf8' },
  { preset: 'midnight-indigo', label: '深空靛', dot: '#818cf8' }
]

function readConfig(): DeckCoreLoginConfig {
  if (typeof window === 'undefined') {
    return {}
  }
  return window.__DECKCORE_LOGIN_CONFIG__ || {}
}

const config = ref<DeckCoreLoginConfig>(readConfig())
const themeState = getFlowDeskThemeState()
const isDark = computed(() => isDarkThemePreset(themeState.value.preset))

const pageTitle = computed(() => config.value.title || '磐台 DeckCore · 统一身份工作空间')
const pageSubtitle = computed(
  () => config.value.subtitle || '零信任会话边界 · 防重放双模校验 · 多后台联合单点登录'
)
const captchaApi = computed(() => config.value.captchaApi || '/api/deckcore/auth/captcha')
const loginApi = computed(() => config.value.loginApi || '/api/deckcore/auth/login')
const ssoDemoApi = computed(() => config.value.ssoDemoApi || '/api/deckcore/auth/sso-demo-login')
const resetRequestApi = computed(() => config.value.resetRequestApi || '/api/deckcore/auth/reset/request')
const resetConfirmApi = computed(() => config.value.resetConfirmApi || '/api/deckcore/auth/reset/confirm')
const changePasswordApi = computed(() => config.value.changePasswordApi || '/api/deckcore/auth/change-password')

const ssoProviders = computed<SsoProviderConfig[]>(() => {
  const items: SsoProviderConfig[] = []
  if (config.value.hubLoginUrl) {
    items.push({
      key: 'hub_sso',
      label: SSO_META.hub_sso.label,
      description: SSO_META.hub_sso.description,
      url: config.value.hubLoginUrl,
      mode: 'redirect'
    })
  }
  if (config.value.ssoProviders?.length) {
    for (const raw of config.value.ssoProviders) {
      if (typeof raw === 'string') {
        const meta = SSO_META[raw] || { label: raw.toUpperCase(), description: '企业联合单点登录' }
        items.push({ key: raw, label: meta.label, description: meta.description, mode: 'demo' })
      } else if (raw && typeof raw === 'object') {
        if ((raw.key === 'hub_sso' || raw.key === 'hub' || (config.value.hubLoginUrl && raw.url === config.value.hubLoginUrl))
          && items.some((x) => x.key === 'hub_sso')) {
          continue
        }
        items.push(raw)
      }
    }
    return items
  }
  items.push(
    { key: 'feishu', label: SSO_META.feishu.label, description: SSO_META.feishu.description, mode: 'demo' },
    { key: 'wecom', label: SSO_META.wecom.label, description: SSO_META.wecom.description, mode: 'demo' },
    { key: 'oidc', label: SSO_META.oidc.label, description: SSO_META.oidc.description, mode: 'demo' }
  )
  return items
})

const demoAccounts = computed<DemoAccountConfig[]>(() => config.value.demoAccounts || [])

const username = ref('')
const password = ref('')
const showPassword = ref(false)
const captchaMode = ref<'graphic' | 'slider'>(config.value.captchaMode || 'graphic')
const captchaLoading = ref(false)
const captcha = ref<CaptchaPayload | null>(null)
const graphicAnswer = ref('')
const submitting = ref(false)
const errorText = ref('')

// Slider drag & real-time server verification state
const sliderTrackRef = ref<HTMLElement | null>(null)
const sliderDragging = ref(false)
const sliderOffsetPx = ref(0)
const sliderDurationMs = ref(0)
const sliderStartedAt = ref(0)
const sliderStatus = ref<'idle' | 'verifying' | 'verified' | 'failed'>('idle')
const sliderVerifiedToken = ref('')
const sliderErrorMsg = ref('')
const sliderCanvasWidth = computed(() => captcha.value?.width || 320)
const sliderCanvasHeight = computed(() => captcha.value?.height || 124)
const sliderTargetY = computed(() => captcha.value?.targetY ?? 32)
const sliderPieceWidth = computed(() => captcha.value?.pieceWidth || 44)
const sliderPieceBoxSize = computed(() => captcha.value?.pieceBoxSize || 60)
const sliderPieceOffsetX = computed(() => captcha.value?.pieceOffsetX ?? 4)
const sliderPieceOffsetY = computed(() => captcha.value?.pieceOffsetY ?? 12)
const sliderMaxX = computed(() => Math.max(1, sliderCanvasWidth.value - sliderPieceWidth.value - 8))
const sliderSvgX = computed(() => {
  const track = sliderTrackRef.value
  const trackMax = track ? Math.max(1, track.clientWidth - 42) : sliderMaxX.value
  const ratio = Math.max(0, Math.min(1, sliderOffsetPx.value / trackMax))
  return Math.round(ratio * sliderMaxX.value)
})
const sliderPieceStyle = computed(() => ({
  left: `${((sliderSvgX.value - sliderPieceOffsetX.value) / sliderCanvasWidth.value) * 100}%`,
  top: `${((sliderTargetY.value - sliderPieceOffsetY.value) / sliderCanvasHeight.value) * 100}%`,
  width: `${(sliderPieceBoxSize.value / sliderCanvasWidth.value) * 100}%`,
  height: `${(sliderPieceBoxSize.value / sliderCanvasHeight.value) * 100}%`
}))

// SSO Demo modal
const ssoModalProvider = ref<SsoProviderConfig | null>(null)
const ssoDemoUsername = ref('')
const ssoDemoPassword = ref('')
const ssoCaptchaAnswer = ref('')
const ssoSubmitting = ref(false)

// Dual-track Forgot Password modal
const resetModalOpen = ref(false)
const resetTrack = ref<'self' | 'admin'>('self')
const resetUsername = ref('')
const resetChannel = ref<'email' | 'feishu' | 'totp'>('feishu')
const resetToken = ref('')
const resetOtp = ref('')
const resetDemoOtpHint = ref('')
const resetNewPassword = ref('')
const resetReason = ref('')
const resetStep = ref<'request' | 'confirm' | 'done'>('request')
const resetSubmitting = ref(false)
const resetStatusMsg = ref('')

// Forced Change Password after login
const forcedPwdVisible = ref(false)
const pendingRedirectUrl = ref('/')
const loggedInUsername = ref('')

function switchQuickTheme(preset: FlowDeskThemePreset) {
  selectFlowDeskPreset(preset)
}

async function loadCaptcha(mode: 'graphic' | 'slider' = captchaMode.value) {
  captchaMode.value = mode
  captchaLoading.value = true
  graphicAnswer.value = ''
  sliderOffsetPx.value = 0
  sliderDurationMs.value = 0
  sliderStatus.value = 'idle'
  sliderVerifiedToken.value = ''
  sliderErrorMsg.value = ''
  try {
    const sep = captchaApi.value.includes('?') ? '&' : '?'
    const payload = await requestJson<CaptchaPayload>(`${captchaApi.value}${sep}mode=${mode}`)
    captcha.value = payload
  } catch (err) {
    errorText.value = err instanceof Error ? err.message : '验证码加载失败，请点击刷新'
  } finally {
    captchaLoading.value = false
  }
}

function toggleCaptchaMode(mode: 'graphic' | 'slider') {
  if (captchaMode.value === mode && captcha.value) {
    return
  }
  void loadCaptcha(mode)
}

function onSliderPointerDown(event: PointerEvent) {
  if (captchaLoading.value || !captcha.value || sliderStatus.value === 'verified' || sliderStatus.value === 'verifying') {
    return
  }
  const target = event.currentTarget as HTMLElement | null
  target?.setPointerCapture?.(event.pointerId)
  sliderDragging.value = true
  sliderStatus.value = 'idle'
  sliderErrorMsg.value = ''
  sliderStartedAt.value = performance.now()
  updateSliderPosition(event.clientX)
}

function onSliderPointerMove(event: PointerEvent) {
  if (!sliderDragging.value) {
    return
  }
  updateSliderPosition(event.clientX)
}

async function onSliderPointerUp() {
  if (!sliderDragging.value) {
    return
  }
  sliderDragging.value = false
  if (sliderOffsetPx.value <= 12) {
    sliderOffsetPx.value = 0
    sliderStatus.value = 'idle'
    return
  }
  const duration = Math.max(1, Math.round(performance.now() - sliderStartedAt.value))
  sliderDurationMs.value = duration
  const currentChallengeId = captcha.value?.challengeId || ''
  if (!currentChallengeId) {
    return
  }
  sliderStatus.value = 'verifying'
  sliderErrorMsg.value = ''
  try {
    const verifyUrl = `${captchaApi.value.replace(/\?.*$/, '')}/verify`
    const res = await requestJson<{ verified?: boolean; captchaToken?: string }>(verifyUrl, {
      method: 'POST',
      body: {
        challengeId: currentChallengeId,
        answer: String(sliderSvgX.value),
        captchaAnswer: String(sliderSvgX.value),
        durationMs: duration
      }
    })
    if (res?.verified && res.captchaToken) {
      sliderStatus.value = 'verified'
      sliderVerifiedToken.value = res.captchaToken
      return
    }
    throw new Error('拼图未对齐，请重试')
  } catch (err) {
    sliderStatus.value = 'failed'
    sliderVerifiedToken.value = ''
    sliderErrorMsg.value = err instanceof Error ? err.message : '拼图未对齐，请重新拖动'
    window.setTimeout(() => {
      if (sliderStatus.value === 'failed' && captchaMode.value === 'slider') {
        void loadCaptcha('slider')
      }
    }, 680)
  }
}

function updateSliderPosition(clientX: number) {
  const track = sliderTrackRef.value
  if (!track) {
    return
  }
  const rect = track.getBoundingClientRect()
  const maxOffset = Math.max(1, rect.width - 42)
  const raw = clientX - rect.left - 21
  sliderOffsetPx.value = Math.max(0, Math.min(maxOffset, raw))
}

function pickDemoAccount(account: DemoAccountConfig) {
  username.value = account.username
  password.value = account.password
  errorText.value = ''
  flowDeskMessage.info(`已填入「${account.label}」演示凭据，完成校验后即可登录`)
}

function handleLoginSuccess(res: LoginResponse) {
  const redirect = res.redirectUrl || res.redirect || config.value.returnUrl || '/'
  if (res.mustChangePassword) {
    loggedInUsername.value = res.user?.username || username.value
    pendingRedirectUrl.value = redirect
    forcedPwdVisible.value = true
    return
  }
  window.location.assign(redirect)
}

async function handleLoginSubmit() {
  if (!username.value.trim() || !password.value) {
    errorText.value = '请输入用户名和密码'
    return
  }
  if (config.value.captchaRequired !== false && captcha.value) {
    if (captchaMode.value === 'graphic' && !graphicAnswer.value.trim()) {
      errorText.value = '请输入图形验证码结果'
      return
    }
    if (captchaMode.value === 'slider' && sliderStatus.value !== 'verified') {
      errorText.value = '请拖动滑块对齐缺口并通过验证'
      return
    }
  }
  submitting.value = true
  errorText.value = ''
  try {
    const captchaAnswer = captchaMode.value === 'slider'
      ? String(sliderSvgX.value)
      : graphicAnswer.value.trim()
    const payload = {
      username: username.value.trim(),
      password: password.value,
      challengeId: captcha.value?.challengeId || '',
      captchaId: captcha.value?.challengeId || '',
      captchaToken: captchaMode.value === 'slider' ? sliderVerifiedToken.value : '',
      answer: captchaAnswer,
      captchaAnswer,
      captcha: captchaAnswer,
      captchaMode: captchaMode.value,
      durationMs: captchaMode.value === 'slider' ? sliderDurationMs.value : 0,
      returnUrl: config.value.returnUrl || ''
    }
    const res = await requestJson<LoginResponse>(loginApi.value, {
      method: 'POST',
      body: payload
    })
    handleLoginSuccess(res)
  } catch (err) {
    errorText.value = err instanceof Error ? err.message : '登录失败，请检查账号或验证码'
    await loadCaptcha(captchaMode.value)
  } finally {
    submitting.value = false
  }
}

function handleSsoClick(provider: SsoProviderConfig) {
  if (provider.mode === 'redirect' || (provider.url && provider.mode !== 'demo')) {
    window.location.href = provider.url || '/'
    return
  }
  ssoModalProvider.value = provider
  const firstDemo = demoAccounts.value[0]
  ssoDemoUsername.value = firstDemo?.username || 'admin'
  ssoDemoPassword.value = firstDemo?.password || 'deckcore123'
  ssoCaptchaAnswer.value = ''
  void loadCaptcha('graphic')
}

function handleSsoAccountChange() {
  const matched = demoAccounts.value.find((item) => item.username === ssoDemoUsername.value)
  if (matched?.password) {
    ssoDemoPassword.value = matched.password
  }
}

async function submitSsoDemo() {
  if (!ssoModalProvider.value) {
    return
  }
  if (!ssoCaptchaAnswer.value.trim()) {
    flowDeskMessage.warning('请先输入右侧图形验证码结果')
    return
  }
  ssoSubmitting.value = true
  try {
    const res = await requestJson<LoginResponse>(ssoDemoApi.value, {
      method: 'POST',
      body: {
        provider: ssoModalProvider.value.key,
        username: ssoDemoUsername.value,
        password: ssoDemoPassword.value,
        challengeId: captcha.value?.challengeId || '',
        answer: ssoCaptchaAnswer.value.trim(),
        captchaAnswer: ssoCaptchaAnswer.value.trim(),
        returnUrl: config.value.returnUrl || ''
      }
    })
    ssoModalProvider.value = null
    handleLoginSuccess(res)
  } catch (err) {
    flowDeskMessage.error(err instanceof Error ? err.message : '联合身份登录失败')
    await loadCaptcha('graphic')
    ssoCaptchaAnswer.value = ''
  } finally {
    ssoSubmitting.value = false
  }
}

function openResetModal() {
  resetModalOpen.value = true
  resetTrack.value = 'self'
  resetStep.value = 'request'
  resetUsername.value = username.value.trim()
  resetToken.value = ''
  resetOtp.value = ''
  resetDemoOtpHint.value = ''
  resetNewPassword.value = ''
  resetReason.value = ''
  resetStatusMsg.value = ''
}

async function submitResetRequest() {
  if (!resetUsername.value.trim()) {
    resetStatusMsg.value = '请输入需要找回密码的账号'
    return
  }
  resetSubmitting.value = true
  resetStatusMsg.value = ''
  try {
    const res = await requestJson<{
      requestId?: string
      demoOtp?: string
      message?: string
    }>(resetRequestApi.value, {
      method: 'POST',
      body: {
        username: resetUsername.value.trim(),
        channel: resetTrack.value === 'admin' ? 'admin_approval' : resetChannel.value,
        reason: resetReason.value.trim()
      }
    })
    if (resetTrack.value === 'admin') {
      resetStatusMsg.value = res.message || '已向总控中心提交人工重置申请，请等待管理员签发一次性临时凭据'
      resetStep.value = 'done'
    } else {
      resetToken.value = res.requestId || ''
      resetDemoOtpHint.value = res.demoOtp || ''
      resetStatusMsg.value = res.message || '验证码已发送至绑定凭据，请在 10 分钟内完成重置'
      resetStep.value = 'confirm'
    }
  } catch (err) {
    resetStatusMsg.value = err instanceof Error ? err.message : '发起找回密码失败'
  } finally {
    resetSubmitting.value = false
  }
}

async function submitResetConfirm() {
  if (!resetNewPassword.value || resetNewPassword.value.length < 8) {
    resetStatusMsg.value = '新密码须不少于 8 位并包含字母和数字'
    return
  }
  resetSubmitting.value = true
  resetStatusMsg.value = ''
  try {
    await requestJson(resetConfirmApi.value, {
      method: 'POST',
      body: {
        username: resetUsername.value.trim(),
        token: resetToken.value.trim(),
        requestId: resetToken.value.trim(),
        otp: resetOtp.value.trim(),
        newPassword: resetNewPassword.value,
        new_password: resetNewPassword.value
      }
    })
    flowDeskMessage.success('密码已重置，请使用新密码登录')
    username.value = resetUsername.value.trim()
    password.value = ''
    resetModalOpen.value = false
  } catch (err) {
    resetStatusMsg.value = err instanceof Error ? err.message : '校验失败，请确认验证码或链接有效'
  } finally {
    resetSubmitting.value = false
  }
}

function handleForcedPasswordChanged() {
  forcedPwdVisible.value = false
  window.location.assign(pendingRedirectUrl.value || '/')
}

onMounted(() => {
  void loadCaptcha(captchaMode.value)
  if (typeof window !== 'undefined') {
    const params = new URLSearchParams(window.location.search)
    const linkToken = params.get('resetToken') || ''
    const linkUser = params.get('username') || ''
    if (linkToken && linkUser) {
      resetModalOpen.value = true
      resetTrack.value = 'self'
      resetStep.value = 'confirm'
      resetUsername.value = linkUser
      resetToken.value = linkToken
      resetStatusMsg.value = '已识别管理员下发的一次性重置链接，请直接设置新密码'
    }
  }
})
</script>

<template>
  <div class="dc-login" :class="{ 'is-dark': isDark }">
    <DeckCoreVisualFxLayer />
    <div class="dc-login__grid-bg" aria-hidden="true"></div>
    <div class="dc-login__orb dc-login__orb--a" aria-hidden="true"></div>
    <div class="dc-login__orb dc-login__orb--b" aria-hidden="true"></div>

    <!-- Top Floating Architectural Chrome Bar -->
    <header class="dc-login__topbar">
      <div class="dc-login__topbar-left">
        <div class="dc-login__monogram" aria-hidden="true">
          <svg viewBox="0 0 28 28" width="18" height="18" fill="none">
            <path d="M4 5.5h20v4.5H4zM7 12.5h14v4.5H7zM4 19.5h20V23H4z" fill="currentColor" />
          </svg>
        </div>
        <div class="dc-login__brand-meta">
          <span class="dc-login__brand-name">{{ config.brandName || '磐台 DeckCore' }}</span>
          <span class="dc-login__brand-tag">PLINTH LAB · ENTERPRISE SUITE</span>
        </div>
      </div>

      <div class="dc-login__topbar-right">
        <div class="dc-login__quick-themes" role="group" aria-label="快捷主题切换">
          <button
            v-for="item in QUICK_THEMES"
            :key="item.preset"
            type="button"
            class="dc-login__theme-pill"
            :class="{ 'is-active': themeState.preset === item.preset }"
            @click="switchQuickTheme(item.preset)"
          >
            <span class="dc-login__theme-dot" :style="{ background: item.dot }"></span>
            <span>{{ item.label }}</span>
          </button>
        </div>
        <DeckCoreThemeSwitcher />
      </div>
    </header>

    <!-- Main Editorial Asymmetric Stage -->
    <main class="dc-login__stage">
      <section class="dc-login__editorial">
        <div class="dc-login__status-pill">
          <span class="dc-login__pulse"></span>
          <span>Fail-Closed 零信任边界 · 全链路加密审计</span>
        </div>

        <h1 class="dc-login__headline">{{ pageTitle }}</h1>
        <p class="dc-login__lead">{{ pageSubtitle }}</p>

        <!-- Federated Architecture Visual Diagram -->
        <div class="dc-login__topology-card">
          <div class="dc-login__topology-head">
            <span>FEDERATED TOPOLOGY · 联邦单点架构</span>
            <span class="dc-login__topology-badge">HMAC-SHA256</span>
          </div>
          <svg class="dc-login__topology-svg" viewBox="0 0 420 118" fill="none" aria-hidden="true">
            <path class="dc-topo-line" d="M126 59 C174 59, 178 28, 224 28" />
            <path class="dc-topo-line" d="M126 59 C174 59, 178 90, 224 90" />
            <g>
              <rect
                x="8"
                y="33"
                width="118"
                height="52"
                rx="10"
                class="dc-topo-node"
                :class="{ 'dc-topo-node--hub': !config.nodeKey || config.nodeKey === 'control-hub' }"
              />
              <text x="22" y="55" class="dc-topo-title">统一总控 Hub</text>
              <text x="22" y="73" class="dc-topo-sub">SSO · 思维导图 RBAC</text>
            </g>
            <g>
              <rect
                x="224"
                y="6"
                width="188"
                height="44"
                rx="10"
                class="dc-topo-node"
                :class="{ 'dc-topo-node--hub': config.nodeKey === 'suite-ua-publishing' }"
              />
              <text x="238" y="25" class="dc-topo-title">海外买量与发行运营</text>
              <text x="238" y="40" class="dc-topo-sub">UA · ROAS · 归因监控</text>
            </g>
            <g>
              <rect
                x="224"
                y="68"
                width="188"
                height="44"
                rx="10"
                class="dc-topo-node"
                :class="{ 'dc-topo-node--hub': config.nodeKey === 'suite-game-liveops' }"
              />
              <text x="238" y="87" class="dc-topo-title">游戏 GM 与研发运营</text>
              <text x="238" y="102" class="dc-topo-sub">邮件 · CDK · 活动风控</text>
            </g>
          </svg>
          <div class="dc-login__spec-row">
            <span><ShieldCheck :size="13" /> 拒绝优先 RBAC</span>
            <span><Fingerprint :size="13" /> 双模人机防重放</span>
            <span><KeyRound :size="13" /> 多后台单点漫游</span>
          </div>
        </div>

        <!-- Demo Role Quick-Fill Deck -->
        <div v-if="demoAccounts.length" class="dc-login__demo-deck">
          <div class="dc-login__demo-head">
            <Sparkles :size="13" />
            <span>演示环境角色快捷填入（点击填充账号密码）</span>
          </div>
          <div class="dc-login__demo-grid">
            <button
              v-for="account in demoAccounts"
              :key="account.username"
              type="button"
              class="dc-login__demo-card"
              :class="{ 'is-active': username === account.username }"
              @click="pickDemoAccount(account)"
            >
              <span class="dc-login__demo-label">{{ account.label }}</span>
              <span class="dc-login__demo-code">{{ account.username }}</span>
            </button>
          </div>
        </div>
      </section>

      <!-- Elevated Auth Card -->
      <section class="dc-login__card">
        <div class="dc-login__card-accent" aria-hidden="true"></div>
        <header class="dc-login__card-head">
          <h2>安全身份认证</h2>
          <p>验证凭据与人机挑战后进入统一工作空间</p>
        </header>

        <div v-if="errorText" class="dc-login__error" role="alert">
          {{ errorText }}
        </div>

        <form class="dc-login__form" @submit.prevent="handleLoginSubmit">
          <div class="dc-login__field">
            <label for="dc-login-username">企业账号</label>
            <div class="dc-login__input-box">
              <User :size="15" class="dc-login__input-icon" />
              <input
                id="dc-login-username"
                v-model="username"
                type="text"
                class="dc-login__input"
                autocomplete="username"
                placeholder="请输入用户名 / 工号"
                required
              />
            </div>
          </div>

          <div class="dc-login__field">
            <div class="dc-login__field-row">
              <label for="dc-login-password">登录密码</label>
              <button type="button" class="dc-login__link" @click="openResetModal">
                忘记密码 / 申请重置
              </button>
            </div>
            <div class="dc-login__input-box">
              <Lock :size="15" class="dc-login__input-icon" />
              <input
                id="dc-login-password"
                v-model="password"
                :type="showPassword ? 'text' : 'password'"
                class="dc-login__input"
                autocomplete="current-password"
                placeholder="请输入登录密码"
                required
              />
              <button
                type="button"
                class="dc-login__eye"
                :aria-label="showPassword ? '隐藏密码' : '显示密码'"
                @click="showPassword = !showPassword"
              >
                <EyeOff v-if="showPassword" :size="15" />
                <Eye v-else :size="15" />
              </button>
            </div>
          </div>

          <!-- Dual Captcha Module -->
          <div v-if="config.captchaRequired !== false" class="dc-login__captcha">
            <div class="dc-login__captcha-head">
              <div class="dc-login__captcha-tabs" role="tablist">
                <button
                  type="button"
                  role="tab"
                  class="dc-login__captcha-tab"
                  :class="{ 'is-active': captchaMode === 'graphic' }"
                  @click="toggleCaptchaMode('graphic')"
                >
                  图形算术
                </button>
                <button
                  type="button"
                  role="tab"
                  class="dc-login__captcha-tab"
                  :class="{ 'is-active': captchaMode === 'slider' }"
                  @click="toggleCaptchaMode('slider')"
                >
                  <SlidersHorizontal :size="12" />
                  <span>滑块拼图</span>
                </button>
              </div>
              <div class="dc-login__captcha-right">
                <span v-if="captchaMode === 'slider' && sliderStatus === 'verified'" class="dc-login__slider-ready">
                  <CheckCircle2 :size="12" />
                  <span>验证通过</span>
                </span>
                <span v-else-if="captchaMode === 'slider' && sliderStatus === 'failed'" class="dc-login__slider-fail">
                  {{ sliderErrorMsg || '未对齐，请重试' }}
                </span>
                <button
                  type="button"
                  class="dc-login__refresh-btn"
                  :disabled="captchaLoading"
                  @click="loadCaptcha(captchaMode)"
                >
                  <RefreshCw :size="12" :class="{ 'is-spin': captchaLoading }" />
                  <span>刷新</span>
                </button>
              </div>
            </div>

            <div v-if="captchaMode === 'graphic'" class="dc-login__graphic-row">
              <input
                v-model="graphicAnswer"
                type="text"
                class="dc-login__input dc-login__input--plain"
                placeholder="输入计算结果"
                autocomplete="off"
                required
              />
              <div
                class="dc-login__svg-box"
                title="点击更换验证码"
                @click="loadCaptcha('graphic')"
                v-html="captcha?.svg || ''"
              ></div>
            </div>

            <div v-else class="dc-login__slider-wrap">
              <div
                class="dc-login__slider-stage"
                :class="{ 'is-shake': sliderStatus === 'failed' }"
                :style="{ aspectRatio: `${sliderCanvasWidth} / ${sliderCanvasHeight}` }"
              >
                <div class="dc-login__slider-bg" v-html="captcha?.svg || ''"></div>
                <div
                  v-if="captcha?.pieceSvg"
                  class="dc-login__slider-jigsaw"
                  :class="{ 'is-dragging': sliderDragging }"
                  :style="sliderPieceStyle"
                  v-html="captcha.pieceSvg"
                ></div>
              </div>
              <div
                ref="sliderTrackRef"
                class="dc-login__slider-track"
                :class="{
                  'is-done': sliderStatus === 'verified',
                  'is-failed': sliderStatus === 'failed',
                  'is-dragging': sliderDragging
                }"
              >
                <div
                  class="dc-login__slider-fill"
                  :style="{ width: `${sliderOffsetPx + 21}px` }"
                ></div>
                <span v-if="!sliderDragging && sliderStatus === 'idle'" class="dc-login__slider-hint">
                  按住左侧滑块向右拖动，对齐拼图缺口
                </span>
                <span v-else-if="sliderStatus === 'verifying'" class="dc-login__slider-hint">
                  正在校验拼图位置...
                </span>
                <div
                  class="dc-login__slider-thumb"
                  :class="{
                    'is-done': sliderStatus === 'verified',
                    'is-failed': sliderStatus === 'failed'
                  }"
                  :style="{ transform: `translateX(${sliderOffsetPx}px)` }"
                  @pointerdown="onSliderPointerDown"
                  @pointermove="onSliderPointerMove"
                  @pointerup="onSliderPointerUp"
                  @pointercancel="onSliderPointerUp"
                >
                  <CheckCircle2 v-if="sliderStatus === 'verified'" :size="16" />
                  <X v-else-if="sliderStatus === 'failed'" :size="16" />
                  <RefreshCw v-else-if="sliderStatus === 'verifying'" :size="14" class="is-spin" />
                  <ArrowRight v-else :size="15" />
                </div>
              </div>
            </div>
          </div>

          <button type="submit" class="dc-login__submit" :disabled="submitting">
            <span>{{ submitting ? '验证凭据中...' : '安全登录工作空间' }}</span>
            <ArrowRight :size="15" />
          </button>
        </form>

        <div v-if="ssoProviders.length" class="dc-login__sso">
          <div class="dc-login__divider">
            <span>企业统一身份 / 单点认证</span>
          </div>
          <div class="dc-login__sso-list" :class="{ 'is-grid': ssoProviders.length > 1 }">
            <button
              v-for="provider in ssoProviders"
              :key="provider.key"
              type="button"
              class="dc-login__sso-btn"
              :class="{ 'is-hub': provider.key === 'hub_sso' || provider.key === 'hub' }"
              :title="provider.description || provider.label"
              @click="handleSsoClick(provider)"
            >
              <span class="dc-login__sso-icon" aria-hidden="true">
                <!-- Official Feishu / Lark Multi-Facet Wing Logo -->
                <svg v-if="provider.key === 'feishu' || provider.key === 'feishu_in_app'" viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <path d="M5.4 3.6C4.8 3.2 4 3.6 4 4.3V10.7C4 12.1 4.8 13.4 6 14L13.2 17.8L9.6 10.6L5.4 3.6Z" fill="#00D6B9" />
                  <path d="M9.6 10.6L20.4 7.8C21 7.6 21.4 8.3 21 8.8L13.2 17.8L9.6 10.6Z" fill="#3370FF" />
                  <path d="M5.4 3.6L16.3 6.2C17.2 6.4 17.5 7.5 16.8 8.1L9.6 10.6L5.4 3.6Z" fill="#1456F0" />
                  <path d="M13.2 17.8L10.3 20.5C9.9 20.9 9.2 20.7 9.1 20.1L8.4 15.3L13.2 17.8Z" fill="#00B39B" />
                  <circle v-if="provider.key === 'feishu_in_app'" cx="19" cy="18.5" r="3.4" fill="#3370FF" stroke="#FFFFFF" stroke-width="1.3" />
                </svg>
                <!-- Official WeCom (企业微信) Multi-Color Geometric Emblem -->
                <svg v-else-if="provider.key === 'wecom'" viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <path d="M12.2 3C7.2 3 3.2 6.6 3.2 11C3.2 13.4 4.4 15.6 6.3 17.1L5.4 20.4C5.3 20.8 5.7 21.1 6.1 20.9L9.4 19C10.3 19.2 11.2 19.3 12.2 19.3C17.2 19.3 21.2 15.7 21.2 11.1C21.2 6.6 17.2 3 12.2 3Z" fill="#2B7DE9" />
                  <circle cx="9.1" cy="9.5" r="1.5" fill="#FFFFFF" />
                  <circle cx="15.1" cy="9.5" r="1.5" fill="#73D13D" />
                  <circle cx="9.1" cy="13.7" r="1.5" fill="#FFC53D" />
                  <circle cx="15.1" cy="13.7" r="1.5" fill="#FFFFFF" />
                </svg>
                <!-- Official DingTalk (钉钉) Wing-Bolt Circle Logo -->
                <svg v-else-if="provider.key === 'dingtalk'" viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <rect x="2" y="2" width="20" height="20" rx="6" fill="#0089FF" />
                  <path d="M6.4 7.4C8.9 8.7 13.7 9.9 17.8 9.8C17.3 11.1 16 12.2 14.5 12.5L16.3 13.3L10.3 18.7L11.7 14.2L9.2 13.8C7.7 13.5 6.8 12.1 7.1 10.6L6.4 7.4Z" fill="#FFFFFF" />
                </svg>
                <!-- Official OpenID / OIDC Logo -->
                <svg v-else-if="provider.key === 'oidc'" viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <path d="M12.5 4.2V19.6" stroke="#94A3B8" stroke-width="2.4" stroke-linecap="round" />
                  <path d="M10 10.5C6.8 11.1 4.6 12.8 4.6 14.8C4.6 17.2 7.8 19.1 11.8 19.1" stroke="#F7931E" stroke-width="2.2" stroke-linecap="round" />
                  <path d="M14.8 10.6C17.5 11.1 19.5 12.5 19.8 14.2L17.4 13.4M19.8 14.2L20.4 11.7" stroke="#F7931E" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <!-- External Host Session Bridge (e.g. AUC / CAS / Host Session) -->
                <svg v-else-if="provider.key === 'external'" viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <rect x="2.5" y="4.5" width="8" height="15" rx="2.2" stroke="#10B981" stroke-width="1.9" />
                  <rect x="13.5" y="4.5" width="8" height="15" rx="2.2" stroke="#38BDF8" stroke-width="1.9" />
                  <path d="M8.5 12H15.5" stroke="#10B981" stroke-width="2" stroke-linecap="round" />
                </svg>
                <!-- Control Hub SSO Shield -->
                <svg v-else viewBox="0 0 24 24" width="18" height="18" fill="none">
                  <path d="M12 2.8L19.5 6V11.6C19.5 16.3 16.3 20 12 21.3C7.7 20 4.5 16.3 4.5 11.6V6L12 2.8Z" fill="currentColor" opacity="0.2" stroke="currentColor" stroke-width="1.8" />
                  <path d="M9 12.2L11.1 14.3L15.4 9.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
              </span>
              <span class="dc-login__sso-label">{{ provider.label }}</span>
            </button>
          </div>
          <p
            v-if="ssoProviders.some((p) => p.key === 'hub_sso' || p.key === 'hub')"
            class="dc-login__sso-hint"
          >
            已登录统一总控中心时点击即可免密签票直入本后台；未登录时经总控认证后自动跳回。
          </p>
        </div>
      </section>
    </main>

    <!-- SSO Interactive Demo Modal -->
    <div
      v-if="ssoModalProvider"
      class="dc-login__modal-mask"
      role="dialog"
      aria-modal="true"
      @click.self="ssoModalProvider = null"
    >
      <div class="dc-login__modal">
        <header class="dc-login__modal-head">
          <div>
            <h3>{{ ssoModalProvider.label }} 联合认证</h3>
            <p>{{ ssoModalProvider.description || '生产环境跳转企业 OAuth 授权，演示环境通过受检凭据完成断言' }}</p>
          </div>
          <button type="button" class="dc-login__modal-close" @click="ssoModalProvider = null">
            <X :size="16" />
          </button>
        </header>
        <div class="dc-login__modal-body">
          <div class="dc-login__qr-mock">
            <div class="dc-login__qr-grid"></div>
            <span>模拟扫码授权窗口（已完成组织域校验）</span>
          </div>
          <label class="dc-login__field">
            <span>选择绑定的企业演示身份</span>
            <select v-model="ssoDemoUsername" class="dc-login__select" @change="handleSsoAccountChange">
              <option
                v-for="account in (demoAccounts.length ? demoAccounts : [{ username: 'admin', label: '超级管理员', password: 'deckcore123' }])"
                :key="account.username"
                :value="account.username"
              >
                {{ account.label }} ({{ account.username }})
              </option>
            </select>
          </label>
          <div class="dc-login__graphic-row">
            <input
              v-model="ssoCaptchaAnswer"
              type="text"
              class="dc-login__input dc-login__input--plain"
              placeholder="输入右侧验证码确认授权"
              autocomplete="off"
            />
            <div
              class="dc-login__svg-box"
              title="点击更换验证码"
              @click="loadCaptcha('graphic')"
              v-html="captcha?.svg || ''"
            ></div>
          </div>
        </div>
        <footer class="dc-login__modal-foot">
          <button type="button" class="dc-login__btn-ghost" @click="ssoModalProvider = null">取消</button>
          <button
            type="button"
            class="dc-login__btn-primary"
            :disabled="ssoSubmitting"
            @click="submitSsoDemo"
          >
            {{ ssoSubmitting ? '授权登录中...' : '确认授权并进入' }}
          </button>
        </footer>
      </div>
    </div>

    <!-- Dual-Track Password Recovery Modal -->
    <div
      v-if="resetModalOpen"
      class="dc-login__modal-mask"
      role="dialog"
      aria-modal="true"
      @click.self="resetModalOpen = false"
    >
      <div class="dc-login__modal">
        <header class="dc-login__modal-head">
          <div>
            <h3>双轨密码找回与重置</h3>
            <p>支持已绑定飞书/邮箱/TOTP 自助重置，或提交总控管理员人工签发一次性临时凭据</p>
          </div>
          <button type="button" class="dc-login__modal-close" @click="resetModalOpen = false">
            <X :size="16" />
          </button>
        </header>

        <div class="dc-login__modal-body">
          <div class="dc-login__track-tabs">
            <button
              type="button"
              :class="{ 'is-active': resetTrack === 'self' }"
              @click="resetTrack = 'self'; resetStep = 'request'"
            >
              自助凭据验证码找回
            </button>
            <button
              type="button"
              :class="{ 'is-active': resetTrack === 'admin' }"
              @click="resetTrack = 'admin'; resetStep = 'request'"
            >
              申请总控管理员重置
            </button>
          </div>

          <div v-if="resetStatusMsg" class="dc-login__notice">
            {{ resetStatusMsg }}
            <strong v-if="resetDemoOtpHint">（演示验证码：{{ resetDemoOtpHint }}）</strong>
          </div>

          <label class="dc-login__field">
            <span>账号用户名</span>
            <input
              v-model="resetUsername"
              type="text"
              class="dc-login__input dc-login__input--plain"
              placeholder="例如 admin / ua_lead / liveops_gm"
            />
          </label>

          <template v-if="resetTrack === 'self' && resetStep === 'request'">
            <label class="dc-login__field">
              <span>验证凭据渠道</span>
              <select v-model="resetChannel" class="dc-login__select">
                <option value="feishu">已绑定飞书安全通知</option>
                <option value="email">已绑定企业邮箱</option>
                <option value="totp">动态口令 TOTP</option>
              </select>
            </label>
          </template>

          <template v-else-if="resetTrack === 'self' && resetStep === 'confirm'">
            <label v-if="!resetToken" class="dc-login__field">
              <span>重置凭证 Token</span>
              <input
                v-model="resetToken"
                type="text"
                class="dc-login__input dc-login__input--plain"
                placeholder="重置请求 Token"
              />
            </label>
            <label class="dc-login__field">
              <span>6 位动态验证码（管理员链接重置可留空）</span>
              <input
                v-model="resetOtp"
                type="text"
                class="dc-login__input dc-login__input--plain"
                placeholder="输入收到的 6 位验证码"
              />
            </label>
            <label class="dc-login__field">
              <span>设置新密码</span>
              <input
                v-model="resetNewPassword"
                type="password"
                class="dc-login__input dc-login__input--plain"
                placeholder="至少 8 位，需包含字母与数字"
              />
            </label>
          </template>

          <template v-else-if="resetTrack === 'admin' && resetStep === 'request'">
            <label class="dc-login__field">
              <span>申请说明（写入总控人工重置队列并通知管理员）</span>
              <textarea
                v-model="resetReason"
                rows="3"
                class="dc-login__textarea"
                placeholder="如：更换设备未绑定飞书，申请签发 15 分钟一次性临时凭据"
              ></textarea>
            </label>
          </template>
        </div>

        <footer class="dc-login__modal-foot">
          <button type="button" class="dc-login__btn-ghost" @click="resetModalOpen = false">关闭</button>
          <button
            v-if="resetStep === 'request'"
            type="button"
            class="dc-login__btn-primary"
            :disabled="resetSubmitting"
            @click="submitResetRequest"
          >
            {{ resetSubmitting ? '提交中...' : (resetTrack === 'admin' ? '提交人工重置申请' : '发送验证码') }}
          </button>
          <button
            v-else-if="resetStep === 'confirm'"
            type="button"
            class="dc-login__btn-primary"
            :disabled="resetSubmitting"
            @click="submitResetConfirm"
          >
            {{ resetSubmitting ? '校验中...' : '确认重置密码' }}
          </button>
        </footer>
      </div>
    </div>

    <!-- Forced Password Rotation Dialog -->
    <DeckCoreChangePasswordDialog
      v-model:visible="forcedPwdVisible"
      :api="changePasswordApi"
      :username="loggedInUsername"
      :forced="true"
      reason="检测到临时密码或安全轮换策略生效，请立即设置新密码后进入工作空间。"
      @changed="handleForcedPasswordChanged"
    />
  </div>
</template>
