import type { FlowDeskPageSchema, DeckCoreTablePreferences } from '../schema/types'
import { FlowDeskApiError, requestJson } from './http'

/** Server-side identity of one user's preference category for a table. */
export interface FlowDeskPreferenceScope {
  pageKey: string
  tableKey: string
  type: string
}

interface PreferenceLoadResponse {
  preference?: DeckCoreTablePreferences
}

const preferenceRevisions = new Map<string, number>()
const preferenceSaveQueues = new Map<string, Promise<DeckCoreTablePreferences>>()
const preferenceSnapshots = new Map<string, DeckCoreTablePreferences>()

function storageKey(scope: FlowDeskPreferenceScope) {
  return `flowdesk-preference:${scope.pageKey}:${scope.tableKey}:${scope.type}`
}

function queueKey(schema: FlowDeskPageSchema, scope: FlowDeskPreferenceScope) {
  return `${schema.preferences?.save || 'local'}:${storageKey(scope)}`
}

function preferenceRevision(preferences: DeckCoreTablePreferences) {
  const revision = Number(preferences._meta?.revision)
  return Number.isInteger(revision) && revision >= 0 ? revision : 0
}

function canUseBackend(schema: FlowDeskPageSchema) {
  return Boolean(
    schema.features?.tablePreferences
      && schema.features?.backendTablePreferences
      && schema.preferences?.get
      && schema.preferences?.save
  )
}

/** Derive a stable preference scope from schema feature and table identities. */
export function tablePreferenceScope(schema: FlowDeskPageSchema, type = 'table') {
  return {
    pageKey: schema.page.key,
    tableKey: 'main',
    type
  }
}

/** Load preferences for the current authenticated subject. */
export async function loadTablePreferences(schema: FlowDeskPageSchema) {
  const scope = tablePreferenceScope(schema)

  if (canUseBackend(schema) && schema.preferences.get) {
    const data = await requestJson<PreferenceLoadResponse>(schema.preferences.get, {
      params: scope
    })
    const preference = mergeLegacySearchPresets(schema, data.preference || {})
    const key = queueKey(schema, scope)
    preferenceRevisions.set(key, preferenceRevision(preference))
    preferenceSnapshots.set(key, clonePreferences(preference))
    return preference
  }

  const raw = localStorage.getItem(storageKey(scope))
  const preference = raw ? JSON.parse(raw) as DeckCoreTablePreferences : {}
  return mergeLegacySearchPresets(schema, preference)
}

/** Persist current column/layout preferences without mutating business data. */
export async function saveTablePreferences(schema: FlowDeskPageSchema, preferences: DeckCoreTablePreferences) {
  const scope = tablePreferenceScope(schema)

  if (canUseBackend(schema) && schema.preferences.save) {
    const key = queueKey(schema, scope)
    const previous = preferenceSaveQueues.get(key)
    const queued = (previous ? previous.catch(() => preferences) : Promise.resolve(preferences))
      .then(() => saveBackendPreferences(schema, scope, preferences, key))
    preferenceSaveQueues.set(key, queued)
    try {
      return await queued
    } finally {
      if (preferenceSaveQueues.get(key) === queued) {
        preferenceSaveQueues.delete(key)
      }
    }
  }

  localStorage.setItem(storageKey(scope), JSON.stringify(preferences))
  return preferences
}

/** Serialize writes per scope and retry one stale revision after reloading the server revision. */
async function saveBackendPreferences(
  schema: FlowDeskPageSchema,
  scope: FlowDeskPreferenceScope,
  preferences: DeckCoreTablePreferences,
  key: string
) {
  const base = preferenceSnapshots.get(key) || {}
  let candidate = clonePreferences(preferences)
  const persist = async () => {
    const expectedRevision = preferenceRevisions.get(key) ?? preferenceRevision(candidate)
    const payload: DeckCoreTablePreferences = {
      ...candidate,
      _meta: {
        ...candidate._meta,
        revision: expectedRevision
      }
    }
    const data = await requestJson<PreferenceLoadResponse>(schema.preferences!.save!, {
      method: 'POST',
      body: { ...scope, payload }
    })
    const saved = data.preference || {
      ...payload,
      _meta: { ...payload._meta, revision: expectedRevision + 1 }
    }
    preferenceRevisions.set(key, preferenceRevision(saved))
    preferenceSnapshots.set(key, clonePreferences(saved))
    return saved
  }

  try {
    return await persist()
  } catch (error) {
    if (!(error instanceof FlowDeskApiError) || error.code !== 'PREFERENCE_REVISION_CONFLICT'
      || !schema.preferences?.get) {
      throw error
    }
    const latest = await requestJson<PreferenceLoadResponse>(schema.preferences.get, { params: { ...scope } })
    const latestPreference = latest.preference || {}
    preferenceRevisions.set(key, preferenceRevision(latestPreference))
    candidate = mergePreferenceChanges(base, candidate, latestPreference)
    return persist()
  }
}

/** Remove stored preferences so schema defaults apply again. */
export async function resetTablePreferences(schema: FlowDeskPageSchema) {
  const scope = tablePreferenceScope(schema)
  const key = queueKey(schema, scope)

  if (canUseBackend(schema) && schema.preferences.reset) {
    await requestJson(schema.preferences.reset, {
      method: 'POST',
      body: scope
    })
    preferenceRevisions.set(key, 0)
    return
  }

  localStorage.removeItem(storageKey(scope))
  preferenceRevisions.delete(key)
  preferenceSnapshots.delete(key)
}


/** 旧 btable 全量选项哨兵；存储为 All + 排除值数组。 */
const LEGACY_SELECT_ALL_VALUE = 'All'
/** FlowDesk 全量选项哨兵；排除值带感叹号前缀，语义与旧版一致。 */
const FLOWDESK_SELECT_ALL_VALUE = '__fd_all__'
/** 旧后台 btable 组合缓存 localStorage 键，只读不回写。 */
const LEGACY_SEARCH_PRESET_STORAGE_KEY = 'VXE_TABLE_STORAGE_GROUP'

/**
 * 将旧 btable 组合缓存合并进 FlowDesk 搜索偏好。
 *
 * 合并规则：
 * - 只读取 schema filters 中存在的字段，排除日期/时间范围字段（旧值结构不兼容）；
 * - 旧哨兵 All 转为 FlowDesk 的 __fd_all__，其余值转为 !value 排除语义；
 * - 每条旧缓存生成独立 key 并记录到 _meta.legacyMigratedKeys，删除后刷新不会再次恢复；
 * - 最多保留 10 条，与 FlowDesk 组合缓存上限一致。
 */
function mergeLegacySearchPresets(
  schema: FlowDeskPageSchema,
  preferences: DeckCoreTablePreferences
): DeckCoreTablePreferences {
  const legacyKey = typeof schema.ui?.legacySearchPresetKey === 'string'
    ? schema.ui.legacySearchPresetKey
    : ''
  if (!legacyKey) {
    return preferences
  }
  const migratedKeys = new Set(preferences._meta?.legacyMigratedKeys || [])
  if (migratedKeys.has(legacyKey)) {
    return preferences
  }

  let legacyPresets: Array<{ name: string; value: Record<string, unknown> }> = []
  try {
    const raw = JSON.parse(localStorage.getItem(LEGACY_SEARCH_PRESET_STORAGE_KEY) || '{}')
    const stored = raw?.[legacyKey]
    if (Array.isArray(stored)) {
      legacyPresets = stored.filter((item) => isRecord(item) && typeof item.name === 'string' && isRecord(item.value))
    }
  } catch {
    // 旧缓存属于可选增强，解析失败时保持现有偏好不变。
    return preferences
  }

  const filterTypes = new Map(schema.filters.map((filter) => [filter.key, filter.type] as const))
  const converted = legacyPresets
    .map((item) => {
      const filters: Record<string, unknown> = {}
      Object.entries(item.value).forEach(([key, value]) => {
        const type = filterTypes.get(key)
        if (!type || /range$/i.test(type)) {
          return
        }
        if (Array.isArray(value) && value[0] === LEGACY_SELECT_ALL_VALUE) {
          filters[key] = [FLOWDESK_SELECT_ALL_VALUE, ...value.slice(1).map((entry) => `!${entry}`)]
          return
        }
        filters[key] = value
      })
      if (!Object.keys(filters).length) {
        return null
      }
      return {
        key: `legacy-preset-${Date.now()}-${convertedSequence++}`,
        name: item.name,
        filters
      }
    })
    .filter((preset): preset is { key: string; name: string; filters: Record<string, unknown> } => preset !== null)

  migratedKeys.add(legacyKey)
  return {
    ...preferences,
    search: {
      ...preferences.search,
      presets: [...(preferences.search?.presets || []), ...converted].slice(0, 10)
    },
    _meta: {
      ...preferences._meta,
      legacyMigratedKeys: Array.from(migratedKeys)
    }
  }
}

let convertedSequence = 0

function clonePreferences(preferences: DeckCoreTablePreferences) {
  return JSON.parse(JSON.stringify(preferences)) as DeckCoreTablePreferences
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function sameValue(left: unknown, right: unknown): boolean {
  if (Object.is(left, right)) {
    return true
  }
  if (Array.isArray(left) && Array.isArray(right)) {
    return left.length === right.length && left.every((value, index) => sameValue(value, right[index]))
  }
  if (isRecord(left) && isRecord(right)) {
    const keys = Array.from(new Set([...Object.keys(left), ...Object.keys(right)]))
    return keys.every((key) => sameValue(left[key], right[key]))
  }
  return false
}

/** Three-way merge: preserve latest fields that the current tab did not change from its loaded base. */
function mergePreferenceChanges(
  base: DeckCoreTablePreferences,
  desired: DeckCoreTablePreferences,
  latest: DeckCoreTablePreferences
) {
  return mergePreferenceValue(base, desired, latest) as DeckCoreTablePreferences
}

function mergePreferenceValue(base: unknown, desired: unknown, latest: unknown): unknown {
  if (sameValue(desired, base)) {
    return latest
  }
  if (sameValue(latest, base)) {
    return desired
  }
  if (isRecord(base) && isRecord(desired) && isRecord(latest)) {
    const merged: Record<string, unknown> = {}
    const keys = Array.from(new Set([...Object.keys(base), ...Object.keys(desired), ...Object.keys(latest)]))
    keys.forEach((key) => {
      if (!Object.prototype.hasOwnProperty.call(desired, key)
        && Object.prototype.hasOwnProperty.call(base, key)) {
        return
      }
      merged[key] = mergePreferenceValue(base[key], desired[key], latest[key])
    })
    return merged
  }
  return desired
}
