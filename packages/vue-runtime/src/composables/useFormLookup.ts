import { computed, reactive } from 'vue'
import type { FlowDeskField, FlowDeskForm, FlowDeskFormLookup } from '../schema/types'
import { flowDeskErrorMessage } from '../services/http'

export interface FormLookupContext {
  form: () => FlowDeskForm | undefined
  values: Record<string, unknown>
  request: <T>(url: string, options: Record<string, unknown>) => Promise<T>
  serialize: (field: FlowDeskField, value: unknown) => unknown
  isEmpty: (value: unknown) => boolean
  label: (field: FlowDeskField) => string
  matchesRule: (rule: FlowDeskFormLookup['submitWhen'], values: Record<string, unknown>) => boolean
}

export function useFormLookup(context: FormLookupContext) {
  const state = reactive<{
    status: 'idle' | 'loading' | 'success' | 'error' | 'stale'
    requestSignature: string
    message: string
  }>({ status: 'idle', requestSignature: '', message: '' })
  let controller: AbortController | null = null
  let generation = 0

  function lookup() {
    return context.form()?.lookup
  }

  function requestSignature() {
    return JSON.stringify((lookup()?.requestFields || []).map((key) => context.values[key]))
  }

  function field(key: string) {
    return context.form()?.sections.flatMap((section) => section.fields).find((item) => item.key === key)
  }

  function clearFields(current: FlowDeskFormLookup | undefined = lookup()) {
    const requestFields = new Set(current?.requestFields || [])
    ;(current?.clearFields || []).forEach((key) => {
      if (!requestFields.has(key)) delete context.values[key]
    })
  }

  function invalidate() {
    controller?.abort()
    clearFields()
    state.status = 'stale'
    state.requestSignature = ''
    state.message = '查询条件已变化，请重新查询'
  }

  function reset() {
    controller?.abort()
    controller = null
    generation += 1
    state.status = 'idle'
    state.requestSignature = ''
    state.message = ''
  }

  async function run() {
    const current = lookup()
    if (!current) return
    const signature = requestSignature()
    const body: Record<string, unknown> = {}
    for (const key of current.requestFields) {
      const currentField = field(key)
      const value = context.values[key]
      if (context.isEmpty(value)) {
        state.status = 'error'
        state.requestSignature = signature
        state.message = `请先填写${currentField ? context.label(currentField) : key}`
        return
      }
      body[key] = currentField ? context.serialize(currentField, value) : value
    }

    controller?.abort()
    const nextController = new AbortController()
    controller = nextController
    const currentGeneration = ++generation
    clearFields(current)
    state.status = 'loading'
    state.requestSignature = signature
    state.message = '正在查询，请稍候'
    try {
      const response = await context.request<{ values?: Record<string, unknown>; message?: string }>(current.api, {
        method: 'POST', body, signal: nextController.signal
      })
      if (currentGeneration !== generation || signature !== requestSignature()) return
      if (response.values && typeof response.values === 'object' && !Array.isArray(response.values)) {
        Object.entries(response.values).forEach(([key, value]) => {
          if (!current.requestFields.includes(key)) context.values[key] = value
        })
      }
      state.status = 'success'
      state.message = String(response.message || '查询完成')
    } catch (error) {
      if (nextController.signal.aborted || currentGeneration !== generation) return
      clearFields(current)
      state.status = 'error'
      state.message = flowDeskErrorMessage(error, '查询失败，请稍后重试')
    } finally {
      if (controller === nextController) controller = null
    }
  }

  const submitDisabled = computed(() => {
    const current = lookup()
    if (!current) return false
    const fresh = state.status === 'success' && state.requestSignature === requestSignature()
    if (current.requiredBeforeSubmit === true && !fresh) return true
    return Boolean(current.submitWhen) && (!fresh || !context.matchesRule(current.submitWhen, context.values))
  })

  const statusText = computed(() => {
    const current = lookup()
    if (state.message) return state.message
    if (state.status === 'loading') return '正在查询，请稍候'
    return current?.submitBlockedMessage || '请先完成查询'
  })

  const statusType = computed<'success' | 'warning' | 'info' | 'error'>(() => {
    const current = lookup()
    if (state.status === 'success') {
      return current?.submitWhen && !context.matchesRule(current.submitWhen, context.values) ? 'warning' : 'success'
    }
    if (state.status === 'error') return 'error'
    if (state.status === 'stale') return 'warning'
    return 'info'
  })

  return { state, requestSignature, invalidate, reset, run, submitDisabled, statusText, statusType }
}
