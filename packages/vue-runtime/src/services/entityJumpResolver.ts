/**
 * Smart regex-based entity value analyzer calibrated against real production
 * StarRocks / MySQL field shapes (`f:...` 30-50 char UIDs, `sg20...`/`us20...`
 * 22-char order_sn, `GPA.*`/Apple `pay_sn`, `h100xxxx` 8-char app_id, etc.).
 *
 * Features:
 * 1. High-confidence regex matching for known business identifier formats.
 * 2. Plausibility fallback: when an input does not hit a high-confidence rule,
 *    lists only the remaining fields whose `plausibleRegex` it can still satisfy
 *    (disqualifying obvious mismatches like non-`@` emails or non-numeric mother IDs).
 * 3. Built-in short prefix aliases (`uid:`, `rid:`, `rnm:`, `oid:`, `psn:`, `aid:`, `mid:`, `did:`, `em:`)
 *    plus user-customizable prefix aliases persisted in `localStorage`.
 * 4. Strict permission intersection against the user's real menu tree.
 */
import { readonly, shallowRef, type DeepReadonly, type ShallowRef } from 'vue'
import type { FlowDeskMenuItem } from '../components/layout/types'
import type { CommandPaletteItem } from './commandPalette'

export type EntityFieldKind =
  | 'user_id'
  | 'order_sn'
  | 'pay_sn'
  | 'app_id'
  | 'mother_id'
  | 'role_id'
  | 'role_name'
  | 'device'
  | 'email'

/**
 * Payload carried by an entity-jump command item when selected in the palette.
 */
export interface EntityMenuJumpPayload {
  kind: 'menu-filter-jump'
  menu: FlowDeskMenuItem
  filterKey: string
  filterLabel: string
  value: string
  fieldType: EntityFieldKind
}

/**
 * One user-defined prefix alias mapping (e.g. `rid` -> `role_id`).
 */
export interface CustomEntityAlias {
  prefix: string
  fieldType: EntityFieldKind
}

/**
 * Descriptor for a supported entity field shown in the custom alias selector.
 */
export interface EntityFieldMeta {
  fieldType: EntityFieldKind
  label: string
  defaultPrefixes: string[]
}

interface CandidateFieldMatch {
  fieldType: EntityFieldKind
  fieldLabel: string
  value: string
  confidence: number
  isFallback?: boolean
}

interface MenuFilterTarget {
  pathPattern: RegExp
  filterKey: string
  fieldLabel: string
  priority: number
}

const CUSTOM_ALIAS_STORAGE_KEY = 'flowdesk.command.entity-aliases.v1'

export const ENTITY_FIELD_METAS: ReadonlyArray<EntityFieldMeta> = [
  { fieldType: 'user_id', label: '用户 ID', defaultPrefixes: ['uid', 'user_id'] },
  { fieldType: 'order_sn', label: '订单号', defaultPrefixes: ['oid', 'ord', 'order_sn', 'order_id'] },
  { fieldType: 'pay_sn', label: '渠道订单号', defaultPrefixes: ['psn', 'pay_sn'] },
  { fieldType: 'role_id', label: '角色 ID', defaultPrefixes: ['rid', 'role_id'] },
  { fieldType: 'role_name', label: '角色名', defaultPrefixes: ['rnm', 'role_name'] },
  { fieldType: 'app_id', label: '应用 ID', defaultPrefixes: ['aid', 'app_id'] },
  { fieldType: 'mother_id', label: '母应用 ID', defaultPrefixes: ['mid', 'mother_id'] },
  { fieldType: 'device', label: '设备 ID', defaultPrefixes: ['did', 'device', 'device_id'] },
  { fieldType: 'email', label: '邮箱', defaultPrefixes: ['em', 'email'] }
]

const FIELD_LABEL_BY_TYPE: Record<EntityFieldKind, string> = Object.fromEntries(
  ENTITY_FIELD_METAS.map((item) => [item.fieldType, item.label])
) as Record<EntityFieldKind, string>

const BUILTIN_PREFIX_MAP: Record<string, EntityFieldKind> = {}
for (const meta of ENTITY_FIELD_METAS) {
  for (const prefix of meta.defaultPrefixes) {
    BUILTIN_PREFIX_MAP[prefix.toLowerCase()] = meta.fieldType
  }
}

const MENU_TARGETS_BY_FIELD: Record<EntityFieldKind, MenuFilterTarget[]> = {
  user_id: [
    { pathPattern: /\/admin\/user\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 100 },
    { pathPattern: /\/admin\/hw_order_starrocks\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 95 },
    { pathPattern: /\/admin\/hw_role\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 90 },
    { pathPattern: /\/admin\/additional_order\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 82 },
    { pathPattern: /\/admin\/hw_bonus_order\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 78 },
    { pathPattern: /\/admin\/refund_dispute\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 75 },
    { pathPattern: /\/admin\/hw_refund_user\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 72 },
    { pathPattern: /\/admin\/app_log\/lists\b/i, filterKey: 'user_id', fieldLabel: '用户 ID', priority: 68 }
  ],
  order_sn: [
    { pathPattern: /\/admin\/hw_order_starrocks\/lists\b/i, filterKey: 'order_sn', fieldLabel: '订单号', priority: 100 },
    { pathPattern: /\/admin\/additional_order\/lists\b/i, filterKey: 'order_sn', fieldLabel: '订单号', priority: 90 },
    { pathPattern: /\/admin\/hw_bonus_order\/lists\b/i, filterKey: 'order_sn', fieldLabel: '订单号', priority: 84 },
    { pathPattern: /\/admin\/refund_dispute\/lists\b/i, filterKey: 'order_sn', fieldLabel: '订单号', priority: 80 },
    { pathPattern: /\/admin\/hw_refund_user\/lists\b/i, filterKey: 'order_sn', fieldLabel: '订单号', priority: 74 }
  ],
  pay_sn: [
    { pathPattern: /\/admin\/hw_order_starrocks\/lists\b/i, filterKey: 'pay_sn', fieldLabel: '渠道订单号', priority: 100 },
    { pathPattern: /\/admin\/refund_dispute\/lists\b/i, filterKey: 'pay_sn', fieldLabel: '渠道订单号', priority: 90 },
    { pathPattern: /\/admin\/hw_refund_user\/lists\b/i, filterKey: 'pay_sn', fieldLabel: '渠道订单号', priority: 84 }
  ],
  role_id: [
    { pathPattern: /\/admin\/hw_role\/lists\b/i, filterKey: 'role_id', fieldLabel: '角色 ID', priority: 100 },
    { pathPattern: /\/admin\/additional_order\/lists\b/i, filterKey: 'role_id', fieldLabel: '角色 ID', priority: 86 }
  ],
  role_name: [
    { pathPattern: /\/admin\/hw_role\/lists\b/i, filterKey: 'role_name', fieldLabel: '角色名', priority: 100 }
  ],
  app_id: [
    { pathPattern: /\/admin\/app\/lists\b/i, filterKey: 'app_id', fieldLabel: '应用 ID', priority: 100 },
    { pathPattern: /\/admin\/alter_config\/lists\b/i, filterKey: 'app_id', fieldLabel: '应用 ID', priority: 82 }
  ],
  mother_id: [
    { pathPattern: /\/admin\/mother_app\/lists\b/i, filterKey: 'mother_id', fieldLabel: '母应用 ID', priority: 100 },
    { pathPattern: /\/admin\/app\/lists\b/i, filterKey: 'mother_id', fieldLabel: '母应用 ID', priority: 88 }
  ],
  device: [
    { pathPattern: /\/admin\/user\/lists\b/i, filterKey: 'device', fieldLabel: '设备 ID', priority: 100 },
    { pathPattern: /\/admin\/hw_role\/lists\b/i, filterKey: 'device', fieldLabel: '设备 ID', priority: 90 },
    { pathPattern: /\/admin\/app_log\/lists\b/i, filterKey: 'device_id', fieldLabel: '设备 ID', priority: 82 }
  ],
  email: [
    { pathPattern: /\/admin\/user\/lists\b/i, filterKey: 'email', fieldLabel: '邮箱', priority: 100 }
  ]
}

/**
 * Plausibility gates used when no high-confidence rule matches.
 * Any field whose gate fails is strictly excluded from fallback suggestions.
 */
const PLAUSIBILITY_RULES: ReadonlyArray<{
  fieldType: EntityFieldKind
  plausible: RegExp
  fallbackScore: number
}> = [
  { fieldType: 'email', plausible: /^[^\s@]+@[^\s@]*$/, fallbackScore: 60 },
  { fieldType: 'user_id', plausible: /^(?:[udf]:)?[A-Za-z0-9:_-]{6,72}$/i, fallbackScore: 55 },
  { fieldType: 'order_sn', plausible: /^[A-Za-z0-9._-]{12,32}$/, fallbackScore: 52 },
  { fieldType: 'pay_sn', plausible: /^[A-Za-z0-9._-]{10,64}$/, fallbackScore: 48 },
  { fieldType: 'role_id', plausible: /^[A-Za-z0-9_-]{3,24}$/, fallbackScore: 46 },
  { fieldType: 'app_id', plausible: /^[A-Za-z0-9_-]{4,16}$/, fallbackScore: 44 },
  { fieldType: 'mother_id', plausible: /^(?:f\d{5,9}|\d{1,8})$/i, fallbackScore: 42 },
  { fieldType: 'device', plausible: /^(?:web-)?[A-Za-z0-9_-]{12,64}$/i, fallbackScore: 40 },
  { fieldType: 'role_name', plausible: /^.{2,40}$/, fallbackScore: 38 }
]

const VALID_FIELD_TYPES = new Set<string>(ENTITY_FIELD_METAS.map((m) => m.fieldType))

function normalizeAliasPrefix(raw: string): string {
  return String(raw || '').trim().toLowerCase().replace(/[:=\s]+$/g, '')
}

function readStoredCustomAliases(storage?: Pick<Storage, 'getItem'> | null): CustomEntityAlias[] {
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (!target) {
    return []
  }
  try {
    const raw = target.getItem(CUSTOM_ALIAS_STORAGE_KEY)
    if (!raw) {
      return []
    }
    const parsed = JSON.parse(raw)
    if (!Array.isArray(parsed)) {
      return []
    }
    const clean: CustomEntityAlias[] = []
    const seen = new Set<string>()
    for (const item of parsed) {
      if (!item || typeof item !== 'object') continue
      const prefix = normalizeAliasPrefix((item as { prefix?: string }).prefix || '')
      const fieldType = String((item as { fieldType?: string }).fieldType || '') as EntityFieldKind
      if (!prefix || !/^[a-z0-9_-]{1,16}$/.test(prefix) || !VALID_FIELD_TYPES.has(fieldType) || seen.has(prefix)) {
        continue
      }
      seen.add(prefix)
      clean.push({ prefix, fieldType })
    }
    return clean
  } catch {
    return []
  }
}

const customAliasesRef: ShallowRef<CustomEntityAlias[]> = shallowRef(readStoredCustomAliases())

function persistCustomAliases(list: CustomEntityAlias[], storage?: Pick<Storage, 'setItem'> | null): void {
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (!target) {
    return
  }
  try {
    target.setItem(CUSTOM_ALIAS_STORAGE_KEY, JSON.stringify(list))
  } catch {
    // Keep in-memory aliases if storage is unavailable.
  }
}

/**
 * Returns a reactive readonly ref to the user's custom entity prefix aliases.
 */
export function useCustomEntityAliases(): DeepReadonly<ShallowRef<CustomEntityAlias[]>> {
  return readonly(customAliasesRef)
}

/**
 * Adds or updates a user-defined entity prefix alias (e.g. `rid` -> `role_id`).
 */
export function saveCustomEntityAlias(
  rawPrefix: string,
  fieldType: EntityFieldKind,
  storage?: Pick<Storage, 'setItem'> | null
): CustomEntityAlias | null {
  const prefix = normalizeAliasPrefix(rawPrefix)
  if (!prefix || !/^[a-z0-9_-]{1,16}$/.test(prefix) || !VALID_FIELD_TYPES.has(fieldType)) {
    return null
  }
  const next = customAliasesRef.value.filter((item) => item.prefix !== prefix)
  const entry: CustomEntityAlias = { prefix, fieldType }
  next.unshift(entry)
  customAliasesRef.value = next.slice(0, 30)
  persistCustomAliases(customAliasesRef.value, storage)
  return entry
}

/**
 * Removes a user-defined entity prefix alias by prefix.
 */
export function removeCustomEntityAlias(
  rawPrefix: string,
  storage?: Pick<Storage, 'setItem'> | null
): boolean {
  const prefix = normalizeAliasPrefix(rawPrefix)
  const next = customAliasesRef.value.filter((item) => item.prefix !== prefix)
  if (next.length === customAliasesRef.value.length) {
    return false
  }
  customAliasesRef.value = next
  persistCustomAliases(next, storage)
  return true
}

/**
 * Clears all user-defined custom entity prefix aliases.
 */
export function resetCustomEntityAliases(storage?: Pick<Storage, 'removeItem'> | null): void {
  customAliasesRef.value = []
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (target) {
    try {
      target.removeItem(CUSTOM_ALIAS_STORAGE_KEY)
    } catch {
      // Ignore storage errors.
    }
  }
}

function buildEffectivePrefixMap(extraAliases?: ReadonlyArray<CustomEntityAlias>): Record<string, EntityFieldKind> {
  const merged: Record<string, EntityFieldKind> = { ...BUILTIN_PREFIX_MAP }
  const activeCustom = extraAliases ?? customAliasesRef.value
  for (const item of activeCustom) {
    merged[item.prefix.toLowerCase()] = item.fieldType
  }
  return merged
}

/**
 * Analyzes a raw search string with production-calibrated regexes to infer candidate fields.
 * Supports explicit built-in & custom prefix aliases (`rid:123`, `rnm:暗夜游侠`, etc.)
 * and falls back to all plausible fields when no high-confidence pattern matches.
 */
export function inferEntityFieldsFromQuery(
  rawQuery: string,
  extraAliases?: ReadonlyArray<CustomEntityAlias>
): CandidateFieldMatch[] {
  const trimmed = String(rawQuery || '').trim()
  if (!trimmed || trimmed.length < 2) {
    return []
  }

  // 1. Explicit prefix syntax (custom aliases take precedence over built-in defaults)
  const prefixMatch = trimmed.match(/^([a-zA-Z0-9_-]{1,16})\s*[:=]\s*(.+)$/)
  if (prefixMatch) {
    const prefixMap = buildEffectivePrefixMap(extraAliases)
    const fieldType = prefixMap[prefixMatch[1].toLowerCase()]
    const value = prefixMatch[2].trim()
    if (fieldType && value) {
      return [{
        fieldType,
        fieldLabel: FIELD_LABEL_BY_TYPE[fieldType],
        value,
        confidence: 100
      }]
    }
  }

  const highConfidence: CandidateFieldMatch[] = []

  // 2. Email address
  if (/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(trimmed)) {
    highConfidence.push({ fieldType: 'email', fieldLabel: '邮箱', value: trimmed, confidence: 99 })
    return highConfidence
  }

  // 3. Real production user_id formats:
  //    - Latest v3: u:<node>:<region>:<uuid> (e.g. u:sg:jp:550e8400-...)
  //    - Device guest UID: d:<hex/uuid> (20-69 chars)
  //    - Legacy v1 UID: f:<base62> (22-60 chars)
  if (
    /^u:[a-z0-9_-]+:[a-z0-9_-]+:[a-z0-9_-]{6,}$/i.test(trimmed)
    || /^d:[A-Za-z0-9_-]{16,68}$/.test(trimmed)
    || /^f:[A-Za-z0-9_-]{20,60}$/.test(trimmed)
  ) {
    highConfidence.push({ fieldType: 'user_id', fieldLabel: '用户 ID', value: trimmed, confidence: 98 })
    return highConfidence
  }

  // 4. Production overseas order_sn: 2-letter region (us/sg/jp/ru/...) + 20xx + digits (20-26 chars)
  if (/^[a-z]{2}20\d{14,22}$/i.test(trimmed) || /^(?:HW|BN|ORD|PAY|TX)[A-Z0-9_-]{8,}$/i.test(trimmed)) {
    highConfidence.push({ fieldType: 'order_sn', fieldLabel: '订单号', value: trimmed, confidence: 97 })
    return highConfidence
  }

  // 5. Channel pay_sn: Google Play `GPA.xxxx-xxxx-xxxx-xxxxx` or gateway prefixed (`P21...`, `T2026...`, `gg-pre...`)
  if (/^GPA\.\d{4}-\d{4}-\d{4}-\d{5,}/i.test(trimmed) || /^(?:P\d{5,}|T20\d{6,}|gg-pre[A-Za-z0-9_-]+)$/i.test(trimmed)) {
    highConfidence.push({ fieldType: 'pay_sn', fieldLabel: '渠道订单号', value: trimmed, confidence: 97 })
    return highConfidence
  }

  // 6. Production app_id (`h` + 7 digits, 8 chars) & mother_id (`f` + 7 digits, 8 chars, e.g. f1200001)
  if (/^h\d{7}$/i.test(trimmed)) {
    highConfidence.push({ fieldType: 'app_id', fieldLabel: '应用 ID', value: trimmed, confidence: 96 })
    return highConfidence
  }
  if (/^f\d{7}$/i.test(trimmed)) {
    highConfidence.push({ fieldType: 'mother_id', fieldLabel: '母应用 ID', value: trimmed, confidence: 96 })
    return highConfidence
  }

  // 7. Real production device_id formats:
  //    - Android android_id: 16-char hex
  //    - iOS ios_idfv: 36-char UUID
  //    - Windows client: 40-char SHA1 hex
  //    - Web client: web-...
  //    - 32-char hex MD5
  if (
    /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(trimmed)
    || /^[0-9a-f]{16}$/i.test(trimmed)
    || /^[0-9a-f]{32}$/i.test(trimmed)
    || /^[0-9a-f]{40}$/i.test(trimmed)
    || /^web-[A-Za-z0-9_-]{8,48}$/i.test(trimmed)
  ) {
    highConfidence.push({ fieldType: 'device', fieldLabel: '设备 ID', value: trimmed, confidence: 95 })
    // Pure 16-digit decimal could also be a legacy numeric order_sn / pay_sn / role_id
    if (/^\d{16}$/.test(trimmed)) {
      highConfidence.push({ fieldType: 'order_sn', fieldLabel: '订单号', value: trimmed, confidence: 86 })
      highConfidence.push({ fieldType: 'pay_sn', fieldLabel: '渠道订单号', value: trimmed, confidence: 84 })
      highConfidence.push({ fieldType: 'role_id', fieldLabel: '角色 ID', value: trimmed, confidence: 80 })
    }
    return highConfidence
  }

  // 8. Pure numeric strings calibrated by real 7-day StarRocks lengths
  if (/^\d+$/.test(trimmed)) {
    const len = trimmed.length
    if (len >= 15 && len <= 22) {
      highConfidence.push({ fieldType: 'pay_sn', fieldLabel: '渠道订单号', value: trimmed, confidence: 90 })
      highConfidence.push({ fieldType: 'order_sn', fieldLabel: '订单号', value: trimmed, confidence: 86 })
      highConfidence.push({ fieldType: 'role_id', fieldLabel: '角色 ID', value: trimmed, confidence: 82 })
      return highConfidence
    }
    if (len >= 6 && len <= 14) {
      highConfidence.push({ fieldType: 'role_id', fieldLabel: '角色 ID', value: trimmed, confidence: 90 })
      highConfidence.push({ fieldType: 'pay_sn', fieldLabel: '渠道订单号', value: trimmed, confidence: 72 })
      return highConfidence
    }
    if (len >= 3 && len <= 5) {
      highConfidence.push({ fieldType: 'mother_id', fieldLabel: '母应用 ID', value: trimmed, confidence: 80 })
      highConfidence.push({ fieldType: 'role_id', fieldLabel: '角色 ID', value: trimmed, confidence: 76 })
      return highConfidence
    }
  }

  // 9. Plausibility fallback: when unrecognized, list all remaining fields that pass their plausibility gate
  //    (skipping fields that are clearly incompatible, e.g. email without '@', mother_id with letters/CJK).
  //    Avoid triggering fallback on short 1-3 char menu search keywords unless they contain digits/symbols.
  const looksLikeMenuKeyword = /^[\u4e00-\u9fff]{2,6}$/.test(trimmed) || /^[a-zA-Z]{2,5}$/.test(trimmed)
  if (looksLikeMenuKeyword) {
    // Still allow role_name if user typed a Chinese name, ranked below menu matches via lower confidence
    if (/^[\u4e00-\u9fff]{2,6}$/.test(trimmed)) {
      return [{
        fieldType: 'role_name',
        fieldLabel: '角色名',
        value: trimmed,
        confidence: 35,
        isFallback: true
      }]
    }
    return []
  }

  const fallbacks: CandidateFieldMatch[] = []
  for (const rule of PLAUSIBILITY_RULES) {
    if (rule.plausible.test(trimmed)) {
      fallbacks.push({
        fieldType: rule.fieldType,
        fieldLabel: FIELD_LABEL_BY_TYPE[rule.fieldType],
        value: trimmed,
        confidence: rule.fallbackScore,
        isFallback: true
      })
    }
  }
  return fallbacks
}

function flattenPermittedLeafMenus(menus: ReadonlyArray<FlowDeskMenuItem>): FlowDeskMenuItem[] {
  const result: FlowDeskMenuItem[] = []
  const visit = (nodes: ReadonlyArray<FlowDeskMenuItem>) => {
    for (const node of nodes) {
      if (node.children && node.children.length > 0) {
        visit(node.children)
      } else if (node.path) {
        result.push(node)
      }
    }
  }
  visit(menus)
  return result
}

/**
 * Resolves regex-inferred entity values (or plausible fallback fields) into concrete
 * menu-jump commands strictly intersected with the current user's permitted menu tree.
 */
export function resolvePermittedEntityJumpCommands(
  query: string,
  permittedMenus: ReadonlyArray<FlowDeskMenuItem>,
  maxItems = 10,
  extraAliases?: ReadonlyArray<CustomEntityAlias>
): CommandPaletteItem[] {
  const candidates = inferEntityFieldsFromQuery(query, extraAliases)
  if (candidates.length === 0) {
    return []
  }

  const leafMenus = flattenPermittedLeafMenus(permittedMenus)
  const scored: Array<{ score: number; item: CommandPaletteItem }> = []
  const dedup = new Set<string>()

  for (const candidate of candidates) {
    const targets = MENU_TARGETS_BY_FIELD[candidate.fieldType] || []
    for (const target of targets) {
      const matchedMenu = leafMenus.find((menu) => target.pathPattern.test(String(menu.path || '')))
      if (!matchedMenu) {
        continue
      }
      const dedupKey = `${matchedMenu.id}:${target.filterKey}:${candidate.value}`
      if (dedup.has(dedupKey)) {
        continue
      }
      dedup.add(dedupKey)
      const menuTitle = String(matchedMenu.name || matchedMenu.path || matchedMenu.id).trim()
      const payload: EntityMenuJumpPayload = {
        kind: 'menu-filter-jump',
        menu: matchedMenu,
        filterKey: target.filterKey,
        filterLabel: target.fieldLabel,
        value: candidate.value,
        fieldType: candidate.fieldType
      }
      scored.push({
        score: candidate.confidence * 10 + target.priority,
        item: {
          id: `entity:jump:${dedupKey}`,
          group: 'entity',
          title: `${menuTitle}：${target.fieldLabel} = ${candidate.value}`,
          subtitle: candidate.isFallback
            ? `候选字段匹配 · 按 ${target.fieldLabel} 查询「${menuTitle}」`
            : `直达「${menuTitle}」并自动按 ${target.fieldLabel} 查询`,
          badge: target.fieldLabel,
          payload
        }
      })
    }
  }

  return scored
    .sort((a, b) => b.score - a.score)
    .slice(0, maxItems)
    .map((entry) => entry.item)
}
