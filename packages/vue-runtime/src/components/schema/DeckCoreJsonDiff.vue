<template>
  <div class="fd-json-diff">
    <div class="fd-json-diff__toolbar">
      <span class="fd-json-diff__legend"><i class="is-removed"></i>删除/旧值</span>
      <span class="fd-json-diff__legend"><i class="is-added"></i>新增/新值</span>
      <div class="fd-json-diff__actions">
        <button type="button" @click="copyText(beforeText, '操作前数据已复制')">复制操作前</button>
        <button type="button" @click="copyText(afterText, '操作后数据已复制')">复制操作后</button>
      </div>
    </div>
    <div class="fd-json-diff__panes">
      <section class="fd-json-diff__pane is-before">
        <header>操作前数据</header>
        <pre><code><span v-for="line in beforeLines" :key="line.key" :class="line.className"><b>{{ line.number }}</b>{{ line.text }}</span></code></pre>
      </section>
      <section class="fd-json-diff__pane is-after">
        <header>操作后数据</header>
        <pre><code><span v-for="line in afterLines" :key="line.key" :class="line.className"><b>{{ line.number }}</b>{{ line.text }}</span></code></pre>
      </section>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { flowDeskMessage, flowDeskToast } from '../../services/flowDeskAlert'

defineOptions({ name: 'DeckCoreJsonDiff' })

const props = defineProps<{ before: unknown; after: unknown }>()

const beforeText = computed(() => formatValue(props.before))
const afterText = computed(() => formatValue(props.after))
const beforeRawLines = computed(() => beforeText.value.split('\n'))
const afterRawLines = computed(() => afterText.value.split('\n'))

const beforeLines = computed(() => buildLines(beforeRawLines.value, afterRawLines.value, 'before'))
const afterLines = computed(() => buildLines(afterRawLines.value, beforeRawLines.value, 'after'))

function buildLines(lines: string[], otherLines: string[], side: 'before' | 'after') {
  const max = Math.max(lines.length, otherLines.length)
  return lines.map((text, index) => {
    const other = otherLines[index]
    const changed = other !== text
    return {
      key: `${side}-${index}-${text}`,
      number: String(index + 1).padStart(3, ' '),
      text: `${changed ? (side === 'before' ? '- ' : '+ ') : '  '}${text}`,
      className: changed ? (side === 'before' ? 'is-removed' : 'is-added') : ''
    }
  }).concat(lines.length < max ? Array.from({ length: max - lines.length }, (_, offset) => ({
    key: `${side}-empty-${lines.length + offset}`,
    number: '',
    text: '',
    className: side === 'before' ? 'is-removed is-empty' : 'is-added is-empty'
  })) : [])
}

function formatValue(value: unknown): string {
  if (value === undefined || value === null || value === '') return ''
  if (typeof value === 'string') {
    try { return JSON.stringify(JSON.parse(value), null, 2) } catch { return value }
  }
  try { return JSON.stringify(value, null, 2) || '' } catch { return String(value) }
}

async function copyText(text: string, message: string) {
  try {
    await navigator.clipboard.writeText(text)
    flowDeskToast.success(message)
  } catch {
    flowDeskMessage.error('复制失败')
  }
}
</script>

<style scoped>
.fd-json-diff { display: flex; flex-direction: column; min-height: 0; height: 100%; background: #f7f9fc; }
.fd-json-diff__toolbar { display: flex; align-items: center; gap: 14px; padding: 10px 14px; border-bottom: 1px solid #dfe5ee; background: #fff; flex: 0 0 auto; }
.fd-json-diff__legend { color: #617086; font-size: 12px; }
.fd-json-diff__legend i { display: inline-block; width: 10px; height: 10px; margin-right: 4px; border-radius: 2px; vertical-align: -1px; }
.fd-json-diff__legend .is-removed { background: #fde2e2; border: 1px solid #f5a6a6; }
.fd-json-diff__legend .is-added { background: #dff5e8; border: 1px solid #9bd6b0; }
.fd-json-diff__actions { display: flex; gap: 6px; margin-left: auto; }
.fd-json-diff button { padding: 5px 9px; border: 1px solid #cfd7e3; border-radius: 4px; color: #315a91; background: #fff; cursor: pointer; font-size: 12px; }
.fd-json-diff button:hover { border-color: #4d87cf; background: #f1f6fd; }
.fd-json-diff__panes { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 1px; min-height: 0; flex: 1 1 auto; background: #dfe5ee; overflow: hidden; }
.fd-json-diff__pane { min-width: 0; min-height: 0; display: flex; flex-direction: column; background: #fff; }
.fd-json-diff__pane header { padding: 8px 12px; color: #35445a; background: #f2f5f9; border-bottom: 1px solid #dfe5ee; font-size: 13px; font-weight: 600; flex: 0 0 auto; }
.fd-json-diff__pane pre { min-height: 0; flex: 1 1 auto; margin: 0; overflow: auto; font: 12px/1.6 ui-monospace, SFMono-Regular, Consolas, monospace; tab-size: 2; }
.fd-json-diff__pane code { display: block; min-width: max-content; }
.fd-json-diff__pane code span { display: block; min-height: 19px; padding-right: 12px; white-space: pre; color: #334155; }
.fd-json-diff__pane code b { display: inline-block; width: 38px; margin-right: 8px; padding-left: 8px; color: #94a3b8; font-weight: 400; user-select: none; }
.fd-json-diff__pane code span.is-removed { color: #9b3030; background: #fff0f0; }
.fd-json-diff__pane code span.is-added { color: #17653d; background: #ecfaf1; }
.fd-json-diff__pane code span.is-empty { background: #fff8f8; }
@media (max-width: 720px) { .fd-json-diff__panes { grid-template-columns: 1fr; overflow: auto; } .fd-json-diff__pane { min-height: 260px; } .fd-json-diff__toolbar { flex-wrap: wrap; } .fd-json-diff__actions { margin-left: 0; width: 100%; } }
</style>
