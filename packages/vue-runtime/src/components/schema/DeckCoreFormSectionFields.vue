<template>
  <div
    v-for="field in actions.visibleFields(section.fields)"
    :key="field.key"
    class="fd-form-item"
    :class="actions.formItemClasses(field)"
  >
    <div class="fd-form-item__label">
      <span
        class="fd-form-label fd-form-label--right"
        :class="{ 'fd-form-label--below-structured-toolbar': field.type === 'structuredRows' }"
        @click.stop.prevent
        @mousedown.stop
      >
        <span class="fd-form-label__line">
          <span>{{ actions.fieldLabel(field) }}</span>
          <span
            v-if="field.help"
            class="fd-help-icon fd-form-label__help"
            :title="field.help"
            :aria-label="field.help"
          >
            <Info :size="13" />
          </span>
          <span
            v-if="actions.fieldRequiredStatus?.(field)"
            class="fd-form-label__required-status"
            :class="`fd-form-label__required-status--${actions.fieldRequiredStatus(field)!.state}`"
            :title="actions.fieldRequiredStatus(field)!.tooltip"
            :aria-label="actions.fieldRequiredStatus(field)!.tooltip"
          >
            <span class="fd-form-label__required-status-text">
              {{ actions.fieldRequiredStatus(field)!.symbol }}
            </span>
          </span>
        </span>
      </span>
    </div>

    <div class="fd-form-item__content">
      <DeckCoreFieldControl
        v-if="!['fieldOrder', 'selectionTable', 'structuredRows'].includes(field.type) && !actions.fieldAdapterControl(field)"
        :field="field"
        :value="values[field.key]"
        :actions="actions.fieldControlActions(field)"
        :upload-input-revision="actions.uploadInputRevision(field)"
        :upload-parse-state="uploadParseStates[field.key]"
        :upload-warning="uploadWarnings[field.key] || ''"
        :month-day-anchor-date="actions.monthDayAnchorDate"
      />
      <DeckCoreFieldOrderEditor
        v-else-if="field.type === 'fieldOrder'"
        :field-key="field.key"
        :value="actions.fieldOrderValue(field)"
        :summary="actions.fieldOrderSummary(field)"
        :disabled="field.disabled === true || field.readonly === true"
        @update:value="actions.setFieldOrderValue(field, $event)"
      />
      <DeckCoreSelectionTable
        v-else-if="field.type === 'selectionTable'"
        :field="field"
        :rows="actions.selectionTableRows(field)"
        :columns="actions.selectionTableColumns(field)"
        :selected-values="actions.selectionTableSelectedValues(field)"
        :disabled="actions.fieldControlDisabled(field)"
        @update:selected-values="values[field.key] = $event"
      />
      <DeckCoreStructuredRowsField
        v-else-if="field.type === 'structuredRows'"
        :field="field"
        :actions="actions.structuredRowsFieldActions"
      />
      <component
        v-else-if="actions.fieldAdapterControl(field)"
        :is="actions.fieldAdapterControl(field)"
        :model-value="values[field.key]"
        :field="field"
        :values="values"
        @update:model-value="values[field.key] = $event"
      />
      <FdInput
        v-else
        :id="actions.fieldInputId(field.key)"
        :name="actions.fieldInputName(field.key)"
        :model-value="String(values[field.key] ?? '')"
        :placeholder="field.placeholder || field.type"
        :disabled="field.disabled || field.readonly"
        @update:model-value="values[field.key] = $event"
      />
      <DeckCoreFieldNote
        v-if="field.type !== 'staticText' && actions.fieldNote(field)"
        :note="actions.fieldNote(field)"
        @open-schema-tab="actions.runFieldNoteAction"
        @open-schema-form-tab="actions.runFieldNoteAction"
      />
      <div v-if="serverDeriveStates[field.key]" class="fd-form-item__inline-error" role="status">
        {{ serverDeriveStates[field.key].message }}
        <button
          v-if="serverDeriveStates[field.key].status === 'error'"
          type="button"
          @click="actions.retryServerDerivation(field.key)"
        >重试</button>
      </div>
      <div v-if="validationErrors[field.key]" class="fd-form-item__inline-error">
        {{ validationErrors[field.key] }}
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { FdInput } from '../../ui'
import type { Component } from 'vue'
import type {
  FlowDeskField,
  FlowDeskFieldOrderValue,
  FlowDeskFormSection,
  FlowDeskOption,
  DeckCoreSelectionTableColumn
} from '../../schema/types'
import type { DeckCoreFieldControlActions } from './DeckCoreFieldControl.vue'
import type { FieldNoteAction } from './DeckCoreFieldNote.vue'
import type { StructuredRowsFieldActions } from './DeckCoreStructuredRowsField.vue'
import DeckCoreFieldControl from './DeckCoreFieldControl.vue'
import DeckCoreFieldNote from './DeckCoreFieldNote.vue'
import DeckCoreFieldOrderEditor from './DeckCoreFieldOrderEditor.vue'
import DeckCoreSelectionTable from './DeckCoreSelectionTable.vue'
import DeckCoreStructuredRowsField from './DeckCoreStructuredRowsField.vue'

export interface DeckCoreFormSectionFieldsActions {
  visibleFields: (fields: FlowDeskField[]) => FlowDeskField[]
  formItemClasses: (field: FlowDeskField) => string | string[] | Record<string, boolean>
  fieldLabel: (field: FlowDeskField) => string
  fieldRequiredStatus?: (field: FlowDeskField) => { state: 'missing' | 'filled' | 'inactive'; symbol: string; tooltip: string } | null
  fieldNote: (field: FlowDeskField) => string
  runFieldNoteAction: (action: FieldNoteAction) => void
  fieldControlActions: (field: FlowDeskField) => DeckCoreFieldControlActions
  uploadInputRevision: (field: FlowDeskField) => number
  monthDayAnchorDate: Date
  fieldOrderValue: (field: FlowDeskField) => FlowDeskFieldOrderValue
  fieldOrderSummary: (field: FlowDeskField) => string
  setFieldOrderValue: (field: FlowDeskField, value: unknown) => void
  selectionTableRows: (field: FlowDeskField) => FlowDeskOption[]
  selectionTableColumns: (field: FlowDeskField) => DeckCoreSelectionTableColumn[]
  selectionTableSelectedValues: (field: FlowDeskField) => Array<string | number>
  fieldControlDisabled: (field: FlowDeskField) => boolean
  structuredRowsFieldActions: StructuredRowsFieldActions
  fieldAdapterControl: (field: FlowDeskField) => Component | null
  fieldInputId: (key: string) => string
  fieldInputName: (key: string) => string
  retryServerDerivation: (key: string) => void
}

defineProps<{
  section: FlowDeskFormSection
  values: Record<string, unknown>
  validationErrors: Record<string, string>
  serverDeriveStates: Record<string, { status: 'pending' | 'error'; message: string }>
  uploadParseStates: Record<string, { status: 'pending' | 'error'; message: string } | undefined>
  uploadWarnings: Record<string, string>
  actions: DeckCoreFormSectionFieldsActions
}>()
</script>
