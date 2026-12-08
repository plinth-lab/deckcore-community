import type { FlowDeskAction } from '../schema/types'

export type OperationTableRow = Record<string, unknown>

export interface FlowDeskOperationTableSelectionContext {
  rows: () => OperationTableRow[]
  selectionKey: () => string | string[]
}

export interface FlowDeskOperationSelectionPayload {
  selected_ids: unknown[]
  selected_revisions?: Array<{ id: unknown; revision: unknown }>
}

/**
 * Owns remote operation-list selection serialization only.
 * It deliberately does not expose local cell writes, clipboard parsing, row insertion,
 * or form structuredRows behavior; server actions receive stable identifiers and optional
 * revision snapshots so the page can enforce its own permission and concurrency policy.
 */
export function useDeckCoreOperationTableSelection(context: FlowDeskOperationTableSelectionContext) {
  function selectionValue(row: OperationTableRow, key: string | string[]) {
    if (Array.isArray(key)) {
      return key.reduce<Record<string, unknown>>((record, part) => {
        record[part] = row[part]
        return record
      }, {})
    }
    return row[key]
  }

  function payload(): FlowDeskOperationSelectionPayload {
    const rows = context.rows()
    const key = context.selectionKey()
    const selectedIds = rows
      .map(row => selectionValue(row, key))
      .filter(value => value !== undefined && value !== null && value !== '')
    const selectedRevisions = rows
      .map(row => ({ id: selectionValue(row, key), revision: row.revision }))
      .filter(item => item.id !== undefined && item.id !== null && item.id !== '' && item.revision !== undefined)

    return {
      selected_ids: selectedIds,
      ...(selectedRevisions.length > 0 ? { selected_revisions: selectedRevisions } : {})
    }
  }

  function formValues(action: FlowDeskAction): FlowDeskOperationSelectionPayload & { __fd_selected_rows?: OperationTableRow[] } {
    if (action.requiresSelection !== true) {
      return { selected_ids: [] }
    }
    return {
      ...payload(),
      // Batch forms may preview visible rows; the submit owner strips this internal snapshot.
      __fd_selected_rows: context.rows().map(row => ({ ...row }))
    }
  }

  return {
    selectionValue,
    payload,
    formValues,
    hasSelection: () => context.rows().length > 0
  }
}
