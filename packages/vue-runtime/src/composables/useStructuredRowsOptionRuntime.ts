import type { FlowDeskField, FlowDeskOption, FlowDeskStructuredRowField } from '../schema/types'
import type { RowRecord } from '../services/structuredRows'

export interface StructuredRowsOptionRuntimeContext {
  configValues: (field: FlowDeskField) => Record<string, unknown>
  configFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  rowFields: (field: FlowDeskField) => FlowDeskStructuredRowField[]
  configVisible: (field: FlowDeskField, configField: FlowDeskStructuredRowField) => boolean
  rowVisible: (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord) => boolean
  configCache: Record<string, FlowDeskOption[]>
  configPending: Partial<Record<string, Promise<unknown>>>
  rowCache: Record<string, FlowDeskOption[]>
  rowPending: Partial<Record<string, Promise<unknown>>>
  cacheKey: (api: string, dependencies?: string[], scope?: RowRecord, includeDependencies?: boolean) => string
  dependencyParams: (dependencies?: string[], row?: RowRecord) => Record<string, unknown>
  loadOptions: (api: string, params: Record<string, unknown>) => Promise<FlowDeskOption[]>
  isCurrentKey: (key: string) => boolean
  isAbortError: (error: unknown) => boolean
  reportError: (error: unknown, fallback: string) => void
}

/** Centralizes structuredRows option request deduplication and dependency-sensitive fallback caches. */
export function useStructuredRowsOptionRuntime(context: StructuredRowsOptionRuntimeContext) {
  async function loadConfigOptions(field: FlowDeskField, configField: FlowDeskStructuredRowField) {
    if (!configField.optionsApi) return
    const remote = configField.remoteOnDependencyChange === true
    const scope = context.configValues(field)
    const key = context.cacheKey(configField.optionsApi, configField.dependsOn, scope, remote)
    if (context.configCache[key]) return
    if (context.configPending[key]) return context.configPending[key]
    const request = context.loadOptions(
      configField.optionsApi,
      remote ? context.dependencyParams(configField.dependsOn, scope) : {}
    ).then(items => { context.configCache[key] = items }).catch(error => {
      if (!context.isCurrentKey(key)) return
      if (!context.isAbortError(error)) context.reportError(error, '加载选项失败')
      context.configCache[key] = []
    }).finally(() => { delete context.configPending[key] })
    context.configPending[key] = request
    return request
  }

  function loadVisibleConfigOptions(field: FlowDeskField) {
    context.configFields(field).filter(configField => context.configVisible(field, configField))
      .forEach(configField => { void loadConfigOptions(field, configField) })
  }

  async function loadRowOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}, field?: FlowDeskField) {
    if (!rowField.optionsApi) return
    const remote = rowField.remoteOnDependencyChange === true
    const dependencyScope = field ? { ...context.configValues(field), ...row } : row
    const key = context.cacheKey(rowField.optionsApi, rowField.dependsOn, dependencyScope, remote)
    const fallbackKey = context.cacheKey(rowField.optionsApi, rowField.dependsOn, row, remote)
    if (context.rowCache[key]) return
    if (context.rowPending[key]) return context.rowPending[key]
    const request = context.loadOptions(
      rowField.optionsApi,
      remote ? context.dependencyParams(rowField.dependsOn, dependencyScope) : {}
    ).then(items => {
      context.rowCache[key] = items
      context.rowCache[fallbackKey] = items
    }).catch(error => {
      if (!context.isCurrentKey(key)) return
      if (!context.isAbortError(error)) context.reportError(error, '加载选项失败')
      context.rowCache[key] = []
      context.rowCache[fallbackKey] = []
    }).finally(() => { delete context.rowPending[key] })
    context.rowPending[key] = request
    return request
  }

  function loadDependentRowOptions(field: FlowDeskField, row: RowRecord, changedKey: string) {
    context.rowFields(field).forEach(rowField => {
      if (!rowField.optionsApi || rowField.remoteOnDependencyChange !== true
        || !(rowField.dependsOn || []).includes(changedKey)
        || !context.rowVisible(field, rowField, row)) return
      void loadRowOptions(rowField, row, field)
    })
  }

  function loadVisibleRowOptions(field: FlowDeskField, row: RowRecord) {
    context.rowFields(field).forEach(rowField => {
      if (!rowField.optionsApi || !context.rowVisible(field, rowField, row)) return
      void loadRowOptions(rowField, row, field)
    })
  }

  return { loadConfigOptions, loadVisibleConfigOptions, loadRowOptions, loadDependentRowOptions, loadVisibleRowOptions }
}
