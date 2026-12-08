import type { FlowDeskField, FlowDeskForm } from '../schema/types'

export type FieldNoteAction = {
  type: 'tab' | 'form'
  tabId: string
  formKey?: string
  title?: string
  rowKey?: string
  rowKeyField?: string
  fields?: string[]
}

/** Owns label sizing and note-link payload projection for the form view. */
export function useFormDialogLabelBindings(context: Record<string, any>) {
  const c = context
  function fieldLabel(field: FlowDeskField) { return field.label || '' }
  function plainLabelText(label: string) { return c.fieldPresentation.plainLabelText(label) }
  function computedLabelWidth() {
    const labels = c.form()?.sections
      .flatMap((section: any) => c.visibleSectionFields(section.fields))
      .map((field: FlowDeskField) => plainLabelText(fieldLabel(field))) || []
    const maxLength = labels.reduce((max: number, label: string) => Math.max(max, label.length), 0)
    return Math.max(160, Math.min(360, maxLength * 14 + 36))
  }
  function noteActionRow(action: FieldNoteAction) {
    const row: Record<string, unknown> = {}
    const fieldKeys = action.fields?.length ? action.fields : Object.keys(c.values)
    fieldKeys.forEach((key: string) => { row[key] = c.values[key] })
    return row
  }
  function runFieldNoteAction(action: FieldNoteAction) {
    if (action.type === 'tab') {
      c.emit('open-schema-tab', { tabId: action.tabId, title: action.title })
      return
    }
    if (!action.formKey) return
    const row = noteActionRow(action)
    const rowKeySource = action.rowKey || (action.rowKeyField ? c.values[action.rowKeyField] : '')
    c.emit('open-schema-form-tab', {
      tabId: action.tabId,
      formKey: action.formKey,
      title: action.title || action.formKey,
      rowKey: String(rowKeySource || Date.now()),
      row
    })
  }
  return { fieldLabel, plainLabelText, computedLabelWidth, noteActionRow, runFieldNoteAction }
}
