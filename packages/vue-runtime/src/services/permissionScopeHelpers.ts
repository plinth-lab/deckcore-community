export type MotherChipState = 'full_inherit' | 'partial_inherit' | 'locked_full' | 'partial_locked' | 'none'

export interface CopyMenuItem {
  label: string
  text: string
  preview: string
}

export function toStringList(raw: unknown): string[] {
  if (Array.isArray(raw)) {
    return Array.from(new Set(raw.map((v) => String(v ?? '').trim()).filter(Boolean)))
  }
  if (typeof raw === 'string' && raw.trim() !== '') {
    return Array.from(new Set(raw.split(',').map((v) => v.trim()).filter(Boolean)))
  }
  return []
}

export function isTruthyFlag(raw: unknown): boolean {
  if (Array.isArray(raw)) {
    return raw.some((item) => isTruthyFlag(item))
  }
  return raw === true || raw === 1 || raw === '1' || raw === 'true'
}

export function computeCopyMenuPosition(
  clientX: number,
  clientY: number,
  itemCount: number,
  viewportW = typeof window !== 'undefined' ? (window.innerWidth || 1280) : 1280,
  viewportH = typeof window !== 'undefined' ? (window.innerHeight || 800) : 800
): { left: number; top: number } {
  const menuW = 240
  const menuH = 34 + itemCount * 32
  const left = Math.max(8, Math.min(clientX, viewportW - menuW - 8))
  const top = Math.max(8, Math.min(clientY, viewportH - menuH - 8))
  return { left, top }
}
