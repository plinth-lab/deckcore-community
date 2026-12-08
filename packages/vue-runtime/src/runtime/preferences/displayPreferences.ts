/** 与业务 Schema 无关、按登录账号保存的页面显示偏好。 */
export interface FlowDeskDisplayPreferences {
  tableFontScale: number
  pageScale: number
}

export const TABLE_FONT_SCALES = [0.85, 1, 1.15, 1.3] as const
export const PAGE_SCALES = [0.85, 1, 1.15] as const
export const FLOWDESK_DISPLAY_PREFERENCES_EVENT = 'flowdesk:display-preferences-change'

export const DEFAULT_DISPLAY_PREFERENCES: FlowDeskDisplayPreferences = {
  tableFontScale: 1,
  pageScale: 1
}

/** 读取并校验账号级显示偏好，非法或旧版本数据统一回退默认档位。 */
export function loadFlowDeskDisplayPreferences(storage: Storage, subjectCacheKey = '') {
  try {
    const raw = storage.getItem(displayPreferenceStorageKey(subjectCacheKey))
    return raw ? normalizeFlowDeskDisplayPreferences(JSON.parse(raw)) : { ...DEFAULT_DISPLAY_PREFERENCES }
  } catch (_error) {
    return { ...DEFAULT_DISPLAY_PREFERENCES }
  }
}

/** 本地保存显示偏好，并通知同账号下已 KeepAlive 的其他功能页同步更新。 */
export function saveFlowDeskDisplayPreferences(
  storage: Storage,
  subjectCacheKey: string,
  preferences: FlowDeskDisplayPreferences
) {
  const normalized = normalizeFlowDeskDisplayPreferences(preferences)
  const scope = displayPreferenceScope(subjectCacheKey)
  storage.setItem(displayPreferenceStorageKey(subjectCacheKey), JSON.stringify(normalized))
  window.dispatchEvent(new CustomEvent(FLOWDESK_DISPLAY_PREFERENCES_EVENT, {
    detail: { scope, preferences: normalized }
  }))
  return normalized
}

/** 在有限档位间移动一步，避免任意缩放值造成弹层坐标和表格高度失真。 */
export function nextDisplayScale(current: number, direction: -1 | 1, scales: readonly number[]) {
  const currentIndex = Math.max(0, scales.indexOf(current))
  const nextIndex = Math.max(0, Math.min(scales.length - 1, currentIndex + direction))
  return scales[nextIndex]
}

/** 把不透明账号缓存键转换成稳定且可用于 localStorage 的作用域。 */
export function displayPreferenceScope(subjectCacheKey = '') {
  const value = String(subjectCacheKey || '').trim()
  return encodeURIComponent(value || 'anonymous')
}

function displayPreferenceStorageKey(subjectCacheKey: string) {
  return `flowdesk:${displayPreferenceScope(subjectCacheKey)}:display`
}

function normalizeFlowDeskDisplayPreferences(value: unknown): FlowDeskDisplayPreferences {
  const record = isRecord(value) ? value : {}
  return {
    tableFontScale: allowedScale(record.tableFontScale, TABLE_FONT_SCALES, 1),
    pageScale: allowedScale(record.pageScale, PAGE_SCALES, 1)
  }
}

function allowedScale(value: unknown, scales: readonly number[], fallback: number) {
  const numberValue = Number(value)
  return scales.includes(numberValue) ? numberValue : fallback
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}
