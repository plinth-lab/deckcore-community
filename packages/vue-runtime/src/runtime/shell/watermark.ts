/** Keep the legacy shell preference and the server-visible entry switch aligned. */
export function setNewAdminMode(enabled: boolean): void {
  const value = enabled ? '1' : '0'
  localStorage.setItem('flowdesk:new-admin', value)
  document.cookie = `flowdesk_new_admin=${value}; path=/; max-age=31536000; SameSite=Lax`
}

export async function copyTextToClipboard(text: string): Promise<void> {
  if (navigator.clipboard?.writeText) {
    await navigator.clipboard.writeText(text)
    return
  }
  const input = document.createElement('textarea')
  input.value = text
  input.style.position = 'fixed'
  input.style.left = '-9999px'
  document.body.appendChild(input)
  input.select()
  document.execCommand('copy')
  input.remove()
}

export type WatermarkThemeMode = 'light' | 'dark'

export interface WatermarkRenderOptions {
  mode?: WatermarkThemeMode
}

export function resolveWatermarkFillStyle(mode: WatermarkThemeMode = 'light'): string {
  // Dark themes strongly amplify light gray strokes; keep both modes subtle and unobtrusive.
  return mode === 'dark'
    ? 'rgba(226, 232, 240, 0.042)'
    : 'rgba(100, 116, 139, 0.085)'
}

export function createWatermarkDataUrl(
  content: string,
  modeOrOptions: WatermarkThemeMode | WatermarkRenderOptions = 'light'
): string {
  if (typeof document === 'undefined') {
    return ''
  }
  const mode: WatermarkThemeMode = typeof modeOrOptions === 'string'
    ? (modeOrOptions === 'dark' ? 'dark' : 'light')
    : (modeOrOptions?.mode === 'dark' ? 'dark' : 'light')
  const canvas = document.createElement('canvas')
  const width = 240
  const height = 160
  canvas.width = width
  canvas.height = height
  const context = canvas.getContext('2d')
  if (!context) {
    return ''
  }
  context.textAlign = 'center'
  context.textBaseline = 'middle'
  context.font = '13px -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif'
  context.fillStyle = resolveWatermarkFillStyle(mode)
  context.rotate(-Math.PI / 180 * 28)
  const lines = content.split('&')
  const x = width / 4
  const y = height / 2
  lines.forEach((line, index) => {
    context.fillText(line, x, y + index * 20)
  })
  return canvas.toDataURL()
}

export function formatWatermarkTime(date: Date): string {
  const pad = (value: number) => String(value).padStart(2, '0')
  return [
    date.getFullYear(),
    pad(date.getMonth() + 1),
    pad(date.getDate())
  ].join('-') + ' ' + [
    pad(date.getHours()),
    pad(date.getMinutes()),
    pad(date.getSeconds())
  ].join(':')
}
