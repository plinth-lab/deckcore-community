import type { FlowDeskField, FlowDeskRuleGroup, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsModelContext {
  values: Record<string, unknown>
  configValues: (field: FlowDeskField) => Record<string, unknown>
  matchesRule: (rule: FlowDeskRuleGroup | undefined, values: Record<string, unknown>) => boolean
  rows: (field: FlowDeskField) => RowRecord[]
  emptyRow: (field: FlowDeskField) => RowRecord
}

/** Derives structuredRows field visibility and display columns without owning values or options. */
export function useStructuredRowsModel(context: StructuredRowsModelContext) {
  function fields(field: FlowDeskField) {
    return (field.structuredRows?.fields || []).filter(rowField => rowField.type !== 'hidden')
  }

  function allFields(field: FlowDeskField) {
    return field.structuredRows?.fields || []
  }

  function fixed(field: FlowDeskField) {
    return field.structuredRows?.fixedRows === true
  }

  function fieldDisabled(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
    return field.disabled === true || field.readonly === true || rowField.readonly === true
  }

  function ruleValues(field: FlowDeskField, row: RowRecord) {
    return { ...context.values, ...row, ...context.configValues(field) }
  }

  function ruleDependsOnRow(field: FlowDeskField, rule: FlowDeskRuleGroup | undefined) {
    if (!rule || !Array.isArray(rule.conditions) || !rule.conditions.length) return false
    const rowKeys = new Set(allFields(field).map(item => item.key))
    return rule.conditions.some(cond => typeof cond.field === 'string' && rowKeys.has(cond.field))
  }

  function formRuleValues(field: FlowDeskField) {
    return { ...context.values, ...context.configValues(field) }
  }

  function fieldVisible(field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
    if (rowField.type === 'hidden') return false
    if (!rowField.visibleWhen) return true
    if (!ruleDependsOnRow(field, rowField.visibleWhen)) {
      return context.matchesRule(rowField.visibleWhen, formRuleValues(field))
    }
    return context.matchesRule(rowField.visibleWhen, ruleValues(field, row))
  }

  function visibleFields(field: FlowDeskField, row: RowRecord = {}) {
    const list = fields(field)
    if (!list.some(rowField => Boolean(rowField.visibleWhen))) return list
    return list.filter(rowField => fieldVisible(field, rowField, row))
  }

  function displayFields(field: FlowDeskField) {
    const list = fields(field)
    if (!list.some(rowField => Boolean(rowField.visibleWhen))) {
      return list
    }
    if (!list.some(rowField => ruleDependsOnRow(field, rowField.visibleWhen))) {
      const formCtx = formRuleValues(field)
      return list.filter(rowField => !rowField.visibleWhen || context.matchesRule(rowField.visibleWhen, formCtx))
    }
    const defaultRow = context.emptyRow(field)
    const rows = context.rows(field)
    const rowContexts = rows.length ? rows.map(row => ({ ...defaultRow, ...row })) : [defaultRow]
    const visibleKeys = new Set<string>()
    rowContexts.forEach(row => visibleFields(field, row).forEach(rowField => visibleKeys.add(rowField.key)))
    return list.filter(rowField => visibleKeys.has(rowField.key))
  }

  return { fields, allFields, fixed, fieldDisabled, ruleValues, fieldVisible, visibleFields, displayFields }
}
