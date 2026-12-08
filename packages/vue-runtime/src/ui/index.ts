export { cn } from './lib/utils'

export { default as FdIcon } from './FdIcon.vue'
export { default as FdSpinner } from './FdSpinner.vue'
export { default as FdButton } from './FdButton.vue'
export { default as FdInput } from './FdInput.vue'
export { default as FdTag } from './FdTag.vue'
export { default as FdBadge } from './FdBadge.vue'
export { default as FdSwitch } from './FdSwitch.vue'
export { default as FdCheckbox } from './FdCheckbox.vue'
export { default as FdSelect, type FdSelectOption, type FdSelectGroup } from './FdSelect.vue'
export { default as FdVirtualSelect, type FdVirtualSelectOption } from './FdVirtualSelect.vue'
export { default as FdVirtualTreeSelect, type FdTreePropsMap } from './FdVirtualTreeSelect.vue'
export { default as FdDatePicker } from './FdDatePicker.vue'
export { default as FdRadioGroup, type FdRadioOption } from './FdRadioGroup.vue'
export { default as FdDialog } from './FdDialog.vue'
export { default as FdDrawer } from './FdDrawer.vue'
export { default as FdPopover } from './FdPopover.vue'
export { default as FdTooltip } from './FdTooltip.vue'
export { default as FdDropdown, type FdMenuOption } from './FdDropdown.vue'
export { default as FdContextMenu } from './FdContextMenu.vue'
export { default as FdTabs, type FdTabItem } from './FdTabs.vue'
export { default as FdPagination } from './FdPagination.vue'
export { default as FdDataGrid, type FdDataGridColumn } from './FdDataGrid.vue'
export { default as FdConfirm, type FdConfirmMode, type FdConfirmTone } from './FdConfirm.vue'
export { default as FdToastViewport, type FdToastEntry, type FdToastType } from './FdToastViewport.vue'

export { default as FdSplitPane } from './FdSplitPane.vue'
export { default as FdStepper, type FdStepItem } from './FdStepper.vue'
export { default as FdFilterBuilder } from './FdFilterBuilder.vue'
export { default as FdBulkActionBar, type FdBulkActionItem } from './FdBulkActionBar.vue'
export { default as FdSkeleton } from './FdSkeleton.vue'
export { default as FdEmptyState } from './FdEmptyState.vue'
export { default as FdImageLightbox, type FdLightboxImage } from './FdImageLightbox.vue'
export { default as FdCodeViewer, type FdCodeLanguage } from './FdCodeViewer.vue'
export { default as FdMetricCard } from './FdMetricCard.vue'
export { default as FdTagInput, type FdTagInputStats } from './FdTagInput.vue'
export { default as FdCronInput } from './FdCronInput.vue'

export {
  showFdToast,
  updateFdToast,
  showFdToastPromise,
  dismissFdToast,
  dismissAllFdToasts,
  hasVisibleFdToasts,
  showFdConfirm,
  hasVisibleFdConfirm,
  closeVisibleFdConfirm,
  handleFdConfirmEscape,
  type FdToastOptions,
  type FdToastHandle,
  type FdToastPromiseMessages,
  type FdConfirmOptions
} from './overlayHost'

export {
  createFilterRule,
  createFilterGroup,
  operatorsForFieldType,
  operatorNeedsValue,
  normalizeFilterGroup,
  countActiveFilterRules,
  evaluateFilterGroup,
  type FdFilterOperator,
  type FdFilterFieldType,
  type FdFilterFieldOption,
  type FdFilterFieldDef,
  type FdFilterCondition,
  type FdFilterGroup,
  type FdFilterNode
} from './lib/filterBuilder'

export {
  buildSparklineSvgPath,
  computeTrendDelta
} from './lib/sparkline'

export {
  CRON_QUICK_PRESETS,
  CRON_NICKNAMES,
  parseCrontab,
  type CrontabFieldInfo,
  type CrontabNextRun,
  type CrontabParseResult
} from './lib/crontab'

export {
  resolveDateRangePreset,
  buildDefaultDateRangePresets,
  type FdDatePresetKey,
  type FdDateRangePreset
} from './lib/datePresets'

export * from './i18n'
