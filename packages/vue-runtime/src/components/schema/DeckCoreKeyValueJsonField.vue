<script setup lang="ts">
/**
 * DeckCoreKeyValueJsonField — Dual-mode (Table Mode + Formatted JSON Editor) control
 * for `jsonEditor` schema fields.
 *
 * - Flat key-value JSON objects default to clean Table Mode (Key / Type / Value)
 *   so operators edit numbers, booleans (switches), and strings safely without raw JSON typos.
 * - Nested/complex JSON automatically opens in Formatted JSON mode with an explicit notice
 *   so nested structures are never corrupted or flattened unintentionally.
 */
import { computed, ref, watch } from 'vue'
import { Plus, Trash2 } from 'lucide-vue-next'
import { FdButton, FdInput, FdRadioGroup, FdSwitch, FdVirtualSelect } from '../../ui'
import DeckCoreJsonEditor from './DeckCoreJsonEditor.vue'

type ValueKind = 'string' | 'number' | 'boolean'

interface KvRow {
  id: number
  key: string
  kind: ValueKind
  value: string | number | boolean
}

const props = withDefaults(defineProps<{
  modelValue: unknown
  disabled?: boolean
  readonly?: boolean
  placeholder?: string
  inputId?: string
  inputName?: string
}>(), {
  disabled: false,
  readonly: false,
  placeholder: '{\n  "key": "value"\n}',
  inputId: undefined,
  inputName: undefined
})

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const KIND_OPTIONS = [
  { label: '文本', value: 'string' },
  { label: '数字', value: 'number' },
  { label: '开关', value: 'boolean' }
]

let nextRowId = 1
const mode = ref<'table' | 'json'>('table')
const rows = ref<KvRow[]>([])
const jsonText = ref('{}')
const isNested = ref(false)
const lastEmitted = ref<string | null>(null)

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value)
}

function isFlatKvObject(obj: Record<string, unknown>): boolean {
  return Object.values(obj).every((val) => (
    val === null
    || typeof val === 'string'
    || typeof val === 'number'
    || typeof val === 'boolean'
  ))
}

function hydrateFromModel(raw: unknown) {
  let serialized = '{}'
  let parsed: unknown = {}

  if (typeof raw === 'string') {
    const trimmed = raw.trim()
    serialized = trimmed || '{}'
    if (trimmed) {
      try {
        parsed = JSON.parse(trimmed)
      } catch {
        jsonText.value = raw
        isNested.value = true
        mode.value = 'json'
        return
      }
    }
  } else if (raw !== null && raw !== undefined && typeof raw === 'object') {
    parsed = raw
    serialized = JSON.stringify(raw, null, 2)
  }

  if (isPlainObject(parsed) && isFlatKvObject(parsed)) {
    isNested.value = false
    rows.value = Object.entries(parsed).map(([k, v]) => {
      if (typeof v === 'boolean') {
        return { id: nextRowId++, key: k, kind: 'boolean' as const, value: v }
      }
      if (typeof v === 'number') {
        return { id: nextRowId++, key: k, kind: 'number' as const, value: v }
      }
      return { id: nextRowId++, key: k, kind: 'string' as const, value: v === null ? '' : String(v) }
    })
    jsonText.value = JSON.stringify(parsed, null, 2)
  } else {
    isNested.value = true
    jsonText.value = serialized
    mode.value = 'json'
  }
}

watch(
  () => props.modelValue,
  (next) => {
    if (typeof next === 'string' && next === lastEmitted.value) return
    hydrateFromModel(next)
  },
  { immediate: true }
)

function serializeRows(): string {
  const out: Record<string, unknown> = {}
  for (const row of rows.value) {
    const key = row.key.trim()
    if (!key) continue
    if (row.kind === 'boolean') {
      out[key] = Boolean(row.value)
    } else if (row.kind === 'number') {
      const num = Number(row.value)
      out[key] = Number.isFinite(num) ? num : 0
    } else {
      out[key] = String(row.value ?? '')
    }
  }
  return JSON.stringify(out, null, 2)
}

function syncFromRows() {
  const nextJson = serializeRows()
  jsonText.value = nextJson
  lastEmitted.value = nextJson
  emit('update:modelValue', nextJson)
}

function addRow() {
  if (props.disabled || props.readonly) return
  rows.value.push({ id: nextRowId++, key: '', kind: 'string', value: '' })
}

function removeRow(id: number) {
  if (props.disabled || props.readonly) return
  rows.value = rows.value.filter((item) => item.id !== id)
  syncFromRows()
}

function updateRowKey(row: KvRow, val: string | number | undefined) {
  row.key = String(val ?? '')
  syncFromRows()
}

function updateRowKind(row: KvRow, nextKind: unknown) {
  const kind: ValueKind = nextKind === 'number' || nextKind === 'boolean' ? nextKind : 'string'
  if (row.kind === kind) return
  row.kind = kind
  if (kind === 'boolean') {
    row.value = row.value === true || row.value === 'true' || row.value === 1 || row.value === '1'
  } else if (kind === 'number') {
    const parsed = Number(row.value)
    row.value = Number.isFinite(parsed) ? parsed : 0
  } else {
    row.value = String(row.value ?? '')
  }
  syncFromRows()
}

function updateRowValue(row: KvRow, val: unknown) {
  if (row.kind === 'boolean') {
    row.value = Boolean(val)
  } else if (row.kind === 'number') {
    row.value = val === '' || val === null || val === undefined ? 0 : Number(val)
  } else {
    row.value = String(val ?? '')
  }
  syncFromRows()
}

function handleJsonInput(next: string) {
  jsonText.value = next
  lastEmitted.value = next
  emit('update:modelValue', next)
}

function handleJsonValid(parsed: unknown) {
  if (isPlainObject(parsed) && isFlatKvObject(parsed)) {
    isNested.value = false
    rows.value = Object.entries(parsed).map(([k, v]) => {
      if (typeof v === 'boolean') return { id: nextRowId++, key: k, kind: 'boolean' as const, value: v }
      if (typeof v === 'number') return { id: nextRowId++, key: k, kind: 'number' as const, value: v }
      return { id: nextRowId++, key: k, kind: 'string' as const, value: v === null ? '' : String(v) }
    })
  } else {
    isNested.value = true
  }
}

function handleModeChange(next: string | number | boolean) {
  if (next === 'table' && isNested.value) return
  mode.value = next === 'json' ? 'json' : 'table'
  if (mode.value === 'json' && !isNested.value) {
    jsonText.value = serializeRows()
  }
}

const modeOptions = computed(() => (
  isNested.value
    ? [{ label: 'JSON', value: 'json' }]
    : [{ label: '表格模式', value: 'table' }, { label: 'JSON', value: 'json' }]
))
</script>

<template>
  <div class="fd-kv-json">
    <div class="fd-kv-json__toolbar">
      <FdRadioGroup
        :model-value="mode"
        variant="button"
        size="sm"
        :options="modeOptions"
        @update:model-value="handleModeChange"
      />
      <FdButton
        v-if="mode === 'table' && !disabled && !readonly"
        size="sm"
        @click="addRow"
      >
        <Plus :size="13" aria-hidden="true" />
        <span>添加参数</span>
      </FdButton>
      <span v-if="isNested" class="fd-kv-json__nested-tip">
        检测到嵌套结构，已切换至 JSON 格式化模式（复杂嵌套配置建议独立拆分表单）
      </span>
    </div>

    <div v-if="mode === 'table'" class="fd-kv-json__table-wrap">
      <table class="fd-kv-json__table">
        <thead>
          <tr>
            <th style="width: 36%">参数键 (Key)</th>
            <th style="width: 108px">类型</th>
            <th>参数值 (Value)</th>
            <th v-if="!disabled && !readonly" style="width: 52px; text-align: center">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td>
              <FdInput
                size="sm"
                :model-value="row.key"
                placeholder="例如 pity_threshold"
                :disabled="disabled || readonly"
                @update:model-value="updateRowKey(row, $event)"
              />
            </td>
            <td>
              <FdVirtualSelect
                size="sm"
                :model-value="row.kind"
                :options="KIND_OPTIONS"
                :clearable="false"
                :filterable="false"
                :disabled="disabled || readonly"
                style="width: 100%"
                @update:model-value="updateRowKind(row, $event)"
              />
            </td>
            <td>
              <FdSwitch
                v-if="row.kind === 'boolean'"
                :model-value="Boolean(row.value)"
                :disabled="disabled || readonly"
                @update:model-value="updateRowValue(row, $event)"
              />
              <input
                v-else-if="row.kind === 'number'"
                type="number"
                step="any"
                class="fd-kv-json__number"
                :value="row.value"
                :disabled="disabled || readonly"
                @input="updateRowValue(row, ($event.target as HTMLInputElement).value)"
              />
              <FdInput
                v-else
                size="sm"
                :model-value="String(row.value ?? '')"
                placeholder="输入文本值"
                :disabled="disabled || readonly"
                @update:model-value="updateRowValue(row, $event)"
              />
            </td>
            <td v-if="!disabled && !readonly" class="fd-kv-json__op">
              <button
                type="button"
                class="fd-kv-json__del"
                title="删除参数"
                @click="removeRow(row.id)"
              >
                <Trash2 :size="13" aria-hidden="true" />
              </button>
            </td>
          </tr>
          <tr v-if="!rows.length">
            <td :colspan="disabled || readonly ? 3 : 4" class="fd-kv-json__empty">
              暂无参数，点击「添加参数」或切换至「JSON」粘贴结构化配置
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <DeckCoreJsonEditor
      v-else
      :model-value="jsonText"
      expect="any"
      :placeholder="placeholder"
      :disabled="disabled"
      :readonly="readonly"
      :input-id="inputId"
      :input-name="inputName"
      :rows="8"
      @update:model-value="handleJsonInput"
      @valid-change="handleJsonValid"
    />
  </div>
</template>

<style scoped>
.fd-kv-json {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
  min-width: 0;
}

.fd-kv-json__toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.fd-kv-json__nested-tip {
  color: var(--fd-text-muted, #64748b);
  font-size: 12px;
}

.fd-kv-json__table-wrap {
  width: 100%;
  border: 1px solid var(--fd-border-default, #d5dde7);
  border-radius: 6px;
  background: var(--fd-bg-surface, #ffffff);
  overflow: auto;
}

.fd-kv-json__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}

.fd-kv-json__table th,
.fd-kv-json__table td {
  padding: 6px 8px;
  border-bottom: 1px solid var(--fd-border-subtle, #eef2f6);
  text-align: left;
  vertical-align: middle;
}

.fd-kv-json__table th {
  background: var(--fd-bg-subtle, #f8fafc);
  color: var(--fd-text-secondary, #475569);
  font-weight: 600;
}

.fd-kv-json__table tbody tr:last-child td {
  border-bottom: 0;
}

.fd-kv-json__number {
  width: 100%;
  height: 28px;
  padding: 0 8px;
  border: 1px solid var(--fd-border-default, #d5dde7);
  border-radius: 4px;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #0f172a);
  font-size: 12px;
  box-sizing: border-box;
}

.fd-kv-json__op {
  text-align: center !important;
}

.fd-kv-json__del {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: var(--fd-text-muted, #64748b);
  cursor: pointer;
}

.fd-kv-json__del:hover {
  background: var(--fd-bg-danger-subtle, rgba(239, 68, 68, 0.1));
  color: var(--fd-color-danger, #dc2626);
}

.fd-kv-json__empty {
  padding: 18px 12px !important;
  text-align: center !important;
  color: var(--fd-text-muted, #94a3b8);
}
</style>
