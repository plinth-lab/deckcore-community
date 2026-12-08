/**
 * FlowDesk 内置离线工具箱核心算法。
 *
 * 所有计算 100% 在本地浏览器内存完成，不发起任何网络请求、不落任何远端日志，
 * 避免将业务配置（pkg_config、ext_data、订单/归因链接、签名密钥）粘贴到外部站点。
 */
export {
  parseCrontab,
  type CrontabFieldInfo,
  type CrontabNextRun,
  type CrontabParseResult
} from '../ui/lib/crontab'

export interface TimestampBatchLine {
  input: string
  output: string
  error?: string
}

export interface JsonDiffEntry {
  path: string
  type: 'added' | 'removed' | 'changed'
  left?: unknown
  right?: unknown
}

export interface ParsedUrlQuery {
  baseUrl: string
  hash: string
  params: Array<{ key: string; value: string }>
}

export interface TextListTransformOptions {
  dedupe?: boolean
  sort?: boolean
  quote?: 'none' | 'single' | 'double'
  separator?: string
  wrapSqlIn?: boolean
}

function pad2(value: number): string {
  return String(Math.trunc(value)).padStart(2, '0')
}

function pad3(value: number): string {
  return String(Math.trunc(value)).padStart(3, '0')
}

/** 将 Unix 时间戳（自动识别秒或毫秒）按指定 UTC 偏移格式化为 YYYY-MM-DD HH:mm:ss。 */
export function formatTimestampInOffset(raw: number | string, offsetHours = 8, includeMs = false): string {
  const numeric = typeof raw === 'number' ? raw : Number(String(raw).trim())
  if (!Number.isFinite(numeric)) {
    throw new Error('请输入有效的数字时间戳')
  }
  const absVal = Math.abs(numeric)
  // 1e11 以上视为毫秒（约 1973 年以后毫秒级），否则视为秒
  const ms = absVal >= 1e11 ? Math.trunc(numeric) : Math.trunc(numeric * 1000)
  const shifted = new Date(ms + offsetHours * 3600 * 1000)
  if (Number.isNaN(shifted.getTime())) {
    throw new Error('时间戳超出有效日期范围')
  }
  const datePart = `${shifted.getUTCFullYear()}-${pad2(shifted.getUTCMonth() + 1)}-${pad2(shifted.getUTCDate())}`
  const timePart = `${pad2(shifted.getUTCHours())}:${pad2(shifted.getUTCMinutes())}:${pad2(shifted.getUTCSeconds())}`
  return includeMs ? `${datePart} ${timePart}.${pad3(shifted.getUTCMilliseconds())}` : `${datePart} ${timePart}`
}

/** 将指定 UTC 偏移下的日期字符串解析为秒/毫秒时间戳。 */
export function parseDateTimeInOffset(input: string, offsetHours = 8): { seconds: number; milliseconds: number } {
  const text = String(input || '').trim()
  if (!text) {
    throw new Error('请输入日期时间')
  }
  const match = text.match(/^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.(\d{1,3}))?)?)?$/)
  if (match) {
    const year = Number(match[1])
    const month = Number(match[2])
    const day = Number(match[3])
    const hour = match[4] !== undefined ? Number(match[4]) : 0
    const minute = match[5] !== undefined ? Number(match[5]) : 0
    const second = match[6] !== undefined ? Number(match[6]) : 0
    const milli = match[7] !== undefined ? Number(match[7].padEnd(3, '0')) : 0
    const utcMs = Date.UTC(year, month - 1, day, hour, minute, second, milli) - offsetHours * 3600 * 1000
    return { seconds: Math.floor(utcMs / 1000), milliseconds: utcMs }
  }
  const parsed = Date.parse(text)
  if (Number.isNaN(parsed)) {
    throw new Error('无法识别的日期格式，示例：2026-11-30 12:00:00')
  }
  return { seconds: Math.floor(parsed / 1000), milliseconds: parsed }
}

/** 批量自动识别每一行：数字时间戳转日期，日期字符串转秒/毫秒时间戳。 */
export function batchConvertTimestamps(text: string, offsetHours = 8): TimestampBatchLine[] {
  return String(text || '')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter((line) => line.length > 0)
    .map((input) => {
      try {
        if (/^-?\d+(\.\d+)?$/.test(input)) {
          return { input, output: formatTimestampInOffset(input, offsetHours, Math.abs(Number(input)) >= 1e11) }
        }
        const parsed = parseDateTimeInOffset(input, offsetHours)
        return { input, output: `${parsed.seconds} (ms: ${parsed.milliseconds})` }
      } catch (error) {
        return { input, output: '', error: error instanceof Error ? error.message : String(error) }
      }
    })
}

/** 格式化 JSON 文本。 */
export function formatJson(input: string, indent = 2): string {
  const parsed = JSON.parse(String(input || '').trim())
  return JSON.stringify(parsed, null, indent)
}

/** 压缩 JSON 为单行。 */
export function minifyJson(input: string): string {
  const parsed = JSON.parse(String(input || '').trim())
  return JSON.stringify(parsed)
}

/** 去除日志中常见的 JSON 字符串转义（如 \"{\"a\":1}\"），并自动美化。 */
export function unescapeJsonString(input: string, indent = 2): string {
  const raw = String(input || '').trim()
  if (!raw) {
    return ''
  }
  let current: unknown = raw
  // 最多连续解开 2 层字符串包裹的 JSON
  for (let i = 0; i < 2; i += 1) {
    if (typeof current === 'string') {
      try {
        current = JSON.parse(current)
      } catch {
        if (i === 0 && raw.includes('\\"')) {
          current = JSON.parse(`"${raw.replace(/^"|"$/g, '')}"`)
        } else {
          break
        }
      }
    }
  }
  if (typeof current === 'string') {
    return current
  }
  return JSON.stringify(current, null, indent)
}

/** 递归对比两个 JSON 值，输出结构化差异列表（适合核对 pkg_config / ext_data 变更）。 */
export function diffJsonValues(left: unknown, right: unknown, basePath = '$'): JsonDiffEntry[] {
  if (Object.is(left, right)) {
    return []
  }
  const leftIsObj = left !== null && typeof left === 'object'
  const rightIsObj = right !== null && typeof right === 'object'
  if (!leftIsObj || !rightIsObj || Array.isArray(left) !== Array.isArray(right)) {
    return [{ path: basePath, type: 'changed', left, right }]
  }
  const diffs: JsonDiffEntry[] = []
  if (Array.isArray(left) && Array.isArray(right)) {
    const maxLen = Math.max(left.length, right.length)
    for (let i = 0; i < maxLen; i += 1) {
      const nextPath = `${basePath}[${i}]`
      if (i >= left.length) {
        diffs.push({ path: nextPath, type: 'added', right: right[i] })
      } else if (i >= right.length) {
        diffs.push({ path: nextPath, type: 'removed', left: left[i] })
      } else {
        diffs.push(...diffJsonValues(left[i], right[i], nextPath))
      }
    }
    return diffs
  }
  const leftRec = left as Record<string, unknown>
  const rightRec = right as Record<string, unknown>
  const keys = Array.from(new Set([...Object.keys(leftRec), ...Object.keys(rightRec)])).sort()
  keys.forEach((key) => {
    const nextPath = `${basePath}.${key}`
    const inLeft = Object.prototype.hasOwnProperty.call(leftRec, key)
    const inRight = Object.prototype.hasOwnProperty.call(rightRec, key)
    if (!inLeft && inRight) {
      diffs.push({ path: nextPath, type: 'added', right: rightRec[key] })
    } else if (inLeft && !inRight) {
      diffs.push({ path: nextPath, type: 'removed', left: leftRec[key] })
    } else {
      diffs.push(...diffJsonValues(leftRec[key], rightRec[key], nextPath))
    }
  })
  return diffs
}

/** UTF-8 安全 Base64 编码，支持标准与 URL-safe 模式。 */
export function encodeBase64Utf8(input: string, urlSafe = false): string {
  const bytes = new TextEncoder().encode(String(input ?? ''))
  let binary = ''
  bytes.forEach((b) => {
    binary += String.fromCharCode(b)
  })
  const encoded = btoa(binary)
  return urlSafe ? encoded.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '') : encoded
}

/** UTF-8 安全 Base64 解码，自动兼容标准与 URL-safe Base64。 */
export function decodeBase64Utf8(input: string, urlSafe = false): string {
  let normalized = String(input ?? '').trim().replace(/\s+/g, '')
  if (urlSafe || normalized.includes('-') || normalized.includes('_')) {
    normalized = normalized.replace(/-/g, '+').replace(/_/g, '/')
  }
  const pad = normalized.length % 4
  if (pad === 2) normalized += '=='
  else if (pad === 3) normalized += '='
  else if (pad === 1) throw new Error('Base64 字符串长度不合法')
  const binary = atob(normalized)
  const bytes = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i += 1) {
    bytes[i] = binary.charCodeAt(i)
  }
  return new TextDecoder().decode(bytes)
}

/** URL 编码（component=参数值编码，uri=整条链接保留协议分隔符）。 */
export function encodeUrlText(input: string, mode: 'component' | 'uri' = 'component'): string {
  return mode === 'uri' ? encodeURI(String(input ?? '')) : encodeURIComponent(String(input ?? ''))
}

/** URL 解码（自动兼容表单空格 '+' 转义）。 */
export function decodeUrlText(input: string, mode: 'component' | 'uri' = 'component'): string {
  const text = String(input ?? '')
  if (mode === 'uri') {
    return decodeURI(text)
  }
  return decodeURIComponent(text.replace(/\+/g, '%20'))
}

/** 解析 URL 或纯 Query 字符串为可编辑的参数键值表。 */
export function parseUrlQuery(input: string): ParsedUrlQuery {
  const raw = String(input || '').trim()
  if (!raw) {
    return { baseUrl: '', hash: '', params: [] }
  }
  let working = raw
  let hash = ''
  const hashIndex = working.indexOf('#')
  if (hashIndex >= 0) {
    hash = working.slice(hashIndex)
    working = working.slice(0, hashIndex)
  }
  let baseUrl = ''
  let queryStr = ''
  const qIndex = working.indexOf('?')
  if (qIndex >= 0) {
    baseUrl = working.slice(0, qIndex)
    queryStr = working.slice(qIndex + 1)
  } else if (working.includes('=')) {
    queryStr = working
  } else {
    baseUrl = working
  }
  const params: Array<{ key: string; value: string }> = []
  if (queryStr) {
    queryStr.split('&').forEach((part) => {
      if (!part) return
      const eq = part.indexOf('=')
      const rawKey = eq >= 0 ? part.slice(0, eq) : part
      const rawVal = eq >= 0 ? part.slice(eq + 1) : ''
      const safeDecode = (s: string) => {
        try {
          return decodeURIComponent(s.replace(/\+/g, '%20'))
        } catch {
          return s
        }
      }
      params.push({ key: safeDecode(rawKey), value: safeDecode(rawVal) })
    })
  }
  return { baseUrl, hash, params }
}

/** 将参数键值表重新拼装为标准编码后的 URL / Query 字符串。 */
export function buildUrlQuery(
  baseUrl: string,
  params: Array<{ key: string; value: string }>,
  hash = ''
): string {
  const query = params
    .filter((item) => item.key.trim() !== '')
    .map((item) => `${encodeURIComponent(item.key)}=${encodeURIComponent(item.value)}`)
    .join('&')
  const prefix = baseUrl.trim()
  if (!prefix) {
    return `${query}${hash}`
  }
  return query ? `${prefix}?${query}${hash}` : `${prefix}${hash}`
}

/** 多行 ID/文本列表清洗、去重、排序与 SQL IN(...) 生成。 */
export function transformTextList(input: string, options: TextListTransformOptions = {}): {
  items: string[]
  output: string
  totalLines: number
  uniqueCount: number
} {
  const rawItems = String(input || '')
    .split(/[\r\n,，]+/)
    .map((item) => item.trim())
    .filter((item) => item.length > 0)
  let items = options.dedupe !== false ? Array.from(new Set(rawItems)) : [...rawItems]
  if (options.sort) {
    items.sort((a, b) => a.localeCompare(b))
  }
  const quote = options.quote ?? 'none'
  const formatted = items.map((item) => {
    if (quote === 'single') return `'${item.replace(/'/g, "''")}'`
    if (quote === 'double') return `"${item.replace(/"/g, '\\"')}"`
    return item
  })
  const separator = options.separator ?? ', '
  const joined = formatted.join(separator)
  return {
    items,
    output: options.wrapSqlIn ? `IN (${joined})` : joined,
    totalLines: rawItems.length,
    uniqueCount: items.length
  }
}

/** 纯前端 RFC 1321 MD5（UTF-8 输入，返回 32 位小写十六进制）。 */
export function md5Hex(input: string): string {
  const bytes = new TextEncoder().encode(String(input ?? ''))
  const bitLen = bytes.length * 8
  const paddedLen = (((bytes.length + 8) >> 6) + 1) << 6
  const buffer = new Uint8Array(paddedLen)
  buffer.set(bytes)
  buffer[bytes.length] = 0x80
  const view = new DataView(buffer.buffer)
  view.setUint32(paddedLen - 8, bitLen >>> 0, true)
  view.setUint32(paddedLen - 4, Math.floor(bitLen / 0x100000000), true)

  const s = [
    7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22,
    5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20,
    4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23,
    6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21
  ]
  const k = new Uint32Array(64)
  for (let i = 0; i < 64; i += 1) {
    k[i] = Math.floor(Math.abs(Math.sin(i + 1)) * 0x100000000) >>> 0
  }

  let a0 = 0x67452301
  let b0 = 0xefcdab89
  let c0 = 0x98badcfe
  let d0 = 0x10325476

  for (let offset = 0; offset < paddedLen; offset += 64) {
    const m = new Uint32Array(16)
    for (let j = 0; j < 16; j += 1) {
      m[j] = view.getUint32(offset + j * 4, true)
    }
    let a = a0
    let b = b0
    let c = c0
    let d = d0
    for (let i = 0; i < 64; i += 1) {
      let f = 0
      let g = 0
      if (i < 16) {
        f = (b & c) | (~b & d)
        g = i
      } else if (i < 32) {
        f = (d & b) | (~d & c)
        g = (5 * i + 1) % 16
      } else if (i < 48) {
        f = b ^ c ^ d
        g = (3 * i + 5) % 16
      } else {
        f = c ^ (b | ~d)
        g = (7 * i) % 16
      }
      const sum = (a + f + k[i] + m[g]) >>> 0
      a = d
      d = c
      c = b
      b = (b + ((sum << s[i]) | (sum >>> (32 - s[i])))) >>> 0
    }
    a0 = (a0 + a) >>> 0
    b0 = (b0 + b) >>> 0
    c0 = (c0 + c) >>> 0
    d0 = (d0 + d) >>> 0
  }

  const out = new Uint8Array(16)
  const outView = new DataView(out.buffer)
  outView.setUint32(0, a0, true)
  outView.setUint32(4, b0, true)
  outView.setUint32(8, c0, true)
  outView.setUint32(12, d0, true)
  return Array.from(out).map((b) => b.toString(16).padStart(2, '0')).join('')
}

export { copyTextOffline } from '../ui/lib/clipboard'

/** 递归按 Key 排序 JSON 对象（方便对齐比较与阅读）。 */
export function sortJsonKeys(value: unknown): unknown {
  if (Array.isArray(value)) {
    return value.map(sortJsonKeys)
  }
  if (value !== null && typeof value === 'object') {
    const rec = value as Record<string, unknown>
    const sorted: Record<string, unknown> = {}
    Object.keys(rec).sort().forEach((k) => {
      sorted[k] = sortJsonKeys(rec[k])
    })
    return sorted
  }
  return value
}

/** Unicode 转义编码（中文/非 ASCII → \uXXXX）。 */
export function encodeUnicode(input: string): string {
  return Array.from(String(input ?? '')).map((ch) => {
    const code = ch.charCodeAt(0)
    if (code > 127) {
      return `\\u${code.toString(16).padStart(4, '0')}`
    }
    return ch
  }).join('')
}

/** Unicode 转义解码（\uXXXX / \u{XXXXX} → 原文）。 */
export function decodeUnicode(input: string): string {
  return String(input ?? '')
    .replace(/\\u\{([0-9a-fA-F]+)\}/g, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
    .replace(/\\u([0-9a-fA-F]{4})/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)))
}

/** HTML 实体编码。 */
export function encodeHtmlEntities(input: string): string {
  return String(input ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}

/** HTML 实体解码（支持常见命名实体与十进制/十六进制数字实体）。 */
export function decodeHtmlEntities(input: string): string {
  const map: Record<string, string> = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#39;': "'",
    '&apos;': "'",
    '&nbsp;': ' '
  }
  return String(input ?? '')
    .replace(/&(amp|lt|gt|quot|apos|nbsp);|&#39;/g, (m) => map[m] ?? m)
    .replace(/&#x([0-9a-fA-F]+);/g, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
    .replace(/&#(\d+);/g, (_, dec) => String.fromCodePoint(parseInt(dec, 10)))
}

export interface DecodedJwtResult {
  header: Record<string, unknown>
  payload: Record<string, unknown>
  signature: string
  timestamps: Array<{ field: string; unix: number; formatted: string }>
}

/** 本地离线解析 JWT（只解码 Header/Payload，不校验服务端签名）。 */
export function decodeJwtOffline(token: string, offsetHours = 8): DecodedJwtResult {
  const raw = String(token || '').trim().replace(/^Bearer\s+/i, '')
  const parts = raw.split('.')
  if (parts.length < 2) {
    throw new Error('不是合法的 JWT（需包含 Header.Payload.Signature）')
  }
  const header = JSON.parse(decodeBase64Utf8(parts[0], true)) as Record<string, unknown>
  const payload = JSON.parse(decodeBase64Utf8(parts[1], true)) as Record<string, unknown>
  const timestamps: Array<{ field: string; unix: number; formatted: string }> = []
  ;['iat', 'exp', 'nbf', 'auth_time'].forEach((field) => {
    const val = payload[field]
    if (typeof val === 'number' && Number.isFinite(val)) {
      timestamps.push({ field, unix: val, formatted: formatTimestampInOffset(val, offsetHours) })
    }
  })
  return {
    header,
    payload,
    signature: parts[2] || '',
    timestamps
  }
}

export interface RegexMatchItem {
  index: number
  match: string
  groups: string[]
}

/** 本地正则测试：返回所有匹配项及捕获组（限制最大 500 条防止零宽死循环）。 */
export function runRegexTest(pattern: string, flags: string, text: string): RegexMatchItem[] {
  if (!pattern) return []
  const safeFlags = flags.replace(/[^gimsuy]/g, '')
  const regex = new RegExp(pattern, safeFlags)
  const results: RegexMatchItem[] = []
  if (!safeFlags.includes('g')) {
    const m = regex.exec(text)
    if (m) {
      results.push({ index: m.index, match: m[0], groups: m.slice(1).map((g) => g ?? '') })
    }
    return results
  }
  let m: RegExpExecArray | null
  let guard = 0
  while ((m = regex.exec(text)) !== null && guard < 500) {
    guard += 1
    results.push({ index: m.index, match: m[0], groups: m.slice(1).map((g) => g ?? '') })
    if (m[0].length === 0) {
      regex.lastIndex += 1
    }
  }
  return results
}

/** 纯 JS SHA-256（兼容 HTTP 非安全上下文，不依赖 crypto.subtle）。 */
export function sha256HexSync(input: string): string {
  const bytes = new TextEncoder().encode(String(input ?? ''))
  const bitLen = bytes.length * 8
  const paddedLen = (((bytes.length + 9) + 63) >> 6) << 6
  const buf = new Uint8Array(paddedLen)
  buf.set(bytes)
  buf[bytes.length] = 0x80
  const view = new DataView(buf.buffer)
  view.setUint32(paddedLen - 8, Math.floor(bitLen / 0x100000000), false)
  view.setUint32(paddedLen - 4, bitLen >>> 0, false)

  const K = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
  ]
  const H = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]
  const W = new Uint32Array(64)
  const rotr = (x: number, n: number) => (x >>> n) | (x << (32 - n))

  for (let offset = 0; offset < paddedLen; offset += 64) {
    for (let i = 0; i < 16; i += 1) W[i] = view.getUint32(offset + i * 4, false)
    for (let i = 16; i < 64; i += 1) {
      const s0 = rotr(W[i - 15], 7) ^ rotr(W[i - 15], 18) ^ (W[i - 15] >>> 3)
      const s1 = rotr(W[i - 2], 17) ^ rotr(W[i - 2], 19) ^ (W[i - 2] >>> 10)
      W[i] = (W[i - 16] + s0 + W[i - 7] + s1) >>> 0
    }
    let [a, b, c, d, e, f, g, h] = H
    for (let i = 0; i < 64; i += 1) {
      const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25)
      const ch = (e & f) ^ (~e & g)
      const t1 = (h + S1 + ch + K[i] + W[i]) >>> 0
      const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22)
      const maj = (a & b) ^ (a & c) ^ (b & c)
      const t2 = (S0 + maj) >>> 0
      h = g; g = f; f = e; e = (d + t1) >>> 0
      d = c; c = b; b = a; a = (t1 + t2) >>> 0
    }
    H[0] = (H[0] + a) >>> 0; H[1] = (H[1] + b) >>> 0; H[2] = (H[2] + c) >>> 0; H[3] = (H[3] + d) >>> 0
    H[4] = (H[4] + e) >>> 0; H[5] = (H[5] + f) >>> 0; H[6] = (H[6] + g) >>> 0; H[7] = (H[7] + h) >>> 0
  }
  return H.map((v) => v.toString(16).padStart(8, '0')).join('')
}

/** 计算 SHA-256 / SHA-1（优先 WebCrypto，HTTP 环境下 SHA-256 自动走纯 JS 回退）。 */
export async function shaHex(input: string, algorithm: 'SHA-256' | 'SHA-1' = 'SHA-256'): Promise<string> {
  if (typeof crypto !== 'undefined' && crypto.subtle?.digest) {
    try {
      const bytes = new TextEncoder().encode(String(input ?? ''))
      const digest = await crypto.subtle.digest(algorithm, bytes)
      return Array.from(new Uint8Array(digest)).map((b) => b.toString(16).padStart(2, '0')).join('')
    } catch {
      // fallback below
    }
  }
  if (algorithm === 'SHA-256') {
    return sha256HexSync(input)
  }
  return ''
}

export const CRONTAB_PRESETS: Array<{ label: string; expression: string; note: string }> = [
  { label: '每分钟', expression: '* * * * *', note: '每 1 分钟执行' },
  { label: '每 5 分钟', expression: '*/5 * * * *', note: '0, 5, 10... 分' },
  { label: '每 15 分钟', expression: '*/15 * * * *', note: '每刻钟执行' },
  { label: '每小时整点', expression: '0 * * * *', note: '@hourly' },
  { label: '每天 00:00', expression: '0 0 * * *', note: '@daily' },
  { label: '每天 09:00', expression: '0 9 * * *', note: '每日早间报表' },
  { label: '工作日 09:30', expression: '30 9 * * 1-5', note: '周一至周五' },
  { label: '每周一 09:00', expression: '0 9 * * 1', note: '周报汇总' },
  { label: '每月 1 号 00:00', expression: '0 0 1 * *', note: '@monthly' },
  { label: '每年 1 月 1 日', expression: '0 0 1 1 *', note: '@yearly' }
]

/* ==================== 服务端账号与订单分表计算（与 PHP sprintf('%u', crc32(...)) 比特一致） ==================== */

const CRC32_TABLE = (() => {
  const table = new Uint32Array(256)
  for (let i = 0; i < 256; i += 1) {
    let c = i
    for (let k = 0; k < 8; k += 1) {
      c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1)
    }
    table[i] = c >>> 0
  }
  return table
})()

function toUtf8Bytes(input: string): Uint8Array {
  if (typeof TextEncoder !== 'undefined') {
    return new TextEncoder().encode(input)
  }
  const encoded = unescape(encodeURIComponent(input))
  const bytes = new Uint8Array(encoded.length)
  for (let i = 0; i < encoded.length; i += 1) {
    bytes[i] = encoded.charCodeAt(i)
  }
  return bytes
}

/** 计算与 PHP `sprintf('%u', crc32($str))` 完全一致的无符号 32 位 IEEE CRC32。 */
export function crc32Unsigned(input: string): number {
  const bytes = toUtf8Bytes(input)
  let crc = 0xffffffff
  for (let i = 0; i < bytes.length; i += 1) {
    crc = CRC32_TABLE[(crc ^ bytes[i]) & 0xff] ^ (crc >>> 8)
  }
  return (crc ^ 0xffffffff) >>> 0
}

export function formatShardIndex(index: number, padWidth = 2): string {
  return String(index).padStart(padWidth, '0')
}

function sqlQuote(value: string): string {
  return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
}

export interface ShardTableResult {
  key: string
  label: string
  service: 'app-service' | 'custom'
  table: string
  tableIndex: number
  tableSuffix: string
  tableCount: number
  hashInput: string
  crc32: number | null
  formula: string
  sql: string
  note?: string
}

export interface HwThirdLoginTypeOption {
  value: string
  label: string
  thirdIdHint: string
  note?: string
}

/** 与 app-service `HandlerLoginType.php` 100% 同源的全部 19 种第三方/账号映射类型。 */
export const HW_THIRD_LOGIN_TYPES: HwThirdLoginTypeOption[] = [
  { value: 'email_reg', label: '邮箱注册 (email_reg)', thirdIdHint: '邮箱地址（自动转小写）', note: 'EmailRegService::normalizeEmail 自动 trim + 转小写' },
  { value: 'account', label: '自建账号 (account)', thirdIdHint: '玩家账号名（4~30位）' },
  { value: 'gg', label: 'Google (gg)', thirdIdHint: 'Google sub' },
  { value: 'gp', label: 'Google Play (gp)', thirdIdHint: 'Google Play playerId' },
  { value: 'fb', label: 'Facebook (fb)', thirdIdHint: 'FB token_for_business' },
  { value: 'ap', label: 'Apple (ap)', thirdIdHint: 'Apple sub' },
  { value: 'token', label: '游客设备绑定 (token)', thirdIdHint: '{did}^{app_id}', note: 'LoginUtil::bindDeviceThirdId 拼接格式为 did^app_id' },
  { value: 'transfer', label: '引继/转移码 (transfer)', thirdIdHint: '引继码 third_id' },
  { value: 'fbdid', label: 'FB iOS 异常设备 (fbdid)', thirdIdHint: 'fbdid:{did}', note: '锚点 iOS FB 登录异常兼容格式 fbdid:{did}' },
  { value: 'fbinstant', label: 'FB Instant (fbinstant)', thirdIdHint: 'FB token_for_business' },
  { value: 'dmm', label: 'DMM (dmm)', thirdIdHint: 'dmm_id' },
  { value: 'steam', label: 'Steam (steam)', thirdIdHint: 'steam_id' },
  { value: 'huawei', label: '华为 (huawei)', thirdIdHint: 'Huawei open_id' },
  { value: 'taptap', label: 'TapTap (taptap)', thirdIdHint: 'TapTap openid' },
  { value: 'qoo', label: 'QooApp (qoo)', thirdIdHint: 'QooApp user_id' },
  { value: 'toss', label: 'Toss (toss)', thirdIdHint: 'toss_id' },
  { value: 'vk', label: 'VK (vk)', thirdIdHint: 'VK user_key' },
  { value: 'tiktok', label: 'TikTok (tiktok)', thirdIdHint: 'TikTok open_id' },
  { value: 'wechat', label: '微信 (wechat)', thirdIdHint: '微信 open_id' }
]

/** 海外用户主表：hwflow_user00 ~ hwflow_user63（crc32(user_id . uapp_id) % 64）。 */
export function resolveHwUserShard(userId: string, uappId: string): ShardTableResult {
  const uid = userId.trim()
  const uapp = uappId.trim()
  const hashInput = `${uid}${uapp}`
  const crc = crc32Unsigned(hashInput)
  const index = crc % 64
  const suffix = formatShardIndex(index, 2)
  const table = `hwflow_user${suffix}`
  return {
    key: 'hwflow_user',
    label: '海外用户主表',
    service: 'app-service',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: 64,
    hashInput,
    crc32: crc,
    formula: `crc32(user_id + uapp_id) % 64`,
    sql: `SELECT * FROM ${table} WHERE user_id = ${sqlQuote(uid)} AND uapp_id = ${sqlQuote(uapp)} LIMIT 1;`
  }
}

/** 推算传给研发的本平台 UID 格式参考（与 UserModel::userIdWithUappid 一致）。 */
export function formatHwPlatformUid(userId: string, uappId: string): string {
  const uid = userId.trim()
  const uapp = uappId.trim()
  if (!uid || !uapp) return ''
  const numPart = Number(uapp.slice(1))
  if (Number.isFinite(numPart) && numPart >= 1000212) {
    return `${uid}-${Math.trunc(numPart)}`
  }
  return `${uid}^${uapp}`
}

/** 海外第三方/邮箱/账号/设备映射表：hwflow_user_third00 ~ hwflow_user_third15（crc32(uapp_id . type . third_id) % 16）。 */
export function resolveHwUserThirdShard(
  uappId: string,
  type: string,
  thirdId: string,
  options: { normalizeEmail?: boolean } = {}
): ShardTableResult {
  const uapp = uappId.trim()
  const normalizedType = type.trim()
  let tid = thirdId.trim()
  if (normalizedType === 'email_reg' && options.normalizeEmail !== false) {
    tid = tid.toLowerCase()
  }
  const hashInput = `${uapp}${normalizedType}${tid}`
  const crc = crc32Unsigned(hashInput)
  const index = crc % 16
  const suffix = formatShardIndex(index, 2)
  const table = `hwflow_user_third${suffix}`
  return {
    key: 'hwflow_user_third',
    label: '海外第三方/账号映射表',
    service: 'app-service',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: 16,
    hashInput,
    crc32: crc,
    formula: `crc32(uapp_id + type + third_id) % 16`,
    sql: `SELECT * FROM ${table} WHERE uapp_id = ${sqlQuote(uapp)} AND type = ${sqlQuote(normalizedType)} AND third_id = ${sqlQuote(tid)} LIMIT 1;`,
    note: normalizedType === 'email_reg' && thirdId.trim() !== tid
      ? `已按服务端规则转小写：${tid}`
      : undefined
  }
}

/** 海外订单表（按 user_id）：hwflow_order00 ~ hwflow_order15（crc32(user_id) % 16）。 */
export function resolveHwOrderByUidShard(userId: string): ShardTableResult {
  const uid = userId.trim()
  const crc = crc32Unsigned(uid)
  const index = crc % 16
  const suffix = formatShardIndex(index, 2)
  const table = `hwflow_order${suffix}`
  return {
    key: 'hwflow_order_uid',
    label: '海外订单表（按 user_id）',
    service: 'app-service',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: 16,
    hashInput: uid,
    crc32: crc,
    formula: `crc32(user_id) % 16`,
    sql: `SELECT * FROM ${table} WHERE user_id = ${sqlQuote(uid)} ORDER BY id DESC LIMIT 20;`
  }
}

/** 海外订单表（按 order_sn）：hwflow_order + substr(order_sn, -2)。 */
export function resolveHwOrderByOrderSnShard(orderSn: string): ShardTableResult | null {
  const sn = orderSn.trim()
  if (sn.length < 2) return null
  const suffix = sn.slice(-2)
  if (!/^\d{2}$/.test(suffix)) {
    return null
  }
  const index = Number(suffix)
  const table = `hwflow_order${suffix}`
  const prefix = sn.slice(0, 2)
  return {
    key: 'hwflow_order_sn',
    label: '海外订单表（按 order_sn）',
    service: 'app-service',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: 16,
    hashInput: sn,
    crc32: null,
    formula: `substr(order_sn, -2)`,
    sql: `SELECT * FROM ${table} WHERE order_sn = ${sqlQuote(sn)} LIMIT 1;`,
    note: `订单前缀：${prefix}${index >= 16 ? '（注意：后两位超过 15，请核对是否为有效海外订单号）' : ''}`
  }
}

/** 海外支付单号映射表：hwflow_pay2order00 ~ hwflow_pay2order15（crc32(pay_type . pay_sn) % 16）。 */
export function resolveHwPay2OrderShard(payType: string, paySn: string): ShardTableResult {
  const pt = payType.trim()
  const ps = paySn.trim()
  const hashInput = `${pt}${ps}`
  const crc = crc32Unsigned(hashInput)
  const index = crc % 16
  const suffix = formatShardIndex(index, 2)
  const table = `hwflow_pay2order${suffix}`
  return {
    key: 'hwflow_pay2order',
    label: '海外支付单号映射表',
    service: 'app-service',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: 16,
    hashInput,
    crc32: crc,
    formula: `crc32(pay_type + pay_sn) % 16`,
    sql: `SELECT * FROM ${table} WHERE pay_type = ${sqlQuote(pt)} AND pay_sn = ${sqlQuote(ps)} LIMIT 1;`
  }
}

/** 通用 CRC32 取模分表计算器。 */
export function resolveCustomCrc32Shard(
  tablePrefix: string,
  hashInput: string,
  tableCount: number,
  padWidth = 2
): ShardTableResult {
  const safeCount = Math.max(1, Math.floor(Number(tableCount) || 16))
  const safePad = Math.max(0, Math.min(6, Math.floor(Number(padWidth) || 0)))
  const crc = crc32Unsigned(hashInput)
  const index = crc % safeCount
  const suffix = safePad > 0 ? formatShardIndex(index, safePad) : String(index)
  const table = `${tablePrefix.trim()}${suffix}`
  return {
    key: 'custom_crc32',
    label: '自定义 CRC32 分表',
    service: 'custom',
    table,
    tableIndex: index,
    tableSuffix: suffix,
    tableCount: safeCount,
    hashInput,
    crc32: crc,
    formula: `crc32(key) % ${safeCount}`,
    sql: `SELECT * FROM ${table} LIMIT 20;`
  }
}
