/**
 * Owns optimistic inline cell edits, direct module actions and response feedback presentation.
 * Routes mutations through the in-memory Playground simulator whenever sandbox mode is active.
 */
import { nextTick, ref, type Ref } from 'vue'
import { flowDeskAlert, flowDeskConfirm, flowDeskMessage } from '../services/flowDeskAlert'
import { flowDeskErrorMessage, isAuthExpiredError, requestEnvelope, requestJson } from '../services/http'
import { downloadActionResult } from '../services/schemaPageExport'
import {
  applyCellActionValue,
  createActionRequestId,
  directActionRequestKey,
  formatActionValue,
  isPlainRecord,
  moduleActionPayload,
  replaceRow
} from '../services/schemaPageHelpers'
import { dataGridRowIdentity } from '../runtime/grid/DataGridRowStore'
import type { FlowDeskAction, FlowDeskCellActionPayload, FlowDeskPageSchema } from '../schema/types'

export interface PlaygroundCellMutationResult {
  rows: Array<Record<string, unknown>>
  message: string
  record?: Record<string, unknown>
}

export interface EmbeddedFormResultState {
  title: string
  mode: 'auto' | 'json'
  value: unknown
  updatedAt: string
}

export interface DeckCoreSchemaPageCellActionsOptions {
  schema: Ref<FlowDeskPageSchema | null>
  rows: Ref<Record<string, unknown>[]>
  loading: Ref<boolean>
  pagination: { page: number }
  directActionRequestIds: Map<string, string>
  findAction: (actionKey: string) => FlowDeskAction | undefined
  loadRows: (page?: number) => Promise<void>
  playgroundMode?: () => boolean
  onPlaygroundMutate?: (
    action: FlowDeskAction | undefined,
    payload: Record<string, unknown>
  ) => PlaygroundCellMutationResult
}

export interface DeckCoreSchemaPageCellActionsReturn {
  handleCellAction: (payload: FlowDeskCellActionPayload) => Promise<void>
  executeModuleAction: (action: FlowDeskAction, values: Record<string, unknown>) => Promise<void>
  confirmModuleAction: (action: FlowDeskAction, changePreview?: string) => Promise<boolean>
  presentActionResponse: (result: Record<string, unknown>, fallbackMessage: string) => Promise<Record<string, unknown>>
  showBusinessActionError: (error: unknown, fallbackMessage: string) => void
  embeddedFormResult: Ref<EmbeddedFormResultState | null>
  embeddedFormResultRef: Ref<HTMLElement | null>
}

/** Coordinates inline table cell toggles/edits and direct server or sandbox module actions. */
export function useDeckCoreSchemaPageCellActions(
  options: DeckCoreSchemaPageCellActionsOptions
): DeckCoreSchemaPageCellActionsReturn {
  const {
    schema,
    rows,
    loading,
    pagination,
    directActionRequestIds,
    findAction,
    loadRows
  } = options

  const pendingCellActions = new Set<string>()
  const embeddedFormResult = ref<EmbeddedFormResultState | null>(null)
  const embeddedFormResultRef = ref<HTMLElement | null>(null)

  function findCurrentRow(rowKey: string | string[], rowId: unknown) {
    return rows.value.find((row) => dataGridRowIdentity(row, rowKey) === rowId)
  }

  function refreshRows() {
    rows.value = rows.value.slice()
  }

  function showBusinessActionError(error: unknown, fallbackMessage: string) {
    if (isAuthExpiredError(error)) {
      return
    }
    void flowDeskMessage.error(flowDeskErrorMessage(error, fallbackMessage))
  }

  function resolveServerMessage(result: Record<string, unknown>, fallbackMessage: string) {
    const actionResponse = isPlainRecord(result.actionResponse) ? result.actionResponse : {}
    const fromActionResponse = typeof actionResponse.successMessage === 'string' ? actionResponse.successMessage.trim() : ''
    if (fromActionResponse) {
      return fromActionResponse
    }
    const fromResult = typeof result.message === 'string' ? result.message.trim() : ''
    if (fromResult) {
      return fromResult
    }
    return fallbackMessage
  }

  function isMeaningfulEnvelopeMsg(msg: unknown) {
    if (typeof msg !== 'string') {
      return false
    }
    const trimmed = msg.trim()
    if (!trimmed) {
      return false
    }
    const lower = trimmed.toLowerCase()
    return lower !== 'ok' && lower !== 'success' && trimmed !== '成功'
  }

  function actionConfirmConfig(action: FlowDeskAction) {
    return (action as FlowDeskAction & { confirm?: FlowDeskAction['confirm'] | false }).confirm
  }

  function isDangerousAction(action: FlowDeskAction) {
    const extendedAction = action as FlowDeskAction & {
      danger?: boolean
      dangerous?: boolean
      variant?: string
    }
    return action.style === 'danger'
      || extendedAction.variant === 'danger'
      || extendedAction.danger === true
      || extendedAction.dangerous === true
  }

  function selectedRowCount(values: Record<string, unknown>) {
    if (Array.isArray(values.selected_ids)) {
      return values.selected_ids.length
    }
    if (Array.isArray(values.__fd_selected_rows)) {
      return values.__fd_selected_rows.length
    }
    return 0
  }

  /**
   * Presents optional server-owned action details as escaped plain text.
   * Closing the result dialog is not an action failure and must not trigger a retry path.
   */
  async function presentActionResponse(result: Record<string, unknown>, fallbackMessage: string) {
    const actionResponse = isPlainRecord(result.actionResponse) ? result.actionResponse : {}
    const resolvedMessage = resolveServerMessage(result, fallbackMessage)
    const isIdempotentReplay = result.replayed === true
    const resultPanel = isPlainRecord(actionResponse.resultPanel) ? actionResponse.resultPanel : undefined
    if (resultPanel && 'value' in resultPanel) {
      embeddedFormResult.value = {
        title: String(resultPanel.title || '查询结果'),
        mode: resultPanel.mode === 'json' ? 'json' : 'auto',
        value: resultPanel.value,
        updatedAt: new Date().toLocaleTimeString('zh-CN', { hour12: false })
      }
      if (isIdempotentReplay) {
        flowDeskMessage.warning(resolvedMessage)
      } else {
        flowDeskMessage.success(resolvedMessage)
      }
      await nextTick()
      embeddedFormResultRef.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
      return actionResponse
    }
    const alert = isPlainRecord(actionResponse.alert) ? actionResponse.alert : undefined
    const message = alert ? String(alert.message || '') : ''
    if (alert && message) {
      try {
        await flowDeskAlert(message, String(alert.title || '操作结果'), 'info')
      } catch {
        // Dismissing a result only closes presentation; the server action has already succeeded.
      }
    } else if (isIdempotentReplay) {
      flowDeskMessage.warning(resolvedMessage)
    } else {
      flowDeskMessage.success(resolvedMessage)
    }
    return actionResponse
  }

  /**
   * 普通动作按声明确认；批量与危险动作缺省时必须二次确认；
   * 列内编辑始终展示纯文本 JSON 差异。
   */
  async function confirmModuleAction(
    action: FlowDeskAction,
    changePreview?: string,
    values: Record<string, unknown> = {}
  ) {
    const confirmation = actionConfirmConfig(action)
    const declaredConfirmation = confirmation && typeof confirmation === 'object'
      ? confirmation
      : undefined
    const hasDeclaredConfirmation = Boolean(declaredConfirmation)
    const needsDefaultConfirmation = confirmation !== false
      && !hasDeclaredConfirmation
      && (action.requiresSelection === true || isDangerousAction(action))
    if (confirmation === false && !changePreview) {
      return true
    }
    if (!hasDeclaredConfirmation && !changePreview && !needsDefaultConfirmation) {
      return true
    }
    const count = selectedRowCount(values)
    const defaultMessage = count > 0
      ? `确定要对已选 ${count} 条记录执行「${action.label}」吗？`
      : `确定要执行「${action.label}」吗？`
    const message = changePreview
      || declaredConfirmation?.message
      || defaultMessage
    const title = declaredConfirmation
      ? declaredConfirmation.title
      : (action.requiresSelection ? '批量操作确认' : '危险操作确认')
    return flowDeskConfirm(message, title, {
      icon: isDangerousAction(action) ? 'warning' : 'question',
      confirmButtonText: '确认执行'
    })
  }

  async function handleCellAction(payload: FlowDeskCellActionPayload) {
    const action = findAction(payload.actionKey)
    const column = schema.value?.table.columns.find((item) => item.key === payload.columnKey)
    const rowKey = schema.value?.table.rowKey || 'id'
    const rowId = dataGridRowIdentity(payload.row, rowKey)
    if (!action?.api || !column?.cellAction || rowId === undefined || rowId === null || rowId === '') {
      flowDeskMessage.error('单元格操作配置不完整')
      return
    }

    const pendingKey = `${action.key}:${String(rowId)}:${payload.field}`
    if (pendingCellActions.has(pendingKey)) {
      return
    }
    const targetRow = findCurrentRow(rowKey, rowId) || payload.row
    if (String(targetRow[payload.field] ?? '') === String(payload.value ?? '')) {
      return
    }
    const previousRow = { ...targetRow }
    const serverConfirmMode = action.defaults?.__fd_confirm_mode === 'server'
    pendingCellActions.add(pendingKey)

    // 确认期间锁住同一单元格；普通模式展示差异确认，服务端联动模式仅在存在联动时弹出联动确认框。
    if (!serverConfirmMode) {
      const rowTitle = String(previousRow.mother_name || previousRow.app_name || previousRow.subject_label || previousRow.name || rowId)
      const previousValue = formatActionValue(column, previousRow[payload.field])
      const nextValue = formatActionValue(column, payload.value)
      const preview = `确定要将“${rowTitle}”的“${column.title}”从“${previousValue}”改为“${nextValue}”吗？`
      if (!(await confirmModuleAction(action, preview))) {
        pendingCellActions.delete(pendingKey)
        return
      }
    }

    const actionValues: Record<string, unknown> = {
      ...previousRow,
      [payload.field]: payload.value,
      __fd_cell_field: payload.field,
      __fd_cell_value: payload.value
    }
    const requestKey = directActionRequestKey(action, actionValues)
    const requestId = action.idempotencyField
      ? (directActionRequestIds.get(requestKey) || createActionRequestId())
      : ''
    if (requestId) {
      directActionRequestIds.set(requestKey, requestId)
    }
    applyCellActionValue(targetRow, column, payload.field, payload.value)
    refreshRows()

    try {
      const sendCellRequest = async (confirmed: boolean): Promise<Record<string, unknown>> => {
        const body = moduleActionPayload(action, actionValues, requestId)
        if (serverConfirmMode) {
          body.__fd_confirmed = confirmed ? 1 : 0
        }
        if (options.playgroundMode?.() && options.onPlaygroundMutate) {
          // Playground 沙盒下在内存中模拟行变更，避免发出真实后端请求。
          const simulated = options.onPlaygroundMutate(action, body)
          return {
            ...(simulated.record ? { row: simulated.record } : {}),
            actionResponse: {
              successMessage: simulated.message,
              reload: true
            }
          }
        }
        return requestJson<Record<string, unknown>>(action.api!, {
          method: 'POST',
          body
        })
      }

      let result = await sendCellRequest(false)
      if (!options.playgroundMode?.() && serverConfirmMode && result.needsConfirm === true) {
        replaceRow(targetRow, previousRow)
        refreshRows()
        const confirmTitle = String(result.confirmTitle || '联动确认')
        const confirmMessage = String(result.confirmMessage || '该操作将触发权限联动变更，确定继续吗？')
        const approved = await flowDeskConfirm(confirmMessage, confirmTitle, {
          icon: 'question',
          confirmButtonText: '确定并联动'
        })
        if (!approved) {
          directActionRequestIds.delete(requestKey)
          return
        }
        applyCellActionValue(targetRow, column, payload.field, payload.value)
        refreshRows()
        result = await sendCellRequest(true)
      }

      if (isPlainRecord(result.row)) {
        Object.assign(targetRow, result.row)
        refreshRows()
      }
      downloadActionResult(result)
      const actionResponse = await presentActionResponse(result, `${action.label}成功`)
      directActionRequestIds.delete(requestKey)
      if ((action.reload || actionResponse.reload === true) && schema.value?.api.list) {
        await loadRows(pagination.page)
      }
    } catch (err) {
      replaceRow(targetRow, previousRow)
      refreshRows()
      showBusinessActionError(err, `${action.label}失败`)
    } finally {
      pendingCellActions.delete(pendingKey)
    }
  }

  async function executeModuleAction(action: FlowDeskAction, values: Record<string, unknown>) {
    const isSandbox = options.playgroundMode?.() === true
    if (!action.api || ((!action.previewApi || isSandbox) && !(await confirmModuleAction(action, undefined, values)))) {
      return
    }
    const requestKey = directActionRequestKey(action, values)
    const requestId = action.idempotencyField
      ? (directActionRequestIds.get(requestKey) || createActionRequestId())
      : ''
    if (requestId) {
      directActionRequestIds.set(requestKey, requestId)
    }
    loading.value = true
    try {
      if (action.previewApi && !isSandbox) {
        const response = await requestJson<Record<string, unknown>>(action.previewApi, {
          method: 'POST',
          body: { ...values, __fd_preview: 1 }
        })
        const preview = isPlainRecord(response.preview) ? response.preview : {}
        const token = String(response.previewToken || '')
        if (preview.kind !== 'json' || !token) {
          throw new Error('恢复预览响应无效')
        }
        const inserting = preview.operation === 'insert'
        const content = inserting
          ? `将插入以下数据：\n${JSON.stringify(preview.after, null, 2)}`
          : `改动字段：${Array.isArray(preview.changedFields) ? preview.changedFields.join('、') : ''}\n\n当前数据：\n${JSON.stringify(preview.before, null, 2)}\n\n恢复后数据：\n${JSON.stringify(preview.after, null, 2)}`
        // 日志含任意用户文本，保持纯文本；确认以后服务端才执行业务校验。
        if (!(await flowDeskConfirm(content, inserting ? '确认插入数据' : '确认恢复改动', {
          confirmButtonText: '确认保存'
        }))) {
          return
        }
        values = { ...values, __fd_preview_token: token }
      }
      let result: Record<string, unknown>
      if (isSandbox && options.onPlaygroundMutate) {
        const simulated = options.onPlaygroundMutate(action, values)
        result = {
          ...(simulated.record ? { row: simulated.record } : {}),
          actionResponse: {
            successMessage: simulated.message,
            reload: true
          }
        }
      } else {
        const envelope = await requestEnvelope<Record<string, unknown>>(action.api, {
          method: 'POST',
          body: moduleActionPayload(action, values, requestId)
        })
        const content = isPlainRecord(envelope.content) ? { ...envelope.content } : {}
        if (!content.message && isMeaningfulEnvelopeMsg(envelope.msg)) {
          content.message = envelope.msg.trim()
        }
        result = content
      }
      downloadActionResult(result)
      const actionResponse = await presentActionResponse(result, `${action.label}成功`)
      directActionRequestIds.delete(requestKey)
      if ((action.reload || actionResponse.reload === true) && schema.value?.api.list) {
        await loadRows(pagination.page)
      }
    } catch (err) {
      showBusinessActionError(err, `${action.label}失败`)
    } finally {
      loading.value = false
    }
  }

  return {
    handleCellAction,
    executeModuleAction,
    confirmModuleAction,
    presentActionResponse,
    showBusinessActionError,
    embeddedFormResult,
    embeddedFormResultRef
  }
}
