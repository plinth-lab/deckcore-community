import type { FlowDeskOption } from '../schema/types'

export const DEFAULT_OPTION_PIN_LIMIT = 10

/** Storage subset required by option pinning, allowing isolated tests and custom hosts. */
export interface OptionPinStorage {
  getItem(key: string): string | null
  setItem(key: string, value: string): void
  removeItem(key: string): void
}

/** Field identity, value and maximum pin count for one toggle operation. */
export interface TogglePinnedOptionValueOptions {
  limit?: number
  storage?: OptionPinStorage
}

/** Options ordered with valid pins first plus the persisted pin list. */
export interface OrderedPinnedOptions {
  options: FlowDeskOption[]
  pinnedValues: Array<string | number>
}

/** Load at most the configured number of unique pins for one field. */
export function loadPinnedOptionValues(
  scope: string,
  fieldKey: string,
  storage: OptionPinStorage = browserStorage()
): Array<string | number> {
  const key = optionPinStorageKey(scope, fieldKey)
  const raw = storage.getItem(key)
  if (!raw) {
    return []
  }

  try {
    const values = JSON.parse(raw)
    if (!Array.isArray(values)) {
      storage.removeItem(key)
      return []
    }
    return uniqueOptionValues(values.filter(isOptionValue))
  } catch (_error) {
    storage.removeItem(key)
    return []
  }
}

/** Add/remove one pin and persist the bounded list in frontend storage. */
export function togglePinnedOptionValue(
  scope: string,
  fieldKey: string,
  value: string | number,
  options: TogglePinnedOptionValueOptions = {}
): Array<string | number> {
  const storage = options.storage || browserStorage()
  const current = loadPinnedOptionValues(scope, fieldKey, storage)
  const valueKey = optionValueKey(value)
  const currentIndex = current.findIndex((item) => optionValueKey(item) === valueKey)

  if (currentIndex >= 0) {
    current.splice(currentIndex, 1)
  } else {
    current.push(value)
    current.splice(0, Math.max(0, current.length - pinLimit(options.limit)))
  }

  savePinnedOptionValues(scope, fieldKey, current, storage)
  return current
}

/** Order pins within each sibling list; descendants always remain under their original parent. */
export function orderOptionsByPins(
  options: FlowDeskOption[],
  pinnedValues: Array<string | number>
): FlowDeskOption[] {
  if (pinnedValues.length === 0) return options

  const pinRanks = new Map<string, number>()
  pinnedValues.forEach((value) => {
    const key = optionValueKey(value)
    if (!pinRanks.has(key)) pinRanks.set(key, pinRanks.size)
  })
  const pinned = Array.from(pinRanks, () => [] as FlowDeskOption[])
  const unpinned: FlowDeskOption[] = []
  // Pin counts are small; one stable partition avoids sorting a complete large
  // source. Option objects remain unchanged so virtual-render caches can reuse them.
  options.forEach((source) => {
    const children = source.children?.length ? orderOptionsByPins(source.children, pinnedValues) : source.children
    const option = children === source.children ? source : { ...source, children }
    const rank = pinRanks.get(optionValueKey(option.value))
    if (rank === undefined) unpinned.push(option)
    else pinned[rank].push(option)
  })
  if (pinned.every((items) => items.length === 0) && unpinned.every((item, index) => item === options[index])) return options
  return pinned.flat().concat(unpinned)
}

/**
 * Load stored pins and return the display-ready option order. During an incomplete
 * remote load, set discardMissingPins=false so pins outside the current frame survive.
 */
export function loadOrderedPinnedOptions(
  scope: string,
  fieldKey: string,
  options: FlowDeskOption[],
  storage: OptionPinStorage = browserStorage(),
  discardMissingPins = true
): OrderedPinnedOptions {
  const storedValues = loadPinnedOptionValues(scope, fieldKey, storage)
  // The common unpinned case must preserve source identity and avoid a full scan.
  if (storedValues.length === 0) return { options, pinnedValues: [] }
  const optionValues = new Map<string, string | number>()
  function collect(items: FlowDeskOption[]) {
    items.forEach((option) => {
      const key = optionValueKey(option.value)
      if (!optionValues.has(key)) optionValues.set(key, option.value)
      if (option.children?.length) collect(option.children)
    })
  }
  collect(options)
  const pinnedValues = storedValues
    .filter((value) => optionValues.has(optionValueKey(value)))
    .map((value) => optionValues.get(optionValueKey(value)) as string | number)

  if (discardMissingPins && !sameOptionValues(storedValues, pinnedValues)) {
    savePinnedOptionValues(scope, fieldKey, pinnedValues, storage)
  }

  return {
    options: orderOptionsByPins(options, pinnedValues),
    pinnedValues
  }
}

function optionPinStorageKey(scope: string, fieldKey: string) {
  return `flowdesk-option-pins:${encodeURIComponent(scope)}:${encodeURIComponent(fieldKey)}`
}

function savePinnedOptionValues(
  scope: string,
  fieldKey: string,
  values: Array<string | number>,
  storage: OptionPinStorage
) {
  const key = optionPinStorageKey(scope, fieldKey)
  if (values.length === 0) {
    storage.removeItem(key)
    return
  }
  storage.setItem(key, JSON.stringify(values))
}

function browserStorage(): OptionPinStorage {
  return localStorage
}

function isOptionValue(value: unknown): value is string | number {
  return typeof value === 'string' || (typeof value === 'number' && Number.isFinite(value))
}

function uniqueOptionValues(values: Array<string | number>) {
  const seen = new Set<string>()
  return values.filter((value) => {
    const key = optionValueKey(value)
    if (seen.has(key)) {
      return false
    }
    seen.add(key)
    return true
  })
}

function optionValueKey(value: string | number) {
  return String(value)
}

function pinLimit(limit: number | undefined) {
  return Number.isInteger(limit) && Number(limit) > 0 ? Number(limit) : DEFAULT_OPTION_PIN_LIMIT
}

function sameOptionValues(left: Array<string | number>, right: Array<string | number>) {
  return left.length === right.length
    && left.every((value, index) => value === right[index])
}
