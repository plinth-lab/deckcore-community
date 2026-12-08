import type { FlowDeskField } from '../schema/types'
import type { FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export type StructuredRowsPresentationMode = 'card' | 'table' | 'json' | 'csv'

export interface StructuredRowsPresentationModeContext {
  modes: Record<string, StructuredRowsPresentationMode>
  values: Record<string, unknown>
  fixed: (field: FlowDeskField) => boolean
  hasDraft: (field: FlowDeskField) => boolean
  ensureCsv: (field: FlowDeskField) => void
  resetCsv: (field: FlowDeskField) => void
  displayFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  parseRows: (text: string, fields: FlowDeskStructuredRowField[]) => RowRecord[]
  cleanRow: (field: FlowDeskField, row: RowRecord) => RowRecord
  csvTexts: Record<string, string>
  csvBaseRows: Record<string, RowRecord[]>
  warning: (message: string) => void
}

/** Owns display-mode transitions and guards against losing temporary grid columns. */
export function useStructuredRowsPresentationMode(context: StructuredRowsPresentationModeContext) {
  function isMode(mode: unknown): mode is StructuredRowsPresentationMode {
    return mode === 'table' || mode === 'json' || mode === 'csv'
  }

  function defaultMode(field: FlowDeskField): StructuredRowsPresentationMode {
    const mode = field.structuredRows?.defaultMode || field.structuredRows?.presentation
    if ((mode === 'json' || mode === 'csv') && !context.fixed(field)) return mode
    return 'table'
  }

  function mode(field: FlowDeskField): StructuredRowsPresentationMode {
    const current = context.modes[field.key]
    return isMode(current) ? current : defaultMode(field)
  }

  function setMode(field: FlowDeskField, modeValue: string | number | boolean) {
    const nextMode = isMode(modeValue) ? modeValue : 'table'
    if (context.fixed(field) && (nextMode === 'json' || nextMode === 'csv')) return
    if (nextMode !== 'table' && context.hasDraft(field)) {
      context.warning('临时列仅用于复制粘贴，请先将数据移入业务列或清空临时列')
      return
    }
    if (nextMode === 'csv') {
      context.resetCsv(field)
    } else {
      delete context.csvTexts[field.key]
      delete context.csvBaseRows[field.key]
    }
    context.modes[field.key] = nextMode
  }

  function updateCsv(field: FlowDeskField, text: string) {
    if (context.fixed(field)) return
    if (mode(field) === 'json') {
      context.csvTexts[field.key] = text
      const trimmed = text.trim()
      if (!trimmed) {
        context.values[field.key] = []
        return
      }
      try {
        const parsed = JSON.parse(trimmed)
        if (
          Array.isArray(parsed)
          && parsed.every((item) => item && typeof item === 'object' && !Array.isArray(item))
        ) {
          context.values[field.key] = parsed.map((row) => context.cleanRow(field, { ...(row as RowRecord) }))
        }
      } catch {
        // Keep raw JSON draft while user is typing invalid syntax; do not wipe table rows.
      }
      return
    }
    context.ensureCsv(field)
    context.csvTexts[field.key] = text
    const fields = context.displayFields(field)
    const baseRows = context.csvBaseRows[field.key] || []
    context.values[field.key] = context.parseRows(text, fields).map((row, index) => context.cleanRow(field, {
      ...(baseRows[index] || {}),
      ...row
    }))
  }

  return { isMode, defaultMode, mode, setMode, updateCsv }
}
