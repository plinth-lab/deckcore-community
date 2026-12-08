import type { FlowDeskOption } from '../schema/types'
import { excludedSelectValues, hasSelectAllValue } from './selectDisplay'
import { yieldToMainThread } from './yieldToMainThread'

/** One field/key level in a shared cascading option dataset. */
export interface CascadingOptionLevel {
  fieldKey: string
  level: number
}

export type CascadingOptionRow = Record<string, FlowDeskOption | undefined>

/** Deduplicated source rows and level metadata used for browser-only linkage. */
export interface CascadingOptionIndex {
  rows: CascadingOptionRow[]
  levels: CascadingOptionLevel[]
  /** target field -> ancestor field -> parent value -> target-option maps. */
  optionMaps?: Map<string, Map<string, Map<string, FlowDeskOption[]>>>
  allOptions?: Map<string, FlowDeskOption[]>
  optionOrder?: Map<string, Map<string, number>>
}

/** Build one in-memory index after the shared source has been fetched in chunks. */
export function buildCascadingOptionIndex(
  rows: CascadingOptionRow[],
  levels: CascadingOptionLevel[] = []
): CascadingOptionIndex {
  const normalizedRows = rows.filter((row) => row && typeof row === 'object')
  const normalizedLevels = normalizeLevels(levels)
  const index: CascadingOptionIndex = {
    rows: normalizedRows,
    levels: normalizedLevels
  }

  // A shared advertising source can contain 100k+ rows. Precompute target options
  // by each ancestor value once; render and selection changes then reuse these maps
  // instead of filtering every row for every field and every selected parent.
  if (normalizedLevels.length > 0) {
    const optionMaps = new Map<string, Map<string, Map<string, FlowDeskOption[]>>>()
    const allOptions = new Map<string, FlowDeskOption[]>()
    const optionOrder = new Map<string, Map<string, number>>()
    normalizedLevels.forEach((target) => {
      const allForTarget = new Map<string, FlowDeskOption>()
      const orderForTarget = new Map<string, number>()
      const parentMaps = new Map<string, Map<string, Map<string, FlowDeskOption>>>()
      normalizedLevels.filter(level => level.level < target.level).forEach((ancestor) => {
        parentMaps.set(ancestor.fieldKey, new Map())
      })
      normalizedRows.forEach((row, rowIndex) => {
        const option = row[target.fieldKey]
        if (!option) {
          return
        }
        const optionValue = option?.value === undefined || option?.value === null || option?.value === '' ? null : String(option.value)
        if (!optionValue) {
          return
        }
        if (!orderForTarget.has(optionValue)) {
          allForTarget.set(optionValue, option)
          orderForTarget.set(optionValue, rowIndex)
        }
        parentMaps.forEach((parentMap, ancestorKey) => {
          const parentValue = String(row[ancestorKey]?.value ?? '')
          const optionMap = parentMap.get(parentValue) || new Map<string, FlowDeskOption>()
          optionMap.set(optionValue, option)
          parentMap.set(parentValue, optionMap)
        })
      })
      const targetMaps = new Map<string, Map<string, FlowDeskOption[]>>()
      parentMaps.forEach((parentMap, ancestorKey) => {
        const valueMap = new Map<string, FlowDeskOption[]>()
        parentMap.forEach((optionMap, parentValue) => {
          valueMap.set(parentValue, [...optionMap.values()])
        })
        targetMaps.set(ancestorKey, valueMap)
      })
      optionMaps.set(target.fieldKey, targetMaps)
      allOptions.set(target.fieldKey, [...allForTarget.values()])
      optionOrder.set(target.fieldKey, orderForTarget)
    })
    index.optionMaps = optionMaps
    index.allOptions = allOptions
    index.optionOrder = optionOrder
  }
  return index
}

/**
 * Build a large shared-lookup index in bounded main-thread tasks.
 *
 * The source is still fully materialized once, but each partial index is built
 * from a bounded row slice and merged before yielding to the browser. This
 * prevents a complete advertising hierarchy from becoming one long task after
 * the network stream has already finished.
 */
export async function buildCascadingOptionIndexAsync(
  rows: CascadingOptionRow[],
  levels: CascadingOptionLevel[] = [],
  chunkSize = 1000,
  yieldTask: () => Promise<void> = yieldToMainThread
): Promise<CascadingOptionIndex> {
  const normalizedRows = rows.filter((row) => row && typeof row === 'object')
  const normalizedLevels = normalizeLevels(levels)
  if (normalizedRows.length === 0 || normalizedLevels.length === 0) {
    return buildCascadingOptionIndex(normalizedRows, normalizedLevels)
  }

  const boundedChunkSize = Math.max(100, Math.min(2000, Math.floor(chunkSize) || 1000))
  const allOptionMaps = new Map<string, Map<string, FlowDeskOption>>()
  const parentOptionMaps = new Map<string, Map<string, Map<string, Map<string, FlowDeskOption>>>>()
  const optionOrder = new Map<string, Map<string, number>>()
  normalizedLevels.forEach((target) => {
    allOptionMaps.set(target.fieldKey, new Map())
    optionOrder.set(target.fieldKey, new Map())
    const ancestors = new Map<string, Map<string, Map<string, FlowDeskOption>>>()
    normalizedLevels
      .filter((ancestor) => ancestor.level < target.level)
      .forEach((ancestor) => ancestors.set(ancestor.fieldKey, new Map()))
    parentOptionMaps.set(target.fieldKey, ancestors)
  })

  for (let offset = 0; offset < normalizedRows.length; offset += boundedChunkSize) {
    const partial = buildCascadingOptionIndex(
      normalizedRows.slice(offset, offset + boundedChunkSize),
      normalizedLevels
    )
    normalizedLevels.forEach((target) => {
      const targetOptions = allOptionMaps.get(target.fieldKey)!
      const targetOrder = optionOrder.get(target.fieldKey)!
      const partialOptions = partial.allOptions?.get(target.fieldKey) || []
      const partialOrder = partial.optionOrder?.get(target.fieldKey) || new Map<string, number>()
      partialOptions.forEach((option) => {
        const value = String(option.value)
        if (!targetOptions.has(value)) {
          targetOptions.set(value, option)
          targetOrder.set(value, offset + (partialOrder.get(value) || 0))
        }
      })

      const targetParents = parentOptionMaps.get(target.fieldKey)!
      const partialParents: Map<string, Map<string, FlowDeskOption[]>> =
        partial.optionMaps?.get(target.fieldKey) || new Map<string, Map<string, FlowDeskOption[]>>()
      partialParents.forEach((parentValues, ancestorKey) => {
        const mergedParents = targetParents.get(ancestorKey)!
        parentValues.forEach((options, parentValue) => {
          const mergedOptions = mergedParents.get(parentValue) || new Map<string, FlowDeskOption>()
          options.forEach((option) => mergedOptions.set(String(option.value), option))
          mergedParents.set(parentValue, mergedOptions)
        })
      })
    })
    await yieldTask()
  }

  const optionMaps = new Map<string, Map<string, Map<string, FlowDeskOption[]>>>()
  const allOptions = new Map<string, FlowDeskOption[]>()
  parentOptionMaps.forEach((targetParents, targetKey) => {
    const targetMaps = new Map<string, Map<string, FlowDeskOption[]>>()
    targetParents.forEach((parentValues, ancestorKey) => {
      const values = new Map<string, FlowDeskOption[]>()
      parentValues.forEach((options, parentValue) => values.set(parentValue, [...options.values()]))
      targetMaps.set(ancestorKey, values)
    })
    optionMaps.set(targetKey, targetMaps)
  })
  allOptionMaps.forEach((options, targetKey) => allOptions.set(targetKey, [...options.values()]))
  return {
    rows: normalizedRows,
    levels: normalizedLevels,
    optionMaps,
    allOptions,
    optionOrder
  }
}

export interface StreamingCascadingOptionIndexBuilder {
  ingest(rows: CascadingOptionRow[]): void
  finalize(): CascadingOptionIndex
}

/**
 * Incrementally build a compact CascadingOptionIndex directly from streamed chunks.
 *
 * Unlike materializing a 100k+ `rows[]` array plus row-key dedup Set and `optionOrder`,
 * this builder discards raw chunk row objects immediately after indexing and keeps only
 * deduplicated `optionMaps` and `allOptions` (with interned option references).
 */
export function createCascadingOptionIndexBuilder(
  levels: CascadingOptionLevel[] = []
): StreamingCascadingOptionIndexBuilder {
  const normalizedLevels = normalizeLevels(levels)
  const allOptionMaps = new Map<string, Map<string, FlowDeskOption>>()
  const parentOptionMaps = new Map<string, Map<string, Map<string, Map<string, FlowDeskOption>>>>()
  const ancestorsByTarget = new Map<string, string[]>()

  normalizedLevels.forEach((target) => {
    allOptionMaps.set(target.fieldKey, new Map())
    const ancestors = new Map<string, Map<string, Map<string, FlowDeskOption>>>()
    const ancestorKeys: string[] = []
    normalizedLevels
      .filter((ancestor) => ancestor.level < target.level)
      .forEach((ancestor) => {
        ancestors.set(ancestor.fieldKey, new Map())
        ancestorKeys.push(ancestor.fieldKey)
      })
    parentOptionMaps.set(target.fieldKey, ancestors)
    ancestorsByTarget.set(target.fieldKey, ancestorKeys)
  })

  function ingest(rows: CascadingOptionRow[]) {
    if (!rows.length || !normalizedLevels.length) {
      return
    }
    for (let r = 0; r < rows.length; r += 1) {
      const row = rows[r]
      if (!row || typeof row !== 'object') {
        continue
      }
      for (let t = 0; t < normalizedLevels.length; t += 1) {
        const targetKey = normalizedLevels[t].fieldKey
        const option = row[targetKey]
        if (!option || option.value === undefined || option.value === null || option.value === '') {
          continue
        }
        const optionValue = String(option.value)
        const targetAll = allOptionMaps.get(targetKey)!
        let canonicalOption = targetAll.get(optionValue)
        if (!canonicalOption) {
          canonicalOption = option
          targetAll.set(optionValue, canonicalOption)
        }
        const ancestorKeys = ancestorsByTarget.get(targetKey)!
        const targetParents = parentOptionMaps.get(targetKey)!
        for (let a = 0; a < ancestorKeys.length; a += 1) {
          const ancestorKey = ancestorKeys[a]
          const parentValue = String(row[ancestorKey]?.value ?? '')
          const parentMap = targetParents.get(ancestorKey)!
          let optionMap = parentMap.get(parentValue)
          if (!optionMap) {
            optionMap = new Map<string, FlowDeskOption>()
            parentMap.set(parentValue, optionMap)
          }
          if (!optionMap.has(optionValue)) {
            optionMap.set(optionValue, canonicalOption)
          }
        }
      }
    }
  }

  function finalize(): CascadingOptionIndex {
    const optionMaps = new Map<string, Map<string, Map<string, FlowDeskOption[]>>>()
    const allOptions = new Map<string, FlowDeskOption[]>()
    parentOptionMaps.forEach((targetParents, targetKey) => {
      const targetMaps = new Map<string, Map<string, FlowDeskOption[]>>()
      targetParents.forEach((parentValues, ancestorKey) => {
        const values = new Map<string, FlowDeskOption[]>()
        parentValues.forEach((options, parentValue) => {
          values.set(parentValue, [...options.values()])
        })
        targetMaps.set(ancestorKey, values)
      })
      optionMaps.set(targetKey, targetMaps)
    })
    allOptionMaps.forEach((options, targetKey) => {
      allOptions.set(targetKey, [...options.values()])
    })
    // Release intermediate Map-of-Maps references so V8 can reclaim them immediately.
    parentOptionMaps.clear()
    allOptionMaps.clear()
    return {
      rows: [],
      levels: normalizedLevels,
      optionMaps,
      allOptions
    }
  }

  return { ingest, finalize }
}

/** Merge chunks without duplicating equivalent hierarchy rows. */
export function mergeCascadingOptionRows(current: CascadingOptionRow[], incoming: CascadingOptionRow[]) {
  const result = current.slice()
  const seen = new Set(current.map(cascadingRowKey))
  incoming.forEach((row) => {
    const key = cascadingRowKey(row)
    if (!seen.has(key)) {
      seen.add(key)
      result.push(row)
    }
  })
  return result
}

/** Derive one field's options from the selections at earlier hierarchy levels. */
export function cascadingOptionsForField(
  index: CascadingOptionIndex,
  fieldKey: string,
  values: Record<string, unknown>,
  levels: CascadingOptionLevel[] = index.levels
) {
  const orderedLevels = normalizeLevels(levels)
  const target = orderedLevels.find((level) => level.fieldKey === fieldKey)
  if (!target) {
    return []
  }

  const ancestors = orderedLevels.filter((level) => level.level < target.level)
  const cached = index.optionMaps?.get(fieldKey)
  if (cached && index.allOptions?.has(fieldKey)) {
    // Compact all is unconstrained; all-minus keeps only the excluded parent IDs.
    // Never expand all into a large selected-values array on a user interaction.
    const selectedAncestors = ancestors.filter((level) => {
      const value = values[level.fieldKey]
      return hasSelectAllValue(value)
        ? excludedSelectValues(value).length > 0
        : selectedValues(value).length > 0
    })
    if (selectedAncestors.length === 0) {
      return index.allOptions.get(fieldKey) || []
    }

    const optionsForAncestor = (level: CascadingOptionLevel) => {
      const parentMap = cached.get(level.fieldKey)
      const selected = values[level.fieldKey]
      const options: FlowDeskOption[] = []
      const seen = new Set<string>()
      const append = (items: FlowDeskOption[]) => items.forEach((option) => {
        const key = String(option.value)
        if (!seen.has(key)) {
          seen.add(key)
          options.push(option)
        }
      })
      if (hasSelectAllValue(selected)) {
        const excluded = new Set(excludedSelectValues(selected).map(String))
        parentMap?.forEach((items, parentValue) => {
          if (!excluded.has(parentValue)) append(items)
        })
      } else {
        selectedValues(selected).forEach((parentValue) => append(parentMap?.get(parentValue) || []))
      }
      return options
    }
    let options = optionsForAncestor(selectedAncestors[0])
    selectedAncestors.slice(1).forEach((level) => {
      const allowed = new Set(optionsForAncestor(level).map((option) => String(option.value)))
      options = options.filter((option) => allowed.has(String(option.value)))
    })
    return options
  }

  const rows = index.rows.filter((row) => ancestors.every((ancestor) => {
    const value = values[ancestor.fieldKey]
    const parentValue = String(row[ancestor.fieldKey]?.value ?? '')
    if (hasSelectAllValue(value)) {
      return !excludedSelectValues(value).map(String).includes(parentValue)
    }
    const selected = selectedValues(value)
    return selected.length === 0 || selected.includes(parentValue)
  }))
  const options: FlowDeskOption[] = []
  const seen = new Set<string>()
  rows.forEach((row) => {
    const option = row[fieldKey]
    if (!option || option.value === undefined || option.value === null || option.value === '') {
      return
    }
    const key = String(option.value)
    if (!seen.has(key)) {
      seen.add(key)
      options.push(option)
    }
  })
  return options
}

/** Remove selected child values that are no longer reachable after a parent change. */
export function pruneInvalidCascadingValues(
  index: CascadingOptionIndex,
  values: Record<string, unknown>,
  levels: CascadingOptionLevel[],
  changedFieldKey: string
) {
  const orderedLevels = normalizeLevels(levels)
  const changed = orderedLevels.find((level) => level.fieldKey === changedFieldKey)
  if (!changed || selectedValues(values[changedFieldKey]).length === 0) {
    return {}
  }

  const current = { ...values }
  const updates: Record<string, unknown> = {}
  orderedLevels.filter((level) => level.level > changed.level).forEach((level) => {
    // Descendant all remains relative to its current reachable source, including
    // any exclusion intent. It must survive linkage without materializing leaves.
    if (hasSelectAllValue(current[level.fieldKey])) {
      return
    }
    const selected = selectedValues(current[level.fieldKey])
    if (selected.length === 0) {
      return
    }
    const allowed = new Set(
      cascadingOptionsForField(index, level.fieldKey, current, orderedLevels)
        .map((option) => String(option.value))
    )
    const next = selected.filter((value) => allowed.has(value))
    if (next.length === selected.length) {
      return
    }
    const original = current[level.fieldKey]
    const nextValue = Array.isArray(original) ? next : (next[0] || '')
    current[level.fieldKey] = nextValue
    updates[level.fieldKey] = nextValue
  })
  return updates
}

function normalizeLevels(levels: CascadingOptionLevel[]) {
  return levels
    .filter((level) => level && String(level.fieldKey || '') !== '' && Number(level.level) > 0)
    .map((level) => ({ fieldKey: String(level.fieldKey), level: Number(level.level) }))
    .sort((left, right) => left.level - right.level)
}

function selectedValues(value: unknown) {
  if (Array.isArray(value)) {
    return value.map(String).filter(Boolean)
  }
  return value === undefined || value === null || value === '' ? [] : [String(value)]
}

export function cascadingRowKey(row: CascadingOptionRow) {
  return Object.keys(row).sort()
    .map((fieldKey) => `${fieldKey}:${String(row[fieldKey]?.value ?? '')}`)
    .join('|')
}
