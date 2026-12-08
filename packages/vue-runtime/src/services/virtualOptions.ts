import type { FlowDeskOption } from '../schema/types'
import {
  FD_SELECT_ALL_VALUE,
  excludeSelectValue,
  excludedSelectValues,
  flattenOptions,
  hasSelectAllValue,
  normalizeSelectValues,
  normalizeTreeSelectValues,
  optionMatchesQuery
} from './selectDisplay'

export const DEFAULT_VIRTUAL_OPTION_THRESHOLD = 200

/** Group header and flattened leaves consumed by the virtual option panel. */
export interface VirtualOptionGroup {
  label: string
  value: string
  options: FlowDeskOption[]
}

export type VirtualSelectOption = FlowDeskOption | VirtualOptionGroup

type VirtualThresholdOwner = {
  virtualThreshold?: unknown
}

interface DerivedVirtualOptions {
  leaves: FlowDeskOption[]
  selectableLeaves: FlowDeskOption[]
  leafByValue: Map<string, FlowDeskOption>
  selectableIndices: Map<string, number | number[]>
  groups: Array<{ value: string | number, leaves: FlowDeskOption[] }>
}

/** Derive leaf/group tables once per immutable option array, not once per render. */
const derivedVirtualOptions = new WeakMap<FlowDeskOption[], DerivedVirtualOptions>()

function derivedOptions(options: FlowDeskOption[] = []): DerivedVirtualOptions {
  const cached = derivedVirtualOptions.get(options)
  if (cached) {
    return cached
  }
  const leaves: FlowDeskOption[] = []
  const leafByValue = new Map<string, FlowDeskOption>()
  const selectableIndices = new Map<string, number | number[]>()
  const groups: Array<{ value: string | number, leaves: FlowDeskOption[] }> = []
  const walk = (items: FlowDeskOption[]) => {
    items.forEach((option) => {
      if (option.children?.length) {
        const groupLeaves = flatten(option.children)
        groups.push({ value: option.value, leaves: groupLeaves })
        walk(option.children)
        return
      }
      leaves.push(option)
      leafByValue.set(String(option.value), option)
    })
  }
  const flatten = (items: FlowDeskOption[]): FlowDeskOption[] => items.flatMap(option => option.children?.length ? flatten(option.children) : [option])
  walk(options)
  const selectableLeaves = leaves.filter((option) => option.disabled !== true)
  selectableLeaves.forEach((option, index) => {
    const key = String(option.value)
    const previous = selectableIndices.get(key)
    if (previous === undefined) selectableIndices.set(key, index)
    else if (Array.isArray(previous)) previous.push(index)
    else selectableIndices.set(key, [previous, index])
  })
  const derived = {
    leaves,
    selectableLeaves,
    leafByValue,
    selectableIndices,
    groups
  }
  derivedVirtualOptions.set(options, derived)
  return derived
}

/** Count selectable leaves rather than group nodes. */
export function countLeafOptions(options: FlowDeskOption[] = []): number {
  return options.reduce((count, option) => {
    return count + (option.children?.length ? countLeafOptions(option.children) : 1)
  }, 0)
}

/** Enable virtual rendering only when the configured leaf threshold is exceeded. */
export function usesVirtualOptions(owner: VirtualThresholdOwner, options: FlowDeskOption[] = []): boolean {
  const configuredThreshold = Number(owner.virtualThreshold)
  const threshold = Number.isFinite(configuredThreshold) && configuredThreshold > 0
    ? configuredThreshold
    : DEFAULT_VIRTUAL_OPTION_THRESHOLD
  return countLeafOptions(options) > threshold
}

/** Flatten grouped/tree options into stable virtual rows without losing group labels. */
export function buildVirtualSelectOptions(
  options: FlowDeskOption[] = [],
  query = '',
  multiple = false,
  selectedValues: ReadonlySet<string> = new Set(),
  renderLimit = 0
): VirtualSelectOption[] {
  const result: VirtualSelectOption[] = multiple
    ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }]
    : []

  const limit = Number.isFinite(renderLimit) ? Math.max(0, Math.floor(renderLimit)) : 0
  const normalizedQuery = query.trim().toLowerCase()
  for (let index = 0; index < options.length; index++) {
    // Do not build the complete projection and truncate it afterwards. Large
    // shared lookups must stay lazy before SelectV2 sees the array.
    if (limit > 0 && result.length >= limit + (multiple ? 1 : 0)) {
      break
    }
    const option = options[index]
    if (!option.children?.length) {
      if (!normalizedQuery
        || option.label.toLowerCase().includes(normalizedQuery)
        || String(option.value).toLowerCase().includes(normalizedQuery)) {
        result.push(option)
      }
      continue
    }

    const groupOptions = virtualGroupOptions(option, query, multiple, [], false, selectedValues)
    if (groupOptions.length > 0) {
      result.push({
        label: option.label,
        value: `__fd_option_group__${index}:${String(option.value)}`,
        options: groupOptions
      })
    }
  }

  return query.trim() && result.length === 1 && result[0]?.value === FD_SELECT_ALL_VALUE ? [] : result
}

/**
 * Trim the rows handed to SelectV2 without trimming the model/data source.
 * Select-all and group nodes are preserved so selecting beyond the rendered
 * window still expands through the complete option tree.
 */
export function limitVirtualSelectRows(
  rows: VirtualSelectOption[],
  limit = 0
): VirtualSelectOption[] {
  if (!Number.isFinite(limit) || limit <= 0) {
    return rows
  }

  let used = 0
  const result: VirtualSelectOption[] = []
  for (const row of rows) {
    if (used >= limit) {
      break
    }
    if (!isVirtualOptionGroup(row)) {
      used += 1
      result.push(row)
      continue
    }

    used += 1
    const groupOptions = row.options
    const hasGroupAll = groupOptions.length > 0
      && String(groupOptions[0].value) === String(row.value)
      && groupOptions[0].label.startsWith('全选')
    if (hasGroupAll) {
      used += 1
    }
    const leaves = hasGroupAll ? groupOptions.slice(1) : groupOptions
    const remaining = limit - used
    const limitedLeaves = leaves.slice(0, Math.max(0, remaining))
    used += limitedLeaves.length
    result.push({
      ...row,
      options: hasGroupAll ? [groupOptions[0], ...limitedLeaves] : limitedLeaves
    })
  }
  return result
}

/**
 * Bound each Element Plus group without dropping rows. SelectV2 internally spreads
 * each group's children into a call, which overflows for very large groups.
 * Continuation groups repeat the heading; the original group-select marker stays
 * only in the first group and still operates on the complete source tree.
 */
export function boundVirtualSelectGroups(rows: VirtualSelectOption[]): VirtualSelectOption[] {
  const maxGroupSize = 10000
  const result: VirtualSelectOption[] = []
  for (const row of rows) {
    if (!isVirtualOptionGroup(row) || row.options.length <= maxGroupSize) {
      result.push(row)
      continue
    }
    for (let offset = 0; offset < row.options.length; offset += maxGroupSize) {
      result.push({ ...row, value: `${row.value}:part:${offset}`, options: row.options.slice(offset, offset + maxGroupSize) })
    }
  }
  return result
}

function isVirtualOptionGroup(value: VirtualSelectOption): value is VirtualOptionGroup {
  return value && typeof value === 'object' && Array.isArray((value as VirtualOptionGroup).options)
}

/** Convert all-selected state to the compact model expected by the virtual panel. */
export function virtualMultiSelectModel(
  value: unknown,
  options: FlowDeskOption[] = []
): Array<string | number> {
  if (hasSelectAllValue(value)) {
    return [FD_SELECT_ALL_VALUE]
  }
  return normalizeVirtualModel(value, options).model
}

/**
 * Convert one virtual-panel event into a compact stored model. The semantic all
 * marker prevents SelectV2 from building a selected-item cache for every leaf;
 * server requests still treat this field as fully selected and omit its values.
 */
export function virtualMultiSelectUpdate(
  value: unknown,
  currentValue: unknown,
  options: FlowDeskOption[] = []
): Array<string | number> {
  if (!hasSelectAllValue(currentValue)) {
    if (hasSelectAllValue(value)) {
      return [FD_SELECT_ALL_VALUE]
    }
    return normalizeVirtualMultiSelectUpdate(value, currentValue, options)
  }

  // All is active: keep the model compact as [__fd_all__, ...__fd_exclude__*]
  // instead of materialising an N-1 leaf array when the user de-selects one.
  const rawValues = arraySelectValues(value)
  const rawHasAll = rawValues.some((item) => String(item) === FD_SELECT_ALL_VALUE)
  if (!rawHasAll) {
    // The top-level 全选 row was toggled off => clear the whole selection.
    return []
  }

  // Element keeps the v-model as the bare all marker, so every non-all item in
  // the incoming event is a node the user just toggled. XOR the node (or its
  // group leaves) into the exclusion set using the previously stored model.
  const finalExclusions = new Set(excludedSelectValues(currentValue).map(String))
  const leafIndex = groupLeavesIndex(options)
  rawValues.forEach((item) => {
    const stringValue = String(item)
    if (stringValue === FD_SELECT_ALL_VALUE) {
      return
    }
    const groupLeaves = leafIndex.get(stringValue)
    const toggledLeaves = groupLeaves && groupLeaves.length > 0
      ? groupLeaves.filter((leaf) => leaf.disabled !== true).map((leaf) => String(leaf.value))
      : (derivedOptions(options).leafByValue.get(stringValue)?.disabled === true ? [] : [stringValue])
    toggledLeaves.forEach((leaf) => {
      if (finalExclusions.has(leaf)) {
        finalExclusions.delete(leaf)
      } else {
        finalExclusions.add(leaf)
      }
    })
  })

  if (finalExclusions.size === 0) {
    return [FD_SELECT_ALL_VALUE]
  }
  return [FD_SELECT_ALL_VALUE, ...Array.from(finalExclusions).map((leaf) => excludeSelectValue(leaf))]
}

function normalizeVirtualModel(
  value: unknown,
  options: FlowDeskOption[] = []
): { model: Array<string | number>, derived: DerivedVirtualOptions } {
  const derived = derivedOptions(options)
  const selected = normalizeSelectValues(value)
  const result: Array<string | number> = []
  const seen = new Set<string>()
  selected.forEach((item) => {
    const leaf = derived.leafByValue.get(String(item))
    if (leaf && !seen.has(String(leaf.value))) {
      seen.add(String(leaf.value))
      result.push(leaf.value)
    }
  })
  derived.groups.forEach((group) => {
    const selectableGroupLeaves = group.leaves.filter((leaf) => leaf.disabled !== true)
    if (selectableGroupLeaves.length > 0 && selectableGroupLeaves.every(leaf => seen.has(String(leaf.value)))) {
      const groupValue = group.value
      if (!seen.has(String(groupValue))) {
        seen.add(String(groupValue))
        result.push(groupValue)
      }
    }
  })
  if (derived.selectableIndices.size > 0 && seen.size >= derived.selectableIndices.size
    && [...derived.selectableIndices.keys()].every(key => seen.has(key))) {
    result.push(FD_SELECT_ALL_VALUE)
  }
  return { model: result, derived }
}

/** Expand a virtual-panel update back into canonical selected leaf values. */
export function normalizeVirtualMultiSelectUpdate(
  value: unknown,
  currentValue: unknown,
  options: FlowDeskOption[] = []
): Array<string | number> {
  const rawValues = arraySelectValues(value)
  const rawSet = new Set(rawValues.map(String))
  const derived = derivedOptions(options)
  const leaves = derived.selectableLeaves
  const leafByValue = derived.leafByValue
  const currentModel = normalizeVirtualModel(currentValue, options).model
  const currentModelSet = new Set(currentModel.map(String))
  const allValue = String(FD_SELECT_ALL_VALUE)

  // Clearing a huge virtual multi-select is a common interaction. Short-circuit
  // before building/updating derived sets and emitting thousands of leaf events.
  if (Array.isArray(value) && value.length === 0) {
    return []
  }

  if (!currentModelSet.has(allValue) && rawSet.has(allValue)) {
    return leaves.map((leaf) => leaf.value)
  }
  if (currentModelSet.has(allValue) && !rawSet.has(allValue)) {
    return []
  }

  const next = rawValues
    .filter((item) => leafByValue.has(String(item)))
    .filter((item) => leafByValue.get(String(item))?.disabled !== true)
    .map((item) => leafByValue.get(String(item))?.value)
    .filter((item): item is string | number => item !== undefined)
  const nextSet = new Set(next.map(String))

  derived.groups.forEach((group) => {
    const groupValue = String(group.value)
    const wasSelected = currentModelSet.has(groupValue)
    const isSelected = rawSet.has(groupValue)
    if (wasSelected === isSelected) {
      return
    }
    if (!isSelected) {
      group.leaves
        .filter((leaf) => leaf.disabled !== true)
        .forEach((leaf) => nextSet.delete(String(leaf.value)))
      return
    }
    group.leaves
      .filter((leaf) => leaf.disabled !== true)
      .forEach((leaf) => nextSet.add(String(leaf.value)))
  })

  // Preserve declaration order and duplicate leaves, without traversing every
  // option for the common case of a handful of selected values.
  if (nextSet.size < derived.selectableIndices.size / 4) {
    const indices: number[] = []
    nextSet.forEach((key) => {
      const found = derived.selectableIndices.get(key)
      if (Array.isArray(found)) found.forEach((index) => indices.push(index))
      else if (found !== undefined) indices.push(found)
    })
    return indices.sort((a, b) => a - b).map((index) => leaves[index].value)
  }
  return leaves.filter((leaf) => nextSet.has(String(leaf.value))).map((leaf) => leaf.value)
}

function virtualGroupOptions(
  group: FlowDeskOption,
  query: string,
  multiple: boolean,
  ancestors: string[],
  forceMatch = false,
  selectedValues: ReadonlySet<string> = new Set()
): FlowDeskOption[] {
  const groupMatched = forceMatch || optionMatchesQuery(group, query, ancestors.join(' '))
  const labels = [...ancestors, group.label]
  const result: FlowDeskOption[] = []

  if (multiple) {
    result.push({
      label: `全选${group.label}`,
      value: group.value,
      disabled: group.disabled
    })
  }

  ;(group.children || []).forEach((option) => {
    if (option.children?.length) {
      const children = virtualGroupOptions(option, query, multiple, labels, groupMatched, selectedValues)
      if (children.length > (multiple ? 1 : 0) || groupMatched || optionMatchesQuery(option, query, labels.join(' '))) {
        // Avoid passing a large group as function arguments (engine argument limits vary).
        children.forEach((child) => result.push(child))
      }
      return
    }
    if (groupMatched || optionMatchesQuery(option, query, labels.join(' '))) {
      result.push(option)
    }
  })

  if (!groupMatched && result.length === (multiple ? 1 : 0)) {
    return []
  }
  return result
}

function optionGroupsRecursive(options: FlowDeskOption[] = []): Array<{
  value: string | number
  leaves: FlowDeskOption[]
}> {
  return options.flatMap((option) => {
    if (!option.children?.length) {
      return []
    }
    return [
      {
        value: option.value,
        leaves: flattenOptions(option.children)
      },
      ...optionGroupsRecursive(option.children)
    ]
  })
}

/** Build a value-to-leaves index for every group node (including nested groups). */
function groupLeavesIndex(options: FlowDeskOption[] = []): Map<string, FlowDeskOption[]> {
  const index = new Map<string, FlowDeskOption[]>()
  optionGroupsRecursive(options).forEach((group) => {
    index.set(String(group.value), group.leaves)
  })
  return index
}

function arraySelectValues(value: unknown): Array<string | number> {
  if (Array.isArray(value)) {
    return value.filter((item): item is string | number => typeof item === 'string' || typeof item === 'number')
  }
  if (typeof value === 'string' || typeof value === 'number') {
    return [value]
  }
  return []
}

function uniqueValues(values: Array<string | number>): Array<string | number> {
  const seen = new Set<string>()
  return values.filter((value) => {
    const key = String(value)
    if (seen.has(key)) {
      return false
    }
    seen.add(key)
    return true
  })
}
