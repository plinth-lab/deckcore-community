import type { FlowDeskOption } from '../schema/types'

export const FD_SELECT_ALL_VALUE = '__fd_all__'

/** Prefix reserved for the compact 'all minus excluded' markers kept in the model. */
export const FD_SELECT_EXCLUDE_PREFIX = '__fd_exclude__'

/** True when a value is a compact exclusion marker (e.g. '__fd_exclude__ad-2'). */
export function isExcludedSelectValue(value: unknown): boolean {
  return typeof value === 'string' && value.startsWith(FD_SELECT_EXCLUDE_PREFIX)
}

/** Wrap a leaf value into the compact exclusion marker used by the all-minus model. */
export function excludeSelectValue(value: string | number): string {
  return `${FD_SELECT_EXCLUDE_PREFIX}${value}`
}

/** Unwrap the exclusion markers present in a model into their underlying leaf values. */
export function excludedSelectValues(value: unknown): Array<string | number> {
  if (!Array.isArray(value)) {
    return []
  }
  return value
    .filter(isExcludedSelectValue)
    .map((item) => (item as string).slice(FD_SELECT_EXCLUDE_PREFIX.length))
}

/** True when the model carries at least one compact exclusion marker. */
export function hasExclusionValues(value: unknown): boolean {
  return Array.isArray(value) && value.some(isExcludedSelectValue)
}

/** Detect the framework semantic all marker without expanding large option trees. */
export function hasSelectAllValue(value: unknown): boolean {
  return Array.isArray(value) && value.some(item => String(item) === FD_SELECT_ALL_VALUE)
}

/** Flattened group label and leaf values used by multi-select summaries. */
export interface SelectDisplayGroup {
  label: string
  value: string | number
  children: FlowDeskOption[]
}

/** Compact input display state for all-selected, group-selected and ordinary values. */
export interface SelectDisplayState {
  values: Array<string | number>
  allValues: Array<string | number>
  allSelected: boolean
  exclusionValues: Array<string | number>
  displayLabels: string[]
  displayItems: Array<{
    label: string
    values: Array<string | number>
  }>
  groups: SelectDisplayGroup[]
}

/** Minimal selectable item used by virtual option panels. */
export interface SelectDisplayItem {
  label: string
  values: Array<string | number>
}

/** Filtered option slice plus the scroll index that should be brought into view. */
export interface VisibleSelectDisplayItems<T extends SelectDisplayItem = SelectDisplayItem> {
  visibleItems: T[]
  hiddenCount: number
}

/** Return all leaf options while preserving declaration order. */
export function flattenOptions(options: FlowDeskOption[] = []): FlowDeskOption[] {
  if (!Array.isArray(options)) {
    return []
  }
  return options.flatMap((option) => option.children?.length ? flattenOptions(option.children) : [option])
}

const disabledOptionKeys = new WeakMap<FlowDeskOption[], Set<string>>()

/** Preserve selected disabled leaves; cache by immutable option-tree identity. */
export function retainDisabledOptionValues(
  currentValue: unknown,
  nextValue: Array<string | number>,
  options: FlowDeskOption[]
): Array<string | number> {
  const current = normalizeSelectValues(currentValue)
  if (!current.length) return nextValue
  let disabled = disabledOptionKeys.get(options)
  if (!disabled) {
    disabled = new Set<string>()
    const visit = (items: FlowDeskOption[]) => items.forEach((option) => {
      if (option.children?.length) visit(option.children)
      else if (option.disabled === true) disabled!.add(String(option.value))
    })
    visit(options)
    disabledOptionKeys.set(options, disabled)
  }
  if (!disabled.size) return nextValue
  const next = [...nextValue]
  const present = new Set(next.map(String))
  current.forEach((value) => {
    const key = String(value)
    if (disabled!.has(key) && !present.has(key)) {
      next.push(value)
      present.add(key)
    }
  })
  return next
}

/** Flatten one checkbox-group level in order without argument-count limits. */
export function flattenCheckboxGroupOptions(options: FlowDeskOption[]): FlowDeskOption[] {
  const result: FlowDeskOption[] = []
  options.forEach((option) => {
    if (option.children?.length) {
      option.children.forEach((child) => result.push(child))
    } else {
      result.push(option)
    }
  })
  return result
}

/** Keep mandatory options visible while placing them after selectable options at every tree level. */
export function moveDisabledOptionsLast(options: FlowDeskOption[] = []): FlowDeskOption[] {
  // Shared advertising lists are flat and normally contain no disabled items.
  // Preserve their identity instead of copying and sorting hundreds of thousands
  // of entries each time a fresh snapshot becomes available.
  if (!options.some((option) => option.disabled === true || Boolean(option.children?.length))) {
    return options
  }
  return options
    .map((option) => option.children?.length
      ? { ...option, children: moveDisabledOptionsLast(option.children) }
      : option)
    .sort((left, right) => Number(left.disabled === true) - Number(right.disabled === true))
}

/** Project grouped options into labels and their selectable leaf values. */
export function optionGroups(options: FlowDeskOption[] = []): SelectDisplayGroup[] {
  return options
    .filter((option) => option.children?.length)
    .map((option) => ({
      label: option.label,
      value: option.value,
      children: flattenOptions(option.children || [])
    }))
}

/** Create a stable signature used to invalidate stale select display caches. */
export function optionTreeSignature(options: FlowDeskOption[] = []): string {
  return JSON.stringify(options.map((option) => optionSignature(option)))
}

function optionSignature(option: FlowDeskOption): unknown {
  return [
    option.value,
    option.label,
    option.disabled === true ? 1 : 0,
    option.children?.length ? option.children.map((child) => optionSignature(child)) : []
  ]
}

/** Normalize scalar/array values to unique string-or-number option identities. */
export function normalizeSelectValues(value: unknown): Array<string | number> {
  if (typeof value === 'string') {
    return value
      .split(/[,|\n\t]+/)
      .map((item) => item.trim())
      .filter((item) => item !== '' && item !== FD_SELECT_ALL_VALUE)
  }
  if (!Array.isArray(value)) {
    return []
  }
  return value
    .filter((item): item is string | number => typeof item === 'string' || typeof item === 'number')
    .filter((item) => item !== FD_SELECT_ALL_VALUE)
}

/** Toggle a leaf value without collapsing or performing a second tree action. */
export function nextMultiSelectValues(
  value: unknown,
  options: FlowDeskOption[] = [],
  currentValue?: unknown
): Array<string | number> {
  const allValues = flattenOptions(options)
    .filter((option) => option.disabled !== true)
    .map((option) => option.value)
  if (!Array.isArray(value)) {
    return []
  }
  const nextHasAll = value.some((item) => String(item) === FD_SELECT_ALL_VALUE)
  const previouslyAll = buildSelectDisplayState(currentValue, options).allSelected
  const nextRealValues = normalizeTreeSelectValues(value, options)
    .filter((item) => !flattenOptions(options).some(option => option.disabled === true && String(option.value) === String(item)))
  if (previouslyAll && !nextHasAll && nextRealValues.length === allValues.length) {
    return []
  }
  if (nextHasAll && !previouslyAll) {
    return allValues
  }
  return nextRealValues
}

/** Toggle a tree node's selectable descendants while leaving expansion state unchanged. */
export function toggleMultiSelectNodeValue(
  value: unknown,
  option: FlowDeskOption,
  options: FlowDeskOption[] = []
): Array<string | number> {
  const current = normalizeTreeSelectValues(value, options)
  const currentSet = new Set(current.map(String))
  const allLeaves = flattenOptions(options)
  const selectableLeaves = allLeaves.filter((item) => item.disabled !== true)
  const allValues = selectableLeaves.map((item) => item.value)
  const optionValue = option.value
  const leavesByGroupValue = groupLeavesByValue(options)

  if (String(optionValue) === FD_SELECT_ALL_VALUE) {
    return allValues.length > 0 && allValues.every((item) => currentSet.has(String(item))) ? [] : allValues
  }

  const groupLeaves = (leavesByGroupValue.get(String(optionValue)) || [])
    .filter((item) => item.disabled !== true)
    .map((item) => item.value)
  if (groupLeaves.length > 0) {
    const allGroupSelected = groupLeaves.every((item) => currentSet.has(String(item)))
    if (allGroupSelected) {
      const groupLeafSet = new Set(groupLeaves.map(String))
      return current.filter((item) => !groupLeafSet.has(String(item)))
    }
    const next = current.slice()
    groupLeaves.forEach((item) => {
      if (!currentSet.has(String(item))) {
        currentSet.add(String(item))
        next.push(item)
      }
    })
    return next
  }

  const leaf = flattenOptions(options).find((item) => String(item.value) === String(optionValue))
  if (!leaf || leaf.disabled === true) {
    return current
  }
  if (currentSet.has(String(leaf.value))) {
    return current.filter((item) => String(item) !== String(leaf.value))
  }
  return [...current, leaf.value]
}

/** Remove group placeholders and retain only valid selected tree leaves. */
export function normalizeTreeSelectValues(value: unknown, options: FlowDeskOption[] = []): Array<string | number> {
  const leafValues = flattenOptions(options).map((option) => option.value)
  const leafValueSet = new Set(leafValues.map(String))
  const leavesByGroupValue = groupLeavesByValue(options)
  const selected = normalizeSelectValues(value)
  const nextValues: Array<string | number> = []
  const seen = new Set<string>()
  selected.forEach((item) => {
    if (leafValueSet.has(String(item))) {
      const matched = leafValues.find((leafValue) => String(leafValue) === String(item)) as string | number
      if (!seen.has(String(matched))) {
        seen.add(String(matched))
        nextValues.push(matched)
      }
      return
    }
    leavesByGroupValue.get(String(item))?.forEach((leaf) => {
      if (!seen.has(String(leaf.value))) {
        seen.add(String(leaf.value))
        nextValues.push(leaf.value)
      }
    })
  })
  return nextValues
}

/**
 * Build the top-level group-to-leaf index once so selecting a parent does not
 * repeatedly flatten a 100k+ option tree for every group lookup.
 */
function groupLeavesByValue(options: FlowDeskOption[]): Map<string, FlowDeskOption[]> {
  const index = new Map<string, FlowDeskOption[]>()
  if (!Array.isArray(options)) {
    return index
  }
  options.forEach((option) => {
    if (option.children?.length) {
      index.set(String(option.value), flattenOptions(option.children))
    }
  })
  return index
}

interface SelectDisplayDerivations {
  leafOptions: FlowDeskOption[]
  groups: SelectDisplayGroup[]
  allValues: Array<string | number>
  selectableKeys: Set<string>
  leavesByValue: Map<string, Array<{ option: FlowDeskOption, index: number }>>
}

const selectDisplayDerivations = new WeakMap<FlowDeskOption[], SelectDisplayDerivations>()

function selectDisplayDerived(options: FlowDeskOption[] = []): SelectDisplayDerivations {
  const cached = selectDisplayDerivations.get(options)
  if (cached) {
    return cached
  }
  const leafOptions = flattenOptions(options)
  const allValues: Array<string | number> = []
  const selectableKeys = new Set<string>()
  const leavesByValue = new Map<string, Array<{ option: FlowDeskOption, index: number }>>()
  leafOptions.forEach((option, index) => {
    const key = String(option.value)
    allValues.push(option.value)
    if (option.disabled !== true) selectableKeys.add(key)
    const matches = leavesByValue.get(key) || []
    matches.push({ option, index })
    leavesByValue.set(key, matches)
  })
  const derived = { leafOptions, groups: optionGroups(options), allValues, selectableKeys, leavesByValue }
  selectDisplayDerivations.set(options, derived)
  return derived
}

/** Build the consistent 'all/group/values' input summary shared by every select implementation. */
export function buildSelectDisplayState(value: unknown, options: FlowDeskOption[] = []): SelectDisplayState {
  const { groups, allValues, selectableKeys, leavesByValue } = selectDisplayDerived(options)
  const selected = normalizeSelectValues(value)
  const selectedSet = new Set(selected.map(String))
  // Virtual panels may retain only the all marker in the form model. Avoid a
  // leaf-by-leaf scan there, which is the slow path for 100k+ option sources.
  const allSelected = hasSelectAllValue(value)
    || (selectableKeys.size > 0 && selectedSet.size >= selectableKeys.size
      && [...selectableKeys].every((optionValue) => selectedSet.has(optionValue)))

  if (allSelected) {
    const exclusionValues = excludedSelectValues(value)
    const exclusionCount = exclusionValues.length
    const allSelectedLabel = exclusionCount > 0
      ? `全选+${allValues.length}（排除 ${exclusionCount}）`
      : `全选+${allValues.length}`
    const displayItems = exclusionCount > 0
      ? [{
          label: allSelectedLabel,
          values: exclusionValues.map((excluded) => excludeSelectValue(excluded))
        }]
      : [{
          label: allSelectedLabel,
          values: allValues
        }]
    return {
      values: selected,
      allValues,
      allSelected,
      exclusionValues,
      displayLabels: [allSelectedLabel],
      displayItems,
      groups
    }
  }

  const selectedGroups = groups
    .filter((group) => group.children.length > 0 && group.children.every((child) => selectedSet.has(String(child.value))))
  const groupLabels = selectedGroups.map((group) => group.label)
  const groupedValues = new Set(
    selectedGroups
      .flatMap((group) => group.children.map((child) => String(child.value)))
  )
  const selectedLeaves = [...selectedSet]
    .filter((key) => !groupedValues.has(key))
    .flatMap((key) => leavesByValue.get(key) || [])
    .sort((left, right) => left.index - right.index)
  const leafItems: SelectDisplayItem[] = selectedLeaves
    .map(({ option }) => ({
      label: option.label,
      values: [option.value]
    }))
  const pendingItems: SelectDisplayItem[] = selected
    .filter((value) => !leavesByValue.has(String(value)) && !isExcludedSelectValue(value))
    .map((value) => ({
      label: String(value),
      values: [value]
    }))
  const groupItems: SelectDisplayItem[] = selectedGroups.map((group) => ({
    label: group.label,
    values: group.children.map((child) => child.value)
  }))

  return {
    values: selected,
    allValues,
    allSelected,
    exclusionValues: [],
    displayLabels: [...groupLabels, ...leafItems.map((item) => item.label), ...pendingItems.map((item) => item.label)],
    displayItems: [...leafItems, ...groupItems, ...pendingItems],
    groups
  }
}

/** Match user input against option key, label and containing group label. */
export function optionMatchesQuery(option: FlowDeskOption, query: string, groupLabel = ''): boolean {
  const normalizedQuery = query.trim().toLowerCase()
  if (!normalizedQuery) {
    return true
  }
  return [
    option.label,
    String(option.value),
    groupLabel
  ].some((text) => text.toLowerCase().includes(normalizedQuery))
}

function estimateSelectTagWidth(item: SelectDisplayItem) {
  const labelWidth = Array.from(item.label).reduce((width, char) => {
    return width + (char.charCodeAt(0) > 255 ? 12 : 8)
  }, 0)
  return Math.min(132, Math.max(44, labelWidth + 18 + 10))
}

/** Filter and order a virtual panel while keeping a selected item reachable. */
export function buildVisibleSelectDisplayItems<T extends SelectDisplayItem>(
  items: T[],
  availableWidth = 180
): VisibleSelectDisplayItems<T> {
  if (items.length <= 1) {
    return {
      visibleItems: items,
      hiddenCount: 0
    }
  }

  const moreTagWidth = 42
  const safeWidth = Math.max(64, Number.isFinite(availableWidth) ? availableWidth : 180)
  const visibleItems: T[] = []
  let usedWidth = 0

  for (let index = 0; index < items.length; index += 1) {
    const remainingAfterThis = items.length - index - 1
    const reserveMoreWidth = remainingAfterThis > 0 ? moreTagWidth : 0
    const itemWidth = estimateSelectTagWidth(items[index])
    if (visibleItems.length > 0 && usedWidth + itemWidth + reserveMoreWidth > safeWidth) {
      break
    }
    visibleItems.push(items[index])
    usedWidth += itemWidth
  }

  return {
    visibleItems: visibleItems.length ? visibleItems : [items[0]],
    hiddenCount: Math.max(0, items.length - (visibleItems.length || 1))
  }
}
