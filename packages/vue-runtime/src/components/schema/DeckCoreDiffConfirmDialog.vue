<template>
  <DeckCoreWindowModal
    :model-value="visible"
    :title="title"
    width="min(880px, 92vw)"
    height="min(640px, 84vh)"
    :min-width="480"
    :min-height="320"
    :close-on-click-modal="false"
    box-class="fd-form-diff-window"
    @update:model-value="handleVisibleChange"
  >
    <template #actions>
      <FdButton :disabled="confirmLoading" @click="emit('cancel')">取消</FdButton>
      <FdButton variant="primary" :loading="confirmLoading" :disabled="confirmLoading" @click="emit('confirm')">
        {{ confirmLabel }}
      </FdButton>
    </template>

    <div class="fd-form-diff">
      <div v-if="summary" class="fd-form-diff__summary fd-form-diff__summary--warning">
        {{ summary }}
      </div>
      <div v-else class="fd-form-diff__summary">
        本次将保存 <strong class="fd-form-diff__count">{{ changes.length }} 项改动</strong>，请确认后继续：
      </div>

      <div class="fd-form-diff__list">
        <div v-for="change in changes" :key="change.key" class="fd-form-diff__item">
          <div class="fd-form-diff__field-head">
            <span class="fd-form-diff__field">{{ change.label }}</span>
            <span v-if="change.rowDiff" class="fd-form-diff__row-stats">
              <span v-if="countByKind(change.rowDiff.items, 'added')" class="fd-form-diff__badge is-added">
                +{{ countByKind(change.rowDiff.items, 'added') }} 新增
              </span>
              <span v-if="countByKind(change.rowDiff.items, 'modified')" class="fd-form-diff__badge is-modified">
                ~{{ countByKind(change.rowDiff.items, 'modified') }} 修改
              </span>
              <span v-if="countByKind(change.rowDiff.items, 'removed')" class="fd-form-diff__badge is-removed">
                -{{ countByKind(change.rowDiff.items, 'removed') }} 移除
              </span>
              <span v-if="change.rowDiff.unchangedCount > 0" class="fd-form-diff__badge is-muted">
                其余 {{ change.rowDiff.unchangedCount }} 行未变更
              </span>
            </span>
          </div>

          <!-- 结构化明细行对比：只展开真正变更的行与字段 -->
          <div v-if="change.rowDiff && change.rowDiff.items.length > 0" class="fd-form-diff__rows">
            <div
              v-for="(rowItem, idx) in change.rowDiff.items"
              :key="`${rowItem.kind}:${rowItem.title}:${idx}`"
              class="fd-form-diff__row-card"
              :class="`is-${rowItem.kind}`"
            >
              <div class="fd-form-diff__row-header">
                <span class="fd-form-diff__row-tag" :class="`is-${rowItem.kind}`">
                  {{ rowItem.kind === 'added' ? '新增' : rowItem.kind === 'removed' ? '移除' : '修改' }}
                </span>
                <span class="fd-form-diff__row-title">{{ rowItem.title }}</span>
              </div>
              <div class="fd-form-diff__row-fields">
                <div
                  v-for="fieldDiff in rowItem.fields"
                  :key="fieldDiff.key"
                  class="fd-form-diff__row-field"
                >
                  <span class="fd-form-diff__row-field-label">{{ fieldDiff.label }}</span>
                  <div class="fd-form-diff__row-field-values">
                    <span class="fd-form-diff__chip is-old">{{ fieldDiff.oldText }}</span>
                    <span class="fd-form-diff__arrow-inline">→</span>
                    <span class="fd-form-diff__chip is-new">{{ fieldDiff.newText }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- 普通标量 / 文本字段并排对比 -->
          <div v-else class="fd-form-diff__values">
            <div class="fd-form-diff__value fd-form-diff__value--old">
              <span>{{ oldLabel }}</span>
              <pre>{{ change.oldText }}</pre>
            </div>
            <div class="fd-form-diff__arrow">→</div>
            <div class="fd-form-diff__value fd-form-diff__value--new">
              <span>{{ newLabel }}</span>
              <pre>{{ change.newText }}</pre>
            </div>
          </div>
        </div>
      </div>
    </div>
  </DeckCoreWindowModal>
</template>

<script setup lang="ts">
import { FdButton } from '../../ui'
import DeckCoreWindowModal from '../layout/DeckCoreWindowModal.vue'
import type { DiffRowItem, FormDiffChange } from '../../services/formDiffItems'

withDefaults(defineProps<{
  visible: boolean
  appendTo?: string | HTMLElement
  changes: FormDiffChange[]
  title?: string
  summary?: string
  oldLabel?: string
  newLabel?: string
  confirmLabel?: string
  confirmLoading?: boolean
}>(), {
  title: '确认保存改动',
  summary: '',
  oldLabel: '原值',
  newLabel: '新值',
  confirmLabel: '确认保存',
  confirmLoading: false
})

const emit = defineEmits<{
  'update:visible': [value: boolean]
  opened: []
  confirm: []
  cancel: []
}>()

function handleVisibleChange(val: boolean) {
  emit('update:visible', val)
  if (!val) {
    emit('cancel')
  }
}

function countByKind(items: DiffRowItem[], kind: DiffRowItem['kind']) {
  return items.filter((item) => item.kind === kind).length
}
</script>

<style scoped>
.fd-form-diff {
  display: flex;
  flex-direction: column;
  gap: 12px;
  height: 100%;
  min-height: 0;
  overflow-y: auto;
  padding: 14px 18px 18px;
  box-sizing: border-box;
}
.fd-form-diff__summary {
  flex: 0 0 auto;
  color: var(--fd-text-secondary, #46566c);
  font-size: 13px;
  line-height: 1.5;
}
.fd-form-diff__summary--warning {
  padding: 8px 12px;
  border: 1px solid color-mix(in srgb, var(--fd-warning, #b45309) 35%, var(--fd-border-default, #f6d5a8));
  border-radius: 6px;
  background: var(--fd-warning-soft, #fff9ef);
  color: var(--fd-warning-text, #8a5300);
}
.fd-form-diff__count {
  display: inline-block;
  padding: 0 6px;
  border-radius: 999px;
  background: var(--fd-primary-soft, rgba(15, 139, 123, 0.1));
  color: var(--accent-foreground, var(--fd-primary, #0b8579));
  font-weight: 600;
}
.fd-form-diff__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.fd-form-diff__item {
  padding: 12px 14px;
  border: 1px solid var(--fd-border-subtle, #e4e9f0);
  border-radius: 8px;
  background: var(--fd-bg-surface, #ffffff);
}
.fd-form-diff__field-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 10px;
}
.fd-form-diff__field {
  color: var(--fd-text-primary, #1f2d3d);
  font-size: 13px;
  font-weight: 600;
  line-height: 1.35;
}
.fd-form-diff__row-stats {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 6px;
}
.fd-form-diff__badge {
  display: inline-flex;
  align-items: center;
  padding: 1px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
}
.fd-form-diff__badge.is-added {
  background: var(--fd-success-soft, #ecfdf5);
  color: var(--fd-success-text, #15803d);
  border: 1px solid color-mix(in srgb, var(--fd-success, #15803d) 30%, var(--fd-border-subtle, #bbf7d0));
}
.fd-form-diff__badge.is-modified {
  background: var(--fd-info-soft, #eff6ff);
  color: var(--fd-info-text, #1d4ed8);
  border: 1px solid color-mix(in srgb, var(--fd-info, #0369a1) 30%, var(--fd-border-subtle, #bfdbfe));
}
.fd-form-diff__badge.is-removed {
  background: var(--fd-danger-soft, #fef2f2);
  color: var(--fd-danger-text, #b91c1c);
  border: 1px solid color-mix(in srgb, var(--fd-danger, #dc2626) 30%, var(--fd-border-subtle, #fecaca));
}
.fd-form-diff__badge.is-muted {
  background: var(--fd-bg-subtle, #f1f5f9);
  color: var(--fd-text-muted, #64748b);
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  font-weight: 500;
}
.fd-form-diff__rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.fd-form-diff__row-card {
  border: 1px solid var(--fd-border-subtle, #e2e8f0);
  border-left-width: 3px;
  border-radius: 6px;
  background: var(--fd-bg-subtle, #fafcff);
  padding: 8px 12px;
}
.fd-form-diff__row-card.is-added {
  border-left-color: var(--fd-success, #16a34a);
  background: color-mix(in srgb, var(--fd-success-soft, #dcfce7) 55%, var(--fd-bg-surface, #ffffff));
}
.fd-form-diff__row-card.is-modified {
  border-left-color: var(--fd-info, #2563eb);
  background: color-mix(in srgb, var(--fd-info-soft, #dbeafe) 55%, var(--fd-bg-surface, #ffffff));
}
.fd-form-diff__row-card.is-removed {
  border-left-color: var(--fd-danger, #dc2626);
  background: color-mix(in srgb, var(--fd-danger-soft, #fee2e2) 55%, var(--fd-bg-surface, #ffffff));
}
.fd-form-diff__row-header {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
}
.fd-form-diff__row-tag {
  flex: 0 0 auto;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
}
.fd-form-diff__row-tag.is-added {
  background: var(--fd-success-soft, #dcfce7);
  color: var(--fd-success-text, #166534);
}
.fd-form-diff__row-tag.is-modified {
  background: var(--fd-info-soft, #dbeafe);
  color: var(--fd-info-text, #1e40af);
}
.fd-form-diff__row-tag.is-removed {
  background: var(--fd-danger-soft, #fee2e2);
  color: var(--fd-danger-text, #991b1b);
}
.fd-form-diff__row-title {
  color: var(--fd-text-primary, #0f172a);
  font-size: 13px;
  font-weight: 600;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  word-break: break-all;
}
.fd-form-diff__row-fields {
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.fd-form-diff__row-field {
  display: grid;
  grid-template-columns: 110px minmax(0, 1fr);
  gap: 8px;
  align-items: baseline;
  font-size: 12px;
  line-height: 1.45;
}
.fd-form-diff__row-field-label {
  color: var(--fd-text-muted, #64748b);
  font-weight: 500;
  word-break: break-word;
}
.fd-form-diff__row-field-values {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  min-width: 0;
}
.fd-form-diff__chip {
  display: inline-block;
  max-width: 100%;
  padding: 1px 7px;
  border-radius: 4px;
  word-break: break-all;
  white-space: pre-wrap;
}
.fd-form-diff__chip.is-old {
  background: var(--fd-danger-soft, #fee2e2);
  color: var(--fd-danger-text, #991b1b);
  text-decoration: line-through;
}
.fd-form-diff__chip.is-new {
  background: var(--fd-success-soft, #dcfce7);
  color: var(--fd-success-text, #166534);
  font-weight: 500;
}
.fd-form-diff__arrow-inline {
  color: var(--fd-text-muted, #94a3b8);
  font-weight: 600;
}
.fd-form-diff__values {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 22px minmax(0, 1fr);
  gap: 8px;
  align-items: stretch;
}
.fd-form-diff__arrow {
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--fd-text-muted, #8a94a6);
  font-weight: 600;
}
.fd-form-diff__value {
  min-width: 0;
  padding: 8px 10px;
  border: 1px solid transparent;
  border-radius: 5px;
  background: var(--fd-bg-subtle, #f8fafc);
}
.fd-form-diff__value span {
  display: block;
  margin-bottom: 4px;
  color: var(--fd-text-muted, #7c899c);
  font-size: 11px;
  line-height: 1.3;
}
.fd-form-diff__value pre {
  max-height: 320px;
  margin: 0;
  overflow: auto;
  white-space: pre-wrap;
  word-break: break-word;
  font: inherit;
  font-size: 13px;
  line-height: 1.45;
  color: var(--fd-text-primary, #26354a);
}
.fd-form-diff__value--old {
  background: var(--fd-danger-soft, #fff6f6);
  border-color: color-mix(in srgb, var(--fd-danger, #dc2626) 26%, var(--fd-border-subtle, #f6dddd));
}
.fd-form-diff__value--new {
  background: var(--fd-success-soft, #f2fbf5);
  border-color: color-mix(in srgb, var(--fd-success, #15803d) 26%, var(--fd-border-subtle, #cde8d6));
}
</style>
