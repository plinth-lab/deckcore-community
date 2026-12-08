import { computed } from 'vue'
import { useFormDialogGeometry } from './useFormDialogGeometry'
import { useFormFieldPresentation } from './useFormFieldPresentation'
import { useFormDateRuntime } from './useFormDateRuntime'
import { useFormUploadDisplayRuntime } from './useFormUploadDisplayRuntime'

/** Composes view-only dialog bindings; field values and persistence remain host-owned. */
export function useFormDialogViewBindings(context: Record<string, any>) {
  const c = context
  const appendTarget = computed(() => c.dialogAppendTo() || 'body')
  const configuredWidth = computed(() => c.mode() === 'detail'
    ? (c.form()?.detailWidth || c.form()?.width)
    : c.form()?.width)
  const title = computed(() => c.mode() === 'detail'
    ? `${c.form()?.title || '表单'}详情`
    : c.form()?.title || '表单')
  const geometry = useFormDialogGeometry({
    mode: c.mode,
    appendTarget,
    configuredWidth: () => configuredWidth.value,
    labelWidth: () => c.formLabelWidth()
  })
  const presentation = useFormFieldPresentation({
    mode: c.mode,
    operation: c.operation,
    values: c.values,
    validationErrors: c.validationErrors,
    formLabelWidth: computed(() => c.formLabelWidth()),
    fieldOptions: c.fieldOptions,
    fieldRequired: c.fieldRequired,
    optionDependenciesReady: c.optionDependenciesReady,
    isMultiSelect: c.isMultiSelect
  })
  const date = useFormDateRuntime({ setValue: c.setValue })
  const uploadDisplay = useFormUploadDisplayRuntime({ values: c.values })
  return {
    appendTarget,
    configuredWidth,
    title,
    geometry,
    presentation,
    date,
    uploadDisplay,
    dialogWidth: geometry.dialogWidth,
    dialogStyle: geometry.style,
    dialogScopedToPage: geometry.scopedToPage,
    fieldNote: presentation.fieldNote,
    fieldStyle: presentation.fieldStyle,
    sectionDividerStyle: presentation.sectionDividerStyle,
    textareaRows: presentation.textareaRows,
    formItemClasses: presentation.formItemClasses,
    fieldControlClasses: presentation.fieldControlClasses,
    fieldControlDisabled: presentation.fieldControlDisabled,
    isReadonlyTextField: presentation.isReadonlyText,
    isEditLabelField: presentation.isEditLabel,
    formOptionLabelValue: presentation.optionLabelValue,
    isMultiLineField: presentation.isMultiLine,
    flattenFormOptions: presentation.flattenOptions,
    monthDayAnchorDate: date.monthDayAnchorDate,
    uploadDisplayValue: uploadDisplay.displayValue,
    isUploadField: uploadDisplay.isUploadField,
    uploadDownloadRecord: uploadDisplay.downloadRecord,
    uploadDownloadName: uploadDisplay.downloadName,
    uploadDownloadHref: uploadDisplay.downloadHref,
    uploadDownloadHrefFromValue: uploadDisplay.downloadHrefFromValue
  }
}
