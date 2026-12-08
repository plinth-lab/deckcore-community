<script setup lang="ts">
/** Recursive filter editor. Each edit replaces its branch instead of mutating parent data. */
import { computed } from 'vue'
import FdSelect from './FdSelect.vue'
import FdInput from './FdInput.vue'
import FdButton from './FdButton.vue'
import FdTag from './FdTag.vue'
import {
  createFilterGroup,
  createFilterRule,
  countActiveFilterRules,
  operatorsForFieldType,
  operatorNeedsValue,
  type FdFilterCondition,
  type FdFilterFieldDef,
  type FdFilterGroup,
  type FdFilterNode,
  type FdFilterOperator
} from './lib/filterBuilder'

defineOptions({ name: 'FdFilterBuilder' })

const model = defineModel<FdFilterGroup>({ default: () => createFilterGroup('and', []) })
const {
  fields,
  maxDepth = 3,
  disabled = false,
  compact = false,
  depth = 0
} = defineProps<{
  fields: readonly FdFilterFieldDef[]
  maxDepth?: number
  disabled?: boolean
  compact?: boolean
  depth?: number
}>()

const emit = defineEmits<{
  change: [group: FdFilterGroup]
}>()

const labels: Record<FdFilterOperator, string> = {
  eq: '等于',
  neq: '不等于',
  contains: '包含',
  not_contains: '不包含',
  starts_with: '开头是',
  gt: '大于',
  gte: '大于等于',
  lt: '小于',
  lte: '小于等于',
  in: '属于',
  is_empty: '为空',
  not_empty: '不为空'
}
const logicOptions = [{ value: 'and', label: 'AND · 且' }, { value: 'or', label: 'OR · 或' }]
const fieldOptions = computed(() => fields.map((field) => ({ value: field.key, label: field.label })))
const activeCount = computed(() => countActiveFilterRules(model.value))

function fieldFor(rule: FdFilterCondition) {
  return fields.find((field) => field.key === rule.field)
}

function operatorOptions(rule: FdFilterCondition) {
  return operatorsForFieldType(fieldFor(rule)?.type ?? 'text').map((value) => ({
    value,
    label: labels[value]
  }))
}

function commit(group: FdFilterGroup) {
  if (disabled) return
  // Retain unfinished editor rows; normalization belongs at the submission boundary.
  const next = createFilterGroup(group.logic, group.children)
  next.id = group.id
  model.value = next
  emit('change', next)
}

function replaceNode(id: string, next: FdFilterNode) {
  commit({
    ...model.value,
    children: model.value.children.map((child) => child.id === id ? next : child)
  })
}

function removeNode(id: string) {
  commit({ ...model.value, children: model.value.children.filter((child) => child.id !== id) })
}

function addRule() {
  if (fields.length === 0) return
  commit({ ...model.value, children: [...model.value.children, createFilterRule(fields[0]!)] })
}

function addGroup() {
  // Bound recursion at the editor boundary, including programmatic click handlers.
  if (depth >= Math.max(0, maxDepth)) return
  commit({ ...model.value, children: [...model.value.children, createFilterGroup()] })
}

function changeField(rule: FdFilterCondition, key: string | number | null | undefined) {
  const field = fields.find((candidate) => candidate.key === key)
  if (!field) return
  replaceNode(rule.id, {
    ...rule,
    field: field.key,
    operator: operatorsForFieldType(field.type)[0]!,
    value: ''
  })
}

function changeOperator(rule: FdFilterCondition, value: string | number | null | undefined) {
  const operator = value as FdFilterOperator
  if (!operatorsForFieldType(fieldFor(rule)?.type ?? 'text').includes(operator)) return
  replaceNode(rule.id, {
    ...rule,
    operator,
    value: operator === 'in' ? [] : ''
  })
}

function inputValue(rule: FdFilterCondition): string | number {
  if (Array.isArray(rule.value)) return rule.value.join(', ')
  return typeof rule.value === 'string' || typeof rule.value === 'number' ? rule.value : ''
}

function changeValue(rule: FdFilterCondition, input: string | number | null | undefined) {
  const type = fieldFor(rule)?.type
  const raw = input ?? ''
  let value: unknown = raw
  if (rule.operator === 'in') {
    const values = String(raw).split(',').map((part) => part.trim()).filter(Boolean)
    value = values.map((part) => {
      const option = fieldFor(rule)?.options?.find((item) => String(item.value) === part)
      return option?.value ?? (type === 'number' ? Number(part) : part)
    })
  } else if (type === 'number' && raw !== '') {
    value = Number(raw)
  }
  replaceNode(rule.id, { ...rule, value })
}
</script>

<template>
  <section
    class="fd-ui-filter-builder rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-default)] text-[var(--fd-text-primary)] font-sans"
    :class="[
      compact ? 'p-2.5' : 'p-3.5',
      depth > 0 ? 'fd-ui-filter-builder--nested bg-[var(--fd-bg-subtle)]' : 'bg-[var(--fd-bg-surface)]'
    ]"
    :aria-label="`筛选条件组 ${depth + 1}`"
  >
    <div class="fd-ui-filter-builder__header">
      <div class="flex flex-wrap items-center gap-2">
        <FdSelect
          :model-value="model.logic"
          :options="logicOptions"
          :disabled="disabled"
          aria-label="条件关系"
          class="w-28"
          :size="compact ? 'sm' : 'md'"
          @update:model-value="commit({ ...model, logic: $event === 'or' ? 'or' : 'and' })"
        />
        <FdTag size="sm">{{ activeCount }} 条有效条件</FdTag>
      </div>
      <div class="fd-ui-filter-builder__header-actions">
        <slot name="group-actions" />
      </div>
    </div>

    <div class="flex flex-col gap-2">
      <template v-for="node in model.children" :key="node.id">
        <FdFilterBuilder
          v-if="node.kind === 'group'"
          :model-value="node"
          :fields="fields"
          :max-depth="maxDepth"
          :depth="depth + 1"
          :disabled="disabled"
          :compact="compact"
          @update:model-value="replaceNode(node.id, $event)"
        >
          <template #group-actions>
            <FdButton
              variant="ghost"
              size="sm"
              :disabled="disabled"
              aria-label="删除条件组"
              @click="removeNode(node.id)"
            >
              删除组
            </FdButton>
          </template>
        </FdFilterBuilder>

        <div v-else class="fd-ui-filter-builder__rule">
          <FdSelect
            :model-value="node.field"
            :options="fieldOptions"
            :disabled="disabled"
            aria-label="筛选字段"
            :size="compact ? 'sm' : 'md'"
            @update:model-value="changeField(node, $event)"
          />
          <FdSelect
            :model-value="node.operator"
            :options="operatorOptions(node)"
            :disabled="disabled"
            aria-label="比较方式"
            :size="compact ? 'sm' : 'md'"
            @update:model-value="changeOperator(node, $event)"
          />
          <div class="fd-ui-filter-builder__value">
            <template v-if="operatorNeedsValue(node.operator)">
              <FdSelect
                v-if="fieldFor(node)?.type === 'select' && node.operator !== 'in'"
                :model-value="inputValue(node)"
                :options="fieldFor(node)?.options ?? []"
                :disabled="disabled"
                aria-label="筛选值"
                :size="compact ? 'sm' : 'md'"
                @update:model-value="changeValue(node, $event)"
              />
              <FdInput
                v-else
                :model-value="inputValue(node)"
                :type="node.operator === 'in' ? 'text' : fieldFor(node)?.type === 'date' ? 'date' : fieldFor(node)?.type === 'number' ? 'number' : 'text'"
                :placeholder="node.operator === 'in' ? '多个值用逗号分隔' : '输入筛选值'"
                :disabled="disabled"
                :size="compact ? 'sm' : 'md'"
                aria-label="筛选值"
                @update:model-value="changeValue(node, $event)"
              />
            </template>
            <span v-else class="fd-ui-filter-builder__no-value">无需填写筛选值</span>
          </div>
          <FdButton
            variant="ghost"
            size="sm"
            :disabled="disabled"
            aria-label="删除条件"
            class="fd-ui-filter-builder__remove"
            @click="removeNode(node.id)"
          >
            删除
          </FdButton>
        </div>
      </template>
    </div>

    <div class="fd-ui-filter-builder__footer">
      <FdButton
        variant="default"
        size="sm"
        :disabled="disabled || fields.length === 0"
        @click="addRule"
      >
        + 添加条件
      </FdButton>
      <FdButton
        v-if="depth < maxDepth"
        variant="default"
        size="sm"
        :disabled="disabled"
        @click="addGroup"
      >
        + 添加条件组
      </FdButton>
    </div>
  </section>
</template>

<style scoped>
.fd-ui-filter-builder--nested {
  border-left: 3px solid var(--fd-primary);
}

.fd-ui-filter-builder__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 10px;
}

.fd-ui-filter-builder__header-actions {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
}

.fd-ui-filter-builder__rule {
  display: grid;
  grid-template-columns: minmax(136px, 1.05fr) 128px minmax(180px, 1.75fr) 56px;
  align-items: center;
  gap: 8px;
}

.fd-ui-filter-builder__value {
  min-width: 0;
}

.fd-ui-filter-builder__no-value {
  display: inline-block;
  font-size: 13px;
  color: var(--fd-text-muted);
}

.fd-ui-filter-builder__remove {
  justify-self: end;
}

.fd-ui-filter-builder__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px dashed var(--fd-border-subtle);
}

@media (max-width: 720px) {
  .fd-ui-filter-builder__rule {
    grid-template-columns: minmax(0, 1fr);
  }

  .fd-ui-filter-builder__remove {
    justify-self: start;
  }
}
</style>
