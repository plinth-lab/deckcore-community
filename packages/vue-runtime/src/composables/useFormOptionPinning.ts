import { ref } from 'vue'
import type { FlowDeskOption } from '../schema/types'
import { loadOrderedPinnedOptions, loadPinnedOptionValues, togglePinnedOptionValue } from '../services/optionPins'

export type OptionPinField = {
  key: string
  optionPinning?: { enabled?: boolean; limit?: number }
}

/** Owns form option pin scope, membership cache and display ordering; menu and storage remain explicit boundaries. */
export function useFormOptionPinning(context: {
  scope: () => string | undefined
  selectAllValue: string
}) {
  const revision = ref(0)
  const membership = new Map<string, { revision: number; values: Set<string> }>()

  function currentScope() {
    return context.scope() || 'flowdesk-form'
  }

  function order(fieldKey: string, options: FlowDeskOption[], discardMissingPins = true) {
    void revision.value
    return loadOrderedPinnedOptions(currentScope(), fieldKey, options, undefined, discardMissingPins).options
  }

  function isPinned(field: OptionPinField, option: FlowDeskOption) {
    const scope = currentScope()
    const key = `${scope}:${field.key}`
    let cached = membership.get(key)
    if (!cached || cached.revision !== revision.value) {
      cached = { revision: revision.value, values: new Set(loadPinnedOptionValues(scope, field.key).map(String)) }
      membership.set(key, cached)
    }
    return cached.values.has(String(option.value))
  }

  function canPin(field: OptionPinField, option: FlowDeskOption) {
    return field.optionPinning?.enabled !== false && option.value !== context.selectAllValue
  }

  function toggle(field: OptionPinField, option: FlowDeskOption) {
    if (!canPin(field, option)) return false
    togglePinnedOptionValue(currentScope(), field.key, option.value as string | number, {
      limit: field.optionPinning?.limit
    })
    revision.value += 1
    return true
  }

  function rowBinding(
    field: OptionPinField,
    option: FlowDeskOption,
    contextMenu: (event: MouseEvent) => void,
    select?: () => void
  ) {
    return { pinned: isPinned(field, option), disabled: !!option.disabled, contextmenu: contextMenu, select }
  }

  return { revision, order, isPinned, canPin, toggle, rowBinding }
}
