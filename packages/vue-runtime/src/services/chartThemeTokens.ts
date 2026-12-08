/**
 * Resolves live FlowDesk CSS theme tokens into concrete ECharts color values
 * so charts, tooltips, legends, axes, and exported PNGs automatically follow
 * dark and light themes without hardcoded light-only hex colors.
 */

/**
 * Concrete color palette consumed by ECharts option builders and PNG export.
 */
export interface FlowDeskChartThemeColors {
  isDark: boolean
  canvasBg: string
  tooltipBg: string
  tooltipBorder: string
  textPrimary: string
  textSecondary: string
  axisLine: string
  splitLine: string
  sliderBg: string
  sliderFiller: string
  palette: string[]
}

const LIGHT_PALETTE = ['#0d9488', '#2563eb', '#f59e0b', '#e11d48', '#7c3aed', '#0891b2', '#16a34a', '#ea580c']
const DARK_PALETTE = ['#2dd4bf', '#60a5fa', '#fbbf24', '#fb7185', '#a78bfa', '#22d3ee', '#4ade80', '#fb923c']

function readCssVar(style: CSSStyleDeclaration | null, name: string, fallback: string): string {
  const value = style?.getPropertyValue(name)?.trim()
  return value || fallback
}

function detectDarkMode(): boolean {
  if (typeof document === 'undefined') {
    return false
  }
  const root = document.documentElement
  if (root.classList.contains('dark')) {
    return true
  }
  const themeAttr = (root.getAttribute('data-fd-theme') || root.getAttribute('data-theme') || '').toLowerCase()
  if (themeAttr === 'dark') {
    return true
  }
  const presetAttr = (root.getAttribute('data-fd-preset') || '').toLowerCase()
  return presetAttr.includes('dark') || presetAttr.includes('obsidian') || presetAttr.includes('cyber') || presetAttr.includes('midnight')
}

/**
 * Reads computed FlowDesk theme variables from the host element or document root
 * and returns a cohesive dark- or light-mode ECharts color scheme.
 */
export function resolveFlowDeskChartTheme(host?: Element | null): FlowDeskChartThemeColors {
  const isDark = detectDarkMode()
  const style = typeof window !== 'undefined' && typeof window.getComputedStyle === 'function'
    ? window.getComputedStyle(host || document.documentElement)
    : null

  return {
    isDark,
    canvasBg: readCssVar(style, '--fd-surface', isDark ? '#111827' : '#ffffff'),
    tooltipBg: readCssVar(style, '--fd-surface-elevated', isDark ? '#1e293b' : '#ffffff'),
    tooltipBorder: readCssVar(style, '--fd-border', isDark ? '#334155' : '#e2e8f0'),
    textPrimary: readCssVar(style, '--fd-text-primary', isDark ? '#f1f5f9' : '#0f172a'),
    textSecondary: readCssVar(style, '--fd-text-secondary', isDark ? '#94a3b8' : '#64748b'),
    axisLine: readCssVar(style, '--fd-border', isDark ? '#334155' : '#cbd5e1'),
    splitLine: isDark ? 'rgba(148, 163, 184, 0.16)' : '#e2e8f0',
    sliderBg: readCssVar(style, '--fd-surface-muted', isDark ? '#1e293b' : '#f7f9fc'),
    sliderFiller: isDark ? 'rgba(96, 165, 250, 0.22)' : 'rgba(37, 99, 235, 0.12)',
    palette: isDark ? DARK_PALETTE : LIGHT_PALETTE
  }
}

/**
 * Observes FlowDesk theme attribute/class mutations on `document.documentElement`
 * and invokes `onChange` so open ECharts canvases re-render immediately on theme switch.
 */
export function observeFlowDeskChartTheme(onChange: () => void): () => void {
  if (typeof MutationObserver === 'undefined' || typeof document === 'undefined') {
    return () => {}
  }
  const observer = new MutationObserver(() => {
    onChange()
  })
  observer.observe(document.documentElement, {
    attributes: true,
    attributeFilter: ['class', 'data-fd-theme', 'data-fd-preset', 'data-theme']
  })
  return () => observer.disconnect()
}
