import { computed, h, nextTick, onBeforeUnmount, onMounted, reactive, withDirectives, ref, shallowRef, watch, toRefs } from 'vue'
import type { PropType } from 'vue'
import type { OptionRowBinding } from '../directives/optionRow'
import type {
  FlowDeskField,
  FlowDeskFieldOrderValue,
  FlowDeskForm,
  FlowDeskFormSection,
  FlowDeskOption,
  FlowDeskSharedLookupSource,
  FlowDeskStructuredRowField
} from '../schema/types'
import { fieldOptionsForValues, fieldRequiredState, isFieldVisible, matchesRule } from '../services/formRules'
import { copyOptionToClipboard } from '../services/optionClipboard'
import { flowDeskErrorMessage, requestJson } from '../services/http'
import { flowDeskMessage, flowDeskToast } from '../services/flowDeskAlert'
import { readFlowDeskBootstrap } from '../bootstrap'
import { loadRemoteOptions as loadSharedRemoteOptions } from '../services/remoteOptions'
import {
  FD_SELECT_ALL_VALUE,
  normalizeTreeSelectValues,
  optionTreeSignature,
  toggleMultiSelectNodeValue
} from '../services/selectDisplay'
import {
  normalizeVirtualMultiSelectUpdate,
  usesVirtualOptions,
  virtualMultiSelectModel
} from '../services/virtualOptions'
import {
  cascadingOptionsForField,
  pruneInvalidCascadingValues
} from '../services/cascadingOptions'
import { OptionDataRuntime } from '../runtime/options/OptionDataRuntime'
import {
  SelectControlRuntime,
  treeDefaultExpandAll,
  treeDefaultExpandedKeys
} from '../runtime/options/SelectControlRuntime'
import { measureOptionPanelWidth } from '../services/optionPanelWidth'
import type { CascadingOptionIndex, CascadingOptionLevel } from '../services/cascadingOptions'
import {
  delimitedTextToRows,
  rowsToCsvText,
  rowsToStorageRecord,
  storageRecordToRows
} from '../services/structuredRows'
import type { RowRecord } from '../services/structuredRows'
import { useStructuredRowsHydration } from './useStructuredRowsHydration'
import { useStructuredRowsConfigState } from './useStructuredRowsConfigState'
import { useStructuredRowsOptionRuntime } from './useStructuredRowsOptionRuntime'
import { useStructuredRowsModel } from './useStructuredRowsModel'
import { useFormLookup } from './useFormLookup'
import { useServerFieldDerivation } from './useServerFieldDerivation'
import { useUploadField } from './useUploadField'
import { useFieldOrderRuntime } from './useFieldOrderRuntime'
import { useFormAutoFill } from './useFormAutoFill'
import { useFormOptionValues } from './useFormOptionValues'
import { useSharedLookupRuntime } from './useSharedLookupRuntime'
import { useFormFieldOptions } from './useFormFieldOptions'
import { useFormInitialization } from './useFormInitialization'
import { useFormSubmitPipeline } from './useFormSubmitPipeline'
import { useFormDiff } from './useFormDiff'
import { useStructuredRowsStorage } from './useStructuredRowsStorage'
import { useStructuredRowsDimensions } from './useStructuredRowsDimensions'
import { useFormPayload } from './useFormPayload'
import { useFormDialogGeometry } from './useFormDialogGeometry'
import { useFormDateRuntime } from './useFormDateRuntime'
import { useFormFieldSelectRuntime } from './useFormFieldSelectRuntime'
import { useFormUploadDisplayRuntime } from './useFormUploadDisplayRuntime'
import { useFormOptionPinning, type OptionPinField } from './useFormOptionPinning'
import { useFormFieldAdapterBridge } from './useFormFieldAdapterBridge'
import { useFormFieldOptionProjection } from './useFormFieldOptionProjection'
import { useFormFieldVisibility } from './useFormFieldVisibility'
import { useStructuredRowsPresentationMode } from './useStructuredRowsPresentationMode'
import { useStructuredRowsDisplayRuntime } from './useStructuredRowsDisplayRuntime'
import { useStructuredRowsOptionDisplay } from './useStructuredRowsOptionDisplay'
import { useFormDialogValueRuntime } from './useFormDialogValueRuntime'
import { useStructuredRowsHost } from './useStructuredRowsHost'
import { useFormDialogSubmitRuntime } from './useFormDialogSubmitRuntime'
import { useFormDialogActions } from './useFormDialogActions'
import { useFormDialogFieldBindings } from './useFormDialogFieldBindings'
import { useFormDialogLifecycleBindings } from './useFormDialogLifecycleBindings'
import { useFormUploadLifecycle } from './useFormUploadLifecycle'
import { useFormDialogOptionSources } from './useFormDialogOptionSources'
import { useFormDialogFieldOrderBindings } from './useFormDialogFieldOrderBindings'
import { useFormDialogViewBindings } from './useFormDialogViewBindings'
import { useFormDialogReuseWatcher } from './useFormDialogReuseWatcher'
import { useFormDialogLabelBindings, type FieldNoteAction } from './useFormDialogLabelBindings'
import { useFormDialogStructuredRowsEditorBindings } from './useFormDialogStructuredRowsEditorBindings'
import { useFormOptionNormalization } from './useFormOptionNormalization'
import { useFormOptionLifecycle } from './useFormOptionLifecycle'
import { useSelectDisplayRuntime } from './useSelectDisplayRuntime'
import { useStructuredRowsSelectRuntime } from './useStructuredRowsSelectRuntime'
import { useStructuredRowsSelectActions } from './useStructuredRowsSelectActions'
import { useFormFieldPresentation } from './useFormFieldPresentation'
import { useStructuredGridSelection } from './useStructuredGridSelection'
import {
  builtinFieldAdapterRegistry,
  type FieldAdapterRegistry,
  type FieldAdapterRuntime
} from '../runtime/fields'

export interface DeckCoreFormDialogProps {
  visible: boolean
  form?: FlowDeskForm
  initialValues?: Record<string, unknown>
  mode?: "edit" | "detail"
  operation?: "create" | "edit" | "detail"
  embedded?: boolean
  cancelVisible?: boolean
  submitVisible?: boolean
  submitLabel?: string
  dialogAppendTo?: string | HTMLElement
  loading?: boolean
  submitting?: boolean
  loadingMessage?: string
  loadingError?: string
  subjectCacheKey?: string
  fieldAdapterRegistry?: FieldAdapterRegistry
  optionDataRuntime?: OptionDataRuntime
}
export type DeckCoreFormDialogEmit = {
  (event: 'update:visible', value: boolean): void
  (event: 'submit', values: Record<string, unknown>): void
  (event: 'open-schema-tab', payload: { tabId: string; title?: string }): void
  (event: 'open-schema-form-tab', payload: { tabId: string; formKey: string; title: string; rowKey: string; row: Record<string, unknown> }): void
}

type DeckCoreFormDialogResolvedProps = DeckCoreFormDialogProps & {
  mode: 'edit' | 'detail'
  operation: 'create' | 'edit' | 'detail'
  embedded: boolean
  cancelVisible: boolean
  submitVisible: boolean
  submitLabel: string
  loading: boolean
  loadingMessage: string
  loadingError: string
}

type TemplateSuggestion = { value: string; label: string }
type TemplateSuggestionCallback = (items: TemplateSuggestion[]) => void

export function useDeckCoreFormDialogRuntime(inputProps: DeckCoreFormDialogProps, emit: DeckCoreFormDialogEmit) {
const props = inputProps as DeckCoreFormDialogResolvedProps
// Playground 沙盒下禁用表单子加载器发起远端请求，避免用户输入远端 API 配置时泄露 HTTP 请求。
const sandboxedRequestJson = (<T>(url: string, reqOptions?: Parameters<typeof requestJson<T>>[1]) => {
  if (props.optionDataRuntime?.isRemoteDisabled?.()) {
    return Promise.resolve({} as T)
  }
  return requestJson<T>(url, reqOptions)
}) as typeof requestJson
const fieldAdapterRuntime = computed<FieldAdapterRuntime>(() => (
  props.fieldAdapterRegistry || builtinFieldAdapterRegistry
).forConsumer(props.embedded ? 'embedded' : 'modal'))

function fieldLabel(field: FlowDeskField) {
  return field.label || ''
}

const values = reactive<Record<string, unknown>>({})
const validationErrors = reactive<Record<string, string>>({})
const numberFieldRawEmpty = new Set<string>()

const fieldVisibility = useFormFieldVisibility({
  form: () => props.form,
  mode: () => props.mode,
  operation: () => props.operation,
  values,
  isVisible: field => isFieldVisible(field, values),
  isArrayField: isArrayValueField,
  isEmpty: isEmptyValue
})
const allFormFields = fieldVisibility.allFields
const visibleSectionFields = fieldVisibility.sectionFields
const visibleFormSections = fieldVisibility.visibleSections
const clearHiddenFormValues = fieldVisibility.clearHiddenValues
const fieldWithOperationState = fieldVisibility.withOperationState
const isFieldOperationDisabled = fieldVisibility.operationDisabled
const isFieldDisabledForOperation = fieldVisibility.disabled
const isFieldOperationVisible = fieldVisibility.operationVisible

let structuredRowsHost!: ReturnType<typeof useStructuredRowsHost>
function structuredRowsFields(field: FlowDeskField) {
  return structuredRowsHost ? structuredRowsHost.fields(field) : (field.structuredRows?.fields || []).filter(rowField => rowField.type !== 'hidden')
}
function structuredRowsAllFields(field: FlowDeskField) {
  return structuredRowsHost ? structuredRowsHost.allFields(field) : (field.structuredRows?.fields || [])
}
function structuredRowsRows(field: FlowDeskField) {
  if (structuredRowsHost) return structuredRowsHost.rows(field)
  return Array.isArray(values[field.key]) ? values[field.key] as RowRecord[] : []
}
function isStructuredRowsReady(field: FlowDeskField) {
  return structuredRowsHost ? structuredRowsHost.structuredRowsReady(field) : true
}
function scheduleStructuredRowsHydration() {
  if (structuredRowsHost) structuredRowsHost.hydration.schedule()
}

const optionNormalization = useFormOptionNormalization({
  values,
  optionSubjectKey: () => optionSubjectKey(),
  isEmpty: isEmptyValue,
  fields: allFormFields,
  structuredRowsFields
})
const normalizeOptionItems = optionNormalization.normalizeOptionItems
const optionValueSignature = optionNormalization.optionValueSignature
const optionDependencySignature = optionNormalization.optionDependencySignature
const parseOptionDependencySignature = optionNormalization.parseOptionDependencySignature
const optionDependenciesChanged = optionNormalization.optionDependenciesChanged
const optionDependencyParams = optionNormalization.dependencyParams
const optionDependenciesReady = optionNormalization.dependenciesReady
const optionCacheKey = optionNormalization.optionCacheKey
const normalizeOptionValue = optionNormalization.normalizeOptionValue
const normalizeDependencyValue = optionNormalization.normalizeDependencyValue

const fieldAdapterBridge = useFormFieldAdapterBridge({
  registry: () => props.fieldAdapterRegistry || builtinFieldAdapterRegistry,
  runtime: () => fieldAdapterRuntime.value,
  values,
  operation: () => props.operation,
  visibleFields: () => props.form?.sections.flatMap(section => visibleSectionFields(section.fields)) || [],
  structuredRowsFields: structuredRowsAllFields,
  fieldOptions,
  structuredRowsValue: (field) => structuredRowsForAdapter(field),
  requiredState: (field) => fieldRequiredState(field, values, props.operation),
  label: fieldLabel,
  validationErrors
})
const assertFormFieldAdapters = fieldAdapterBridge.assertFormFieldAdapters
const fieldAdapterControl = fieldAdapterBridge.control
const adapterField = fieldAdapterBridge.adaptField
const adapterValidationError = fieldAdapterBridge.validateVisibleFields
const validationErrorCount = fieldAdapterBridge.validationErrorCount

assertFormFieldAdapters(props.form)
watch(
  () => [props.form, props.fieldAdapterRegistry],
  () => assertFormFieldAdapters(props.form),
  { flush: 'sync' }
)

function isMultiSelectField(field: FlowDeskField) {
  return field.multiple === true || field.type === 'multiSelect'
}

function isArrayValueField(field: FlowDeskField) {
  return isMultiSelectField(field) || field.type === 'checkbox' || field.type === 'selectionTable'
}
const formLookup = useFormLookup({
  form: () => props.form,
  values,
  request: sandboxedRequestJson,
  serialize: (field, value) => fieldAdapterRuntime.value.serialize(adapterField(field), value, values),
  isEmpty: isEmptyValue,
  label: fieldLabel,
  matchesRule
})
const formLookupState = formLookup.state
const formLookupSubmitDisabled = formLookup.submitDisabled
const formLookupStatusText = formLookup.statusText
const formLookupStatusType = formLookup.statusType
const serverDerivation = useServerFieldDerivation({
  form: () => props.form,
  operation: () => props.operation,
  visible: () => props.visible,
  initialValues: () => props.initialValues,
  values,
  fields: allFormFields,
  isEmpty: isEmptyValue,
  signature: stableAutoFillSignature,
  request: sandboxedRequestJson,
  errorMessage: flowDeskErrorMessage
})
const serverDeriveStates = serverDerivation.states
const optionValues = useFormOptionValues({
  values,
  fields: allFormFields,
  initialValues: () => props.initialValues,
  operation: () => props.operation,
  fieldOptions,
  isEmpty: isEmptyValue,
  isArrayField: isArrayValueField,
  isMultiSelect: isMultiSelectField,
  dependencyReady: (field) => optionDependenciesReady(field.options?.dependsOn),
  signature: stableAutoFillSignature
})
const autoFill = useFormAutoFill({
  values,
  fields: allFormFields,
  initialValues: () => props.initialValues,
  operation: () => props.operation,
  preserveInitialSourceChange: () => props.form?.edit?.preserveInitialSourceChange === true,
  isEmpty: isEmptyValue,
  isArrayField: isArrayValueField,
  options: fieldOptions,
  leafOptions,
  splitValue: splitSelectValue,
  selectedAdditionalValues,
  signature: stableAutoFillSignature
})
const userEditBaselines = new Map<string, string>()
const uploadParseStates = reactive<Record<string, { status: 'pending' | 'error'; message: string }>>({})
const uploadWarnings = reactive<Record<string, string>>({})
const uploadInputRevisions = reactive<Record<string, number>>({})
const uploadField = useUploadField({
  values,
  parseStates: uploadParseStates,
  warnings: uploadWarnings,
  inputRevisions: uploadInputRevisions,
  hasField: (key) => allFormFields().some((candidate) => candidate.key === key),
  isVisible: (field) => isFieldOperationVisible(field) && isFieldVisible(field, values),
  signature: stableAutoFillSignature,
  request: sandboxedRequestJson,
  errorMessage: flowDeskErrorMessage,
  reportError: (message) => flowDeskMessage.error(message)
})
const selectedUploadFiles = uploadField.selectedFiles
const applyingUploadResults = uploadField.applyingResults
const diffConfirm = reactive<{
  visible: boolean
  pendingPayload: Record<string, unknown>
  changes: Array<{
    key: string
    label: string
    oldText: string
    newText: string
  }>
}>({
  visible: false,
  pendingPayload: {},
  changes: []
})
const formDialogBody = shallowRef<HTMLElement>()
const structuredRowsModes = reactive<Record<string, 'card' | 'table' | 'json' | 'csv'>>({})
const structuredRowsEditingCells = reactive<Record<string, string>>({})
const structuredGrid = useStructuredGridSelection()
const structuredGridExtraColumns = reactive<Record<string, number>>({})
const structuredGridClipboardPrefix = '__fd_clipboard_'
const structuredRowsSelectedCells = reactive<Record<string, { rowIndex: number; fieldKey: string }>>({})
const structuredRowsSelectedRows = reactive<Record<string, { indices: number[]; anchor: number }>>({})
const structuredRowsPendingRows = shallowRef<{
  fieldKey: string
  mode: 'copy' | 'cut'
  indices: number[]
  rows: RowRecord[]
} | null>(null)
const structuredRowsPendingCells = shallowRef<import('./useStructuredRowsClipboard').PendingStructuredRowsCells | null>(null)
const structuredRowsContextMenu = reactive({
  visible: false,
  fieldKey: '',
  rowIndex: -1,
  x: 0,
  y: 0
})
const structuredRowsContextMenuStyle = computed(() => ({
  left: `${structuredRowsContextMenu.x}px`,
  top: `${structuredRowsContextMenu.y}px`
}))
const structuredRowsConfigValues = reactive<Record<string, Record<string, unknown>>>({})
const structuredRowsCsvTexts = reactive<Record<string, string>>({})
const structuredRowsCsvBaseRows = reactive<Record<string, RowRecord[]>>({})
const structuredRowsHydratedFields = reactive<Record<string, boolean>>({})
const structuredRowsHydrating = ref(false)
const structuredRowTreeProps = {
  label: 'label',
  value: 'value',
  children: 'children',
  disabled: 'disabled'
}
// Snapshots are replaced atomically, never mutated; nested option rows need no Vue proxies.
const structuredRowOptionsCache = reactive<Record<string, FlowDeskOption[]>>({})
const structuredRowsConfigOptionsCache = reactive<Record<string, FlowDeskOption[]>>({})
const fieldOrderRuntime = useFieldOrderRuntime({
  values,
  isEmpty: isEmptyValue,
  dependencyParams: optionDependencyParams,
  request: sandboxedRequestJson,
  reportError: (message) => flowDeskMessage.error(message),
  errorMessage: flowDeskErrorMessage,
  setValue: (field, value) => { values[field.key] = value }
})
const fieldOrderCache = fieldOrderRuntime.cache
const fieldOrderBindings = useFormDialogFieldOrderBindings(fieldOrderRuntime)
const selectControlRuntime = new SelectControlRuntime()
const virtualSelectQueries = selectControlRuntime.queries
const optionPinning = useFormOptionPinning({
  scope: () => props.form?.key,
  selectAllValue: FD_SELECT_ALL_VALUE
})
const optionPinRevision = optionPinning.revision
let formDialogDisposed = false

let dialogListenersBound = false
function activateDialogRuntime() {
  if (formDialogDisposed) return
  if (!dialogListenersBound) {
    document.addEventListener('pointerdown', handleStructuredRowsOutsidePointerDown, true)
    document.addEventListener('keydown', handleStructuredRowsCancelKeydown, true)
    dialogListenersBound = true
  }
  formFieldOptions.startRefreshTimer()
}

function deactivateDialogRuntime() {
  if (dialogListenersBound) {
    document.removeEventListener('pointerdown', handleStructuredRowsOutsidePointerDown, true)
    document.removeEventListener('keydown', handleStructuredRowsCancelKeydown, true)
    dialogListenersBound = false
  }
  formFieldOptions.stopRefreshTimer()
}

onMounted(() => {
  if (props.visible) {
    activateDialogRuntime()
  }
})

watch(() => props.visible, (visible) => {
  if (visible) {
    activateDialogRuntime()
  } else {
    deactivateDialogRuntime()
  }
})
const optionSources = useFormDialogOptionSources({
  values,
  fields: allFormFields,
  subject: optionSubjectKey,
  form: () => props.form,
  sessionRevision: () => readFlowDeskBootstrap().user?.sessionRevision,
  providedOptionDataRuntime: props.optionDataRuntime,
  request: sandboxedRequestJson,
  normalizeOptions: normalizeOptionItems,
  isCurrentKey: isCurrentOptionCacheKey,
  isCurrentForm: (form: unknown) => !formDialogDisposed && props.form === form,
  isEmpty: isEmptyValue,
  selectAllValue: FD_SELECT_ALL_VALUE,
  subjectCacheKey: () => String(props.subjectCacheKey || ''),
  mode: () => props.mode,
  optionCacheKey,
  dependencyParams: optionDependencyParams,
  dependenciesReady: optionDependenciesReady,
  shouldLoad: shouldLoadFieldOptions,
  loadOptions: loadOptionsApi,
  isCurrentFormKey: isCurrentOptionCacheKey,
  isAbortError: isOptionAbortError,
  isDisposed: () => formDialogDisposed,
  onLoaded: () => { applyAutoFillFields(); normalizeDynamicOptionValues() },
  onError: (message: string) => flowDeskMessage.error(message)
})
const ownsOptionDataRuntime = optionSources.ownsOptionDataRuntime
const optionDataRuntime = optionSources.optionDataRuntime
const sharedLookup = optionSources.sharedLookup
const formFieldOptions = optionSources.formFieldOptions
const fieldOptionsCache = optionSources.fieldOptionsCache
const fieldOptionsPending = optionSources.fieldOptionsPending
const nonCacheableFormSelectors = optionSources.nonCacheableFormSelectors
const sharedLookupRows = sharedLookup.rows
const sharedLookupIndexes = sharedLookup.indexes
const sharedLookupReady = sharedLookup.ready
const sharedLookupSelectAllIntents = sharedLookup.selectAllIntents
const structuredRowOptionsPending: Partial<Record<string, Promise<void>>> = {}
const structuredRowsConfigOptionsPending: Partial<Record<string, Promise<void>>> = {}

async function loadFieldOptions(field: FlowDeskField) { return optionSources.loadFieldOptions(field) }
function formSelectorSubject(field: FlowDeskField) { return optionSources.formSelectorSubject(field) }
async function loadSessionFormOptions(field: FlowDeskField, key: string, refreshOnly = false): Promise<FlowDeskOption[]> {
  return optionSources.loadSessionFormOptions(field, key, refreshOnly)
}
/** Hidden, detail-excluded, or edit-label-only fields do not issue option requests. */
function shouldLoadFieldOptions(field: FlowDeskField) {
  if (props.loading) {
    return false
  }
  if (props.operation === 'edit' && field.editMode === 'label') {
    return false
  }
  return isFieldOperationVisible(field)
    && isFieldVisible(field, values)
    && (props.mode !== 'detail' || field.detailVisible !== false)
}
function retryFieldSharedLookup(field: FlowDeskField) {
  const source = optionSources.fieldSharedLookupSource(field)
  if (!source) return
  const key = optionSources.sharedLookupKey(field)
  if (sharedLookupReady[key] === true) return
  void optionSources.loadFieldOptions(field)
}
async function loadSharedLookupSnapshot(field: FlowDeskField, key: string) { return optionSources.loadSharedLookupSnapshot(field, key) }
function fieldSharedLookupSource(field: FlowDeskField) { return optionSources.fieldSharedLookupSource(field) }
function sharedLookupKey(field: FlowDeskField) { return optionSources.sharedLookupKey(field) }
function sharedLookupIndex(key: string, levels: CascadingOptionLevel[]) { return optionSources.sharedLookupIndex(key, levels) }
function sharedLookupLevels(source: FlowDeskSharedLookupSource | null) { return optionSources.sharedLookupLevels(source) }
function sharedLookupGroups() { return optionSources.sharedLookupGroups() }
function updateFieldSharedLookupSelectAllIntent(field: FlowDeskField, value: unknown) { optionSources.updateFieldSharedLookupSelectAllIntent(field, value) }
function clearFieldSharedLookupSelectAllIntent(field: FlowDeskField) { optionSources.clearFieldSharedLookupSelectAllIntent(field) }
function syncFormSharedLookupSelectAllValues(key: string, levels: CascadingOptionLevel[]) { optionSources.syncFormSharedLookupSelectAllValues(key, levels) }
function reconcileFormSharedLookupSelectAllIntents(key: string, levels: CascadingOptionLevel[]) { optionSources.reconcileFormSharedLookupSelectAllIntents(key, levels) }
function pruneLoadedFormSharedLookupValues(key: string, levels: CascadingOptionLevel[]) { optionSources.pruneLoadedFormSharedLookupValues(key, levels) }

const structuredRowDrag = reactive({ fieldKey: '', rowIndex: -1, overKey: '' })
const optionMenuHost = shallowRef<HTMLElement | null>(null)
const optionMenuField = shallowRef<OptionPinField | null>(null)
const optionCopyMenu = reactive({
  visible: false,
  x: 0,
  y: 0,
  value: '',
  label: ''
})
let initializingFormValues = false
const formLabelWidth = computed(() => `${computedLabelWidth()}px`)
const viewBindings = useFormDialogViewBindings({
  dialogAppendTo: () => props.dialogAppendTo,
  mode: () => props.mode,
  form: () => props.form,
  operation: () => props.operation,
  values,
  validationErrors,
  formLabelWidth: () => formLabelWidth.value,
  fieldOptions,
  fieldRequired: (field: FlowDeskField) => fieldRequiredState(field, values, props.operation),
  optionDependenciesReady: fieldOptionDependenciesReady,
  isMultiSelect: isMultiSelectField,
  setValue: (key: string, value: unknown) => { values[key] = value }
})
const dialogAppendTarget = viewBindings.appendTarget
const configuredDialogWidth = viewBindings.configuredWidth
const dialogTitle = viewBindings.title
const dialogGeometry = viewBindings.geometry
const dialogScopedToPage = viewBindings.dialogScopedToPage
const dialogWidth = viewBindings.dialogWidth
const dialogResize = dialogGeometry.resize
const dialogStyle = viewBindings.dialogStyle
const fieldPresentation = viewBindings.presentation
const labelBindings = useFormDialogLabelBindings({
  values,
  form: () => props.form,
  visibleSectionFields,
  fieldPresentation,
  emit
})
const runFieldNoteAction = labelBindings.runFieldNoteAction
const formDateRuntime = viewBindings.date
const monthDayAnchorDate = viewBindings.monthDayAnchorDate
const uploadDisplayRuntime = viewBindings.uploadDisplay
// 单调序号跨弹窗会话有效；关闭、重置或卸载后旧请求不能回填新表单。
const reuseLoading = ref(false)
let reuseRequestGeneration = 1

function applyNoEmptyDefaults() {
  autoFill.applyDefaults()
}

function refreshInitialTemplateValues() {
  autoFill.refreshTemplates()
}

function applyAutoFillFields(mode: 'initial' | 'interactive' = 'interactive') {
  autoFill.apply(mode)
}

function resetServerDerivations() {
  serverDerivation.reset()
}

function initializeServerDerivations() {
  serverDerivation.initialize()
}

function updateServerDerivations() {
  serverDerivation.update()
}

function retryServerDerivation(source: string) {
  serverDerivation.retry(source)
}

function stableAutoFillSignature(value: unknown): string {
  if (value === undefined || value === null) {
    return ''
  }
  if (Array.isArray(value)) {
    return JSON.stringify(value.map((item) => stableAutoFillSignature(item)))
  }
  if (typeof value === 'object') {
    return JSON.stringify(Object.keys(value as Record<string, unknown>).sort().reduce<Record<string, unknown>>((result, key) => {
      result[key] = stableAutoFillSignature((value as Record<string, unknown>)[key])
      return result
    }, {}))
  }
  return String(value)
}

function loadVisibleFieldOrders() {
  props.form?.sections.forEach((section) => {
    section.fields.forEach((field) => {
      if (field.type === 'fieldOrder') {
        loadFieldOrder(field)
      }
    })
  })
}

function loadFieldOrder(field: FlowDeskField) { return fieldOrderBindings.load(field) }
const fieldOrderValue = fieldOrderBindings.value
const fieldOrderTableName = fieldOrderBindings.tableName
const fieldOrderSections = fieldOrderBindings.sections
const fieldOrderUngrouped = fieldOrderBindings.ungrouped
const fieldOrderGrouped = fieldOrderBindings.grouped
const fieldOrderUngroupedIndex = fieldOrderBindings.ungroupedIndex
const fieldOrderGroupOriginalIndex = fieldOrderBindings.groupOriginalIndex
const setFieldOrderValue = fieldOrderBindings.setValue
const normalizeFieldOrderValue = fieldOrderBindings.normalize
const fieldOrderSummary = fieldOrderBindings.summary
const fieldOrderItemKey = fieldOrderBindings.itemKey
const toggleFieldOrderSection = fieldOrderBindings.toggleSection

const fieldNote = fieldPresentation.fieldNote
const fieldStyle = fieldPresentation.fieldStyle
const sectionDividerStyle = fieldPresentation.sectionDividerStyle
const textareaRows = fieldPresentation.textareaRows
const formItemClasses = fieldPresentation.formItemClasses
const fieldRequiredStatus = fieldPresentation.fieldRequiredStatus
const fieldControlClasses = fieldPresentation.fieldControlClasses
const fieldControlDisabled = fieldPresentation.fieldControlDisabled
const isReadonlyTextField = fieldPresentation.isReadonlyText
const isEditLabelField = fieldPresentation.isEditLabel
const formOptionLabelValue = fieldPresentation.optionLabelValue
const isMultiLineField = fieldPresentation.isMultiLine
const flattenFormOptions = fieldPresentation.flattenOptions

function estimateLabelPx(text: string) {
  let width = 0
  for (const ch of text) {
    width += ch.charCodeAt(0) > 255 ? 14 : 8
  }
  return width
}

function computedLabelWidth() {
  const labels = props.form?.sections
    .flatMap((section) => visibleSectionFields(section.fields))
    .filter((field) => !['structuredRows', 'selectionTable'].includes(field.type))
    .map((field) => plainLabelText(fieldLabel(field))) || []
  const maxPx = labels.reduce((max, label) => Math.max(max, estimateLabelPx(label)), 0)
  // 留出必填/已填状态徽标（15px）与间距，且上限收紧到 184px 防止长标签拖出大片空白
  return Math.max(112, Math.min(184, maxPx + 42))
}

function plainLabelText(label: string) {
  return fieldPresentation.plainLabelText(label)
}

structuredRowsHost = useStructuredRowsHost({
  values,
  form: () => props.form,
  mode: () => props.mode,
  visibleFields: fields => visibleSectionFields(fields),
  configValues: structuredRowsConfigValues,
  modes: structuredRowsModes,
  csvTexts: structuredRowsCsvTexts,
  csvBaseRows: structuredRowsCsvBaseRows,
  hydratedFields: structuredRowsHydratedFields,
  hydrating: structuredRowsHydrating,
  extraColumns: structuredGridExtraColumns,
  clipboardPrefix: structuredGridClipboardPrefix,
  rowOptionsCache: structuredRowOptionsCache,
  configOptionsCache: structuredRowsConfigOptionsCache,
  rowOptionsPending: structuredRowOptionsPending,
  configOptionsPending: structuredRowsConfigOptionsPending,
  optionCacheKey,
  dependencyParams: optionDependencyParams,
  loadOptions: loadOptionsApi,
  isCurrentKey: isCurrentOptionCacheKey,
  isAbortError: isOptionAbortError,
  isEmpty: isEmptyValue,
  reportError: (error, fallback) => flowDeskMessage.error(flowDeskErrorMessage(error, fallback)),
  warning: message => flowDeskMessage.warning(message),
  nextTick,
  fieldOptions,
  normalizeOptions: normalizeOptionItems
})

const structuredRowsStorage = structuredRowsHost.storage
const structuredRowsModel = structuredRowsHost.model
const structuredRowsPresentationMode = structuredRowsHost.presentationMode
const structuredRowsConfigState = structuredRowsHost.configState
const structuredRowsOptionRuntime = structuredRowsHost.optionRuntime
const structuredRowsDimensions = structuredRowsHost.dimensions
const structuredRowsHydration = structuredRowsHost.hydration
const structuredRowsFixed = structuredRowsHost.fixed
const structuredRowFieldDisabled = structuredRowsHost.fieldDisabled
const structuredRowsConfigFields = structuredRowsHost.configFields
const structuredRowsConfigAllValues = structuredRowsHost.configAllValues
const initialStructuredRowsConfigValues = structuredRowsHost.initialConfigValues
const structuredRowsConfigValue = structuredRowsHost.configValue
const visibleStructuredRowsConfigFields = structuredRowsHost.visibleConfigFields
const structuredRowsConfigOptions = (field: FlowDeskField, configField: FlowDeskStructuredRowField) => {
  void optionPinRevision.value
  return optionPinning.order(configField.key, structuredRowsHost.configOptions(field, configField), false)
}
const isStructuredRowsConfigSelect = (configField: FlowDeskStructuredRowField) => structuredRowsConfigState.isSelect(configField)
const isStructuredRowsConfigFieldVisible = (field: FlowDeskField, configField: FlowDeskStructuredRowField) => structuredRowsConfigState.isVisible(field, configField)
const structuredRowRuleValues = (field: FlowDeskField, row: RowRecord) => structuredRowsModel.ruleValues(field, row)
const isStructuredRowFieldVisible = (field: FlowDeskField, rowField: FlowDeskStructuredRowField, row: RowRecord = {}) => structuredRowsModel.fieldVisible(field, rowField, row)
const visibleStructuredRowsFields = (field: FlowDeskField, row: RowRecord = {}) => structuredRowsModel.visibleFields(field, row)
const structuredRowsDisplayFields = (field: FlowDeskField) => structuredRowsModel.displayFields(field)
const structuredGridLayouts = structuredRowsHost.gridLayouts
const structuredRowsTableFields = structuredRowsHost.tableFields
const structuredRowsTableRows = structuredRowsHost.tableRows
const structuredRowsBlankRow = structuredRowsHost.blankRow
const structuredRowsEmptyRow = structuredRowsHost.emptyRow
const structuredRowsText = structuredRowsHost.structuredRowsText
const ensureStructuredRowsCsvState = structuredRowsHost.ensureCsvState
const resetStructuredRowsCsvState = structuredRowsHost.resetCsvState
const structuredRowsForAdapter = structuredRowsHost.forAdapter
const structuredRowsInputName = structuredRowsHost.inputName
const structuredRowHasValue = structuredRowsHost.hasValue
const injectStructuredRowsConfig = structuredRowsHost.injectConfig
const normalizeStructuredRowsArray = structuredRowsHost.normalizeRows
const isStorageRecord = structuredRowsHost.isStorageRecord
const structuredRowsMode = structuredRowsHost.mode
const setStructuredRowsMode = structuredRowsHost.setMode
const updateStructuredRows = structuredRowsHost.updateCsv
const isStructuredRowsDisplayMode = structuredRowsHost.isDisplayMode
const defaultStructuredRowsMode = structuredRowsHost.defaultMode
const visibleFormStructuredRows = structuredRowsHost.visibleStructuredRows
const structuredRowsRenderCost = structuredRowsHost.renderCost
const isLargeStructuredRowsField = (field: FlowDeskField) => structuredRowsRows(field).length > 8 || structuredRowsRenderCost(field) > 80
const loadAllVisibleStructuredRowOptions = structuredRowsHost.loadAllRowOptions
const cleanStructuredRow = structuredRowsHost.cleanRow
const isStructuredGridDraftField = structuredRowsHost.isDraftField
const structuredGridHasDraftData = structuredRowsHost.hasDraft
const addStructuredGridExtraColumns = structuredRowsHost.addExtraColumns
const trimStructuredGridEmptyExtraColumns = structuredRowsHost.trimEmptyExtraColumns

function updateStructuredRowsConfigCell(field: FlowDeskField, key: string, value: unknown) {
  structuredRowsConfigState.update(field, key, value)
}

function openOptionCopyMenu(event: MouseEvent, option: FlowDeskOption, field?: OptionPinField) {
  event.preventDefault()
  event.stopPropagation()
  optionMenuField.value = field || null
  optionMenuHost.value = (event.target as HTMLElement)?.closest<HTMLElement>('.fd-ui-select-content, .fd-ui-vselect-content, .fd-ui-popover-content') || null
  optionCopyMenu.visible = true
  optionCopyMenu.x = event.clientX
  optionCopyMenu.y = event.clientY
  optionCopyMenu.value = String(option.value ?? '')
  optionCopyMenu.label = String(option.label ?? '')
  document.addEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
}

function handleOptionCopyMenuOutsidePointerDown(event: PointerEvent) {
  if (event.button === 2) return
  const target = event.target as HTMLElement | null
  if (target?.closest('.fd-option-copy-menu')) return
  optionCopyMenu.visible = false
  document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
}

function closeOptionCopyMenu() {
  optionCopyMenu.visible = false
  document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
}

function pinContextOption() {
  if (!optionMenuField.value) return
  toggleFieldOptionPin(optionMenuField.value, { label: optionCopyMenu.label, value: optionCopyMenu.value })
  closeOptionCopyMenu()
}

async function copyOptionText(text: string) {
  const copied = await copyOptionToClipboard(text, optionMenuHost.value)
  if (copied) flowDeskToast.success('已复制')
  else flowDeskToast.error('复制失败')
  closeOptionCopyMenu()
}

async function copyFieldValue(field: FlowDeskField) {
  const text = String(values[field.key] ?? '')
  if (!text) return
  await navigator.clipboard?.writeText(text)
  flowDeskToast.success('已复制')
}

const formDialogValueRuntime = useFormDialogValueRuntime({
  values,
  rawEmpty: numberFieldRawEmpty,
  isEmpty: isEmptyValue,
  isReadonlyText: isReadonlyTextField,
  fieldNote,
  optionLabelValue: formOptionLabelValue,
  structuredRowsValue: structuredRowsForAdapter,
  detailAdapter: (field, value) => fieldAdapterRuntime.value.detail(adapterField(field as FlowDeskField), value, values)
})
const detailUsesOptionLabel = formDialogValueRuntime.detailUsesOptionLabel
const staticTextValue = formDialogValueRuntime.staticTextValue
const detailValue = formDialogValueRuntime.detailValue
const detailColumns = formDialogValueRuntime.detailColumns
const numberFieldModelValue = formDialogValueRuntime.numberModelValue
const handleNumberFieldInput = formDialogValueRuntime.handleNumberInput
const updateNumberFieldValue = formDialogValueRuntime.updateNumberValue
const handleNumberFieldBlur = formDialogValueRuntime.handleNumberBlur
const dateInputId = formDialogValueRuntime.dateInputId
const fieldInputId = formDialogValueRuntime.fieldInputId
const fieldInputName = formDialogValueRuntime.fieldInputName

const structuredRowsSelectRuntime = useStructuredRowsSelectRuntime({
  configOptions: structuredRowsConfigOptions,
  rowOptions: structuredRowOptions,
  usesVirtualOptions: selectUsesVirtualOptions,
  hasNestedOptions: hasNestedOptionItems,
  splitValue: splitSelectValue,
  matchingValue: matchingOptionValue,
  normalizeVirtualMultiSelect: normalizeVirtualMultiSelectUpdate,
  virtualMultiSelectModel,
  normalizeTreeValues: normalizeTreeSelectValues,
  treeOptions: (options) => selectControlRuntime.treeOptions(options),
  updateCell: (field, row, key, value) => updateStructuredRowsCell(field, row, key, value)
})

const structuredRowsOptionDisplay = useStructuredRowsOptionDisplay({
  values,
  cache: structuredRowOptionsCache,
  optionRevision: optionPinRevision,
  optionCacheKey,
  normalizeOptions: normalizeOptionItems,
  orderOptions: (key, options, includeDefault) => optionPinning.order(key, options, includeDefault)
})

function structuredRowOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
  return structuredRowsOptionDisplay.options(rowField, row)
}

function rawStructuredRowOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}) {
  return structuredRowsOptionDisplay.rawOptions(rowField, row)
}

function templateFieldSuggestions(
  rowField: FlowDeskStructuredRowField,
  row: RowRecord,
  query: string,
  callback: (items: Array<{ value: string; label: string }>) => void
) {
  structuredRowsOptionDisplay.templateFieldSuggestions(rowField, row, query, flattenOptions, callback)
}

function updateStructuredRowsCell(field: FlowDeskField, rowIndex: number, rowFieldKey: string, value: unknown) {
  structuredRowsEditor.updateCell(field, rowIndex, rowFieldKey, value)
}

const isStructuredRowTreeSelect = structuredRowsSelectRuntime.isTreeSelect
const isStructuredRowSelect = structuredRowsSelectRuntime.isSelect

const structuredRowsDisplayRuntime = useStructuredRowsDisplayRuntime({
  rows: structuredRowsRows,
  fields: structuredRowsFields,
  displayFields: structuredRowsDisplayFields,
  fieldVisible: isStructuredRowFieldVisible,
  options: structuredRowOptions,
  isSelect: isStructuredRowSelect,
  isTreeSelect: isStructuredRowTreeSelect,
  splitValue: splitSelectValue,
  flattenOptions,
  isEmpty: isEmptyValue,
  configValue: structuredRowsConfigValue,
  validationFields: () => props.form?.sections.flatMap(section => visibleSectionFields(section.fields)) || []
})
const structuredRowsMeta = structuredRowsDisplayRuntime.meta
const structuredRowCardTitle = structuredRowsDisplayRuntime.cardTitle
const structuredRowCardSummary = structuredRowsDisplayRuntime.cardSummary
const structuredRowsCellPreview = structuredRowsDisplayRuntime.cellPreview
const structuredRowsCellValue = structuredRowsDisplayRuntime.cellValue
const structuredRowsDuplicateFixedValues = structuredRowsDisplayRuntime.duplicateFixedValues
const structuredRowFieldError = structuredRowsDisplayRuntime.fieldError
const structuredRowsValidationError = structuredRowsDisplayRuntime.validationError

const structuredRowsEditorContext = {
  visible: props.visible,
  body: formDialogBody,
  values,
  extraColumns: structuredGridExtraColumns,
  editingCells: structuredRowsEditingCells,
  selectedCells: structuredRowsSelectedCells,
  selectedRows: structuredRowsSelectedRows,
  pendingRows: structuredRowsPendingRows,
  pendingCells: structuredRowsPendingCells,
  contextMenu: structuredRowsContextMenu,
  contextMenuStyle: structuredRowsContextMenuStyle,
  drag: structuredRowDrag,
  grid: structuredGrid,
  dimensions: {
    rowResize: structuredRowsDimensions.rowResize,
    columnResize: structuredRowsDimensions.columnResize,
    cardFieldStyle: structuredRowsDimensions.cardFieldStyle,
    controlStyle: structuredRowsDimensions.controlStyle,
    autoHeight: structuredRowsDimensions.autoHeight,
    tableHeightStyle: structuredRowsDimensions.tableHeightStyle,
    startRowHeightResize: structuredRowsDimensions.startRowHeightResize,
    tableColumnWidth: structuredRowsDimensions.tableColumnWidth,
    startColumnResize: structuredRowsDimensions.startColumnResize
  },
  rows: structuredRowsRows,
  tableRows: structuredRowsTableRows,
  tableFields: structuredRowsTableFields,
  displayFields: structuredRowsDisplayFields,
  allFields: structuredRowsAllFields,
  fixed: structuredRowsFixed,
  rowFieldDisabled: structuredRowFieldDisabled,
  fieldVisible: isStructuredRowFieldVisible,
  blankRow: structuredRowsBlankRow,
  cleanRow: cleanStructuredRow,
  cellValue: structuredRowsCellValue,
  rowOptions: structuredRowOptions,
  flattenOptions,
  loadDependentOptions: loadDependentStructuredRowOptions,
  loadVisibleOptions: loadVisibleStructuredRowOptions,
  loadAllOptions: loadAllVisibleStructuredRowOptions,
  scrollToLatest: scrollStructuredRowsToLatest,
  nextTick,
  inputName: structuredRowsInputName,
  clearRecord,
  cssEscape,
  isMultiline: (rowField: FlowDeskStructuredRowField) => structuredRowInputMultiline(rowField) === true,
  warning: (message: string) => flowDeskMessage.warning(message),
  copyClipboard: async (text: string) => { await copyOptionToClipboard(text) }
}
const structuredRowsEditorBindings = useFormDialogStructuredRowsEditorBindings({ editorContext: structuredRowsEditorContext })
const structuredRowsEditor = structuredRowsEditorBindings.editor
const structuredRowsMutations = structuredRowsEditorBindings.mutations
const structuredRowsRowActions = structuredRowsEditorBindings.rowActions
const structuredRowsDismissal = structuredRowsEditorBindings.dismissal
const structuredRowsGridSelection = structuredRowsEditorBindings.gridSelection
const structuredRowsKeyboard = structuredRowsEditorBindings.keyboard
const structuredRowsClipboard = structuredRowsEditorBindings.clipboard
function structuredRowCardFieldStyle(rowField: FlowDeskStructuredRowField) {
  return structuredRowsDimensions.cardFieldStyle(rowField)
}
function structuredRowFieldControlStyle(rowField: FlowDeskStructuredRowField) {
  return structuredRowsDimensions.controlStyle(rowField)
}
function structuredRowFieldAutoHeight(rowField: FlowDeskStructuredRowField) {
  return structuredRowsDimensions.autoHeight(rowField)
}
function structuredRowTableHeightStyle(field: FlowDeskField, rowIndex: number) {
  return structuredRowsDimensions.tableHeightStyle(field, rowIndex)
}
function structuredRowTableColumnWidth(field: FlowDeskField, rowField: FlowDeskStructuredRowField) {
  return structuredRowsDimensions.tableColumnWidth(field, rowField)
}
function isStructuredRowSelected(field: FlowDeskField, rowIndex: number) { return structuredRowsEditorBindings.isRowSelected(field, rowIndex) }
function structuredRowCellKey(rowIndex: number, fieldKey: string) { return structuredRowsEditorBindings.cellKey(rowIndex, fieldKey) }
function isStructuredRowCellEditing(field: FlowDeskField, row: number, key: string) { return structuredRowsEditorBindings.isCellEditing(field, row, key) }
function startStructuredRowCellEdit(field: FlowDeskField, row: number, key: string) { structuredRowsEditorBindings.startEdit(field, row, key) }
function finishStructuredRowCellEdit(field: FlowDeskField) { structuredRowsEditorBindings.finishEdit(field) }
function handleStructuredRowsOutsidePointerDown(event: PointerEvent) { structuredRowsEditorBindings.handleOutsidePointerDown(event) }
function clearStructuredRowsSelection() { structuredRowsEditorBindings.clearSelection() }
function handleStructuredRowsCancelKeydown(event: KeyboardEvent) { structuredRowsEditorBindings.handleCancelKeydown(event) }
function openStructuredRowsContextMenu(event: MouseEvent, field: FlowDeskField, row: number) { structuredRowsEditorBindings.openContextMenu(event, field, row) }
function closeStructuredRowsContextMenu() { structuredRowsEditorBindings.closeContextMenu() }
function selectStructuredRow(field: FlowDeskField, row: number, event?: PointerEvent) { structuredRowsEditorBindings.selectRow(field, row, event) }
function extendStructuredRow(field: FlowDeskField, row: number) { structuredRowsEditorBindings.extendRow(field, row) }
function insertStructuredRow(field: FlowDeskField, row: number) { structuredRowsEditorBindings.insertRow(field, row) }
function copyStructuredRow(field: FlowDeskField, row: number) { return structuredRowsEditorBindings.copyRow(field, row) }
function cutStructuredRow(field: FlowDeskField, row: number) { return structuredRowsEditorBindings.cutRow(field, row) }
function insertPendingStructuredRows(field: FlowDeskField, row: number) { structuredRowsEditorBindings.insertPending(field, row) }
function structuredGridBounds(field: FlowDeskField) { return structuredRowsEditorBindings.bounds(field) }
function isStructuredGridCellSelected(field: FlowDeskField, row: number, key: string) { return structuredRowsEditorBindings.isCellSelected(field, row, key) }
function isStructuredGridColumnSelected(field: FlowDeskField, column: number) { return structuredRowsEditorBindings.isColumnSelected(field, column) }
function isStructuredGridHeaderRowSelected(field: FlowDeskField) { return structuredRowsEditorBindings.isHeaderRowSelected(field) }
function selectStructuredGridHeaderRow(field: FlowDeskField, event: PointerEvent) { structuredRowsEditorBindings.selectHeaderRow(field, event) }
function focusStructuredGrid(field: FlowDeskField) { structuredRowsEditorBindings.focusGrid(field) }
function handleStructuredGridCellPointerDown(field: FlowDeskField, row: number, key: string, event: PointerEvent) { structuredRowsEditorBindings.handleCellPointerDown(field, row, key, event) }
function extendStructuredGridCell(field: FlowDeskField, row: number, key: string, event: PointerEvent) { structuredRowsEditorBindings.extendCell(field, row, key, event) }
function selectStructuredGridColumn(field: FlowDeskField, column: number, event: PointerEvent) { structuredRowsEditorBindings.selectColumn(field, column, event) }
function extendStructuredGridColumn(field: FlowDeskField, column: number, event: PointerEvent) { structuredRowsEditorBindings.extendColumn(field, column, event) }
function handleStructuredGridCopy(field: FlowDeskField, event: ClipboardEvent) { structuredRowsEditorBindings.handleCopy(field, event) }
function clearStructuredGridCells(field: FlowDeskField) { structuredRowsEditorBindings.clearCells(field) }
function handleStructuredGridCut(field: FlowDeskField, event: ClipboardEvent) { structuredRowsEditorBindings.handleCut(field, event) }
function handleStructuredRowsPaste(field: FlowDeskField, event: ClipboardEvent) { structuredRowsEditorBindings.handlePaste(field, event) }
function handleStructuredRowsKeydown(field: FlowDeskField, event: KeyboardEvent) { structuredRowsEditorBindings.handleKeydown(field, event) }
function handleStructuredRowsTextInput(field: FlowDeskField, text: string) { structuredRowsEditorBindings.handleTextInput(field, text) }
function undoStructuredRows(field: FlowDeskField) { structuredRowsEditorBindings.undo(field) }
function redoStructuredRows(field: FlowDeskField) { structuredRowsEditorBindings.redo(field) }
function updateStructuredRowsSelectCell(
  field: FlowDeskField,
  row: number,
  rowField: FlowDeskStructuredRowField,
  sourceRow: RowRecord,
  value: unknown
) {
  structuredRowsEditorBindings.updateSelectCell(
    field,
    row,
    rowField,
    sourceRow,
    value,
    (nextValue, targetRowField, targetRow) =>
      normalizeStructuredRowSelectUpdate(
        nextValue,
        targetRowField,
        structuredRowOptions(targetRowField, targetRow)
      )
  )
}
function addStructuredRow(field: FlowDeskField) { structuredRowsEditorBindings.addRow(field) }
function removeStructuredRow(field: FlowDeskField, row: number) { structuredRowsEditorBindings.removeRow(field, row) }
function structuredRowDragKey(field: FlowDeskField, row: number) { return structuredRowsEditorBindings.dragKey(field, row) }
function startStructuredRowDrag(field: FlowDeskField, row: number, event: DragEvent) { structuredRowsEditorBindings.startDrag(field, row, event) }
function clearStructuredRowDragOver(field: FlowDeskField, row: number) { structuredRowsEditorBindings.clearDragOver(field, row) }
function dropStructuredRow(field: FlowDeskField, row: number) { structuredRowsEditorBindings.dropRow(field, row) }
function clearStructuredRowDrag() { structuredRowsEditorBindings.clearDrag() }
function startStructuredRowHeightResize(event: PointerEvent, field: FlowDeskField, row: number) { structuredRowsEditorBindings.startRowHeightResize(event, field, row) }
function startStructuredRowColumnResize(event: PointerEvent, field: FlowDeskField, key: string) { structuredRowsEditorBindings.startColumnResize(event, field, key) }
function selectUsesVirtualOptions(
  owner: FlowDeskField | FlowDeskStructuredRowField,
  options: FlowDeskOption[]
) {
  return usesVirtualOptions(owner, options)
}

function virtualSelectOptions(
  key: string,
  options: FlowDeskOption[],
  multiple = false
) {
  return selectControlRuntime.virtualOptions(key, options, multiple)
}

function virtualSelectFilterMethod(key: string) {
  return selectControlRuntime.filterMethod(key)
}

function virtualTreePopoverWidth(owner: FlowDeskField | FlowDeskStructuredRowField) {
  // Structured rows expose raw arrays while normal fields wrap options in config;
  // measuring their current source directly avoids the old fixed 520px cap.
  const options = Array.isArray((owner as { options?: unknown }).options)
    ? structuredRowOptions(owner as FlowDeskStructuredRowField)
    : fieldOptions(owner as FlowDeskField)
  const width = measureOptionPanelWidth(options)
  return Math.max(280, Math.min(720, Number(owner.width || 350), width))
}

function selectPlaceholder(owner: FlowDeskField | FlowDeskStructuredRowField) {
  if (typeof owner.placeholder === 'string' && owner.placeholder.trim() !== '') {
    return owner.placeholder
  }
  return '请选择'
}

let fieldBindings!: ReturnType<typeof useFormDialogFieldBindings>
function structuredRowsConfigVirtualSelectKey(field: FlowDeskField, configField: FlowDeskStructuredRowField) {
  return `config:${field.key}:${configField.key}`
}
function structuredRowVirtualSelectKey(field: FlowDeskField, rowIndex: number, rowField: FlowDeskStructuredRowField) {
  return `row:${field.key}:${rowIndex}:${rowField.key}`
}
function structuredRowInputMultiline(rowField: FlowDeskStructuredRowField) {
  return rowField.multiline || rowField.complex
}
function fieldOptions(field: FlowDeskField) { return fieldBindings.fieldOptions(field) }
function selectionTableRows(field: FlowDeskField) { return fieldBindings.selectionTableRows(field) }
function selectionTableColumns(field: FlowDeskField) { return fieldBindings.selectionTableColumns(field) }
function selectionTableSelectedValues(field: FlowDeskField) { return fieldBindings.selectionTableSelectedValues(field) }
function rawFieldOptions(field: FlowDeskField) { return fieldBindings.rawFieldOptions(field) }
function hasNestedOptionItems(options: FlowDeskOption[]) { return options.some(option => Array.isArray(option.children) && option.children.length > 0) }
const canPinFieldOption = optionPinning.canPin
const fieldOptionRowBindings = (field: OptionPinField, option: FlowDeskOption, select?: () => void): OptionRowBinding => optionPinning.rowBinding(field, option, (event) => openOptionCopyMenu(event, option, field), select)
const isFieldOptionPinned = optionPinning.isPinned
const toggleFieldOptionPin = optionPinning.toggle
function captureHistoricalOptionValues() { optionValues.capture() }
function normalizeDynamicOptionValues() { optionValues.normalize() }
function clearUnavailableDependentOptionValues() { optionValues.clearUnavailable() }
function leafOptions(options: FlowDeskOption[]): FlowDeskOption[] { return optionValues.leaf(options) }
function selectedAdditionalValues() { return optionValues.selectedAdditionalValues() }
function normalizedDefaultValues(field: FlowDeskField) { return optionValues.normalizedDefaults(field) }
function splitSelectValue(value: unknown) { return optionValues.split(value) }
fieldBindings = useFormDialogFieldBindings({
  values, fieldOptions: fieldOptions, setUserFieldValue, fieldControlDisabled,
  clearFieldSharedLookupSelectAllIntent, updateFieldSharedLookupSelectAllIntent, hasNestedOptionItems,
  splitSelectValue, matchingOptionValue, isEmptyValue, selectControlRuntime, structuredRowsSelectRuntime,
  normalizeTreeSelectValues, toggleMultiSelectNodeValue, structuredRowOptions, structuredRowFieldDisabled,
  updateStructuredRowsCell, optionPinRevision, optionPinning, normalizeOptionItems, fieldOptionsForValues,
  fieldSharedLookupSource, sharedLookupLevels, sharedLookupIndex, sharedLookupKey, cascadingOptionsForField,
  fieldOptionsCache, optionCacheKey, leafOptions, flattenOptions
})
const fieldVirtualSelectKey = fieldBindings.fieldVirtualSelectKey
const fieldUsesVirtualSelect = fieldBindings.fieldUsesVirtualSelect
const fieldUsesVirtualTreeSelect = fieldBindings.fieldUsesVirtualTreeSelect
const fieldHasGroupedOptions = fieldBindings.fieldHasGroupedOptions
const fieldTreeOptions = fieldBindings.fieldTreeOptions
const structuredRowsConfigUsesVirtualSelect = fieldBindings.structuredRowsConfigUsesVirtualSelect
const structuredRowUsesVirtualSelect = fieldBindings.structuredRowUsesVirtualSelect
const structuredRowUsesVirtualTreeSelect = fieldBindings.structuredRowUsesVirtualTreeSelect
const structuredRowSelectValue = fieldBindings.structuredRowSelectValue
const structuredRowVirtualSelectValue = fieldBindings.structuredRowVirtualSelectValue
const updateStructuredRowsVirtualSelectCell = fieldBindings.updateStructuredRowsVirtualSelectCell
const structuredRowTreeOptions = fieldBindings.structuredRowTreeOptions
const normalizeStructuredRowSelectUpdate = fieldBindings.normalizeStructuredRowSelectUpdate
const fieldMultiSelectValue = fieldBindings.fieldMultiSelectValue
const fieldFlatMultiSelectValue = fieldBindings.fieldFlatMultiSelectValue
const fieldVirtualMultiSelectValue = fieldBindings.fieldVirtualMultiSelectValue
const updateFieldVirtualMultiSelect = fieldBindings.updateFieldVirtualMultiSelect
const updateFieldMultiSelect = fieldBindings.updateFieldMultiSelect
const updateFieldFlatMultiSelect = fieldBindings.updateFieldFlatMultiSelect
const fieldSelectDisplayItems = fieldBindings.fieldSelectDisplayItems
const visibleFieldSelectTags = fieldBindings.visibleFieldSelectTags
const hiddenFieldSelectTagCount = fieldBindings.hiddenFieldSelectTagCount
const selectDisplayAvailableWidth = fieldBindings.selectDisplayAvailableWidth
const removeFieldSelectTag = fieldBindings.removeFieldSelectTag
const handleFieldTreeNodeClick = fieldBindings.handleFieldTreeNodeClick
const structuredRowSelectDisplayItems = fieldBindings.structuredRowSelectDisplayItems
const visibleStructuredRowSelectTags = fieldBindings.visibleStructuredRowSelectTags
const hiddenStructuredRowSelectTagCount = fieldBindings.hiddenStructuredRowSelectTagCount
const structuredRowSelectedLabel = fieldBindings.structuredRowSelectedLabel
const removeStructuredRowSelectTag = fieldBindings.removeStructuredRowSelectTag
const handleStructuredRowTreeNodeClick = fieldBindings.handleStructuredRowTreeNodeClick
const fieldChoiceOptions = fieldBindings.fieldChoiceOptions
const setUserRadioValue = fieldBindings.setUserRadioValue
const selectSingleFieldOption = fieldBindings.selectSingleFieldOption
const uploadLifecycle = useFormUploadLifecycle({
  fields: allFormFields,
  values,
  isVisible: (field: FlowDeskField) => isFieldOperationVisible(field) && isFieldVisible(field, values),
  signature: stableAutoFillSignature,
  initializing: () => initializingFormValues,
  selectedFiles: selectedUploadFiles,
  applyingResults: applyingUploadResults,
  parseStates: uploadParseStates,
  warnings: uploadWarnings,
  upload: uploadField
})
const updateUploadField = uploadLifecycle.update
const parseUploadedFile = uploadLifecycle.parse
const clearUploadField = uploadLifecycle.clear
const uploadBackingFieldKey = uploadLifecycle.backingFieldKey
const uploadDisplayValue = uploadDisplayRuntime.displayValue
const isUploadField = uploadDisplayRuntime.isUploadField
const uploadDownloadRecord = uploadDisplayRuntime.downloadRecord
const uploadDownloadName = uploadDisplayRuntime.downloadName
const uploadDownloadHref = uploadDisplayRuntime.downloadHref
const uploadDownloadHrefFromValue = uploadDisplayRuntime.downloadHrefFromValue

function matchingOptionValue(
  value: unknown,
  options: FlowDeskOption[]
): string | number | null | undefined {
  return optionValues.matching(value, options)
}

function isOptionValue(value: string | number | null | undefined): value is string | number {
  return value !== undefined && value !== null
}

function flattenOptions(options: FlowDeskOption[]): FlowDeskOption[] {
  return optionValues.flatten(options)
}

async function loadOptionsApi(api: string, params: Record<string, unknown>) {
  return loadSharedRemoteOptions(optionDataRuntime, optionSubjectKey(), api, params, normalizeOptionItems)
}

async function loadStructuredRowsConfigOptions(field: FlowDeskField, configField: FlowDeskStructuredRowField) {
  return structuredRowsOptionRuntime.loadConfigOptions(field, configField)
}

function loadVisibleStructuredRowsConfigOptions(field: FlowDeskField) {
  structuredRowsOptionRuntime.loadVisibleConfigOptions(field)
}

async function loadStructuredRowOptions(rowField: FlowDeskStructuredRowField, row: RowRecord = {}, field?: FlowDeskField) {
  return structuredRowsOptionRuntime.loadRowOptions(rowField, row, field)
}

function loadDependentStructuredRowOptions(field: FlowDeskField, row: RowRecord, changedKey: string) {
  structuredRowsOptionRuntime.loadDependentRowOptions(field, row, changedKey)
}

function loadVisibleStructuredRowOptions(field: FlowDeskField, row: RowRecord) {
  structuredRowsOptionRuntime.loadVisibleRowOptions(field, row)
}

function fieldOptionDependenciesReady(field: FlowDeskField) {
  if (field.options?.remoteOnDependencyChange !== true) {
    return true
  }
  return optionDependenciesReady(field.options?.dependsOn)
}

function optionSubjectKey(value = props.subjectCacheKey) {
  return String(value || 'anonymous')
}

function isOptionAbortError(error: unknown) {
  return (error instanceof DOMException && error.name === 'AbortError')
    || (typeof error === 'object' && error !== null && (error as { code?: unknown }).code === 'OPTION_REQUEST_STALE')
}

function isCurrentOptionCacheKey(key: string) {
  return key.startsWith(`${optionSubjectKey()}|`)
}

function clearRecord(record: Record<string, unknown>) {
  Object.keys(record).forEach((key) => delete record[key])
}

function scrollStructuredRowsToLatest(field: FlowDeskField) {
  if (typeof document === 'undefined') {
    return
  }
  const root = document.querySelector<HTMLElement>(`[data-fd-structured-key="${cssEscape(field.key)}"]`)
  const scrollTarget = root?.querySelector<HTMLElement>('[data-fd-structured-scroll]')
  if (!scrollTarget) {
    return
  }
  const rowIndex = Math.max(0, structuredRowsRows(field).length - 1)
  const rowElement = scrollTarget.querySelector<HTMLElement>(`[data-fd-structured-row="${rowIndex}"]`)
  if (rowElement && typeof rowElement.scrollIntoView === 'function') {
    rowElement.scrollIntoView({
      block: 'end',
      inline: 'nearest',
      behavior: 'smooth'
    })
    return
  }
  if (typeof scrollTarget.scrollTo === 'function') {
    scrollTarget.scrollTo({
      top: scrollTarget.scrollHeight,
      behavior: 'smooth'
    })
    return
  }
  scrollTarget.scrollTop = scrollTarget.scrollHeight
}

function isEmptyValue(value: unknown) {
  return value === undefined
    || value === null
    || value === ''
    || (Array.isArray(value) && value.length === 0)
}

function resetFormLookupState() {
  formLookup.reset()
}

function runFormLookup() {
  return formLookup.run()
}

let formDialogSubmitRuntime!: ReturnType<typeof useFormDialogSubmitRuntime>
function setUserFieldValue(key: string, value: unknown) { formDialogSubmitRuntime.setUserFieldValue(key, value) }
const submit = () => formDialogSubmitRuntime.submit()
const submitPayload = () => formDialogSubmitRuntime.submitPayload()
const shouldConfirmDiff = () => formDialogSubmitRuntime.shouldConfirmDiff()
const buildDiffChanges = (payload: Record<string, unknown>) => formDialogSubmitRuntime.buildDiffChanges(payload)
const normalizedDiffValueForField = (field: FlowDeskField, value: unknown) => formDialogSubmitRuntime.normalizedDiffValueForField(field, value)
const diffComparisonValue = (field: FlowDeskField, value: unknown) => formDialogSubmitRuntime.diffComparisonValue(field, value)
const stableDiffText = (value: unknown) => formDialogSubmitRuntime.stableDiffText(value)
const diffValueText = (value: unknown) => formDialogSubmitRuntime.diffValueText(value)
function cancelDiffConfirm() { formDialogSubmitRuntime.cancelDiffConfirm() }
function confirmDiffSave() { formDialogSubmitRuntime.confirmDiffSave() }
const editGroupValueSignature = (field: FlowDeskField, value: unknown) => formDialogSubmitRuntime.editGroupValueSignature(field, value)

/** Restore the values and transient validation state captured when this form was opened. */
function resetFormState() {
  formInitialization.reset()
}

onBeforeUnmount(() => {
  formDialogDisposed = true
  deactivateDialogRuntime()
  sharedLookupIndexes.clear()
  formFieldOptions.dispose()
  reuseRequestGeneration += 1
  uploadField.reset()
  formLookup.reset()
  document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
  if (ownsOptionDataRuntime) {
    optionDataRuntime.disposeAll()
  }
  structuredRowsHydration.invalidate()
  dialogGeometry.dispose()
  structuredRowsDimensions.stopAll()
})

function cssEscape(value: string) {
  if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
    return CSS.escape(value)
  }
  return value.replace(/["\\]/g, '\\$&')
}
const formDialogActions = useFormDialogActions({
  closeStructuredRowsContextMenu,
  handleStructuredRowsPaste,
  handleStructuredGridCopy,
  handleStructuredGridCut,
  handleStructuredRowsKeydown,
  handleStructuredRowsTextInput,
  undoStructuredRows,
  redoStructuredRows,
  structuredRowTableColumnWidth,
  isStructuredGridColumnSelected,
  isStructuredGridDraftField,
  addStructuredGridExtraColumns,
  trimStructuredGridEmptyExtraColumns,
  selectStructuredGridColumn,
  extendStructuredGridColumn,
  startStructuredRowColumnResize,
  structuredRowTableHeightStyle,
  isStructuredRowSelected,
  selectStructuredRow,
  extendStructuredRow,
  openStructuredRowsContextMenu,
  isStructuredRowFieldVisible,
  structuredRowFieldError,
  structuredRowFieldAutoHeight,
  isStructuredRowCellEditing,
  isStructuredGridCellSelected,
  isStructuredGridHeaderRowSelected,
  selectStructuredGridHeaderRow,
  structuredRowCellKey,
  structuredRowFieldControlStyle,
  handleStructuredGridCellPointerDown,
  extendStructuredGridCell,
  startStructuredRowCellEdit,
  structuredRowsFixed,
  structuredRowsRows,
  removeStructuredRow,
  startStructuredRowHeightResize,
  structuredRowDragKey,
  startStructuredRowDrag,
  clearStructuredRowDragOver,
  dropStructuredRow,
  clearStructuredRowDrag,
  structuredRowCardTitle,
  structuredRowCardSummary,
  structuredRowCardFieldStyle,
  visibleStructuredRowsFields,
  structuredRowsConfigFields,
  visibleStructuredRowsConfigFields,
  structuredRowsConfigValue,
  updateStructuredRowsConfigCell,
  structuredRowsConfigOptions,
  isStructuredRowsConfigSelect,
  structuredRowsConfigUsesVirtualSelect,
  structuredRowsConfigVirtualSelectKey,
  virtualSelectOptions,
  virtualSelectFilterMethod,
  selectPlaceholder,
  fieldOptionRowBindings,
  openOptionCopyMenu,
  structuredRowsMode,
  setStructuredRowsMode,
  addStructuredRow,
  isStructuredRowsReady,
  structuredRowDrag,
  structuredRowsTableFields,
  structuredRowsTableRows,
  structuredRowsPendingRows,
  structuredRowsPendingCells,
  structuredRowsSelectedCells,
  structuredRowsContextMenu,
  structuredRowsContextMenuStyle,
  structuredRowUsesVirtualTreeSelect,
  structuredRowUsesVirtualSelect,
  structuredRowVirtualSelectKey,
  structuredRowsCellPreview,
  structuredRowsCellValue,
  structuredRowsInputName,
  structuredRowSelectValue,
  structuredRowOptions,
  structuredRowFieldDisabled,
  virtualTreePopoverWidth,
  treeDefaultExpandedKeys,
  treeDefaultExpandAll,
  handleStructuredRowTreeNodeClick,
  structuredRowSelectDisplayItems,
  visibleStructuredRowSelectTags,
  removeStructuredRowSelectTag,
  hiddenStructuredRowSelectTagCount,
  structuredRowSelectedLabel,
  isStructuredRowTreeSelect,
  structuredRowVirtualSelectValue,
  updateStructuredRowsVirtualSelectCell,
  structuredRowTreeOptions,
  updateStructuredRowsSelectCell,
  isStructuredRowSelect,
  updateStructuredRowsCell,
  structuredRowInputMultiline,
  templateFieldSuggestions,
  insertPendingStructuredRows,
  insertStructuredRow,
  copyStructuredRow,
  cutStructuredRow,
  structuredRowsText,
  fieldInputId,
  fieldInputName,
  updateStructuredRows,
  structuredRowsMeta,
  structuredRowTreeProps,
  visibleSectionFields,
  fieldLabel,
  isUploadField,
  uploadDownloadHref,
  uploadDownloadName,
  uploadDisplayValue,
  detailValue,
  detailColumns,
  formItemClasses,
  fieldRequiredStatus,
  fieldNote,
  runFieldNoteAction,
  uploadInputRevisions,
  monthDayAnchorDate,
  fieldOrderValue,
  fieldOrderSummary,
  setFieldOrderValue,
  selectionTableRows,
  selectionTableColumns,
  selectionTableSelectedValues,
  fieldControlDisabled,
  fieldAdapterControl,
  retryServerDerivation,
  resetFormState,
  runFormLookup,
  submit,
  dialogGeometry,
  pinContextOption,
  copyOptionText,
  fieldControlClasses,
  isMultiSelectField,
  fieldOptions,
  fieldSelectDisplayItems,
  visibleFieldSelectTags,
  hiddenFieldSelectTagCount,
  removeFieldSelectTag,
  handleFieldTreeNodeClick,
  dateInputId,
  fieldStyle,
  retryFieldSharedLookup,
  isEditLabelField,
  formOptionLabelValue,
  isReadonlyTextField,
  setUserFieldValue,
  formValues: () => values,
  staticTextValue,
  textareaRows,
  isEmptyValue,
  copyFieldValue,
  numberFieldModelValue,
  handleNumberFieldInput,
  updateNumberFieldValue,
  handleNumberFieldBlur,
  fieldMultiSelectValue,
  fieldChoiceOptions,
  fieldUsesVirtualTreeSelect,
  fieldVirtualSelectKey,
  fieldUsesVirtualSelect,
  fieldVirtualMultiSelectValue,
  updateFieldVirtualMultiSelect,
  selectSingleFieldOption,
  fieldHasGroupedOptions,
  fieldTreeOptions,
  updateFieldMultiSelect,
  fieldFlatMultiSelectValue,
  updateFieldFlatMultiSelect,
  setUserRadioValue,
  updateUploadField,
  clearUploadField,
  formDateRuntime
})
const structuredRowsGridActions = formDialogActions.structuredRowsGridActions
const structuredRowsCardListActions = formDialogActions.structuredRowsCardListActions
const structuredRowsConfigActions = formDialogActions.structuredRowsConfigActions
const structuredRowsFieldActions = formDialogActions.structuredRowsFieldActions
const formDetailTableActions = formDialogActions.formDetailTableActions
const formSectionFieldsActions = formDialogActions.formSectionFieldsActions
const optionCopyMenuActions = formDialogActions.optionCopyMenuActions
const formFooterActions = formDialogActions.formFooterActions
const fieldControlActions = formDialogActions.fieldControlActions
formDialogSubmitRuntime = useFormDialogSubmitRuntime({
  values,
  fields: allFormFields,
  mode: () => props.mode,
  operation: () => props.operation,
  initialValues: () => props.initialValues,
  submitGroups: () => props.form?.edit?.submitGroups || [],
  diffConfirmEnabled: () => props.form?.edit?.diffConfirm !== false,
  baselines: userEditBaselines,
  structuredRowsValue: structuredRowsForAdapter,
  structuredRowsAllFields: field => structuredRowsAllFields(field) as unknown as FlowDeskField[],
  normalizeRows: (rows, fields) => normalizeStructuredRowsArray(rows, fields as any),
  injectConfig: injectStructuredRowsConfig,
  cleanRow: cleanStructuredRow,
  isStorageRecord,
  serialize: (field, value, currentValues) => fieldAdapterRuntime.value.serialize(adapterField(field), value, currentValues),
  adapterField,
  fieldOptions,
  isArrayField: isArrayValueField,
  isEmpty: isEmptyValue,
  splitValue: splitSelectValue,
  matchingValue: matchingOptionValue,
  isFieldDisabled: isFieldDisabledForOperation,
  selectedAdditionalValues,
  diffConfirm,
  emitSubmit: payload => emit('submit', payload),
  fieldLabel,
  stableText: value => typeof value === 'string' ? value : JSON.stringify(value),
  submitGuards: {
    loading: () => props.loading || Boolean(props.submitting),
    loadingError: () => props.loadingError,
    structuredDraft: () => visibleFormStructuredRows().find(field => structuredGridHasDraftData(field)),
    blockedDerivation: () => Object.values(serverDeriveStates)[0],
    blockedUpload: () => {
      const field = props.form?.sections.flatMap(section => visibleSectionFields(section.fields)).find(candidate => uploadParseStates[candidate.key])
      if (!field) return undefined
      const state = uploadParseStates[field.key]
      return { field, message: state.status === 'pending' ? `${fieldLabel(field)}正在解析，请稍候` : `${fieldLabel(field)}解析失败：${state.message}，请重新上传或清除文件` }
    },
    lookupDisabled: () => formLookupSubmitDisabled.value,
    lookupStatusText: () => formLookupStatusText.value,
    validateFields: adapterValidationError,
    validationErrorCount,
    validateStructuredRows: structuredRowsValidationError,
    warning: message => flowDeskMessage.warning(message),
    error: message => flowDeskMessage.error(message),
    info: message => flowDeskMessage.info(message)
  }
})


// Register immediate watchers only after their editor, option and submit dependencies exist.
const formLifecycle = useFormDialogLifecycleBindings({
  visible: () => props.visible,
  loading: () => props.loading,
  mode: () => props.mode,
  form: () => props.form,
  initialValues: () => props.initialValues,
  fields: allFormFields,
  formKey: () => props.form?.key,
  assertAdapters: () => assertFormFieldAdapters(props.form),
  clearSelection: clearStructuredRowsSelection,
  clearExtraColumns: () => clearRecord(structuredGridExtraColumns),
  nextReuseGeneration: () => { reuseRequestGeneration += 1 },
  setReuseLoading: (loading: boolean) => { reuseLoading.value = loading },
  resetLookup: resetFormLookupState,
  resetServerDerivations,
  resetUpload: () => uploadField.reset(),
  setInitializing: (initializing: boolean) => { initializingFormValues = initializing },
  clearValidationErrors: () => clearRecord(validationErrors),
  clearValues: () => clearRecord(values),
  clearNumberRawEmpty: () => numberFieldRawEmpty.clear(),
  resetAutoFill: () => autoFill.reset(),
  clearUserEditBaselines: () => userEditBaselines.clear(),
  resetOptionValues: () => optionValues.reset(),
  assignInitialValues: () => Object.assign(values, props.initialValues || {}),
  normalizeInitialValue: (field: FlowDeskField, source: unknown) => fieldAdapterRuntime.value.normalizeInitial(adapterField(field), source, values),
  setValue: (key: string, value: unknown) => { values[key] = value },
  clearStructuredRowsState: () => {
    clearRecord(structuredRowsModes)
    clearRecord(structuredRowsConfigValues)
    clearRecord(structuredRowsCsvTexts)
    clearRecord(structuredRowsCsvBaseRows)
  },
  initializeStructuredRowsField: (field: FlowDeskField) => {
    structuredRowsModes[field.key] = defaultStructuredRowsMode(field)
    structuredRowsConfigValues[field.key] = initialStructuredRowsConfigValues(field)
  },
  normalizeFieldOrderValue: (field: FlowDeskField) => { values[field.key] = normalizeFieldOrderValue(values[field.key], fieldOrderTableName(field)) },
  applyNoEmptyDefaults,
  applyAutoFill: (mode: 'initial') => applyAutoFillFields(mode),
  captureHistoricalOptionValues,
  normalizeDynamicOptionValues,
  refreshInitialTemplateValues,
  loadVisibleFieldOrders,
  scheduleStructuredRowsHydration,
  resetDialogPosition: dialogGeometry.resetPosition,
  cancelDiffConfirm,
  serverDerivationVersion: () => serverDerivation.version(),
  initializeServerDerivations,
  bindPageScopedDialogScrollCompensation: dialogGeometry.opened,
  unbindPageScopedDialogScrollCompensation: dialogGeometry.dispose,
  values,
  isArrayField: isArrayValueField,
  isMultiSelect: isMultiSelectField,
  subject: () => optionSubjectKey(),
  ownsOptionDataRuntime,
  disposeSubject: (subject: string) => optionDataRuntime.disposeSubject(subject),
  resetSubject: (previousSubject?: string) => formFieldOptions.resetSubject(previousSubject),
  clearOptionState: () => {
    clearRecord(fieldOptionsCache)
    nonCacheableFormSelectors.clear()
    clearRecord(sharedLookupRows)
    sharedLookupIndexes.clear()
    clearRecord(sharedLookupReady)
    clearRecord(structuredRowOptionsCache)
    clearRecord(structuredRowsConfigOptionsCache)
    sharedLookupSelectAllIntents.clear()
    selectControlRuntime.clearTreeOptions()
  },
  clearPendingOptions: () => {
    clearRecord(fieldOptionsPending)
    clearRecord(structuredRowOptionsPending)
    clearRecord(structuredRowsConfigOptionsPending)
  },
  invalidateReuse: () => { reuseRequestGeneration += 1 },
  beginForm: () => formFieldOptions.beginForm(),
  clearSessionCache: (field: FlowDeskField) => { if (field.optionSessionCache && field.optionsApi) delete fieldOptionsCache[optionCacheKey(field.optionsApi)] },
  loadFieldOptions,
  shouldLoadFieldOptions,
  loadVisibleStructuredRowsConfigOptions,
  loadFieldOrder,
  optionCacheKey,
  optionDependencySignature,
  optionValueSignature,
  parseDependencySignature: parseOptionDependencySignature,
  dependenciesChanged: optionDependenciesChanged,
  isStructuredRowsReady,
  structuredRowsRows,
  loadVisibleStructuredRowOptions,
  clearUnavailableDependentOptionValues,
  autoFillApplying: autoFill.applying,
  autoFillApplyingDefaults: autoFill.applyingDefaults,
  initializing: () => initializingFormValues,
  clearHiddenFormValues,
  applyAutoFillFields,
  updateServerDerivations,
  lookupRequestSignature: () => formLookup.requestSignature(),
  lookupStatus: () => formLookupState.status,
  lookupCurrentSignature: () => formLookupState.requestSignature,
  invalidateLookup: () => formLookup.invalidate(),
  sharedLookupGroups,
  sharedLookupReady: (key: string) => sharedLookupReady[key] === true,
  reconcileSharedLookup: reconcileFormSharedLookupSelectAllIntents,
  pruneSharedLookup: (key: string, levels: CascadingOptionLevel[], changedFieldKey: string) => {
    const index = sharedLookupIndex(key, levels)
    Object.assign(values, pruneInvalidCascadingValues(index, values, levels, changedFieldKey))
  }
})
const formInitialization = formLifecycle.initialization
useFormDialogReuseWatcher({
  form: () => props.form,
  visible: () => props.visible,
  initializing: () => initializingFormValues,
  values,
  fields: allFormFields,
  isArrayField: isArrayValueField,
  reinitializeStructuredRows: () => {
    clearRecord(structuredRowsModes)
    clearRecord(structuredRowsConfigValues)
    clearRecord(structuredRowsCsvTexts)
    clearRecord(structuredRowsCsvBaseRows)
    allFormFields().forEach((field) => {
      if (field.type !== 'structuredRows') return
      structuredRowsModes[field.key] = defaultStructuredRowsMode(field)
      structuredRowsConfigValues[field.key] = initialStructuredRowsConfigValues(field)
    })
    scheduleStructuredRowsHydration()
  },
  request: sandboxedRequestJson,
  nextGeneration: () => ++reuseRequestGeneration,
  currentGeneration: () => reuseRequestGeneration,
  setLoading: (loading: boolean) => { reuseLoading.value = loading },
  error: (error: unknown, fallback: string) => flowDeskMessage.error(flowDeskErrorMessage(error, fallback))
})


  return {
    ...toRefs(props),
    dialogTitle, dialogWidth, dialogStyle, dialogAppendTarget, dialogGeometry,
    formLabelWidth, visibleFormSections, sectionDividerStyle,
    formDetailTableActions, formSectionFieldsActions, values, validationErrors,
    serverDeriveStates, uploadParseStates, uploadWarnings,
    formLookupState, formLookupSubmitDisabled, formLookupStatusText, formLookupStatusType,
    formFooterActions, optionCopyMenu, optionMenuHost, optionMenuField, isFieldOptionPinned,
    optionCopyMenuActions, FD_SELECT_ALL_VALUE, diffConfirm, cancelDiffConfirm, confirmDiffSave,
    formDialogBody
  }
}
