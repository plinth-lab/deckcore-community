export interface OutlineItem {
  key: string
  pos: number
  level: number
  text: string
  prefix?: string
}

export interface DraggableBlockRange {
  from: number
  to: number
  isListItem: boolean
  parentPos: number
}

export function normalizeHexColor(raw: string): string | null {
  const trimmed = raw.trim()
  const withHash = trimmed.startsWith('#') ? trimmed : `#${trimmed}`
  if (/^#[0-9a-fA-F]{6}$/.test(withHash)) return withHash.toLowerCase()
  if (/^#[0-9a-fA-F]{3}$/.test(withHash)) {
    const [, r, g, b] = withHash
    return `#${r}${r}${g}${g}${b}${b}`.toLowerCase()
  }
  return null
}

export function normalizeHexForPicker(raw: string, fallback: string): string {
  return normalizeHexColor(raw) || fallback
}

export function compressImageToDataUrl(file: File): Promise<string> {
  return new Promise((resolve) => {
    const reader = new FileReader()
    reader.onerror = () => resolve('')
    reader.onload = () => {
      const rawUrl = typeof reader.result === 'string' ? reader.result : ''
      if (!rawUrl) {
        resolve('')
        return
      }
      const img = new Image()
      img.onerror = () => resolve(rawUrl)
      img.onload = () => {
        const maxWidth = 1280
        const scale = img.width > maxWidth ? maxWidth / img.width : 1
        const w = Math.max(1, Math.round(img.width * scale))
        const h = Math.max(1, Math.round(img.height * scale))
        const canvas = document.createElement('canvas')
        canvas.width = w
        canvas.height = h
        const ctx = canvas.getContext('2d')
        if (!ctx) {
          resolve(rawUrl)
          return
        }
        ctx.drawImage(img, 0, 0, w, h)
        const webp = canvas.toDataURL('image/webp', 0.82)
        if (webp.startsWith('data:image/webp') && webp.length < rawUrl.length) {
          resolve(webp)
          return
        }
        const jpeg = canvas.toDataURL('image/jpeg', 0.82)
        resolve(jpeg.length < rawUrl.length ? jpeg : rawUrl)
      }
      img.src = rawUrl
    }
    reader.readAsDataURL(file)
  })
}
