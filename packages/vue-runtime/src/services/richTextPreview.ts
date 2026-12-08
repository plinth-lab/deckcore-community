/**
 * Multi-device rich text preview utilities: device presets, DOMPurify-sanitized
 * sandboxed iframe srcdoc generation, layout safety linting, and text statistics.
 */
import DOMPurify from 'dompurify'

export type RichTextPreviewSkin = 'light' | 'dark' | 'game-dark'
export interface RichTextDevicePreset {
  id: string
  label: string
  width: number
  height: number
  safeAreaTop?: number
  safeAreaBottom?: number
  notch?: boolean
  defaultSkin?: RichTextPreviewSkin
}

export const devicePresets: readonly RichTextDevicePreset[] = Object.freeze([
  { id: 'pc', label: 'PC', width: 1280, height: 800 },
  { id: 'ios', label: 'iOS', width: 390, height: 844, safeAreaTop: 47, safeAreaBottom: 34, notch: true },
  { id: 'android', label: 'Android', width: 360, height: 800 },
  { id: 'ipad', label: 'iPad', width: 768, height: 1024 },
  { id: 'game-modal', label: 'Game Modal', width: 640, height: 420, defaultSkin: 'game-dark' as const }
].map((preset) => Object.freeze(preset)))

function dimension(value: number | undefined, fallback: number, min: number, max: number): number {
  return Number.isFinite(value) ? Math.max(min, Math.min(max, Math.round(value!))) : fallback
}

/** Custom canvases are clamped to 240–3840 × 160–2160 CSS pixels before rotation. */
export function resolveDeviceDimensions(presetId: string, rotated = false, customWidth?: number, customHeight?: number) {
  const preset = devicePresets.find((item) => item.id === presetId) ?? devicePresets[0]!
  const width = presetId === 'custom' ? dimension(customWidth, 640, 240, 3840) : preset.width
  const height = presetId === 'custom' ? dimension(customHeight, 480, 160, 2160) : preset.height
  return {
    width: rotated ? height : width,
    height: rotated ? width : height,
    safeAreaTop: rotated ? 0 : preset.safeAreaTop ?? 0,
    safeAreaBottom: rotated ? 0 : preset.safeAreaBottom ?? 0,
    notch: preset.notch === true,
    defaultSkin: preset.defaultSkin ?? 'light' as RichTextPreviewSkin
  }
}

export interface RichTextPreviewOptions {
  skin: RichTextPreviewSkin
  width: number
  height: number
  safeAreaTop?: number
  safeAreaBottom?: number
}

function cleanHtml(html: string): string {
  return DOMPurify.sanitize(html, {
    USE_PROFILES: { html: true },
    FORBID_TAGS: ['style', 'iframe', 'form', 'input', 'button', 'textarea', 'select', 'base', 'meta', 'link'],
    FORBID_ATTR: ['srcdoc', 'autofocus']
  })
}

function parseHtml(html: string): Document {
  return new DOMParser().parseFromString(cleanHtml(html), 'text/html')
}

/**
 * Renders sanitized rich-text HTML into a CSP-sandboxed iframe `srcdoc` document
 * with theme skin palette variables and optional top/bottom device safe-area overlays.
 */
export function buildPreviewSrcdoc(html: string, options: RichTextPreviewOptions): string {
  const width = dimension(options.width, 640, 160, 3840)
  const height = dimension(options.height, 480, 160, 3840)
  const top = dimension(options.safeAreaTop, 0, 0, Math.floor(height / 2))
  const bottom = dimension(options.safeAreaBottom, 0, 0, Math.floor(height / 2))
  const palettes: Record<RichTextPreviewSkin, { background: string; foreground: string; link: string; border: string }> = {
    light: { background: '#ffffff', foreground: '#182230', link: '#2563eb', border: '#d0d5dd' },
    dark: { background: '#161b24', foreground: '#e5eaf2', link: '#93b4ff', border: '#394252' },
    'game-dark': { background: '#171a23', foreground: '#f0e7d6', link: '#eac57a', border: '#776443' }
  }
  const skin = Object.prototype.hasOwnProperty.call(palettes, options.skin) ? options.skin : 'light'
  const palette = palettes[skin]
  const guide = (edge: 'top' | 'bottom', size: number) => size > 0
    ? `<div class="fd-safe-area fd-safe-area-${edge}" aria-hidden="true" style="${edge}:0;height:${size}px"></div>` : ''
  const previewCss = `
:root {
  color-scheme: ${skin === 'light' ? 'light' : 'dark'};
  --fd-bg-canvas: ${palette.background};
  --fd-text-primary: ${palette.foreground};
  --fd-primary: ${palette.link};
  --fd-border-default: ${palette.border};
}

*, *::before, *::after {
  box-sizing: border-box;
}

html {
  margin: 0;
  min-height: 100%;
  background: var(--fd-bg-canvas, #ffffff);
  color: var(--fd-text-primary, #182230);
}

body {
  margin: 0;
  padding: ${top}px 16px ${bottom}px;
  font: 14px/1.6 system-ui, sans-serif;
  overflow-wrap: anywhere;
  min-height: ${height}px;
}

p, h1, h2, h3, h4, h5, h6, ul, ol, blockquote, pre, table {
  margin: 0 0 1em;
}

img {
  max-width: 100%;
  height: auto;
  vertical-align: middle;
}

a {
  color: var(--fd-primary, #2563eb);
}

table {
  border-collapse: collapse;
}

td, th {
  border: 1px solid var(--fd-border-default, #d0d5dd);
  padding: 6px 10px;
}

pre {
  white-space: pre-wrap;
}

blockquote {
  margin-left: 0;
  padding-left: 12px;
  border-left: 3px solid var(--fd-border-default, #d0d5dd);
}

.fd-safe-area {
  position: fixed;
  left: 0;
  right: 0;
  z-index: 2147483647;
  pointer-events: none;
  background: repeating-linear-gradient(
    135deg,
    transparent,
    transparent 6px,
    var(--fd-warning-soft, #d9972826) 6px,
    var(--fd-warning-soft, #d9972826) 12px
  );
  border-block: 1px dashed var(--fd-warning, #d99728);
}`.trim()
  return `<!doctype html><html lang="zh-CN" data-skin="${skin}"><head><meta charset="utf-8">
<meta name="viewport" content="width=${width},initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src https: data: blob:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<style>
${previewCss}
</style></head><body>${cleanHtml(html)}${guide('top', top)}${guide('bottom', bottom)}</body></html>`
}

export interface RichTextLayoutIssue {
  code: 'overwide-image' | 'overwide-table' | 'missing-alt' | 'small-font' | 'insecure-link'
  severity: 'warning' | 'error'
  message: string
  detail: string
}

/**
 * Checks sanitized HTML for mobile/desktop viewport overflows, missing image alt text,
 * tiny sub-12px typography, and insecure `http://` links.
 */
export function lintRichTextLayout(html: string, viewportWidth: number): RichTextLayoutIssue[] {
  const doc = parseHtml(html)
  const issues: RichTextLayoutIssue[] = []
  const pixelWidth = (value: string) => /^\s*\d+(?:\.\d+)?(?:px)?\s*$/i.test(value) ? Number.parseFloat(value) : 0
  doc.querySelectorAll<HTMLElement>('table,img').forEach((element) => {
    const width = Math.max(pixelWidth(element.getAttribute('width') ?? ''), pixelWidth(element.style.width), pixelWidth(element.style.minWidth))
    if (width > viewportWidth) {
      const image = element.tagName === 'IMG'
      issues.push({ code: image ? 'overwide-image' : 'overwide-table', severity: 'error', message: image ? '图片超出视口宽度' : '表格超出视口宽度', detail: `${element.tagName.toLowerCase()}: ${width}px > ${viewportWidth}px` })
    }
  })
  doc.querySelectorAll('img').forEach((element) => {
    if (!element.getAttribute('alt')?.trim()) issues.push({ code: 'missing-alt', severity: 'warning', message: '图片缺少替代文本', detail: element.getAttribute('src') ?? 'img' })
  })
  doc.querySelectorAll<HTMLElement>('[style]').forEach((element) => {
    const fontSize = element.style.fontSize
    if (/^\d*(?:\.\d+)?px$/i.test(fontSize) && Number.parseFloat(fontSize) < 12) {
      issues.push({ code: 'small-font', severity: 'warning', message: '字号小于 12px', detail: `${element.tagName.toLowerCase()}: ${fontSize}` })
    }
  })
  doc.querySelectorAll('a[href]').forEach((element) => {
    const href = element.getAttribute('href')?.trim() ?? ''
    if (/^http:\/\//i.test(href)) issues.push({ code: 'insecure-link', severity: 'warning', message: '外部链接未使用 HTTPS', detail: href })
  })
  return issues
}

/** Summarizes plain text, character/word counts, images, and links from sanitized rich-text HTML. */
export function summarizeRichText(html: string) {
  const doc = parseHtml(html)
  doc.querySelectorAll('br').forEach((node) => node.replaceWith('\n'))
  doc.querySelectorAll('p,div,li,tr,h1,h2,h3,h4,h5,h6,blockquote,pre').forEach((node) => node.append('\n'))
  const plainText = (doc.body.textContent ?? '').replace(/[\t\f\v ]+/g, ' ').replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n').trim()
  return {
    plainText,
    charCount: Array.from(plainText).length,
    wordCount: plainText.match(/\S+/gu)?.length ?? 0,
    imageCount: doc.querySelectorAll('img').length,
    linkCount: doc.querySelectorAll('a[href]').length
  }
}
