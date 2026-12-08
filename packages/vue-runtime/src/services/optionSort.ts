import type { FlowDeskOption, FlowDeskOptionSortMode } from '../schema/types'

function compareOptionValues(left: string, right: string): number {
  return left.localeCompare(right, undefined, { numeric: true, sensitivity: 'base' })
}

/**
 * Recursively sort selector options according to schema `optionSort`.
 *
 * Returns the original array reference untouched when `mode` is unset or `'none'`
 * so semantic/static option lists keep their declared business order with zero overhead.
 */
export function sortOptionItems(
  options: FlowDeskOption[],
  mode?: FlowDeskOptionSortMode
): FlowDeskOption[] {
  if (!mode || mode === 'none' || options.length <= 1) {
    return options
  }
  const byLabel = mode === 'label_asc' || mode === 'label_desc'
  const desc = mode === 'value_desc' || mode === 'label_desc'
  const sorted = options.map((item) => (
    item.children && item.children.length > 1
      ? { ...item, children: sortOptionItems(item.children, mode) }
      : item
  ))
  sorted.sort((a, b) => {
    const left = String(byLabel ? (a.label ?? '') : (a.value ?? ''))
    const right = String(byLabel ? (b.label ?? '') : (b.value ?? ''))
    const delta = compareOptionValues(left, right)
    return desc ? -delta : delta
  })
  return sorted
}
