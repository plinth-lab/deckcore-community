import { reactive } from 'vue'
import type { FlowDeskOption } from '../../schema/types'
import { FD_SELECT_ALL_VALUE, optionMatchesQuery, optionTreeSignature } from '../../services/selectDisplay'
import {
  buildVirtualSelectOptions,
  boundVirtualSelectGroups,
  limitVirtualSelectRows,
  type VirtualSelectOption
} from '../../services/virtualOptions'

type TreeConfigRecord = Record<string, unknown>

/** Schema fragment accepted by tree controls in search, forms and structured rows. */
export interface TreeConfigOwner {
  tree?: unknown
  defaultExpandedKeys?: unknown
  defaultExpandAll?: unknown
  options?: unknown
}

/** Normalize expansion keys before they reach Element Plus tree controls. */
export function treeDefaultExpandedKeys(owner: TreeConfigOwner): Array<string | number> {
  const record = owner as TreeConfigRecord
  const tree = objectRecord(record.tree)
  const optionConfig = Array.isArray(record.options) ? {} : objectRecord(record.options)
  const keys = tree.defaultExpandedKeys || record.defaultExpandedKeys || optionConfig.defaultExpandedKeys
  return Array.isArray(keys)
    ? keys.filter((item): item is string | number => typeof item === 'string' || typeof item === 'number')
    : []
}

/** Read the common expand-all flag without coupling controls to a concrete schema owner. */
export function treeDefaultExpandAll(owner: TreeConfigOwner): boolean {
  const record = owner as TreeConfigRecord
  const tree = objectRecord(record.tree)
  const optionConfig = Array.isArray(record.options) ? {} : objectRecord(record.options)
  return tree.defaultExpandAll === true
    || record.defaultExpandAll === true
    || optionConfig.defaultExpandAll === true
}

/**
 * Owns transient select queries and derived option caches shared by search and edit forms.
 * It does not own selected values, so replacing a schema or form model cannot lose user input.
 */
export class SelectControlRuntime {
  readonly queries = reactive<Record<string, string>>({})

  private readonly filterMethods = new Map<string, (query: string) => void>()
  private readonly treeOptionCache = new Map<string, FlowDeskOption[]>()
  private readonly treeExpansion = new Map<string, { query: string; keys: Array<string | number> }>()
  private readonly virtualOptionCache = new Map<string, {
    data: VirtualSelectOption[]
    multiple: boolean
    options: FlowDeskOption[]
    query: string
    limit: number
  }>()

  query(controlKey: string): string {
    return this.queries[controlKey] || ''
  }

  setQuery(controlKey: string, value: unknown): void {
    this.queries[controlKey] = String(value || '')
  }

  /** Return a stable filter callback so Element Plus does not receive a new function each render. */
  filterMethod(controlKey: string): (query: string) => void {
    const cached = this.filterMethods.get(controlKey)
    if (cached) {
      return cached
    }
    const filterMethod = (query: string) => this.setQuery(controlKey, query)
    this.filterMethods.set(controlKey, filterMethod)
    return filterMethod
  }

  virtualOptions(
    controlKey: string,
    options: FlowDeskOption[],
    multiple = false,
    renderLimit = 0,
    _selectedValues: ReadonlySet<string> = new Set()
  ): VirtualSelectOption[] {
    const query = this.query(controlKey)
    const cached = this.virtualOptionCache.get(controlKey)
    const limit = Number.isFinite(renderLimit) ? Math.max(0, Math.floor(renderLimit)) : 0
    if (
      cached
      && cached.multiple === multiple
      && cached.query === query
      && cached.options === options
      && cached.limit === limit
    ) {
      return cached.data
    }
    // Selection does not change visible rows. Reusing their identity prevents
    // SelectV2 from resetting the virtual scroll position on every selection.
    const data = boundVirtualSelectGroups(limitVirtualSelectRows(
      buildVirtualSelectOptions(options, query, multiple, _selectedValues, limit),
      limit
    ))
    // A report page can contain dozens of controls; bounded eviction prevents
    // long sessions from retaining every historical query/result combination.
    if (this.virtualOptionCache.size >= 120) {
      this.virtualOptionCache.clear()
    }
    this.virtualOptionCache.set(controlKey, { data, multiple, options, query, limit })
    return data
  }

  /** Prefix a tree with the framework select-all node and reuse it until the option signature changes. */
  treeOptions(options: FlowDeskOption[] = [], multiple = true): FlowDeskOption[] {
    if (!options.length) {
      return []
    }
    if (!multiple) {
      return options
    }
    const signature = optionTreeSignature(options)
    const cached = this.treeOptionCache.get(signature)
    if (cached) {
      return cached
    }
    const data = [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...options]
    this.treeOptionCache.set(signature, data)
    return data
  }

  /** Apply the same key/label/group matching contract to every virtual tree select. */
  filteredTreeOptions(
    controlKey: string,
    options: FlowDeskOption[] = [],
    multiple = true,
    selectedValues: ReadonlySet<string> = new Set()
  ): FlowDeskOption[] {
    const filtered = filterTreeOptions(options, this.query(controlKey), [], selectedValues)
    return multiple && filtered.length ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...filtered] : filtered
  }

  expandedTreeKeys(
    controlKey: string,
    owner: TreeConfigOwner,
    options: FlowDeskOption[] = [],
    multiple = true
  ): Array<string | number> {
    const query = this.query(controlKey).trim()
    const current = this.treeExpansion.get(controlKey)
    if (current?.query === query) return current.keys
    const keys = treeDefaultExpandAll(owner) || query !== ''
      ? treeGroupValues(this.filteredTreeOptions(controlKey, options, multiple))
      : treeDefaultExpandedKeys(owner)
    this.treeExpansion.set(controlKey, { query, keys })
    return keys
  }

  /**
   * Retain manual expansion when Element rebuilds nodes after selection or pinning.
   * A changed query starts a fresh expansion set for the matching groups.
   */
  setTreeNodeExpanded(controlKey: string, value: string | number, expanded: boolean): void {
    const current = this.treeExpansion.get(controlKey)
    if (!current) return
    const keys = current.keys.filter((key) => String(key) !== String(value))
    if (expanded) keys.push(value)
    this.treeExpansion.set(controlKey, { query: current.query, keys })
  }

  /** Drop option-derived data after a subject/schema change while preserving active input queries. */
  clearTreeOptions(): void {
    this.treeOptionCache.clear()
    this.virtualOptionCache.clear()
  }
}

function filterTreeOptions(
  options: FlowDeskOption[],
  query: string,
  ancestors: string[] = [],
  selectedValues: ReadonlySet<string> = new Set()
): FlowDeskOption[] {
  const normalized = query.trim()
  if (!normalized) {
    return options
  }
  return options.flatMap((option) => {
    const path = [...ancestors, option.label]
    const matched = optionMatchesQuery(option, normalized, ancestors.join(' '))
    if (!option.children?.length) {
      return matched ? [option] : []
    }
    const children = matched
      ? option.children
      : filterTreeOptions(option.children, normalized, path, selectedValues)
    return children.length ? [{ ...option, children }] : []
  })
}

function treeGroupValues(options: FlowDeskOption[]): Array<string | number> {
  return options.flatMap((option) => option.children?.length
    ? [option.value, ...treeGroupValues(option.children)]
    : [])
}

function objectRecord(value: unknown): TreeConfigRecord {
  return value && typeof value === 'object' ? value as TreeConfigRecord : {}
}
