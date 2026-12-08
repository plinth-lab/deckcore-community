import { computed, type Ref } from 'vue'
import type { FlowDeskField, FlowDeskForm, FlowDeskOption, FlowDeskRuleGroup, FlowDeskStructuredRowField } from '../schema/types'
import { matchesRule } from '../services/formRules'
import { delimitedTextToRows, rowsToCsvText, rowsToStorageRecord, storageRecordToRows } from '../services/structuredRows'
import type { RowRecord } from '../services/structuredRows'
import { useStructuredRowsStorage } from './useStructuredRowsStorage'
import { useStructuredRowsModel } from './useStructuredRowsModel'
import { useStructuredRowsPresentationMode } from './useStructuredRowsPresentationMode'
import { useStructuredRowsConfigState } from './useStructuredRowsConfigState'
import { useStructuredRowsOptionRuntime } from './useStructuredRowsOptionRuntime'
import { useStructuredRowsDimensions } from './useStructuredRowsDimensions'
import { useStructuredRowsHydration } from './useStructuredRowsHydration'

export interface StructuredRowsHostContext {
  values: Record<string, unknown>
  form: () => FlowDeskForm | undefined
  mode: () => 'edit' | 'detail'
  visibleFields: (fields: FlowDeskField[]) => FlowDeskField[]
  configValues: Record<string, Record<string, unknown>>
  modes: Record<string, 'card' | 'table' | 'json' | 'csv'>
  csvTexts: Record<string, string>
  csvBaseRows: Record<string, RowRecord[]>
  hydratedFields: Record<string, boolean>
  hydrating: Ref<boolean>
  extraColumns: Record<string, number>
  clipboardPrefix: string
  rowOptionsCache: Record<string, FlowDeskOption[]>
  configOptionsCache: Record<string, FlowDeskOption[]>
  rowOptionsPending: Partial<Record<string, Promise<void>>>
  configOptionsPending: Partial<Record<string, Promise<void>>>
  optionCacheKey: (api: string, dependencies?: string[], row?: RowRecord, includeDependencies?: boolean) => string
  dependencyParams: (dependencies?: string[], row?: RowRecord) => Record<string, unknown>
  loadOptions: (api: string, params: Record<string, unknown>) => Promise<FlowDeskOption[]>
  isCurrentKey: (key: string) => boolean
  isAbortError: (error: unknown) => boolean
  isEmpty: (value: unknown) => boolean
  reportError: (error: unknown, fallback: string) => void
  warning: (message: string) => void
  nextTick: (callback: () => void) => void
  fieldOptions: (field: FlowDeskField) => FlowDeskOption[]
  normalizeOptions: (items: unknown) => FlowDeskOption[]
}

/** Owns structuredRows storage/model/view state while the dialog retains values and permissions. */
export function useStructuredRowsHost(context: StructuredRowsHostContext) {
  let model!: ReturnType<typeof useStructuredRowsModel>
  let configState!: ReturnType<typeof useStructuredRowsConfigState>
  let optionRuntime!: ReturnType<typeof useStructuredRowsOptionRuntime>

  function configFields(field: FlowDeskField) { return field.structuredRows?.configFields || [] }
  function fields(field: FlowDeskField) { return model.fields(field) }
  function allFields(field: FlowDeskField) { return model.allFields(field) }
  function rows(field: FlowDeskField) { return storage.rows(field) }
  function configAllValues(field: FlowDeskField) { return configState.allValues(field) }
  function fieldVisible(field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
    return model.fieldVisible(field, rowField, row)
  }
  function cleanRow(field: FlowDeskField, row: RowRecord) {
    const next = { ...row }
    allFields(field).forEach((rowField) => {
      if (rowField.clearWhenHidden !== false && !fieldVisible(field, rowField, next)) delete next[rowField.key]
    })
    return next
  }

  const storage = useStructuredRowsStorage({
    values: context.values,
    fields,
    allFields,
    displayFields: field => model.displayFields(field),
    hasConfigFields: field => configFields(field).length > 0,
    configValues: configAllValues,
    cleanRow,
    isEmpty: context.isEmpty,
    csvTexts: context.csvTexts,
    csvBaseRows: context.csvBaseRows
  })

  model = useStructuredRowsModel({
    values: context.values,
    configValues: configAllValues,
    matchesRule,
    rows,
    emptyRow: field => storage.emptyRow(field)
  })

  function fixed(field: FlowDeskField) { return model.fixed(field) }
  function fieldDisabled(field: FlowDeskField, rowField: FlowDeskStructuredRowField) { return model.fieldDisabled(field, rowField) }
  function configValue(field: FlowDeskField, key: string) { return configState.value(field, key) }
  function initialConfigValues(field: FlowDeskField) { return configState.initialValues(field) }
  function mode(field: FlowDeskField) { return presentationMode.mode(field) }
  function visibleConfigFields(field: FlowDeskField) {
    return configFields(field).filter(item => configState.isVisible(field, item))
  }

  const presentationMode = useStructuredRowsPresentationMode({
    modes: context.modes,
    values: context.values,
    fixed,
    hasDraft: field => rows(field).some(row => Object.entries(row).some(([key, value]) => (
      key.startsWith(context.clipboardPrefix) && value !== '' && value !== null && value !== undefined
    ))),
    ensureCsv: storage.ensureCsvState,
    resetCsv: storage.resetCsvState,
    displayFields: field => model.displayFields(field),
    parseRows: delimitedTextToRows,
    cleanRow,
    csvTexts: context.csvTexts,
    csvBaseRows: context.csvBaseRows,
    warning: context.warning
  })

  configState = useStructuredRowsConfigState({
    values: context.values,
    configValues: context.configValues,
    rows,
    configFields,
    isEmpty: context.isEmpty,
    matchesRule,
    cleanRows: cleanRow,
    mode,
    resetCsv: storage.resetCsvState,
    refreshOptions: field => optionRuntime.loadVisibleConfigOptions(field),
    refreshRowOptions: (field, row) => optionRuntime.loadVisibleRowOptions(field, row)
  })

  optionRuntime = useStructuredRowsOptionRuntime({
    configValues: configAllValues,
    configFields,
    rowFields: fields,
    configVisible: (field, item) => configState.isVisible(field, item),
    rowVisible: fieldVisible,
    configCache: context.configOptionsCache,
    configPending: context.configOptionsPending,
    rowCache: context.rowOptionsCache,
    rowPending: context.rowOptionsPending,
    cacheKey: context.optionCacheKey,
    dependencyParams: context.dependencyParams,
    loadOptions: context.loadOptions,
    isCurrentKey: context.isCurrentKey,
    isAbortError: context.isAbortError,
    reportError: context.reportError
  })

  function loadConfigOptions(field: FlowDeskField, rowField: FlowDeskStructuredRowField) { return optionRuntime.loadConfigOptions(field, rowField) }
  function loadVisibleConfigOptions(field: FlowDeskField) { optionRuntime.loadVisibleConfigOptions(field) }
  function loadRowOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}, field?: FlowDeskField) { return optionRuntime.loadRowOptions(rowField, row, field) }
  function loadDependentRowOptions(field: FlowDeskField, row: RowRecord, key: string) { optionRuntime.loadDependentRowOptions(field, row, key) }
  function hasRemoteRowOptions(field: FlowDeskField) {
    return fields(field).some(rowField => Boolean(rowField.optionsApi))
  }
  function loadVisibleRowOptions(field: FlowDeskField, row: RowRecord) {
    if (!hasRemoteRowOptions(field)) return
    optionRuntime.loadVisibleRowOptions(field, row)
  }

  function rawConfigOptions(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
    const staticOptions = context.normalizeOptions(rowField.options || [])
    if (staticOptions.length) return staticOptions
    if (!rowField.optionsApi) return []
    return context.configOptionsCache[context.optionCacheKey(
      rowField.optionsApi, rowField.dependsOn, configAllValues(field), rowField.remoteOnDependencyChange === true
    )] || []
  }

  function configOptions(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
    return rawConfigOptions(field, rowField)
  }

  const visibleStructuredRows = () => (context.form()?.sections || [])
    .flatMap(section => context.visibleFields(section.fields))
    .filter(field => field.type === 'structuredRows')

  const gridLayouts = computed(() => {
    const layouts: Record<string, { fields: FlowDeskStructuredRowField[]; rowCount: number }> = {}
    visibleStructuredRows().forEach(field => {
      const display = model.displayFields(field)
      const baseExtra = Math.max(0, 10 - display.length)
      const count = Math.max(baseExtra, context.extraColumns[field.key] || 0)
      const extra = Array.from({ length: count }, (_, index) => ({
        key: `${context.clipboardPrefix}${index}`, label: '', type: 'text', valueType: 'string', multiline: true
      } as FlowDeskStructuredRowField))
      layouts[field.key] = { fields: [...display, ...extra], rowCount: Math.max(fixed(field) ? 0 : 10, rows(field).length) }
    })
    return layouts
  })
  function addExtraColumns(field: FlowDeskField, count: number) {
    if (field.disabled || field.readonly) return
    const delta = Math.max(0, Math.floor(Number(count) || 0))
    if (!delta) return
    const displayCount = model.displayFields(field).length
    const baseExtra = Math.max(0, 10 - displayCount)
    const maxExtra = Math.max(0, 200 - displayCount)
    const current = Math.max(baseExtra, context.extraColumns[field.key] || 0)
    context.extraColumns[field.key] = Math.min(maxExtra, current + delta)
  }
  function trimEmptyExtraColumns(field: FlowDeskField) {
    if (field.disabled || field.readonly) return
    const baseExtra = Math.max(0, 10 - model.displayFields(field).length)
    let highestUsed = -1
    rows(field).forEach(row => {
      Object.entries(row).forEach(([key, value]) => {
        if (!key.startsWith(context.clipboardPrefix) || value === '' || value === null || value === undefined) return
        const index = Number(key.slice(context.clipboardPrefix.length))
        if (Number.isInteger(index) && index > highestUsed) highestUsed = index
      })
    })
    context.extraColumns[field.key] = Math.max(baseExtra, highestUsed + 1)
  }
  function tableFields(field: FlowDeskField) { return gridLayouts.value[field.key]?.fields || model.displayFields(field) }
  function tableRows(field: FlowDeskField) { return storage.tableRows(field, fixed(field)) }
  function structuredRowsText(field: FlowDeskField) {
    if (mode(field) === 'json') {
      if (Object.prototype.hasOwnProperty.call(context.csvTexts, field.key)) {
        return context.csvTexts[field.key] || ''
      }
      const allowedKeys = new Set(model.allFields(field).map((item) => item.key))
      const cleanRows = rows(field)
        .filter((row) => storage.hasValue(field, row))
        .map((row) => {
          const item: Record<string, unknown> = {}
          Object.entries(row).forEach(([k, v]) => {
            if (!k.startsWith(context.clipboardPrefix) && (allowedKeys.size === 0 || allowedKeys.has(k))) {
              item[k] = v
            }
          })
          return item
        })
      const serialized = JSON.stringify(cleanRows, null, 2)
      context.csvTexts[field.key] = serialized
      return serialized
    }
    return storage.text(field)
  }
  function structuredRowsReady(field: FlowDeskField) { return hydration.isReady(field) }

  function renderCost(field: FlowDeskField) {
    const fieldRows = rows(field)
    if (!fieldRows.length) return 0
    const visibleCount = model.displayFields(field).length
    return fieldRows.length * Math.max(1, visibleCount + visibleConfigFields(field).length)
  }
  function shouldDefer(fieldsToCheck = visibleStructuredRows()) {
    if (context.mode() === 'detail') return false
    const totalRows = fieldsToCheck.reduce((sum, field) => sum + rows(field).length, 0)
    const totalCost = fieldsToCheck.reduce((sum, field) => sum + renderCost(field), 0)
    return fieldsToCheck.some(field => rows(field).length > 8 || renderCost(field) > 80)
      || fieldsToCheck.length > 3 || totalRows > 16 || totalCost > 80
  }
  function loadAllRowOptions() {
    visibleStructuredRows().forEach(field => {
      if (!structuredRowsReady(field) || !hasRemoteRowOptions(field)) return
      rows(field).forEach(row => loadVisibleRowOptions(field, row))
    })
  }

  const dimensions = useStructuredRowsDimensions({ rows, fixed, tableFields })
  const hydration = useStructuredRowsHydration({
    hydratedFields: context.hydratedFields,
    hydrating: context.hydrating,
    visibleFields: visibleStructuredRows,
    shouldDefer,
    rows,
    loadRows: loadVisibleRowOptions,
    loadAll: loadAllRowOptions
  })

  return {
    storage, model, presentationMode, configState, optionRuntime, dimensions, hydration,
    fields, allFields, rows, fixed, fieldDisabled, configFields, configAllValues, initialConfigValues,
    configValue, visibleConfigFields, configOptions, loadConfigOptions, loadVisibleConfigOptions,
    loadRowOptions, loadDependentRowOptions, loadVisibleRowOptions, visibleStructuredRows,
    tableFields, tableRows, structuredRowsText, structuredRowsReady, shouldDefer, loadAllRowOptions,
    gridLayouts, addExtraColumns, trimEmptyExtraColumns, cleanRow, isDraftField: (field: FlowDeskStructuredRowField) => field.key.startsWith(context.clipboardPrefix),
    hasDraft: (field: FlowDeskField) => rows(field).some(row => Object.entries(row).some(([key, value]) => key.startsWith(context.clipboardPrefix) && value !== '' && value !== null && value !== undefined)),
    renderCost, mode, setMode: presentationMode.setMode, updateCsv: presentationMode.updateCsv,
    isDisplayMode: presentationMode.isMode, defaultMode: presentationMode.defaultMode,
    emptyRow: storage.emptyRow, blankRow: storage.blankRow, ensureCsvState: storage.ensureCsvState,
    resetCsvState: storage.resetCsvState, forAdapter: storage.forAdapter, inputName: storage.inputName,
    hasValue: storage.hasValue, injectConfig: storage.injectConfig, normalizeRows: storage.normalizeRows,
    isStorageRecord: storage.isStorageRecord
  }
}
