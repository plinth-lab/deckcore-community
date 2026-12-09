/** DeckCore theme application, user preferences and isolated container state. */
import { readonly, shallowRef, watch, type Ref } from 'vue'
import {
  getThemePresetOption,
  isDarkThemePreset,
  listThemePresets,
  themePresetVersion,
  type FlowDeskBackgroundFx,
  type FlowDeskClickFx,
  type FlowDeskThemeDensity,
  type FlowDeskThemePreset,
  type FlowDeskThemeRadiusScale,
  type FlowDeskThemeShellStyle
} from './themePresets'
export * from './themePresets'

export interface FlowDeskThemeConfig {
  preset?: FlowDeskThemePreset
  backgroundFx?: FlowDeskBackgroundFx
  clickFx?: FlowDeskClickFx
  borderBeam?: boolean
  density?: FlowDeskThemeDensity
  brandPrimary?: string | null
  radiusScale?: FlowDeskThemeRadiusScale
  shellStyle?: FlowDeskThemeShellStyle
  darkTextBrightness?: number
  customTokens?: Record<string, string>
}

export interface ResolvedFlowDeskThemeConfig {
  preset: FlowDeskThemePreset
  backgroundFx: FlowDeskBackgroundFx
  clickFx: FlowDeskClickFx
  borderBeam: boolean
  density: FlowDeskThemeDensity
  radiusScale: FlowDeskThemeRadiusScale
  shellStyle: FlowDeskThemeShellStyle
  darkTextBrightness: number
  brandPrimary?: string
  customTokens?: Record<string, string>
}

export const DARK_TEXT_BRIGHTNESS_MIN = 70
export const DARK_TEXT_BRIGHTNESS_MAX = 100
export const DEFAULT_DARK_TEXT_BRIGHTNESS = 90

export const DEFAULT_FLOWDESK_THEME: ResolvedFlowDeskThemeConfig = {
  preset: 'slate-pro',
  backgroundFx: 'none',
  clickFx: 'none',
  borderBeam: false,
  density: 'compact',
  radiusScale: 'rounded',
  shellStyle: 'classic',
  darkTextBrightness: DEFAULT_DARK_TEXT_BRIGHTNESS
}

export const THEME_BACKGROUND_FX_OPTIONS: ReadonlyArray<{
  value: FlowDeskBackgroundFx
  label: string
  hint: string
}> = [
  { value: 'none', label: '静态纯净', hint: '无动态背景' },
  { value: 'aurora', label: '流动极光', hint: '柔光色团缓慢呼吸漂移' },
  { value: 'mesh-grid', label: '微光点阵', hint: '柔和天光与细腻微点阵，不干扰表格阅读' },
  { value: 'starfield', label: '深空星尘', hint: '轻盈浮游星点与微光连线' }
]

export const THEME_CLICK_FX_OPTIONS: ReadonlyArray<{
  value: FlowDeskClickFx
  label: string
  hint: string
}> = [
  { value: 'none', label: '关闭', hint: '原生点击' },
  { value: 'ripple', label: '光环水波', hint: '点击绽放双层主题色光环' },
  { value: 'spark', label: '星芒粒子', hint: '点击迸发霓虹星点微粒' }
]

export interface FlowDeskVibePreset {
  key: string
  label: string
  description: string
  patch: Partial<FlowDeskThemeConfig>
}

export const THEME_VIBE_PRESETS: ReadonlyArray<FlowDeskVibePreset> = [
  {
    key: 'office',
    label: '极简办公',
    description: '零动画干扰 · 高效读表',
    patch: {
      backgroundFx: 'none',
      clickFx: 'none',
      borderBeam: false
    }
  },
  {
    key: 'aurora-vibe',
    label: '极光氛围',
    description: '单一柔光背景 · 安静专注',
    patch: {
      backgroundFx: 'aurora',
      clickFx: 'none',
      borderBeam: false
    }
  },
  {
    key: 'cyber-neon',
    label: '微光点阵',
    description: '轻点阵纹理 · 保留当前主题明暗',
    patch: {
      backgroundFx: 'mesh-grid',
      clickFx: 'none',
      borderBeam: false
    }
  }
]

export const THEME_DENSITY_OPTIONS: ReadonlyArray<{ value: FlowDeskThemeDensity; label: string; hint: string }> = [
  { value: 'compact', label: '紧凑', hint: '28px 控件 · 32px 行高' },
  { value: 'default', label: '标准', hint: '32px 控件 · 36px 行高' },
  { value: 'comfortable', label: '宽松', hint: '38px 控件 · 44px 行高' }
]

export const THEME_RADIUS_OPTIONS: ReadonlyArray<{ value: FlowDeskThemeRadiusScale; label: string }> = [
  { value: 'rounded', label: '圆润' },
  { value: 'sharp', label: '利落' }
]

export const BRAND_COLOR_PRESETS: ReadonlyArray<{ label: string; value: string }> = [
  { label: '跟随主题', value: '' },
  { label: '青瓷绿', value: '#0f766e' },
  { label: '商务蓝', value: '#2563eb' },
  { label: '靛紫蓝', value: '#4f46e5' },
  { label: '紫罗兰', value: '#7c3aed' },
  { label: '翡翠绿', value: '#047857' },
  { label: '琥珀金', value: '#b45309' },
  { label: '玫瑰红', value: '#be123c' }
]

const STORAGE_KEY = 'flowdesk.theme.v1'

const VALID_BG_FX = new Set<FlowDeskBackgroundFx>(['none', 'aurora', 'mesh-grid', 'starfield'])
const VALID_CLICK_FX = new Set<FlowDeskClickFx>(['none', 'ripple', 'spark'])
const VALID_DENSITIES = new Set<FlowDeskThemeDensity>(['compact', 'default', 'comfortable'])
const VALID_RADII = new Set<FlowDeskThemeRadiusScale>(['rounded', 'sharp'])

const BRAND_OVERRIDE_VARS = [
  '--fd-primary',
  '--fd-primary-hover',
  '--fd-primary-active',
  '--fd-primary-soft',
  '--fd-primary-foreground',
  '--fd-focus-ring',
  '--fd-primary-weak',
  '--fd-tag-bg',
  '--fd-tag-text',
  '--accent-foreground',
  '--accent-foreground-hover',
  '--el-color-primary',
  '--el-color-primary-light-3',
  '--el-color-primary-light-5',
  '--el-color-primary-light-7',
  '--el-color-primary-light-8',
  '--el-color-primary-light-9',
  '--el-color-primary-dark-2',
  '--el-color-primary-rgb'
] as const

const DARK_TEXT_OVERRIDE_VARS = [
  '--fd-text-primary',
  '--fd-text-secondary',
  '--fd-text-muted',
  '--fd-text-placeholder',
  '--fd-table-text',
  '--fd-table-header-text',
  '--fd-tab-text',
  '--fd-sidebar-text',
  '--fd-sidebar-text-strong'
] as const

interface SharedThemeRuntimeState {
  activeThemeState: Ref<ResolvedFlowDeskThemeConfig>
  activeBrandCleared: boolean
  appliedCustomTokenKeysByTarget: WeakMap<HTMLElement, Set<string>>
  containerThemeStateMap: WeakMap<HTMLElement, ResolvedFlowDeskThemeConfig>
  containerBrandClearedMap: WeakMap<HTMLElement, boolean>
}

const SHARED_THEME_RUNTIME_KEY = Symbol.for('plinth.deckcore.theme.runtime.v1')

// Share active theme state and container WeakMaps across co-installed DeckCore packages (ui + grid).
function getSharedThemeRuntimeState(): SharedThemeRuntimeState {
  const host = globalThis as Record<PropertyKey, unknown>
  const existing = host[SHARED_THEME_RUNTIME_KEY] as SharedThemeRuntimeState | undefined
  if (
    existing &&
    existing.activeThemeState &&
    existing.appliedCustomTokenKeysByTarget instanceof WeakMap &&
    existing.containerThemeStateMap instanceof WeakMap &&
    existing.containerBrandClearedMap instanceof WeakMap
  ) {
    return existing
  }
  const created: SharedThemeRuntimeState = {
    activeThemeState: shallowRef<ResolvedFlowDeskThemeConfig>({ ...DEFAULT_FLOWDESK_THEME }),
    activeBrandCleared: false,
    appliedCustomTokenKeysByTarget: new WeakMap<HTMLElement, Set<string>>(),
    containerThemeStateMap: new WeakMap<HTMLElement, ResolvedFlowDeskThemeConfig>(),
    containerBrandClearedMap: new WeakMap<HTMLElement, boolean>()
  }
  host[SHARED_THEME_RUNTIME_KEY] = created
  return created
}

const sharedThemeRuntimeState = getSharedThemeRuntimeState()
const activeThemeState = sharedThemeRuntimeState.activeThemeState
const appliedCustomTokenKeysByTarget = sharedThemeRuntimeState.appliedCustomTokenKeysByTarget
const containerThemeStateMap = sharedThemeRuntimeState.containerThemeStateMap
const containerBrandClearedMap = sharedThemeRuntimeState.containerBrandClearedMap

/** Returns the isolated theme state previously applied to a non-root container, if any. */
export function getFlowDeskContainerThemeState(target: HTMLElement): ResolvedFlowDeskThemeConfig | null {
  return containerThemeStateMap.get(target) || null
}

export interface RgbColor {
  r: number
  g: number
  b: number
}

export function normalizeHexColor(input: string | null | undefined): string | undefined {
  if (typeof input !== 'string') return undefined
  const trimmed = input.trim()
  if (!trimmed) return undefined
  const shortMatch = /^#([0-9a-f]{3})$/i.exec(trimmed)
  if (shortMatch) {
    const [r, g, b] = shortMatch[1].split('')
    return `#${r}${r}${g}${g}${b}${b}`.toLowerCase()
  }
  const fullMatch = /^#([0-9a-f]{6})$/i.exec(trimmed)
  if (fullMatch) {
    return `#${fullMatch[1].toLowerCase()}`
  }
  return undefined
}

export function hexToRgb(hex: string): RgbColor | null {
  const normalized = normalizeHexColor(hex)
  if (!normalized) return null
  const int = Number.parseInt(normalized.slice(1), 16)
  return {
    r: (int >> 16) & 255,
    g: (int >> 8) & 255,
    b: int & 255
  }
}

function mixRgbPair(base: RgbColor, target: RgbColor, ratio: number): RgbColor {
  const clamp = (n: number) => Math.max(0, Math.min(255, Math.round(n)))
  return {
    r: clamp(base.r + (target.r - base.r) * ratio),
    g: clamp(base.g + (target.g - base.g) * ratio),
    b: clamp(base.b + (target.b - base.b) * ratio)
  }
}

function rgbToHex({ r, g, b }: RgbColor): string {
  return `#${((1 << 24) + (r << 16) + (g << 8) + b).toString(16).slice(1)}`
}

function mixRgb(base: RgbColor, target: RgbColor, ratio: number): string {
  return rgbToHex(mixRgbPair(base, target, ratio))
}

function relativeLuminance({ r, g, b }: RgbColor): number {
  const channel = (c: number) => {
    const srgb = c / 255
    return srgb <= 0.03928 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4
  }
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
}

function contrastRatio(lumA: number, lumB: number): number {
  const lighter = Math.max(lumA, lumB)
  const darker = Math.min(lumA, lumB)
  return (lighter + 0.05) / (darker + 0.05)
}

/** Calculate WCAG contrast ratio between two hex colors. */
export function getHexContrastRatio(hexA: string, hexB: string): number {
  const rgbA = hexToRgb(hexA)
  const rgbB = hexToRgb(hexB)
  if (!rgbA || !rgbB) return 1
  return contrastRatio(relativeLuminance(rgbA), relativeLuminance(rgbB))
}

/** Blend a foreground hex over an opaque background hex using [0..1] alpha. */
export function blendHexOver(fgHex: string, bgHex: string, alpha: number): string {
  const fg = hexToRgb(fgHex)
  const bg = hexToRgb(bgHex)
  if (!fg || !bg) return bgHex
  return rgbToHex(blendOverOpaque(fg, bg, alpha))
}

const WHITE_RGB: RgbColor = { r: 255, g: 255, b: 255 }
const BLACK_RGB: RgbColor = { r: 0, g: 0, b: 0 }
const DARK_SLATE_900_RGB: RgbColor = { r: 15, g: 23, b: 42 }
const DARK_SLATE_950_RGB: RgbColor = { r: 2, g: 6, b: 23 }
const DARK_SURFACE_RGB: RgbColor = { r: 20, g: 29, b: 43 }
// Contrast correction must cover elevated surfaces as well as canvases in tokens.css.
const LIGHT_SURFACES_RGB: ReadonlyArray<RgbColor> = [
  WHITE_RGB,
  { r: 248, g: 250, b: 252 }, // slate subtle
  { r: 242, g: 245, b: 245 }, // light canvas
  { r: 238, g: 241, b: 245 }, // slate-pro canvas
  { r: 242, g: 239, b: 232 }, // warm-ivory canvas
  { r: 238, g: 245, b: 241 }, // mint-breeze canvas
  { r: 237, g: 244, b: 251 }, // aurora-glass canvas
  { r: 232, g: 241, b: 250 }, // aurora-glass subtle
  { r: 241, g: 242, b: 249 }, // crystal-mist canvas
  { r: 236, g: 238, b: 247 }, // crystal-mist subtle
  { r: 250, g: 248, b: 255 }, // robin-feather canvas
  { r: 244, g: 240, b: 255 }  // robin-feather subtle
]
const DARK_SURFACES_RGB: ReadonlyArray<RgbColor> = [
  { r: 7, g: 10, b: 20 },     // neon-glass canvas
  { r: 12, g: 14, b: 25 },    // midnight-indigo canvas
  { r: 11, g: 9, b: 23 },     // velvet-aurora canvas
  { r: 12, g: 18, b: 28 },    // dark canvas
  { r: 16, g: 16, b: 18 },    // obsidian-gold canvas
  { r: 15, g: 22, b: 41 },    // neon-glass surface
  DARK_SURFACE_RGB,           // dark surface
  { r: 20, g: 17, b: 38 },    // velvet-aurora surface
  { r: 32, g: 46, b: 66 },    // dark elevated
  { r: 36, g: 43, b: 69 },    // midnight-indigo elevated
  { r: 43, g: 43, b: 49 },    // obsidian-gold elevated
  { r: 26, g: 38, b: 66 },    // neon-glass elevated
  { r: 30, g: 41, b: 59 },    // dark subtle
  { r: 34, g: 29, b: 61 },    // velvet-aurora elevated
  { r: 23, g: 32, b: 46 },    // nord-frost surface
  { r: 36, g: 49, b: 70 },    // nord-frost elevated
  { r: 15, g: 13, b: 36 },    // robin-night canvas
  { r: 22, g: 20, b: 51 },    // robin-night surface
  { r: 40, g: 36, b: 89 }     // robin-night elevated
]
const WCAG_AA_TEXT_MIN = 4.5

function blendOverOpaque(fg: RgbColor, bg: RgbColor, alpha: number): RgbColor {
  return {
    r: Math.round(fg.r * alpha + bg.r * (1 - alpha)),
    g: Math.round(fg.g * alpha + bg.g * (1 - alpha)),
    b: Math.round(fg.b * alpha + bg.b * (1 - alpha))
  }
}

function ensureContrastTowardPole(
  baseRgb: RgbColor,
  againstLum: number,
  pole: RgbColor,
  targetRatio = WCAG_AA_TEXT_MIN,
  minStep = 0
): RgbColor {
  for (let step = Math.round(minStep * 100); step <= 100; step += 2) {
    const candidate = mixRgbPair(baseRgb, pole, step / 100)
    if (contrastRatio(relativeLuminance(candidate), againstLum) >= targetRatio) {
      return candidate
    }
  }
  return pole
}

/** Derive an AA-compliant brand palette across primary, hover, active, soft, and tag foreground tokens. */
export function deriveBrandPalette(hex: string, darkMode = false): Record<string, string> | null {
  const normalized = normalizeHexColor(hex)
  if (!normalized) return null
  const rgb = hexToRgb(normalized)
  if (!rgb) return null

  const baseLum = relativeLuminance(rgb)
  const crWhite = contrastRatio(baseLum, 1)
  const crBlack = contrastRatio(baseLum, 0)

  let fgHex = '#ffffff'
  let fgRgb = WHITE_RGB
  let fgIsWhite = true

  if (crWhite < WCAG_AA_TEXT_MIN && crWhite < crBlack) {
    fgIsWhite = false
    if (contrastRatio(baseLum, relativeLuminance(DARK_SLATE_900_RGB)) >= WCAG_AA_TEXT_MIN) {
      fgHex = '#0f172a'
      fgRgb = DARK_SLATE_900_RGB
    } else if (contrastRatio(baseLum, relativeLuminance(DARK_SLATE_950_RGB)) >= WCAG_AA_TEXT_MIN) {
      fgHex = '#020617'
      fgRgb = DARK_SLATE_950_RGB
    } else {
      fgHex = '#000000'
      fgRgb = BLACK_RGB
    }
  }

  const fgLum = relativeLuminance(fgRgb)
  const highContrastPole = fgIsWhite ? BLACK_RGB : WHITE_RGB
  const primaryRgb = ensureContrastTowardPole(rgb, fgLum, highContrastPole, WCAG_AA_TEXT_MIN, 0)
  const primaryHex = rgbToHex(primaryRgb)
  const primaryLum = relativeLuminance(primaryRgb)

  const pickInteractiveState = (preferLighten: boolean, ratio: number): string => {
    const preferredPole = preferLighten ? WHITE_RGB : BLACK_RGB
    const preferredCandidate = mixRgbPair(primaryRgb, preferredPole, ratio)
    if (contrastRatio(relativeLuminance(preferredCandidate), fgLum) >= WCAG_AA_TEXT_MIN) {
      return rgbToHex(preferredCandidate)
    }
    return rgbToHex(ensureContrastTowardPole(primaryRgb, fgLum, highContrastPole, WCAG_AA_TEXT_MIN, ratio))
  }

  let hoverHex: string
  let activeHex: string
  if (fgIsWhite) {
    hoverHex = pickInteractiveState(darkMode, 0.16)
    activeHex = pickInteractiveState(false, darkMode ? 0.26 : 0.28)
  } else {
    const lightenOnHover = primaryLum < 0.7
    hoverHex = pickInteractiveState(lightenOnHover, 0.14)
    activeHex = pickInteractiveState(lightenOnHover, 0.24)
  }

  const softAlpha = darkMode ? 0.18 : 0.12
  const supportedSurfaces = darkMode ? DARK_SURFACES_RGB : LIGHT_SURFACES_RGB
  const surfaceBgLums = supportedSurfaces.map((surface) => ({
    opaqueLum: relativeLuminance(surface),
    softLum: relativeLuminance(blendOverOpaque(primaryRgb, surface, softAlpha))
  }))
  const passesAllSurfaces = (candidate: RgbColor): boolean => {
    const lum = relativeLuminance(candidate)
    return surfaceBgLums.every(
      ({ opaqueLum, softLum }) =>
        contrastRatio(lum, opaqueLum) >= WCAG_AA_TEXT_MIN && contrastRatio(lum, softLum) >= WCAG_AA_TEXT_MIN
    )
  }
  const tagPole = darkMode ? WHITE_RGB : BLACK_RGB

  let tagTextRgb = tagPole
  for (let step = 0; step <= 100; step += 2) {
    const cand = mixRgbPair(primaryRgb, tagPole, step / 100)
    if (passesAllSurfaces(cand)) {
      tagTextRgb = cand
      break
    }
  }
  const tagTextHex = rgbToHex(tagTextRgb)
  const accentHoverCandidate = mixRgbPair(tagTextRgb, tagPole, 0.18)
  const accentHoverHex = passesAllSurfaces(accentHoverCandidate) ? rgbToHex(accentHoverCandidate) : rgbToHex(tagPole)

  return {
    '--fd-primary': primaryHex,
    '--fd-primary-hover': hoverHex,
    '--fd-primary-active': activeHex,
    '--fd-primary-soft': `rgba(${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}, ${softAlpha})`,
    '--fd-primary-foreground': fgHex,
    '--fd-focus-ring': `0 0 0 2px rgba(${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}, 0.25)`,
    '--fd-primary-weak': darkMode
      ? `rgba(${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}, 0.16)`
      : mixRgb(primaryRgb, WHITE_RGB, 0.92),
    '--fd-tag-bg': darkMode
      ? `rgba(${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}, 0.18)`
      : mixRgb(primaryRgb, WHITE_RGB, 0.90),
    '--fd-tag-text': tagTextHex,
    '--accent-foreground': tagTextHex,
    '--accent-foreground-hover': accentHoverHex,
    '--el-color-primary': primaryHex,
    '--el-color-primary-light-3': mixRgb(primaryRgb, WHITE_RGB, 0.30),
    '--el-color-primary-light-5': mixRgb(primaryRgb, WHITE_RGB, 0.50),
    '--el-color-primary-light-7': mixRgb(primaryRgb, darkMode ? BLACK_RGB : WHITE_RGB, 0.70),
    '--el-color-primary-light-8': mixRgb(primaryRgb, darkMode ? BLACK_RGB : WHITE_RGB, 0.80),
    '--el-color-primary-light-9': darkMode
      ? `rgba(${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}, 0.16)`
      : mixRgb(primaryRgb, WHITE_RGB, 0.92),
    '--el-color-primary-dark-2': hoverHex,
    '--el-color-primary-rgb': `${primaryRgb.r}, ${primaryRgb.g}, ${primaryRgb.b}`
  }
}

export function sanitizeDarkTextBrightness(value: unknown): number {
  const num = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(num)) return DEFAULT_DARK_TEXT_BRIGHTNESS
  return Math.max(DARK_TEXT_BRIGHTNESS_MIN, Math.min(DARK_TEXT_BRIGHTNESS_MAX, Math.round(num)))
}

/** Derive dark-mode typography colors from a brightness percentage in [70..100]. */
export function deriveDarkTextPalette(brightness: number): Record<string, string> {
  const clamped = sanitizeDarkTextBrightness(brightness)
  const ratio = (clamped - DARK_TEXT_BRIGHTNESS_MIN) / (DARK_TEXT_BRIGHTNESS_MAX - DARK_TEXT_BRIGHTNESS_MIN)
  const lerp = (lowHex: string, highHex: string) => {
    const low = hexToRgb(lowHex)!
    const high = hexToRgb(highHex)!
    return mixRgb(low, high, ratio)
  }
  const primary = lerp('#b6c2d2', '#ffffff')
  const strong = lerp('#c6d1df', '#ffffff')
  const secondary = lerp('#99a8bd', '#edf2f8')
  const tab = lerp('#aab7c9', '#ffffff')
  // Guard the lowest slider setting against every built-in elevated/subtle dark surface.
  const surfaceLum = Math.max(...DARK_SURFACES_RGB.map(relativeLuminance))
  const muted = rgbToHex(ensureContrastTowardPole(
    hexToRgb(lerp('#72839b', '#b8c7dc'))!,
    surfaceLum,
    WHITE_RGB
  ))
  const placeholder = lerp('#5d6e86', '#9ab0cb')
  return {
    '--fd-text-primary': primary,
    '--fd-text-secondary': secondary,
    '--fd-text-muted': muted,
    '--fd-text-placeholder': placeholder,
    '--fd-table-text': primary,
    '--fd-table-header-text': strong,
    '--fd-tab-text': tab,
    '--fd-sidebar-text': secondary,
    '--fd-sidebar-text-strong': strong
  }
}

export function sanitizeThemeConfig(config: FlowDeskThemeConfig = {}): ResolvedFlowDeskThemeConfig {
  const preset = listThemePresets().some((item) => item.value === config.preset)
    ? (config.preset as FlowDeskThemePreset)
    : DEFAULT_FLOWDESK_THEME.preset
  const backgroundFx = VALID_BG_FX.has(config.backgroundFx as FlowDeskBackgroundFx)
    ? (config.backgroundFx as FlowDeskBackgroundFx)
    : DEFAULT_FLOWDESK_THEME.backgroundFx
  const clickFx = VALID_CLICK_FX.has(config.clickFx as FlowDeskClickFx)
    ? (config.clickFx as FlowDeskClickFx)
    : DEFAULT_FLOWDESK_THEME.clickFx
  const borderBeam = typeof config.borderBeam === 'boolean'
    ? config.borderBeam
    : DEFAULT_FLOWDESK_THEME.borderBeam
  const density = VALID_DENSITIES.has(config.density as FlowDeskThemeDensity)
    ? (config.density as FlowDeskThemeDensity)
    : DEFAULT_FLOWDESK_THEME.density
  const radiusScale = VALID_RADII.has(config.radiusScale as FlowDeskThemeRadiusScale)
    ? (config.radiusScale as FlowDeskThemeRadiusScale)
    : DEFAULT_FLOWDESK_THEME.radiusScale
  const shellStyle: FlowDeskThemeShellStyle = config.shellStyle === 'deckcore' || config.shellStyle === 'classic'
    ? config.shellStyle
    : DEFAULT_FLOWDESK_THEME.shellStyle
  const darkTextBrightness = sanitizeDarkTextBrightness(config.darkTextBrightness)
  const brandPrimary = normalizeHexColor(config.brandPrimary)

  let customTokens: Record<string, string> | undefined
  if (config.customTokens && typeof config.customTokens === 'object') {
    const cleaned: Record<string, string> = {}
    for (const [key, value] of Object.entries(config.customTokens)) {
      if (key.startsWith('--') && typeof value === 'string' && value.trim()) {
        cleaned[key] = value.trim()
      }
    }
    if (Object.keys(cleaned).length > 0) {
      customTokens = cleaned
    }
  }

  return {
    preset,
    backgroundFx,
    clickFx,
    borderBeam,
    density,
    radiusScale,
    shellStyle,
    darkTextBrightness,
    ...(brandPrimary ? { brandPrimary } : {}),
    ...(customTokens ? { customTokens } : {})
  }
}

function resolveTargetElement(target?: HTMLElement | null): HTMLElement | null {
  if (target) return target
  if (typeof document !== 'undefined') return document.documentElement
  return null
}

/** Apply theme preset, surface material, density, radius scale, brand color and custom CSS tokens to the root element. */
export function applyFlowDeskTheme(
  config: FlowDeskThemeConfig = {},
  target?: HTMLElement | null
): ResolvedFlowDeskThemeConfig {
  const el = resolveTargetElement(target)
  const isGlobalRoot = !target || (typeof document !== 'undefined' && target === document.documentElement)
  const resolved = sanitizeThemeConfig(config)
  if (isGlobalRoot) {
    if ('brandPrimary' in config) {
      sharedThemeRuntimeState.activeBrandCleared = config.brandPrimary === null || config.brandPrimary === ''
    }
    activeThemeState.value = resolved
  } else if (el) {
    if ('brandPrimary' in config) {
      containerBrandClearedMap.set(el, config.brandPrimary === null || config.brandPrimary === '')
    }
    containerThemeStateMap.set(el, resolved)
  }

  if (!el) {
    return resolved
  }

  const darkMode = isDarkThemePreset(resolved.preset)
  const preset = getThemePresetOption(resolved.preset)
  el.setAttribute('data-fd-theme', resolved.preset)
  el.setAttribute('data-fd-theme-base', preset.extends || resolved.preset)
  el.setAttribute('data-fd-theme-mode', darkMode ? 'dark' : 'light')
  el.setAttribute('data-fd-bg-fx', resolved.backgroundFx)
  el.setAttribute('data-fd-click-fx', resolved.clickFx)
  if (typeof el.removeAttribute === 'function') {
    el.removeAttribute('data-fd-surface')
    el.removeAttribute('data-fd-glass-intensity')
    el.removeAttribute('data-fd-cursor-glow')
  }
  el.setAttribute('data-fd-border-beam', resolved.borderBeam ? 'on' : 'off')
  el.setAttribute('data-fd-density', resolved.density)
  el.setAttribute('data-fd-radius', resolved.radiusScale)
  el.setAttribute('data-fd-shell', resolved.shellStyle)
  if (darkMode) {
    el.setAttribute('data-fd-dark-text-brightness', String(resolved.darkTextBrightness))
  } else if (typeof el.removeAttribute === 'function') {
    el.removeAttribute('data-fd-dark-text-brightness')
  }

  const previousCustomKeys = appliedCustomTokenKeysByTarget.get(el)
  if (previousCustomKeys) {
    for (const key of previousCustomKeys) {
      el.style.removeProperty(key)
    }
    previousCustomKeys.clear()
  }

  const darkTextPalette = darkMode ? deriveDarkTextPalette(resolved.darkTextBrightness) : null
  for (const cssVar of DARK_TEXT_OVERRIDE_VARS) {
    if (darkTextPalette && darkTextPalette[cssVar]) {
      el.style.setProperty(cssVar, darkTextPalette[cssVar])
    } else {
      el.style.removeProperty(cssVar)
    }
  }

  const primary = resolved.brandPrimary || (preset.extends ? preset.actionPrimary : undefined)
  const palette = primary
    ? deriveBrandPalette(primary, darkMode)
    : null

  for (const cssVar of BRAND_OVERRIDE_VARS) {
    if (palette && palette[cssVar]) {
      el.style.setProperty(cssVar, palette[cssVar])
    } else {
      el.style.removeProperty(cssVar)
    }
  }

  const customTokens = { ...preset.tokens, ...resolved.customTokens }
  if (Object.keys(customTokens).length) {
    let keySet = appliedCustomTokenKeysByTarget.get(el)
    if (!keySet) {
      keySet = new Set<string>()
      appliedCustomTokenKeysByTarget.set(el, keySet)
    }
    for (const [key, value] of Object.entries(customTokens)) {
      el.style.setProperty(key, value)
      keySet.add(key)
    }
  }

  return resolved
}

export function getFlowDeskThemeState(): Readonly<Ref<ResolvedFlowDeskThemeConfig>> {
  return readonly(activeThemeState)
}

export function loadStoredFlowDeskTheme(): FlowDeskThemeConfig | null {
  if (typeof window === 'undefined') return null
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw)
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return null
    return parsed as FlowDeskThemeConfig
  } catch {
    return null
  }
}

export function saveStoredFlowDeskTheme(config: FlowDeskThemeConfig): void {
  if (typeof window === 'undefined') return
  try {
    const resolved = sanitizeThemeConfig(config)
    const explicitClearBrand = config.brandPrimary === null || config.brandPrimary === ''
    const payload: FlowDeskThemeConfig = explicitClearBrand
      ? { ...resolved, brandPrimary: null }
      : resolved
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(payload))
  } catch {
    // Ignore storage quota or private browsing errors.
  }
}

export function clearStoredFlowDeskTheme(): void {
  sharedThemeRuntimeState.activeBrandCleared = false
  if (typeof window === 'undefined') return
  try {
    window.localStorage.removeItem(STORAGE_KEY)
  } catch {
    // Ignore storage errors.
  }
}

/** Patch active theme preferences while preserving an explicitly cleared brandPrimary across unrelated edits. */
export function patchFlowDeskTheme(
  patch: Partial<FlowDeskThemeConfig>,
  persist = true,
  target?: HTMLElement | null
): ResolvedFlowDeskThemeConfig {
  const isGlobalRoot = !target || (typeof document !== 'undefined' && target === document.documentElement)
  const baseState = isGlobalRoot
    ? activeThemeState.value
    : (containerThemeStateMap.get(target) || DEFAULT_FLOWDESK_THEME)
  const baseBrandCleared = isGlobalRoot
    ? sharedThemeRuntimeState.activeBrandCleared
    : (containerBrandClearedMap.get(target) || false)
  const stored = persist && isGlobalRoot ? loadStoredFlowDeskTheme() : null
  const hasPatchBrand = 'brandPrimary' in patch
  const patchClearedBrand = hasPatchBrand && (patch.brandPrimary === null || patch.brandPrimary === '')
  const patchHexBrand = hasPatchBrand ? normalizeHexColor(patch.brandPrimary) : undefined
  const storedClearedBrand = Boolean(
    stored && 'brandPrimary' in stored && (stored.brandPrimary === null || stored.brandPrimary === '')
  )
  const keepClearedBrand = hasPatchBrand ? patchClearedBrand : baseBrandCleared || storedClearedBrand

  const next: FlowDeskThemeConfig = {
    ...baseState,
    ...patch
  }
  if (keepClearedBrand) {
    next.brandPrimary = null
  } else if (hasPatchBrand && patchHexBrand) {
    next.brandPrimary = patchHexBrand
  } else if (hasPatchBrand) {
    if (baseState.brandPrimary) {
      next.brandPrimary = baseState.brandPrimary
    } else {
      delete next.brandPrimary
    }
  }

  const applied = applyFlowDeskTheme(next, target)
  if (persist && isGlobalRoot) {
    saveStoredFlowDeskTheme(keepClearedBrand ? { ...applied, brandPrimary: null } : applied)
  }
  return applied
}

/** Select a theme preset without altering the user's chosen surface material or FX settings. */
export function selectFlowDeskPreset(
  preset: FlowDeskThemePreset,
  persist = true
): ResolvedFlowDeskThemeConfig {
  return patchFlowDeskTheme({ preset, brandPrimary: null }, persist)
}

/** Clear user overrides and re-apply tenant bootstrap / default theme. */
export function resetFlowDeskTheme(bootstrapTheme?: FlowDeskThemeConfig): ResolvedFlowDeskThemeConfig {
  clearStoredFlowDeskTheme()
  return applyFlowDeskTheme(resolveInitialFlowDeskTheme(bootstrapTheme))
}

/** Resolve startup theme by merging default mid-office settings, optional tenant bootstrap theme, and user preference. */
export function resolveInitialFlowDeskTheme(bootstrapTheme?: FlowDeskThemeConfig): ResolvedFlowDeskThemeConfig {
  const stored = loadStoredFlowDeskTheme()
  const hasExplicitStoredBrand = Boolean(stored && 'brandPrimary' in stored)
  const isStoredBrandCleared = Boolean(
    hasExplicitStoredBrand && (stored?.brandPrimary === null || stored?.brandPrimary === '')
  )
  sharedThemeRuntimeState.activeBrandCleared = isStoredBrandCleared
  const effectiveBrand = hasExplicitStoredBrand
    ? (stored?.brandPrimary ?? null)
    : bootstrapTheme?.brandPrimary
  return sanitizeThemeConfig({
    ...DEFAULT_FLOWDESK_THEME,
    ...(bootstrapTheme || {}),
    ...(stored || {}),
    brandPrimary: effectiveBrand,
    customTokens: {
      ...(bootstrapTheme?.customTokens || {}),
      ...(stored?.customTokens || {})
    }
  })
}

// Removed extensions fall back immediately in live scopes; WeakMaps retain no detached DOM nodes.
watch(themePresetVersion, () => {
  if (getThemePresetOption(activeThemeState.value.preset).value !== activeThemeState.value.preset) {
    applyFlowDeskTheme(activeThemeState.value)
  }
  if (typeof document === 'undefined') return
  for (const target of Array.from(document.querySelectorAll<HTMLElement>('[data-fd-theme]'))) {
    const state = containerThemeStateMap.get(target)
    if (state && getThemePresetOption(state.preset).value !== state.preset) {
      applyFlowDeskTheme(state, target)
    }
  }
}, { flush: 'sync' })
