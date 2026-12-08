export function collectChatImages(atts?: Array<{ is_image?: boolean; url: string }>): string[] {
  if (!atts) return []
  return atts.filter((a) => a.is_image).map((a) => a.url)
}

export function formatChatBytes(bytes: number): string {
  if (!bytes || bytes < 1024) return `${bytes || 0} B`
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / 1048576).toFixed(2)} MB`
}

export function maskApiKey(k: string): string {
  if (k.length <= 8) return '****'
  return `${k.slice(0, 4)}****${k.slice(-4)}`
}

export async function compressImageToWebp(file: File): Promise<File> {
  // Skip non-images, animated GIFs, or tiny images already <= 30KB
  if (!file.type.startsWith('image/') || file.type === 'image/gif' || file.size <= 30 * 1024) {
    return file
  }
  try {
    const imgUrl = URL.createObjectURL(file)
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const el = new Image()
      el.onload = () => resolve(el)
      el.onerror = reject
      el.src = imgUrl
    })
    URL.revokeObjectURL(imgUrl)

    const maxSide = 1920
    let w = img.naturalWidth || img.width
    let h = img.naturalHeight || img.height
    if (w <= 0 || h <= 0) return file
    if (w > maxSide || h > maxSide) {
      const scale = maxSide / Math.max(w, h)
      w = Math.round(w * scale)
      h = Math.round(h * scale)
    }

    const canvas = document.createElement('canvas')
    canvas.width = w
    canvas.height = h
    const ctx = canvas.getContext('2d')
    if (!ctx) return file
    ctx.drawImage(img, 0, 0, w, h)

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/webp', 0.82))
    if (!blob || blob.size >= file.size) {
      return file
    }
    const baseName = file.name.replace(/\.[^.]+$/, '') || 'image'
    return new File([blob], `${baseName}.webp`, { type: 'image/webp' })
  } catch {
    return file
  }
}
