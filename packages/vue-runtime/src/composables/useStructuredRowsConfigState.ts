import type { FlowDeskField, FlowDeskRuleGroup, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsConfigStateContext {
  values: Record<string, unknown>
  configValues: Record<string, Record<string, unknown>>
  rows: (field: FlowDeskField) => RowRecord[]
  configFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  isEmpty: (value: unknown) => boolean
  matchesRule: (rule: FlowDeskRuleGroup | undefined, values: Record<string, unknown>) => boolean
  cleanRows: (field: FlowDeskField, row: RowRecord) => RowRecord
  mode: (field: FlowDeskField) => string
  resetCsv: (field: FlowDeskField) => void
  refreshOptions: (field: FlowDeskField) => void
  refreshRowOptions: (field: FlowDeskField, row: RowRecord) => void
}

/** Owns structuredRows config values while option fetching and form values stay with the host. */
export function useStructuredRowsConfigState(context: StructuredRowsConfigStateContext) {
  function allValues(field: FlowDeskField) {
    if (!context.configValues[field.key]) context.configValues[field.key] = initialValues(field)
    return context.configValues[field.key]
  }

  function initialValues(field: FlowDeskField) {
    const rows = context.rows(field)
    return context.configFields(field).reduce<Record<string, unknown>>((config, configField) => {
      const firstRowValue = rows.find(row => !context.isEmpty(row[configField.key]))?.[configField.key]
      config[configField.key] = firstRowValue ?? configField.defaultValue ?? ''
      return config
    }, {})
  }

  function value(field: FlowDeskField, key: string) {
    return allValues(field)[key] ?? ''
  }

  function update(field: FlowDeskField, key: string, nextValue: unknown) {
    allValues(field)[key] = nextValue
    context.values[field.key] = context.rows(field).map(row => context.cleanRows(field, { ...row }))
    if (context.mode(field) === 'csv') context.resetCsv(field)
    context.refreshOptions(field)
    const currentRows = context.rows(field)
    if (currentRows.length) {
      currentRows.forEach(row => context.refreshRowOptions(field, row))
    } else {
      context.refreshRowOptions(field, {})
    }
  }

  function isSelect(field: FlowDeskStructuredRowField) {
    return field.type === 'select' || field.type === 'fieldPicker'
  }

  function isVisible(field: FlowDeskField, configField: FlowDeskStructuredRowField) {
    return context.matchesRule(configField.visibleWhen, {
      ...context.values,
      ...allValues(field)
    })
  }

  return { allValues, initialValues, value, update, isSelect, isVisible }
}
