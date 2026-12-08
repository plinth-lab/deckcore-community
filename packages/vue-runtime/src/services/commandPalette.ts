import type { FlowDeskMenuItem, FlowDeskTabItem } from '../components/layout/types'

export type CommandPaletteGroup = 'entity' | 'recent' | 'menu' | 'action'

export interface CommandPaletteItem {
  id: string
  group: CommandPaletteGroup
  title: string
  subtitle?: string
  keywords?: string[]
  shortcut?: string
  badge?: string
  payload?: unknown
}

export interface CommandPaletteEntityResolver {
  id: string
  resolve: (query: string) => CommandPaletteItem[]
}

export interface CommandPaletteShortcutDoc {
  keys: string[]
  description: string
  scope: string
}

export const FLOWDESK_SHORTCUTS: ReadonlyArray<CommandPaletteShortcutDoc> = [
  { keys: ['⌘/Ctrl', 'K'], description: '打开全局命令面板（搜菜单、切主题、快捷动作）', scope: '全局' },
  { keys: ['?'], description: '打开快捷键速查浮层', scope: '全局（非输入态）' },
  { keys: ['Esc'], description: '逐层关闭当前顶层弹窗 / 抽屉 / 命令面板', scope: '全局' },
  { keys: ['⌘/Ctrl', 'Enter'], description: '触发当前页面搜索查询', scope: '列表页' },
  { keys: ['⌘/Ctrl', 'S'], description: '保存当前打开的编辑表单 / 文档', scope: '表单 / 文档' },
  { keys: ['↑ / ↓', 'Enter'], description: '在命令面板中上下选择并执行', scope: '命令面板' },
  { keys: ['表头右键'], description: '临时冻结列、开启列数据条或热力色阶、复制列名', scope: '数据表格' },
  { keys: ['拖选 / Shift'], description: '框选单元格实时算求和/均值/极值，支持复制或作图', scope: '数据表格' },
  { keys: ['双击单元格'], description: '进入单元格局部文本选择模式', scope: '数据表格' }
]

const entityResolvers: CommandPaletteEntityResolver[] = []

/** Register an extensible business entity quick-jump resolver (e.g. app_id, mother_id, order_id). */
export function registerCommandEntityResolver(resolver: CommandPaletteEntityResolver): () => void {
  const existingIdx = entityResolvers.findIndex((item) => item.id === resolver.id)
  if (existingIdx >= 0) {
    entityResolvers[existingIdx] = resolver
  } else {
    entityResolvers.push(resolver)
  }
  return () => {
    const idx = entityResolvers.findIndex((item) => item.id === resolver.id)
    if (idx >= 0) {
      entityResolvers.splice(idx, 1)
    }
  }
}

export function clearCommandEntityResolvers(): void {
  entityResolvers.length = 0
}

const PINYIN_BOUNDARY_CHARS = '阿八嚓哒妸发旮哈讥咔垃妈拿噢妑七呥扨它穵夕丫帀'
const PINYIN_INITIAL_LETTERS = 'ABCDEFGHJKLMNOPQRSTWXYZ'

/** Extract ASCII + lightweight Chinese pinyin initials for zero-dependency fuzzy search. */
export function toPinyinInitials(input: string): string {
  const text = String(input || '').trim()
  if (!text) {
    return ''
  }
  let out = ''
  for (const ch of text) {
    if (/[a-zA-Z0-9]/.test(ch)) {
      out += ch.toLowerCase()
      continue
    }
    if (/[\u4e00-\u9fa5]/.test(ch)) {
      let matched = ''
      for (let i = PINYIN_BOUNDARY_CHARS.length - 1; i >= 0; i -= 1) {
        if (ch.localeCompare(PINYIN_BOUNDARY_CHARS[i], 'zh-CN') >= 0) {
          matched = PINYIN_INITIAL_LETTERS[i].toLowerCase()
          break
        }
      }
      if (matched) {
        out += matched
      }
    }
  }
  return out
}

/** Flatten nested menu tree into leaf navigable CommandPaletteItem entries with breadcrumb subtitles. */
export function flattenMenuCommands(
  menus: ReadonlyArray<FlowDeskMenuItem>,
  ancestors: string[] = []
): CommandPaletteItem[] {
  const result: CommandPaletteItem[] = []
  for (const item of menus) {
    const label = String(item.name || '').trim()
    const nextAncestors = label ? [...ancestors, label] : ancestors
    const children = Array.isArray(item.children) ? item.children : []
    if (children.length > 0) {
      result.push(...flattenMenuCommands(children, nextAncestors))
      continue
    }
    const path = String(item.path || '').trim()
    if (!label && !path) {
      continue
    }
    const breadcrumb = ancestors.length > 0 ? ancestors.join(' / ') : undefined
    const subtitle = breadcrumb ? (path ? `${breadcrumb} · ${path}` : breadcrumb) : path || undefined
    result.push({
      id: `menu:${item.id}`,
      group: 'menu',
      title: label || path,
      subtitle,
      keywords: [path, breadcrumb || '', toPinyinInitials(label), toPinyinInitials(breadcrumb || '')].filter(Boolean),
      payload: item
    })
  }
  return result
}

export function buildRecentTabCommands(
  tabs: ReadonlyArray<FlowDeskTabItem>,
  activeTabId?: string
): CommandPaletteItem[] {
  return tabs.map((tab) => ({
    id: `recent:${tab.id}`,
    group: 'recent',
    title: tab.name || tab.path || tab.id,
    subtitle: tab.path || undefined,
    badge: tab.id === activeTabId ? '当前' : '已打开',
    keywords: [tab.path || '', toPinyinInitials(tab.name || '')].filter(Boolean),
    payload: tab
  }))
}

/** Built-in heuristic entity quick-jump hints for common IDs (app_id, mother_id, order_id). */
export function resolveBuiltinEntityHints(query: string): CommandPaletteItem[] {
  const trimmed = query.trim()
  if (!trimmed) {
    return []
  }
  const items: CommandPaletteItem[] = []
  const explicitMatch = trimmed.match(/^(app_id|mother_id|order_id|uid)\s*[:=]\s*([^\s]+)$/i)
  if (explicitMatch) {
    const field = explicitMatch[1].toLowerCase()
    const val = explicitMatch[2]
    items.push({
      id: `entity:${field}:${val}`,
      group: 'entity',
      title: `按 ${field} = ${val} 快速检索`,
      subtitle: '复制并用于当前业务查询',
      badge: field,
      payload: { entityType: field, value: val }
    })
    return items
  }
  if (/^[a-zA-Z]{1,4}\d{5,}$/.test(trimmed) || /^\d{6,20}$/.test(trimmed)) {
    items.push({
      id: `entity:id:${trimmed}`,
      group: 'entity',
      title: `快速定位业务编号「${trimmed}」`,
      subtitle: '可作为 app_id / mother_id / 订单号 跳转或复制',
      badge: 'ID',
      payload: { entityType: 'id', value: trimmed }
    })
  }
  return items
}

export function scoreCommandMatch(item: CommandPaletteItem, rawQuery: string): number {
  const query = rawQuery.trim().toLowerCase()
  if (!query) {
    return 1
  }
  const title = item.title.toLowerCase()
  const subtitle = (item.subtitle || '').toLowerCase()
  const initials = toPinyinInitials(item.title)
  const keywords = (item.keywords || []).map((k) => k.toLowerCase())

  if (title === query) return 120
  if (title.startsWith(query)) return 100
  if (initials && initials.startsWith(query)) return 90
  if (title.includes(query)) return 80
  if (initials && initials.includes(query)) return 70
  if (subtitle.includes(query)) return 60
  if (keywords.some((k) => k.includes(query))) return 55

  // Ordered subsequence fuzzy match against title or pinyin initials
  const targets = [title, initials].filter(Boolean)
  for (const target of targets) {
    let qi = 0
    for (let ti = 0; ti < target.length && qi < query.length; ti += 1) {
      if (target[ti] === query[qi]) {
        qi += 1
      }
    }
    if (qi === query.length) {
      return 35
    }
  }
  return 0
}

export function filterCommandPaletteItems(
  baseItems: ReadonlyArray<CommandPaletteItem>,
  query: string,
  limit = 40,
  extraEntityResolver?: (query: string) => CommandPaletteItem[]
): CommandPaletteItem[] {
  const trimmed = query.trim()
  const customEntities: CommandPaletteItem[] = []
  if (trimmed) {
    for (const resolver of entityResolvers) {
      try {
        customEntities.push(...resolver.resolve(trimmed))
      } catch {
        // Isolate faulty external resolver
      }
    }
    if (extraEntityResolver) {
      try {
        customEntities.push(...extraEntityResolver(trimmed))
      } catch {
        // Isolate faulty caller entity resolver
      }
    }
    if (customEntities.length === 0 && !extraEntityResolver) {
      customEntities.push(...resolveBuiltinEntityHints(trimmed))
    }
  }

  if (!trimmed) {
    return baseItems.slice(0, limit)
  }

  const scored: Array<{ item: CommandPaletteItem; score: number; index: number }> = []
  baseItems.forEach((item, index) => {
    const score = scoreCommandMatch(item, trimmed)
    if (score > 0) {
      scored.push({ item, score, index })
    }
  })

  scored.sort((a, b) => (b.score - a.score) || (a.index - b.index))
  return [...customEntities, ...scored.map((entry) => entry.item)].slice(0, limit)
}

export function isEditableKeyboardTarget(target: EventTarget | null): boolean {
  if (!target || typeof target !== 'object') {
    return false
  }
  const el = target as { tagName?: string; isContentEditable?: boolean; closest?: (s: string) => unknown }
  const tag = String(el.tagName || '').toUpperCase()
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
    return true
  }
  if (el.isContentEditable) {
    return true
  }
  if (typeof el.closest === 'function' && el.closest('[contenteditable="true"], [contenteditable=""], .ProseMirror, .cm-editor')) {
    return true
  }
  return false
}
