<template>
  <small v-if="note" class="fd-form-label__note">
    <template v-for="(segment, index) in segments" :key="index">
      <button
        v-if="segment.action"
        type="button"
        class="fd-form-label__note-action"
        :data-fd-note-action="segment.action.type"
        @click.stop.prevent="emitAction(segment.action)"
      >{{ segment.text }}</button>
      <span v-else>{{ segment.text }}</span>
    </template>
  </small>
</template>

<script setup lang="ts">
import { computed } from 'vue'

export type FieldNoteAction = {
  type: 'tab' | 'form'
  tabId: string
  formKey?: string
  title?: string
  rowKey?: string
  rowKeyField?: string
  fields?: string[]
}

type FieldNoteSegment = { text: string; action?: FieldNoteAction }

const props = defineProps<{ note: string }>()
const emit = defineEmits<{
  'open-schema-tab': [action: FieldNoteAction]
  'open-schema-form-tab': [action: FieldNoteAction]
}>()

const segments = computed<FieldNoteSegment[]>(() => {
  if (!props.note) return []
  const result: FieldNoteSegment[] = []
  const pattern = /\[\[flowdesk:\/\/(tab|form)\?([^|\]]+)\|([^\]]+)\]\]/g
  let cursor = 0
  let match: RegExpExecArray | null
  while ((match = pattern.exec(props.note)) !== null) {
    if (match.index > cursor) result.push({ text: props.note.slice(cursor, match.index) })
    const action = parseAction(match[1], match[2])
    result.push(action ? { text: match[3], action } : { text: match[0] })
    cursor = match.index + match[0].length
  }
  if (cursor < props.note.length) result.push({ text: props.note.slice(cursor) })
  return result
})

function parseAction(type: string, query: string): FieldNoteAction | null {
  const params = query.replace(/&amp;/g, '&').split('&').reduce<Record<string, string>>((result, part) => {
    const [rawKey, ...rawValue] = part.split('=')
    const key = decodeURIComponent(String(rawKey || '').trim())
    if (key) result[key] = decodeURIComponent(rawValue.join('='))
    return result
  }, {})
  const tabId = String(params.tab || params.tabId || '')
  if (!tabId) return null
  return {
    type: type === 'form' ? 'form' : 'tab',
    tabId,
    formKey: String(params.form || params.formKey || ''),
    title: String(params.title || ''),
    rowKey: String(params.rowKey || ''),
    rowKeyField: String(params.rowKeyField || ''),
    fields: String(params.fields || '').split(',').map(item => item.trim()).filter(Boolean)
  }
}

function emitAction(action: FieldNoteAction) {
  if (action.type === 'tab') emit('open-schema-tab', action)
  else emit('open-schema-form-tab', action)
}
</script>
