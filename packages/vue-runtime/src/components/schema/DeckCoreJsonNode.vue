<template>
  <div class="fd-json-node">
    <div
      v-if="isObjectLike"
      class="fd-json-node__line fd-json-node__line--toggle"
      @click="toggleCollapsed"
    >
      <button class="fd-json-node__toggle" type="button" @click.stop="toggleCollapsed">
        {{ collapsed ? '▶' : '▼' }}
      </button>
      <span v-if="name !== undefined" class="fd-json-node__key">{{ quotedName }}: </span>
      <span class="fd-json-node__mark">{{ openMark }}</span>
      <span v-if="collapsed" class="fd-json-node__ellipsis"> ... </span>
      <span v-if="collapsed" class="fd-json-node__mark">{{ closeMark }}</span>
      <span v-if="trailing" class="fd-json-node__comma">,</span>
    </div>
    <template v-if="isObjectLike && !collapsed">
      <div class="fd-json-node__children">
        <DeckCoreJsonNode
          v-for="(child, index) in children"
          :key="child.key"
          :name="child.key"
          :value="child.value"
          :trailing="index < children.length - 1"
        />
      </div>
      <div class="fd-json-node__line fd-json-node__line--close">
        <span class="fd-json-node__indent"></span>
        <span class="fd-json-node__mark">{{ closeMark }}</span>
        <span v-if="trailing" class="fd-json-node__comma">,</span>
      </div>
    </template>
    <div v-if="!isObjectLike" class="fd-json-node__line">
      <span class="fd-json-node__indent"></span>
      <span v-if="name !== undefined" class="fd-json-node__key">{{ quotedName }}: </span>
      <span :class="valueClass">{{ primitiveText }}</span>
      <span v-if="trailing" class="fd-json-node__comma">,</span>
    </div>
  </div>
</template>

<script setup lang="ts">
/* Recursive JSON display is intentionally read-only and bounds depth through the parent viewer. */
import { computed, ref } from 'vue'

defineOptions({ name: 'DeckCoreJsonNode' })

const props = withDefaults(defineProps<{
  name?: string | number
  value: unknown
  trailing?: boolean
}>(), {
  trailing: false
})

const collapsed = ref(false)
const isArrayValue = computed(() => Array.isArray(props.value))
const isObjectValue = computed(() => isRecord(props.value))
const isObjectLike = computed(() => isArrayValue.value || isObjectValue.value)
const openMark = computed(() => isArrayValue.value ? '[' : '{')
const closeMark = computed(() => isArrayValue.value ? ']' : '}')
const quotedName = computed(() => JSON.stringify(String(props.name)))
const children = computed(() => {
  if (Array.isArray(props.value)) {
    return props.value.map((value, index) => ({
      key: String(index),
      value
    }))
  }
  const record = props.value
  if (isRecord(record)) {
    return Object.keys(record).map((key) => ({
      key,
      value: record[key]
    }))
  }
  return []
})
const primitiveText = computed(() => {
  if (props.value === null) {
    return 'null'
  }
  if (typeof props.value === 'string') {
    return JSON.stringify(props.value)
  }
  return String(props.value)
})
const valueClass = computed(() => ({
  'fd-json-node__value': true,
  'fd-json-node__value--string': typeof props.value === 'string',
  'fd-json-node__value--number': typeof props.value === 'number',
  'fd-json-node__value--boolean': typeof props.value === 'boolean',
  'fd-json-node__value--null': props.value === null
}))

function toggleCollapsed() {
  collapsed.value = !collapsed.value
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}
</script>

<style scoped>
.fd-json-node {
  font-family: Menlo, Monaco, Consolas, "Liberation Mono", monospace;
  font-size: 12px;
  line-height: 1.7;
}

.fd-json-node__line {
  min-height: 22px;
  display: flex;
  align-items: flex-start;
  white-space: pre-wrap;
}

.fd-json-node__line:hover {
  background: #f5f7fb;
}

.fd-json-node__line--toggle {
  cursor: pointer;
}

.fd-json-node__toggle {
  width: 22px;
  height: 22px;
  flex: 0 0 22px;
  padding: 0;
  border: 0;
  color: #98a2b3;
  background: transparent;
  cursor: pointer;
  font-size: 11px;
  line-height: 22px;
}

.fd-json-node__indent {
  width: 22px;
  flex: 0 0 22px;
}

.fd-json-node__children {
  margin-left: 22px;
  padding-left: 12px;
  border-left: 1px dashed #d8dee8;
}

.fd-json-node__key {
  color: #26354a;
  font-weight: 600;
}

.fd-json-node__mark,
.fd-json-node__comma {
  color: #475467;
}

.fd-json-node__ellipsis {
  color: #98a2b3;
}

.fd-json-node__value--string {
  color: #0b7a1a;
}

.fd-json-node__value--number {
  color: #2437d6;
  font-weight: 650;
}

.fd-json-node__value--boolean {
  color: #7a2bd6;
  font-weight: 650;
}

.fd-json-node__value--null {
  color: #f35b04;
  font-weight: 650;
}
</style>
