<template>
  <div v-if="actions.configFields(field).length" class="fd-structured-rows__config">
    <div
      v-for="configField in actions.visibleConfigFields(field)"
      :key="configField.key"
      class="fd-structured-rows__config-field"
      :class="{ 'fd-structured-rows__field--auto-height': actions.fieldAutoHeight(configField) }"
      :style="actions.fieldStyle(configField)"
    >
      <span class="fd-structured-rows__card-label">{{ configField.label }}</span>
      <FdVirtualSelect
        v-if="actions.isConfigSelect(configField) && actions.usesVirtualSelect(field, configField)"
        class="fd-form-select fd-form-select--virtual"
        :model-value="actions.configValue(field, configField.key)"
        :options="actions.virtualSelectOptions(actions.virtualSelectKey(field, configField), actions.configOptions(field, configField))"
        :filter-method="actions.virtualSelectFilterMethod(actions.virtualSelectKey(field, configField))"
        :placeholder="actions.selectPlaceholder(configField)"
        clearable
        filterable
        :disabled="field.disabled || field.readonly || configField.readonly"
        style="width: 100%"
        @update:model-value="actions.updateConfigCell(field, configField.key, $event)"
      >
        <template #default="{ item: option }">
          <span
            class="fd-option-row__label"
            @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, configField)"
            v-option-row="actions.optionRowBinding(configField, option as FlowDeskOption, () => actions.updateConfigCell(field, configField.key, String(actions.configValue(field, configField.key)) === String(option.value) ? '' : option.value))"
          >{{ option.label }}</span>
        </template>
      </FdVirtualSelect>
      <FdVirtualSelect
        v-else-if="actions.isConfigSelect(configField)"
        class="fd-form-select"
        :model-value="actions.configValue(field, configField.key)"
        :options="actions.configOptions(field, configField)"
        :placeholder="actions.selectPlaceholder(configField)"
        clearable
        filterable
        :disabled="field.disabled || field.readonly || configField.readonly"
        style="width: 100%"
        @update:model-value="actions.updateConfigCell(field, configField.key, $event)"
      >
        <template #default="{ item: option }">
          <span
            class="fd-option-row__label"
            @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, configField)"
            v-option-row="actions.optionRowBinding(configField, option as FlowDeskOption, () => actions.updateConfigCell(field, configField.key, String(actions.configValue(field, configField.key)) === String(option.value) ? '' : option.value))"
          >{{ option.label }}</span>
        </template>
      </FdVirtualSelect>
      <FdInput
        v-else
        size="sm"
        :model-value="String(actions.configValue(field, configField.key) ?? '')"
        :disabled="field.disabled || field.readonly || configField.readonly"
        @update:model-value="actions.updateConfigCell(field, configField.key, $event)"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import { FdInput, FdVirtualSelect } from '../../ui'
import { vOptionRow, type OptionRowBinding } from '../../directives/optionRow'
import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../../schema/types'

export interface StructuredRowsConfigActions {
  configFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  visibleConfigFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  configValue: (field: FlowDeskField, key: string) => unknown
  updateConfigCell: (field: FlowDeskField, key: string, value: unknown) => void
  configOptions: (field: FlowDeskField, configField: FlowDeskStructuredRowField) => FlowDeskOption[]
  isConfigSelect: (field: FlowDeskStructuredRowField) => boolean
  usesVirtualSelect: (field: FlowDeskField, configField: FlowDeskStructuredRowField) => boolean
  virtualSelectKey: (field: FlowDeskField, configField: FlowDeskStructuredRowField) => string
  virtualSelectOptions: (key: string, options: FlowDeskOption[]) => FlowDeskOption[]
  virtualSelectFilterMethod: (key: string) => (query: string) => void
  selectPlaceholder: (field: FlowDeskStructuredRowField) => string
  optionRowBinding: (field: FlowDeskStructuredRowField, option: FlowDeskOption, onSelect?: () => void) => OptionRowBinding
  openOptionCopyMenu: (event: MouseEvent, option: FlowDeskOption, field: FlowDeskStructuredRowField) => void
  fieldAutoHeight: (field: FlowDeskStructuredRowField) => boolean
  fieldStyle: (field: FlowDeskStructuredRowField) => Record<string, string | undefined>
}

defineProps<{
  field: FlowDeskField
  actions: StructuredRowsConfigActions
}>()
</script>
