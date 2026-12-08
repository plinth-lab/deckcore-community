<template>
<div class="fd-form-control" :class="actions.fieldControlClasses(field)" :style="actions.fieldStyle(field)" @pointerdown.capture="actions.retryFieldSharedLookup(field)">
    <div v-if="actions.isEditLabelField(field)" class="fd-static-text fd-static-text--readonly-saveable">
      {{ actions.formOptionLabelValue(field) }}
    </div>
    <FdInput
      v-else-if="(field.type === 'text' || field.type === 'password') && !actions.isReadonlyTextField(field)"
      :id="actions.fieldInputId(field.key)"
      :name="actions.fieldInputName(field.key)"
      :model-value="String(values[field.key] ?? '')"
      @update:model-value="actions.setUserFieldValue(field.key, $event)"
      :type="field.type === 'password' ? 'password' : 'text'"
      :placeholder="field.placeholder || '请输入'"
      :readonly="field.readonly"
      :disabled="field.disabled"
    />
    <div v-else-if="actions.isReadonlyTextField(field)" class="fd-static-text fd-static-text--readonly-saveable">
      {{ actions.staticTextValue(field) }}
    </div>
    <div
      v-else-if="field.type === 'textarea'"
      class="fd-textarea-field"
      :class="{ 'fd-textarea-field--copyable': field.copyable }"
    >
      <textarea
        :id="actions.fieldInputId(field.key)"
        :name="actions.fieldInputName(field.key)"
        :value="String(values[field.key] ?? '')"
        :rows="actions.textareaRows(field)"
        class="fd-field-textarea"
        :placeholder="field.placeholder || '请输入'"
        :readonly="field.readonly"
        :disabled="field.disabled"
        @input="actions.setUserFieldValue(field.key, ($event.target as HTMLTextAreaElement).value)"
      />
      <FdButton
        v-if="field.copyable"
        class="fd-textarea-field__copy"
        size="sm"
        :disabled="actions.isEmptyValue(values[field.key])"
        @click="actions.copyFieldValue(field)"
      >
        <Copy :size="12" aria-hidden="true" />
        <span>复制</span>
      </FdButton>
    </div>
    <DeckCoreRichTextEditor
      v-else-if="field.type === 'richText'"
      :model-value="String(values[field.key] || '')"
      :readonly="field.readonly"
      :disabled="field.disabled"
      @update:model-value="actions.setUserFieldValue(field.key, $event)"
    />
    <DeckCoreKeyValueJsonField
      v-else-if="field.type === 'jsonEditor'"
      :input-id="actions.fieldInputId(field.key)"
      :input-name="actions.fieldInputName(field.key)"
      :model-value="values[field.key]"
      :disabled="field.disabled"
      :readonly="field.readonly"
      :placeholder="field.placeholder"
      @update:model-value="actions.setUserFieldValue(field.key, $event)"
    />
  <input
    v-else-if="field.type === 'number'"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    type="number"
    class="fd-field-number"
    :value="actions.numberFieldModelValue(values[field.key]) ?? ''"
    :step="field.step || 1"
    :disabled="actions.fieldControlDisabled(field)"
    @input="handleNativeNumberInput($event)"
    @blur="actions.handleNumberFieldBlur(field.key, $event)"
  />
  <div
    v-else-if="field.type === 'checkbox'"
    :id="actions.fieldInputId(field.key)"
    class="fd-checkbox-group"
    role="group"
  >
    <div
      v-for="option in actions.fieldChoiceOptions(field)"
      :key="String(option.value)"
      class="fd-choice-item"
    >
      <FdCheckbox
        :model-value="actions.fieldMultiSelectValue(field).some((v: unknown) => String(v) === String(option.value))"
        :disabled="actions.fieldControlDisabled(field) || option.disabled === true"
        @update:model-value="!option.disabled && toggleCheckboxChoice(option.value, $event === true)"
      >
        <span class="fd-choice-label">
          <span>{{ option.label }}</span>
          <FdTooltip
            v-if="option.help || option.desc"
            :content="String(option.help || option.desc)"
            side="top"
          >
            <span class="fd-help-icon fd-option-help-icon" @click.stop.prevent>
              <HelpCircle :size="13" />
            </span>
          </FdTooltip>
        </span>
      </FdCheckbox>
    </div>
  </div>
  <DeckCoreVirtualTreeSelect
    v-else-if="actions.fieldUsesVirtualTreeSelect(field)"
    :control-key="actions.fieldVirtualSelectKey(field)"
    :option-row-binding="(option: FlowDeskOption) => actions.fieldOptionRowBindings(field, option)"
    :input-id="actions.fieldInputId(field.key)"
    :input-name="actions.fieldInputName(field.key)"
    :model-value="actions.fieldMultiSelectValue(field)"
    :options="actions.fieldOptions(field)"
    :disabled="actions.fieldControlDisabled(field)"
    :popover-width="actions.virtualTreePopoverWidth(field)"
    :placeholder="field.placeholder || '请选择'"
    :default-expanded-keys="actions.treeDefaultExpandedKeys(field)"
    :default-expand-all="actions.treeDefaultExpandAll(field)"
    :check-on-click-node="true"
    @node-click="actions.handleFieldTreeNodeClick(field, $event)"
    @node-contextmenu="(event: MouseEvent, option: FlowDeskOption) => actions.openOptionCopyMenu(event, option, field)"
  >
    <template #reference>
      <span v-if="!actions.fieldSelectDisplayItems(field).length" class="fd-form-virtual-tree-select__placeholder">
        {{ field.placeholder || '请选择' }}
      </span>
      <span v-else class="fd-select-display" :data-fd-select-key="field.key">
        <span
          v-for="tag in actions.visibleFieldSelectTags(field)"
          :key="tag.label"
          class="fd-select-display__tag"
        >
          <span class="fd-select-display__tag-label">{{ tag.label }}</span>
          <button
            class="fd-select-display__tag-remove"
            type="button"
            :aria-label="`删除${tag.label}`"
            @click.stop.prevent="actions.removeFieldSelectTag(field, tag.values)"
          >
            ×
          </button>
        </span>
        <span
          v-if="actions.hiddenFieldSelectTagCount(field) > 0"
          class="fd-select-display__tag fd-select-display__tag--more"
        >
          +{{ actions.hiddenFieldSelectTagCount(field) }}
        </span>
      </span>
    </template>
  </DeckCoreVirtualTreeSelect>
  <FdVirtualSelect
    v-else-if="actions.isMultiSelectField(field) && actions.fieldUsesVirtualSelect(field)"
    class="fd-form-select fd-form-select--virtual"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="actions.fieldVirtualMultiSelectValue(field)"
    :options="actions.virtualSelectOptions(actions.fieldVirtualSelectKey(field), actions.fieldOptions(field), true)"
    :filter-method="actions.virtualSelectFilterMethod(actions.fieldVirtualSelectKey(field))"
    :placeholder="actions.selectPlaceholder(field)"
    multiple
    clearable
    filterable
    collapse-tags
    :max-collapse-tags="1"
    :disabled="actions.fieldControlDisabled(field)"
    style="width: 100%"
    @update:model-value="actions.updateFieldVirtualMultiSelect(field, $event)"
  >
    <template #default="{ item: option }">
      <span class="fd-option-row" @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, field)" v-option-row="actions.fieldOptionRowBindings(field, option as FlowDeskOption, actions.isMultiSelectField(field) ? undefined : () => actions.selectSingleFieldOption(field, option as FlowDeskOption))">
        <span class="fd-option-row__label">{{ option.label }}</span>
      </span>
    </template>
    <template v-if="actions.fieldSelectDisplayItems(field).length" #tag>
      <span class="fd-select-display" :data-fd-select-key="field.key">
        <span
          v-for="tag in actions.visibleFieldSelectTags(field)"
          :key="tag.label"
          class="fd-select-display__tag"
        >
          <span class="fd-select-display__tag-label">{{ tag.label }}</span>
          <button
            class="fd-select-display__tag-remove"
            type="button"
            :aria-label="`删除${tag.label}`"
            @click.stop.prevent="actions.removeFieldSelectTag(field, tag.values)"
          >
            ×
          </button>
        </span>
        <span
          v-if="actions.hiddenFieldSelectTagCount(field) > 0"
          class="fd-select-display__tag fd-select-display__tag--more"
        >
          +{{ actions.hiddenFieldSelectTagCount(field) }}
        </span>
      </span>
    </template>
  </FdVirtualSelect>
  <FdVirtualTreeSelect
    v-else-if="actions.isMultiSelectField(field) && actions.fieldHasGroupedOptions(field)"
    class="fd-form-select fd-form-select--tree"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="actions.fieldMultiSelectValue(field)"
    :data="actions.fieldTreeOptions(field)"
    :props="structuredRowTreeProps"
    :placeholder="actions.selectPlaceholder(field)"
    node-key="value"
    multiple
    show-checkbox
    clearable
    filterable
    collapse-tags
    :max-collapse-tags="1"
    :default-expand-all="actions.treeDefaultExpandAll(field)"
    :disabled="actions.fieldControlDisabled(field)"
    style="width: 100%"
    @update:model-value="actions.updateFieldMultiSelect(field, $event)"
  >
    <template #default="{ data }">
      <span
        class="fd-form-tree-select__node"
        @click.stop.prevent="actions.handleFieldTreeNodeClick(field, data as FlowDeskOption)"
        @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, data as FlowDeskOption, field)" v-option-row="actions.fieldOptionRowBindings(field, data as FlowDeskOption, actions.isMultiSelectField(field) ? undefined : () => actions.selectSingleFieldOption(field, data as FlowDeskOption))"
      >
        {{ data.label }}
      </span>
    </template>
    <template v-if="actions.fieldSelectDisplayItems(field).length" #tag>
      <span class="fd-select-display" :data-fd-select-key="field.key">
        <span
          v-for="tag in actions.visibleFieldSelectTags(field)"
          :key="tag.label"
          class="fd-select-display__tag"
        >
          <span class="fd-select-display__tag-label">{{ tag.label }}</span>
          <button
            class="fd-select-display__tag-remove"
            type="button"
            :aria-label="`删除${tag.label}`"
            @click.stop.prevent="actions.removeFieldSelectTag(field, tag.values)"
          >
            ×
          </button>
        </span>
        <span
          v-if="actions.hiddenFieldSelectTagCount(field) > 0"
          class="fd-select-display__tag fd-select-display__tag--more"
        >
          +{{ actions.hiddenFieldSelectTagCount(field) }}
        </span>
      </span>
    </template>
  </FdVirtualTreeSelect>
  <FdVirtualSelect
    v-else-if="actions.isMultiSelectField(field)"
    class="fd-form-select"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="actions.fieldFlatMultiSelectValue(field)"
    :options="[{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...actions.fieldOptions(field)]"
    :placeholder="actions.selectPlaceholder(field)"
    multiple
    clearable
    filterable
    collapse-tags
    :max-collapse-tags="1"
    :disabled="actions.fieldControlDisabled(field)"
    popper-class="fd-select-options-popper fd-form-select-options-popper"
    style="width: 100%"
    @update:model-value="actions.updateFieldFlatMultiSelect(field, $event)"
  >
    <template #default="{ item: option }">
      <span
        v-if="option.value === FD_SELECT_ALL_VALUE"
        class="fd-option-row"
      >
        <span class="fd-option-row__label">{{ option.label }}</span>
      </span>
      <span
        v-else
        class="fd-option-row"
        @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, field)"
        v-option-row="actions.fieldOptionRowBindings(field, option as FlowDeskOption, actions.isMultiSelectField(field) ? undefined : () => actions.selectSingleFieldOption(field, option as FlowDeskOption))"
      >
        <span class="fd-option-row__label">{{ option.label }}</span>
      </span>
    </template>
    <template v-if="actions.fieldSelectDisplayItems(field).length" #tag>
      <span class="fd-select-display" :data-fd-select-key="field.key">
        <span
          v-for="tag in actions.visibleFieldSelectTags(field)"
          :key="tag.label"
          class="fd-select-display__tag"
        >
          <span class="fd-select-display__tag-label">{{ tag.label }}</span>
          <button
            class="fd-select-display__tag-remove"
            type="button"
            :aria-label="`删除${tag.label}`"
            @click.stop.prevent="actions.removeFieldSelectTag(field, tag.values)"
          >
            ×
          </button>
        </span>
        <span
          v-if="actions.hiddenFieldSelectTagCount(field) > 0"
          class="fd-select-display__tag fd-select-display__tag--more"
        >
          +{{ actions.hiddenFieldSelectTagCount(field) }}
        </span>
      </span>
    </template>
  </FdVirtualSelect>
  <FdVirtualSelect
    v-else-if="field.type === 'select' && actions.fieldUsesVirtualSelect(field)"
    class="fd-form-select fd-form-select--virtual"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="values[field.key]"
    :options="actions.virtualSelectOptions(actions.fieldVirtualSelectKey(field), actions.fieldOptions(field))"
    :filter-method="actions.virtualSelectFilterMethod(actions.fieldVirtualSelectKey(field))"
    :placeholder="actions.selectPlaceholder(field)"
    clearable
    filterable
    :disabled="actions.fieldControlDisabled(field)"
    style="width: 100%"
    @update:model-value="actions.setUserFieldValue(field.key, $event)"
  >
    <template #default="{ item: option }">
      <span class="fd-option-row" @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, field)" v-option-row="actions.fieldOptionRowBindings(field, option as FlowDeskOption, actions.isMultiSelectField(field) ? undefined : () => actions.selectSingleFieldOption(field, option as FlowDeskOption))">
        <span class="fd-option-row__label">{{ option.label }}</span>
      </span>
    </template>
  </FdVirtualSelect>
  <FdVirtualSelect
    v-else-if="field.type === 'select'"
    class="fd-form-select"
    popper-class="fd-form-select-options-popper fd-form-select-options-popper--single"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="values[field.key]"
    :options="actions.fieldOptions(field)"
    @update:model-value="actions.setUserFieldValue(field.key, $event)"
    :placeholder="actions.selectPlaceholder(field)"
    clearable
    filterable
    :disabled="actions.fieldControlDisabled(field)"
    style="width: 100%"
  >
    <template #default="{ item: option }">
      <span class="fd-option-row" @contextmenu.prevent.stop="actions.openOptionCopyMenu($event, option as FlowDeskOption, field)" v-option-row="actions.fieldOptionRowBindings(field, option as FlowDeskOption, actions.isMultiSelectField(field) ? undefined : () => actions.selectSingleFieldOption(field, option as FlowDeskOption))">
        <span class="fd-option-row__label">{{ option.label }}</span>
      </span>
    </template>
  </FdVirtualSelect>
  <div
    v-else-if="field.type === 'radio'"
    :id="actions.fieldInputId(field.key)"
    class="fd-radio-group"
    role="radiogroup"
  >
    <label
      v-for="option in actions.fieldChoiceOptions(field)"
      :key="String(option.value)"
      class="fd-radio-option"
      :class="{ 'is-disabled': actions.fieldControlDisabled(field) || option.disabled === true }"
    >
      <input
        type="radio"
        :name="actions.fieldInputName(field.key)"
        :value="String(option.value)"
        :checked="String(values[field.key] ?? '') === String(option.value)"
        :disabled="actions.fieldControlDisabled(field) || option.disabled === true"
        @change="!option.disabled && actions.setUserRadioValue(field, String(option.value))"
      />
      <span class="fd-choice-label">
        <span>{{ option.label }}</span>
        <FdTooltip
          v-if="option.help || option.desc"
          :content="String(option.help || option.desc)"
          side="top"
        >
          <span class="fd-help-icon fd-option-help-icon" @click.stop.prevent>
            <HelpCircle :size="13" />
          </span>
        </FdTooltip>
      </span>
    </label>
  </div>
  <DeckCoreUploadField
    v-else-if="field.type === 'upload' || field.type === 'imageUpload'"
    :field-key="field.key"
    :input-revision="uploadInputRevision"
    :disabled="field.disabled === true || field.readonly === true"
    :display-value="actions.uploadDisplayValue(field)"
    :download-href="actions.uploadDownloadHref(field)"
    :download-name="actions.uploadDownloadName(field)"
    :is-image="field.type === 'imageUpload'"
    :error-message="uploadParseState?.message || ''"
    :warning-message="uploadWarning"
    @change="actions.updateUploadField(field, $event)"
    @remove="actions.clearUploadField(field)"
  />
  <FdSwitch
    v-else-if="field.type === 'switch'"
    :id="actions.fieldInputId(field.key)"
    :name="actions.fieldInputName(field.key)"
    :model-value="Number(values[field.key]) === 1 || values[field.key] === true"
    @update:model-value="actions.setUserFieldValue(field.key, $event ? 1 : 0)"
    :disabled="field.disabled || field.readonly"
  />
  <FdDatePicker
    v-else-if="field.type === 'monthDay'"
    :id="actions.dateInputId(field.key, field.type)"
    :model-value="actions.monthDayPickerValue(values[field.key])"
    type="date"
    format="MM-DD"
    value-format="YYYY-MM-DD"
    :default-value="monthDayAnchorDate"
    editable
    clearable
    style="width: 100%"
    @update:model-value="actions.updateMonthDayPickerValue(field.key, $event)"
    @change="blurActiveDatePickerInput"
    @visible-change="handleDatePickerVisibleChange"
  />
  <div
    v-else-if="field.type === 'dateRange' || field.type === 'monthRange' || field.type === 'dateTimeRange'"
    class="fd-field-date-range"
  >
    <FdDatePicker
      :id="actions.dateInputId(field.key, field.type)"
      :model-value="Array.isArray(value) ? String(value[0] ?? '') : ''"
      :type="field.type === 'monthRange' ? 'month' : (field.type === 'dateTimeRange' ? 'datetime' : 'date')"
      :format="actions.dateDisplayFormat(field.type)"
      :value-format="actions.dateValueFormat(field.type)"
      editable
      :clearable="false"
      @update:model-value="updateDateRangePart(0, $event)"
      @change="blurActiveDatePickerInput"
      @visible-change="handleDatePickerVisibleChange"
    />
    <span class="fd-field-date-range__sep">~</span>
    <FdDatePicker
      :model-value="Array.isArray(value) ? String(value[1] ?? '') : ''"
      :type="field.type === 'monthRange' ? 'month' : (field.type === 'dateTimeRange' ? 'datetime' : 'date')"
      :format="actions.dateDisplayFormat(field.type)"
      :value-format="actions.dateValueFormat(field.type)"
      editable
      :clearable="false"
      @update:model-value="updateDateRangePart(1, $event)"
      @change="blurActiveDatePickerInput"
      @visible-change="handleDatePickerVisibleChange"
    />
  </div>
  <FdDatePicker
    v-else-if="field.type === 'date' || field.type === 'dateTime'"
    :id="actions.dateInputId(field.key, field.type)"
    :model-value="(value as string | number | Date | null | undefined)"
    @update:model-value="actions.updateValue($event)"
    @change="blurActiveDatePickerInput"
    @visible-change="handleDatePickerVisibleChange"
    :type="field.type === 'dateTime' ? 'datetime' : 'date'"
    :format="actions.dateDisplayFormat(field.type)"
    :value-format="actions.dateValueFormat(field.type)"
    editable
    :clearable="false"
    style="width: 100%"
  />
  <div v-else-if="field.type === 'staticText'" class="fd-static-text">
    {{ actions.staticTextValue(field) }}
  </div>
  <component
    :is="resolveFlowDeskCustomField(field.componentKey)"
    v-else-if="field.type === 'custom' && resolveFlowDeskCustomField(field.componentKey)"
    v-bind="field.componentProps || {}"
    :field="field"
    :model-value="value"
    :form-values="actions.formValues ? actions.formValues() : undefined"
    :readonly="field.readonly"
    :disabled="field.disabled"
    @update:model-value="actions.setUserFieldValue(field.key, $event)"
    @update:form-field="(k: string, v: unknown) => actions.setUserFieldValue(k, v)"
  />
  </div>
</template>

<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick } from 'vue'
import { Copy, HelpCircle } from 'lucide-vue-next'
import { FdButton, FdCheckbox, FdDatePicker, FdInput, FdSwitch, FdTooltip, FdVirtualSelect, FdVirtualTreeSelect } from '../../ui'
import { vOptionRow } from '../../directives/optionRow'
import type { FlowDeskField, FlowDeskOption } from '../../schema/types'
import { FD_SELECT_ALL_VALUE } from '../../services/selectDisplay'
import DeckCoreUploadField from './DeckCoreUploadField.vue'
import DeckCoreKeyValueJsonField from './DeckCoreKeyValueJsonField.vue'
import DeckCoreVirtualTreeSelect from './DeckCoreVirtualTreeSelect.vue'
import { resolveFlowDeskCustomField } from '../../runtime/customFieldRegistry'

const DeckCoreRichTextEditor = defineAsyncComponent(() => import('./DeckCoreRichTextEditor.vue'))

export type FieldControlAction = (...args: any[]) => any
export interface DeckCoreFieldControlActions { [key: string]: FieldControlAction }

const props = defineProps<{
  field: FlowDeskField
  value: unknown
  actions: DeckCoreFieldControlActions
  uploadInputRevision: number
  uploadParseState?: { status: 'pending' | 'error'; message: string }
  uploadWarning: string
  monthDayAnchorDate: Date
}>()
const field = computed(() => props.field)
const value = computed(() => props.value)
const values = computed(() => ({ [props.field.key]: props.value }))
const actions = props.actions
const uploadInputRevision = computed(() => props.uploadInputRevision)
const uploadParseState = computed(() => props.uploadParseState)
const uploadWarning = computed(() => props.uploadWarning)
const monthDayAnchorDate = computed(() => props.monthDayAnchorDate)
const structuredRowTreeProps = {
  label: 'label',
  value: 'value',
  children: 'children',
  disabled: 'disabled'
}

function handleNativeNumberInput(event: Event) {
  const raw = (event.target as HTMLInputElement).value
  const parsed = raw === '' ? null : Number(raw)
  actions.handleNumberFieldInput(field.value.key, Number.isNaN(parsed as number) ? raw : parsed)
  actions.updateNumberFieldValue(field.value.key, Number.isNaN(parsed as number) ? null : parsed)
}

function toggleCheckboxChoice(optionValue: string | number, checked: boolean) {
  const current = Array.isArray(actions.fieldMultiSelectValue(field.value))
    ? [...actions.fieldMultiSelectValue(field.value)]
    : []
  const key = String(optionValue)
  const next = checked
    ? (current.some((v) => String(v) === key) ? current : [...current, optionValue])
    : current.filter((v) => String(v) !== key)
  actions.setUserFieldValue(field.value.key, next)
}

function updateDateRangePart(index: 0 | 1, partValue: string | [string, string]) {
  const normalized = Array.isArray(partValue) ? String(partValue[index] ?? '') : partValue
  const pair = Array.isArray(value.value) ? [String(value.value[0] ?? ''), String(value.value[1] ?? '')] : ['', '']
  pair[index] = normalized
  actions.updateValue(pair)
}

function blurActiveDatePickerInput() {
  if (typeof document === 'undefined') return
  const blurNow = () => {
    const active = document.activeElement as HTMLElement | null
    if (active && active.closest('.fd-ui-datepicker')) {
      active.blur()
    }
  }
  void nextTick(() => {
    blurNow()
    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(blurNow)
    }
  })
}

function handleDatePickerVisibleChange(visible: boolean) {
  if (!visible) {
    blurActiveDatePickerInput()
  }
}
</script>

<style scoped>
.fd-field-textarea {
  width: 100%;
  padding: 6px 10px;
  border: 1px solid var(--fd-border-default, #dcdfe6);
  border-radius: var(--fd-radius-md, 6px);
  background: var(--fd-bg-surface, #fff);
  color: var(--fd-text-secondary, #606266);
  font-family: inherit;
  font-size: var(--fd-font-size-sm, 13px);
  line-height: 1.5;
  resize: vertical;
  box-sizing: border-box;
  outline: none;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.fd-field-textarea:focus {
  border-color: var(--fd-primary);
  box-shadow: var(--fd-focus-ring);
}
.fd-field-textarea::placeholder {
  color: var(--fd-text-placeholder, #a8abb2);
}
.fd-field-number {
  width: 100%;
  height: var(--fd-control-height, 28px);
  padding: 0 10px;
  border: 1px solid var(--fd-border-default, #dcdfe6);
  border-radius: var(--fd-radius-md, 6px);
  background: var(--fd-bg-surface, #fff);
  color: var(--fd-text-secondary, #606266);
  font-size: var(--fd-font-size-sm, 13px);
  box-sizing: border-box;
  outline: none;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.fd-field-number:focus {
  border-color: var(--fd-primary);
  box-shadow: var(--fd-focus-ring);
}
.fd-choice-item {
  display: inline-flex;
  align-items: center;
}
.fd-radio-option {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: var(--fd-font-size-sm, 13px);
  color: var(--fd-text-secondary, #606266);
  cursor: pointer;
}
.fd-radio-option input[type="radio"] {
  accent-color: var(--fd-primary);
  width: 14px;
  height: 14px;
  margin: 0;
  cursor: pointer;
}
.fd-radio-option.is-disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.fd-field-date-range {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 6px;
  width: 100%;
}
.fd-field-date-range__sep {
  color: var(--fd-text-muted, #64748b);
  font-size: 12px;
}
</style>
