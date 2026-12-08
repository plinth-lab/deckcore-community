import type { FlowDeskField } from '../schema/types'

export interface FormSubmitBlock {
  field: FlowDeskField
  message: string
}

export interface FormSubmitPipelineContext<TPayload> {
  loading: () => boolean
  loadingError: () => string
  structuredDraft: () => FlowDeskField | undefined
  blockedDerivation: () => { status: 'pending' | 'error'; message: string } | undefined
  blockedUpload: () => FormSubmitBlock | undefined
  lookupDisabled: () => boolean
  lookupStatusText: () => string
  validateFields: () => string
  validationErrorCount: () => number
  validateStructuredRows: () => string
  buildPayload: () => TPayload
  shouldConfirmDiff: () => boolean
  buildDiffChanges: (payload: TPayload) => Array<{ key: string; label: string; oldText: string; newText: string }>
  showDiffConfirm: (payload: TPayload, changes: Array<{ key: string; label: string; oldText: string; newText: string }>) => void
  emitSubmit: (payload: TPayload) => void
  warning: (message: string) => void
  error: (message: string) => void
  info: (message: string) => void
  fieldLabel: (field: FlowDeskField) => string
}

/** Keeps submit blockers in their established order without taking payload ownership. */
export function useFormSubmitPipeline<TPayload>(context: FormSubmitPipelineContext<TPayload>) {
  function submit() {
    if (context.loading() || context.loadingError()) return
    const draft = context.structuredDraft()
    if (draft) {
      context.warning(`${context.fieldLabel(draft)}：临时列有未绑定数据，请移入业务列或清空后提交；临时列不会保存`)
      return
    }
    const derivation = context.blockedDerivation()
    if (derivation) {
      context.error(derivation.status === 'pending' ? '关联字段正在获取，请稍候' : `关联字段获取失败：${derivation.message}`)
      return
    }
    const upload = context.blockedUpload()
    if (upload) {
      context.error(upload.message)
      return
    }
    if (context.lookupDisabled()) {
      context.warning(context.lookupStatusText())
      return
    }
    const validationError = context.validateFields()
    if (validationError) {
      const count = context.validationErrorCount()
      context.error(count > 1 ? `还有 ${count} 项必填未填写` : validationError)
      return
    }
    const structuredRowsError = context.validateStructuredRows()
    if (structuredRowsError) {
      context.error(structuredRowsError)
      return
    }
    const payload = context.buildPayload()
    if (context.shouldConfirmDiff()) {
      const changes = context.buildDiffChanges(payload)
      if (!changes.length) {
        context.info('没有可保存的改动')
        return
      }
      context.showDiffConfirm(payload, changes)
      return
    }
    context.emitSubmit(payload)
  }

  return { submit }
}
