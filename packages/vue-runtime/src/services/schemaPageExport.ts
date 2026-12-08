import type { FlowDeskColumn } from '../schema/types'
import { buildReportCsv } from './reportCsvExporter'

export function normalizeExportFormat(format: unknown): 'excel' | 'csv' {
  return String(format || '').toLowerCase() === 'csv' ? 'csv' : 'excel'
}

export function ensureCsvExtension(fileName: string): string {
  const normalized = fileName.replace(/\.xlsx$/i, '').trim() || 'flowdesk-report'
  return /\.csv$/i.test(normalized) ? normalized : `${normalized}.csv`
}

export function clientExportRowCount(rows: readonly Record<string, unknown>[]): number {
  return rows.reduce((count, row) => (
    row.__fd_report_row_id === '__sum' ? count : count + 1
  ), 0)
}

export function assertClientExportRowLimit(rowCount: number, maxRowsRaw: unknown): void {
  const maxRows = Number(maxRowsRaw || 0)
  if (Number.isFinite(maxRows) && maxRows > 0 && rowCount > maxRows) {
    throw new Error(`导出数据超过 ${maxRows.toLocaleString('en-US')} 行安全上限，请缩小筛选范围后重试`)
  }
}

export function decodeExportFileName(value: string): string {
  const normalized = value.trim().replace(/^"|"$/g, '')
  if (!normalized) {
    return ''
  }
  try {
    return decodeURIComponent(normalized)
  } catch {
    return normalized
  }
}

export function safeExportFileName(value: string): string {
  const fileName = value.replace(/[\\/\r\n]/g, '_').trim()
  return fileName || 'flowdesk-export.xlsx'
}

export function exportResponseFileName(response: Response, fallbackTitle = 'flowdesk-export'): string {
  const disposition = response.headers.get('Content-Disposition') || ''
  const utf8Match = disposition.match(/filename\*\s*=\s*UTF-8''([^;]+)/i)
  const plainMatch = disposition.match(/filename\s*=\s*(?:"([^"]+)"|([^;]+))/i)
  const headerName = utf8Match?.[1] || plainMatch?.[1] || plainMatch?.[2] || ''
  return safeExportFileName(decodeExportFileName(headerName) || `${fallbackTitle || 'flowdesk-export'}.xlsx`)
}

export function triggerExportDownload(blob: Blob, fileName: string): void {
  const objectUrl = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = objectUrl
  link.download = fileName
  link.style.display = 'none'
  document.body.appendChild(link)
  link.click()
  window.setTimeout(() => {
    URL.revokeObjectURL(objectUrl)
    link.remove()
  }, 1000)
}

export function downloadReportCsv(
  rows: readonly Record<string, unknown>[],
  columns: readonly FlowDeskColumn[],
  fileName: string
): void {
  const blob = new Blob([buildReportCsv(rows, columns)], { type: 'text/csv;charset=utf-8' })
  triggerExportDownload(blob, ensureCsvExtension(fileName))
}

export function serializeExportFormValue(key: string, value: unknown): string {
  if (value === undefined || value === null) {
    return ''
  }
  if (key === '__fd_export_columns' || key === '__fd_filters' || key === '__fd_row_key' || key === '__fd_selected_rows') {
    return typeof value === 'string' ? value : JSON.stringify(value)
  }
  if (Array.isArray(value)) {
    return value.join(',')
  }
  if (typeof value === 'object') {
    return JSON.stringify(value)
  }
  return String(value)
}

export function downloadActionResult(result: Record<string, unknown>): void {
  const download = typeof result.download === 'object' && result.download !== null && !Array.isArray(result.download)
    ? (result.download as Record<string, unknown>)
    : undefined
  if (!download) {
    return
  }
  const contentBase64 = String(download.contentBase64 || '')
  if (!contentBase64) {
    return
  }
  const binary = window.atob(contentBase64)
  const bytes = new Uint8Array(binary.length)
  for (let index = 0; index < binary.length; index += 1) {
    bytes[index] = binary.charCodeAt(index)
  }
  const mime = String(download.mime || 'application/octet-stream')
  const fileName = safeExportFileName(String(download.fileName || 'flowdesk-download'))
  triggerExportDownload(new Blob([bytes], { type: mime }), fileName)
}
