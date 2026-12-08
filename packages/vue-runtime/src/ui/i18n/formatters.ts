/**
 * Timezone, number, and currency formatting utilities layered on top of FlowDesk i18n.
 * Uses native Intl APIs with safe fallbacks so overseas multi-region ops can inspect
 * timestamps and revenue metrics in their chosen timezone and locale.
 */
import { readonly, shallowRef } from 'vue'
import type { FlowDeskLocaleCode } from './locale'

export interface FlowDeskTimezoneOption {
  value: string
  label: string
  offsetHint: string
}

export const FLOWDESK_TIMEZONE_OPTIONS: ReadonlyArray<FlowDeskTimezoneOption> = [
  { value: 'Asia/Shanghai', label: '北京时间 (Asia/Shanghai)', offsetHint: 'UTC+8' },
  { value: 'UTC', label: '协调世界时 (UTC)', offsetHint: 'UTC+0' },
  { value: 'America/Los_Angeles', label: '美西太平洋 (Los Angeles)', offsetHint: 'UTC-8/-7' },
  { value: 'America/New_York', label: '美东时间 (New York)', offsetHint: 'UTC-5/-4' },
  { value: 'Europe/London', label: '伦敦时间 (London)', offsetHint: 'UTC+0/+1' },
  { value: 'Asia/Tokyo', label: '东京时间 (Tokyo)', offsetHint: 'UTC+9' }
]

const TIMEZONE_STORAGE_KEY = 'flowdesk.i18n.timezone'

function isValidTimeZone(tz: string): boolean {
  if (!tz || typeof tz !== 'string') {
    return false
  }
  try {
    new Intl.DateTimeFormat('en-US', { timeZone: tz }).format(0)
    return true
  } catch {
    return false
  }
}

function loadInitialTimeZone(): string {
  try {
    const stored = typeof window !== 'undefined' ? window.localStorage.getItem(TIMEZONE_STORAGE_KEY) : null
    if (stored && isValidTimeZone(stored)) {
      return stored
    }
  } catch {
    // Ignore storage restrictions.
  }
  return 'Asia/Shanghai'
}

const activeTimeZone = shallowRef<string>(loadInitialTimeZone())

/** Reactive read-only ref for the user's currently selected display timezone. */
export function useFlowDeskTimeZone() {
  return {
    timeZone: readonly(activeTimeZone),
    options: FLOWDESK_TIMEZONE_OPTIONS,
    setTimeZone: setFlowDeskTimeZone
  }
}

/** Update and persist the display timezone; invalid IANA names are rejected safely. */
export function setFlowDeskTimeZone(nextTimeZone: string): boolean {
  if (!isValidTimeZone(nextTimeZone)) {
    return false
  }
  activeTimeZone.value = nextTimeZone
  try {
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(TIMEZONE_STORAGE_KEY, nextTimeZone)
    }
  } catch {
    // Ignore storage quota/private-mode errors.
  }
  return true
}

/**
 * Format a Date, Unix timestamp (seconds or ms), or ISO string in the target IANA timezone.
 */
export function formatDateTimeInZone(
  input: Date | number | string | null | undefined,
  options: {
    timeZone?: string
    locale?: FlowDeskLocaleCode
    includeSeconds?: boolean
  } = {}
): string {
  if (input === null || input === undefined || input === '') {
    return ''
  }
  let date: Date
  if (input instanceof Date) {
    date = input
  } else if (typeof input === 'number') {
    // Heuristic: 10-digit Unix timestamps are seconds; 13-digit timestamps are milliseconds.
    const ms = Math.abs(input) < 1e11 ? input * 1000 : input
    date = new Date(ms)
  } else {
    const numeric = Number(input)
    if (Number.isFinite(numeric) && /^\d{10,13}$/.test(input.trim())) {
      const ms = Math.abs(numeric) < 1e11 ? numeric * 1000 : numeric
      date = new Date(ms)
    } else {
      date = new Date(input)
    }
  }
  if (Number.isNaN(date.getTime())) {
    return String(input)
  }

  const tz = options.timeZone && isValidTimeZone(options.timeZone)
    ? options.timeZone
    : activeTimeZone.value
  const locale = options.locale || 'zh-CN'
  const parts = new Intl.DateTimeFormat(locale, {
    timeZone: tz,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    ...(options.includeSeconds !== false ? { second: '2-digit' } : {}),
    hour12: false
  }).formatToParts(date)

  const pick = (type: string) => parts.find((p) => p.type === type)?.value || '00'
  const ymd = `${pick('year')}-${pick('month')}-${pick('day')}`
  const hm = `${pick('hour')}:${pick('minute')}`
  return options.includeSeconds !== false ? `${ymd} ${hm}:${pick('second')}` : `${ymd} ${hm}`
}

/** Format a numeric value with locale grouping and fixed/bounded fraction digits. */
export function formatNumberLocale(
  value: number | string | null | undefined,
  options: {
    locale?: FlowDeskLocaleCode
    maximumFractionDigits?: number
    minimumFractionDigits?: number
  } = {}
): string {
  if (value === null || value === undefined || value === '') {
    return ''
  }
  const num = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(num)) {
    return String(value)
  }
  const minDigits = Math.max(0, options.minimumFractionDigits ?? 0)
  const maxDigits = Math.max(minDigits, options.maximumFractionDigits ?? Math.max(2, minDigits))
  return new Intl.NumberFormat(options.locale || 'en-US', {
    maximumFractionDigits: maxDigits,
    minimumFractionDigits: minDigits
  }).format(num)
}

/** Format a monetary amount using ISO-4217 currency code (e.g. USD, CNY, JPY, EUR). */
export function formatCurrencyLocale(
  amount: number | string | null | undefined,
  currency = 'USD',
  options: {
    locale?: FlowDeskLocaleCode
    maximumFractionDigits?: number
  } = {}
): string {
  if (amount === null || amount === undefined || amount === '') {
    return ''
  }
  const num = typeof amount === 'number' ? amount : Number(amount)
  if (!Number.isFinite(num)) {
    return String(amount)
  }
  const code = String(currency || 'USD').trim().toUpperCase()
  try {
    return new Intl.NumberFormat(options.locale || 'en-US', {
      style: 'currency',
      currency: code,
      ...(options.maximumFractionDigits !== undefined
        ? { maximumFractionDigits: options.maximumFractionDigits }
        : {})
    }).format(num)
  } catch {
    return `${code} ${formatNumberLocale(num, options)}`
  }
}
