import { reactive } from 'vue'
import type { FlowDeskField, FlowDeskForm } from '../schema/types'

type DeriveState = { status: 'pending' | 'error'; message: string }
type DeriveGroup = {
  targets: string[]
  signature: string
  initialSignature: string
  initialValues: Record<string, unknown>
  missingInitial: Set<string>
  generation: number
  controller?: AbortController
}

export interface ServerFieldDerivationContext {
  form: () => FlowDeskForm | undefined
  operation: () => 'create' | 'edit' | 'detail'
  visible: () => boolean
  initialValues: () => Record<string, unknown> | undefined
  values: Record<string, unknown>
  fields: () => FlowDeskField[]
  isEmpty: (value: unknown) => boolean
  signature: (value: unknown) => string
  request: <T>(url: string, options: Record<string, unknown>) => Promise<T>
  errorMessage: (error: unknown, fallback: string) => string
}

/** Owns grouped server-derived field requests and rejects stale responses after resets or edits. */
export function useServerFieldDerivation(context: ServerFieldDerivationContext) {
  const states = reactive<Record<string, DeriveState>>({})
  const groups = new Map<string, DeriveGroup>()
  let epoch = 0

  function reset() {
    epoch += 1
    groups.forEach((group) => group.controller?.abort())
    groups.clear()
    Object.keys(states).forEach((key) => delete states[key])
  }

  function version() {
    return epoch
  }

  function initialize() {
    const form = context.form()
    if (!form?.deriveFieldsApi || context.operation() === 'detail') return
    context.fields().forEach((field) => {
      const rules = field.flowdeskFieldConfig?.auto_fill_rules
      if (!Array.isArray(rules)) return
      rules.forEach((item) => {
        if (!item || typeof item !== 'object' || item.source_type !== 'server') return
        const source = String(item.source_field || '')
        if (!source || source === field.key) return
        let group = groups.get(source)
        if (!group) {
          const signature = context.signature(context.values[source])
          group = { targets: [], signature, initialSignature: signature, initialValues: {}, missingInitial: new Set(), generation: 0 }
          groups.set(source, group)
        }
        if (group.targets.includes(field.key)) return
        group.targets.push(field.key)
        group.initialValues[field.key] = context.values[field.key]
        if (!Object.prototype.hasOwnProperty.call(context.initialValues() || {}, field.key)) group.missingInitial.add(field.key)
      })
    })
    groups.forEach((group, source) => {
      if (context.isEmpty(context.values[source])) return
      if (context.operation() === 'create') void request(source, group.targets)
      else if (group.missingInitial.size) void request(source, Array.from(group.missingInitial))
    })
  }

  function update() {
    groups.forEach((group, source) => {
      const signature = context.signature(context.values[source])
      if (signature === group.signature) return
      group.signature = signature
      group.generation += 1
      group.controller?.abort()
      delete states[source]
      if (context.isEmpty(context.values[source])) {
        group.targets.forEach((target) => { context.values[target] = '' })
        return
      }
      if (context.operation() === 'edit' && signature === group.initialSignature) {
        group.targets.forEach((target) => { context.values[target] = group.initialValues[target] })
        if (group.missingInitial.size) void request(source, Array.from(group.missingInitial))
        return
      }
      void request(source, group.targets)
    })
  }

  async function request(source: string, targets: string[]) {
    const group = groups.get(source)
    const form = context.form()
    const api = form?.deriveFieldsApi
    if (!group || !api || !targets.length || context.isEmpty(context.values[source])) return
    group.controller?.abort()
    const controller = new AbortController()
    group.controller = controller
    const generation = ++group.generation
    const requestEpoch = epoch
    const sourceSignature = context.signature(context.values[source])
    const snapshots = Object.fromEntries(targets.map((key) => [key, context.signature(context.values[key])]))
    const body: Record<string, unknown> = {}
    ;(form.deriveFieldsContextFields || []).forEach((key) => { body[key] = context.values[key] })
    Object.assign(body, { source_field: source, source_value: context.values[source], target_fields: targets })
    const current = () => requestEpoch === epoch && generation === group.generation
      && sourceSignature === context.signature(context.values[source]) && context.visible()
    states[source] = { status: 'pending', message: '正在获取关联字段' }
    try {
      const response = await context.request<{ values?: Record<string, unknown> }>(api, {
        method: 'POST', body, signal: controller.signal
      })
      if (!current()) return
      if (targets.some((key) => context.signature(context.values[key]) !== snapshots[key])) {
        throw new Error('关联字段已被修改，请重新获取')
      }
      if (!response.values || targets.some((key) => !Object.prototype.hasOwnProperty.call(response.values, key))) {
        throw new Error('接口未返回完整的关联字段')
      }
      targets.forEach((key) => {
        context.values[key] = response.values![key]
        if (context.operation() === 'edit' && sourceSignature === group.initialSignature) {
          group.initialValues[key] = response.values![key]
          group.missingInitial.delete(key)
        }
      })
      delete states[source]
    } catch (error) {
      if (!current()) return
      states[source] = { status: 'error', message: context.errorMessage(error, '获取关联字段失败') }
    }
  }

  function retry(source: string) {
    const group = groups.get(source)
    if (!group) return
    const targets = context.operation() === 'edit' && group.signature === group.initialSignature
      ? Array.from(group.missingInitial) : group.targets
    void request(source, targets)
  }

  return { states, version, reset, initialize, update, retry }
}
