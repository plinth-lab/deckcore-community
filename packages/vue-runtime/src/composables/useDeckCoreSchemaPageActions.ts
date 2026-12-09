/**
 * Coordinates schema form loading/submission and row/toolbar actions.
 * Delegates optimistic cell edits, direct actions and conflict diffing to focused sub-composables.
 */
import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { flowDeskAlert, flowDeskConfirm, flowDeskMessage } from '../services/flowDeskAlert'
import { FlowDeskApiError, flowDeskErrorMessage, requestEnvelope, requestJson } from '../services/http'
import { invalidateCachedPageSchemaByApi } from '../services/pageSchemaCache'
import { downloadActionResult, safeExportFileName, triggerExportDownload } from '../services/schemaPageExport'
import {
  appendRecordQueryValue,
  batchPreviewSummary,
  createActionRequestId,
  extractRowTitle,
  formatSaveResultMessage,
  hasSaveErrors,
  isPlainRecord,
  moduleActionPayload
} from '../services/schemaPageHelpers'
import { buildSearchRequestValues } from '../services/searchFilters'
import { dataGridRowIdentity, dataGridRowKeyRecord } from '../runtime/grid/DataGridRowStore'
import {
  useDeckCoreSchemaPageCellActions,
  type EmbeddedFormResultState,
  type PlaygroundCellMutationResult
} from './useDeckCoreSchemaPageCellActions'
import {
  useDeckCoreSchemaPageConflictDiff,
  type FlowDeskConflictDiffState
} from './useDeckCoreSchemaPageConflictDiff'
import type { useDeckCoreOperationTableSelection } from './useDeckCoreOperationTableSelection'
import type { FlowDeskAction, FlowDeskCellActionPayload, FlowDeskForm, FlowDeskPageSchema } from '../schema/types'

export type PlaygroundActionMutationResult = PlaygroundCellMutationResult

export interface DeckCoreSchemaPageActionsOptions {
  schema: Ref<FlowDeskPageSchema | null>
  props: {
    schemaApi: string
    tab?: { id?: string; filters?: Record<string, unknown> }
  }
  filters: Record<string, unknown>
  fullySelectedFilterKeys: Ref<string[]>
  rows: Ref<Record<string, unknown>[]>
  selectedRows: Ref<Record<string, unknown>[]>
  loading: Ref<boolean>
  pagination: { page: number }
  operationTableSelection: ReturnType<typeof useDeckCoreOperationTableSelection>
  loadRows: (page?: number) => Promise<void>
  exportRows: (action: FlowDeskAction) => Promise<void>
  playgroundMode?: () => boolean
  onPlaygroundMutate?: (
    action: FlowDeskAction | undefined,
    payload: Record<string, unknown>
  ) => PlaygroundActionMutationResult
  openSchemaTab: (payload: {
    tabId: string
    title?: string
    filters?: Record<string, unknown>
    replaceFilters?: boolean
    autoSearch?: boolean
  }) => void
  onOpenEditTab: (payload: {
    sourceTabId?: string
    title: string
    formKey: string
    rowKey: string
    row: Record<string, unknown>
  }) => void
  onOpenFormExtTab: (payload: {
    sourceTabId?: string
    title: string
    schemaApi: string
  }) => void
}

export interface DeckCoreSchemaPageActionsReturn {
  formVisible: Ref<boolean>
  formLoading: Ref<boolean>
  formSubmitting: Ref<boolean>
  formLoadingError: Ref<string>
  conflictDiff: FlowDeskConflictDiffState
  activeForm: Ref<FlowDeskForm | undefined>
  activeAction: Ref<FlowDeskAction | undefined>
  activeRow: Ref<Record<string, unknown>>
  formMode: Ref<'edit' | 'detail'>
  formOperation: Ref<'create' | 'edit' | 'detail'>
  embeddedPageFormValues: Ref<Record<string, unknown>>
  editTabPayload: ComputedRef<{
    formKey: string
    row: Record<string, unknown>
  } | null>
  editTabForm: ComputedRef<FlowDeskForm | undefined>
  editTabRow: ComputedRef<Record<string, unknown>>
  embeddedPageForm: ComputedRef<FlowDeskForm | undefined>
  embeddedPageFormAction: ComputedRef<FlowDeskAction | undefined>
  embeddedPageFormDefaults: ComputedRef<Record<string, unknown>>
  handleToolbarAction: (action: FlowDeskAction) => Promise<void>
  handleRowAction: (actionKey: string, row: Record<string, unknown>) => Promise<void>
  handleCellAction: (payload: FlowDeskCellActionPayload) => Promise<void>
  openEditAsTab: (actionKey: string, row: Record<string, unknown>) => boolean
  cancelConflictDiff: () => void
  confirmConflictOverwrite: () => Promise<void>
  submitForm: (values: Record<string, unknown>) => Promise<void>
  submitEmbeddedPageForm: (values: Record<string, unknown>) => Promise<void>
  embeddedFormResult: Ref<EmbeddedFormResultState | null>
  embeddedFormResultRef: Ref<HTMLElement | null>
}

/** Coordinates schema page form dialogs, toolbar/row triggers, and modular action pipelines. */
export function useDeckCoreSchemaPageActions(options: DeckCoreSchemaPageActionsOptions): DeckCoreSchemaPageActionsReturn {
  const {
    schema,
    props,
    filters,
    fullySelectedFilterKeys,
    rows,
    selectedRows,
    loading,
    pagination,
    operationTableSelection,
    loadRows,
    exportRows,
    openSchemaTab
  } = options

  const formVisible = ref(false)
  const formLoading = ref(false)
  const formSubmitting = ref(false)
  const formLoadingError = ref('')

  let formLoadSequence = 0
  const activeForm = ref<FlowDeskForm>()
  const activeAction = ref<FlowDeskAction>()
  const activeActionRequestId = ref('')
  const embeddedPageFormValues = ref<Record<string, unknown>>({})
  const directActionRequestIds = new Map<string, string>()
  const activeRow = ref<Record<string, unknown>>({})
  const formMode = ref<'edit' | 'detail'>('edit')
  const formOperation = ref<'create' | 'edit' | 'detail'>('create')

  const editTabPayload = computed(() => {
    const tabFilters = props.tab?.filters || {}
    const formKey = typeof tabFilters.__fd_edit_form_key === 'string' ? tabFilters.__fd_edit_form_key : ''
    const row = tabFilters.__fd_edit_row && typeof tabFilters.__fd_edit_row === 'object' && !Array.isArray(tabFilters.__fd_edit_row)
      ? tabFilters.__fd_edit_row as Record<string, unknown>
      : {}
    return formKey ? { formKey, row } : null
  })

  const editTabForm = computed(() => {
    if (!schema.value || !editTabPayload.value) {
      return undefined
    }
    return schema.value.forms[editTabPayload.value.formKey]
  })

  const editTabRow = computed(() => editTabPayload.value?.row || {})
  const embeddedPageFormKey = computed(() => {
    const key = schema.value?.ui?.pageForm
    return typeof key === 'string' ? key : ''
  })

  const embeddedPageForm = computed(() => {
    if (!schema.value || !embeddedPageFormKey.value) {
      return undefined
    }
    return schema.value.forms[embeddedPageFormKey.value]
  })

  const embeddedPageFormAction = computed(() => schema.value?.actions.find((action) => (
    action.enabled !== false && action.form === embeddedPageFormKey.value && Boolean(action.api)
  )))

  const embeddedPageFormDefaults = computed(() => ({
    ...(embeddedPageFormAction.value?.defaults || {}),
    ...embeddedPageFormValues.value
  }))

  watch(formVisible, (visible) => {
    if (!visible) {
      formLoadSequence += 1
      formLoading.value = false
      formLoadingError.value = ''
      activeAction.value = undefined
      activeActionRequestId.value = ''
    }
  })

  function findAction(actionKey: string) {
    return schema.value?.actions.find((action) => action.key === actionKey)
  }

  const {
    handleCellAction,
    executeModuleAction,
    confirmModuleAction,
    presentActionResponse,
    showBusinessActionError,
    embeddedFormResult,
    embeddedFormResultRef
  } = useDeckCoreSchemaPageCellActions({
    schema,
    rows,
    loading,
    pagination,
    directActionRequestIds,
    findAction,
    loadRows,
    playgroundMode: options.playgroundMode,
    onPlaygroundMutate: options.onPlaygroundMutate
  })

  const {
    conflictDiff,
    openRecordConflictDiff,
    cancelConflictDiff,
    confirmConflictOverwrite
  } = useDeckCoreSchemaPageConflictDiff({
    schema,
    activeForm,
    editTabForm,
    embeddedPageForm,
    onConfirmOverwrite: submitForm
  })

  async function openActionForm(action?: FlowDeskAction, row: Record<string, unknown> = {}) {
    if (!action?.form || !schema.value?.forms[action.form]) {
      return false
    }
    const detailMode = action.type === 'detail'
    const form = schema.value.forms[action.form]
    const initialFormRow = { ...row, ...(action.defaults || {}) }
    const requestSequence = ++formLoadSequence
    const toolbarRecordQuery = action.scope === 'toolbar' && isPlainRecord(action.recordQuery)
      ? action.recordQuery
      : undefined
    const shouldLoadRowRecord = action.scope === 'row' && Object.keys(row).length > 0
    const shouldLoadRecord = Boolean(
      !options.playgroundMode?.()
      && (shouldLoadRowRecord || toolbarRecordQuery)
      && schema.value.api.record
    )

    // Open the final-size dialog before the record request so clicks stay responsive.
    const isEditLikeKey = /^edit(?:[A-Z_]|$)/.test(action.key)
    const isCustomCommandAction = Boolean(
      !detailMode
      && action.api
      && !isEditLikeKey
      && action.api !== schema.value.api.save
    )
    activeForm.value = form
    activeAction.value = !detailMode && action.api ? action : undefined
    activeActionRequestId.value = !detailMode && action.api && action.idempotencyField ? createActionRequestId() : ''
    activeRow.value = initialFormRow
    formMode.value = detailMode ? 'detail' : 'edit'
    formOperation.value = detailMode
      ? 'detail'
      : (isCustomCommandAction ? 'create' : (Object.keys(row).length > 0 ? 'edit' : 'create'))
    formLoadingError.value = ''
    formLoading.value = shouldLoadRecord
    formVisible.value = true

    if (shouldLoadRecord && schema.value.api.record) {
      const query = new URLSearchParams({ __fd_action: action.key })
      if (shouldLoadRowRecord) {
        const rowKey = schema.value.table.rowKey || 'id'
        const keyRecord = dataGridRowKeyRecord(row, rowKey)
        if (!keyRecord) {
          formLoading.value = false
          formLoadingError.value = '记录主键不完整'
          flowDeskMessage.error('记录主键不完整')
          return true
        }
        if (schema.value.table.kind === 'data') {
          const reportFilters = buildSearchRequestValues(schema.value.filters, filters, fullySelectedFilterKeys.value)
          Object.entries(reportFilters).forEach(([field, value]) => appendRecordQueryValue(query, field, value))
        }
        Object.entries(keyRecord).forEach(([field, value]) => query.set(field, String(value)))
      } else if (toolbarRecordQuery) {
        Object.entries(toolbarRecordQuery).forEach(([field, value]) => appendRecordQueryValue(query, field, value))
      }
      try {
        const result = await requestJson<{ row?: Record<string, unknown> }>(`${schema.value.api.record}?${query.toString()}`)
        if (!result.row || !isPlainRecord(result.row)) {
          if (requestSequence === formLoadSequence) {
            formLoadingError.value = '记录不存在或无权查看'
          }
          return true
        }
        if (requestSequence === formLoadSequence) {
          activeRow.value = { ...initialFormRow, ...result.row }
        }
      } catch (err) {
        if (requestSequence === formLoadSequence) {
          formLoadingError.value = flowDeskErrorMessage(err, '记录加载失败')
        }
        return true
      } finally {
        if (requestSequence === formLoadSequence) {
          formLoading.value = false
        }
      }
    }
    if (!shouldLoadRecord) {
      formLoading.value = false
    }
    return true
  }

  function openDetailForm(row: Record<string, unknown>) {
    const firstForm = Object.values(schema.value?.forms || {})[0]
    if (!firstForm) {
      return false
    }
    activeForm.value = firstForm
    activeAction.value = undefined
    activeActionRequestId.value = ''
    activeRow.value = { ...row }
    formMode.value = 'detail'
    formOperation.value = 'detail'
    formVisible.value = true
    return true
  }

  async function handleToolbarAction(action: FlowDeskAction) {
    if (action.requiresSelection && selectedRows.value.length === 0) {
      flowDeskMessage.warning(action.disabledReason || '请先选择数据')
      return
    }
    const selectionValues = action.requiresSelection === true ? operationTableSelection.payload() : {}
    const formSelectionValues = action.requiresSelection === true
      ? operationTableSelection.formValues(action)
      : selectionValues
    if (action.type === 'formExtExport') {
      if (options.playgroundMode?.()) {
        // Playground 沙盒下直接导出内存 Schema 与示例数据，避免请求远端接口。
        const snapshot = { schema: schema.value, rows: rows.value }
        triggerExportDownload(
          new Blob([JSON.stringify(snapshot, null, 2)], { type: 'application/json' }),
          safeExportFileName(`${schema.value?.page.title || 'form-ext'}.json`)
        )
        flowDeskMessage.success('沙盒扩展配置导出完成')
        return
      }
      try {
        const payload = await requestJson<Record<string, unknown>>(`${props.schemaApi.replace(/\/(?:schema)$/, '/formExtExport')}`)
        triggerExportDownload(
          new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }),
          safeExportFileName(`${schema.value?.page.title || 'form-ext'}.json`)
        )
        flowDeskMessage.success('导出完成')
      } catch (err) {
        flowDeskMessage.error(flowDeskErrorMessage(err, '导出失败'))
      }
      return
    }
    if (action.type === 'formExt') {
      if (options.playgroundMode?.()) {
        flowDeskMessage.info('沙盒模式暂不支持加载远端扩展表单，请在左侧 Schema 中直接编辑 forms 定义')
        return
      }
      if (!props.schemaApi) {
        flowDeskMessage.warning('扩展表单配置接口未配置')
        return
      }
      const schemaApi = props.schemaApi.replace(/\/(?:schema)$/, '/formExtSchema')
      options.onOpenFormExtTab({
        sourceTabId: props.tab?.id,
        title: action.label,
        schemaApi
      })
      return
    }
    if (await openActionForm(action, formSelectionValues)) {
      return
    }
    if (action.type === 'export') {
      await exportRows(action)
      return
    }
    if (action.api) {
      await executeModuleAction(action, selectionValues)
      return
    }
    flowDeskMessage.info(action.label)
  }

  async function handleRowAction(actionKey: string, row: Record<string, unknown>) {
    const action = findAction(actionKey)
    if (action?.type === 'navigate' && openNavigationTarget(action, row)) {
      return
    }
    if (action?.type === 'formExt') {
      if (await openActionForm(action, row)) {
        return
      }
      if (props.schemaApi && options.onOpenFormExtTab) {
        const schemaApi = props.schemaApi.replace(/\/(?:schema)$/, '/formExtSchema')
        options.onOpenFormExtTab({
          sourceTabId: props.tab?.id,
          title: action.label,
          schemaApi
        })
        return
      }
      flowDeskMessage.warning('扩展表单配置接口未配置')
      return
    }
    if (await openActionForm(action, row)) {
      return
    }
    if ((action?.type === 'detail' || actionKey === 'openDetail') && openDetailForm(row)) {
      return
    }
    if (action?.api) {
      await executeModuleAction(action, row)
      return
    }
    const rowIdentity = dataGridRowIdentity(row, schema.value?.table.rowKey || 'id') || ''
    flowDeskMessage.info(`${action?.label || actionKey}: ${rowIdentity}`)
  }

  function openNavigationTarget(action: FlowDeskAction, row: Record<string, unknown>) {
    const navigation = action.navigation
    if (!navigation) {
      return false
    }
    const tabId = String(row[navigation.tabField] || '')
    if (!tabId) {
      flowDeskMessage.warning('目标记录不可跳转')
      return true
    }
    const targetFilters = row[navigation.filtersField]
    openSchemaTab({
      tabId,
      filters: isPlainRecord(targetFilters) ? targetFilters : {},
      replaceFilters: navigation.replaceFilters !== false,
      autoSearch: navigation.autoSearch !== false
    })
    return true
  }

  function openEditAsTab(actionKey: string, row: Record<string, unknown>) {
    const action = findAction(actionKey)
    if (!action?.form || !schema.value?.forms[action.form]) {
      return false
    }
    const form = schema.value.forms[action.form]
    const rowKey = String(dataGridRowIdentity(row, schema.value.table.rowKey) ?? Date.now())
    const rowTitleValue = extractRowTitle(row)
    options.onOpenEditTab({
      sourceTabId: props.tab?.id,
      title: `编辑 ${form.title}${rowTitleValue ? ` ${rowTitleValue}` : ''}`,
      formKey: action.form,
      rowKey,
      row: { ...row }
    })
    return true
  }

  async function submitForm(values: Record<string, unknown>) {
    if (formSubmitting.value) {
      return
    }
    const action = activeAction.value
    const targetApi = action?.api || schema.value?.api.save
    const isSandbox = options.playgroundMode?.() === true
    if (!targetApi && !isSandbox) {
      formVisible.value = false
      flowDeskMessage.success(`已提交：${Object.keys(values).length} 项`)
      return
    }

    formSubmitting.value = true
    let shouldReloadList = false
    try {
      if (action?.defaults) {
        values = { ...action.defaults, ...values }
      }
      if (action?.requiresSelection) {
        values = { ...values }
        delete values.__fd_selected_rows
        if (Array.isArray(activeRow.value.selected_ids)) {
          values = {
            ...values,
            selected_ids: activeRow.value.selected_ids,
            ...(Array.isArray(activeRow.value.selected_revisions)
              ? { selected_revisions: activeRow.value.selected_revisions }
              : {})
          }
        }
      }
      if (action?.previewApi && !isSandbox) {
        const previewResult = await requestJson<Record<string, unknown>>(action.previewApi, {
          method: 'POST',
          body: { ...values, __fd_preview: 1 }
        })
        const preview = isPlainRecord(previewResult.preview) ? previewResult.preview : {}
        const summary = batchPreviewSummary(preview)
        if (Number(preview.invalid || 0) > 0) {
          await flowDeskAlert(summary, '批量导入预览未通过', 'error', { confirmButtonText: '返回修改' })
          return
        }
        const previewToken = String(previewResult.previewToken || '')
        if (!previewToken) {
          throw new Error('批量导入预览未返回服务端标识')
        }
        if (!(await flowDeskConfirm(summary, '确认批量导入', {
          icon: Number(preview.conflicts || 0) > 0 ? 'warning' : 'info',
          confirmButtonText: '确认写入'
        }))) {
          return
        }
        values = { ...values, __fd_preview_token: previewToken }
      } else if (action && !(await confirmModuleAction(action))) {
        return
      }
      const body = action
        ? moduleActionPayload(action, values, activeActionRequestId.value)
        : values
      let result: Record<string, unknown>
      if (isSandbox && options.onPlaygroundMutate) {
        const simulated = options.onPlaygroundMutate(action, body)
        const isEmbeddedForm = Boolean(action && action.form === embeddedPageFormKey.value)
        result = {
          ...(simulated.record ? { row: simulated.record } : {}),
          message: simulated.message,
          actionResponse: {
            successMessage: simulated.message,
            reload: !isEmbeddedForm,
            ...(isEmbeddedForm
              ? {
                  resultPanel: {
                    title: '沙盒提交结果',
                    mode: 'json' as const,
                    value: simulated.record || values
                  }
                }
              : {})
          }
        }
      } else {
        const envelope = await requestEnvelope<Record<string, unknown>>(targetApi!, {
          method: 'POST',
          body
        })
        const content = isPlainRecord(envelope.content) ? { ...envelope.content } : {}
        const envMsg = typeof envelope.msg === 'string' ? envelope.msg.trim() : ''
        if (!content.message && envMsg && envMsg.toLowerCase() !== 'ok' && envMsg.toLowerCase() !== 'success' && envMsg !== '成功') {
          content.message = envMsg
        }
        result = content
      }
      downloadActionResult(result)
      const batchFailed = Number(result.failed || 0)
      if (action && batchFailed > 0) {
        const batchSucceeded = Number(result.succeeded || 0)
        const failedItems = Array.isArray(result.items)
          ? result.items.filter((item) => isPlainRecord(item) && item.saved === false).slice(0, 8)
          : []
        const detail = failedItems.map((item) => {
          const id = String(item.id || '')
          const message = String(item.message || '处理失败')
          return `${id}：${message}`
        }).join('\n')
        result.actionResponse = {
          reload: true,
          alert: {
            title: `${action.label}结果`,
            message: `成功 ${batchSucceeded} 条，失败 ${batchFailed} 条${detail ? `\n${detail}` : ''}`
          }
        }
      }
      if (!action && (result.saved === false || hasSaveErrors(result))) {
        throw new Error(formatSaveResultMessage(result, formFieldLabel))
      }
      if (!action) {
        const savedRow = isPlainRecord(result.row) ? result.row : values
        activeRow.value = { ...activeRow.value, ...savedRow }
      }
      formVisible.value = false
      if (action?.form === embeddedPageFormKey.value) {
        applyEmbeddedPageFormResponse(values, result)
      }
      const actionResponse = action
        ? await presentActionResponse(result, `${action.label}成功`)
        : {}
      if (!action) {
        const serverMsg = typeof result.message === 'string' && result.message.trim() ? result.message.trim() : '保存成功'
        flowDeskMessage.success(serverMsg)
      }
      if (props.schemaApi.endsWith('/formExtSchema')) {
        invalidateCachedPageSchemaByApi(props.schemaApi.replace(/\/formExtSchema$/, '/schema'))
      }
      shouldReloadList = Boolean((!action || action.reload || actionResponse.reload === true) && schema.value?.api.list)
      activeAction.value = undefined
      activeActionRequestId.value = ''
    } catch (err) {
      if (err instanceof FlowDeskApiError && openRecordConflictDiff(err, values)) {
        return
      }
      showBusinessActionError(err, '保存失败')
    } finally {
      formSubmitting.value = false
    }
    if (shouldReloadList) {
      await loadRows(pagination.page)
    }
  }

  /** Page-form tools reuse the regular action pipeline so validation, auth errors and downloads stay identical. */
  async function submitEmbeddedPageForm(values: Record<string, unknown>) {
    const action = embeddedPageFormAction.value
    if (!action) {
      flowDeskMessage.error('页内表单未配置提交动作')
      return
    }
    embeddedPageFormValues.value = { ...values }
    activeAction.value = action
    activeActionRequestId.value = action.idempotencyField ? createActionRequestId() : ''
    await submitForm(values)
  }

  function applyEmbeddedPageFormResponse(values: Record<string, unknown>, result: Record<string, unknown>) {
    const actionResponse = isPlainRecord(result.actionResponse) ? result.actionResponse : {}
    const formValues = isPlainRecord(actionResponse.formValues) ? actionResponse.formValues : {}
    const knownKeys = new Set(
      embeddedPageForm.value?.sections.flatMap((section) => section.fields.map((field) => field.key)) || []
    )
    const patch: Record<string, unknown> = {}
    Object.entries(formValues).forEach(([key, value]) => {
      if (knownKeys.has(key)) {
        patch[key] = value
      }
    })
    embeddedPageFormValues.value = { ...values, ...patch }
  }

  function formFieldLabel(fieldKey: string) {
    const field = activeForm.value?.sections
      .flatMap((section) => section.fields)
      .find((candidate) => candidate.key === fieldKey)
    return field?.label || fieldKey
  }

  return {
    formVisible,
    formLoading,
    formSubmitting,
    formLoadingError,
    conflictDiff,
    activeForm,
    activeAction,
    activeRow,
    formMode,
    formOperation,
    embeddedPageFormValues,
    editTabPayload,
    editTabForm,
    editTabRow,
    embeddedPageForm,
    embeddedPageFormAction,
    embeddedPageFormDefaults,
    handleToolbarAction,
    handleRowAction,
    handleCellAction,
    openEditAsTab,
    cancelConflictDiff,
    confirmConflictOverwrite,
    submitForm,
    submitEmbeddedPageForm,
    embeddedFormResult,
    embeddedFormResultRef
  }
}
