import { yieldToMainThread } from './yieldToMainThread'
import { recordApiTiming } from './perfTelemetry'

/** Wire envelope returned by every JSON FlowDesk endpoint. */
export interface FlowDeskResponse<T> {
  ret: number
  msg: string
  content: T
  error?: {
    code?: string
    fields?: Record<string, string[]>
    details?: unknown
    retryable?: boolean
    loginUrl?: string
    statusApi?: string
  }
  traceId?: string
}

/** Fetch options plus FlowDesk auth-expiry and cancellation behavior. */
export interface FlowDeskRequestOptions {
  method?: 'GET' | 'POST'
  params?: Record<string, unknown>
  body?: Record<string, unknown>
  signal?: AbortSignal
  suppressAuthEvent?: boolean
}

/** Normalized server error carrying a stable code, status, details and retryability. */
export class FlowDeskApiError extends Error {
  status: number
  code: string
  fields: Record<string, string[]>
  details: unknown
  retryable: boolean
  loginUrl: string
  statusApi: string
  traceId: string

  constructor(message: string, options: {
    status?: number
    code?: string
    fields?: Record<string, string[]>
    details?: unknown
    retryable?: boolean
    loginUrl?: string
    statusApi?: string
    traceId?: string
  } = {}) {
    super(message)
    this.name = 'FlowDeskApiError'
    this.status = options.status || 0
    this.code = options.code || 'API_ERROR'
    this.fields = options.fields || {}
    this.details = options.details
    this.retryable = options.retryable === true
    this.loginUrl = options.loginUrl || ''
    this.statusApi = options.statusApi || ''
    this.traceId = options.traceId || ''
  }
}

/** Preserve explicit empty controls so cleared server defaults stay cleared; omit absent values only. */
export function buildQuery(params: Record<string, unknown> = {}) {
  const query = new URLSearchParams()
  Object.entries(params).forEach(([key, value]) => {
    if (value === undefined || value === null) {
      return
    }
    if (Array.isArray(value)) {
      query.set(key, value.join(','))
      return
    }
    query.set(key, String(value))
  })
  return query.toString()
}

/** Request a complete envelope, leaving interface-specific ret values to its caller. */
export async function requestEnvelope<T>(url: string, options: FlowDeskRequestOptions = {}): Promise<FlowDeskResponse<T>> {
  const method = options.method || (options.body ? 'POST' : 'GET')
  const query = buildQuery(options.params)
  const separator = url.includes('?') ? '&' : '?'
  const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now()
  let response: Response
  try {
    response = await fetchWithNetworkError(query ? `${url}${separator}${query}` : url, {
      method,
      credentials: 'same-origin',
      headers: options.body ? { 'Content-Type': 'application/json' } : undefined,
      body: options.body ? JSON.stringify(options.body) : undefined,
      signal: options.signal
    })
  } catch (error) {
    if (!(options.signal?.aborted || (error instanceof Error && error.name === 'AbortError'))) {
      const elapsedMs = (typeof performance !== 'undefined' ? performance.now() : Date.now()) - startedAt
      recordApiTiming({
        url,
        method,
        durationMs: Math.round(elapsedMs),
        status: 0,
        ok: false
      })
    }
    throw error
  }

  await assertNotAuthResponse(response, options)
  const payload = await readJsonEnvelope<T>(response)
  const elapsedMs = (typeof performance !== 'undefined' ? performance.now() : Date.now()) - startedAt
  const ok = response.ok && payload.ret !== 0
  recordApiTiming({
    url,
    method,
    durationMs: Math.round(elapsedMs),
    status: response.status,
    ok
  })
  if (!ok) {
    throw notifyAndReturnError(response.status, payload, options)
  }

  return payload
}

/** Request ordinary successful data; endpoints with extra ret values must use requestEnvelope. */
export async function requestJson<T>(url: string, options: FlowDeskRequestOptions = {}): Promise<T> {
  const payload = await requestEnvelope<T>(url, options)
  if (payload.ret !== 1) {
    throw new FlowDeskApiError(payload.msg || '服务器返回了不支持的状态', {
      code: 'UNEXPECTED_STATUS',
      traceId: payload.traceId
    })
  }
  return payload.content
}

/** Normalize connectivity failures while preserving cancellation for callers that retry or discard requests. */
async function fetchWithNetworkError(url: string, init: RequestInit): Promise<Response> {
  try {
    return await fetch(url, init)
  } catch (error) {
    if (init.signal?.aborted || (error instanceof Error && error.name === 'AbortError')) {
      throw error
    }
    throw new FlowDeskApiError('无法连接服务器，请检查网络后重试', {
      code: 'NETWORK_ERROR',
      retryable: true
    })
  }
}

/** Incrementally parse ordered NDJSON frames without retaining the raw response string. */
export async function requestNdjson<TFrame>(
  url: string,
  options: FlowDeskRequestOptions,
  onFrame: (frame: TFrame) => void | Promise<void>
) {
  const method = options.method || (options.body ? 'POST' : 'GET')
  const query = buildQuery(options.params)
  const separator = url.includes('?') ? '&' : '?'
  const response = await fetchWithNetworkError(query ? `${url}${separator}${query}` : url, {
    method,
    credentials: 'same-origin',
    headers: options.body ? { 'Content-Type': 'application/json' } : undefined,
    body: options.body ? JSON.stringify(options.body) : undefined,
    signal: options.signal
  })
  await assertNotAuthResponse(response, options)
  if (!response.ok) {
    const payload = await readJsonEnvelope<unknown>(response)
    throw notifyAndReturnError(response.status, payload, options)
  }

  const NDJSON_TIME_SLICE_MS = 12
  const nowMs = () => (typeof performance !== 'undefined' && typeof performance.now === 'function' ? performance.now() : Date.now())
  let lastYield = nowMs()
  const yieldIfNeeded = async () => {
    if (nowMs() - lastYield >= NDJSON_TIME_SLICE_MS) {
      await yieldToMainThread()
      lastYield = nowMs()
    }
  }

  const processLine = async (line: string) => {
    if (options.signal?.aborted) {
      throw new DOMException('Aborted', 'AbortError')
    }
    const normalized = line.trim()
    if (normalized) {
      const frame = JSON.parse(normalized) as TFrame
      if (isRecord(frame) && frame.ret === 0) {
        throw notifyAndReturnError(response.status || 422, frame as unknown as FlowDeskResponse<unknown>, options)
      }
      await onFrame(frame)
      await yieldIfNeeded()
    }
  }
  if (!response.body) {
    for (const line of (await response.text()).split('\n')) {
      await processLine(line)
    }
    return
  }

  const reader = response.body.getReader()
  const decoder = new TextDecoder()
  let buffer = ''
  let completed = false
  try {
    while (true) {
      const chunk = await reader.read()
      if (chunk.done) {
        break
      }
      buffer += decoder.decode(chunk.value, { stream: true })
      const lines = buffer.split('\n')
      buffer = lines.pop() || ''
      for (let i = 0; i < lines.length; i += 1) {
        await processLine(lines[i])
      }
    }
    buffer += decoder.decode()
    await processLine(buffer)
    completed = true
  } finally {
    if (!completed) {
      try {
        await reader.cancel()
      } catch (_error) {
        // The fetch AbortSignal may already have cancelled the stream.
      }
    }
    reader.releaseLock()
  }
}

function isRecord(value: unknown): value is Record<string, any> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** Identify the blocking login-expired condition independently from ordinary 401 errors. */
export function isAuthExpiredError(error: unknown): error is FlowDeskApiError {
  return error instanceof FlowDeskApiError && error.code === 'AUTH_EXPIRED'
}

/** A stale report request may be cancelled deliberately when a newer query takes its place. */
export function isQueryCancelledError(error: unknown): error is FlowDeskApiError {
  return error instanceof FlowDeskApiError
    && (error.code === 'QUERY_CANCELLED' || error.status === 499)
}

/** Convert a failed HTTP response into the normalized FlowDeskApiError contract. */
export async function flowDeskResponseError(response: Response, options: FlowDeskRequestOptions = {}) {
  await assertNotAuthResponse(response, options)
  return notifyAndReturnError(response.status, await readJsonEnvelope<unknown>(response), options)
}

/** Validate binary export responses so JSON error envelopes are never downloaded as files. */
export async function assertFlowDeskFileResponse(
  response: Response,
  options: FlowDeskRequestOptions = {}
) {
  await assertNotAuthResponse(response, options)
  if (!response.ok) {
    throw await flowDeskResponseError(response, options)
  }
  const contentType = (response.headers?.get?.('Content-Type') || '').toLowerCase()
  if (contentType.includes('json')) {
    const payload = await readJsonEnvelope<unknown>(response.clone())
    if (payload.ret !== 1) {
      throw notifyAndReturnError(response.status, payload, options)
    }
    throw new FlowDeskApiError('导出接口返回了 JSON，未生成可下载文件', {
      status: response.status,
      code: 'INVALID_FILE_RESPONSE',
      retryable: false,
      traceId: payload.traceId
    })
  }
}

async function readJsonEnvelope<T>(response: Response): Promise<FlowDeskResponse<T>> {
  try {
    const payload: unknown = await response.json()
    if (isRecord(payload) && typeof payload.ret === 'number') {
      const traceId = typeof payload.traceId === 'string' && payload.traceId
        ? payload.traceId
        : readTraceIdHeader(response)
      return (traceId && !payload.traceId
        ? { ...payload, traceId }
        : payload) as unknown as FlowDeskResponse<T>
    }
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') throw error
  }

  // Proxies commonly return HTML on failure; retain the HTTP status, not the HTML body.
  const traceId = readTraceIdHeader(response)
  return {
    ret: 0,
    content: {} as T,
    msg: response.ok ? '服务器返回的数据异常，请稍后重试；如果持续出现，请联系管理员' : defaultHttpMessage(response.status),
    error: {
      code: response.ok ? 'INVALID_RESPONSE' : defaultErrorCode(response.status),
      retryable: response.status === 408 || response.status === 429 || response.status >= 500
    },
    ...(traceId ? { traceId } : {})
  }
}

function readTraceIdHeader(response: Response) {
  const headers = response.headers
  if (!headers?.get) return ''
  return headers.get('X-Request-ID') || headers.get('X-Request-Id') || headers.get('X-Trace-ID') || headers.get('X-Trace-Id') || ''
}

/** Format an API failure for user-facing UI while retaining the server-searchable request ID. */
export function flowDeskErrorMessage(error: unknown, fallbackMessage: string) {
  const message = error instanceof Error && error.message ? error.message : fallbackMessage
  if (error instanceof FlowDeskApiError && error.traceId) {
    return `${message}（请求ID：${error.traceId}）`
  }
  return message
}

async function assertNotAuthResponse(response: Response, options: FlowDeskRequestOptions) {
  const contentType = (response.headers?.get?.('Content-Type') || '').toLowerCase()
  const responseUrl = response.url || ''
  const redirectedToLogin = response.redirected && isLoginUrl(responseUrl)
  if (!contentType.includes('text/html') && !redirectedToLogin) {
    return
  }

  let html = ''
  if (contentType.includes('text/html')) {
    try {
      html = await response.clone().text()
    } catch (_error) {
      html = ''
    }
  }
  if (!redirectedToLogin && !looksLikeLoginHtml(html)) {
    return
  }

  throw notifyAndReturnError(response.status, {
    ret: 0,
    content: {},
    msg: '登录失效',
    error: {
      code: 'AUTH_EXPIRED',
      loginUrl: '/flowdesk/auth/login?mode=popup',
      statusApi: '/api/flowdesk/auth/status',
      retryable: true
    },
    ...(readTraceIdHeader(response) ? { traceId: readTraceIdHeader(response) } : {})
  }, options)
}

function isLoginUrl(url: string) {
  return /(?:\/flowdesk\/auth\/login|\/admin\/index\/outLogin|\/portal\/index\/login)(?:[/?#]|$)/i.test(url)
}

function looksLikeLoginHtml(html: string) {
  if (!html) {
    return false
  }
  return /window\.top\.location\.href/i.test(html)
    || /<title[^>]*>\s*(?:登录|login)/i.test(html)
    || /(?:id|class)=["'][^"']*login/i.test(html)
}

function notifyAndReturnError<T>(
  status: number,
  payload: FlowDeskResponse<T>,
  options: FlowDeskRequestOptions
) {
  const apiError = payload?.error || {}
  const code = apiError.code || defaultErrorCode(status)
  const error = new FlowDeskApiError(payload?.msg || defaultHttpMessage(status), {
    status,
    code,
    fields: apiError.fields,
    details: apiError.details,
    retryable: apiError.retryable,
    loginUrl: apiError.loginUrl,
    statusApi: apiError.statusApi,
    traceId: payload?.traceId
  })
  if (code === 'AUTH_EXPIRED' && !options.suppressAuthEvent && typeof window !== 'undefined') {
    window.dispatchEvent(new CustomEvent('flowdesk:auth-expired', {
      detail: {
        code,
        message: error.message,
        loginUrl: error.loginUrl,
        statusApi: error.statusApi
      }
    }))
  }
  return error
}

function defaultErrorCode(status: number) {
  if (status === 401) return 'AUTH_EXPIRED'
  if (status === 403) return 'FORBIDDEN'
  if (status === 408 || status === 504) return 'QUERY_TIMEOUT'
  if (status === 422) return 'VALIDATION_FAILED'
  return 'HTTP_ERROR'
}

function defaultHttpMessage(status: number) {
  if (status === 401) return '登录失效'
  if (status === 403) return '没有操作权限'
  if (status === 408 || status === 504) return '服务器响应超时，请稍后重试；如果持续出现，请联系管理员'
  if (status === 404) return '请求的功能不存在，请刷新页面或联系管理员'
  if (status === 422) return '提交条件校验失败'
  if (status === 429) return '请求过于频繁，请稍后重试'
  if (status === 502 || status === 503) return '服务暂时不可用，请稍后重试；如果持续出现，请联系管理员'
  if (status >= 500) return '服务器处理失败，请稍后重试；如果持续出现，请联系管理员'
  return status > 0 ? `请求失败（HTTP ${status}），请稍后重试或联系管理员` : '请求失败，请稍后重试或联系管理员'
}
