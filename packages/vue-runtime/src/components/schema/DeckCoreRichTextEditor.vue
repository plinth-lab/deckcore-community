<script setup lang="ts">
/* Lightweight TipTap rich-text editor for schema form fields; replaces legacy Quill vendor bundle. */
import { computed, defineAsyncComponent, onBeforeUnmount, shallowRef, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import { Color, TextStyle } from '@tiptap/extension-text-style'
import Image from '@tiptap/extension-image'

const FdRichTextPreviewer = defineAsyncComponent(() => import('./FdRichTextPreviewer.vue'))

const props = defineProps<{
  modelValue: string
  readonly?: boolean
  disabled?: boolean
}>()

const emit = defineEmits<{
  (event: 'update:modelValue', value: string): void
}>()

const isEditable = computed(() => !(props.readonly || props.disabled))
const activeColor = shallowRef('#1f2329')
const showPreview = shallowRef(false)
const livePreviewHtml = shallowRef(props.modelValue || '')

function normalizeLegacyQuillHtml(raw: string): string {
  const html = raw || ''
  if (!html || typeof DOMParser === 'undefined') {
    return html
  }
  if (!html.includes('data-list=') && !html.includes('ql-code-block')) {
    return html
  }
  const doc = new DOMParser().parseFromString(html, 'text/html')

  // Convert Quill 2.0 `.ql-code-block-container` blocks into standard `<pre><code>`
  for (const container of Array.from(doc.querySelectorAll('.ql-code-block-container'))) {
    const lines = Array.from(container.querySelectorAll('.ql-code-block')).map((el) => el.textContent ?? '')
    const pre = doc.createElement('pre')
    const code = doc.createElement('code')
    code.textContent = lines.join('\n')
    pre.appendChild(code)
    container.replaceWith(pre)
  }

  // Convert Quill 2.0 `<ol><li data-list="bullet">` runs into `<ul>` while preserving ordered runs
  for (const list of Array.from(doc.querySelectorAll('ol'))) {
    const items = Array.from(list.children).filter((el) => el.tagName === 'LI')
    if (!items.some((li) => li.getAttribute('data-list') === 'bullet')) {
      continue
    }
    const fragment = doc.createDocumentFragment()
    let currentList: HTMLElement | null = null
    let currentTag = ''
    for (const li of items) {
      const targetTag = li.getAttribute('data-list') === 'bullet' ? 'ul' : 'ol'
      li.removeAttribute('data-list')
      li.querySelector('.ql-ui')?.remove()
      if (!currentList || currentTag !== targetTag) {
        currentList = doc.createElement(targetTag)
        currentTag = targetTag
        fragment.appendChild(currentList)
      }
      currentList.appendChild(li)
    }
    list.replaceWith(fragment)
  }

  return doc.body.innerHTML
}

function normalizeEditorHtml(html: string, plainText: string, rootElement?: HTMLElement | null): string {
  const hasEmbed = Boolean(rootElement?.querySelector('img, video, iframe'))
  if (plainText.trim() === '' && !hasEmbed) {
    return ''
  }
  return html
}

function isSafeLinkUrl(raw: string): boolean {
  const trimmed = raw.trim()
  if (!trimmed) {
    return false
  }
  if (trimmed.startsWith('/') || trimmed.startsWith('#')) {
    return true
  }
  try {
    const parsed = new URL(trimmed)
    return parsed.protocol === 'http:' || parsed.protocol === 'https:' || parsed.protocol === 'mailto:'
  } catch {
    return false
  }
}

const editor = useEditor({
  content: normalizeLegacyQuillHtml(props.modelValue || ''),
  editable: isEditable.value,
  extensions: [
    StarterKit.configure({
      heading: { levels: [1, 2, 3] },
      link: {
        openOnClick: false,
        autolink: true
      }
    }),
    TextStyle,
    Color,
    Image.configure({ allowBase64: true })
  ],
  onUpdate({ editor: current }) {
    const nextHtml = normalizeEditorHtml(current.getHTML(), current.getText(), current.view.dom)
    livePreviewHtml.value = nextHtml
    emit('update:modelValue', nextHtml)
  },
  onSelectionUpdate({ editor: current }) {
    const color = current.getAttributes('textStyle')?.color
    if (typeof color === 'string' && color.trim()) {
      activeColor.value = color
    }
  }
})

function currentEditorHtml(): string {
  const current = editor.value
  if (!current) {
    return ''
  }
  return normalizeEditorHtml(current.getHTML(), current.getText(), current.view.dom)
}

const activeHeadingValue = computed(() => {
  const current = editor.value
  if (!current) {
    return '0'
  }
  for (const level of [1, 2, 3] as const) {
    if (current.isActive('heading', { level })) {
      return String(level)
    }
  }
  return '0'
})

function handleHeadingChange(event: Event) {
  const current = editor.value
  if (!current || !isEditable.value) {
    return
  }
  const value = Number((event.target as HTMLSelectElement).value)
  if (value === 1 || value === 2 || value === 3) {
    current.chain().focus().setHeading({ level: value }).run()
  } else {
    current.chain().focus().setParagraph().run()
  }
}

function handleColorInput(event: Event) {
  const current = editor.value
  if (!current || !isEditable.value) {
    return
  }
  const color = (event.target as HTMLInputElement).value
  activeColor.value = color
  current.chain().focus().setColor(color).run()
}

function clearColor() {
  const current = editor.value
  if (!current || !isEditable.value) {
    return
  }
  current.chain().focus().unsetColor().run()
}

function toggleLink() {
  const current = editor.value
  if (!current || !isEditable.value) {
    return
  }
  const previous = String(current.getAttributes('link')?.href || '')
  const next = typeof window !== 'undefined' ? window.prompt('请输入链接地址（留空取消链接）', previous) : null
  if (next === null) {
    return
  }
  const trimmed = next.trim()
  if (!trimmed) {
    current.chain().focus().extendMarkRange('link').unsetLink().run()
    return
  }
  if (!isSafeLinkUrl(trimmed)) {
    return
  }
  current.chain().focus().extendMarkRange('link').setLink({ href: trimmed }).run()
}

function clearFormatting() {
  const current = editor.value
  if (!current || !isEditable.value) {
    return
  }
  current.chain().focus().unsetAllMarks().clearNodes().run()
}

watch(
  () => props.modelValue,
  (value) => {
    const current = editor.value
    const normalized = normalizeLegacyQuillHtml(value || '')
    livePreviewHtml.value = normalized
    if (!current || normalized === currentEditorHtml()) {
      return
    }
    current.commands.setContent(normalized, { emitUpdate: false })
  }
)

watch(isEditable, (editable) => {
  editor.value?.setEditable(editable, false)
})

onBeforeUnmount(() => {
  editor.value?.destroy()
})
</script>

<template>
  <div
    class="fd-rich-text-editor"
    :class="{ 'is-disabled': !isEditable }"
    data-fd-rich-text-editor
  >
    <div
      v-if="editor"
      class="fd-rich-text-editor__toolbar"
      role="toolbar"
      aria-label="富文本格式工具栏"
      @mousedown.prevent
    >
      <select
        class="fd-rich-text-editor__select"
        :value="activeHeadingValue"
        :disabled="!isEditable"
        aria-label="段落样式"
        @mousedown.stop
        @change="handleHeadingChange"
      >
        <option value="0">正文</option>
        <option value="1">标题 1</option>
        <option value="2">标题 2</option>
        <option value="3">标题 3</option>
      </select>

      <span class="fd-rich-text-editor__sep" aria-hidden="true" />

      <button
        type="button"
        class="fd-rich-text-editor__btn"
        :class="{ 'is-active': editor.isActive('bold') }"
        :disabled="!isEditable"
        title="加粗"
        aria-label="加粗"
        @click="editor.chain().focus().toggleBold().run()"
      >
        <strong>B</strong>
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn"
        :class="{ 'is-active': editor.isActive('italic') }"
        :disabled="!isEditable"
        title="斜体"
        aria-label="斜体"
        @click="editor.chain().focus().toggleItalic().run()"
      >
        <em>I</em>
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn"
        :class="{ 'is-active': editor.isActive('underline') }"
        :disabled="!isEditable"
        title="下划线"
        aria-label="下划线"
        @click="editor.chain().focus().toggleUnderline().run()"
      >
        <u>U</u>
      </button>

      <label
        class="fd-rich-text-editor__color"
        title="文字颜色"
        @mousedown.stop
      >
        <span class="fd-rich-text-editor__color-label" :style="{ borderBottomColor: activeColor }">A</span>
        <input
          type="color"
          class="fd-rich-text-editor__color-input"
          :value="activeColor"
          :disabled="!isEditable"
          aria-label="文字颜色"
          @input="handleColorInput"
        >
      </label>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :disabled="!isEditable"
        title="恢复默认文字颜色"
        aria-label="恢复默认文字颜色"
        @click="clearColor"
      >
        默认色
      </button>

      <span class="fd-rich-text-editor__sep" aria-hidden="true" />

      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': editor.isActive('bulletList') }"
        :disabled="!isEditable"
        title="无序列表"
        aria-label="无序列表"
        @click="editor.chain().focus().toggleBulletList().run()"
      >
        • 列表
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': editor.isActive('orderedList') }"
        :disabled="!isEditable"
        title="有序列表"
        aria-label="有序列表"
        @click="editor.chain().focus().toggleOrderedList().run()"
      >
        1. 列表
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': editor.isActive('blockquote') }"
        :disabled="!isEditable"
        title="引用"
        aria-label="引用"
        @click="editor.chain().focus().toggleBlockquote().run()"
      >
        引用
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': editor.isActive('codeBlock') }"
        :disabled="!isEditable"
        title="代码块"
        aria-label="代码块"
        @click="editor.chain().focus().toggleCodeBlock().run()"
      >
        &lt;/&gt;
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': editor.isActive('link') }"
        :disabled="!isEditable"
        title="链接"
        aria-label="链接"
        @click="toggleLink"
      >
        链接
      </button>
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :disabled="!isEditable"
        title="清除格式"
        aria-label="清除格式"
        @click="clearFormatting"
      >
        清除格式
      </button>
      <span class="fd-rich-text-editor__sep" aria-hidden="true" />
      <button
        type="button"
        class="fd-rich-text-editor__btn fd-rich-text-editor__btn--text"
        :class="{ 'is-active': showPreview }"
        title="多设备实时预览（PC / iOS / Android / 游戏弹窗）"
        aria-label="多端预览"
        data-fd-rich-text-preview-toggle
        @click="showPreview = !showPreview"
      >
        {{ showPreview ? '收起预览' : '多端预览' }}
      </button>
    </div>

    <EditorContent
      v-if="editor"
      :editor="editor"
      class="fd-rich-text-editor__surface"
      data-fd-rich-text-surface
    />

    <div v-if="showPreview" class="fd-rich-text-editor__preview" data-fd-rich-text-preview>
      <FdRichTextPreviewer :html="livePreviewHtml" title="富文本多端实时预览" compact />
    </div>
  </div>
</template>

<style scoped>
.fd-rich-text-editor {
  width: 100%;
  min-height: 264px;
  border: 1px solid var(--fd-border-default, #dcdfe6);
  border-radius: var(--fd-radius-md, 6px);
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #1f2329);
  overflow: hidden;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.fd-rich-text-editor:focus-within {
  border-color: var(--fd-primary, #0f766e);
  box-shadow: 0 0 0 2px var(--fd-primary-soft, rgba(15, 118, 110, 0.14));
}

.fd-rich-text-editor.is-disabled {
  background: var(--fd-bg-subtle, #f8fafc);
  opacity: 0.78;
}

.fd-rich-text-editor__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  padding: 6px 8px;
  border-bottom: 1px solid var(--fd-border-subtle, #e2e8f0);
  background: var(--fd-bg-subtle, #f8fafc);
}

.fd-rich-text-editor__select {
  height: 26px;
  padding: 0 6px;
  border: 1px solid var(--fd-border-default, #cbd5e1);
  border-radius: 4px;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #1f2329);
  font-size: 12px;
  cursor: pointer;
}

.fd-rich-text-editor__sep {
  width: 1px;
  height: 16px;
  margin: 0 2px;
  background: var(--fd-border-default, #cbd5e1);
}

.fd-rich-text-editor__btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 26px;
  height: 26px;
  padding: 0 6px;
  border: 1px solid transparent;
  border-radius: 4px;
  background: transparent;
  color: var(--fd-text-secondary, #475569);
  font-size: 12px;
  line-height: 1;
  cursor: pointer;
  transition: background-color 0.12s ease, color 0.12s ease, border-color 0.12s ease;
}

.fd-rich-text-editor__btn:hover:not(:disabled) {
  background: var(--fd-bg-elevated, #e2e8f0);
  color: var(--fd-text-primary, #0f172a);
}

.fd-rich-text-editor__btn.is-active {
  background: var(--fd-primary-soft, rgba(15, 118, 110, 0.12));
  border-color: var(--fd-primary-border, rgba(15, 118, 110, 0.3));
  color: var(--fd-primary, #0f766e);
}

.fd-rich-text-editor__btn:disabled,
.fd-rich-text-editor__select:disabled {
  cursor: not-allowed;
  opacity: 0.55;
}

.fd-rich-text-editor__color {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  border-radius: 4px;
  color: var(--fd-text-secondary, #475569);
  cursor: pointer;
}

.fd-rich-text-editor__color:hover {
  background: var(--fd-bg-elevated, #e2e8f0);
}

.fd-rich-text-editor__color-label {
  font-size: 12px;
  font-weight: 700;
  line-height: 1;
  padding-bottom: 1px;
  border-bottom: 2px solid currentColor;
}

.fd-rich-text-editor__color-input {
  position: absolute;
  inset: 0;
  opacity: 0;
  width: 100%;
  height: 100%;
  cursor: pointer;
}

.fd-rich-text-editor__surface {
  min-height: 220px;
}

.fd-rich-text-editor__surface :deep(.ProseMirror) {
  min-height: 220px;
  padding: 12px 14px;
  outline: none;
  font-size: 14px;
  line-height: 1.65;
  color: var(--fd-text-primary, #1f2329);
  word-break: break-word;
}

.fd-rich-text-editor__surface :deep(.ProseMirror p) {
  margin: 0 0 8px;
}

.fd-rich-text-editor__surface :deep(.ProseMirror p:last-child) {
  margin-bottom: 0;
}

.fd-rich-text-editor__surface :deep(.ProseMirror h1),
.fd-rich-text-editor__surface :deep(.ProseMirror h2),
.fd-rich-text-editor__surface :deep(.ProseMirror h3) {
  margin: 12px 0 6px;
  font-weight: 600;
  line-height: 1.35;
}

.fd-rich-text-editor__surface :deep(.ProseMirror h1) { font-size: 1.45em; }
.fd-rich-text-editor__surface :deep(.ProseMirror h2) { font-size: 1.25em; }
.fd-rich-text-editor__surface :deep(.ProseMirror h3) { font-size: 1.1em; }

.fd-rich-text-editor__surface :deep(.ProseMirror ul),
.fd-rich-text-editor__surface :deep(.ProseMirror ol) {
  margin: 6px 0 8px;
  padding-left: 22px;
}

.fd-rich-text-editor__surface :deep(.ProseMirror blockquote) {
  margin: 8px 0;
  padding: 4px 12px;
  border-left: 3px solid var(--fd-border-default, #cbd5e1);
  color: var(--fd-text-secondary, #475569);
  background: var(--fd-bg-subtle, #f8fafc);
}

.fd-rich-text-editor__surface :deep(.ProseMirror pre) {
  margin: 8px 0;
  padding: 10px 12px;
  border-radius: 6px;
  background: var(--fd-bg-subtle, #f1f5f9);
  color: var(--fd-text-primary, #0f172a);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12.5px;
  overflow-x: auto;
}

.fd-rich-text-editor__surface :deep(.ProseMirror a) {
  color: var(--fd-primary, #0f766e);
  text-decoration: underline;
}

.fd-rich-text-editor__preview {
  border-top: 1px solid var(--fd-border-subtle, #e2e8f0);
  background: var(--fd-bg-canvas, #f8fafc);
  padding: 10px;
}
</style>
