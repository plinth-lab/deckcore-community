/**
 * White-label authentication protocol and Feishu/Lark SSO helpers:
 * client detection, safe same-origin redirect validation, single-use OAuth state,
 * in-app silent login, and OAuth callback exchange.
 */
export type FlowDeskAuthProvider = 'password' | 'feishu_oauth' | 'feishu_inapp' | 'auc' | 'wecom' | 'dingtalk' | 'oidc'

export interface FlowDeskLoginBrandConfig {
  title?: string
  subtitle?: string
  logoUrl?: string
  footerText?: string
  icpText?: string
  glassEffect?: boolean
}

export interface FlowDeskFeishuAuthConfig {
  appId?: string
  oauthAuthorizeUrl?: string
  inappLoginApi?: string
  callbackApi?: string
  jsSdkUrl?: string
}

export interface FlowDeskAuthPageConfig {
  providers: FlowDeskAuthProvider[]
  brand?: FlowDeskLoginBrandConfig
  feishu?: FlowDeskFeishuAuthConfig
  passwordLoginApi?: string
  aucLoginUrl?: string
  defaultRedirect?: string
  enableRememberUsername?: boolean
  enableCaptchaSlot?: boolean
  mockMode?: boolean
}

export type FlowDeskAuthResult =
  | { status: 'authenticated'; user?: unknown; redirect: string }
  | { status: 'failed'; reason: string }
  | { status: 'skipped' }

type AuthStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>
type AuthCodeRequest = (options: {
  appId: string
  success: (result: { code?: string }) => void
  fail: (error: unknown) => void
}) => void

/** Structural window contract also allows isolated SDK adapters and SSR tests. */
export interface FeishuAuthWindow {
  navigator?: { userAgent?: string }
  tt?: { requestAuthCode?: AuthCodeRequest }
  h5sdk?: { ready?: (callback: () => void) => void; requestAuthCode?: AuthCodeRequest }
}

export const FLOWDESK_OAUTH_STATE_KEY = 'flowdesk.auth.feishu.state'
const STATE_MAX_AGE_MS = 10 * 60 * 1000

function currentWindow(): FeishuAuthWindow | undefined {
  return typeof window === 'undefined' ? undefined : window as unknown as FeishuAuthWindow
}

function sessionStore(): AuthStorage | undefined {
  try {
    return typeof window === 'undefined' ? undefined : window.sessionStorage
  } catch {
    return undefined
  }
}

function reasonOf(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message
  if (typeof error === 'object' && error !== null && 'errMsg' in error && typeof error.errMsg === 'string') {
    return error.errMsg
  }
  return fallback
}

export function isFeishuClient(win: FeishuAuthWindow | undefined = currentWindow(), userAgent?: string): boolean {
  return Boolean(win?.h5sdk || win?.tt || /lark|feishu/i.test(userAgent ?? win?.navigator?.userAgent ?? ''))
}

/** Only root-relative paths are accepted; never trust the caller's fallback either. */
export function sanitizeAuthRedirect(raw: unknown, fallback = '/flowdesk'): string {
  function safePath(value: unknown): string | undefined {
    if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//')) return undefined
    let decoded = value
    // Reject encoded slash/backslash/control tricks, including nested encodings.
    for (let depth = 0; depth < 5; depth += 1) {
      if (decoded.startsWith('//') || /[\\\u0000-\u0020\u007f]/.test(decoded)) return undefined
      let next: string
      try { next = decodeURIComponent(decoded) } catch { return undefined }
      if (next === decoded) {
        const origin = 'https://flowdesk.invalid'
        const url = new URL(value, origin)
        return url.origin === origin && !url.pathname.startsWith('//') ? `${url.pathname}${url.search}${url.hash}` : undefined
      }
      decoded = next
    }
    return undefined
  }
  return safePath(raw) ?? safePath(fallback) ?? '/flowdesk'
}

/** Throws if secure randomness or session storage is unavailable: CSRF must fail closed. */
export function createOAuthState(storage: AuthStorage | undefined = sessionStore()): string {
  if (!storage || !globalThis.crypto?.getRandomValues) throw new Error('OAuth session storage or secure randomness unavailable')
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(32))
  const state = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
  storage.setItem(FLOWDESK_OAUTH_STATE_KEY, JSON.stringify({ state, createdAt: Date.now() }))
  return state
}

/** Matching states are consumed once, before the callback can contact the API. */
export function verifyOAuthState(state: string | null | undefined, storage: AuthStorage | undefined = sessionStore()): boolean {
  try {
    if (!state || !storage) return false
    const stored: unknown = JSON.parse(storage.getItem(FLOWDESK_OAUTH_STATE_KEY) ?? 'null')
    if (!stored || typeof stored !== 'object' || !('state' in stored) || !('createdAt' in stored)) return false
    if (stored.state !== state || typeof stored.createdAt !== 'number') return false
    storage.removeItem(FLOWDESK_OAUTH_STATE_KEY)
    const age = Date.now() - stored.createdAt
    return age >= 0 && age <= STATE_MAX_AGE_MS
  } catch {
    return false
  }
}

export function parseFeishuCallbackParams(search: string): {
  code: string | null; state: string | null; redirect: string | null; error: string | null
} {
  const params = new URLSearchParams(search)
  return { code: params.get('code'), state: params.get('state'), redirect: params.get('redirect'), error: params.get('error') }
}

export function requestFeishuInAppAuthCode(
  appId: string,
  { win = currentWindow(), timeoutMs = 10000 }: { win?: FeishuAuthWindow; timeoutMs?: number } = {}
): Promise<string> {
  return new Promise((resolve, reject) => {
    let settled = false
    const finish = (code?: string, error?: unknown) => {
      if (settled) return
      settled = true
      clearTimeout(timer)
      if (code) resolve(code)
      else reject(new Error(reasonOf(error, 'Feishu SDK returned no authorization code')))
    }
    const timer = setTimeout(() => finish(undefined, new Error('Feishu authorization timed out')),
      Number.isFinite(timeoutMs) && timeoutMs > 0 ? timeoutMs : 10000)
    const request = () => {
      if (settled) return
      try {
        const sdk = win?.tt?.requestAuthCode ? win.tt : win?.h5sdk
        if (!appId || !sdk?.requestAuthCode) throw new Error('Feishu authorization SDK unavailable')
        sdk.requestAuthCode({
          appId,
          success: (result) => finish(typeof result?.code === 'string' ? result.code : undefined),
          fail: (error) => finish(undefined, error)
        })
      } catch (error) { finish(undefined, error) }
    }
    try {
      if (win?.tt?.requestAuthCode) request()
      else if (win?.h5sdk?.ready) win.h5sdk.ready(request)
      else request()
    } catch (error) { finish(undefined, error) }
  })
}

async function exchangeCode(
  api: string, body: { code: string; state?: string }, fallback: string, fetchImpl: typeof fetch | undefined
): Promise<FlowDeskAuthResult> {
  try {
    if (!fetchImpl) throw new Error('Authentication request unavailable')
    const response = await fetchImpl(api, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body)
    })
    const payload: unknown = await response.json()
    if (!payload || typeof payload !== 'object') throw new Error('Invalid authentication response')
    const envelope = payload as Record<string, unknown>
    if (!response.ok || envelope.success === false || (envelope.code !== undefined && envelope.code !== 0)) {
      throw new Error(typeof envelope.message === 'string' ? envelope.message : `Authentication failed (${response.status})`)
    }
    const data = (envelope.data && typeof envelope.data === 'object' ? envelope.data : envelope) as Record<string, unknown>
    if (envelope.success !== true && envelope.code !== 0 && !('user' in data) && !('redirect' in data)) {
      throw new Error('Invalid authentication response')
    }
    return { status: 'authenticated', user: data.user, redirect: sanitizeAuthRedirect(data.redirect, fallback) }
  } catch (error) {
    return { status: 'failed', reason: reasonOf(error, 'Authentication failed') }
  }
}

export async function attemptFeishuInAppLogin(
  config: FlowDeskAuthPageConfig,
  { fetchImpl = globalThis.fetch, win = currentWindow(), userAgent }: {
    fetchImpl?: typeof fetch; win?: FeishuAuthWindow; userAgent?: string
  } = {}
): Promise<FlowDeskAuthResult> {
  try {
    if (!isFeishuClient(win, userAgent) || !config.feishu?.appId) return { status: 'skipped' }
    const code = await requestFeishuInAppAuthCode(config.feishu.appId, { win })
    return await exchangeCode(config.feishu.inappLoginApi ?? '/api/flowdesk/auth/feishu/inapp',
      { code }, sanitizeAuthRedirect(config.defaultRedirect), fetchImpl)
  } catch (error) {
    return { status: 'failed', reason: reasonOf(error, 'Feishu authorization failed') }
  }
}

export async function completeFeishuOAuthCallback(
  search: string, config: FlowDeskAuthPageConfig,
  { fetchImpl = globalThis.fetch, storage = sessionStore() }: { fetchImpl?: typeof fetch; storage?: AuthStorage } = {}
): Promise<FlowDeskAuthResult> {
  try {
    const params = parseFeishuCallbackParams(search)
    if (!verifyOAuthState(params.state, storage)) return { status: 'failed', reason: 'Invalid or expired OAuth state' }
    if (params.error) return { status: 'failed', reason: params.error }
    if (!params.code) return { status: 'failed', reason: 'Missing Feishu authorization code' }
    return await exchangeCode(config.feishu?.callbackApi ?? '/api/flowdesk/auth/feishu/callback',
      { code: params.code, state: params.state! }, sanitizeAuthRedirect(params.redirect, config.defaultRedirect), fetchImpl)
  } catch (error) {
    return { status: 'failed', reason: reasonOf(error, 'Feishu callback failed') }
  }
}
