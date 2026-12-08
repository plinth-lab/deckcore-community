/**
 * Audit field comparison and readable value formatting for timeline consumers.
 * Fields remain top-level rows; nested JSON values are compared structurally.
 * The comparison deliberately ignores object key insertion order while retaining
 * array order, array holes and the distinction between a missing and empty field.
 * Cyclic snapshots are tolerated for callers holding in-memory draft state.
 */

/** One field's presence and value transition in an audit snapshot. */
export interface FieldDiffItem {
  key: string
  label: string
  kind: 'added' | 'removed' | 'changed' | 'unchanged'
  before: unknown
  after: unknown
}

/** An immutable audit event supplied by the owning page or service. */
export interface AuditTimelineEntry {
  id: string | number
  actor: string
  action: string
  timestamp: string
  summary?: string
  tone?: 'default' | 'primary' | 'success' | 'warning' | 'danger'
  before?: Record<string, unknown>
  after?: Record<string, unknown>
}

function hasOwn(value: object, key: string): boolean {
  return Object.prototype.hasOwnProperty.call(value, key)
}

function deepEqual(
  left: unknown,
  right: unknown,
  ancestors = new Map<object, object>()
): boolean {
  if (Object.is(left, right)) {
    return true
  }
  if (left === null || right === null || typeof left !== 'object' || typeof right !== 'object') {
    return false
  }
  if (left instanceof Date || right instanceof Date) {
    return left instanceof Date && right instanceof Date
      && Object.is(left.getTime(), right.getTime())
  }
  if (Array.isArray(left) !== Array.isArray(right)) {
    return false
  }
  if (Array.isArray(left) && Array.isArray(right) && left.length !== right.length) {
    return false
  }
  // Follow active ancestor pairs so cyclic input cannot overflow the call stack.
  if (ancestors.has(left)) {
    return ancestors.get(left) === right
  }
  if ([...ancestors.values()].includes(right)) {
    return false
  }
  const leftKeys = Object.keys(left).sort()
  const rightKeys = Object.keys(right).sort()
  if (leftKeys.length !== rightKeys.length) {
    return false
  }
  ancestors.set(left, right)
  const leftRecord = left as Record<string, unknown>
  const rightRecord = right as Record<string, unknown>
  const equal = leftKeys.every((key, index) => (
    key === rightKeys[index] && deepEqual(leftRecord[key], rightRecord[key], ancestors)
  ))
  ancestors.delete(left)
  return equal
}

/**
 * Compare own enumerable fields with deterministic, locale-independent key order.
 * Presence is distinct from undefined, so newly added empty fields remain visible.
 */
export function computeFieldDiffs(
  before: Record<string, unknown> = {},
  after: Record<string, unknown> = {},
  fieldLabels: Record<string, string> = {}
): FieldDiffItem[] {
  const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])].sort()
  return keys.map((key) => {
    const existed = hasOwn(before, key)
    const exists = hasOwn(after, key)
    let kind: FieldDiffItem['kind'] = 'unchanged'
    if (!existed) {
      kind = 'added'
    } else if (!exists) {
      kind = 'removed'
    } else if (!deepEqual(before[key], after[key])) {
      kind = 'changed'
    }
    return {
      key,
      label: hasOwn(fieldLabels, key) ? fieldLabels[key] : key,
      kind,
      before: existed ? before[key] : undefined,
      after: exists ? after[key] : undefined
    }
  })
}

function stableValue(value: unknown, ancestors: Set<object>): unknown {
  if (typeof value === 'bigint') {
    return `${value}n`
  }
  if (value === undefined) {
    return '[undefined]'
  }
  if (typeof value !== 'object' || value === null) {
    return value
  }
  if (value instanceof Date) {
    return Number.isNaN(value.getTime()) ? 'Invalid Date' : value.toISOString()
  }
  if (ancestors.has(value)) {
    return '[Circular]'
  }
  ancestors.add(value)
  const result: unknown = Array.isArray(value)
    ? value.map((item) => stableValue(item, ancestors))
    : Object.fromEntries(Object.keys(value).sort().map((key) => [
      key,
      stableValue((value as Record<string, unknown>)[key], ancestors)
    ]))
  ancestors.delete(value)
  return result
}

/** Format display text only; callers must render it as text rather than HTML. */
export function formatDiffValue(value: unknown): string {
  if (value === undefined) {
    return '—'
  }
  if (value === null) {
    return 'null'
  }
  if (typeof value === 'string') {
    return value === '' ? '（空字符串）' : value
  }
  if (typeof value !== 'object') {
    return String(value)
  }
  return JSON.stringify(stableValue(value, new Set()), null, 2)
}
