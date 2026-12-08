<script setup lang="ts">
/** Audit timeline with per-event expansion and a shared changed-fields filter. */
import { computed, shallowRef } from 'vue'
import { ChevronDown, ChevronRight, History } from 'lucide-vue-next'
import { FdButton, FdTag } from '../../ui'
import {
  computeFieldDiffs,
  formatDiffValue,
  type AuditTimelineEntry,
  type FieldDiffItem
} from '../../services/auditDiff'

defineOptions({ name: 'FdAuditTimeline' })

const props = withDefaults(defineProps<{
  entries: AuditTimelineEntry[]
  fieldLabels?: Record<string, string>
  onlyChangedDefault?: boolean
  emptyText?: string
}>(), {
  onlyChangedDefault: true,
  emptyText: '暂无审计记录'
})

const onlyChanged = shallowRef(props.onlyChangedDefault)
const expanded = shallowRef(new Set<AuditTimelineEntry['id']>())
const diffLabels: Record<FieldDiffItem['kind'], string> = {
  added: '新增',
  removed: '移除',
  changed: '变更',
  unchanged: '未变'
}
const diffTones = {
  added: 'success',
  removed: 'danger',
  changed: 'warning',
  unchanged: 'default'
} as const

const rows = computed(() => props.entries.map((entry) => {
  // Only expanded events need structural comparison, keeping long feeds cheap.
  const isExpanded = expanded.value.has(entry.id)
  const diffs = isExpanded
    ? computeFieldDiffs(entry.before, entry.after, props.fieldLabels)
    : []
  return {
    entry,
    isExpanded,
    diffs: onlyChanged.value ? diffs.filter((diff) => diff.kind !== 'unchanged') : diffs
  }
}))

function toggleEntry(id: AuditTimelineEntry['id']): void {
  const next = new Set(expanded.value)
  if (next.has(id)) {
    next.delete(id)
  } else {
    next.add(id)
  }
  expanded.value = next
}
</script>

<template>
  <section class="fd-audit" aria-label="审计时间线">
    <div class="fd-audit__toolbar">
      <History :size="18" aria-hidden="true" />
      <strong>审计记录</strong>
      <label class="fd-audit__filter">
        <input v-model="onlyChanged" type="checkbox">
        仅看变更项
      </label>
    </div>
    <p v-if="!rows.length" class="fd-audit__empty">{{ emptyText }}</p>
    <ol v-else class="fd-audit__list">
      <li v-for="row in rows" :key="row.entry.id" class="fd-audit__entry">
        <div class="fd-audit__heading">
          <FdButton
            variant="ghost"
            size="sm"
            :aria-expanded="row.isExpanded"
            :aria-label="`${row.isExpanded ? '收起' : '展开'} ${row.entry.action} 字段差异`"
            @click="toggleEntry(row.entry.id)"
          >
            <component :is="row.isExpanded ? ChevronDown : ChevronRight" :size="16" />
            {{ row.entry.actor }}
          </FdButton>
          <FdTag :variant="row.entry.tone ?? 'default'">{{ row.entry.action }}</FdTag>
          <time :datetime="row.entry.timestamp">{{ row.entry.timestamp }}</time>
        </div>
        <p v-if="row.entry.summary" class="fd-audit__summary">{{ row.entry.summary }}</p>
        <div v-if="row.isExpanded" class="fd-audit__details">
          <p v-if="!row.diffs.length" class="fd-audit__empty">暂无符合条件的字段</p>
          <table v-else class="fd-audit__table">
            <caption class="fd-audit__caption">{{ row.entry.action }} · 字段差异</caption>
            <thead>
              <tr>
                <th scope="col">字段</th>
                <th scope="col">状态</th>
                <th scope="col">变更前</th>
                <th scope="col">变更后</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="diff in row.diffs" :key="diff.key" :data-kind="diff.kind">
                <th scope="row">{{ diff.label }}</th>
                <td>
                  <FdTag :variant="diffTones[diff.kind]">{{ diffLabels[diff.kind] }}</FdTag>
                </td>
                <td class="fd-audit__value">{{ formatDiffValue(diff.before) }}</td>
                <td class="fd-audit__value">{{ formatDiffValue(diff.after) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.fd-audit {
  color: var(--fd-text-primary, #1f2937);
  font-size: var(--fd-font-size-sm, 14px);
}

.fd-audit__toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 16px;
}

.fd-audit__filter {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
  color: var(--fd-text-secondary, #64748b);
  cursor: pointer;
}

.fd-audit__filter input {
  accent-color: var(--fd-primary, #2563eb);
}

.fd-audit__list {
  padding: 0 0 0 16px;
  margin: 0;
  list-style: none;
}

.fd-audit__entry {
  position: relative;
  padding: 0 0 24px 18px;
  border-left: 2px solid var(--fd-border-default, #dbe2ea);
}

.fd-audit__entry::before {
  position: absolute;
  top: 10px;
  left: -5px;
  width: 8px;
  height: 8px;
  background: var(--fd-primary, #2563eb);
  border-radius: 50%;
  content: '';
}

.fd-audit__heading {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.fd-audit__heading time {
  color: var(--fd-text-secondary, #64748b);
  font-size: var(--fd-font-size-xs, 12px);
}

.fd-audit__summary {
  margin: 8px 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.fd-audit__details {
  margin-top: 12px;
  overflow-x: auto;
}

.fd-audit__table {
  width: 100%;
  border-collapse: collapse;
  background: var(--fd-bg-surface, #ffffff);
}

.fd-audit__table th,
.fd-audit__table td {
  padding: 8px 12px;
  border: 1px solid var(--fd-border-default, #dbe2ea);
  text-align: left;
  vertical-align: top;
}

.fd-audit__caption {
  padding-bottom: 8px;
  text-align: left;
  color: var(--fd-text-secondary, #64748b);
}

.fd-audit__table [data-kind='added'] {
  background: var(--fd-success-soft, #ecfdf5);
}

.fd-audit__table [data-kind='removed'] {
  background: var(--fd-danger-soft, #fff1f2);
}

.fd-audit__table [data-kind='changed'] {
  background: var(--fd-warning-soft, #fffbeb);
}

.fd-audit__value {
  min-width: 120px;
  max-width: 360px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.fd-audit__empty {
  color: var(--fd-text-secondary, #64748b);
}
</style>
