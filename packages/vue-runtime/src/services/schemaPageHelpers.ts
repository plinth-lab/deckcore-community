import DOMPurify from 'dompurify'
import type {
  FlowDeskAction,
  FlowDeskColumn,
  FlowDeskEmptyState,
  FlowDeskOption,
  FlowDeskPageSchema
} from '../schema/types'

export type FeatureDocTab = 'shared' | 'personal'
export type FeatureDocSaveStatus = 'idle' | 'draft' | 'saving' | 'saved' | 'local' | 'readonly'

export function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

export function isRecord(value: unknown): value is Record<string, unknown> {
  return isPlainRecord(value)
}

export function isAbortError(error: unknown): boolean {
  return error instanceof DOMException && error.name === 'AbortError'
}

export function isLegacySummaryRow(row: Record<string, unknown>, rowKey: string | string[]): boolean {
  return typeof rowKey === 'string' && row[rowKey] === '__sum'
}

export function hydrateRowset(
  frame: { columns?: string[]; rows?: Array<Record<string, unknown>> },
  previousColumns: string[] | null
): Array<Record<string, unknown>> {
  const sourceRows = frame.rows || []
  const columns = Array.isArray(frame.columns)
    ? frame.columns
    : previousColumns
  if (!columns) {
    return sourceRows
  }
  const rowCount = sourceRows.length
  const colCount = columns.length
  const hydrated = new Array<Record<string, unknown>>(rowCount)
  for (let rowIndex = 0; rowIndex < rowCount; rowIndex += 1) {
    const row = sourceRows[rowIndex]
    if (!Array.isArray(row)) {
      hydrated[rowIndex] = row
      continue
    }
    if (row.length !== colCount) {
      throw new Error(`分片列数据长度不一致：应为 ${colCount}，实际 ${row.length}（第 ${rowIndex + 1} 行）`)
    }
    const object: Record<string, unknown> = {}
    for (let index = 0; index < colCount; index += 1) {
      object[columns[index]] = row[index]
    }
    hydrated[rowIndex] = object
  }
  return hydrated
}

export function appendRecordQueryValue(query: URLSearchParams, field: string, value: unknown): void {
  if (value === undefined || value === null || value === '') {
    return
  }
  if (Array.isArray(value)) {
    query.set(field, value.map(String).join(','))
    return
  }
  if (typeof value !== 'object') {
    query.set(field, String(value))
  }
}

export function findCellActionOption(options: FlowDeskOption[], value: unknown): FlowDeskOption | undefined {
  for (const option of options) {
    if (option.value === value || String(option.value) === String(value)) {
      return option
    }
    const child = findCellActionOption(option.children || [], value)
    if (child) {
      return child
    }
  }
  return undefined
}

export function applyCellActionValue(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  field: string,
  value: unknown
): void {
  row[field] = value
  if (column.key === field) {
    return
  }
  const option = findCellActionOption(column.cellAction?.options?.items || [], value)
  row[column.key] = option ? option.label : value
}

export function replaceRow(target: Record<string, unknown>, source: Record<string, unknown>): void {
  Object.keys(target).forEach((key) => delete target[key])
  Object.assign(target, source)
}

export function batchPreviewSummary(preview: Record<string, unknown>): string {
  const total = Number(preview.total || 0)
  const valid = Number(preview.valid || 0)
  const invalid = Number(preview.invalid || 0)
  const conflicts = Number(preview.conflicts || 0)
  const details = Array.isArray(preview.rows)
    ? preview.rows.slice(0, 8).map((row) => {
      if (!isPlainRecord(row)) return ''
      const line = row.line ? `第 ${row.line} 行` : '数据行'
      const status = String(row.status || '')
      const message = String(row.message || '')
      return `${line}：${status}${message ? `，${message}` : ''}`
    }).filter(Boolean)
    : []
  if (!details.length) {
    if (Array.isArray(preview.errors)) {
      preview.errors.slice(0, 6).forEach((item) => {
        const text = String(item || '').trim()
        if (text) details.push(`• ${text}`)
      })
    }
    if (Array.isArray(preview.conflictItems)) {
      preview.conflictItems.slice(0, 6).forEach((item) => {
        const text = String(item || '').trim()
        if (text) details.push(`• ${text}`)
      })
    }
  }
  return [
    `共 ${total} 行，有效 ${valid} 行，无效 ${invalid} 行，冲突 ${conflicts} 行。`,
    ...details
  ].join('\n')
}

export function formatActionOption(value: unknown, label: unknown, template: string): string {
  const valueText = String(value)
  const labelText = String(label)
  if (template === 'value') return valueText
  if (template === '[value]label') return `[${valueText}]${labelText}`
  if (template === 'value-label') return `${valueText}-${labelText}`
  return labelText
}

export function formatActionValue(column: FlowDeskColumn, value: unknown): string {
  if (value === undefined || value === null || value === '') {
    return column.emptyValue || '-'
  }
  if (typeof value === 'object' && value !== null && 'value' in value && 'label' in value) {
    const mapped = value as { value: unknown; label: unknown }
    return formatActionOption(mapped.value, mapped.label, column.format || 'label')
  }
  const options = column.cellAction?.options || column.options
  const items = Array.isArray(options) ? options : options && Array.isArray(options.items) ? options.items : []
  const option = items.find((item) => String(item.value) === String(value))
  if (!option) {
    return String(value)
  }
  return formatActionOption(option.value, option.label, column.format || 'label')
}

export function moduleActionPayload(
  action: FlowDeskAction,
  values: Record<string, unknown>,
  requestId: string
): Record<string, unknown> {
  const payload: Record<string, unknown> = { ...(action.defaults || {}), ...values }
  payload.__fd_action = action.key
  if (action.confirm) {
    payload.__fd_confirmed = 1
  }
  if (action.idempotencyField && requestId) {
    payload[action.idempotencyField] = requestId
  }
  return payload
}

export function createActionRequestId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `fd-action-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export function directActionRequestKey(action: FlowDeskAction, values: Record<string, unknown>): string {
  return `${action.key}:${JSON.stringify(values)}`
}

export function hasSaveErrors(result: Record<string, unknown>): boolean {
  return isPlainRecord(result.errors) && Object.keys(result.errors).length > 0
}

export function formatSaveResultMessage(
  result: Record<string, unknown>,
  resolveLabel: (fieldKey: string) => string
): string {
  const errors = isPlainRecord(result.errors) ? result.errors : {}
  const messages = Object.entries(errors).flatMap(([fieldKey, value]) => {
    const fieldMessages = Array.isArray(value) ? value : [value]
    return fieldMessages
      .filter((message) => message !== undefined && message !== null && message !== '')
      .map((message) => `${resolveLabel(fieldKey)}：${String(message)}`)
  })
  if (messages.length > 0) {
    return messages.slice(0, 5).join('；')
  }
  return String(result.message || '保存失败')
}

export function normalizeFreezeCount(value: number): number {
  return Math.max(0, Math.floor(Number(value) || 0))
}

export function resolveFreezePreferenceValue(
  sessionValue: number | null,
  storedValue: unknown,
  isMobile: boolean
): number | null {
  if (sessionValue !== null) {
    return sessionValue
  }
  if (Number.isInteger(storedValue) && Number(storedValue) >= 0) {
    return Number(storedValue)
  }
  return isMobile ? 0 : null
}

export function featureDescriptionPreferenceScope(
  targetSchema: FlowDeskPageSchema | null,
  tab: FeatureDocTab = 'shared'
) {
  return {
    pageKey: targetSchema?.page.key || '',
    tableKey: 'main',
    type: tab === 'personal' ? 'personalNote' : 'featureDescription'
  }
}

export function featureDescriptionPreferenceApi(
  action: 'get' | 'save',
  targetSchema: FlowDeskPageSchema | null
): string {
  const configured = targetSchema?.preferences?.[action]
  if (typeof configured === 'string' && configured !== '') {
    return configured
  }
  return action === 'get' ? '/flowdesk/preference/get' : '/flowdesk/preference/save'
}

export function featureDescriptionStorageKey(scope: { pageKey: string; tableKey: string; type: string }): string {
  return `flowdesk-preference:${scope.pageKey}:${scope.tableKey}:${scope.type}`
}

export function featureDescriptionRevision(preference: unknown, fallback = 0): number {
  if (!isRecord(preference) || !isRecord(preference._meta)) {
    return fallback
  }
  const revision = Number(preference._meta.revision)
  return Number.isInteger(revision) && revision >= 0 ? revision : fallback
}

export function sanitizeRichText(html: string): string {
  if (!html) {
    return ''
  }
  return DOMPurify.sanitize(html, {
    ALLOWED_TAGS: [
      'p', 'br', 'div', 'span', 'hr', 'mark', 'label', 'input', 'img',
      'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup',
      'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
      'blockquote', 'pre', 'code', 'ol', 'ul', 'li', 'a',
      'table', 'thead', 'tbody', 'tr', 'th', 'td', 'colgroup', 'col'
    ],
    ALLOWED_ATTR: [
      'href', 'target', 'rel', 'title', 'class', 'style', 'src', 'alt', 'start',
      'type', 'checked', 'colspan', 'rowspan',
      'data-type', 'data-checked', 'data-color', 'data-list', 'data-language',
      'spellcheck', 'contenteditable'
    ],
    ALLOW_DATA_ATTR: false
  })
}

export function normalizeEmptyState(value: unknown): FlowDeskEmptyState | null {
  if (!isRecord(value) || typeof value.title !== 'string' || value.title.trim() === '') {
    return null
  }
  const description = typeof value.description === 'string' ? value.description.trim() : ''
  return {
    title: value.title.trim(),
    ...(description ? { description } : {})
  }
}

/** Only a non-empty row object represents a backend-computed summary. */
export function normalizeReportSummary(value: unknown): Record<string, unknown> | null {
  return isRecord(value) && Object.keys(value).length > 0 ? value : null
}

export function extractRowTitle(row: Record<string, unknown>): string {
  const candidate = row.uid ?? row.roleName ?? row.id
  if (typeof candidate === 'object' && candidate !== null && !Array.isArray(candidate)) {
    const record = candidate as Record<string, unknown>
    return String(record.text ?? record.label ?? record.value ?? '')
  }
  return candidate === undefined || candidate === null ? '' : String(candidate)
}
