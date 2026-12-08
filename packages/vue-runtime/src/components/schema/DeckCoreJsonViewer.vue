<template>
  <div class="fd-json-viewer">
    <div class="fd-json-viewer__toolbar">
      <div class="fd-json-viewer__modes">
        <button
          type="button"
          :class="{ active: viewMode === 'tree' }"
          @click="viewMode = 'tree'"
        >
          展开视图
        </button>
        <button
          type="button"
          :class="{ active: viewMode === 'source' }"
          @click="viewMode = 'source'"
        >
          源数据
        </button>
        <button
          type="button"
          :class="{ active: viewMode === 'table' }"
          @click="viewMode = 'table'"
        >
          表格
        </button>
      </div>
      <div class="fd-json-viewer__copy">
        <button type="button" @click="copyExpanded">复制展开</button>
        <button type="button" @click="copySource">复制源数据</button>
      </div>
    </div>

    <div v-if="viewMode === 'tree'" class="fd-json-viewer__tree">
      <DeckCoreJsonNode :value="displayValue" />
    </div>
    <pre v-else-if="viewMode === 'source'" class="fd-json-viewer__source">{{ sourceText }}</pre>
    <div v-else class="fd-json-viewer__table-wrap">
      <table v-if="tableView" class="fd-json-viewer__table">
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
      <div v-else class="fd-json-viewer__empty">当前 JSON 不适合表格展示</div>
    </div>
  </div>
</template>

<script setup lang="ts">
/* JSON viewer separates structured detail from raw HTML and never evaluates values as markup. */
import { computed, ref } from 'vue'
import DeckCoreJsonNode from './DeckCoreJsonNode.vue'
import { flowDeskMessage, flowDeskToast } from '../../services/flowDeskAlert'

defineOptions({ name: 'DeckCoreJsonViewer' })

type ViewMode = 'tree' | 'source' | 'table'
type DetailColumn = {
  key: string
  label: string
}
type DetailTable = {
  headers: DetailColumn[]
  rows: Array<Record<string, string>>
}

const props = defineProps<{
  value: unknown
  displayValue?: unknown
  sourceValue?: unknown
}>()

const viewMode = ref<ViewMode>('tree')
const normalizedValue = computed(() => normalizeValue(props.value))
const sourceValue = computed(() => props.sourceValue === undefined ? props.value : props.sourceValue)
const normalizedSourceValue = computed(() => normalizeValue(sourceValue.value))
const displayValue = computed(() => props.displayValue === undefined
  ? expandJsonStrings(normalizedValue.value)
  : props.displayValue
)
const expandedText = computed(() => formatJsonValue(displayValue.value))
const sourceText = computed(() => formatJsonValue(normalizedSourceValue.value))
const sourceCopyText = computed(() => formatSourceCopyValue(sourceValue.value))
const tableView = computed(() => tableFromValue(displayValue.value))

async function copyExpanded() {
  await copyWithMessage(expandedText.value, '展开 JSON 已复制')
}

async function copySource() {
  await copyWithMessage(sourceCopyText.value, '源 JSON 已复制')
}

async function copyWithMessage(text: string, message: string) {
  try {
    await copyText(text)
    flowDeskToast.success(message)
  } catch (error) {
    flowDeskMessage.error('复制失败')
  }
}

function normalizeValue(value: unknown): unknown {
  if (typeof value !== 'string') {
    return value
  }
  const parsed = parseJsonText(value)
  return parsed.parsed ? parsed.value : value
}

function expandJsonStrings(value: unknown): unknown {
  if (Array.isArray(value)) {
    return value.map((item) => expandJsonStrings(item))
  }
  if (isRecord(value)) {
    return Object.keys(value).reduce<Record<string, unknown>>((result, key) => {
      result[key] = expandJsonStrings(value[key])
      return result
    }, {})
  }
  if (typeof value !== 'string') {
    return value
  }
  const parsed = parseJsonText(value)
  return parsed.parsed ? expandJsonStrings(parsed.value) : value
}

function parseJsonText(text: string): { parsed: boolean; value: unknown } {
  const trimmed = text.trim()
  if (!trimmed || (!trimmed.startsWith('{') && !trimmed.startsWith('['))) {
    return { parsed: false, value: text }
  }
  try {
    return { parsed: true, value: JSON.parse(trimmed) }
  } catch (error) {
    return { parsed: false, value: text }
  }
}

function formatJsonValue(value: unknown) {
  if (value === undefined || value === null || value === '') {
    return ''
  }
  if (typeof value === 'string') {
    const parsed = parseJsonText(value)
    if (parsed.parsed) {
      return JSON.stringify(parsed.value, null, 2)
    }
    return value
  }
  try {
    return JSON.stringify(value, null, 2)
  } catch (error) {
    return String(value)
  }
}

function formatSourceCopyValue(value: unknown) {
  if (value === undefined || value === null || value === '') {
    return ''
  }
  if (typeof value === 'string') {
    return value
  }
  try {
    return JSON.stringify(value, null, 2)
  } catch (error) {
    return String(value)
  }
}

function tableFromValue(value: unknown): DetailTable | null {
  if (Array.isArray(value)) {
    if (!value.length) {
      return null
    }
    if (value.every(isRecord)) {
      return tableFromRecords(value as Array<Record<string, unknown>>, [])
    }
    return {
      headers: [{ key: 'index', label: '序号' }, { key: 'value', label: '值' }],
      rows: value.map((item, index) => ({
        index: String(index + 1),
        value: formatCellValue(item)
      }))
    }
  }
  if (isRecord(value)) {
    const entries = Object.entries(value)
    if (!entries.length) {
      return null
    }
    if (entries.every(([, item]) => isRecord(item))) {
      const rows = entries.map(([key, item]) => ({
        __key: key,
        ...(item as Record<string, unknown>)
      }))
      return tableFromRecords(rows, [{ key: '__key', label: '键' }])
    }
    return {
      headers: [{ key: 'key', label: '字段' }, { key: 'value', label: '值' }],
      rows: entries.map(([key, item]) => ({
        key,
        value: formatCellValue(item)
      }))
    }
  }
  return null
}

function tableFromRecords(records: Array<Record<string, unknown>>, columns: DetailColumn[]): DetailTable {
  const configuredKeys = columns.map((column) => column.key)
  const keys = [
    ...configuredKeys,
    ...records.flatMap((record) => Object.keys(record)).filter((key) => !configuredKeys.includes(key))
  ].filter((key, index, all) => key !== '' && all.indexOf(key) === index)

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
        row[key] = formatCellValue(record[key])
      })
      return row
    })
  }
}

function formatCellValue(value: unknown) {
  if (value === undefined || value === null || value === '') {
    return ''
  }
  if (typeof value === 'object') {
    return formatJsonValue(value)
  }
  return String(value)
}

async function copyText(text: string) {
  if (navigator.clipboard?.writeText) {
    await navigator.clipboard.writeText(text)
    return
  }
  const input = document.createElement('textarea')
  input.value = text
  input.style.position = 'fixed'
  input.style.left = '-9999px'
  document.body.appendChild(input)
  input.select()
  document.execCommand('copy')
  input.remove()
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isMultiline(value: string) {
  return value.includes('\n') || value.length > 80
}
</script>

<style scoped>
.fd-json-viewer {
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
  overflow: hidden;
  background: #fff;
}

.fd-json-viewer__toolbar {
  display: flex;
  justify-content: space-between;
  gap: 10px;
  padding: 6px 8px;
  border-bottom: 1px solid var(--fd-soft-border);
  background: #f8fafc;
}

.fd-json-viewer__modes,
.fd-json-viewer__copy {
  display: flex;
  gap: 6px;
  min-width: 0;
}

.fd-json-viewer button {
  height: 26px;
  padding: 0 9px;
  border: 1px solid var(--fd-soft-border);
  border-radius: 4px;
  color: #344054;
  background: #fff;
  cursor: pointer;
}

.fd-json-viewer button:hover,
.fd-json-viewer button.active {
  color: var(--fd-primary);
  border-color: #b7cff2;
  background: #f1f6ff;
}

.fd-json-viewer__tree,
.fd-json-viewer__source,
.fd-json-viewer__table-wrap {
  max-height: 560px;
  overflow: auto;
  padding: 10px 12px;
}

.fd-json-viewer__source {
  margin: 0;
  color: #26354a;
  font-family: Menlo, Monaco, Consolas, "Liberation Mono", monospace;
  font-size: 12px;
  line-height: 1.55;
  white-space: pre;
}

.fd-json-viewer__table {
  width: max-content;
  min-width: 100%;
  border-collapse: collapse;
  background: #fff;
  font-size: 13px;
}

.fd-json-viewer__table th,
.fd-json-viewer__table td {
  max-width: 360px;
  padding: 7px 9px;
  border-right: 1px solid var(--fd-soft-border);
  border-bottom: 1px solid var(--fd-soft-border);
  vertical-align: top;
  white-space: nowrap;
}

.fd-json-viewer__table th {
  position: sticky;
  top: 0;
  z-index: 1;
  color: #475467;
  background: #f8fafc;
  font-weight: 600;
  text-align: left;
}

.fd-json-viewer__table td pre {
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

.fd-json-viewer__empty {
  min-height: 160px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #98a2b3;
}
</style>
