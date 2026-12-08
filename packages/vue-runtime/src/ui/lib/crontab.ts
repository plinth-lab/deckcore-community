/** UI 层独立的 POSIX Cron 解析器，与 devToolbox 的既有行为保持一致。 */

/** 单个字段的取值范围、中文解释与校验结果。 */
export interface CrontabFieldInfo {
  key: 'minute' | 'hour' | 'dayOfMonth' | 'month' | 'dayOfWeek'
  label: string
  raw: string
  range: string
  description: string
  valid: boolean
  error?: string
}

/** 固定时区下的一次触发时间及相对时间说明。 */
export interface CrontabNextRun {
  timestampMs: number
  formatted: string
  weekday: string
  relative: string
}

/** 纯解析结果；校验失败时不生成触发时间。 */
export interface CrontabParseResult {
  valid: boolean
  error?: string
  expression: string
  normalized: string
  summary: string
  fields: CrontabFieldInfo[]
  nextRuns: CrontabNextRun[]
}

/** 常用 POSIX 五字段表达式，供可视化编辑器直接选择。 */
export const CRON_QUICK_PRESETS = [
  { label: '每分钟', expression: '* * * * *' },
  { label: '每5分钟', expression: '*/5 * * * *' },
  { label: '每小时整点', expression: '0 * * * *' },
  { label: '每天 00:00', expression: '0 0 * * *' },
  { label: '工作日 09:30', expression: '30 9 * * 1-5' },
  { label: '每周一 08:00', expression: '0 8 * * 1' },
  { label: '每月1日 00:00', expression: '0 0 1 * *' }
] as const

/** Linux cron 支持的周期宏；@reboot 在解析器中单独处理。 */
export const CRON_NICKNAMES: Record<string, string> = {
  '@yearly': '0 0 1 1 *',
  '@annually': '0 0 1 1 *',
  '@monthly': '0 0 1 * *',
  '@weekly': '0 0 * * 0',
  '@daily': '0 0 * * *',
  '@midnight': '0 0 * * *',
  '@hourly': '0 * * * *'
}

const CRON_MONTH_NAMES: Record<string, number> = {
  JAN: 1, FEB: 2, MAR: 3, APR: 4, MAY: 5, JUN: 6,
  JUL: 7, AUG: 8, SEP: 9, OCT: 10, NOV: 11, DEC: 12
}

const CRON_DOW_NAMES: Record<string, number> = {
  SUN: 0, MON: 1, TUE: 2, WED: 3, THU: 4, FRI: 5, SAT: 6
}

const WEEKDAY_CN = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']

function parseCronTokenValue(token: string, min: number, max: number, kind: CrontabFieldInfo['key']): number {
  const upper = token.trim().toUpperCase()
  if (kind === 'month' && CRON_MONTH_NAMES[upper] !== undefined) {
    return CRON_MONTH_NAMES[upper]
  }
  if (kind === 'dayOfWeek' && CRON_DOW_NAMES[upper] !== undefined) {
    return CRON_DOW_NAMES[upper]
  }
  if (!/^\d+$/.test(upper)) {
    throw new Error(`非法数值 "${token}"`)
  }
  let num = Number(upper)
  if (kind === 'dayOfWeek' && num === 7) {
    num = 0
  }
  if (num < min || num > max) {
    throw new Error(`数值 ${token} 超出范围 ${min}-${max}`)
  }
  return num
}

function parseCronField(
  raw: string,
  min: number,
  max: number,
  kind: CrontabFieldInfo['key']
): { values: number[]; isWildcard: boolean } {
  const trimmed = raw.trim()
  if (!trimmed) {
    throw new Error('字段不能为空')
  }
  const set = new Set<number>()
  const parts = trimmed.split(',')
  for (const part of parts) {
    const seg = part.trim()
    if (!seg) throw new Error(`存在空分段 "${raw}"`)
    const slashParts = seg.split('/')
    if (slashParts.length > 2) throw new Error(`步长语法错误 "${seg}"`)
    const rangePart = slashParts[0]
    let step = 1
    if (slashParts.length === 2) {
      if (!/^\d+$/.test(slashParts[1])) throw new Error(`非法步长 "${slashParts[1]}"`)
      step = Number(slashParts[1])
      if (step <= 0) throw new Error('步长必须大于 0')
    }
    let start = min
    let end = max
    if (rangePart === '*') {
      start = min
      end = max
    } else if (rangePart.includes('-')) {
      const bounds = rangePart.split('-')
      if (bounds.length !== 2) throw new Error(`范围语法错误 "${rangePart}"`)
      const a = parseCronTokenValue(bounds[0], min, max, kind)
      const b = parseCronTokenValue(bounds[1], min, max, kind)
      if (kind === 'dayOfWeek' && bounds[1].trim() === '7' && a <= 6) {
        for (let v = a; v <= 6; v += step) set.add(v)
        if ((7 - a) % step === 0) set.add(0)
        continue
      }
      if (a > b) throw new Error(`范围起点 ${a} 不能大于终点 ${b}`)
      start = a
      end = b
    } else {
      const single = parseCronTokenValue(rangePart, min, max, kind)
      if (slashParts.length === 2) {
        start = single
        end = max
      } else {
        set.add(single)
        continue
      }
    }
    for (let v = start; v <= end; v += step) {
      set.add(v)
    }
  }
  const values = Array.from(set).sort((a, b) => a - b)
  if (values.length === 0) {
    throw new Error('未匹配任何有效值')
  }
  return { values, isWildcard: trimmed === '*' }
}

function describeCronField(raw: string, kind: CrontabFieldInfo['key']): string {
  const t = raw.trim()
  const unitMap: Record<CrontabFieldInfo['key'], string> = {
    minute: '分钟',
    hour: '小时',
    dayOfMonth: '日',
    month: '月',
    dayOfWeek: '星期'
  }
  if (t === '*') {
    return kind === 'dayOfWeek' ? '每天（不限星期）' : `每${unitMap[kind]}`
  }
  const stepMatch = /^\*\/(\d+)$/.exec(t)
  if (stepMatch) {
    return `每隔 ${stepMatch[1]} ${unitMap[kind]}`
  }
  const fmtVal = (val: string) => {
    const upper = val.toUpperCase()
    if (kind === 'dayOfWeek') {
      const num = CRON_DOW_NAMES[upper] !== undefined ? CRON_DOW_NAMES[upper] : Number(upper) === 7 ? 0 : Number(upper)
      return WEEKDAY_CN[num] ?? val
    }
    if (kind === 'month') {
      const num = CRON_MONTH_NAMES[upper] !== undefined ? CRON_MONTH_NAMES[upper] : Number(upper)
      return `${num}月`
    }
    if (kind === 'dayOfMonth') return `${val}号`
    if (kind === 'hour') return `${val.padStart(2, '0')}点`
    return `${val.padStart(2, '0')}分`
  }
  const rangeMatch = /^([A-Za-z0-9]+)-([A-Za-z0-9]+)(?:\/(\d+))?$/.exec(t)
  if (rangeMatch) {
    const base = `${fmtVal(rangeMatch[1])}至${fmtVal(rangeMatch[2])}`
    return rangeMatch[3] ? `${base}每隔 ${rangeMatch[3]} ${unitMap[kind]}` : base
  }
  if (/^[A-Za-z0-9]+(,[A-Za-z0-9]+)*$/.test(t)) {
    return `第 ${t.split(',').map(fmtVal).join('、')}`
  }
  return `自定义规则（${t}）`
}

function buildCrontabSummary(
  tokens: [string, string, string, string, string],
  parsed: {
    minute: { values: number[]; isWildcard: boolean }
    hour: { values: number[]; isWildcard: boolean }
    dayOfMonth: { values: number[]; isWildcard: boolean }
    month: { values: number[]; isWildcard: boolean }
    dayOfWeek: { values: number[]; isWildcard: boolean }
  }
): string {
  const [minRaw, hourRaw, domRaw, monRaw, dowRaw] = tokens
  const dateParts: string[] = []
  if (!parsed.month.isWildcard) {
    dateParts.push(describeCronField(monRaw, 'month'))
  }
  if (!parsed.dayOfMonth.isWildcard && !parsed.dayOfWeek.isWildcard) {
    dateParts.push(`每月${describeCronField(domRaw, 'dayOfMonth')}或${describeCronField(dowRaw, 'dayOfWeek')}`)
  } else if (!parsed.dayOfMonth.isWildcard) {
    dateParts.push(`每月 ${describeCronField(domRaw, 'dayOfMonth')}`)
  } else if (!parsed.dayOfWeek.isWildcard) {
    dateParts.push(`每${describeCronField(dowRaw, 'dayOfWeek')}`)
  }

  let timePart = ''
  const minStep = /^\*\/(\d+)$/.exec(minRaw)
  const hourStep = /^\*\/(\d+)$/.exec(hourRaw)
  if (minRaw === '*' && hourRaw === '*') {
    timePart = '每分钟'
  } else if (minStep && hourRaw === '*') {
    timePart = `每隔 ${minStep[1]} 分钟`
  } else if (hourStep && /^\d+$/.test(minRaw)) {
    timePart = `每隔 ${hourStep[1]} 小时的第 ${minRaw.padStart(2, '0')} 分`
  } else if (/^\d+$/.test(minRaw) && hourRaw === '*') {
    timePart = `每小时第 ${minRaw.padStart(2, '0')} 分`
  } else if (/^\d+$/.test(minRaw) && /^\d+$/.test(hourRaw)) {
    timePart = `${hourRaw.padStart(2, '0')}:${minRaw.padStart(2, '0')}`
  } else if (/^\d+$/.test(minRaw) && !parsed.hour.isWildcard) {
    timePart = `${describeCronField(hourRaw, 'hour')}的第 ${minRaw.padStart(2, '0')} 分`
  } else {
    timePart = `${describeCronField(hourRaw, 'hour')}的 ${describeCronField(minRaw, 'minute')}`
  }

  const prefix = dateParts.length > 0 ? `在 ${dateParts.join('、')} ` : (parsed.hour.isWildcard ? '' : '每天 ')
  return `${prefix}${timePart} 执行`.replace(/\s+/g, ' ').trim()
}

function formatRelativeDelta(deltaMs: number): string {
  const totalMinutes = Math.max(1, Math.round(deltaMs / 60000))
  if (totalMinutes < 60) return `${totalMinutes} 分钟后`
  const hours = Math.floor(totalMinutes / 60)
  const mins = totalMinutes % 60
  if (hours < 24) return mins > 0 ? `${hours} 小时 ${mins} 分钟后` : `${hours} 小时后`
  const days = Math.floor(hours / 24)
  const remHours = hours % 24
  return remHours > 0 ? `${days} 天 ${remHours} 小时后` : `${days} 天后`
}

/**
 * 纯本地解析标准 5 段 Crontab（及 @daily/@hourly 等宏），生成中文语义与未来 N 次触发时间。
 * 遵循 POSIX/Linux cron 规则：当日与星期均非 `*` 时为“或”关系，任一满足即触发。
 */
export function parseCrontab(
  expression: string,
  options: { nowMs?: number; count?: number; offsetMinutes?: number } = {}
): CrontabParseResult {
  const rawExpr = String(expression ?? '').trim()
  const offsetMinutes = options.offsetMinutes ?? 480
  const count = Math.max(1, Math.min(options.count ?? 10, 50))
  const nowMs = options.nowMs ?? Date.now()

  const fieldDefs: Array<{ key: CrontabFieldInfo['key']; label: string; range: string; min: number; max: number }> = [
    { key: 'minute', label: '分钟', range: '0-59', min: 0, max: 59 },
    { key: 'hour', label: '小时', range: '0-23', min: 0, max: 23 },
    { key: 'dayOfMonth', label: '日', range: '1-31', min: 1, max: 31 },
    { key: 'month', label: '月', range: '1-12', min: 1, max: 12 },
    { key: 'dayOfWeek', label: '星期', range: '0-6 (0/7=周日)', min: 0, max: 6 }
  ]

  if (!rawExpr) {
    return {
      valid: false,
      error: '请输入 5 段 Crontab 表达式，例如 */5 * * * *',
      expression: rawExpr,
      normalized: '',
      summary: '',
      fields: fieldDefs.map((d) => ({ key: d.key, label: d.label, raw: '', range: d.range, description: '-', valid: false })),
      nextRuns: []
    }
  }

  const lower = rawExpr.toLowerCase()
  if (lower === '@reboot') {
    return {
      valid: true,
      expression: rawExpr,
      normalized: '@reboot',
      summary: '在系统每次启动时执行一次（无固定周期触发时间）',
      fields: fieldDefs.map((d) => ({ key: d.key, label: d.label, raw: '@reboot', range: d.range, description: '启动时触发', valid: true })),
      nextRuns: []
    }
  }

  const normalized = CRON_NICKNAMES[lower] ?? rawExpr.replace(/\s+/g, ' ')
  const tokens = normalized.split(' ')
  if (tokens.length !== 5) {
    return {
      valid: false,
      error: `标准 Linux Crontab 需要 5 段（分 时 日 月 星期），当前检测到 ${tokens.length} 段`,
      expression: rawExpr,
      normalized,
      summary: '',
      fields: fieldDefs.map((d, i) => ({
        key: d.key,
        label: d.label,
        raw: tokens[i] || '',
        range: d.range,
        description: tokens[i] ? '-' : '缺失',
        valid: Boolean(tokens[i])
      })),
      nextRuns: []
    }
  }

  const parsedMap = {} as Record<CrontabFieldInfo['key'], { values: number[]; isWildcard: boolean }>
  const fields: CrontabFieldInfo[] = []
  let firstError: string | undefined

  fieldDefs.forEach((def, idx) => {
    const token = tokens[idx]
    try {
      const res = parseCronField(token, def.min, def.max, def.key)
      parsedMap[def.key] = res
      fields.push({
        key: def.key,
        label: def.label,
        raw: token,
        range: def.range,
        description: describeCronField(token, def.key),
        valid: true
      })
    } catch (err) {
      const msg = err instanceof Error ? err.message : '语法错误'
      if (!firstError) firstError = `${def.label}字段错误：${msg}`
      fields.push({
        key: def.key,
        label: def.label,
        raw: token,
        range: def.range,
        description: msg,
        valid: false,
        error: msg
      })
    }
  })

  if (firstError) {
    return {
      valid: false,
      error: firstError,
      expression: rawExpr,
      normalized,
      summary: '',
      fields,
      nextRuns: []
    }
  }

  const summary = buildCrontabSummary(
    tokens as [string, string, string, string, string],
    parsedMap
  )

  const monthSet = new Set(parsedMap.month.values)
  const domSet = new Set(parsedMap.dayOfMonth.values)
  const dowSet = new Set(parsedMap.dayOfWeek.values)
  const hourValues = parsedMap.hour.values
  const minuteValues = parsedMap.minute.values
  const domWild = parsedMap.dayOfMonth.isWildcard
  const dowWild = parsedMap.dayOfWeek.isWildcard

  // 在目标时区下按“年 -> 月 -> 日 -> 时 -> 分”跳转计算，避免逐分钟暴力循环
  const offsetMs = offsetMinutes * 60000
  const startLocalMs = Math.floor((nowMs + offsetMs) / 60000) * 60000 + 60000
  const cursor = new Date(startLocalMs)
  const maxYear = cursor.getUTCFullYear() + 5
  const nextRuns: CrontabNextRun[] = []

  const dayMatches = (y: number, m: number, d: number): boolean => {
    const dow = new Date(Date.UTC(y, m - 1, d)).getUTCDay()
    if (domWild && dowWild) return true
    if (domWild) return dowSet.has(dow)
    if (dowWild) return domSet.has(d)
    return domSet.has(d) || dowSet.has(dow)
  }

  let iterGuard = 0
  while (nextRuns.length < count && cursor.getUTCFullYear() <= maxYear && iterGuard < 50000) {
    iterGuard += 1
    const year = cursor.getUTCFullYear()
    const month = cursor.getUTCMonth() + 1
    if (!monthSet.has(month)) {
      cursor.setUTCMonth(cursor.getUTCMonth() + 1, 1)
      cursor.setUTCHours(0, 0, 0, 0)
      continue
    }
    const day = cursor.getUTCDate()
    if (!dayMatches(year, month, day)) {
      cursor.setUTCDate(day + 1)
      cursor.setUTCHours(0, 0, 0, 0)
      continue
    }
    const curHour = cursor.getUTCHours()
    const nextHour = hourValues.find((h) => h >= curHour)
    if (nextHour === undefined) {
      cursor.setUTCDate(day + 1)
      cursor.setUTCHours(0, 0, 0, 0)
      continue
    }
    if (nextHour > curHour) {
      cursor.setUTCHours(nextHour, minuteValues[0], 0, 0)
    }
    const curMin = cursor.getUTCMinutes()
    const nextMin = minuteValues.find((m) => m >= curMin)
    if (nextMin === undefined) {
      cursor.setUTCHours(curHour + 1, 0, 0, 0)
      continue
    }
    cursor.setUTCMinutes(nextMin, 0, 0)
    const runUtcMs = cursor.getTime() - offsetMs
    const pad = (n: number) => String(n).padStart(2, '0')
    const dow = cursor.getUTCDay()
    nextRuns.push({
      timestampMs: runUtcMs,
      formatted: `${cursor.getUTCFullYear()}-${pad(cursor.getUTCMonth() + 1)}-${pad(cursor.getUTCDate())} ${pad(cursor.getUTCHours())}:${pad(cursor.getUTCMinutes())}:00`,
      weekday: WEEKDAY_CN[dow],
      relative: formatRelativeDelta(runUtcMs - nowMs)
    })
    cursor.setUTCMinutes(cursor.getUTCMinutes() + 1, 0, 0)
  }

  return {
    valid: true,
    expression: rawExpr,
    normalized,
    summary,
    fields,
    nextRuns
  }
}

