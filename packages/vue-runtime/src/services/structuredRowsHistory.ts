export interface StructuredRowsHistory {
  record: (fieldKey: string) => void
  undo: (fieldKey: string) => boolean
  redo: (fieldKey: string) => boolean
  clear: (fieldKey?: string) => void
}

type Snapshot = { past: unknown[][]; future: unknown[][] }

function clone(value: unknown) {
  return value === undefined ? undefined : JSON.parse(JSON.stringify(value))
}

/** Keeps bounded, field-scoped value snapshots for local grid undo/redo only. */
export function createStructuredRowsHistory(values: Record<string, unknown>, limit = 100): StructuredRowsHistory {
  const stacks: Record<string, Snapshot> = {}
  function stack(fieldKey: string) { return stacks[fieldKey] ||= { past: [], future: [] } }
  function record(fieldKey: string) {
    const current = clone(values[fieldKey])
    const target = stack(fieldKey)
    if (JSON.stringify(target.past[target.past.length - 1]) === JSON.stringify(current)) return
    target.past.push(current as unknown[])
    if (target.past.length > limit) target.past.splice(0, target.past.length - limit)
    target.future.length = 0
  }
  function undo(fieldKey: string) {
    const target = stack(fieldKey)
    if (!target.past.length) return false
    target.future.push(clone(values[fieldKey]) as unknown[])
    values[fieldKey] = clone(target.past.pop())
    return true
  }
  function redo(fieldKey: string) {
    const target = stack(fieldKey)
    if (!target.future.length) return false
    target.past.push(clone(values[fieldKey]) as unknown[])
    values[fieldKey] = clone(target.future.pop())
    return true
  }
  function clear(fieldKey?: string) {
    if (fieldKey) delete stacks[fieldKey]
    else Object.keys(stacks).forEach(key => delete stacks[key])
  }
  return { record, undo, redo, clear }
}
