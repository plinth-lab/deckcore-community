<script setup lang="ts">
/** 五字段 Cron 编辑器；内联和浮层共用同一编辑区，原始表达式始终是唯一数据源。 */
import { computed, shallowRef } from 'vue'
import FdPopover from './FdPopover.vue'
import FdInput from './FdInput.vue'
import FdButton from './FdButton.vue'
import FdTag from './FdTag.vue'
import FdTabs from './FdTabs.vue'
import { CRON_QUICK_PRESETS, parseCrontab } from './lib/crontab'

defineOptions({ name: 'FdCronInput' })

const model = defineModel<string>({ default: '0 * * * *' })
const props = withDefaults(defineProps<{
  placeholder?: string
  disabled?: boolean
  readonly?: boolean
  previewCount?: number
  offsetMinutes?: number
  inline?: boolean
}>(), {
  placeholder: '分 时 日 月 星期',
  previewCount: 5,
  offsetMinutes: 480,
  inline: false
})
const emit = defineEmits<{
  change: [expression: string]
}>()
const open = shallowRef(false)
const activeField = shallowRef<string | number>('0')
const fieldDefs = [
  { value: '0', label: '分', min: 0, max: 59 },
  { value: '1', label: '时', min: 0, max: 23 },
  { value: '2', label: '日', min: 1, max: 31 },
  { value: '3', label: '月', min: 1, max: 12 },
  { value: '4', label: '星期', min: 0, max: 6 }
]
const result = computed(() => parseCrontab(model.value, {
  count: props.previewCount,
  offsetMinutes: props.offsetMinutes
}))
const locked = computed(() => props.disabled || props.readonly)
const selectedField = computed(() => fieldDefs[Number(activeField.value)] ?? fieldDefs[0])
const tokens = computed(() => {
  const normalized = result.value.normalized.split(/\s+/)
  return normalized.length === 5 ? normalized : ['0', '*', '*', '*', '*']
})
const token = computed(() => tokens.value[Number(activeField.value)])
const mode = computed(() => {
  if (token.value === '*') return 'every'
  if (token.value.includes('/')) return 'step'
  if (token.value.includes('-')) return 'range'
  return 'values'
})
const choices = computed(() => Array.from(
  { length: selectedField.value.max - selectedField.value.min + 1 },
  (_, index) => index + selectedField.value.min
))
const selectedValues = computed(() => new Set(token.value.split(',').map(Number)))
const step = computed(() => Number(token.value.split('/')[1]) || 1)
const rangeStart = computed(() => Number(token.value.split('-')[0]) || selectedField.value.min)
const rangeEnd = computed(() => Number(token.value.split('-')[1]) || selectedField.value.max)

function updateExpression(expression: string | number | undefined) {
  if (locked.value) return
  model.value = String(expression ?? '')
  emit('change', model.value)
}

function updateField(value: string) {
  const next = [...tokens.value]
  next[Number(activeField.value)] = value
  updateExpression(next.join(' '))
}

function updateMode(event: Event) {
  const next = (event.target as HTMLSelectElement).value
  if (next === 'every') updateField('*')
  if (next === 'step') updateField('*/1')
  if (next === 'values') updateField(String(selectedField.value.min))
  if (next === 'range') updateField(`${selectedField.value.min}-${selectedField.value.max}`)
}

function updateNumber(event: Event, part: 'step' | 'start' | 'end') {
  const raw = Number((event.target as HTMLInputElement).value)
  const field = selectedField.value
  const number = Math.max(part === 'step' ? 1 : field.min, Math.min(field.max, Math.trunc(raw)))
  if (!Number.isFinite(number)) return
  if (part === 'step') updateField(`*/${number}`)
  if (part === 'start') updateField(`${number}-${Math.max(number, rangeEnd.value)}`)
  if (part === 'end') updateField(`${Math.min(rangeStart.value, number)}-${number}`)
}

function toggleValue(value: number) {
  const next = new Set(selectedValues.value)
  if (next.has(value)) next.delete(value)
  else next.add(value)
  // 空多选退回通配符，保证可视编辑不会生成缺失字段。
  updateField(next.size ? [...next].sort((a, b) => a - b).join(',') : '*')
}
</script>

<template>
  <div class="fd-ui-cron-input">
    <div class="cron-input-row">
      <FdInput
        :model-value="model"
        :placeholder="placeholder"
        :disabled="disabled"
        :readonly="readonly"
        :invalid="!result.valid"
        aria-label="Cron 表达式"
        @update:model-value="updateExpression"
      />
    </div>
    <component
      :is="inline ? 'div' : FdPopover"
      v-bind="inline ? {} : { open, width: 'min(520px, calc(100vw - 32px))', disabled: locked, align: 'start' }"
      @update:open="open = $event"
    >
      <template v-if="!inline" #trigger>
        <FdButton
          :disabled="locked"
          class="cron-trigger"
        >
          可视化编辑
        </FdButton>
      </template>
      <div class="cron-builder" :aria-disabled="locked">
        <div class="cron-presets" aria-label="Cron 快捷选项">
          <FdButton
            v-for="preset in CRON_QUICK_PRESETS"
            :key="preset.expression"
            size="xs"
            :variant="model === preset.expression ? 'secondary' : 'ghost'"
            :disabled="locked"
            @click="updateExpression(preset.expression)"
          >
            {{ preset.label }}
          </FdButton>
        </div>
        <FdTabs v-model="activeField" :items="fieldDefs" size="sm" />
        <fieldset :disabled="locked" class="cron-fieldset">
          <legend>{{ selectedField.label }}规则</legend>
          <select
            :value="mode"
            aria-label="字段规则"
            class="cron-control"
            @change="updateMode"
          >
            <option value="every">每{{ selectedField.label }}</option>
            <option value="step">每隔 N</option>
            <option value="values">指定值</option>
            <option value="range">区间</option>
          </select>
          <label v-if="mode === 'step'" class="cron-number-row">
            每隔
            <input
              :value="step"
              type="number"
              min="1"
              :max="selectedField.max"
              aria-label="间隔"
              class="cron-control"
              @change="updateNumber($event, 'step')"
            />
            {{ selectedField.label }}
          </label>
          <div v-if="mode === 'values'" class="cron-values">
            <button
              v-for="value in choices"
              :key="value"
              type="button"
              :aria-pressed="selectedValues.has(value)"
              class="cron-value"
              @click="toggleValue(value)"
            >
              {{ Number(activeField) === 4 ? ['日', '一', '二', '三', '四', '五', '六'][value] : value }}
            </button>
          </div>
          <div v-if="mode === 'range'" class="cron-number-row">
            <input
              :value="rangeStart"
              type="number"
              :min="selectedField.min"
              :max="selectedField.max"
              aria-label="区间起点"
              class="cron-control"
              @change="updateNumber($event, 'start')"
            />
            至
            <input
              :value="rangeEnd"
              type="number"
              :min="selectedField.min"
              :max="selectedField.max"
              aria-label="区间终点"
              class="cron-control"
              @change="updateNumber($event, 'end')"
            />
          </div>
        </fieldset>
        <div class="cron-preview" aria-live="polite">
          <FdTag :tone="result.valid ? 'success' : 'danger'" size="sm">
            {{ result.valid ? '有效表达式' : '表达式无效' }}
          </FdTag>
          <p v-if="result.valid">{{ result.summary }}</p>
          <p v-else role="alert">{{ result.error }}</p>
          <ol v-if="result.nextRuns.length" aria-label="接下来触发时间">
            <li v-for="run in result.nextRuns.slice(0, 5)" :key="run.timestampMs">
              <time>{{ run.formatted }}</time>
              <span>{{ run.weekday }} · {{ run.relative }}</span>
            </li>
          </ol>
          <p v-else-if="result.valid">无固定触发时间或未来五年内没有匹配日期</p>
        </div>
      </div>
    </component>
    <p v-if="!inline" class="cron-summary" :role="result.valid ? 'status' : 'alert'">
      {{ result.valid ? result.summary : result.error }}
    </p>
  </div>
</template>

<style scoped>
.cron-input-row {
  display: flex;
  gap: 6px;
}

.cron-trigger {
  margin-top: 6px;
}

.cron-builder {
  min-width: 0;
  color: var(--fd-text-primary);
  font-size: 12px;
}

.cron-presets,
.cron-values {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin: 10px 0;
}

.cron-fieldset {
  margin: 12px 0;
  padding: 10px;
  border: 1px solid var(--fd-border-subtle);
  border-radius: var(--fd-radius-md);
}

.cron-control {
  min-width: 60px;
  max-width: 140px;
  padding: 5px 8px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
}

.cron-number-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
}

.cron-value {
  min-width: 28px;
  padding: 5px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-surface);
  color: var(--fd-text-secondary);
  cursor: pointer;
}

.cron-value[aria-pressed='true'] {
  border-color: var(--fd-primary);
  background: var(--fd-primary-soft);
  color: var(--fd-primary);
}

.cron-preview ol {
  display: grid;
  gap: 7px;
  padding-left: 22px;
  font-variant-numeric: tabular-nums;
}

.cron-preview li span {
  margin-left: 8px;
  color: var(--fd-text-muted);
}

.cron-summary {
  margin: 6px 0 0;
  color: var(--fd-text-secondary);
  font-size: 12px;
}

[role='alert'] {
  color: var(--fd-danger-text);
}
</style>
