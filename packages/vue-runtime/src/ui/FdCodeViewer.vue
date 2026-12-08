<script setup lang="ts">
/** 按需加载 CodeMirror 的代码查看器；异步失败仍保留可复制、可编辑的安全文本。 */
import { computed, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue'

defineOptions({ name: 'FdCodeViewer' })

/** 查看器支持的语法模式。 */
export type FdCodeLanguage = 'json' | 'sql' | 'text'

const props = withDefaults(defineProps<{
  modelValue?: string
  code?: string
  language?: FdCodeLanguage
  editable?: boolean
  height?: string
  maxHeight?: string
  lineNumbers?: boolean
  foldable?: boolean
  title?: string
  showToolbar?: boolean
}>(), {
  language: 'json',
  editable: false,
  height: '320px',
  lineNumbers: true,
  foldable: true,
  showToolbar: true
})
const emit = defineEmits<{
  'update:modelValue': [value: string]
  copy: [text: string]
  format: [formatted: string]
}>()
const host = shallowRef<HTMLElement>()
const ready = shallowRef(false)
const localText = shallowRef(props.modelValue ?? props.code ?? '')
const feedback = shallowRef('')
const text = computed(() => localText.value)
let disposed = false
let syncingExternalValue = false
let feedbackTimer: ReturnType<typeof setTimeout> | undefined

async function loadModules(needSql: boolean) {
  // 这些依赖只能从挂载后的异步入口加载，避免基础 UI 包携带编辑器体积；SQL 仅在需要时按需加载。
  const [core, state, view, language, sql] = await Promise.all([
    import('codemirror'),
    import('@codemirror/state'),
    import('@codemirror/view'),
    import('@codemirror/language'),
    needSql ? import('@codemirror/lang-sql') : Promise.resolve(null)
  ])
  return { core, state, view, language, sql }
}

type EditorModules = Awaited<ReturnType<typeof loadModules>>
let modules: EditorModules | undefined
let editor: InstanceType<EditorModules['view']['EditorView']> | undefined
let configuration: InstanceType<EditorModules['state']['Compartment']> | undefined

async function ensureSqlSupport(cm: EditorModules) {
  if (!cm.sql) {
    cm.sql = await import('@codemirror/lang-sql')
  }
  return cm.sql
}

function showFeedback(message: string) {
  feedback.value = message
  clearTimeout(feedbackTimer)
  feedbackTimer = setTimeout(() => { feedback.value = '' }, 2500)
}

function updateText(value: string) {
  localText.value = value
  if (props.editable && !syncingExternalValue) emit('update:modelValue', value)
}

function jsonExtensions(cm: EditorModules) {
  const tokenizer = cm.language.StreamLanguage.define({
    token(stream) {
      if (stream.eatSpace()) return null
      if (stream.match(/"(?:[^"\\]|\\.)*"/)) return stream.match(/^\s*:/, false) ? 'propertyName' : 'string'
      if (stream.match(/-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/)) return 'number'
      if (stream.match(/(?:true|false|null)\b/)) return 'atom'
      stream.next()
      return null
    }
  })
  const folding = cm.language.foldService.of((state, lineStart, lineEnd) => {
    const source = state.doc.toString()
    let quoted = false
    let escaped = false
    let start = -1
    const stack: string[] = []
    for (let position = lineStart; position < source.length; position += 1) {
      const char = source[position]
      if (quoted) {
        if (escaped) escaped = false
        else if (char === '\\') escaped = true
        else if (char === '"') quoted = false
        continue
      }
      if (char === '"') {
        quoted = true
      } else if (char === '{' || char === '[') {
        if (start === -1) {
          if (position >= lineEnd) return null
          start = position
        }
        stack.push(char === '{' ? '}' : ']')
      } else if (char === '}' || char === ']') {
        if (stack.pop() !== char) return null
        if (!stack.length) return position > lineEnd ? { from: start + 1, to: position } : null
      }
    }
    return null
  })
  return [tokenizer, folding]
}

function editorExtensions(cm: EditorModules) {
  return [
    cm.state.EditorState.readOnly.of(!props.editable),
    cm.view.EditorView.editable.of(props.editable),
    props.lineNumbers ? cm.view.lineNumbers() : [],
    props.foldable ? cm.language.foldGutter() : [],
    props.language === 'json'
      ? jsonExtensions(cm)
      : props.language === 'sql' && cm.sql
        ? cm.sql.sql()
        : []
  ]
}

async function mountEditor() {
  try {
    const cm = await loadModules(props.language === 'sql')
    if (disposed || !host.value) return
    modules = cm
    configuration = new cm.state.Compartment()
    editor = new cm.view.EditorView({
      parent: host.value,
      state: cm.state.EditorState.create({
        doc: text.value,
        extensions: [
          cm.core.minimalSetup,
          configuration.of(editorExtensions(cm)),
          cm.view.EditorView.updateListener.of((update) => {
            if (update.docChanged) updateText(update.state.doc.toString())
          }),
          cm.view.EditorView.theme({
            '&': {
              height: '100%',
              backgroundColor: 'var(--fd-bg-surface)',
              color: 'var(--fd-text-primary)'
            },
            '.cm-scroller': {
              overflow: 'auto',
              fontFamily: 'var(--fd-font-mono, monospace)'
            },
            '.cm-gutters': {
              backgroundColor: 'var(--fd-bg-subtle)',
              color: 'var(--fd-text-muted)',
              borderColor: 'var(--fd-border-subtle)'
            },
            '.cm-activeLine': {
              backgroundColor: 'var(--fd-bg-subtle)'
            },
            '.cm-cursor': {
              borderLeftColor: 'var(--fd-text-primary)'
            },
            '.cm-selectionBackground': {
              backgroundColor: 'var(--fd-primary-soft) !important'
            },
            '.cm-foldPlaceholder': {
              backgroundColor: 'var(--fd-bg-subtle)',
              color: 'var(--fd-text-secondary)',
              borderColor: 'var(--fd-border-default)'
            }
          })
        ]
      })
    })
    ready.value = true
  } catch {
    // data: 模块装载器、受限 CSP 与离线环境都可能无法动态加载；文本回退仍可使用。
    editor?.destroy()
    editor = undefined
    ready.value = false
  }
}

function replaceText(value: string) {
  if (editor) editor.dispatch({ changes: { from: 0, to: editor.state.doc.length, insert: value } })
  else updateText(value)
}

function formatJson() {
  try {
    const formatted = JSON.stringify(JSON.parse(text.value), null, 2)
    replaceText(formatted)
    emit('format', formatted)
    showFeedback('已格式化')
  } catch {
    showFeedback('JSON 格式无效')
  }
}

async function copyCode() {
  const value = text.value
  let copied = false
  try {
    if (!navigator.clipboard?.writeText) throw new Error('Clipboard unavailable')
    await navigator.clipboard.writeText(value)
    copied = true
  } catch {
    const textarea = document.createElement('textarea')
    textarea.value = value
    document.body.append(textarea)
    const previousFocus = document.activeElement as HTMLElement | null
    try {
      textarea.select()
      copied = document.execCommand?.('copy') ?? false
    } catch {
      copied = false
    } finally {
      textarea.remove()
      previousFocus?.focus()
    }
  }
  if (disposed) return
  if (copied) emit('copy', value)
  showFeedback(copied ? '已复制' : '复制失败，请手动选择复制')
}

function fold(all: boolean) {
  if (!editor || !modules) return
  if (all) modules.language.foldAll(editor)
  else modules.language.unfoldAll(editor)
}

watch(() => props.modelValue ?? props.code ?? '', (value) => {
  if (value === text.value) return
  // 父级的模型同步不属于用户编辑，避免派发虚假的 update:modelValue。
  syncingExternalValue = true
  try {
    replaceText(value)
  } finally {
    syncingExternalValue = false
  }
})
watch(() => [props.language, props.editable, props.lineNumbers, props.foldable], async () => {
  if (editor && modules && configuration) {
    if (props.language === 'sql' && !modules.sql) {
      try {
        await ensureSqlSupport(modules)
      } catch {
        // 缺少可选 SQL 扩展时降级为纯文本浏览，保证其余交互可用。
      }
    }
    if (disposed || !editor || !modules || !configuration) return
    editor.dispatch({ effects: configuration.reconfigure(editorExtensions(modules)) })
  }
})
onMounted(mountEditor)
onBeforeUnmount(() => {
  disposed = true
  clearTimeout(feedbackTimer)
  editor?.destroy()
})
</script>

<template>
  <section
    class="fd-ui-code-viewer"
    :class="{ 'fd-ui-code-viewer--fill': height === '100%' }"
  >
    <header v-if="showToolbar" class="code-toolbar">
      <strong>{{ title || language.toUpperCase() }}</strong>
      <span role="status">{{ feedback }}</span>
      <button v-if="language === 'json'" type="button" @click="formatJson">格式化 JSON</button>
      <button
        v-if="foldable"
        type="button"
        :disabled="!ready"
        @click="fold(true)"
      >
        全部折叠
      </button>
      <button
        v-if="foldable"
        type="button"
        :disabled="!ready"
        @click="fold(false)"
      >
        全部展开
      </button>
      <button type="button" @click="copyCode">复制</button>
    </header>
    <div class="code-content" :style="{ height, maxHeight }">
      <div v-show="ready" ref="host" class="code-editor" />
      <textarea
        v-if="!ready && editable"
        :value="text"
        :aria-label="title || '代码编辑器'"
        class="code-fallback"
        spellcheck="false"
        @input="updateText(($event.target as HTMLTextAreaElement).value)"
      />
      <pre v-else-if="!ready" class="code-fallback">{{ text }}</pre>
    </div>
  </section>
</template>

<style scoped>
.fd-ui-code-viewer {
  display: flex;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
}

.fd-ui-code-viewer--fill {
  height: 100%;
}

.fd-ui-code-viewer--fill .code-content {
  flex: 1 1 0;
  height: auto !important;
  min-height: 0;
}

.code-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 8px 10px;
  border-bottom: 1px solid var(--fd-border-subtle);
  background: var(--fd-bg-subtle);
  font-size: 12px;
}

.code-toolbar strong {
  margin-right: auto;
  font-weight: 600;
}

.code-toolbar span {
  color: var(--fd-text-muted);
}

.code-toolbar button {
  padding: 4px 7px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-surface);
  color: var(--fd-text-secondary);
  cursor: pointer;
}

.code-toolbar button:disabled {
  opacity: 0.45;
  cursor: default;
}

.code-content {
  overflow: auto;
  min-height: 80px;
}

.code-editor {
  height: 100%;
  min-height: 0;
}

.code-editor :deep(.cm-editor) {
  height: 100%;
}

.code-fallback {
  box-sizing: border-box;
  display: block;
  width: 100%;
  height: 100%;
  margin: 0;
  padding: 12px;
  overflow: auto;
  resize: none;
  border: 0;
  outline: none;
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font: 12px/1.7 var(--fd-font-mono, monospace);
  white-space: pre;
  tab-size: 2;
}
</style>
