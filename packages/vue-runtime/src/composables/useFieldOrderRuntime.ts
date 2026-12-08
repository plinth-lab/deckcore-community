import { reactive } from 'vue'
import type {
  FlowDeskField,
  FlowDeskFieldOrderItem,
  FlowDeskFieldOrderSection,
  FlowDeskFieldOrderValue
} from '../schema/types'

export interface FieldOrderRuntimeContext {
  values: Record<string, unknown>
  isEmpty: (value: unknown) => boolean
  dependencyParams: (dependencies?: string[]) => Record<string, unknown>
  request: <T>(url: string, options: Record<string, unknown>) => Promise<T>
  reportError: (message: string) => void
  errorMessage: (error: unknown, fallback: string) => string
  setValue: (field: FlowDeskField, value: FlowDeskFieldOrderValue) => void
}

export function useFieldOrderRuntime(context: FieldOrderRuntimeContext) {
  const cache = reactive<Record<string, FlowDeskFieldOrderValue>>({})
  const pending: Partial<Record<string, Promise<void>>> = {}

  function normalize(value: unknown, fallbackTableName = ''): FlowDeskFieldOrderValue {
    const record = typeof value === 'object' && value !== null && !Array.isArray(value) ? value as Record<string, unknown> : {}
    const tableName = String(record.table_name || fallbackTableName || '')
    const sections = Array.isArray(record.sections) ? record.sections : []
    return { table_name: tableName, sections: sections.map((section, index) => normalizeSection(section, index)) }
  }

  function normalizeSection(value: unknown, sectionIndex: number): FlowDeskFieldOrderSection {
    const record = typeof value === 'object' && value !== null && !Array.isArray(value) ? value as Record<string, unknown> : {}
    const sectionKey = String(record.section_key ?? record.key ?? `section_${sectionIndex + 1}`)
    const sectionTitle = String(record.section_title || record.title || sectionKey || '未分组')
    const fields = Array.isArray(record.fields) ? record.fields : []
    return {
      ...record,
      section_key: sectionKey,
      section_title: sectionTitle,
      collapsed: record.collapsed === true,
      fields: fields.map((item, index) => normalizeItem(item, index, sectionKey, sectionTitle)).filter((item) => item.field_key !== '')
    }
  }

  function normalizeItem(value: unknown, fieldIndex: number, sectionKey: string, sectionTitle: string): FlowDeskFieldOrderItem {
    const record = typeof value === 'object' && value !== null && !Array.isArray(value) ? value as Record<string, unknown> : {}
    const fieldKey = String(record.field_key || record.key || record.id || '')
    const itemId = typeof record.id === 'string' || typeof record.id === 'number' ? record.id : fieldKey
    return {
      ...record,
      id: itemId,
      field_key: fieldKey,
      field_label: String(record.field_label || record.label || fieldKey || `字段 ${fieldIndex + 1}`),
      component: record.component !== undefined ? String(record.component) : '',
      section_key: sectionKey,
      section_title: sectionTitle
    }
  }

  function clone(value: FlowDeskFieldOrderValue) {
    return JSON.parse(JSON.stringify(value)) as FlowDeskFieldOrderValue
  }

  function tableName(field: FlowDeskField) {
    const params = context.dependencyParams(field.options?.dependsOn)
    return String(params.table_name || context.values.table_name || '')
  }

  function value(field: FlowDeskField) {
    return normalize(context.values[field.key], tableName(field))
  }

  function setValue(field: FlowDeskField, next: unknown) {
    context.setValue(field, normalize(next, tableName(field)))
  }

  async function load(field: FlowDeskField) {
    if (!field.orderApi) return
    const params = context.dependencyParams(field.options?.dependsOn)
    if (!(field.options?.dependsOn || []).every((key) => !context.isEmpty(params[key]))) {
      setValue(field, { table_name: tableName(field), sections: [] })
      return
    }
    const key = `${field.orderApi}?${JSON.stringify(params)}`
    if (cache[key]) {
      setValue(field, cache[key])
      return
    }
    if (pending[key]) return pending[key]
    const request = context.request<FlowDeskFieldOrderValue>(field.orderApi, { params })
      .then((payload) => {
        const next = normalize(payload, tableName(field))
        cache[key] = clone(next)
        setValue(field, next)
      })
      .catch((error) => {
        context.reportError(context.errorMessage(error, '加载字段排序失败'))
        setValue(field, { table_name: tableName(field), sections: [] })
      })
      .finally(() => { delete pending[key] })
    pending[key] = request
    return request
  }

  function sections(field: FlowDeskField) { return value(field).sections }
  function ungrouped(field: FlowDeskField) {
    return sections(field).find((section) => section.section_key === '') || { section_key: '', section_title: '未分组', collapsed: false, fields: [] }
  }
  function grouped(field: FlowDeskField) { return sections(field).filter((section) => section.section_key !== '') }
  function ungroupedIndex(field: FlowDeskField) { return sections(field).findIndex((section) => section.section_key === '') }
  function groupOriginalIndex(field: FlowDeskField, groupedIndex: number) {
    const group = grouped(field)[groupedIndex]
    return group ? sections(field).findIndex((section) => section.section_key === group.section_key) : -1
  }
  function summary(field: FlowDeskField) {
    const current = value(field)
    const count = current.sections.reduce((total, section) => total + section.fields.length, 0)
    return `${current.table_name || tableName(field) || '未选择表'} · ${current.sections.length} 个分组 · ${count} 个字段`
  }
  function itemKey(item: FlowDeskFieldOrderItem) { return String(item.id ?? item.field_key) }

  function toggleSection(field: FlowDeskField, sectionIndex: number) {
    const next = clone(value(field))
    if (!next.sections[sectionIndex]) return
    next.sections[sectionIndex].collapsed = !next.sections[sectionIndex].collapsed
    setValue(field, next)
  }

  return { cache, normalize, load, value, setValue, tableName, sections, ungrouped, grouped, ungroupedIndex, groupOriginalIndex, summary, itemKey, toggleSection }
}
