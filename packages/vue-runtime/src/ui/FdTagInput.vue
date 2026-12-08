<script setup lang="ts">
/** 基于 Reka 的批量标签输入；粘贴统一提交，避免逐项更新造成丢值和事件风暴。 */
import { computed, onBeforeUnmount, shallowRef } from 'vue'
import {
  TagsInputClear,
  TagsInputInput,
  TagsInputItem,
  TagsInputItemDelete,
  TagsInputItemText,
  TagsInputRoot
} from 'reka-ui'
import { Copy, X } from 'lucide-vue-next'

defineOptions({ name: 'FdTagInput' })

/** 一次批量输入中成功、重复与超限的标签数量。 */
export interface FdTagInputStats {
  added: number
  duplicatesSkipped: number
  rejected: number
}

const model = defineModel<string[]>({ default: () => [] })
const props = withDefaults(defineProps<{
  placeholder?: string
  disabled?: boolean
  readonly?: boolean
  dedupe?: boolean
  maxTags?: number
  splitRegex?: RegExp
  showCount?: boolean
  copyable?: boolean
  clearable?: boolean
  size?: 'sm' | 'md'
}>(), {
  placeholder: '输入或粘贴标签',
  dedupe: true,
  splitRegex: () => /[\r\n,，;；\s]+/,
  showCount: true,
  copyable: true,
  clearable: true,
  size: 'md'
})
const emit = defineEmits<{
  change: [tags: string[]]
  batchPaste: [stats: FdTagInputStats]
}>()

const feedback = shallowRef('')
const locked = computed(() => props.disabled || props.readonly)
let feedbackTimer: ReturnType<typeof setTimeout> | undefined
let disposed = false

function showFeedback(text: string) {
  if (disposed) return
  feedback.value = text
  clearTimeout(feedbackTimer)
  feedbackTimer = setTimeout(() => { feedback.value = '' }, 3000)
}

function updateTags(tags: string[]) {
  if (locked.value) return
  model.value = tags
  emit('change', [...tags])
}

function appendTokens(tokens: string[]): FdTagInputStats {
  const tags = [...model.value]
  const seen = new Set(tags)
  const stats: FdTagInputStats = { added: 0, duplicatesSkipped: 0, rejected: 0 }
  for (const token of tokens) {
    const tag = token.trim()
    if (!tag) continue
    if (props.dedupe && seen.has(tag)) {
      stats.duplicatesSkipped += 1
    } else if (props.maxTags !== undefined && tags.length >= Math.max(0, props.maxTags)) {
      stats.rejected += 1
    } else {
      tags.push(tag)
      seen.add(tag)
      stats.added += 1
    }
  }
  if (stats.added) updateTags(tags)
  showFeedback(`共 ${tags.length} 项 · 已去重 ${stats.duplicatesSkipped} 个${stats.rejected ? ` · 超限 ${stats.rejected} 个` : ''}`)
  return stats
}

function handlePaste(event: ClipboardEvent) {
  if (locked.value) return
  const text = event.clipboardData?.getData('text/plain') || event.clipboardData?.getData('text') || ''
  const stats = appendTokens(text.split(props.splitRegex).filter((token) => typeof token === 'string'))
  emit('batchPaste', stats)
}

function addDraft(event: Event) {
  if (locked.value) return
  const input = event.target as HTMLInputElement
  if (!input.value.trim()) return
  const stats = appendTokens([input.value])
  if (stats.added || stats.duplicatesSkipped) input.value = ''
}

function handleKeydown(event: KeyboardEvent) {
  if (event.isComposing || !['Enter', ',', '，'].includes(event.key)) return
  event.preventDefault()
  addDraft(event)
}

async function copyTags() {
  const text = model.value.join('\n')
  try {
    if (!navigator.clipboard?.writeText) throw new Error('Clipboard unavailable')
    await navigator.clipboard.writeText(text)
    showFeedback('已复制全部标签')
  } catch {
    const textarea = document.createElement('textarea')
    textarea.value = text
    document.body.append(textarea)
    let copied = false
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
    showFeedback(copied ? '已复制全部标签' : '复制失败，请选择标签后复制')
  }
}

onBeforeUnmount(() => {
  disposed = true
  clearTimeout(feedbackTimer)
})
</script>

<template>
  <div class="fd-ui-tag-input" :data-size="size">
    <TagsInputRoot
      :model-value="model"
      :disabled="locked"
      :duplicate="!dedupe"
      :delimiter="''"
      class="tag-shell"
      @update:model-value="updateTags"
    >
      <TagsInputItem
        v-for="(tag, index) in model"
        :key="`${index}:${tag}`"
        :value="tag"
        class="tag-item"
      >
        <TagsInputItemText />
        <TagsInputItemDelete
          v-if="!locked"
          type="button"
          :aria-label="`移除 ${tag}`"
          class="tag-delete"
        >
          <X :size="12" aria-hidden="true" />
        </TagsInputItemDelete>
      </TagsInputItem>
      <TagsInputInput
        :placeholder="placeholder"
        :readonly="readonly"
        class="tag-draft"
        @paste.prevent="handlePaste"
        @keydown="handleKeydown"
        @blur="addDraft"
      />
      <TagsInputClear
        v-if="clearable && model.length && !locked"
        type="button"
        aria-label="清空标签"
        class="tag-delete"
      >
        <X :size="14" aria-hidden="true" />
      </TagsInputClear>
    </TagsInputRoot>
    <div v-if="showCount || copyable || feedback" class="tag-meta">
      <span v-if="feedback" role="status">{{ feedback }}</span>
      <span v-else-if="showCount">共 {{ model.length }} 项{{ maxTags !== undefined ? ` / ${maxTags}` : '' }}</span>
      <button
        v-if="copyable"
        type="button"
        :disabled="disabled || !model.length"
        class="tag-copy"
        @click="copyTags"
      >
        <Copy :size="12" aria-hidden="true" />
        复制全部
      </button>
    </div>
  </div>
</template>

<style scoped>
.tag-shell {
  box-sizing: border-box;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  min-height: var(--fd-control-height);
  padding: 2px 8px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font-size: var(--fd-font-size-sm, 13px);
}

.tag-shell:focus-within {
  border-color: var(--fd-primary);
  box-shadow: var(--fd-focus-ring);
}

[data-size='sm'] .tag-shell {
  min-height: var(--fd-control-height-sm);
  padding: 2px 6px;
}

.tag-item {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  height: 20px;
  overflow-wrap: anywhere;
  padding: 0 6px;
  border-radius: var(--fd-radius-sm);
  background: var(--fd-primary-soft);
  color: var(--fd-tag-text);
  font-size: 12px;
  line-height: 20px;
}

.tag-draft {
  flex: 1;
  width: 100px;
  min-width: 80px;
  height: 22px;
  line-height: 22px;
  padding: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--fd-text-primary);
  font: inherit;
}

.tag-delete,
.tag-copy {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: 0;
  background: transparent;
  color: inherit;
  cursor: pointer;
}

.tag-meta {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  margin-top: 6px;
  color: var(--fd-text-muted);
  font-size: 12px;
}

.tag-copy {
  margin-left: auto;
  color: var(--fd-primary);
}
</style>
