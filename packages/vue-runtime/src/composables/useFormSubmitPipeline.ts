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
  firstInvalidFieldKey?: () => string | undefined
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
  function escapeSelector(value: string) {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
      return CSS.escape(value)
    }
    return value.replace(/["\\]/g, '\\$&')
  }

  function fieldKeyFromInvalidItem(item: HTMLElement): string {
    const explicitKey = item.getAttribute('data-field-key') || ''
    if (explicitKey) {
      return explicitKey
    }
    const namedControl = item.querySelector<HTMLElement>('[name^="form["]')
    const name = namedControl?.getAttribute('name') || ''
    const nameMatch = name.match(/^form\[(.*)\]$/)
    if (nameMatch?.[1]) {
      return nameMatch[1]
    }
    const identifiedControl = item.querySelector<HTMLElement>('[id^="fd-form-"]')
    const id = identifiedControl?.id || ''
    return id.startsWith('fd-form-') ? id.slice('fd-form-'.length) : ''
  }

  function findInvalidFieldRoot(fieldKey: string): HTMLElement | null {
    if (!fieldKey || typeof document === 'undefined') {
      return null
    }
    const keyed = document.querySelector<HTMLElement>(
      `[data-field-key="${escapeSelector(fieldKey)}"]`
    )
    if (keyed) {
      return keyed
    }
    const namedControl = document.querySelector<HTMLElement>(
      `[name="${escapeSelector(`form[${fieldKey}]`)}"]`
    )
    if (namedControl) {
      return namedControl.closest<HTMLElement>('.fd-form-item') || namedControl
    }
    const inputId = `fd-form-${fieldKey.replace(/[^a-zA-Z0-9_-]/g, '-')}`
    const identifiedControl = document.getElementById(inputId)
    if (identifiedControl) {
      return identifiedControl.closest<HTMLElement>('.fd-form-item') || identifiedControl
    }
    return null
  }

  function focusFirstInvalidField() {
    if (typeof document === 'undefined') {
      return
    }
    const firstInvalidItem = document.querySelector<HTMLElement>(
      '.fd-form-dialog__body .fd-form-item--validation-error'
    ) || document.querySelector<HTMLElement>('.fd-form-item--validation-error')
    const explicitKey = context.firstInvalidFieldKey?.() || ''
    const fieldKey = explicitKey || (firstInvalidItem ? fieldKeyFromInvalidItem(firstInvalidItem) : '')
    const fieldRoot = findInvalidFieldRoot(fieldKey) || firstInvalidItem
    if (!fieldRoot) {
      return
    }
    const focusTarget = fieldRoot.matches('input, select, textarea, button, [contenteditable="true"], [tabindex]')
      ? fieldRoot
      : fieldRoot.querySelector<HTMLElement>([
        'input:not([disabled])',
        'select:not([disabled])',
        'textarea:not([disabled])',
        'button:not([disabled])',
        '[contenteditable="true"]',
        '[tabindex]:not([tabindex="-1"])'
      ].join(', '))
    if (!focusTarget) {
      fieldRoot.scrollIntoView({ behavior: 'smooth', block: 'center' })
      return
    }
    focusTarget.scrollIntoView({ behavior: 'smooth', block: 'center' })
    focusTarget.focus()
  }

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
      // Vue schedules its render flush before this microtask, so the validation DOM exists when focus runs.
      queueMicrotask(focusFirstInvalidField)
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
