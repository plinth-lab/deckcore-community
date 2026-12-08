/**
 * Schema Playground 本地沙盒运行引擎。
 *
 * 在浏览器内存中校验 `flowdesk.page.v1` Schema JSON，并执行列表查询、过滤、排序、
 * 分页以及增删改/开关模拟，保证 Playground 无需后端接口且产生零失败网络请求。
 */
import type { FlowDeskAction, FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'
import type { FlowDeskMenuItem } from '../components/layout/types'

/** Selectable real schema page entry extracted from admin bootstrap menus. */
export interface PlaygroundSchemaMenuPage {
  id: string
  name: string
  group: string
  label: string
  path: string
  schemaApi: string
  bootstrapSchema?: FlowDeskPageSchema
}

/**
 * Unwraps both live `/api/flowdesk/schema/*` responses (`{ schema: FlowDeskPageSchema }`)
 * and already-unwrapped `FlowDeskPageSchema` objects from bootstrap caches.
 */
export function unwrapPlaygroundSchemaResponse(raw: unknown): unknown {
  if (raw && typeof raw === 'object' && 'schema' in raw) {
    const inner = (raw as { schema?: unknown }).schema
    if (inner && typeof inner === 'object') {
      return inner
    }
  }
  return raw
}

export interface PlaygroundValidationResult {
  valid: boolean
  schema?: FlowDeskPageSchema
  error?: string
}

export interface PlaygroundListResult {
  rows: Array<Record<string, unknown>>
  pagination: {
    page: number
    pageSize: number
    total: number
    hasMore: boolean
  }
}

export interface PlaygroundMutationResult {
  rows: Array<Record<string, unknown>>
  message: string
  record?: Record<string, unknown>
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** 校验用户编辑的 Schema JSON 文本是否符合 `flowdesk.page.v1` 基本结构契约。 */
export function validatePlaygroundSchemaJson(rawJson: string): PlaygroundValidationResult {
  const text = String(rawJson || '').trim()
  if (!text) {
    return { valid: false, error: 'Schema JSON 不能为空' }
  }
  let parsed: unknown
  try {
    parsed = JSON.parse(text)
  } catch (error) {
    return {
      valid: false,
      error: `JSON 语法错误：${error instanceof Error ? error.message : String(error)}`
    }
  }
  if (!isPlainObject(parsed)) {
    return { valid: false, error: '根节点必须为 JSON 对象' }
  }
  if (parsed.schemaVersion !== 'flowdesk.page.v1' && parsed.schemaVersion !== 'flowdesk.page') {
    return { valid: false, error: 'schemaVersion 须为 "flowdesk.page.v1"' }
  }
  if (!isPlainObject(parsed.page) || !String(parsed.page.key || '').trim()) {
    return { valid: false, error: '缺少 page.key 页面标识' }
  }
  if (!isPlainObject(parsed.table) || !Array.isArray(parsed.table.columns)) {
    return { valid: false, error: '缺少 table.columns 列定义数组' }
  }
  const rawTable = parsed.table
  const rawColumns = rawTable.columns as unknown[]
  for (let i = 0; i < rawColumns.length; i += 1) {
    const col = rawColumns[i]
    if (!isPlainObject(col) || !String(col.key || '').trim()) {
      return { valid: false, error: `table.columns[${i}] 必须包含有效 key 字段` }
    }
  }
  const rawPagination = isPlainObject(rawTable.pagination) ? rawTable.pagination : {}
  const rawPageSize = Number(rawPagination.pageSize)
  const pageSize = Number.isFinite(rawPageSize) && rawPageSize >= 1 ? Math.round(rawPageSize) : 20
  const rawPageSizes = Array.isArray(rawPagination.pageSizes)
    ? rawPagination.pageSizes.map(Number).filter((size) => Number.isFinite(size) && size >= 1)
    : []
  const paginationMode = rawPagination.mode === 'none' ? 'none' : 'server'
  const selectionMode = rawTable.selection === 'single' || rawTable.selection === 'multiple'
    ? rawTable.selection
    : 'none'
  const normalizedTable: FlowDeskPageSchema['table'] = {
    ...(rawTable as unknown as FlowDeskPageSchema['table']),
    kind: rawTable.kind === 'data' ? 'data' : 'functional',
    rowKey: typeof rawTable.rowKey === 'string' && rawTable.rowKey.trim()
      ? rawTable.rowKey
      : (Array.isArray(rawTable.rowKey) && rawTable.rowKey.length > 0 ? rawTable.rowKey.map(String) : 'id'),
    selection: selectionMode,
    pagination: {
      mode: paginationMode,
      pageSize,
      pageSizes: rawPageSizes.length > 0 ? rawPageSizes : [10, 20, 50]
    },
    columns: rawColumns as unknown as FlowDeskPageSchema['table']['columns']
  }

  if (parsed.filters !== undefined && !Array.isArray(parsed.filters)) {
    return { valid: false, error: 'filters 必须为数组' }
  }
  const rawFilters = Array.isArray(parsed.filters) ? (parsed.filters as unknown[]) : []
  for (let i = 0; i < rawFilters.length; i += 1) {
    const item = rawFilters[i]
    if (!isPlainObject(item) || !String(item.key || '').trim()) {
      return { valid: false, error: `filters[${i}] 必须包含有效 key 字段` }
    }
  }

  if (parsed.actions !== undefined && !Array.isArray(parsed.actions)) {
    return { valid: false, error: 'actions 必须为数组' }
  }
  const rawActions = Array.isArray(parsed.actions) ? (parsed.actions as unknown[]) : []
  for (let i = 0; i < rawActions.length; i += 1) {
    const item = rawActions[i]
    if (!isPlainObject(item) || !String(item.key || '').trim()) {
      return { valid: false, error: `actions[${i}] 必须包含有效 key 字段` }
    }
  }

  if (parsed.forms !== undefined && !isPlainObject(parsed.forms)) {
    return { valid: false, error: 'forms 必须为对象映射' }
  }
  const normalizedForms: FlowDeskPageSchema['forms'] = {}
  if (isPlainObject(parsed.forms)) {
    for (const [formKey, formDef] of Object.entries(parsed.forms)) {
      if (!isPlainObject(formDef) || !Array.isArray(formDef.sections)) {
        return { valid: false, error: `forms.${formKey} 必须包含 sections 数组` }
      }
      const sections = formDef.sections as unknown[]
      for (let sIdx = 0; sIdx < sections.length; sIdx += 1) {
        const sec = sections[sIdx]
        if (!isPlainObject(sec) || !Array.isArray(sec.fields)) {
          return { valid: false, error: `forms.${formKey}.sections[${sIdx}] 必须包含 fields 数组` }
        }
        const fields = sec.fields as unknown[]
        for (let fIdx = 0; fIdx < fields.length; fIdx += 1) {
          const fld = fields[fIdx]
          if (!isPlainObject(fld) || !String(fld.key || '').trim()) {
            return { valid: false, error: `forms.${formKey}.sections[${sIdx}].fields[${fIdx}] 必须包含有效 key 字段` }
          }
        }
      }
      normalizedForms[formKey] = {
        ...(formDef as unknown as FlowDeskPageSchema['forms'][string]),
        key: String(formDef.key || formKey),
        title: String(formDef.title || formKey)
      }
    }
  }

  const normalized: FlowDeskPageSchema = {
    schemaVersion: parsed.schemaVersion,
    page: {
      key: String(parsed.page.key),
      title: String(parsed.page.title || parsed.page.key),
      density: parsed.page.density === 'comfortable' ? 'comfortable' : 'compact'
    },
    api: isPlainObject(parsed.api) ? (parsed.api as Record<string, string>) : {},
    filters: rawFilters as FlowDeskPageSchema['filters'],
    table: normalizedTable,
    forms: normalizedForms,
    actions: rawActions as FlowDeskPageSchema['actions'],
    permissions: isPlainObject(parsed.permissions) ? (parsed.permissions as Record<string, boolean | string>) : {},
    preferences: isPlainObject(parsed.preferences) ? (parsed.preferences as FlowDeskPageSchema['preferences']) : {},
    features: isPlainObject(parsed.features) ? (parsed.features as FlowDeskPageSchema['features']) : {},
    watermark: isPlainObject(parsed.watermark)
      ? { enabled: Boolean(parsed.watermark.enabled), text: String(parsed.watermark.text || '') }
      : { enabled: false, text: '' },
    ui: isPlainObject(parsed.ui) ? parsed.ui : {}
  }
  return { valid: true, schema: normalized }
}

function rowMatchesFilterValue(cellValue: unknown, filterValue: unknown, filterType: string): boolean {
  if (filterValue === undefined || filterValue === null || filterValue === '') {
    return true
  }
  if (Array.isArray(filterValue)) {
    if (filterValue.length === 0) return true
    if (filterType === 'dateRange' || filterType === 'dateTimeRange' || filterType === 'monthRange') {
      const [start, end] = filterValue
      const text = String(cellValue ?? '')
      if (start && text < String(start)) return false
      if (end && text > `${String(end)}\uffff`) return false
      return true
    }
    return filterValue.some((item) => String(item) === String(cellValue ?? ''))
  }
  const needle = String(filterValue).trim().toLowerCase()
  if (!needle) return true
  const haystack = String(cellValue ?? '').toLowerCase()
  if (filterType === 'text') {
    return haystack.includes(needle)
  }
  return haystack === needle || haystack.includes(needle)
}

/** 在本地内存中执行筛选、排序与分页，模拟服务端列表接口响应。 */
export function executePlaygroundQuery(
  schema: FlowDeskPageSchema,
  sourceRows: ReadonlyArray<Record<string, unknown>>,
  params: {
    filters?: Record<string, unknown>
    page?: number
    pageSize?: number
    sortField?: string
    sortOrder?: 'asc' | 'desc' | ''
  } = {}
): PlaygroundListResult {
  const filters = params.filters || {}
  const filtered = sourceRows.filter((row) => {
    for (const filterDef of schema.filters || []) {
      const filterVal = filters[filterDef.key]
      if (filterVal === undefined || filterVal === null || filterVal === '') {
        continue
      }
      if (filterDef.type === 'text') {
        const needle = String(filterVal).trim().toLowerCase()
        if (!needle) continue
        const directMatch = String(row[filterDef.key] ?? '').toLowerCase().includes(needle)
        const nameMatch = filterDef.key === 'app_id' && String(row.game_name ?? '').toLowerCase().includes(needle)
        if (!directMatch && !nameMatch) {
          return false
        }
        continue
      }
      if (!rowMatchesFilterValue(row[filterDef.key], filterVal, filterDef.type)) {
        return false
      }
    }
    return true
  })

  const sorted = [...filtered]
  if (params.sortField && (params.sortOrder === 'asc' || params.sortOrder === 'desc')) {
    const field = params.sortField
    const dir = params.sortOrder === 'asc' ? 1 : -1
    sorted.sort((a, b) => {
      const va = a[field]
      const vb = b[field]
      if (typeof va === 'number' && typeof vb === 'number') {
        return (va - vb) * dir
      }
      return String(va ?? '').localeCompare(String(vb ?? ''), 'zh-CN') * dir
    })
  }

  const pageSize = Math.max(1, Number(params.pageSize || schema.table.pagination.pageSize || 20))
  const total = sorted.length
  if (schema.table.pagination.mode === 'none') {
    return {
      rows: sorted,
      pagination: { page: 1, pageSize: total || pageSize, total, hasMore: false }
    }
  }
  const totalPages = Math.max(1, Math.ceil(total / pageSize))
  const page = Math.max(1, Math.min(Number(params.page || 1), totalPages))
  const start = (page - 1) * pageSize
  return {
    rows: sorted.slice(start, start + pageSize),
    pagination: {
      page,
      pageSize,
      total,
      hasMore: start + pageSize < total
    }
  }
}

function resolvePrimaryRowKey(schema: FlowDeskPageSchema): string {
  return Array.isArray(schema.table.rowKey) ? schema.table.rowKey[0] || 'id' : (schema.table.rowKey || 'id')
}

function nowFormatted(): string {
  const d = new Date()
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

/** 在本地沙盒内存中模拟新增、编辑、删除与行内切换，返回更新后的行集与反馈信息。 */
export function executePlaygroundMutation(
  schema: FlowDeskPageSchema,
  sourceRows: ReadonlyArray<Record<string, unknown>>,
  action: FlowDeskAction | undefined,
  payload: Record<string, unknown>
): PlaygroundMutationResult {
  const rowKey = resolvePrimaryRowKey(schema)
  const rows = sourceRows.map((item) => ({ ...item }))
  const actionKey = action?.key || 'submit'

  if (actionKey === 'delete') {
    const targetId = payload[rowKey]
    const nextRows = rows.filter((item) => String(item[rowKey]) !== String(targetId))
    return {
      rows: nextRows,
      message: `已从沙盒删除记录 (${String(targetId)})`
    }
  }

  if (actionKey === 'create' || (!payload[rowKey] && action?.form)) {
    const nextId = rows.reduce((max, item) => Math.max(max, Number(item[rowKey]) || 0), 100) + 1
    const created: Record<string, unknown> = {
      ...payload,
      [rowKey]: payload[rowKey] || nextId,
      updated_at: nowFormatted()
    }
    return {
      rows: [created, ...rows],
      message: `已在沙盒新增记录 #${String(created[rowKey])}`,
      record: created
    }
  }

  const targetId = payload[rowKey]
  const index = rows.findIndex((item) => String(item[rowKey]) === String(targetId))
  if (index >= 0) {
    const updated: Record<string, unknown> = {
      ...rows[index],
      ...payload,
      updated_at: nowFormatted()
    }
    rows[index] = updated
    return {
      rows,
      message: `${action?.label || '保存'}成功（沙盒内存已更新）`,
      record: updated
    }
  }

  return {
    rows,
    message: `${action?.label || '提交'}校验通过（Playground 本地模拟）`,
    record: { ...payload }
  }
}

/**
 * Flattens nested admin menu trees into unique selectable schema pages so developers
 * can load any real FlowDesk page schema directly into Schema Playground.
 */
export function collectPlaygroundSchemaMenuPages(
  menus?: ReadonlyArray<FlowDeskMenuItem>
): PlaygroundSchemaMenuPage[] {
  if (!Array.isArray(menus) || menus.length === 0) {
    return []
  }
  const seenApis = new Set<string>()
  const result: PlaygroundSchemaMenuPage[] = []

  const walk = (items: ReadonlyArray<FlowDeskMenuItem>, groupTrail: string[]) => {
    for (const item of items) {
      if (!item || typeof item !== 'object') {
        continue
      }
      if (Array.isArray(item.children) && item.children.length > 0) {
        const nextTrail = item.name ? [...groupTrail, item.name] : groupTrail
        walk(item.children, nextTrail)
      }
      const schemaApi = typeof item.schemaApi === 'string' ? item.schemaApi.trim() : ''
      if (!schemaApi || item.contentType === 'iframe' || item.contentType === 'custom' || seenApis.has(schemaApi)) {
        continue
      }
      seenApis.add(schemaApi)
      const group = groupTrail.join(' / ')
      const name = String(item.name || item.id || schemaApi).trim()
      result.push({
        id: item.id || schemaApi,
        name,
        group,
        label: group ? `${group} / ${name}` : name,
        path: String(item.path || ''),
        schemaApi,
        bootstrapSchema: item.bootstrapSchema
      })
    }
  }

  walk(menus, [])
  return result
}

function sampleCellValue(column: FlowDeskColumn, rowIndex: number): unknown {
  const key = column.key.toLowerCase()
  const type = String(column.type || 'text').toLowerCase()
  const day = String((rowIndex % 28) + 1).padStart(2, '0')
  if (type === 'multiline' && column.metricLines && typeof column.metricLines === 'object') {
    const lineObj: Record<string, string> = {}
    Object.keys(column.metricLines).forEach((lineKey, idx) => {
      lineObj[lineKey] = String(Number((12.4 + rowIndex * 3.1 + idx * 1.5).toFixed(2)))
    })
    return lineObj
  }
  const options = Array.isArray(column.options) ? column.options : []
  if (options.length > 0) {
    const picked = options[rowIndex % options.length]
    return picked?.value ?? picked?.label ?? `选项${rowIndex + 1}`
  }
  if (type === 'switch' || type === 'boolean') {
    return rowIndex % 2 === 0 ? 1 : 0
  }
  if (type === 'date' || key.includes('date') || key === 'day') {
    return `2026-12-${day}`
  }
  if (type === 'datetime' || key.endsWith('_at') || key.includes('time')) {
    return `2026-12-${day} 10:${String((rowIndex * 7) % 60).padStart(2, '0')}:00`
  }
  if (type === 'percent' || key.includes('rate') || key.includes('roi') || key.includes('ctr')) {
    return Number((18.5 + rowIndex * 7.25).toFixed(2))
  }
  if (type === 'currency' || type === 'money' || key.includes('cost') || key.includes('revenue') || key.includes('amount')) {
    return Number((1250 + rowIndex * 340.5).toFixed(2))
  }
  if (type === 'number' || type === 'integer' || key.includes('count') || key.includes('num') || key.endsWith('_cnt')) {
    return 100 + rowIndex * 37
  }
  if (type === 'link') {
    return `https://example.invalid/item/${rowIndex + 1}`
  }
  if (key === 'id' || key.endsWith('_id')) {
    return 1001 + rowIndex
  }
  return `${column.title || column.key} #${rowIndex + 1}`
}

/**
 * Generates deterministic in-memory sample rows for any loaded `flowdesk.page.v1` schema
 * so real business pages preview cleanly in Playground without calling business list APIs.
 */
export function generatePlaygroundSampleRows(
  schema: FlowDeskPageSchema,
  count = 8
): Array<Record<string, unknown>> {
  const safeCount = Math.max(1, Math.min(30, Math.round(count)))
  const columns = Array.isArray(schema.table?.columns) ? schema.table.columns : []
  const rowKeys = Array.isArray(schema.table?.rowKey)
    ? schema.table.rowKey
    : [schema.table?.rowKey || 'id']

  const rows: Array<Record<string, unknown>> = []
  for (let i = 0; i < safeCount; i += 1) {
    const row: Record<string, unknown> = {}
    for (const col of columns) {
      if (!col || col.type === 'actions' || col.type === 'selection') {
        continue
      }
      row[col.key] = sampleCellValue(col, i)
    }
    for (const rk of rowKeys) {
      if (rk && (row[rk] === undefined || row[rk] === '')) {
        row[rk] = 1001 + i
      }
    }
    rows.push(row)
  }
  return rows
}
