/**
 * Report display helpers shared by the table, chart, sort and Excel paths.
 */

const REPORT_WEEK_PATTERN = /^(\d{4})-W(\d{1,2})$/

/**
 * Render report week keys as business-facing labels while preserving the key.
 *
 * `2026-W34` must stay intact in row payloads and SQL because server-side
 * maturity bucketing parses the ISO week key; only presentation converts it.
 */
export function reportDisplayLabel(value: unknown) {
  const text = String(value ?? '')
  const match = REPORT_WEEK_PATTERN.exec(text)
  return match ? `${match[1]}-${Number(match[2])}周` : text
}

/**
 * Format only scalar report values so structured link/detail cells stay intact.
 */
export function reportDisplayValue(value: unknown) {
  return typeof value === 'string' ? reportDisplayLabel(value) : value
}
