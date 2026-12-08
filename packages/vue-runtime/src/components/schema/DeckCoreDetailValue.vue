<template>
  <div class="fd-detail-value">
    <span v-if="isBlankDisplay" class="fd-detail-value__empty">-</span>

    <div v-else-if="permissionMatrixData" class="fd-detail-pmatrix">
      <div class="fd-detail-pmatrix__meta">
        <div class="fd-detail-pmatrix__badge">
          <span class="fd-detail-pmatrix__label">账号</span>
          <strong>{{ permissionMatrixData.subject_key || '-' }}</strong>
        </div>
        <div class="fd-detail-pmatrix__badge is-highlight">
          <span class="fd-detail-pmatrix__label">实际生效</span>
          <strong>{{ effectiveScopeSummary }}</strong>
        </div>
        <div class="fd-detail-pmatrix__badge">
          <span class="fd-detail-pmatrix__label">原始规则</span>
          <span>母游戏：{{ scopeModeLabel(permissionMatrixData.fields?.mother_id) }} · 子游戏：{{ appRuleModeLabel(permissionMatrixData.fields?.app_id, permissionMatrixData.fields?.mother_id) }} · 媒体：{{ scopeModeLabel(permissionMatrixData.fields?.media_source) }}</span>
        </div>
      </div>

      <div v-if="gameTreeLoading" class="fd-detail-pmatrix__loading">正在加载正式游戏列表…</div>
      <PermissionMatrixPanel
        v-else-if="gameTree.length > 0"
        :tree="gameTree"
        :selected-mother-ids="matrixLitMotherIds"
        :selected-app-ids="matrixLitAppIds"
        :app-scope-mode="matrixAppScopeMode"
        readonly
        intersect-mother-and-app
      />
      <pre v-else class="fd-detail-text">{{ permissionMatrixData.summary || '-' }}</pre>
    </div>

    <div v-else-if="html" class="fd-detail-rich-text" v-html="sanitizedHtml"></div>

    <DeckCoreJsonViewer
      v-else-if="diffTreeValue"
      :value="diffTreeValue"
      :display-value="diffTreeValue"
      :source-value="diffTreeValue"
    />

    <DeckCoreJsonViewer
      v-else-if="jsonViewerMode"
      :value="normalizedValue"
      :source-value="value"
    />

    <div v-else-if="tableView" class="fd-detail-table-wrap">
      <table class="fd-detail-table">
        <thead>
          <tr>
            <th v-for="header in tableView.headers" :key="header.key">{{ header.label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, rowIndex) in tableView.rows" :key="rowIndex">
            <td v-for="header in tableView.headers" :key="header.key">
              <pre v-if="isMultiline(row[header.key])">{{ row[header.key] }}</pre>
              <span v-else>{{ row[header.key] || '-' }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <pre v-else class="fd-detail-text">{{ textValue }}</pre>
  </div>
</template>

<script setup lang="ts">
/* Detail rendering is read-only and escapes scalar values; rich text is sanitized before this component receives it. */
import { computed, ref, watch } from 'vue'
import DeckCoreJsonViewer from './DeckCoreJsonViewer.vue'
import PermissionMatrixPanel, { type GameTreeNode } from '../permission/PermissionMatrixPanel.vue'
import { sanitizeHtml } from '../../services/htmlSanitizer'
import { fetchPermissionGameTree, peekCachedPermissionGameTree } from '../../services/permissionGameTree'

interface PermissionMatrixField {
  label?: string
  mode?: string
  values?: string[]
  deny?: string[]
}

interface PermissionMatrixPayload {
  __fd_detail_type: 'permission_matrix'
  subject_key?: string
  status_label?: string
  updated_at?: string
  fields?: Record<string, PermissionMatrixField>
  summary?: string
}

defineOptions({ name: 'DeckCoreDetailValue' })

export type DetailColumn = {
  key: string
  label: string
}

type DetailTable = {
  headers: DetailColumn[]
  rows: Array<Record<string, string>>
}

type DiffPathSegment = {
  key: string
  arrayIndex: boolean
}

type DiffTreeContainer = Record<string, unknown> | unknown[]

const props = withDefaults(defineProps<{
  value: unknown
  columns?: DetailColumn[]
  diff?: boolean
  mode?: 'auto' | 'json'
  html?: boolean
}>(), {
  diff: false,
  mode: 'auto',
  html: false
})

const normalizedValue = computed(() => normalizeValue(props.value))
const permissionMatrixData = computed<PermissionMatrixPayload | null>(() => {
  const val = normalizedValue.value
  if (isRecord(val) && val.__fd_detail_type === 'permission_matrix') {
    return val as unknown as PermissionMatrixPayload
  }
  return null
})
const gameTree = ref<GameTreeNode[]>(peekCachedPermissionGameTree())
const gameTreeLoading = ref(false)

watch(
  permissionMatrixData,
  async (payload) => {
    if (!payload) return
    const cached = peekCachedPermissionGameTree()
    if (cached.length > 0) {
      gameTree.value = cached
      return
    }
    gameTreeLoading.value = true
    try {
      gameTree.value = await fetchPermissionGameTree()
    } catch {
      gameTree.value = []
    } finally {
      gameTreeLoading.value = false
    }
  },
  { immediate: true }
)

const matrixLitMotherIds = computed<string[]>(() => {
  const f = permissionMatrixData.value?.fields?.mother_id
  if (!f) return []
  const deny = new Set((f.deny || []).map(String))
  if (f.mode === 'all') {
    return gameTree.value.map((g) => g.mother_id).filter((id) => !deny.has(id))
  }
  return (f.values || []).map(String).filter((id) => !deny.has(id))
})

const matrixAppScopeMode = computed<'all' | 'explicit'>(() => {
  const af = permissionMatrixData.value?.fields?.app_id
  const mf = permissionMatrixData.value?.fields?.mother_id
  if (af?.mode === 'all') return 'all'
  if (!af && mf && (mf.mode === 'all' || (mf.values || []).length > 0)) return 'all'
  return 'explicit'
})

const matrixLitAppIds = computed<string[]>(() => {
  const f = permissionMatrixData.value?.fields?.app_id
  if (!f) {
    return matrixAppScopeMode.value === 'all'
      ? gameTree.value.flatMap((g) => g.apps.map((a) => a.app_id))
      : []
  }
  const deny = new Set((f.deny || []).map(String))
  if (f.mode === 'all') {
    return gameTree.value.flatMap((g) => g.apps.map((a) => a.app_id)).filter((id) => !deny.has(id))
  }
  return (f.values || []).map(String).filter((id) => !deny.has(id))
})

const effectiveScopeSummary = computed<string>(() => {
  const mf = permissionMatrixData.value?.fields?.mother_id
  const af = permissionMatrixData.value?.fields?.app_id
  if (!mf && !af) return '未配置'
  const mSet = new Set(matrixLitMotherIds.value)
  const aSet = new Set(matrixLitAppIds.value)
  const isInherit = matrixAppScopeMode.value === 'all'
  let fullMothers = 0
  let partialMothers = 0
  let effectiveApps = 0
  for (const g of gameTree.value) {
    if (!mSet.has(g.mother_id)) continue
    const litApps = g.apps.filter((a) => aSet.has(a.app_id)).length
    effectiveApps += litApps
    if (g.apps.length === 0 || litApps === g.apps.length) fullMothers++
    else partialMothers++
  }
  const parts: string[] = []
  if (mf?.mode === 'all' && !(mf.deny || []).length && isInherit && !(af?.deny || []).length) {
    parts.push('全部正式游戏（含新游戏/新子包）')
  } else if (isInherit) {
    const segs: string[] = []
    if (fullMothers > 0) segs.push(`${fullMothers} 个母游戏全部权限`)
    if (partialMothers > 0) segs.push(`${partialMothers} 个母游戏排除部分子包`)
    parts.push(segs.length > 0 ? `${segs.join(' + ')}（新子包自动生效）` : '无游戏权限')
  } else {
    const lockedMothers = fullMothers + partialMothers
    if (lockedMothers > 0 || effectiveApps > 0) {
      parts.push(`仅当前子游戏权限（不含新子包）：${lockedMothers} 个母游戏下 ${effectiveApps} 个子游戏`)
    } else {
      parts.push('无游戏权限')
    }
  }
  const mediaLabel = scopeModeLabel(permissionMatrixData.value?.fields?.media_source)
  parts.push(`媒体${mediaLabel}`)
  return parts.join(' · ')
})

function appRuleModeLabel(appField?: PermissionMatrixField, motherField?: PermissionMatrixField): string {
  if (!appField) {
    if (motherField && (motherField.mode === 'all' || (motherField.values || []).length > 0)) {
      return '跟随母游戏全部（含新子包）'
    }
    return '未配置'
  }
  const denyCount = (appField.deny || []).length
  if (appField.mode === 'all') {
    return denyCount > 0
      ? `跟随母游戏（排除 ${denyCount} 个，新子包自动生效）`
      : '跟随母游戏全部（含新子包）'
  }
  const vals = appField.values || []
  if (vals.length === 0) return '无权限'
  return `仅当前白名单（共 ${vals.length} 个，不含新子包）`
}

function scopeModeLabel(field?: PermissionMatrixField): string {
  if (!field) return '未配置'
  const denyCount = (field.deny || []).length
  if (field.mode === 'all') {
    return denyCount > 0 ? `不限制（排除 ${denyCount} 项）` : '不限制'
  }
  const vals = field.values || []
  if (vals.length === 0) return '无权限'
  if (vals.length <= 3) return vals.join(', ')
  return `已选 ${vals.length} 项`
}
const diffRows = computed(() => diffRowsFromValue(normalizedValue.value, props.diff))
const jsonMode = computed(() => props.mode === 'json')
const diffTreeValue = computed(() => buildDiffTree(diffRows.value))
const tableView = computed(() => {
  if (diffRows.value.length || jsonMode.value) {
    return null
  }
  return tableFromValue(normalizedValue.value, props.columns || [])
})
const jsonViewerMode = computed(() => jsonMode.value || (isJsonLikeValue(normalizedValue.value) && !tableView.value))
const textValue = computed(() => formatValue(normalizedValue.value, true))
const isBlankDisplay = computed(() => isBlankValue(normalizedValue.value))
const sanitizedHtml = computed(() => sanitizeHtml(props.value))

function normalizeValue(value: unknown): unknown {
  if (typeof value !== 'string') {
    return value
  }
  const text = value.trim()
  if (text === '') {
    return ''
  }
  if (text.startsWith('{') || text.startsWith('[')) {
    try {
      return JSON.parse(text)
    } catch (error) {
      return value
    }
  }
  return value
}

function diffRowsFromValue(value: unknown, forceDiff: boolean) {
  if (!isRecord(value) || (!forceDiff && !looksLikeDiffRecord(value))) {
    return []
  }
  return flattenDiffRows(value)
}

function looksLikeDiffRecord(value: Record<string, unknown>): boolean {
  const entries = Object.values(value)
  return entries.length > 0 && entries.every((item) => isRecord(item) && (isDiffLeaf(item) || looksLikeDiffRecord(item)))
}

function flattenDiffRows(value: Record<string, unknown>, prefix = ''): Array<{ key: string; before: string; after: string }> {
  const rows: Array<{ key: string; before: string; after: string }> = []
  Object.entries(value).forEach(([key, raw]) => {
    const path = diffPath(prefix, key)
    if (!isRecord(raw)) {
      return
    }
    if (isDiffLeaf(raw)) {
      const before = formatValue(raw.before, true)
      const after = formatValue(raw.after, true)
      if (before !== after) {
        rows.push({ key: path, before, after })
      }
      return
    }
    rows.push(...flattenDiffRows(raw, path))
  })
  return rows
}

function buildDiffTree(rows: Array<{ key: string; before: string; after: string }>) {
  if (!rows.length) {
    return null
  }
  const tree: Record<string, unknown> = {}
  rows.forEach((row) => {
    setDiffTreeValue(tree, diffPathSegments(row.key), diffArrowText(row.before, row.after))
  })
  return tree
}

function setDiffTreeValue(target: Record<string, unknown>, segments: DiffPathSegment[], value: string) {
  let cursor: DiffTreeContainer = target
  segments.forEach((segment, index) => {
    const last = index === segments.length - 1
    if (last) {
      writeDiffTreeValue(cursor, segment, value)
      return
    }
    let child = readDiffTreeValue(cursor, segment)
    if (!isDiffTreeContainer(child)) {
      child = segments[index + 1]?.arrayIndex ? [] : {}
      writeDiffTreeValue(cursor, segment, child)
    }
    cursor = child as DiffTreeContainer
  })
}

function diffPathSegments(path: string) {
  const segments: DiffPathSegment[] = []
  path.split('.').forEach((part) => {
    const base = part.replace(/\[\d+\]/g, '')
    if (base) {
      segments.push({ key: base, arrayIndex: false })
    }
    const indexes = part.match(/\[(\d+)\]/g) || []
    indexes.forEach((item) => {
      segments.push({ key: item.slice(1, -1), arrayIndex: true })
    })
  })
  return segments
}

function readDiffTreeValue(container: DiffTreeContainer, segment: DiffPathSegment) {
  if (Array.isArray(container)) {
    return container[Number(segment.key)]
  }
  return container[segment.key]
}

function writeDiffTreeValue(container: DiffTreeContainer, segment: DiffPathSegment, value: unknown) {
  if (Array.isArray(container)) {
    container[Number(segment.key)] = value
    return
  }
  container[segment.key] = value
}

function isDiffTreeContainer(value: unknown): value is DiffTreeContainer {
  return Array.isArray(value) || isRecord(value)
}

function diffArrowText(before: string, after: string) {
  return `\`${inlineDiffValue(before)}\` -> \`${inlineDiffValue(after)}\``
}

function inlineDiffValue(value: string) {
  const text = value === '' ? '空' : value
  return text.replace(/\s+/g, ' ').trim()
}

function isDiffLeaf(value: Record<string, unknown>) {
  return 'before' in value || 'after' in value
}

function diffPath(prefix: string, key: string) {
  if (!prefix) {
    return key
  }
  return /^\d+$/.test(key) ? `${prefix}[${key}]` : `${prefix}.${key}`
}

function tableFromValue(value: unknown, columns: DetailColumn[]): DetailTable | null {
  if (Array.isArray(value)) {
    if (value.length === 0) {
      return null
    }
    if (value.every(isRecord)) {
      return tableFromRecords(value as Array<Record<string, unknown>>, columns)
    }
    return {
      headers: [{ key: 'index', label: '序号' }, { key: 'value', label: '值' }],
      rows: value.map((item, index) => ({
        index: String(index + 1),
        value: formatValue(item, true)
      }))
    }
  }

  if (isRecord(value)) {
    const entries = Object.entries(value)
    if (entries.length === 0) {
      return null
    }
    if (entries.every(([, item]) => isRecord(item))) {
      const rows = entries.map(([key, item]) => ({
        __key: key,
        ...(item as Record<string, unknown>)
      }))
      return tableFromRecords(rows, [{ key: '__key', label: '键' }, ...columns.filter((item) => item.key !== '__key')])
    }
    return {
      headers: [{ key: 'key', label: '字段' }, { key: 'value', label: '值' }],
      rows: entries.map(([key, item]) => ({
        key,
        value: formatValue(item, true)
      }))
    }
  }

  if (typeof value === 'string') {
    return tableFromTabText(value)
  }

  return null
}

function tableFromRecords(records: Array<Record<string, unknown>>, columns: DetailColumn[]): DetailTable {
  const configuredKeys = columns.map((column) => column.key)
  // A declared structured-row schema is an allowlist. Detail views must not leak
  // storage-only keys that the business page intentionally omitted from display.
  const candidateKeys = configuredKeys.length
    ? configuredKeys
    : records.flatMap((record) => Object.keys(record))
  const keys = candidateKeys.filter((key, index, all) => key !== '' && all.indexOf(key) === index)

  const headers = keys.map((key) => {
    const configured = columns.find((column) => column.key === key)
    return {
      key,
      label: configured?.label || key
    }
  })

  return {
    headers,
    rows: records.map((record) => {
      const row: Record<string, string> = {}
      keys.forEach((key) => {
        row[key] = formatValue(record[key], true)
      })
      return row
    })
  }
}

function tableFromTabText(text: string): DetailTable | null {
  const lines = text.split(/\r?\n/).filter((line) => line.trim() !== '')
  if (lines.length < 2 || !lines.some((line) => line.includes('\t'))) {
    return null
  }
  const rows = lines.map((line) => line.split('\t'))
  const columnCount = Math.max(...rows.map((row) => row.length))
  if (columnCount < 2) {
    return null
  }
  const headers = Array.from({ length: columnCount }, (_, index) => ({
    key: `col${index + 1}`,
    label: `列${index + 1}`
  }))
  return {
    headers,
    rows: rows.map((cells) => {
      const row: Record<string, string> = {}
      headers.forEach((header, index) => {
        row[header.key] = cells[index] || ''
      })
      return row
    })
  }
}

function formatValue(value: unknown, pretty = false): string {
  if (value === undefined || value === null || value === '') {
    return ''
  }
  if (value === true) {
    return '是'
  }
  if (value === false) {
    return '否'
  }
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value, null, pretty ? 2 : 0)
    } catch (error) {
      return String(value)
    }
  }
  const text = String(value).replace(/<[^>]*>/g, '')
  return formatJsonText(text, pretty) || text
}

function formatJsonText(text: string, pretty = true) {
  const trimmed = text.trim()
  if (!trimmed || (!trimmed.startsWith('{') && !trimmed.startsWith('['))) {
    return ''
  }
  try {
    return JSON.stringify(JSON.parse(trimmed), null, pretty ? 2 : 0)
  } catch (error) {
    return ''
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isJsonLikeValue(value: unknown) {
  return Array.isArray(value) || isRecord(value)
}

function isBlankValue(value: unknown) {
  return value === undefined
    || value === null
    || value === ''
    || (Array.isArray(value) && value.length === 0)
    || (isRecord(value) && Object.keys(value).length === 0)
}

function isMultiline(value: string) {
  return value.includes('\n') || value.length > 80
}
</script>

<style scoped>
.fd-detail-value {
  min-width: 0;
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  color: #344054;
  font-size: 13px;
  line-height: 1.5;
}

.fd-detail-value__empty {
  color: #98a2b3;
}

.fd-detail-pmatrix {
  display: flex;
  flex-direction: column;
  gap: 10px;
  flex: 1;
  min-height: 0;
}

.fd-detail-pmatrix__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
  flex-shrink: 0;
}

.fd-detail-pmatrix__badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #ffffff;
  font-size: 12px;
  color: #1e293b;
}

.fd-detail-pmatrix__badge.is-highlight {
  background: #f0fdfa;
  border-color: #99f6e4;
  color: #0f766e;
}

.fd-detail-pmatrix__label {
  color: #64748b;
}

.fd-detail-pmatrix__loading {
  padding: 28px 12px;
  text-align: center;
  color: #64748b;
  font-size: 13px;
}

.fd-detail-text {
  margin: 0;
  color: #344054;
  font-family: inherit;
  font-size: 13px;
  line-height: 1.55;
  white-space: pre-wrap;
  word-break: break-word;
}

.fd-detail-table-wrap {
  max-width: 100%;
  overflow: auto;
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
}

.fd-detail-table {
  width: max-content;
  min-width: 100%;
  border-collapse: collapse;
  background: #fff;
  font-size: 13px;
}

.fd-detail-rich-text {
  min-width: 0;
  color: #303133;
  line-height: 1.65;
  overflow-wrap: anywhere;
}

.fd-detail-rich-text :deep(p:first-child) {
  margin-top: 0;
}

.fd-detail-rich-text :deep(p:last-child) {
  margin-bottom: 0;
}

.fd-detail-table th,
.fd-detail-table td {
  max-width: 360px;
  padding: 7px 9px;
  border-right: 1px solid var(--fd-soft-border);
  border-bottom: 1px solid var(--fd-soft-border);
  vertical-align: top;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.fd-detail-table th {
  position: sticky;
  top: 0;
  z-index: 1;
  color: #475467;
  background: #f8fafc;
  font-weight: 600;
  text-align: left;
}

.fd-detail-table td pre {
  max-height: 140px;
  margin: 0;
  overflow: auto;
  color: #344054;
  font-family: inherit;
  font-size: 13px;
  line-height: 1.45;
  white-space: pre-wrap;
  word-break: break-word;
}

.fd-detail-diff {
  display: grid;
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
  overflow: hidden;
}

.fd-detail-diff__item {
  display: grid;
  grid-template-columns: 150px minmax(0, 1fr);
  gap: 12px;
  padding: 12px;
  border-bottom: 1px solid var(--fd-soft-border);
}

.fd-detail-diff__item:last-child {
  border-bottom: 0;
}

.fd-detail-diff__field {
  min-width: 0;
  color: #26354a;
  font-weight: 600;
  line-height: 22px;
  word-break: break-word;
}

.fd-detail-diff__values {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 24px minmax(0, 1fr);
  gap: 8px;
  min-width: 0;
}

.fd-detail-diff__arrow {
  align-self: center;
  color: #8a94a6;
  text-align: center;
}

.fd-detail-diff__value {
  min-width: 0;
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
  overflow: hidden;
  background: #fff;
}

.fd-detail-diff__value span {
  display: block;
  padding: 5px 8px;
  border-bottom: 1px solid var(--fd-soft-border);
  color: #627189;
  background: #f7f9fc;
  font-size: 12px;
}

.fd-detail-diff__value pre {
  min-height: 34px;
  max-height: 160px;
  margin: 0;
  padding: 8px;
  overflow: auto;
  color: #26354a;
  font-family: inherit;
  font-size: 13px;
  line-height: 1.45;
  white-space: pre-wrap;
  word-break: break-word;
}

.fd-detail-diff__value--old pre {
  color: #6b7280;
}

.fd-detail-diff__value--new pre {
  color: #165d3d;
  background: #f4fbf7;
}
</style>
