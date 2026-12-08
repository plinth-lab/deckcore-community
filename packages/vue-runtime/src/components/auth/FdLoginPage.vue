<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, shallowRef, useId, watch } from 'vue'
import { AlertCircle, ArrowRight, Eye, EyeOff, KeyRound, ShieldCheck } from 'lucide-vue-next'
import { FdButton, FdCheckbox, FdInput, FdSpinner, useFlowDeskLocale } from '../../ui'
import {
  attemptFeishuInAppLogin, createOAuthState, isFeishuClient, sanitizeAuthRedirect,
  type FlowDeskAuthPageConfig, type FlowDeskAuthProvider
} from '../../services/feishuAuth'

const props = withDefaults(defineProps<{
  config: FlowDeskAuthPageConfig
  redirect?: string
  initialError?: string
  autoFeishuInApp?: boolean
}>(), { autoFeishuInApp: true })

const emit = defineEmits<{
  success: [payload: { user?: unknown; redirect: string; provider: FlowDeskAuthProvider; mock?: boolean }]
  error: [message: string]
  'navigate-oauth': [url: string]
}>()

const { locale } = useFlowDeskLocale()
const copy = computed(() => locale.value === 'en-US' ? {
  title: 'Welcome back', subtitle: 'Sign in to your workspace', username: 'Username', password: 'Password',
  remember: 'Remember username', show: 'Show password', hide: 'Hide password', login: 'Sign in',
  feishu: 'Continue with Feishu', silent: 'Signing in with Feishu…', other: 'Other sign-in options',
  failed: 'Sign-in failed. Please try again.', required: 'Enter your username and password.',
  unavailable: 'This sign-in provider is not configured.', retry: 'Try again in', seconds: 's',
  secure: 'Your workspace, your identity', demo: 'Demo mode'
} : {
  title: '欢迎回来', subtitle: '登录您的工作空间', username: '账号', password: '密码',
  remember: '记住账号', show: '显示密码', hide: '隐藏密码', login: '登录',
  feishu: '使用飞书登录', silent: '正在通过飞书自动登录…', other: '其他登录方式',
  failed: '登录失败，请重试。', required: '请输入账号和密码。',
  unavailable: '尚未配置此登录方式。', retry: '请稍后重试', seconds: '秒',
  secure: '专属空间，安心连接', demo: '演示模式'
})
const id = useId()
const username = shallowRef('')
const password = shallowRef('')
const showPassword = shallowRef(false)
const rememberUsername = shallowRef<boolean | 'indeterminate'>(false)
const pending = shallowRef(false)
const silentPending = shallowRef(false)
const inlineError = shallowRef(props.initialError ?? '')
const secondsRemaining = shallowRef(0)
const brand = computed(() => props.config.brand ?? {})
const targetRedirect = computed(() => sanitizeAuthRedirect(props.redirect, props.config.defaultRedirect))
const busy = computed(() => pending.value || silentPending.value)
const extensions = computed(() => props.config.providers.filter(
  (provider) => provider === 'auc' || provider === 'wecom' || provider === 'dingtalk' || provider === 'oidc'
))
const providerNames: Partial<Record<FlowDeskAuthProvider, string>> = {
  auc: 'AUC', wecom: '企业微信 / WeCom', dingtalk: '钉钉 / DingTalk', oidc: 'OpenID Connect'
}
const REMEMBER_KEY = 'flowdesk.auth.username'
let countdownTimer: ReturnType<typeof setInterval> | undefined
let requestController: AbortController | undefined
let disposed = false

watch(() => props.initialError, (message) => { inlineError.value = message ?? '' })
watch(rememberUsername, (remember) => {
  if (remember !== true) {
    try { window.localStorage.removeItem(REMEMBER_KEY) } catch { /* Storage may be disabled. */ }
  }
})

function reportError(message: string) {
  inlineError.value = message
  emit('error', message)
}

function startLockout(seconds: number) {
  if (countdownTimer !== undefined) clearInterval(countdownTimer)
  const until = Date.now() + Math.ceil(seconds) * 1000
  const update = () => {
    secondsRemaining.value = Math.max(0, Math.ceil((until - Date.now()) / 1000))
    if (secondsRemaining.value === 0 && countdownTimer !== undefined) {
      clearInterval(countdownTimer)
      countdownTimer = undefined
    }
  }
  update()
  countdownTimer = setInterval(update, 250)
}

function rememberAccount() {
  try {
    if (props.config.enableRememberUsername && rememberUsername.value === true) {
      window.localStorage.setItem(REMEMBER_KEY, username.value.trim())
    } else window.localStorage.removeItem(REMEMBER_KEY)
  } catch { /* Login remains usable when storage is unavailable. */ }
}

async function submitPassword() {
  if (busy.value || secondsRemaining.value > 0 || !props.config.providers.includes('password')) return
  inlineError.value = ''
  if (!username.value.trim() || !password.value) { reportError(copy.value.required); return }
  pending.value = true
  try {
    if (props.config.mockMode === true) {
      rememberAccount()
      emit('success', { user: { username: username.value.trim() }, redirect: targetRedirect.value, provider: 'password', mock: true })
      password.value = ''
      return
    }
    if (!props.config.passwordLoginApi) throw new Error(copy.value.unavailable)
    requestController = new AbortController()
    const response = await fetch(props.config.passwordLoginApi, {
      method: 'POST', credentials: 'same-origin', signal: requestController.signal,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ username: username.value.trim(), password: password.value })
    })
    let payload: unknown
    try { payload = await response.json() } catch { payload = null }
    if (disposed) return
    const body = payload && typeof payload === 'object' ? payload as Record<string, unknown> : {}
    const data = body.data && typeof body.data === 'object' ? body.data as Record<string, unknown> : body
    const header = response.headers.get('Retry-After')
    const headerSeconds = header && !Number.isFinite(Number(header)) ? (Date.parse(header) - Date.now()) / 1000 : Number(header)
    const retry = Number(body.retryAfterSeconds ?? data.retryAfterSeconds ?? headerSeconds)
    if (response.status === 429 || (Number.isFinite(retry) && retry > 0)) {
      startLockout(Number.isFinite(retry) && retry > 0 ? retry : 60)
      throw new Error(typeof body.message === 'string' ? body.message : copy.value.failed)
    }
    if (!response.ok || body.success === false || (body.code !== undefined && body.code !== 0)
      || (body.success !== true && body.code !== 0 && !('user' in data) && !('redirect' in data))) {
      throw new Error(typeof body.message === 'string' ? body.message : copy.value.failed)
    }
    rememberAccount()
    emit('success', { user: data.user, redirect: sanitizeAuthRedirect(data.redirect, targetRedirect.value), provider: 'password' })
    password.value = ''
  } catch (error) {
    if (!disposed) reportError(error instanceof Error ? error.message : copy.value.failed)
  } finally {
    if (!disposed) pending.value = false
    requestController = undefined
  }
}

function navigateProvider(provider: FlowDeskAuthProvider) {
  if (busy.value) return
  inlineError.value = ''
  try {
    const configuredUrl = provider === 'feishu_oauth' ? props.config.feishu?.oauthAuthorizeUrl
      : provider === 'auc' ? props.config.aucLoginUrl : undefined
    if (!configuredUrl) throw new Error(copy.value.unavailable)
    const url = new URL(configuredUrl, window.location.origin)
    if (!['https:', 'http:'].includes(url.protocol)) throw new Error(copy.value.unavailable)
    url.searchParams.set('redirect', targetRedirect.value)
    if (provider === 'feishu_oauth') {
      url.searchParams.set('state', createOAuthState())
      if (props.config.feishu?.appId) url.searchParams.set('app_id', props.config.feishu.appId)
    }
    emit('navigate-oauth', url.toString())
  } catch (error) {
    reportError(error instanceof Error ? error.message : copy.value.failed)
  }
}

onMounted(async () => {
  if (props.config.enableRememberUsername) {
    try {
      const remembered = window.localStorage.getItem(REMEMBER_KEY)
      if (remembered) { username.value = remembered; rememberUsername.value = true }
    } catch { /* Storage is optional. */ }
  }
  if (props.config.mockMode || !props.autoFeishuInApp || !props.config.providers.includes('feishu_inapp') || !isFeishuClient()) return
  silentPending.value = true
  const result = await attemptFeishuInAppLogin({ ...props.config, defaultRedirect: targetRedirect.value })
  if (disposed) return
  silentPending.value = false
  if (result.status === 'authenticated') emit('success', { user: result.user, redirect: result.redirect, provider: 'feishu_inapp' })
  else if (result.status === 'failed') reportError(result.reason)
})

onBeforeUnmount(() => {
  disposed = true
  requestController?.abort()
  if (countdownTimer !== undefined) clearInterval(countdownTimer)
})
</script>

<template>
  <main class="fd-login-page">
    <section class="fd-login-card" :class="{ 'fd-login-glass': brand.glassEffect }" :aria-labelledby="`${id}-title`">
      <header class="fd-login-brand">
        <img v-if="brand.logoUrl" class="fd-login-logo" :src="brand.logoUrl" :alt="brand.title ?? '磐台 DeckCore'" />
        <div v-else class="fd-login-mark" aria-hidden="true"><KeyRound :size="25" /></div>
        <p class="fd-login-eyebrow"><ShieldCheck :size="14" aria-hidden="true" />{{ copy.secure }}</p>
        <h1 :id="`${id}-title`" class="fd-login-title">{{ brand.title ?? copy.title }}</h1>
        <p class="fd-login-subtitle">{{ brand.subtitle ?? copy.subtitle }}</p>
        <span v-if="config.mockMode" class="fd-login-demo">{{ copy.demo }}</span>
      </header>
      <div v-if="silentPending" class="fd-login-banner" role="status" aria-live="polite">
        <FdSpinner size="sm" />{{ copy.silent }}
      </div>
      <div v-if="inlineError" :id="`${id}-error`" class="fd-login-error" role="alert">
        <AlertCircle :size="18" aria-hidden="true" /><span>{{ inlineError }}</span>
      </div>
      <form v-if="config.providers.includes('password')" class="fd-login-form" :aria-busy="busy" @submit.prevent="submitPassword">
        <div class="fd-login-field">
          <label :for="`${id}-username`">{{ copy.username }}</label>
          <FdInput :id="`${id}-username`" v-model="username" name="username" autocomplete="username"
            :disabled="busy" required :aria-describedby="inlineError ? `${id}-error` : undefined" />
        </div>
        <div class="fd-login-field">
          <label :for="`${id}-password`">{{ copy.password }}</label>
          <FdInput :id="`${id}-password`" v-model="password" name="password" autocomplete="current-password"
            :type="showPassword ? 'text' : 'password'" :disabled="busy" required
            :aria-describedby="inlineError ? `${id}-error` : undefined">
            <template #suffix>
              <FdButton variant="ghost" size="icon" :aria-label="showPassword ? copy.hide : copy.show"
                :aria-pressed="showPassword" :disabled="busy" @click="showPassword = !showPassword">
                <EyeOff v-if="showPassword" :size="17" aria-hidden="true" /><Eye v-else :size="17" aria-hidden="true" />
              </FdButton>
            </template>
          </FdInput>
        </div>
        <FdCheckbox v-if="config.enableRememberUsername" v-model="rememberUsername" :disabled="busy" :label="copy.remember" />
        <slot v-if="config.enableCaptchaSlot" name="captcha" :busy="busy" :submit="submitPassword" />
        <slot name="mfa" :busy="busy" :submit="submitPassword" />
        <p v-if="secondsRemaining > 0" class="fd-login-lockout" role="status" aria-live="polite">
          {{ copy.retry }} {{ secondsRemaining }} {{ copy.seconds }}
        </p>
        <FdButton variant="primary" native-type="submit" size="lg" block :loading="pending" :disabled="busy || secondsRemaining > 0">
          {{ copy.login }}<ArrowRight :size="17" aria-hidden="true" />
        </FdButton>
      </form>
      <div v-if="config.providers.includes('feishu_oauth') || extensions.length" class="fd-login-providers">
        <p v-if="config.providers.includes('password')" class="fd-login-divider">{{ copy.other }}</p>
        <FdButton v-if="config.providers.includes('feishu_oauth')" block size="lg" :disabled="busy" @click="navigateProvider('feishu_oauth')">
          {{ copy.feishu }}
        </FdButton>
        <slot v-if="config.providers.includes('feishu_oauth')" name="feishu-qr" />
        <FdButton v-for="provider in extensions" :key="provider" block :disabled="busy" @click="navigateProvider(provider)">
          {{ providerNames[provider] }}<ArrowRight :size="14" aria-hidden="true" />
        </FdButton>
      </div>
      <footer v-if="brand.footerText || brand.icpText" class="fd-login-footer">
        <p v-if="brand.footerText">{{ brand.footerText }}</p>
        <p v-if="brand.icpText">{{ brand.icpText }}</p>
      </footer>
    </section>
  </main>
</template>

<style scoped>
.fd-login-page {
  box-sizing: border-box;
  min-height: 100vh;
  min-height: 100dvh;
  display: grid;
  place-items: center;
  padding: 40px 20px;
  color: var(--fd-text-primary, #172033);
  background: radial-gradient(ellipse at 15% 0%, var(--fd-primary-soft, #e8efff), transparent 56%), var(--fd-bg-canvas, #f6f8fc);
  font-family: var(--fd-font-family, inherit);
}
.fd-login-card {
  box-sizing: border-box;
  width: min(100%, 440px);
  padding: clamp(24px, 6vw, 42px);
  border: 1px solid var(--fd-border-subtle, #e5e9f0);
  border-top: 3px solid var(--fd-primary, #3664df);
  border-radius: var(--fd-radius-xl, 20px);
  background: var(--fd-bg-surface, #fff);
  box-shadow: 0 24px 80px -40px var(--fd-text-muted, #64748b);
}
.fd-login-glass {
  background: var(--fd-bg-surface, #fff);
  background: color-mix(in srgb, var(--fd-bg-surface, #fff) 84%, transparent);
  backdrop-filter: blur(24px);
  -webkit-backdrop-filter: blur(24px);
}
.fd-login-brand { margin-bottom: 28px; }
.fd-login-logo { display: block; max-width: 180px; height: 48px; object-fit: contain; object-position: left; margin-bottom: 24px; }
.fd-login-mark { display: inline-grid; place-items: center; width: 48px; height: 48px; margin-bottom: 22px; border-radius: 14px; background: var(--fd-primary-soft, #e8efff); color: var(--fd-primary, #3664df); }
.fd-login-eyebrow { display: flex; align-items: center; gap: 6px; margin: 0 0 10px; color: var(--fd-text-muted, #64748b); font-size: 12px; letter-spacing: .04em; }
.fd-login-title { margin: 0; font-size: clamp(24px, 5vw, 30px); font-weight: 650; letter-spacing: -.035em; line-height: 1.25; overflow-wrap: anywhere; }
.fd-login-subtitle { margin: 12px 0 0; color: var(--fd-text-secondary, #536176); font-size: 14px; line-height: 1.6; }
.fd-login-demo { display: inline-block; margin-top: 12px; padding: 3px 8px; border-radius: 5px; background: var(--fd-success-soft, #e9f8ef); color: var(--fd-success, #218451); font-size: 12px; }
.fd-login-form, .fd-login-field, .fd-login-providers { display: grid; gap: 16px; }
.fd-login-field { gap: 8px; }
.fd-login-field > label { font-size: 13px; font-weight: 550; color: var(--fd-text-secondary, #536176); }
.fd-login-field :deep(.fd-ui-input) { min-height: 44px; border-color: var(--fd-border-default, #d8dfe9); background: var(--fd-bg-elevated, #fff); }
.fd-login-field :deep(input) { font-size: 16px; }
.fd-login-form > :deep(.fd-ui-button), .fd-login-providers > :deep(.fd-ui-button) { min-height: 44px; }
.fd-login-error, .fd-login-banner { display: flex; align-items: center; gap: 10px; padding: 12px; margin-bottom: 20px; font-size: 13px; line-height: 1.5; border-radius: 8px; overflow-wrap: anywhere; }
.fd-login-error { background: var(--fd-danger-soft, #fff0f0); color: var(--fd-danger, #bb3030); border: 1px solid var(--fd-danger-border, #f5c9c9); }
.fd-login-error > svg { flex-shrink: 0; }
.fd-login-banner { background: var(--fd-primary-soft, #e8efff); color: var(--fd-primary, #3664df); }
.fd-login-lockout { margin: 0; color: var(--fd-danger, #bb3030); font-size: 13px; font-variant-numeric: tabular-nums; }
.fd-login-providers { margin-top: 24px; gap: 10px; }
.fd-login-divider { display: flex; align-items: center; gap: 12px; margin: 0 0 6px; color: var(--fd-text-muted, #64748b); font-size: 12px; }
.fd-login-divider::before, .fd-login-divider::after { content: ''; flex: 1; height: 1px; background: var(--fd-border-subtle, #e5e9f0); }
.fd-login-footer { margin-top: 28px; padding-top: 18px; border-top: 1px solid var(--fd-border-subtle, #e5e9f0); color: var(--fd-text-muted, #64748b); font-size: 11px; line-height: 1.6; text-align: center; overflow-wrap: anywhere; }
.fd-login-footer p { margin: 4px 0; }
@media (max-width: 480px) { .fd-login-page { padding: 24px 12px; } }
</style>
