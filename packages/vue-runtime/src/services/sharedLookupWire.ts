import type { FlowDeskOption } from '../schema/types'
import type { CascadingOptionRow } from './cascadingOptions'

/** Restore the configured presentation without transmitting a repeated value prefix. */
export function formatSharedLookupLabel(value: unknown, label: unknown, mode = 'label'): string {
  const valueText = value === undefined || value === null ? '' : String(value)
  if (valueText === '') return ''
  const labelText = label === undefined || label === null || label === '' ? valueText : String(label)
  if (mode === 'value') return valueText
  if (mode === 'value_label') return `[${valueText}]${labelText}`
  return labelText
}

/**
 * Decode one bounded dictionary-v1 frame into shared, immutable option objects.
 *
 * When an optional cross-frame `internPool` is supplied, repeated `(column, value)`
 * option objects are reused across every chunk in the stream to keep V8 heap compact.
 * Invalid node indexes or incomplete rows fail the whole snapshot instead of silently
 * publishing partial hierarchy data.
 */
export function decodeSharedLookupDictionaryFrame(
  columns: string[],
  displayOptions: Record<string, string>,
  nodes: unknown,
  relations: unknown,
  internPool?: Map<string, Map<string, FlowDeskOption>>
): CascadingOptionRow[] {
  if (!Array.isArray(nodes) || nodes.length !== columns.length || !Array.isArray(relations)) {
    throw new Error('选项字典分片格式无效')
  }
  const dictionaries: FlowDeskOption[][] = nodes.map((entries, columnIndex) => {
    if (!Array.isArray(entries)) throw new Error('选项字典格式无效')
    const columnKey = columns[columnIndex]
    const displayMode = displayOptions[columnKey]
    let columnPool = internPool?.get(columnKey)
    if (internPool && !columnPool) {
      columnPool = new Map<string, FlowDeskOption>()
      internPool.set(columnKey, columnPool)
    }
    return entries.map((entry) => {
      if (!Array.isArray(entry) || entry.length !== 2
        || (typeof entry[0] !== 'string' && typeof entry[0] !== 'number')
        || (typeof entry[1] !== 'string' && typeof entry[1] !== 'number')) {
        throw new Error('选项字典节点无效')
      }
      const value = entry[0]
      if (columnPool) {
        const key = String(value)
        const existing = columnPool.get(key)
        if (existing) {
          return existing
        }
        const created: FlowDeskOption = {
          value,
          label: formatSharedLookupLabel(value, entry[1], displayMode)
        }
        columnPool.set(key, created)
        return created
      }
      return {
        value,
        label: formatSharedLookupLabel(value, entry[1], displayMode)
      }
    })
  })
  return relations.map((relation) => {
    if (!Array.isArray(relation) || relation.length !== columns.length) {
      throw new Error('选项级联关系无效')
    }
    const row: CascadingOptionRow = {}
    relation.forEach((nodeIndex, columnIndex) => {
      if (!Number.isInteger(nodeIndex) || nodeIndex < 0 || nodeIndex >= dictionaries[columnIndex].length) {
        throw new Error('选项级联索引无效')
      }
      row[columns[columnIndex]] = dictionaries[columnIndex][nodeIndex]
    })
    return row
  })
}
