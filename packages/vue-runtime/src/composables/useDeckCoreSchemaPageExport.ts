/** Owns schema-page export auditing, result snapshots and browser downloads. */
import { flowDeskMessage } from '../services/flowDeskAlert'
import type {
  FlowDeskAction,
  FlowDeskColumn,
  FlowDeskExportColumn,
  FlowDeskPageSchema
} from '../schema/types'
import {
  assertFlowDeskFileResponse,
  flowDeskErrorMessage,
  flowDeskResponseError,
  isAuthExpiredError
} from '../services/http'
import { buildSearchRequestValues, normalizeSearchFilters } from '../services/searchFilters'
import { downloadReportExcel } from '../services/reportExcelExporter'
import {
  assertClientExportRowLimit as assertExportRowLimit,
  clientExportRowCount,
  downloadReportCsv,
  exportResponseFileName as resolveExportResponseFileName,
  normalizeExportFormat,
  safeExportFileName,
  serializeExportFormValue,
  triggerExportDownload
} from '../services/schemaPageExport'
import type { useDeckCoreOperationTableSelection } from './useDeckCoreOperationTableSelection'
import type { Ref } from 'vue'

export interface DeckCoreSchemaPageExportOptions {
  schema: Ref<FlowDeskPageSchema | null>
  filters: Record<string, unknown>
  fullySelectedFilterKeys: Ref<string[]>
  orderedColumns: Readonly<Ref<FlowDeskColumn[]>>
  visibleColumnKeys: Readonly<Ref<string[]>>
  selectedRows: Ref<Record<string, unknown>[]>
  displayRows: Readonly<Ref<Record<string, unknown>[]>>
  clientResultMode: Readonly<Ref<boolean>>
  serverSortEnabled: Readonly<Ref<boolean>>
  sortState: {
    key: string
    order: 'asc' | 'desc' | ''
  }
  pagination: {
    page: number
    pageSize: number
  }
  loading: Ref<boolean>
  operationTableSelection: ReturnType<typeof useDeckCoreOperationTableSelection>
  resultFilterSnapshot: () => {
    values: Record<string, unknown>
    normalized: string
  } | null
  disableRemote?: () => boolean
}

export interface DeckCoreSchemaPageExportReturn {
  exportRows: (action: FlowDeskAction) => Promise<void>
}

/**
 * Audits and downloads client-rendered reports or server-generated exports.
 * Receives current table/filter/selection state and a getter for the last successful query snapshot.
 * Returns the export action handler, preserving the audited rows while requests are pending.
 */
export function useDeckCoreSchemaPageExport(options: DeckCoreSchemaPageExportOptions): DeckCoreSchemaPageExportReturn {
  const {
    schema,
    filters,
    fullySelectedFilterKeys,
    orderedColumns,
    visibleColumnKeys,
    selectedRows,
    displayRows,
    clientResultMode,
    serverSortEnabled,
    sortState,
    pagination,
    loading,
    operationTableSelection
  } = options

  async function downloadCurrentRows(action: FlowDeskAction, snapshot: {
    rows: Record<string, unknown>[]
    columns: FlowDeskColumn[]
    title: string
  }) {
    const format = normalizeExportFormat(action.exportFormat)
    if (format === 'csv') {
      downloadReportCsv(snapshot.rows, snapshot.columns, safeExportFileName(`${snapshot.title}.csv`))
      return
    }
    await downloadReportExcel(snapshot.rows, snapshot.columns, safeExportFileName(`${snapshot.title}.xlsx`))
  }

  function assertClientExportRowLimit(rowCount: number) {
    assertExportRowLimit(rowCount, schema.value?.table.export?.maxRows)
  }

  /** Client-rendered reports still require the server audit gate before data leaves the browser. */
  async function requestClientResultExportAudit(action: FlowDeskAction, rowCount: number) {
    const exportApi = schema.value?.api.export
    if (!exportApi) {
      throw new Error('当前报表未配置导出审计接口')
    }
    const resultFilterSnapshot = options.resultFilterSnapshot()
    if (!resultFilterSnapshot) {
      throw new Error('请先成功查询后再导出')
    }
    const payload = {
      ...buildExportLogPayload(action, resultFilterSnapshot),
      __fd_audit_only: '1',
      __fd_export_row_count: rowCount
    }
    const body = new URLSearchParams()
    Object.entries(payload).forEach(([key, value]) => {
      body.set(key, serializeExportFormValue(key, value))
    })
    const response = await fetch(exportApi, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
      },
      body: body.toString()
    })
    const envelope = await response.clone().json().catch(() => null) as { ret?: number } | null
    if (!response.ok || envelope?.ret !== 1) {
      throw await flowDeskResponseError(response)
    }
  }

  async function requestExportLog(action: FlowDeskAction) {
    if (!schema.value?.api.export) {
      flowDeskMessage.success('已提交导出任务')
      return
    }

    loading.value = true
    try {
      await fetchExportFile(action)
      flowDeskMessage.success('导出完成')
    } catch (err) {
      if (!isAuthExpiredError(err)) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '导出失败'))
      }
    } finally {
      loading.value = false
    }
  }

  async function fetchExportFile(action: FlowDeskAction) {
    const exportApi = schema.value?.api.export
    if (!exportApi) {
      return
    }

    const payload = {
      ...buildExportLogPayload(action),
      __fd_export_format: normalizeExportFormat(action.exportFormat),
      __fd_download: '1'
    }
    const body = new URLSearchParams()
    Object.entries(payload).forEach(([key, value]) => {
      body.set(key, serializeExportFormValue(key, value))
    })

    const response = await fetch(exportApi, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
      },
      body: body.toString()
    })
    await assertFlowDeskFileResponse(response)

    const blob = await response.blob()
    triggerExportDownload(blob, resolveExportResponseFileName(response, schema.value?.page.title || 'flowdesk-export'))
  }

  function buildExportLogPayload(action: FlowDeskAction, resultFilters?: {
    values: Record<string, unknown>
    normalized: string
  }) {
    const rowKey = schema.value?.table.rowKey || 'id'
    const requestFilters = resultFilters ? resultFilters.values : schema.value
      ? buildSearchRequestValues(schema.value.filters, filters, fullySelectedFilterKeys.value)
      : { ...filters }
    const exportColumns: FlowDeskExportColumn[] = orderedColumns.value
      .filter((column) => visibleColumnKeys.value.includes(column.key))
      .map((column) => ({
        key: column.key,
        title: column.title,
        type: column.type,
        ...(column.export ? { export: column.export } : {})
      }))
    return {
      ...requestFilters,
      ...(serverSortEnabled.value && sortState.key && sortState.order ? {
        sort_field: sortState.key,
        sort_order: sortState.order
      } : {}),
      __fd_filters: resultFilters ? resultFilters.normalized : schema.value ? JSON.stringify(normalizeSearchFilters(schema.value.filters, requestFilters)) : '[]',
      __fd_columns: visibleColumnKeys.value,
      __fd_export_columns: exportColumns,
      __fd_export_title: schema.value?.page.title || '',
      __fd_export_format: normalizeExportFormat(action.exportFormat),
      __fd_row_key: rowKey,
      __fd_selected_rows: selectedRows.value
        .map((row) => operationTableSelection.selectionValue(row, rowKey))
        .filter((value) => value !== undefined && value !== null && value !== ''),
      __fd_action: action.key,
      page: pagination.page,
      pageSize: pagination.pageSize
    }
  }

  async function exportRows(action: FlowDeskAction) {
    if (options.disableRemote?.()) {
      // Playground 本地沙盒模式下直接导出前端表格快照，跳过后端审计接口。
      try {
        const currentRows = displayRows.value
        const snapshot = JSON.parse(JSON.stringify({
          rows: currentRows,
          columns: orderedColumns.value.filter(
            (column) => visibleColumnKeys.value.includes(column.key) && column.type !== 'actions'
          ),
          title: schema.value?.page.title || 'flowdesk-playground-export'
        })) as {
          rows: Record<string, unknown>[]
          columns: FlowDeskColumn[]
          title: string
        }
        await downloadCurrentRows(action, snapshot)
        flowDeskMessage.success('沙盒导出完成')
      } catch (err) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '导出失败'))
      }
      return
    }
    if (clientResultMode.value) {
      try {
        const currentRows = displayRows.value
        const rowCount = clientExportRowCount(currentRows)
        assertClientExportRowLimit(rowCount)
        // The audit is asynchronous; later searches or edits must not change the audited download.
        const snapshot = JSON.parse(JSON.stringify({
          rows: currentRows,
          columns: orderedColumns.value.filter((column) => visibleColumnKeys.value.includes(column.key)),
          title: schema.value?.page.title || 'flowdesk-export'
        })) as {
          rows: Record<string, unknown>[]
          columns: FlowDeskColumn[]
          title: string
        }
        await requestClientResultExportAudit(action, rowCount)
        await downloadCurrentRows(action, snapshot)
        flowDeskMessage.success('导出完成')
      } catch (err) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '导出失败'))
      }
      return
    }
    await requestExportLog(action)
    return
  }

  return {
    exportRows
  }
}
