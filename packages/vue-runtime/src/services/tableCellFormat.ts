import type {
  FlowDeskColumn,
  FlowDeskImageCellValue,
  FlowDeskLinkCellValue,
  FlowDeskMediaCellValue,
  FlowDeskOption
} from '../schema/types'
import type { RangeChartMatrix } from './rangeChartBuilder'
import { sanitizeHtml } from './htmlSanitizer'
import { reportDisplayLabel } from './reportCellDisplay'

export const METRIC_LINE_COLORS = ['#2563eb', '#0f766e', '#b45309', '#be185d', '#6d28d9', '#c2410c']

export type FlowDeskTagSemanticType = 'primary' | 'success' | 'info' | 'warning' | 'danger'

export interface FlowDeskTagPill {
  label: string
  type: FlowDeskTagSemanticType
}

export interface FlowDeskMetricLineItem {
  key: string
  label: string
  value: string
  isSpacer: boolean
  displayValue: string
  color: string
}

export interface FlowDeskMediaPreviewItem {
  rowIndex: number
  title: string
  video: string
  image: string
  detailUrl: string
  needManageId: string
  width: number
  height: number
  duration: number
  size: number
}

export interface TableCellFormatCache {
  columnMetricEntries: WeakMap<FlowDeskColumn, Array<[string, string]>>
  metricRows: WeakMap<Record<string, unknown>, Map<string, { column: FlowDeskColumn; raw: unknown; lines: FlowDeskMetricLineItem[] }>>
  mediaCell: WeakMap<Record<string, unknown>, Map<string, { raw: unknown; result: FlowDeskMediaCellValue }>>
}

export function createTableCellFormatCache(): TableCellFormatCache {
  return {
    columnMetricEntries: new WeakMap<FlowDeskColumn, Array<[string, string]>>(),
    metricRows: new WeakMap<Record<string, unknown>, Map<string, { column: FlowDeskColumn; raw: unknown; lines: FlowDeskMetricLineItem[] }>>(),
    mediaCell: new WeakMap<Record<string, unknown>, Map<string, { raw: unknown; result: FlowDeskMediaCellValue }>>()
  }
}

const VALID_TAG_TYPES = new Set<FlowDeskTagSemanticType>(['primary', 'success', 'info', 'warning', 'danger'])

export function rawCellValue(row: Record<string, unknown>, key: string) {
  return row[key]
}

export function isMultiTagCell(row: Record<string, unknown>, column: FlowDeskColumn) {
  return Array.isArray(rawCellValue(row, column.key))
}

export function normalizeTagSemanticType(
  raw: unknown,
  fallback: FlowDeskTagSemanticType = 'info'
): FlowDeskTagSemanticType {
  const value = String(raw ?? '').trim() as FlowDeskTagSemanticType
  return VALID_TAG_TYPES.has(value) ? value : fallback
}

export function tagListItems(row: Record<string, unknown>, column: FlowDeskColumn): FlowDeskTagPill[] {
  const value = rawCellValue(row, column.key)
  if (!Array.isArray(value)) {
    return []
  }
  const items: FlowDeskTagPill[] = []
  for (const entry of value) {
    if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
      const record = entry as Record<string, unknown>
      const label = String(record.label ?? record.text ?? record.value ?? '').trim()
      if (!label) continue
      items.push({
        label,
        type: normalizeTagSemanticType(record.type, 'info')
      })
    } else {
      const label = String(entry ?? '').trim()
      if (!label) continue
      items.push({ label, type: 'info' })
    }
  }
  return items
}

export function isEmptyTagText(text: string): boolean {
  const trimmed = String(text ?? '').trim()
  return trimmed === '' || trimmed === '-'
}

export function tagType(row: Record<string, unknown>, column: FlowDeskColumn): FlowDeskTagSemanticType {
  const typeField = column.tag?.typeField
  const value = typeField ? String(row[typeField] ?? '') : ''
  return VALID_TAG_TYPES.has(value as FlowDeskTagSemanticType)
    ? (value as FlowDeskTagSemanticType)
    : 'primary'
}

export function shouldMapColumnOptions(column: FlowDeskColumn) {
  return column.format !== undefined
    ? true
    : column.display?.mode === 'optionLabel' && column.display?.template !== 'raw'
}

export function normalizeOptionItems(items: unknown): FlowDeskOption[] {
  if (!items) {
    return []
  }
  if (Array.isArray(items)) {
    return items
      .filter((item) => item && typeof item === 'object')
      .map((item) => {
        const record = item as Record<string, unknown>
        const label = String(record.label ?? record.value ?? '')
        const value = record.value as string | number | undefined
        const option: FlowDeskOption = {
          label,
          value: typeof value === 'number' || typeof value === 'string' ? value : label
        }
        if (Array.isArray(record.children)) {
          option.children = normalizeOptionItems(record.children)
        }
        return option
      })
      .filter((item) => item.label !== '' || String(item.value) !== '')
  }
  if (typeof items === 'object') {
    const record = items as Record<string, unknown>
    if (Array.isArray(record.items)) {
      return normalizeOptionItems(record.items)
    }
  }
  return []
}

export function formatMappedOption(key: string, label: string, template: string) {
  if (template === 'value') {
    return key
  }
  if (template === 'label') {
    return label
  }
  if (template === 'value-label') {
    return `${key}-${label}`
  }
  return `[${key}]${label}`
}

export function isMappedValue(value: unknown): value is { value: string | number; label: string } {
  return typeof value === 'object' && value !== null
    && 'value' in value && 'label' in value
}

export function formatMappedValue(value: { value: string | number; label: string }, template: string) {
  return formatMappedOption(String(value.value), String(value.label), template)
}

export function optionLabel(labels: Record<string, string>, value: unknown) {
  const key = String(value)
  return labels[key] || key
}

export function formatOptionMappedText(
  column: FlowDeskColumn,
  value: unknown,
  labels: Record<string, string>
) {
  if (value === undefined || value === null || value === '') {
    return '-'
  }
  if (isMappedValue(value)) {
    return formatMappedValue(value, column.format || column.display?.template || 'label')
  }
  const template = column.format || column.display?.template
  if (Object.keys(labels).length === 0) {
    return String(value)
  }
  if (Array.isArray(value)) {
    const items = value.map((item) => isMappedValue(item)
      ? formatMappedValue(item, template || 'label')
      : template ? formatMappedOption(String(item), optionLabel(labels, item), template) : optionLabel(labels, item)).filter(Boolean)
    return items.length ? items.join(', ') : '-'
  }
  const text = String(value)
  const label = labels[text]
  if (label && template && template !== 'label') {
    return formatMappedOption(text, label, template)
  }
  if (label) {
    return label
  }
  if (!/[\r\n,^]/.test(text)) {
    return text
  }
  const items = text
    .split(/[\r\n,^]+/)
    .map((item) => template ? formatMappedOption(item, optionLabel(labels, item), template) : optionLabel(labels, item))
    .filter(Boolean)
  return items.length ? items.join(', ') : text
}

export function stripHtmlTags(text: string) {
  return text.indexOf('<') === -1 ? text : text.replace(/<[^>]*>/g, '')
}

export function money(value: unknown) {
  const amount = Number(value)
  if (!Number.isFinite(amount)) {
    return '0.00'
  }
  return amount.toLocaleString('zh-CN', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  })
}

export function declaredMetricEntries(
  column: FlowDeskColumn,
  cache?: TableCellFormatCache
): Array<[string, string]> | null {
  if (!column.metricLines) {
    return null
  }
  if (!cache) {
    const entries = Object.entries(column.metricLines)
    return entries.length ? entries : null
  }
  let cached = cache.columnMetricEntries.get(column)
  if (!cached) {
    cached = Object.entries(column.metricLines)
    cache.columnMetricEntries.set(column, cached)
  }
  return cached.length ? cached : null
}

export function metricLineValue(value: unknown) {
  if (value === undefined || value === null || value === '') {
    return ''
  }
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value)
    } catch {
      return String(value)
    }
  }
  return String(value)
}

export function metricRows(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  cache?: TableCellFormatCache
): FlowDeskMetricLineItem[] {
  const value = rawCellValue(row, column.key)
  let rowCache = cache?.metricRows.get(row)
  if (rowCache) {
    const cached = rowCache.get(column.key)
    if (cached && cached.column === column && cached.raw === value) {
      return cached.lines
    }
  }
  const values = Array.isArray(value)
    ? value
    : typeof value === 'object' && value !== null
      ? Object.values(value as Record<string, unknown>)
      : []
  const declared = declaredMetricEntries(column, cache)
  const lineEntries = declared
    || values.map((_, index) => [String(index), String(index + 1)] as [string, string])

  // ReportEngine returns empty strings for explicit empty_line_* layout slots.
  // Preserve those slots and color positions, while real missing metrics retain
  // the dash placeholder. A non-breaking space keeps each spacer's line height
  // consistent in both normal and virtual table rendering.
  const lines = new Array<FlowDeskMetricLineItem>(lineEntries.length)
  for (let index = 0; index < lineEntries.length; index += 1) {
    const entry = lineEntries[index]
    const isSpacer = entry[0].startsWith('empty_line_')
    const lineValue = metricLineValue(values[index])
    lines[index] = {
      key: entry[0],
      label: isSpacer ? '' : entry[1],
      value: lineValue,
      isSpacer,
      displayValue: isSpacer ? '\u00a0' : (lineValue || '-'),
      color: METRIC_LINE_COLORS[index % METRIC_LINE_COLORS.length]
    }
  }
  if (cache) {
    if (!rowCache) {
      rowCache = new Map()
      cache.metricRows.set(row, rowCache)
    }
    rowCache.set(column.key, { column, raw: value, lines })
  }
  return lines
}

export function metricCellText(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  cache?: TableCellFormatCache
) {
  return metricRows(row, column, cache)
    .filter((line) => !line.isSpacer)
    .map((line) => `${line.label}: ${line.displayValue}`)
    .join('\n')
}

export function isEmptyDetailValue(row: Record<string, unknown>, column: FlowDeskColumn) {
  const value = rawCellValue(row, column.key)
  if (value === undefined || value === null) {
    return true
  }
  if (typeof value === 'string') {
    const trimmed = value.trim()
    return trimmed === '' || trimmed === '-' || trimmed === '[]' || trimmed === '{}' || trimmed === 'null'
  }
  if (Array.isArray(value)) {
    return value.length === 0
  }
  if (typeof value === 'object') {
    return Object.keys(value as Record<string, unknown>).length === 0
  }
  return false
}

export function detailCellText(value: unknown) {
  if (value === undefined || value === null || value === '') {
    return '-'
  }
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value, null, 2)
    } catch {
      return String(value)
    }
  }
  const text = String(value).replace(/<[^>]*>/g, '')
  const trimmed = text.trim()
  if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
    try {
      return JSON.stringify(JSON.parse(trimmed), null, 2)
    } catch {
      return text
    }
  }
  return text
}

export function isLinkValue(value: unknown): value is FlowDeskLinkCellValue {
  return typeof value === 'object'
    && value !== null
    && !Array.isArray(value)
    && typeof (value as Record<string, unknown>).url === 'string'
    && (
      typeof (value as Record<string, unknown>).text === 'string'
      || typeof (value as Record<string, unknown>).text === 'number'
    )
}

export function isImageValue(value: unknown): value is FlowDeskImageCellValue {
  return typeof value === 'object'
    && value !== null
    && !Array.isArray(value)
    && typeof (value as Record<string, unknown>).src === 'string'
    && (
      (value as Record<string, unknown>).alt === undefined
      || typeof (value as Record<string, unknown>).alt === 'string'
    )
}

/** Defense in depth: structured business values may only open absolute HTTP(S) URLs. */
export function safeExternalUrl(value: unknown) {
  const source = typeof value === 'string' ? value.trim() : ''
  if (!source || /[\x00-\x1f\x7f]/.test(source)) {
    return ''
  }
  try {
    const url = new URL(source)
    return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : ''
  } catch {
    return ''
  }
}

/** Allow absolute HTTP(S) URLs or safe same-origin root-relative asset paths for media thumbnails/videos. */
export function safeMediaUrl(value: unknown) {
  const source = typeof value === 'string' ? value.trim() : ''
  if (!source || /[\x00-\x1f\x7f]/.test(source)) {
    return ''
  }
  if (source.startsWith('/') && !source.startsWith('//') && !source.includes('\\')) {
    return source
  }
  return safeExternalUrl(source)
}

/** List-only link metadata leaves the underlying value intact for editing and export. */
export function linkCellMetadata(row: Record<string, unknown>, key: string): { url: string; hint?: string } | undefined {
  const links = row.__fd_cell_links
  if (!links || typeof links !== 'object' || Array.isArray(links)) return undefined
  const entry = (links as Record<string, unknown>)[key]
  if (!entry || typeof entry !== 'object' || Array.isArray(entry)) return undefined
  const value = entry as Record<string, unknown>
  if (typeof value.url !== 'string') return undefined
  return { url: value.url, hint: typeof value.hint === 'string' ? value.hint : undefined }
}

export function hasLinkDisplay(row: Record<string, unknown>, key: string) {
  return Boolean(linkCellMetadata(row, key)) || isLinkValue(rawCellValue(row, key))
}

export function linkCellHint(row: Record<string, unknown>, key: string) {
  return linkCellMetadata(row, key)?.hint || ''
}

export function imageCell(row: Record<string, unknown>, key: string): FlowDeskImageCellValue {
  const value = rawCellValue(row, key)
  if (isImageValue(value)) {
    const src = safeMediaUrl(value.src)
    return src ? { src, alt: value.alt || '' } : { src: '', alt: '' }
  }
  if (typeof value === 'string') {
    const src = safeMediaUrl(value)
    return src ? { src, alt: '' } : { src: '', alt: '' }
  }
  return { src: '', alt: '' }
}

export function mediaCell(
  row: Record<string, unknown>,
  key: string,
  cache?: TableCellFormatCache
): FlowDeskMediaCellValue {
  const raw = rawCellValue(row, key)
  let rowCache = cache?.mediaCell.get(row)
  if (rowCache) {
    const cached = rowCache.get(key)
    if (cached && cached.raw === raw) {
      return cached.result
    }
  }
  let parsed: Record<string, unknown> | null = null
  if (typeof raw === 'string') {
    const trimmed = raw.trim()
    if (trimmed.startsWith('{') && trimmed.endsWith('}')) {
      try {
        const decoded = JSON.parse(trimmed)
        if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) {
          parsed = decoded as Record<string, unknown>
        }
      } catch {
        parsed = null
      }
    } else if (/^https?:\/\//i.test(trimmed)) {
      const isVideoUrl = /\.(mp4|mov|webm|m3u8)(\?|$)/i.test(trimmed)
      parsed = isVideoUrl ? { video: trimmed } : { image: trimmed }
    }
  } else if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    parsed = raw as Record<string, unknown>
  }
  const video = parsed ? safeMediaUrl(parsed.video) : ''
  const image = parsed ? safeMediaUrl(parsed.image || parsed.cover || parsed.src) : ''
  const detailUrl = parsed ? safeExternalUrl(parsed.detail_url || parsed.detailUrl) : ''
  const needManageId = parsed && (parsed.need_manage_id !== undefined || parsed.needManageId !== undefined)
    ? String(parsed.need_manage_id ?? parsed.needManageId ?? '')
    : ''
  const alt = parsed && typeof parsed.alt === 'string' ? parsed.alt : ''
  const width = parsed && Number(parsed.width) > 0 ? Math.round(Number(parsed.width)) : undefined
  const height = parsed && Number(parsed.height) > 0 ? Math.round(Number(parsed.height)) : undefined
  const duration = parsed && Number(parsed.duration) > 0 ? Number(parsed.duration) : undefined
  const size = parsed && Number(parsed.size) > 0 ? Math.round(Number(parsed.size)) : undefined
  const result: FlowDeskMediaCellValue = { video, image, detailUrl, needManageId, alt, width, height, duration, size }
  if (cache) {
    if (!rowCache) {
      rowCache = new Map()
      cache.mediaCell.set(row, rowCache)
    }
    rowCache.set(key, { raw, result })
  }
  return result
}

export function videoPreviewThumbSrc(url: string) {
  if (!url) return ''
  return url.includes('#') ? url : `${url}#t=0.1`
}

export function formatMediaPreviewTitle(row: Record<string, unknown>, columnTitle: string) {
  const bnadm = typeof row.bnadm === 'string' ? row.bnadm.trim() : ''
  const parts = [columnTitle]
  if (bnadm) parts.push(bnadm)
  const recdate = typeof row.recdate === 'string' ? row.recdate.trim() : ''
  if (recdate && recdate !== '-') parts.push(recdate)
  return parts.join(' - ')
}

export function formatMediaAspectRatio(w: number, h: number): string {
  if (!w || !h) return ''
  const gcd = (a: number, b: number): number => (b === 0 ? a : gcd(b, a % b))
  const d = gcd(Math.round(w), Math.round(h))
  const rw = Math.round(w) / d
  const rh = Math.round(h) / d
  if (rw <= 21 && rh <= 21) {
    return `${rw}:${rh}`
  }
  const ratio = w / h
  const standard: Array<[number, string]> = [
    [16 / 9, '16:9'],
    [9 / 16, '9:16'],
    [4 / 3, '4:3'],
    [3 / 4, '3:4'],
    [4 / 5, '4:5'],
    [5 / 4, '5:4'],
    [1, '1:1'],
    [2 / 3, '2:3'],
    [3 / 2, '3:2']
  ]
  for (const [target, label] of standard) {
    if (Math.abs(ratio - target) / target <= 0.03) {
      return label
    }
  }
  return `${ratio.toFixed(2)}:1`
}

export function formatMediaDuration(seconds: number): string {
  if (!Number.isFinite(seconds) || seconds <= 0) return ''
  if (seconds < 60) {
    return `${seconds.toFixed(seconds < 10 ? 1 : 0)}s`
  }
  const mins = Math.floor(seconds / 60)
  const secs = Math.round(seconds % 60)
  return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`
}

export function formatMediaByteSize(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) return ''
  if (bytes >= 1024 * 1024) {
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
  }
  if (bytes >= 1024) {
    return `${Math.round(bytes / 1024)} KB`
  }
  return `${Math.round(bytes)} B`
}

export function buildMediaPreviewMetaBadges(preview: {
  width: number
  height: number
  duration: number
  size: number
  needManageId: string
}): string[] {
  const badges: string[] = []
  if (preview.width > 0 && preview.height > 0) {
    const ratio = formatMediaAspectRatio(preview.width, preview.height)
    badges.push(ratio ? `${preview.width} × ${preview.height} (${ratio})` : `${preview.width} × ${preview.height}`)
  }
  const durationLabel = formatMediaDuration(preview.duration)
  if (durationLabel) {
    badges.push(`时长 ${durationLabel}`)
  }
  const sizeLabel = formatMediaByteSize(preview.size)
  if (sizeLabel) {
    badges.push(sizeLabel)
  }
  if (preview.needManageId) {
    badges.push(`MK #${preview.needManageId}`)
  }
  return badges
}

export function buildMediaPreviewCollection(
  rows: Array<Record<string, unknown>>,
  targetRow: Record<string, unknown>,
  column: FlowDeskColumn,
  cache?: TableCellFormatCache
): { items: FlowDeskMediaPreviewItem[]; current: FlowDeskMediaPreviewItem } | null {
  const media = mediaCell(targetRow, column.key, cache)
  if (!media.video && !media.image) {
    return null
  }
  const items: FlowDeskMediaPreviewItem[] = []
  let matchedRowIndex = -1
  for (let i = 0; i < rows.length; i += 1) {
    const candidate = rows[i]
    const candidateMedia = mediaCell(candidate, column.key, cache)
    if (!candidateMedia.video && !candidateMedia.image) continue
    items.push({
      rowIndex: i,
      title: formatMediaPreviewTitle(candidate, column.title),
      video: candidateMedia.video,
      image: candidateMedia.image,
      detailUrl: candidateMedia.detailUrl,
      needManageId: candidateMedia.needManageId || '',
      width: candidateMedia.width || 0,
      height: candidateMedia.height || 0,
      duration: candidateMedia.duration || 0,
      size: candidateMedia.size || 0
    })
    if (candidate === targetRow) {
      matchedRowIndex = i
    }
  }
  if (matchedRowIndex < 0) {
    matchedRowIndex = 0
    if (!items.length) {
      items.push({
        rowIndex: 0,
        title: formatMediaPreviewTitle(targetRow, column.title),
        video: media.video,
        image: media.image,
        detailUrl: media.detailUrl,
        needManageId: media.needManageId || '',
        width: media.width || 0,
        height: media.height || 0,
        duration: media.duration || 0,
        size: media.size || 0
      })
    }
  }
  const current = items.find((item) => item.rowIndex === matchedRowIndex) || items[0]
  return { items, current }
}

export function formatCellValue(
  row: Record<string, unknown>,
  columnOrKey: FlowDeskColumn | string,
  optionLabelMaps: Record<string, Record<string, string>>,
  cache?: TableCellFormatCache
) {
  const key = typeof columnOrKey === 'string' ? columnOrKey : columnOrKey.key
  const value = rawCellValue(row, key)
  const emptyValue = typeof columnOrKey !== 'string' && columnOrKey.emptyValue !== undefined
    ? columnOrKey.emptyValue
    : '-'
  if (isLinkValue(value)) {
    return String(value.text)
  }
  if (isImageValue(value)) {
    return String(value.alt || value.src || '-')
  }
  if (typeof columnOrKey !== 'string' && columnOrKey.type === 'media') {
    const media = mediaCell(row, columnOrKey.key, cache)
    return media.video || media.image || media.detailUrl || emptyValue
  }
  if (typeof columnOrKey !== 'string' && columnOrKey.type === 'tag' && Array.isArray(value)) {
    const labels = tagListItems(row, columnOrKey).map((item) => item.label)
    return labels.length ? labels.join('、') : emptyValue
  }
  if (typeof columnOrKey !== 'string' && columnOrKey.type === 'multiline') {
    return metricCellText(row, columnOrKey, cache)
  }
  if (
    typeof columnOrKey !== 'string'
    && typeof value === 'string'
    && value.length >= 6
    && value.length <= 8
    && value.charCodeAt(4) === 45
    && value.charCodeAt(5) === 87
    && /^\d{4}-W\d{1,2}$/.test(value)
  ) {
    return reportDisplayLabel(value)
  }
  if (typeof columnOrKey !== 'string' && shouldMapColumnOptions(columnOrKey)) {
    return formatOptionMappedText(columnOrKey, value, optionLabelMaps[columnOrKey.key] || {})
  }
  return value === undefined || value === null || value === '' ? emptyValue : String(value)
}

export function formatHtmlCellValue(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  optionLabelMaps: Record<string, Record<string, string>>,
  cache?: TableCellFormatCache
) {
  return sanitizeHtml(formatCellValue(row, column, optionLabelMaps, cache))
}

export function formatPlainCellText(
  row: Record<string, unknown>,
  column: FlowDeskColumn,
  optionLabelMaps: Record<string, Record<string, string>>,
  cache?: TableCellFormatCache
) {
  if (column.type === 'email_tags') {
    return formatCellValue(row, column, optionLabelMaps, cache)
  }
  if (column.type === 'money') {
    return money(rawCellValue(row, column.key))
  }
  if (column.type === 'detail') {
    return detailCellText(rawCellValue(row, column.key))
  }
  if (column.type === 'multiline') {
    return metricCellText(row, column, cache)
  }
  return stripHtmlTags(formatCellValue(row, column, optionLabelMaps, cache))
}

export function formatLinkCell(
  row: Record<string, unknown>,
  key: string,
  optionLabelMaps: Record<string, Record<string, string>>,
  cache?: TableCellFormatCache
): FlowDeskLinkCellValue {
  const metadata = linkCellMetadata(row, key)
  if (metadata) {
    return { url: metadata.url, text: formatCellValue(row, key, optionLabelMaps, cache) }
  }
  const value = rawCellValue(row, key)
  if (isLinkValue(value)) {
    return value
  }
  return {
    url: '',
    text: formatCellValue(row, key, optionLabelMaps, cache)
  }
}

export function buildRangeChartMatrixFromSelection(
  rows: Array<Record<string, unknown>>,
  visibleColumns: FlowDeskColumn[],
  bounds: { minRow: number; maxRow: number; minCol: number; maxCol: number },
  optionLabelMaps: Record<string, Record<string, string>>,
  cache?: TableCellFormatCache
): RangeChartMatrix | null {
  const cols = visibleColumns.slice(bounds.minCol, bounds.maxCol + 1)
  if (!cols.length) return null
  const allSelectedRows: Array<{ index: number; row: Record<string, unknown> }> = []
  for (let r = bounds.minRow; r <= bounds.maxRow; r += 1) {
    const row = rows[r]
    if (row) allSelectedRows.push({ index: r, row })
  }
  if (!allSelectedRows.length) return null
  // 同时选中明细行与总计行时，默认排除总计行避免把总计柱子混入趋势对比
  const detailOnlyRows = allSelectedRows.filter(({ row }) => row.__fd_report_row_id !== '__sum')
  const selectedRows = detailOnlyRows.length > 0 ? detailOnlyRows : allSelectedRows

  const labelCol = visibleColumns.find((c) => c.type !== 'actions')
  const rowLabels = selectedRows.map(({ index, row }) => {
    if (row.__fd_report_row_id === '__sum') {
      return '总计行'
    }
    const labelText = labelCol ? formatPlainCellText(row, labelCol, optionLabelMaps, cache).split('\n')[0].trim() : ''
    return labelText && labelText !== '-' ? labelText : `第 ${index + 1} 行`
  })

  // 将多行指标列（如 CTR、1日收入）按子行拆分为多个独立命名列，相当于框选了多列指标
  const headers: string[] = []
  const cells: string[][] = selectedRows.map(() => [])
  cols.forEach((col) => {
    if (col.type === 'multiline') {
      const sampleLines = metricRows(selectedRows[0].row, col, cache)
      const validIndices = sampleLines
        .map((line, idx) => ({ line, idx }))
        .filter(({ line }) => !String(line.key || '').startsWith('empty_line_'))
      if (validIndices.length > 0) {
        validIndices.forEach(({ line, idx }) => {
          const lineLabel = String(line.label || '').trim()
          const colTitle = col.title || col.key
          const headerName = lineLabel && lineLabel !== colTitle && !/^\d+$/.test(lineLabel)
            ? `${colTitle}·${lineLabel}`
            : `${colTitle}·第${idx + 1}行`
          headers.push(headerName)
          selectedRows.forEach(({ row }, rIdx) => {
            const lines = metricRows(row, col, cache)
            cells[rIdx].push(lines[idx]?.displayValue ?? '')
          })
        })
        return
      }
    }
    headers.push(col.title || col.key)
    selectedRows.forEach(({ row }, rIdx) => {
      cells[rIdx].push(formatPlainCellText(row, col, optionLabelMaps, cache))
    })
  })

  return { headers, rowLabels, cells }
}
