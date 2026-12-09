/** DeckCore theme definitions and reactive registration, independent of host business services. */
import { computed, readonly, shallowRef, type ShallowRef } from 'vue'

export type DeckCoreBuiltinThemePreset =
  | 'light'
  | 'slate-pro'
  | 'warm-ivory'
  | 'mint-breeze'
  | 'aurora-glass'
  | 'crystal-mist'
  | 'robin-feather'
  | 'dark'
  | 'midnight-indigo'
  | 'obsidian-gold'
  | 'nord-frost'
  | 'neon-glass'
  | 'velvet-aurora'
  | 'robin-night'
export type FlowDeskThemePreset = DeckCoreBuiltinThemePreset | (string & {})
export type FlowDeskThemeMode = 'light' | 'dark'
export type FlowDeskBackgroundFx = 'none' | 'aurora' | 'mesh-grid' | 'starfield'
export type FlowDeskClickFx = 'none' | 'ripple' | 'spark'
export type FlowDeskThemeDensity = 'compact' | 'default' | 'comfortable'
export type FlowDeskThemeRadiusScale = 'rounded' | 'sharp'
export type FlowDeskThemeShellStyle = 'classic' | 'deckcore'

export interface FlowDeskThemePresetOption {
  value: FlowDeskThemePreset
  label: string
  description: string
  mode: FlowDeskThemeMode
  /** Solid button fill; distinct from decorative preview colors. */
  actionPrimary?: string
  /** Brand highlight used for decorative previews. */
  accentPrimary?: string
  defaultPrimary: string
  /** Mini-card preview swatches: [canvas, surface, sidebar, primary] */
  swatches: readonly [string, string, string, string]
  /** Optional ambient aura colors for dynamic background FX */
  auraSwatches?: readonly [string, string]
}

/** Public extension protocol; legacy preset options remain accepted by the registry. */
export interface DeckCoreThemePresetDefinition extends Omit<FlowDeskThemePresetOption, 'defaultPrimary'> {
  defaultPrimary?: string
  extends?: DeckCoreBuiltinThemePreset
  tokens?: Record<string, string>
  source?: string
  schemaVersion?: number
}

/** Normalized registry definition; registered extensions are immutable. */
export interface DeckCoreResolvedThemePreset extends FlowDeskThemePresetOption {
  actionPrimary: string
  accentPrimary: string
  extends?: DeckCoreBuiltinThemePreset
  tokens?: Readonly<Record<string, string>>
  source?: string
  schemaVersion?: number
}

/** Permanent built-in presets; IDs remain stable; preview swatches track the applied surface palette. */
export const THEME_PRESET_OPTIONS: ReadonlyArray<DeckCoreResolvedThemePreset> = [
  {
    value: 'light',
    label: '清雅青瓷',
    description: '默认亮色 · 经典深栏 + 清新碧青',
    mode: 'light',
    actionPrimary: '#0f766e',
    accentPrimary: '#0f766e',
    defaultPrimary: '#0f766e',
    swatches: ['#f2f5f5', '#ffffff', '#20222a', '#0f766e']
  },
  {
    value: 'slate-pro',
    label: '极简商务',
    description: '浅灰白侧栏 · 沉稳钢蓝',
    mode: 'light',
    actionPrimary: '#3b5b8a',
    accentPrimary: '#3b5b8a',
    defaultPrimary: '#3b5b8a',
    swatches: ['#eef1f5', '#ffffff', '#f8fafc', '#3b5b8a']
  },
  {
    value: 'warm-ivory',
    label: '暖纸雅韵',
    description: '暖白纸感 · 琥珀陶土',
    mode: 'light',
    actionPrimary: '#b45309',
    accentPrimary: '#b45309',
    defaultPrimary: '#b45309',
    swatches: ['#f2efe8', '#fffdfa', '#f1ede4', '#b45309']
  },
  {
    value: 'mint-breeze',
    label: '薄荷森系',
    description: '清新护眼浅绿 · 墨松侧栏',
    mode: 'light',
    actionPrimary: '#047857',
    accentPrimary: '#047857',
    defaultPrimary: '#047857',
    swatches: ['#eef5f1', '#fcfffd', '#122922', '#047857']
  },
  {
    value: 'aurora-glass',
    label: '冰川天青',
    description: '清透浅蓝底色 · 冰川海蓝点缀',
    mode: 'light',
    actionPrimary: '#0369a1',
    accentPrimary: '#0369a1',
    defaultPrimary: '#0369a1',
    swatches: ['#edf4fb', '#fafdff', '#f1f7fd', '#0369a1'],
    auraSwatches: ['#38bdf8', '#818cf8']
  },
  {
    value: 'crystal-mist',
    label: '雾紫曜石',
    description: '淡雅浅紫底色 · 曜石深栏',
    mode: 'light',
    actionPrimary: '#4f46e5',
    accentPrimary: '#4f46e5',
    defaultPrimary: '#4f46e5',
    swatches: ['#f1f2f9', '#fcfcff', '#18192b', '#4f46e5'],
    auraSwatches: ['#818cf8', '#f472b6']
  },
  {
    value: 'robin-feather',
    label: '羽白星紫',
    description: '羽白珍珠底 · 柔雾星紫与香槟金',
    mode: 'light',
    actionPrimary: '#7c3aed',
    accentPrimary: '#7c3aed',
    defaultPrimary: '#7c3aed',
    swatches: ['#faf8ff', '#ffffff', '#1e1b4b', '#7c3aed'],
    auraSwatches: ['#a78bfa', '#eab308']
  },
  {
    value: 'dark',
    label: '深邃暗夜',
    description: '默认暗黑 · 深海灰蓝 + 荧光青',
    mode: 'dark',
    actionPrimary: '#0f766e',
    accentPrimary: '#14b8a6',
    defaultPrimary: '#14b8a6',
    swatches: ['#0c121c', '#141d2b', '#0c1322', '#14b8a6']
  },
  {
    value: 'midnight-indigo',
    label: '午夜靛蓝',
    description: '墨靛底色 · 柔和紫蓝点缀',
    mode: 'dark',
    actionPrimary: '#5b5fe6',
    accentPrimary: '#818cf8',
    defaultPrimary: '#818cf8',
    swatches: ['#0c0e19', '#14182a', '#0c0f1c', '#818cf8']
  },
  {
    value: 'obsidian-gold',
    label: '黑曜琥珀',
    description: '高端炭黑 · 暖金琥珀质感',
    mode: 'dark',
    actionPrimary: '#b45309',
    accentPrimary: '#f59e0b',
    defaultPrimary: '#f59e0b',
    swatches: ['#101012', '#1a1a1e', '#101013', '#f59e0b']
  },
  {
    value: 'nord-frost',
    label: '北欧极光',
    description: '深邃极夜蓝黑 · 冰川青点缀',
    mode: 'dark',
    actionPrimary: '#2e7691',
    accentPrimary: '#88c0d0',
    defaultPrimary: '#88c0d0',
    swatches: ['#111722', '#17202e', '#0e141f', '#88c0d0'],
    auraSwatches: ['#38bdf8', '#818cf8']
  },
  {
    value: 'neon-glass',
    label: '霓虹暗夜',
    description: '赛博深海蓝黑 · 霓虹电青',
    mode: 'dark',
    actionPrimary: '#0277bd',
    accentPrimary: '#38bdf8',
    defaultPrimary: '#38bdf8',
    swatches: ['#070a14', '#0f1629', '#0a0f1f', '#38bdf8'],
    auraSwatches: ['#06b6d4', '#a855f7']
  },
  {
    value: 'velvet-aurora',
    label: '星云极光',
    description: '深空星云紫黑 · 极光翠绿',
    mode: 'dark',
    actionPrimary: '#047857',
    accentPrimary: '#34d399',
    defaultPrimary: '#34d399',
    swatches: ['#0b0917', '#141126', '#0f0c1d', '#34d399'],
    auraSwatches: ['#10b981', '#8b5cf6']
  },
  {
    value: 'robin-night',
    label: '夜幕星穹',
    description: '夜幕靛蓝底 · 柔紫星光与香槟金',
    mode: 'dark',
    actionPrimary: '#7c3aed',
    accentPrimary: '#c084fc',
    defaultPrimary: '#c084fc',
    swatches: ['#0f0d24', '#161433', '#120f2b', '#c084fc'],
    auraSwatches: ['#a855f7', '#facc15']
  }
]

interface SharedPresetRegistry {
  externalPresets: Map<string, DeckCoreResolvedThemePreset>
  registryVersion: ShallowRef<number>
}

const SHARED_PRESET_REGISTRY_KEY = Symbol.for('plinth.deckcore.theme.presets.v1')

// Share custom preset registrations across independently bundled packages (e.g. deckcore-ui + deckcore-grid).
function getSharedPresetRegistry(): SharedPresetRegistry {
  const host = globalThis as Record<PropertyKey, unknown>
  const existing = host[SHARED_PRESET_REGISTRY_KEY] as SharedPresetRegistry | undefined
  if (existing && existing.externalPresets instanceof Map && existing.registryVersion) {
    return existing
  }
  const created: SharedPresetRegistry = {
    externalPresets: new Map<string, DeckCoreResolvedThemePreset>(),
    registryVersion: shallowRef(0)
  }
  host[SHARED_PRESET_REGISTRY_KEY] = created
  return created
}

const sharedPresetRegistry = getSharedPresetRegistry()
const externalPresets = sharedPresetRegistry.externalPresets
const registryVersion = sharedPresetRegistry.registryVersion

/** Monotonic reactive version for integrations that cache preset metadata. */
export const themePresetVersion = readonly(registryVersion)

/** Reactive snapshot consumed by theme pickers and the workshop. */
export const themePresets = computed(() => {
  void registryVersion.value
  return Object.freeze([...THEME_PRESET_OPTIONS, ...externalPresets.values()])
})

/** List built-in and registered presets in display order. */
export function listThemePresets(): readonly DeckCoreResolvedThemePreset[] {
  return themePresets.value
}

/** Resolve unknown or uninstalled IDs to the built-in light preset. */
export function getThemePresetOption(preset: string | null | undefined): DeckCoreResolvedThemePreset {
  return listThemePresets().find((item) => item.value === preset) || THEME_PRESET_OPTIONS[0]!
}

/** Determine mode using the current registry, including external presets. */
export function isDarkThemePreset(preset: string | null | undefined): boolean {
  return getThemePresetOption(preset).mode === 'dark'
}

/** Register an immutable theme; duplicate and built-in IDs are rejected to preserve host contracts. */
export function registerThemePreset(definition: DeckCoreThemePresetDefinition): () => void {
  const id = definition.value
  if (typeof id !== 'string' || !/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/.test(id)) {
    throw new Error('DeckCore theme ID must contain only letters, digits, underscores and hyphens')
  }
  if (listThemePresets().some((item) => item.value === id)) {
    throw new Error(`DeckCore theme already registered: ${id}`)
  }
  if (definition.mode !== 'light' && definition.mode !== 'dark') {
    throw new Error('DeckCore theme mode must be light or dark')
  }
  const baseId = definition.extends || definition.mode
  const base = THEME_PRESET_OPTIONS.find((item) => item.value === baseId)
  if (!base || base.mode !== definition.mode) {
    throw new Error('DeckCore theme must extend a built-in preset of the same mode')
  }
  const actionPrimary = definition.actionPrimary || definition.defaultPrimary || base.actionPrimary
  const tokens: Record<string, string> = {}
  for (const [key, value] of Object.entries(definition.tokens || {})) {
    if (/^--[a-zA-Z0-9_-]+$/.test(key) && typeof value === 'string' && value.trim()) {
      tokens[key] = value.trim()
    }
  }
  const normalized: DeckCoreResolvedThemePreset = Object.freeze({
    ...definition,
    extends: baseId as DeckCoreBuiltinThemePreset,
    actionPrimary,
    accentPrimary: definition.accentPrimary || definition.defaultPrimary || actionPrimary,
    defaultPrimary: definition.defaultPrimary || actionPrimary,
    swatches: Object.freeze([...definition.swatches]) as FlowDeskThemePresetOption['swatches'],
    ...(definition.auraSwatches ? {
      auraSwatches: Object.freeze([...definition.auraSwatches]) as readonly [string, string]
    } : {}),
    tokens: Object.freeze(tokens)
  })
  externalPresets.set(id, normalized)
  registryVersion.value += 1
  return () => {
    // A stale disposer must never uninstall a later registration using the same ID.
    if (externalPresets.get(id) === normalized) unregisterThemePreset(id)
  }
}

/** Remove an external preset. Built-in IDs are permanent; missing IDs are harmless. */
export function unregisterThemePreset(id: string): boolean {
  if (!externalPresets.delete(id)) return false
  registryVersion.value += 1
  return true
}
