/**
 * Reactive bridge publishing the active FlowDesk business schema page context
 * (page identity, active filters, visible columns, and selected row summary)
 * so the AI Assistant / Data Export workbench can generate context-aware queries.
 */
import { readonly, shallowRef, type DeepReadonly, type ShallowRef } from 'vue'

/**
 * Lightweight descriptor of a visible table column on the active business page.
 */
export interface ActivePageColumnSummary {
  key: string
  title: string
}

/**
 * Sanitized snapshot of the currently active business schema page.
 */
export interface ActivePageContextSnapshot {
  pageKey: string
  pageTitle: string
  activeFilters: Record<string, unknown>
  hasUnqueriedFilterChanges: boolean
  visibleColumns: ActivePageColumnSummary[]
  selectedRowCount: number
  selectedRowsSample: Record<string, unknown>[]
  totalRows: number
  updatedAt: number
}

/**
 * Input payload accepted by `publishActivePageContext`.
 */
export interface PublishActivePageContextInput {
  pageKey: string
  pageTitle: string
  filters?: Record<string, unknown>
  hasUnqueriedFilterChanges?: boolean
  visibleColumns?: ReadonlyArray<{ key?: string; title?: string }>
  selectedRows?: ReadonlyArray<Record<string, unknown>>
  totalRows?: number
}

const MAX_VISIBLE_COLUMNS = 120
const MAX_SAMPLE_ROWS = 5
const MAX_SAMPLE_FIELDS = 12
const MAX_STRING_LEN = 120

const activeContextRef: ShallowRef<ActivePageContextSnapshot | null> = shallowRef(null)

function sanitizeScalar(value: unknown): string | number | boolean | null {
  if (typeof value === 'boolean') {
    return value
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : null
  }
  if (typeof value === 'string') {
    const trimmed = value.trim()
    if (!trimmed) {
      return null
    }
    return trimmed.length > MAX_STRING_LEN ? `${trimmed.slice(0, MAX_STRING_LEN)}…` : trimmed
  }
  return null
}

function sanitizeFilterValue(value: unknown): unknown {
  if (Array.isArray(value)) {
    const items = value
      .map((item) => sanitizeScalar(item))
      .filter((item): item is string | number | boolean => item !== null)
      .slice(0, 20)
    return items.length > 0 ? items : undefined
  }
  const scalar = sanitizeScalar(value)
  return scalar !== null ? scalar : undefined
}

function sanitizeFilters(filters?: Record<string, unknown>): Record<string, unknown> {
  if (!filters || typeof filters !== 'object') {
    return {}
  }
  const out: Record<string, unknown> = {}
  for (const [key, raw] of Object.entries(filters)) {
    if (!key || key.startsWith('__fd_')) {
      continue
    }
    const clean = sanitizeFilterValue(raw)
    if (clean !== undefined) {
      out[key] = clean
    }
  }
  return out
}

function sanitizeSampleRows(rows?: ReadonlyArray<Record<string, unknown>>): Record<string, unknown>[] {
  if (!Array.isArray(rows) || rows.length === 0) {
    return []
  }
  return rows.slice(0, MAX_SAMPLE_ROWS).map((row) => {
    const clean: Record<string, unknown> = {}
    let fieldCount = 0
    for (const [key, raw] of Object.entries(row || {})) {
      if (fieldCount >= MAX_SAMPLE_FIELDS) {
        break
      }
      if (!key || key.startsWith('__fd_')) {
        continue
      }
      const scalar = sanitizeScalar(raw)
      if (scalar !== null) {
        clean[key] = scalar
        fieldCount += 1
      }
    }
    return clean
  })
}

/**
 * Publishes the active business page's sanitized state to the global reactive context bridge.
 */
export function publishActivePageContext(input: PublishActivePageContextInput): ActivePageContextSnapshot | null {
  const pageKey = String(input.pageKey || '').trim()
  const pageTitle = String(input.pageTitle || '').trim()
  if (!pageKey && !pageTitle) {
    return null
  }
  const visibleColumns: ActivePageColumnSummary[] = (input.visibleColumns || [])
    .map((col) => ({
      key: String(col?.key || '').trim(),
      title: String(col?.title || col?.key || '').trim()
    }))
    .filter((col) => Boolean(col.key))
    .slice(0, MAX_VISIBLE_COLUMNS)

  const selectedRows = Array.isArray(input.selectedRows) ? input.selectedRows : []
  const snapshot: ActivePageContextSnapshot = {
    pageKey,
    pageTitle: pageTitle || pageKey,
    activeFilters: sanitizeFilters(input.filters),
    hasUnqueriedFilterChanges: input.hasUnqueriedFilterChanges === true,
    visibleColumns,
    selectedRowCount: selectedRows.length,
    selectedRowsSample: sanitizeSampleRows(selectedRows),
    totalRows: Number.isFinite(Number(input.totalRows)) ? Math.max(0, Number(input.totalRows)) : 0,
    updatedAt: Date.now()
  }
  activeContextRef.value = snapshot
  return snapshot
}

/**
 * Clears the currently published business page context.
 */
export function clearActivePageContext(): void {
  activeContextRef.value = null
}

/**
 * Returns a readonly reactive ref to the latest active business page context.
 */
export function useActivePageContext(): DeepReadonly<ShallowRef<ActivePageContextSnapshot | null>> {
  return readonly(activeContextRef)
}

/**
 * Formats an active page context snapshot into a concise structured prompt block
 * for AI Data Export or indicator anomaly analysis.
 */
export function formatActivePageContextPrompt(
  ctx: ActivePageContextSnapshot | DeepReadonly<ActivePageContextSnapshot>,
  intent: 'export' | 'analyze' | 'custom' = 'export',
  userMessage?: string
): string {
  const lines: string[] = [
    `【当前关联页面】${ctx.pageTitle}${ctx.pageKey ? ` (${ctx.pageKey})` : ''}`
  ]
  const filterEntries = Object.entries(ctx.activeFilters || {})
  if (filterEntries.length > 0) {
    const filterText = filterEntries
      .map(([key, val]) => `${key}=${Array.isArray(val) ? val.join(',') : String(val)}`)
      .join('；')
    const suffix = ctx.hasUnqueriedFilterChanges ? '（注：页面输入框有未重新查询的改动，此处为上次成功查询条件）' : ''
    lines.push(`【当前筛选条件】${filterText}${suffix}`)
  }
  if (ctx.visibleColumns.length > 0) {
    const colText = ctx.visibleColumns
      .map((col) => (col.title && col.title !== col.key ? `${col.title}(${col.key})` : col.key))
      .join('、')
    lines.push(`【当前展示列（共 ${ctx.visibleColumns.length} 列）】${colText}`)
  }
  if (ctx.selectedRowCount > 0) {
    lines.push(`【已选中记录】${ctx.selectedRowCount} 条`)
    if (ctx.selectedRowsSample.length > 0) {
      lines.push(`【选中行样例】${JSON.stringify(ctx.selectedRowsSample)}`)
    }
  }
  if (userMessage && userMessage.trim()) {
    lines.push(`【用户需求】${userMessage.trim()}`)
  } else if (intent === 'analyze') {
    lines.push('【用户需求】请基于当前页面的筛选条件和选中行数据，帮我分析关键指标波动并给出需要重点排查的维度。')
  } else {
    lines.push('【用户需求】请严格按照当前页面的筛选条件和展示字段，帮我生成对应的数据导出方案。')
  }
  return lines.join('\n')
}
