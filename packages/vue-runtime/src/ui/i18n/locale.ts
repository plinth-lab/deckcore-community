import { computed, getCurrentInstance, inject, provide, readonly, shallowRef, type ComputedRef, type InjectionKey, type Ref } from 'vue'
import { zhCN, type FlowDeskLocaleMessages } from './zhCN'
import { enUS } from './enUS'

export type FlowDeskLocaleCode = 'zh-CN' | 'en-US'

export type FlowDeskLocaleParams = Record<string, string | number | boolean | null | undefined>

export type DeepPartial<T> = {
  [K in keyof T]?: T[K] extends Record<string, unknown> ? DeepPartial<T[K]> : T[K]
}

export type FlowDeskLocaleOverrides = Partial<Record<FlowDeskLocaleCode, DeepPartial<FlowDeskLocaleMessages>>>

export interface FlowDeskLocaleContext {
  locale: Readonly<Ref<FlowDeskLocaleCode>>
  messages: ComputedRef<FlowDeskLocaleMessages>
  setLocale: (next: FlowDeskLocaleCode | string) => void
  t: (key: string, params?: FlowDeskLocaleParams) => string
}

export interface CreateFlowDeskLocaleOptions {
  locale?: FlowDeskLocaleCode | string
  overrides?: FlowDeskLocaleOverrides
}

export const FLOWDESK_LOCALE_BUNDLES: Record<FlowDeskLocaleCode, FlowDeskLocaleMessages> = {
  'zh-CN': zhCN,
  'en-US': enUS
}

export const FLOWDESK_LOCALE_KEY: InjectionKey<FlowDeskLocaleContext> = Symbol('fd-flowdesk-locale')

/** Normalize arbitrary locale tags (e.g. "en", "en_US", "zh-Hans") into supported FlowDesk locale codes. */
export function normalizeFlowDeskLocale(input?: string | null): FlowDeskLocaleCode {
  const raw = String(input ?? '').trim().toLowerCase().replace(/_/g, '-')
  if (raw === 'en' || raw.startsWith('en-')) {
    return 'en-US'
  }
  return 'zh-CN'
}

/** Replace `{placeholder}` tokens using own properties from `params`, leaving missing tokens intact. */
export function interpolateLocaleMessage(template: string, params?: FlowDeskLocaleParams): string {
  if (!params) {
    return template
  }
  return template.replace(/\{([a-zA-Z0-9_.-]+)\}/g, (match, token: string) => {
    if (!Object.prototype.hasOwnProperty.call(params, token)) {
      return match
    }
    const value = params[token]
    if (value === undefined || value === null) {
      return match
    }
    return String(value)
  })
}

function lookupMessageByPath(source: unknown, key: string): string | undefined {
  if (!source || typeof source !== 'object' || !key) {
    return undefined
  }
  const segments = key.split('.')
  let current: unknown = source
  for (let i = 0; i < segments.length; i += 1) {
    const seg = segments[i]
    if (!current || typeof current !== 'object' || !Object.prototype.hasOwnProperty.call(current, seg)) {
      return undefined
    }
    current = (current as Record<string, unknown>)[seg]
  }
  return typeof current === 'string' ? current : undefined
}

function mergeLocaleSection<T extends Record<string, string>>(base: T, override?: Partial<T>): T {
  if (!override) {
    return base
  }
  return { ...base, ...override }
}

function mergeLocaleMessages(
  base: FlowDeskLocaleMessages,
  override?: DeepPartial<FlowDeskLocaleMessages>
): FlowDeskLocaleMessages {
  if (!override) {
    return base
  }
  return {
    common: mergeLocaleSection(base.common, override.common),
    select: mergeLocaleSection(base.select, override.select),
    pagination: mergeLocaleSection(base.pagination, override.pagination),
    table: mergeLocaleSection(base.table, override.table),
    dialog: mergeLocaleSection(base.dialog, override.dialog),
    datePicker: mergeLocaleSection(base.datePicker, override.datePicker),
    errorBoundary: mergeLocaleSection(base.errorBoundary, override.errorBoundary)
  }
}

/** Resolve a dot-path message key with active -> default ('zh-CN') -> key fallback and placeholder interpolation. */
export function resolveLocaleMessage(
  locale: FlowDeskLocaleCode,
  key: string,
  params?: FlowDeskLocaleParams,
  overrides?: FlowDeskLocaleOverrides
): string {
  const activeBundle = FLOWDESK_LOCALE_BUNDLES[locale]
  const fallbackBundle = FLOWDESK_LOCALE_BUNDLES['zh-CN']
  const template =
    lookupMessageByPath(overrides?.[locale], key) ??
    lookupMessageByPath(activeBundle, key) ??
    (locale !== 'zh-CN' ? lookupMessageByPath(overrides?.['zh-CN'], key) : undefined) ??
    (locale !== 'zh-CN' ? lookupMessageByPath(fallbackBundle, key) : undefined) ??
    key
  return interpolateLocaleMessage(template, params)
}

/** Create an isolated reactive locale context with readonly locale ref and explicit mutator. */
export function createFlowDeskLocaleContext(options: CreateFlowDeskLocaleOptions = {}): FlowDeskLocaleContext {
  const locale = shallowRef<FlowDeskLocaleCode>(normalizeFlowDeskLocale(options.locale))
  const overrides = options.overrides

  const messages = computed<FlowDeskLocaleMessages>(() => {
    const code = locale.value
    return mergeLocaleMessages(FLOWDESK_LOCALE_BUNDLES[code], overrides?.[code])
  })

  function setLocale(next: FlowDeskLocaleCode | string) {
    locale.value = normalizeFlowDeskLocale(next)
  }

  function t(key: string, params?: FlowDeskLocaleParams): string {
    return resolveLocaleMessage(locale.value, key, params, overrides)
  }

  return {
    locale: readonly(locale),
    messages,
    setLocale,
    t
  }
}

/** Provide a scoped FlowDesk locale context to descendant components during setup. */
export function provideFlowDeskLocale(
  initialLocale: FlowDeskLocaleCode | string = 'zh-CN',
  overrides?: FlowDeskLocaleOverrides
): FlowDeskLocaleContext {
  const context = createFlowDeskLocaleContext({ locale: initialLocale, overrides })
  provide(FLOWDESK_LOCALE_KEY, context)
  return context
}

/** Inject the nearest provided FlowDesk locale context, falling back to an isolated zh-CN context when absent. */
export function useFlowDeskLocale(fallbackLocale: FlowDeskLocaleCode | string = 'zh-CN'): FlowDeskLocaleContext {
  const injected = getCurrentInstance() ? inject(FLOWDESK_LOCALE_KEY, null) : null
  if (injected) {
    return injected
  }
  return createFlowDeskLocaleContext({ locale: fallbackLocale })
}
