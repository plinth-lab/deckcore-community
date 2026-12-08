import { nextTick, type Ref } from 'vue'
import type { FlowDeskField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsHydrationContext {
  hydratedFields: Record<string, boolean>
  hydrating: Ref<boolean>
  visibleFields: () => FlowDeskField[]
  shouldDefer: (fields: FlowDeskField[]) => boolean
  rows: (field: FlowDeskField) => RowRecord[]
  loadRows: (field: FlowDeskField, row: RowRecord) => void
  loadAll: () => void
}

/** Defers expensive structuredRows option hydration without owning option caches or form values. */
export function useStructuredRowsHydration(context: StructuredRowsHydrationContext) {
  let token = 0

  function isReady(field: FlowDeskField) {
    return !context.hydrating.value || context.hydratedFields[field.key] !== false
  }

  function reset(fields: FlowDeskField[], ready: boolean) {
    Object.keys(context.hydratedFields).forEach(key => delete context.hydratedFields[key])
    fields.forEach(field => { context.hydratedFields[field.key] = ready })
    context.hydrating.value = !ready
  }

  function defer(callback: () => void, delay: number) {
    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(() => window.setTimeout(callback, delay))
      return
    }
    setTimeout(callback, delay)
  }

  function hydrate(fields: FlowDeskField[], currentToken: number, index: number) {
    if (currentToken !== token) return
    if (index >= fields.length) {
      context.hydrating.value = false
      return
    }
    defer(() => {
      if (currentToken !== token) return
      const field = fields[index]
      context.hydratedFields[field.key] = true
      nextTick(() => {
        if (currentToken !== token) return
        context.rows(field).forEach(row => context.loadRows(field, row))
        hydrate(fields, currentToken, index + 1)
      })
    }, index === 0 ? 100 : 40)
  }

  function schedule() {
    const currentToken = ++token
    const fields = context.visibleFields()
    reset(fields, true)
    if (!context.shouldDefer(fields)) {
      context.loadAll()
      return
    }
    reset(fields, false)
    nextTick(() => hydrate(fields, currentToken, 0))
  }

  function invalidate() {
    token += 1
    context.hydrating.value = false
  }

  return { isReady, schedule, invalidate }
}
