/**
 * Cross-platform keyboard shortcut formatting, matching, and user-customizable
 * persistence for the FlowDesk global command palette.
 *
 * Detects macOS vs Windows/Linux so Windows users see `Ctrl+K` / `Ctrl+Shift+F`
 * instead of Mac-only `⌘` glyphs, supports intercepting `Cmd/Ctrl+Shift+F`, and
 * allows users to record and persist their own command palette shortcut.
 */
import { readonly, shallowRef, type DeepReadonly, type ShallowRef } from 'vue'

/**
 * Normalized keyboard shortcut descriptor.
 * `mod` maps to Meta (⌘) on macOS and Ctrl on Windows/Linux.
 */
export interface ShortcutBinding {
  mod: boolean
  shift: boolean
  alt: boolean
  key: string
}

const STORAGE_KEY = 'flowdesk.command.shortcut.v1'

const MODIFIER_KEYS = new Set(['Control', 'Meta', 'Shift', 'Alt', 'OS'])

/** Default primary shortcut: Cmd+K (Mac) / Ctrl+K (Windows/Linux). */
export const DEFAULT_COMMAND_SHORTCUT: Readonly<ShortcutBinding> = Object.freeze({
  mod: true,
  shift: false,
  alt: false,
  key: 'k'
})

/** Built-in secondary global search shortcut: Cmd+Shift+F / Ctrl+Shift+F. */
export const GLOBAL_SEARCH_SHORTCUT: Readonly<ShortcutBinding> = Object.freeze({
  mod: true,
  shift: true,
  alt: false,
  key: 'f'
})

/**
 * Returns true when running on macOS / iOS where Command (⌘) is the primary modifier.
 */
export function isMacPlatform(nav?: { platform?: string; userAgent?: string }): boolean {
  const target = nav || (typeof navigator !== 'undefined' ? navigator : undefined)
  if (!target) {
    return false
  }
  const source = `${target.platform || ''} ${target.userAgent || ''}`
  return /Mac|iPhone|iPad|iPod/i.test(source)
}

/**
 * Formats a shortcut binding into OS-appropriate display parts (e.g. `⌘K` on Mac, `Ctrl+K` on Windows).
 */
export function formatShortcutBinding(binding: ShortcutBinding, mac = isMacPlatform()): string {
  const keyLabel = binding.key.length === 1 ? binding.key.toUpperCase() : binding.key
  if (mac) {
    const parts: string[] = []
    if (binding.mod) parts.push('⌘')
    if (binding.alt) parts.push('⌥')
    if (binding.shift) parts.push('⇧')
    parts.push(keyLabel)
    return parts.join('')
  }
  const parts: string[] = []
  if (binding.mod) parts.push('Ctrl')
  if (binding.alt) parts.push('Alt')
  if (binding.shift) parts.push('Shift')
  parts.push(keyLabel)
  return parts.join('+')
}

/**
 * Formats a shortcut binding as discrete `<kbd>` keycap tokens for the shortcut cheat-sheet.
 */
export function formatShortcutKeycaps(binding: ShortcutBinding, mac = isMacPlatform()): string[] {
  const keyLabel = binding.key.length === 1 ? binding.key.toUpperCase() : binding.key
  const caps: string[] = []
  if (binding.mod) caps.push(mac ? '⌘' : 'Ctrl')
  if (binding.alt) caps.push(mac ? '⌥' : 'Alt')
  if (binding.shift) caps.push(mac ? '⇧' : 'Shift')
  caps.push(keyLabel)
  return caps
}

/**
 * Returns true when a KeyboardEvent matches the given shortcut binding.
 */
export function matchesShortcutEvent(
  event: Pick<KeyboardEvent, 'metaKey' | 'ctrlKey' | 'shiftKey' | 'altKey' | 'key'> & { code?: string },
  binding: ShortcutBinding
): boolean {
  const targetKey = binding.key.toLowerCase()
  const pressedKey = String(event.key || '').toLowerCase()
  const expectedCode = targetKey.length === 1 && /[a-z]/.test(targetKey) ? `Key${targetKey.toUpperCase()}` : ''
  const keyMatched = pressedKey === targetKey || Boolean(expectedCode && event.code === expectedCode)
  if (!keyMatched) {
    return false
  }
  const hasMod = Boolean(event.metaKey || event.ctrlKey)
  return (
    hasMod === binding.mod
    && Boolean(event.shiftKey) === binding.shift
    && Boolean(event.altKey) === binding.alt
  )
}

/**
 * Converts a live keydown event into a valid `ShortcutBinding` for key recording.
 * Requires at least one primary modifier (`mod` or `alt`) so plain typing is never captured.
 */
export function captureShortcutFromEvent(
  event: Pick<KeyboardEvent, 'metaKey' | 'ctrlKey' | 'shiftKey' | 'altKey' | 'key'>
): ShortcutBinding | null {
  const rawKey = String(event.key || '')
  if (!rawKey || MODIFIER_KEYS.has(rawKey) || rawKey === 'Escape' || rawKey === 'Enter' || rawKey === 'Tab') {
    return null
  }
  const mod = Boolean(event.metaKey || event.ctrlKey)
  const alt = Boolean(event.altKey)
  const shift = Boolean(event.shiftKey)
  if (!mod && !alt) {
    return null
  }
  const normalizedKey = rawKey.length === 1 ? rawKey.toLowerCase() : rawKey
  return { mod, shift, alt, key: normalizedKey }
}

function sanitizeBinding(raw: unknown): ShortcutBinding | null {
  if (!raw || typeof raw !== 'object') {
    return null
  }
  const record = raw as Record<string, unknown>
  const key = typeof record.key === 'string' ? record.key.trim().toLowerCase() : ''
  const mod = Boolean(record.mod)
  const shift = Boolean(record.shift)
  const alt = Boolean(record.alt)
  if (!key || (!mod && !alt) || MODIFIER_KEYS.has(key)) {
    return null
  }
  return { mod, shift, alt, key }
}

function readStoredBinding(storage?: Pick<Storage, 'getItem'> | null): ShortcutBinding {
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (!target) {
    return { ...DEFAULT_COMMAND_SHORTCUT }
  }
  try {
    const raw = target.getItem(STORAGE_KEY)
    if (!raw) {
      return { ...DEFAULT_COMMAND_SHORTCUT }
    }
    const parsed = sanitizeBinding(JSON.parse(raw))
    return parsed || { ...DEFAULT_COMMAND_SHORTCUT }
  } catch {
    return { ...DEFAULT_COMMAND_SHORTCUT }
  }
}

const customShortcutRef: ShallowRef<ShortcutBinding> = shallowRef(readStoredBinding())

/**
 * Returns a reactive readonly ref to the active command palette primary shortcut.
 */
export function useCommandPaletteShortcut(): DeepReadonly<ShallowRef<ShortcutBinding>> {
  return readonly(customShortcutRef)
}

/**
 * Persists a custom command palette shortcut binding and updates all subscribers.
 */
export function saveCommandPaletteShortcut(
  binding: ShortcutBinding,
  storage?: Pick<Storage, 'setItem'> | null
): ShortcutBinding {
  const valid = sanitizeBinding(binding) || { ...DEFAULT_COMMAND_SHORTCUT }
  customShortcutRef.value = valid
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (target) {
    try {
      target.setItem(STORAGE_KEY, JSON.stringify(valid))
    } catch {
      // Keep in-memory binding if storage is unavailable.
    }
  }
  return valid
}

/**
 * Resets the command palette primary shortcut back to the default (`Cmd+K` / `Ctrl+K`).
 */
export function resetCommandPaletteShortcut(storage?: Pick<Storage, 'removeItem'> | null): ShortcutBinding {
  const fallback = { ...DEFAULT_COMMAND_SHORTCUT }
  customShortcutRef.value = fallback
  const target = storage ?? (typeof localStorage !== 'undefined' ? localStorage : null)
  if (target) {
    try {
      target.removeItem(STORAGE_KEY)
    } catch {
      // Ignore storage errors.
    }
  }
  return fallback
}
