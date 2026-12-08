import type { FlowDeskColumn } from '../schema/types'

/** Serialize visible report columns and all rows, including summaries, as spreadsheet-safe CSV. */
export function buildReportCsv(rows: readonly Record<string, unknown>[], columns: readonly FlowDeskColumn[]): string {
  const selected = columns.filter((column) => column.type !== 'actions')
  const lines = [
    selected.map((column) => csvCell(column.title)).join(','),
    ...rows.map((row) => selected.map((column) => csvCell(reportCell(row[column.key], column))).join(','))
  ]
  return `\uFEFF${lines.join('\r\n')}`
}

function reportCell(value: unknown, column: FlowDeskColumn): string {
  if (column.type === 'multiline') {
    const record = value && typeof value === 'object' ? value as Record<string, unknown> : {}
    const entries = Object.entries(column.metricLines || {})
    const labels = entries.length ? entries : Object.keys(record).map((key) => [key, key])
    return labels.map(([key, label], index) => {
      const item = Array.isArray(record) ? record[index] : record[key]
      return `${label}: ${item == null ? '' : String(item)}`
    }).join('\n')
  }
  if (value == null) return ''
  if (Array.isArray(value)) return value.map((item) => String(item)).join(', ')
  if (typeof value === 'object') {
    const record = value as Record<string, unknown>
    return record.text != null ? String(record.text) : JSON.stringify(value)
  }
  if (column.type === 'html') {
    const document = new DOMParser().parseFromString(String(value), 'text/html')
    return (document.body.textContent || '').trim()
  }
  return String(value)
}

function csvCell(value: unknown): string {
  let text = String(value ?? '')
  const probe = text.replace(/^[\x00-\x20\x7f]+/, '')
  if (/^[=+@]/.test(probe) || (probe.startsWith('-') && !/^-\d+(?:\.\d+)?%?$/.test(probe))) {
    text = `'${text}`
  }
  return `"${text.replace(/"/g, '""')}"`
}
