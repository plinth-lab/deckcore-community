<script setup lang="ts">
/**
 * DeckCoreJsonEditor — Reusable formatted JSON editor with line numbers,
 * live syntax & structural validation, one-click pretty/minify/copy, and Tab indentation.
 */
import { computed, ref, watch } from 'vue'
import { Check, Copy, Minimize2, Sparkles } from 'lucide-vue-next'
import { FdButton } from '../../ui'

const props = withDefaults(defineProps<{
  modelValue: string
  expect?: 'any' | 'array' | 'object' | 'rowArray'
  placeholder?: string
  disabled?: boolean
  readonly?: boolean
  rows?: number
  inputId?: string
  inputName?: string
  hint?: string
}>(), {
  expect: 'any',
  placeholder: '{\n  "key": "value"\n}',
  disabled: false,
  readonly: false,
  rows: 8,
  inputId: undefined,
  inputName: undefined,
  hint: ''
})

const emit = defineEmits<{
  'update:modelValue': [value: string]
  'valid-change': [parsed: unknown]
}>()

const draft = ref(props.modelValue || '')
const textareaRef = ref<HTMLTextAreaElement | null>(null)
const gutterRef = ref<HTMLDivElement | null>(null)
const copied = ref(false)

watch(
  () => props.modelValue,
  (next) => {
    if (next !== draft.value) {
      draft.value = next || ''
    }
  }
)

interface ValidationResult {
  valid: boolean
  empty: boolean
  parsed: unknown
  summary: string
  error: string
}

const validation = computed<ValidationResult>(() => {
  const raw = draft.value.trim()
  if (!raw) {
    const emptyParsed = props.expect === 'array' || props.expect === 'rowArray' ? [] : {}
    return {
      valid: true,
      empty: true,
      parsed: emptyParsed,
      summary: props.expect === 'array' || props.expect === 'rowArray' ? '空数组 []' : '空对象 {}',
      error: ''
    }
  }

  try {
    const parsed = JSON.parse(raw)
    if (props.expect === 'object') {
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
        return { valid: false, empty: false, parsed: null, summary: '', error: '根节点必须为 JSON 对象 { ... }' }
      }
      return {
        valid: true,
        empty: false,
        parsed,
        summary: `JSON 合法 · ${Object.keys(parsed as Record<string, unknown>).length} 项键值`,
        error: ''
      }
    }
    if (props.expect === 'array' || props.expect === 'rowArray') {
      if (!Array.isArray(parsed)) {
        return { valid: false, empty: false, parsed: null, summary: '', error: '根节点必须为 JSON 数组 [ ... ]' }
      }
      if (props.expect === 'rowArray') {
        const badIndex = parsed.findIndex((item) => !item || typeof item !== 'object' || Array.isArray(item))
        if (badIndex >= 0) {
          return {
            valid: false,
            empty: false,
            parsed: null,
            summary: '',
            error: `第 ${badIndex + 1} 项必须为 JSON 对象 { ... }`
          }
        }
      }
      return {
        valid: true,
        empty: false,
        parsed,
        summary: `JSON 合法 · ${parsed.length} 条记录`,
        error: ''
      }
    }
    const kind = Array.isArray(parsed)
      ? `${parsed.length} 项数组`
      : (parsed && typeof parsed === 'object' ? `${Object.keys(parsed as Record<string, unknown>).length} 项键值` : typeof parsed)
    return { valid: true, empty: false, parsed, summary: `JSON 合法 · ${kind}`, error: '' }
  } catch (err) {
    const msg = err instanceof Error ? err.message : 'JSON 语法错误'
    return { valid: false, empty: false, parsed: null, summary: '', error: msg }
  }
})

const lineNumbers = computed(() => {
  const count = Math.max(props.rows, draft.value.split('\n').length)
  return Array.from({ length: count }, (_, idx) => idx + 1)
})

function syncScroll() {
  if (gutterRef.value && textareaRef.value) {
    gutterRef.value.scrollTop = textareaRef.value.scrollTop
  }
}

function handleInput(event: Event) {
  const value = (event.target as HTMLTextAreaElement).value
  draft.value = value
  emit('update:modelValue', value)
  if (validation.value.valid) {
    emit('valid-change', validation.value.parsed)
  }
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key !== 'Tab' || props.disabled || props.readonly) return
  event.preventDefault()
  const el = textareaRef.value
  if (!el) return
  const start = el.selectionStart
  const end = el.selectionEnd
  const next = draft.value.slice(0, start) + '  ' + draft.value.slice(end)
  draft.value = next
  emit('update:modelValue', next)
  requestAnimationFrame(() => {
    el.selectionStart = start + 2
    el.selectionEnd = start + 2
  })
}

function formatJson(indent: number) {
  if (props.disabled || props.readonly || !validation.value.valid) return
  const formatted = indent > 0
    ? JSON.stringify(validation.value.parsed, null, indent)
    : JSON.stringify(validation.value.parsed)
  draft.value = formatted
  emit('update:modelValue', formatted)
  emit('valid-change', validation.value.parsed)
}

async function copyJson() {
  const text = draft.value
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    copied.value = true
    window.setTimeout(() => { copied.value = false }, 1500)
  } catch {
    // Fallback ignored in restricted contexts
  }
}
</script>

<template>
  <div
    class="fd-json-editor"
    :class="{
      'fd-json-editor--invalid': !validation.valid,
      'fd-json-editor--disabled': disabled || readonly
    }"
  >
    <div class="fd-json-editor__bar">
      <div class="fd-json-editor__status">
        <span
          class="fd-json-editor__dot"
          :class="validation.valid ? 'fd-json-editor__dot--ok' : 'fd-json-editor__dot--err'"
        />
        <span v-if="validation.valid" class="fd-json-editor__ok-text">
          {{ validation.summary }}
        </span>
        <span v-else class="fd-json-editor__err-text" :title="validation.error">
          语法错误：{{ validation.error }}
        </span>
      </div>
      <div class="fd-json-editor__actions">
        <FdButton
          size="sm"
          :disabled="disabled || readonly || !validation.valid"
          @click="formatJson(2)"
        >
          <Sparkles :size="12" aria-hidden="true" />
          <span>格式化</span>
        </FdButton>
        <FdButton
          size="sm"
          :disabled="disabled || readonly || !validation.valid"
          @click="formatJson(0)"
        >
          <Minimize2 :size="12" aria-hidden="true" />
          <span>压缩</span>
        </FdButton>
        <FdButton
          size="sm"
          :disabled="!draft"
          @click="copyJson"
        >
          <Check v-if="copied" :size="12" aria-hidden="true" />
          <Copy v-else :size="12" aria-hidden="true" />
          <span>{{ copied ? '已复制' : '复制' }}</span>
        </FdButton>
      </div>
    </div>

    <div class="fd-json-editor__body">
      <div ref="gutterRef" class="fd-json-editor__gutter" aria-hidden="true">
        <div v-for="line in lineNumbers" :key="line" class="fd-json-editor__line-no">{{ line }}</div>
      </div>
      <textarea
        ref="textareaRef"
        :id="inputId"
        :name="inputName"
        :value="draft"
        :rows="rows"
        :placeholder="placeholder"
        :disabled="disabled"
        :readonly="readonly"
        spellcheck="false"
        autocomplete="off"
        class="fd-json-editor__textarea"
        @input="handleInput"
        @keydown="handleKeydown"
        @scroll="syncScroll"
      />
    </div>

    <div v-if="hint" class="fd-json-editor__hint">{{ hint }}</div>
  </div>
</template>

<style scoped>
.fd-json-editor {
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  border: 1px solid var(--fd-border-default, #d5dde7);
  border-radius: 6px;
  background: var(--fd-bg-surface, #ffffff);
  overflow: hidden;
  transition: border-color 0.15s ease;
}

.fd-json-editor:focus-within {
  border-color: var(--fd-color-primary, #1677ff);
}

.fd-json-editor--invalid {
  border-color: var(--fd-color-danger, #ef4444) !important;
}

.fd-json-editor--disabled {
  opacity: 0.78;
}

.fd-json-editor__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-bottom: 1px solid var(--fd-border-subtle, #e8edf4);
  background: var(--fd-bg-subtle, #f8fafc);
  flex-wrap: wrap;
}

.fd-json-editor__status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  flex: 1 1 auto;
  font-size: 12px;
}

.fd-json-editor__dot {
  width: 7px;
  height: 7px;
  border-radius: 999px;
  flex: 0 0 auto;
}

.fd-json-editor__dot--ok {
  background: var(--fd-color-success, #10b981);
}

.fd-json-editor__dot--err {
  background: var(--fd-color-danger, #ef4444);
}

.fd-json-editor__ok-text {
  color: var(--fd-text-secondary, #475569);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-json-editor__err-text {
  color: var(--fd-color-danger, #dc2626);
  font-weight: 500;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.fd-json-editor__actions {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex: 0 0 auto;
}

.fd-json-editor__body {
  display: flex;
  align-items: stretch;
  min-height: 156px;
  max-height: 420px;
  background: var(--fd-bg-surface, #ffffff);
}

.fd-json-editor__gutter {
  flex: 0 0 38px;
  padding: 8px 6px 8px 0;
  border-right: 1px solid var(--fd-border-subtle, #eef2f6);
  background: var(--fd-bg-subtle, #f8fafc);
  color: var(--fd-text-muted, #94a3b8);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  line-height: 1.55;
  text-align: right;
  user-select: none;
  overflow: hidden;
}

.fd-json-editor__line-no {
  height: 18.6px;
}

.fd-json-editor__textarea {
  flex: 1 1 auto;
  width: 100%;
  min-width: 0;
  margin: 0;
  padding: 8px 10px;
  border: 0;
  outline: none;
  resize: vertical;
  background: transparent;
  color: var(--fd-text-primary, #0f172a);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  line-height: 1.55;
  tab-size: 2;
  white-space: pre;
  overflow: auto;
  box-sizing: border-box;
}

.fd-json-editor__hint {
  padding: 5px 10px;
  border-top: 1px solid var(--fd-border-subtle, #eef2f6);
  background: var(--fd-bg-subtle, #f8fafc);
  color: var(--fd-text-muted, #64748b);
  font-size: 11px;
  line-height: 1.4;
}
</style>
