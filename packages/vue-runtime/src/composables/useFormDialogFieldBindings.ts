import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'
import { usesVirtualOptions } from '../services/virtualOptions'
import { useFormFieldSelectRuntime } from './useFormFieldSelectRuntime'
import { useSelectDisplayRuntime } from './useSelectDisplayRuntime'
import { useFormFieldOptionProjection } from './useFormFieldOptionProjection'
import { sortOptionItems } from '../services/optionSort'
import { useStructuredRowsSelectActions } from './useStructuredRowsSelectActions'

/** Groups ordinary-field and structured-row select bindings while preserving host-owned value writes. */
export function useFormDialogFieldBindings(context: Record<string, any>) {
  const c = context
  const select = useFormFieldSelectRuntime({
    values: c.values,
    options: c.fieldOptions,
    setValue: (key, value) => c.setUserFieldValue(key, value),
    isDisabled: c.fieldControlDisabled,
    clearSelectAllIntent: c.clearFieldSharedLookupSelectAllIntent,
    updateSelectAllIntent: c.updateFieldSharedLookupSelectAllIntent,
    usesVirtualOptions: (field: FlowDeskField, options: FlowDeskOption[]) => usesVirtualOptions(field, options),
    hasNestedOptions: c.hasNestedOptionItems,
    splitValue: c.splitSelectValue,
    matchingValue: c.matchingOptionValue,
    isEmpty: c.isEmptyValue,
    treeOptions: (options: FlowDeskOption[]) => c.selectControlRuntime.treeOptions(options)
  })
  const structured = c.structuredRowsSelectRuntime
  const display = useSelectDisplayRuntime({
    fieldValue: select.multiSelectValue,
    fieldOptions: c.fieldOptions,
    fieldAutoHeight: (field: FlowDeskField) => field.autoHeight === true && c.isMultiSelectField(field),
    structuredRowValue: (rowField: FlowDeskStructuredRowField, row: RowRecord) => row[rowField.key],
    structuredRowOptions: c.structuredRowOptions,
    structuredRowSelectValue: structured.selectValue,
    flattenOptions: c.flattenOptions
  })
  const rowActions = useStructuredRowsSelectActions({
    options: c.structuredRowOptions,
    normalizeValues: c.normalizeTreeSelectValues,
    toggleNode: c.toggleMultiSelectNodeValue,
    isDisabled: c.structuredRowFieldDisabled,
    updateCell: c.updateStructuredRowsCell
  })
  const projection = useFormFieldOptionProjection({
    values: c.values,
    optionRevision: c.optionPinRevision,
    pinOrder: (key: string, options: FlowDeskOption[]) => c.optionPinning.order(key, options),
    sortOptions: sortOptionItems,
    normalizeItems: c.normalizeOptionItems,
    fieldOptionsForValues: c.fieldOptionsForValues,
    sharedSource: c.fieldSharedLookupSource,
    sharedLevels: c.sharedLookupLevels,
    sharedIndex: (field: FlowDeskField, levels: any) => c.sharedLookupIndex(c.sharedLookupKey(field), levels),
    cascadingOptions: c.cascadingOptionsForField,
    cache: c.fieldOptionsCache,
    cacheKey: c.optionCacheKey,
    leaf: c.leafOptions,
    splitValue: c.splitSelectValue,
    isEmpty: c.isEmptyValue
  })
  return {
    select,
    structured,
    display,
    rowActions,
    projection,
    fieldOptions: (field: FlowDeskField) => projection.options(field),
    selectionTableRows: (field: FlowDeskField) => projection.selectionRows(field),
    selectionTableColumns: (field: FlowDeskField) => projection.selectionColumns(field),
    selectionTableSelectedValues: (field: FlowDeskField) => projection.selectedValues(field),
    rawFieldOptions: (field: FlowDeskField) => projection.rawOptions(field),
    selectUsesVirtualOptions: (owner: FlowDeskField | FlowDeskStructuredRowField, options: FlowDeskOption[]) => usesVirtualOptions(owner, options),
    isStructuredRowTreeSelect: structured.isTreeSelect,
    isStructuredRowSelect: structured.isSelect,
    structuredRowsConfigUsesVirtualSelect: structured.configUsesVirtualSelect,
    structuredRowUsesVirtualSelect: structured.rowUsesVirtualSelect,
    structuredRowUsesVirtualTreeSelect: structured.usesVirtualTreeSelect,
    structuredRowSelectValue: structured.selectValue,
    structuredRowVirtualSelectValue: structured.virtualSelectValue,
    updateStructuredRowsVirtualSelectCell: structured.updateVirtualSelectCell,
    structuredRowTreeOptions: structured.treeOptions,
    normalizeStructuredRowSelectUpdate: structured.normalizeSelectUpdate,
    fieldVirtualSelectKey: select.virtualSelectKey,
    fieldUsesVirtualSelect: select.usesVirtualSelect,
    fieldUsesVirtualTreeSelect: select.usesVirtualTreeSelect,
    fieldHasGroupedOptions: select.hasGroupedOptions,
    fieldTreeOptions: select.fieldTreeOptions,
    fieldMultiSelectValue: select.multiSelectValue,
    fieldFlatMultiSelectValue: select.flatMultiSelectValue,
    fieldVirtualMultiSelectValue: select.virtualMultiSelectValue,
    updateFieldVirtualMultiSelect: select.updateVirtualMultiSelect,
    updateFieldMultiSelect: select.updateMultiSelect,
    updateFieldFlatMultiSelect: select.updateFlatMultiSelect,
    removeFieldSelectTag: select.removeSelectTag,
    handleFieldTreeNodeClick: select.treeNodeClick,
    structuredRowSelectDisplayItems: display.rowItems,
    visibleStructuredRowSelectTags: display.rowVisibleTags,
    hiddenStructuredRowSelectTagCount: display.rowHiddenCount,
    structuredRowSelectedLabel: display.rowSelectedLabel,
    fieldSelectDisplayItems: display.fieldItems,
    visibleFieldSelectTags: display.fieldVisibleTags,
    hiddenFieldSelectTagCount: display.fieldHiddenCount,
    selectDisplayAvailableWidth: display.availableWidth,
    removeStructuredRowSelectTag: rowActions.removeTag,
    handleStructuredRowTreeNodeClick: rowActions.nodeClick,
    fieldChoiceOptions: select.choiceOptions,
    setUserRadioValue: select.setRadioValue,
    selectSingleFieldOption: select.selectSingleOption,
    isMultiSelectField: select.isMultiSelectField,
    isArrayValueField: select.isArrayValueField
  }
}
