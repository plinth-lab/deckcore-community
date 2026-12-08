<script setup lang="ts">
/** Spreadsheet import draft: parse, repair and validate before emitting host-owned rows. */
import { computed, ref, shallowRef, useId, watch } from 'vue'
import { FdButton, FdDialog } from '../../ui'
import type { FlowDeskStructuredRowField } from '../../schema/types'
// The shared parser is exported under its matrix name in this runtime version.
import { parseSmartPasteMatrix as parseSpreadsheetPaste, type SmartPasteColumn, type SmartPasteError } from '../../services/gridCommercialKit'

const props = withDefaults(defineProps<{
  visible: boolean
  title?: string
  columns: FlowDeskStructuredRowField[]
  existingCount?: number
}>(), { title: 'Excel 批量导入', existingCount: 0 })
const emit = defineEmits<{
  'update:visible': [value: boolean]
  'import-rows': [rows: Record<string, unknown>[], mode: 'append' | 'replace']
}>()

const sourceId = useId()
const pasteText = shallowRef('')
const drafts = ref<Record<string, unknown>[]>([])
const parseErrors = ref<SmartPasteError[]>([])
const validOnly = shallowRef(true)
const mode = shallowRef<'append' | 'replace'>('append')
const pasteColumns = computed<SmartPasteColumn[]>(() => props.columns.map(column => ({
  key: column.key,
  label: column.label,
  required: column.required,
  type: ['number', 'integer', 'decimal', 'money'].includes(column.type ?? '') ? 'number' : 'string'
})))

watch([pasteText, pasteColumns], ([text]) => {
  const result = parseSpreadsheetPaste(text, pasteColumns.value)
  drafts.value = result.rows
  // Required/number errors are recomputed after every edit. Structural errors remain
  // until the offending cell is edited (or the source is pasted again).
  parseErrors.value = result.errors.filter(error =>
    error.message !== '必填项不能为空' && error.message !== '请输入有效数字'
  )
})
watch(mode, nextMode => {
  // Replace mode defaults to strict all-or-nothing validation to avoid accidental partial overwrites.
  if (nextMode === 'replace') {
    validOnly.value = false
  }
})
watch(() => props.visible, visible => {
  if (visible) {
    pasteText.value = ''
    drafts.value = []
    parseErrors.value = []
    validOnly.value = true
    mode.value = 'append'
  }
})

const preview = computed(() => drafts.value.map((draft, rowIndex) => {
  const row = { ...draft }
  const errors: Record<string, string> = Object.assign(Object.create(null), Object.fromEntries(
    parseErrors.value.filter(error => error.rowIndex === rowIndex)
      .map(error => [error.columnKey, error.message])
  ))
  props.columns.forEach((column, index) => {
    const raw = String(draft[column.key] ?? '').trim()
    if (!raw) {
      row[column.key] = ''
      if (column.required) errors[column.key] = '必填项不能为空'
      return
    }
    if (pasteColumns.value[index].type === 'number') {
      const number = Number(raw)
      if (Number.isFinite(number)) row[column.key] = number
      else errors[column.key] = '请输入有效数字'
    }
    if (['select', 'radio'].includes(column.type ?? '') && column.options?.length) {
      // Prefer stored values over labels if a label collides with another value.
      const option = column.options.find(item => String(item.value) === raw)
        ?? column.options.find(item => item.label === raw)
      if (option) row[column.key] = option.value
      else errors[column.key] = '未匹配到可用选项'
    }
  })
  return { row, errors, valid: Object.keys(errors).length === 0 }
}))
const validCount = computed(() => preview.value.filter(item => item.valid).length)
// Unchecked means all-or-nothing: invalid rows never escape validation.
const importRows = computed(() => validOnly.value
  ? preview.value.filter(item => item.valid).map(item => item.row)
  : preview.value.every(item => item.valid) ? preview.value.map(item => item.row) : [])

function editCell(rowIndex: number, key: string, event: Event) {
  drafts.value[rowIndex] = { ...drafts.value[rowIndex], [key]: (event.target as HTMLInputElement).value }
  parseErrors.value = parseErrors.value.filter(error => error.rowIndex !== rowIndex || error.columnKey !== key)
}

/** Emit detached, validated rows; cancelling never mutates the host. */
function confirmImport() {
  if (!importRows.value.length) return
  emit('import-rows', importRows.value.map(row => ({ ...row })), mode.value)
  emit('update:visible', false)
}
</script>

<template>
  <FdDialog
    :open="visible"
    :title="title"
    width="960px"
    @update:open="emit('update:visible', $event)"
  >
    <div class="fd-smart-paste">
      <div class="fd-smart-paste__source">
        <label :for="sourceId">粘贴表格数据</label>
        <FdButton size="xs" @click="pasteText = ''">清空</FdButton>
      </div>
      <textarea
        :id="sourceId"
        v-model="pasteText"
        class="fd-smart-paste__textarea"
        rows="3"
        placeholder="直接从 Excel / 飞书表格复制多行多列粘贴到此处，支持自动识别表头"
      />
      <div class="fd-smart-paste__summary" aria-live="polite">
        解析 {{ preview.length }} 行 · 正常 {{ validCount }} 行 · 异常 {{ preview.length - validCount }} 行
      </div>
      <div class="fd-smart-paste__controls">
        <label class="fd-smart-paste__choice">
          <input v-model="validOnly" type="checkbox" />
          仅导入校验通过的行
        </label>
        <label class="fd-smart-paste__choice">
          <input v-model="mode" type="radio" value="append" />
          追加到末尾
        </label>
        <label class="fd-smart-paste__choice">
          <input v-model="mode" type="radio" value="replace" />
          覆盖当前配置
        </label>
      </div>
      <p v-if="mode === 'replace'" class="fd-smart-paste__notice">
        <template v-if="validOnly && validCount < preview.length">
          确认后将用 {{ validCount }} 行覆盖当前 {{ existingCount }} 行配置（跳过 {{ preview.length - validCount }} 条异常行），导入后仍需提交表单。
        </template>
        <template v-else>
          确认后将覆盖当前 {{ existingCount }} 行配置（默认要求全部校验通过，导入后仍需提交表单）。
        </template>
      </p>
      <p v-if="!validOnly && validCount < preview.length" role="status">
        请修正全部异常，或勾选「仅导入校验通过的行」。
      </p>
      <div v-if="preview.length" class="fd-smart-paste__preview">
        <table class="fd-smart-paste__table">
          <thead>
            <tr>
              <th scope="col">行</th>
              <th v-for="column in columns" :key="column.key" scope="col">
                {{ column.label }}{{ column.required ? ' *' : '' }}
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(item, rowIndex) in preview" :key="rowIndex">
              <th scope="row">
                {{ rowIndex + 1 }}
                <span v-if="item.errors['']" class="fd-smart-paste__error">{{ item.errors[''] }}</span>
              </th>
              <td
                v-for="column in columns"
                :key="column.key"
                :class="{ 'fd-smart-paste__cell--invalid': item.errors[column.key] }"
              >
                <input
                  class="fd-smart-paste__cell-input"
                  :value="drafts[rowIndex][column.key]"
                  :aria-label="`第 ${rowIndex + 1} 行 ${column.label}`"
                  :aria-invalid="Boolean(item.errors[column.key])"
                  :title="item.errors[column.key] || '可直接修改单元格'"
                  @input="editCell(rowIndex, column.key, $event)"
                />
                <span v-if="item.errors[column.key]" class="fd-smart-paste__error">
                  {{ item.errors[column.key] }}
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="fd-smart-paste__empty">粘贴后可在预览表格中直接修改异常单元格。</p>
    </div>
    <template #footer>
      <FdButton @click="emit('update:visible', false)">取消</FdButton>
      <FdButton
        variant="primary"
        :disabled="importRows.length === 0"
        @click="confirmImport"
      >
        确认导入到表单 ({{ importRows.length }} 行)
      </FdButton>
    </template>
  </FdDialog>
</template>

<style scoped>
.fd-smart-paste {
  display: grid;
  gap: 12px;
  min-width: 0;
  color: var(--fd-text-primary);
  font-size: var(--fd-font-size-sm);
}

.fd-smart-paste__source,
.fd-smart-paste__controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}

.fd-smart-paste__source {
  justify-content: space-between;
}

.fd-smart-paste__choice {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.fd-smart-paste__textarea,
.fd-smart-paste__cell-input {
  box-sizing: border-box;
  width: 100%;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font: inherit;
  padding: 8px;
}

.fd-smart-paste__textarea {
  resize: vertical;
  min-height: 76px;
}

.fd-smart-paste__textarea:focus-visible,
.fd-smart-paste__cell-input:focus-visible {
  outline: 2px solid var(--fd-primary);
  outline-offset: 1px;
}

.fd-smart-paste__summary {
  padding: 8px 12px;
  background: var(--fd-bg-subtle);
  border-radius: var(--fd-radius-sm);
}

.fd-smart-paste__notice,
.fd-smart-paste__empty {
  margin: 0;
  color: var(--fd-text-secondary);
}

.fd-smart-paste__preview {
  max-height: 42vh;
  overflow: auto;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
}

.fd-smart-paste__table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
}

.fd-smart-paste__table th,
.fd-smart-paste__table td {
  padding: 8px;
  text-align: left;
  vertical-align: top;
  border-bottom: 1px solid var(--fd-border-default);
}

.fd-smart-paste__table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: var(--fd-bg-subtle);
}

.fd-smart-paste__cell-input {
  min-width: 120px;
}

.fd-smart-paste__cell--invalid {
  background: var(--fd-danger-soft);
}

.fd-smart-paste__cell--invalid input {
  border-color: var(--fd-danger);
}

.fd-smart-paste__error {
  display: block;
  margin-top: 4px;
  color: var(--fd-danger);
  font-size: var(--fd-font-size-xs);
}
</style>
