/** DeckCore contrast inspection reads rendered tokens instead of decorative preset swatches. */
import { onMounted, onScopeDispose, readonly, shallowRef, watchPostEffect } from 'vue'
import { getFlowDeskThemeState, getHexContrastRatio, themePresetVersion } from './themeRuntime'

interface OpaqueColor {
  hex: string
  alpha: number
}

export interface DeckCoreThemeContrast {
  primaryHex: string | null
  buttonRatio: string
  textRatio: string
  aaCompliant: boolean
  measurable: boolean
}

const UNKNOWN_CONTRAST: DeckCoreThemeContrast = {
  primaryHex: null,
  buttonRatio: '待检测',
  textRatio: '待检测',
  aaCompliant: false,
  measurable: false
}

function parseColor(value: string): OpaqueColor | null {
  const hex = /^#([\da-f]{6}|[\da-f]{3})$/i.exec(value.trim())
  if (hex) {
    const digits = hex[1]!
    return {
      hex: `#${digits.length === 3 ? [...digits].map((v) => v + v).join('') : digits}`,
      alpha: 1
    }
  }
  const rgb = /^rgba?\(([^)]+)\)$/i.exec(value.trim())
  if (!rgb) return null
  const parts = rgb[1]!.split(/[\s,/]+/).filter(Boolean)
  if (parts.length !== 3 && parts.length !== 4) return null
  const channels = parts.slice(0, 3).map((part) => {
    const number = Number.parseFloat(part)
    return Math.round(part.endsWith('%') ? number * 2.55 : number)
  })
  if (channels.some((v) => !Number.isFinite(v) || v < 0 || v > 255)) return null
  const alphaPart = parts[3]
  const alpha = alphaPart === undefined
    ? 1
    : Number.parseFloat(alphaPart) / (alphaPart.endsWith('%') ? 100 : 1)
  if (!Number.isFinite(alpha) || alpha < 0 || alpha > 1) return null
  return {
    hex: `#${channels.map((v) => v.toString(16).padStart(2, '0')).join('')}`,
    alpha
  }
}

function composite(color: OpaqueColor, background: string): string {
  if (color.alpha === 1) return color.hex
  const channels = [1, 3, 5].map((offset) => {
    const foreground = Number.parseInt(color.hex.slice(offset, offset + 2), 16)
    const behind = Number.parseInt(background.slice(offset, offset + 2), 16)
    return Math.round(foreground * color.alpha + behind * (1 - color.alpha))
  })
  return `#${channels.map((v) => v.toString(16).padStart(2, '0')).join('')}`
}

/** Inspect actual button foreground/fill and brand text/surface colors in a rendered theme scope. */
export function inspectThemeContrast(target: HTMLElement): DeckCoreThemeContrast {
  const view = target.ownerDocument.defaultView
  if (!view) return { ...UNKNOWN_CONTRAST }
  const style = view.getComputedStyle(target)
  const probe = target.ownerDocument.createElement('span')
  probe.style.display = 'none'
  target.appendChild(probe)
  const read = (token: string): OpaqueColor | null => {
    const value = style.getPropertyValue(token).trim()
    if (!value) return null
    probe.style.color = ''
    probe.style.color = value
    if (!probe.style.color) return null
    const direct = parseColor(value)
    if (direct) return direct
    // Let the browser resolve aliases, color-mix and other supported CSS color syntax.
    probe.style.color = ''
    probe.style.color = `var(${token})`
    return parseColor(view.getComputedStyle(probe).color)
  }
  try {
    const canvas = read('--fd-bg-canvas')
    const surface = read('--fd-bg-surface')
    const primary = read('--fd-primary')
    const foreground = read('--fd-primary-foreground')
    const text = read('--accent-foreground') || read('--fd-tag-text')
    if (!canvas || canvas.alpha !== 1 || !surface || !primary || !foreground || !text) {
      return { ...UNKNOWN_CONTRAST }
    }
    const surfaceHex = composite(surface, canvas.hex)
    const primaryHex = composite(primary, surfaceHex)
    const buttonRatio = getHexContrastRatio(composite(foreground, primaryHex), primaryHex)
    const textRatio = getHexContrastRatio(composite(text, surfaceHex), surfaceHex)
    return {
      primaryHex,
      buttonRatio: buttonRatio.toFixed(1),
      textRatio: textRatio.toFixed(1),
      aaCompliant: buttonRatio >= 4.5 && textRatio >= 4.5,
      measurable: true
    }
  } finally {
    probe.remove()
  }
}

/** Refresh after theme DOM writes and external style changes; dispose observers with the workshop. */
export function useThemeContrast(target?: () => HTMLElement | null) {
  const summary = shallowRef<DeckCoreThemeContrast>({ ...UNKNOWN_CONTRAST })
  const state = getFlowDeskThemeState()
  let observer: MutationObserver | undefined
  const resolveTarget = () => target?.() || (typeof document === 'undefined' ? null : document.documentElement)
  const refresh = () => {
    const element = resolveTarget()
    summary.value = element ? inspectThemeContrast(element) : { ...UNKNOWN_CONTRAST }
  }
  watchPostEffect(() => {
    void state.value
    void themePresetVersion.value
    refresh()
  })
  onMounted(() => {
    const element = resolveTarget()
    if (!element) return
    observer = new MutationObserver(refresh)
    observer.observe(element, {
      attributes: true,
      attributeFilter: ['style', 'class', 'data-fd-theme', 'data-fd-theme-base', 'data-fd-theme-mode']
    })
    refresh()
  })
  onScopeDispose(() => observer?.disconnect())
  return readonly(summary)
}
