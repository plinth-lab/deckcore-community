<template>
  <div class="fd-structured-rows__cards" data-fd-structured-scroll>
    <div v-if="rows.length === 0" class="fd-structured-rows__empty fd-structured-rows__empty--cards">
      暂无配置
    </div>
    <article
      v-for="(row, rowIndex) in rows"
      :key="rowIndex"
      class="fd-structured-rows__card"
      :data-fd-structured-row="rowIndex"
      :class="{ 'fd-structured-rows__card--drag-over': drag.overKey === actions.dragKey(field, rowIndex) }"
      :draggable="!actions.isFixed(field)"
      @dragstart="actions.startDrag(field, rowIndex, $event)"
      @dragover.prevent="drag.overKey = actions.dragKey(field, rowIndex)"
      @dragleave="actions.clearDragOver(field, rowIndex)"
      @drop.prevent="actions.drop(field, rowIndex)"
      @dragend="actions.clearDrag()"
    >
      <header class="fd-structured-rows__card-header">
        <button
          v-if="!actions.isFixed(field)"
          type="button"
          class="fd-structured-rows__drag-handle"
          :disabled="field.disabled || field.readonly"
          aria-label="拖拽排序"
        >
          ⋮⋮
        </button>
        <div class="fd-structured-rows__card-title">
          <strong>{{ actions.title(field, row, rowIndex) }}</strong>
          <span>{{ actions.summary(field, row) }}</span>
        </div>
        <FdButton
          v-if="!actions.isFixed(field)"
          variant="ghost"
          size="icon"
          :disabled="field.disabled || field.readonly"
          :data-fd-structured-delete-row="rowIndex"
          aria-label="删除行"
          @click="actions.remove(field, rowIndex)"
        >
          <Trash2 :size="13" />
        </FdButton>
      </header>
      <div class="fd-structured-rows__card-body">
        <div
          v-for="rowField in actions.visibleFields(field, row)"
          :key="rowField.key"
          class="fd-structured-rows__card-field"
          :class="{
            'fd-structured-rows__field--error': Boolean(actions.fieldError(field, rowIndex, rowField)),
            'fd-structured-rows__field--auto-height': actions.fieldAutoHeight(rowField)
          }"
          :style="actions.fieldStyle(rowField)"
        >
          <span class="fd-structured-rows__card-label">{{ rowField.label }}</span>
          <small v-if="actions.fieldError(field, rowIndex, rowField)" class="fd-structured-rows__field-error">
            {{ actions.fieldError(field, rowIndex, rowField) }}
          </small>
          <slot name="field" :field="field" :row="row" :row-index="rowIndex" :row-field="rowField" />
        </div>
      </div>
    </article>
  </div>
</template>

<script setup lang="ts">
import { Trash2 } from 'lucide-vue-next'
import { FdButton } from '../../ui'
import type { CSSProperties } from 'vue'
import type { FlowDeskField, FlowDeskStructuredRowField } from '../../schema/types'
import type { RowRecord } from '../../services/structuredRows'

export interface StructuredRowsCardListActions {
  isFixed: (field: FlowDeskField) => boolean
  dragKey: (field: FlowDeskField, rowIndex: number) => string
  startDrag: (field: FlowDeskField, rowIndex: number, event: DragEvent) => void
  clearDragOver: (field: FlowDeskField, rowIndex: number) => void
  drop: (field: FlowDeskField, rowIndex: number) => void
  clearDrag: () => void
  title: (field: FlowDeskField, row: RowRecord, rowIndex: number) => string
  summary: (field: FlowDeskField, row: RowRecord) => string
  remove: (field: FlowDeskField, rowIndex: number) => void
  visibleFields: (field: FlowDeskField, row: RowRecord) => FlowDeskStructuredRowField[]
  fieldError: (field: FlowDeskField, rowIndex: number, rowField: FlowDeskStructuredRowField) => string | undefined
  fieldAutoHeight: (rowField: FlowDeskStructuredRowField) => boolean
  fieldStyle: (rowField: FlowDeskStructuredRowField) => CSSProperties
}

defineProps<{
  field: FlowDeskField
  rows: RowRecord[]
  drag: { overKey: string }
  actions: StructuredRowsCardListActions
}>()

defineSlots<{
  field(props: {
    field: FlowDeskField
    row: RowRecord
    rowIndex: number
    rowField: FlowDeskStructuredRowField
  }): any
}>()
</script>

<style scoped>
.fd-structured-rows__cards {
  display: grid;
  gap: 8px;
  width: 100%;
  max-height: min(52vh, 560px);
  min-width: 0;
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
  overflow: overlay;
}

.fd-structured-rows__card {
  display: grid;
  gap: 8px;
  min-width: 0;
  padding: 8px;
  border: 1px solid var(--fd-soft-border);
  border-radius: 6px;
  background: #fff;
}

.fd-structured-rows__card[draggable='true'] { cursor: grab; }
.fd-structured-rows__card[draggable='true']:active { cursor: grabbing; }
.fd-structured-rows__card--drag-over {
  border-color: #3b82f6;
  background: #f5f9ff;
  box-shadow: inset 0 2px 0 #3b82f6;
}

.fd-structured-rows__card-header {
  display: grid;
  grid-template-columns: 28px minmax(0, 1fr) 32px;
  align-items: center;
  gap: 6px;
}

.fd-structured-rows__card-title {
  min-width: 0;
  display: grid;
  gap: 1px;
}

.fd-structured-rows__card-title strong,
.fd-structured-rows__card-title span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-structured-rows__card-title strong {
  color: #26354a;
  font-size: 13px;
  font-weight: 600;
}

.fd-structured-rows__card-title span {
  color: #8a94a6;
  font-size: 12px;
  line-height: 1.35;
}

.fd-structured-rows__card-body {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 8px 10px;
  min-width: 0;
}

.fd-structured-rows__card-field {
  position: relative;
  display: grid;
  flex: 1 1 180px;
  max-width: 360px;
  min-width: 0;
  gap: 4px;
  padding-top: 32px;
}

.fd-structured-rows__card-label {
  position: absolute;
  top: 12px;
  left: 0;
  right: 0;
  color: #5d6c82;
  font-size: 12px;
  line-height: 16px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  user-select: text;
}

.fd-structured-rows__field-error {
  color: #c2410c;
  font-size: 12px;
  line-height: 16px;
}

.fd-structured-rows__card-field :deep(.fd-form-virtual-tree-select__trigger) {
  width: 100%;
  min-width: 0;
  height: var(--fd-structured-row-control-height);
  min-height: var(--fd-structured-row-control-height);
  max-height: var(--fd-structured-row-control-height);
  overflow: hidden;
  align-items: center;
  flex-wrap: nowrap;
}

.fd-structured-rows__empty--cards {
  padding: 14px;
  border: 1px dashed var(--fd-soft-border);
  border-radius: 6px;
}
</style>
