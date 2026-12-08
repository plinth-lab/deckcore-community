<script setup lang="ts">
/** Present schema rows as cards or Kanban lanes; delegate record selection and actions to the host. */
import { computed } from 'vue'
import { ArrowUpRight, Inbox, LayoutGrid } from 'lucide-vue-next'
import { FdButton, FdTag } from '../../ui'
import { groupRowsForKanban } from '../../services/gridCommercialKit'

defineOptions({ name: 'FdMultiViewBoard' })

const props = withDefaults(defineProps<{
  mode: 'cards' | 'kanban'
  rows: Record<string, unknown>[]
  columns: Array<{ key: string; label: string }>
  titleKey?: string
  subtitleKey?: string
  groupByKey?: string
  orderedGroups?: string[]
  maxFieldsPerCard?: number
}>(), {
  maxFieldsPerCard: 5
})

const emit = defineEmits<{
  'select-row': [row: Record<string, unknown>]
  action: [payload: { action: 'open'; row: Record<string, unknown> }]
}>()

const headingKey = computed(() => props.titleKey ?? props.columns[0]?.key)
const fields = computed(() => {
  const limit = Number.isFinite(props.maxFieldsPerCard)
    ? Math.max(0, Math.floor(props.maxFieldsPerCard))
    : 5
  return props.columns.filter((column) =>
    column.key !== headingKey.value && column.key !== props.subtitleKey
  ).slice(0, limit)
})
const lanes = computed(() => props.mode === 'kanban'
  ? groupRowsForKanban(props.rows, props.groupByKey ?? '', props.orderedGroups)
  : [{ key: 'cards', label: '记录', rows: props.rows }]
)

function displayValue(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—'
  if (Array.isArray(value)) return value.map(displayValue).join('、')
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value)
    } catch {
      return '—'
    }
  }
  return String(value)
}

function cardTitle(row: Record<string, unknown>): string {
  return headingKey.value ? displayValue(row[headingKey.value]) : '未命名记录'
}
</script>

<template>
  <section
    class="fd-multi-view-board"
    :class="{ 'is-kanban': mode === 'kanban' }"
    :aria-label="mode === 'kanban' ? '看板视图' : '卡片视图'"
  >
    <div v-if="!rows.length && (mode === 'cards' || !lanes.length)" class="fd-board-empty" role="status">
      <Inbox :size="28" aria-hidden="true" />
      <p>暂无记录</p>
    </div>
    <div v-else class="fd-board-lanes">
      <section
        v-for="lane in lanes"
        :key="lane.key"
        class="fd-board-lane"
        :aria-label="lane.label"
      >
        <header v-if="mode === 'kanban'" class="fd-board-lane-heading">
          <LayoutGrid :size="16" aria-hidden="true" />
          <h3>{{ lane.label }}</h3>
          <FdTag size="sm" variant="info">{{ lane.rows.length }}</FdTag>
        </header>
        <div class="fd-board-cards" role="list">
          <article
            v-for="(row, rowIndex) in lane.rows"
            :key="rowIndex"
            class="fd-board-card"
            role="listitem"
          >
            <button
              class="fd-board-card-heading"
              type="button"
              :aria-label="`选择 ${cardTitle(row)}`"
              @click="emit('select-row', row)"
            >
              <span class="fd-board-card-title">{{ cardTitle(row) }}</span>
              <span v-if="subtitleKey" class="fd-board-card-subtitle">
                {{ displayValue(row[subtitleKey]) }}
              </span>
            </button>
            <dl v-if="fields.length" class="fd-board-fields">
              <div v-for="field in fields" :key="field.key" class="fd-board-field">
                <dt>{{ field.label }}</dt>
                <dd>{{ displayValue(row[field.key]) }}</dd>
              </div>
            </dl>
            <footer class="fd-board-card-footer">
              <FdButton
                variant="ghost"
                size="xs"
                :aria-label="`打开 ${cardTitle(row)}`"
                @click="emit('action', { action: 'open', row })"
              >
                查看详情
                <ArrowUpRight :size="14" aria-hidden="true" />
              </FdButton>
            </footer>
          </article>
        </div>
        <p v-if="!lane.rows.length" class="fd-board-empty-lane" role="status">暂无记录</p>
      </section>
    </div>
  </section>
</template>

<style scoped>
.fd-multi-view-board {
  color: var(--fd-text-primary, #1f2937);
  font-size: var(--fd-font-size-sm, 14px);
}

.fd-board-lanes {
  display: grid;
  gap: var(--fd-space-4, 16px);
  min-width: 0;
}

.fd-board-lane {
  min-width: 0;
}

.fd-board-cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr));
  gap: var(--fd-space-3, 12px);
}

.is-kanban .fd-board-lanes {
  grid-auto-flow: column;
  grid-auto-columns: minmax(260px, 320px);
  align-items: start;
  overflow-x: auto;
  padding-bottom: var(--fd-space-3, 12px);
}

.is-kanban .fd-board-lane {
  padding: var(--fd-space-3, 12px);
  background: var(--fd-bg-subtle, #f3f4f6);
  border-radius: var(--fd-radius-lg, 12px);
}

.is-kanban .fd-board-cards {
  grid-template-columns: minmax(0, 1fr);
}

.fd-board-lane-heading {
  display: flex;
  align-items: center;
  gap: var(--fd-space-2, 8px);
  margin-bottom: var(--fd-space-3, 12px);
}

.fd-board-lane-heading h3 {
  flex: 1;
  margin: 0;
  font-size: inherit;
  overflow-wrap: anywhere;
}

.fd-board-card {
  min-width: 0;
  padding: var(--fd-space-4, 16px);
  background: var(--fd-bg-surface, #fff);
  border: 1px solid var(--fd-border-default, #e5e7eb);
  border-radius: var(--fd-radius-md, 8px);
}

.fd-board-card-heading {
  display: flex;
  flex-direction: column;
  gap: var(--fd-space-1, 4px);
  width: 100%;
  padding: 0;
  color: inherit;
  font: inherit;
  text-align: start;
  background: transparent;
  border: 0;
  border-radius: var(--fd-radius-sm, 4px);
  cursor: pointer;
}

.fd-board-card-heading:focus-visible {
  outline: 2px solid var(--fd-primary, #2563eb);
  outline-offset: 4px;
}

.fd-board-card-title {
  font-weight: 600;
  overflow-wrap: anywhere;
}

.fd-board-card-subtitle {
  color: var(--fd-text-secondary, #6b7280);
  overflow-wrap: anywhere;
}

.fd-board-fields {
  display: grid;
  gap: var(--fd-space-2, 8px);
  margin: var(--fd-space-4, 16px) 0 0;
}

.fd-board-field {
  display: grid;
  grid-template-columns: minmax(64px, 1fr) minmax(0, 2fr);
  gap: var(--fd-space-2, 8px);
}

.fd-board-field dt {
  color: var(--fd-text-secondary, #6b7280);
  overflow-wrap: anywhere;
}

.fd-board-field dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.fd-board-card-footer {
  display: flex;
  justify-content: flex-end;
  margin-top: var(--fd-space-3, 12px);
}

.fd-board-empty,
.fd-board-empty-lane {
  padding: var(--fd-space-6, 24px);
  color: var(--fd-text-secondary, #6b7280);
  text-align: center;
}

.fd-board-empty {
  display: grid;
  justify-items: center;
}

@media (max-width: 480px) {
  .is-kanban .fd-board-lanes {
    grid-auto-columns: minmax(240px, 85vw);
  }
}
</style>
