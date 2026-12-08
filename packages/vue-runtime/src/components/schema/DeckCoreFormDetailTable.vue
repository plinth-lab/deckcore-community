<template>
  <table class="fd-form-detail-table">
    <tbody>
      <tr v-for="field in actions.visibleFields(section.fields)" :key="field.key">
          <th class="fd-form-detail-table__label">
            <span>{{ actions.fieldLabel(field) }}</span>
            <FdTooltip v-if="field.help" :content="field.help" side="top">
              <span class="fd-help-icon fd-form-label__help"><Info :size="13" /></span>
            </FdTooltip>
          </th>
          <td>
            <template v-if="actions.isUploadField(field)">
              <a
                v-if="actions.uploadDownloadHref(field)"
                class="fd-upload-download"
                :href="actions.uploadDownloadHref(field)"
                :download="actions.uploadDownloadName(field)"
                @click.stop
              >
                {{ actions.uploadDisplayValue(field) || actions.uploadDownloadName(field) }}
              </a>
              <span v-else>{{ actions.uploadDisplayValue(field) || '-' }}</span>
            </template>
            <DeckCoreDetailValue
              v-else
              :value="actions.detailValue(field)"
              :columns="actions.detailColumns(field) || []"
              :html="field.type === 'richText'"
            />
          </td>
      </tr>
    </tbody>
  </table>
</template>

<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { FdTooltip } from '../../ui'
import type { FlowDeskField, FlowDeskFormSection } from '../../schema/types'
import DeckCoreDetailValue, { type DetailColumn } from './DeckCoreDetailValue.vue'

export interface DeckCoreFormDetailTableActions {
  visibleFields: (fields: FlowDeskField[]) => FlowDeskField[]
  fieldLabel: (field: FlowDeskField) => string
  isUploadField: (field: FlowDeskField) => boolean
  uploadDownloadHref: (field: FlowDeskField) => string
  uploadDownloadName: (field: FlowDeskField) => string
  uploadDisplayValue: (field: FlowDeskField) => string
  detailValue: (field: FlowDeskField) => unknown
  detailColumns: (field: FlowDeskField) => DetailColumn[] | undefined
}

defineProps<{
  section: FlowDeskFormSection
  actions: DeckCoreFormDetailTableActions
}>()
</script>

<style scoped>
.fd-form-detail-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.fd-form-detail-table th,
.fd-form-detail-table td {
  border: 1px solid var(--fd-soft-border);
  padding: 8px 10px;
  vertical-align: top;
}

.fd-form-detail-table th {
  width: var(--fd-form-label-width);
  color: #46566c;
  background: #f7f9fc;
  font-weight: 500;
  text-align: right;
}

.fd-form-detail-table th > span {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
}

.fd-form-detail-table small {
  white-space: pre-line;
  color: #8a94a6;
  font-size: 12px;
  line-height: 1.4;
}
</style>
