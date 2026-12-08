/** Own inline editing, row commands, clipboard menus, and cell detail actions. */
import type { ComputedRef, Ref } from 'vue'
import { nextTick, onBeforeUnmount, onDeactivated, ref } from 'vue'
import { dataGridRowIdentity } from '../runtime/grid/DataGridRowStore'
import type { FlowDeskCellActionPayload, FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'
import { flowDeskToast } from '../services/flowDeskAlert'
import { rawCellValue } from '../services/tableCellFormat'
import {
  computeHeaderMenuModel,
  floatingMenuPosition,
  isCopyableColumn,
  writeClipboardText
} from '../services/tableClipboardAndMenus'
import type { UseDeckCoreTableColumnOptionsReturn } from './useDeckCoreTableColumnOptions'
import type { UseDeckCoreTableColumnsReturn } from './useDeckCoreTableColumns'

export interface UseDeckCoreTableCellActionsOptions {
  props: Readonly<{
    schema: FlowDeskPageSchema
  }>
  tableFrameRef: Ref<HTMLElement | null>
  emit: {
    (event: 'row-action', actionKey: string, row: Record<string, unknown>): void
    (event: 'cell-action', payload: FlowDeskCellActionPayload): void
    (event: 'row-edit-tab', actionKey: string, row: Record<string, unknown>): void
  }
  headerMenu: Ref<{
    visible: boolean
    x: number
    y: number
    columnKey: string
    title: string
    infoText: string
    canFreeze: boolean
    canUnfreeze: boolean
    canFreezeRight: boolean
    canUnfreezeRight: boolean
    nextFreezeLeft: number
    nextFreezeRight: number
  }>
  cellDetail: Ref<{
    visible: boolean
    title: string
    columnKey: string
    data: unknown
    detailMode: "auto" | "json" | "diff"
    before: unknown
    after: unknown
  }>
  cellContextMenuEnabled: ComputedRef<boolean>
  suppressTouchLongPressClick: (event: MouseEvent) => void
  cellCopyEnabled: ComputedRef<boolean>
  scheduleTouchLongPress: (event: PointerEvent, action: () => void) => void
  columnOptions: Pick<UseDeckCoreTableColumnOptionsReturn, 'cellActionOptions' | 'linkCell' | 'plainCellText'>
  columns: Pick<UseDeckCoreTableColumnsReturn, 'visibleColumns' | 'activeFreezeLeft' | 'activeFreezeRight'>
}

export interface UseDeckCoreTableCellActionsReturn {
  copyText: (text: string) => Promise<void>
  closeFloatingMenus: () => void
  handleCellContextMenu: (event: MouseEvent, row: Record<string, unknown>, column: FlowDeskColumn) => void
  handleCellLongPress: (event: PointerEvent, row: Record<string, unknown>, column: FlowDeskColumn) => void
  handleCellClickCapture: (event: MouseEvent) => void
  visibleRowActionKeys: (row: Record<string, unknown>, column: FlowDeskColumn) => string[]
  inlineRowActionLimit: (column: FlowDeskColumn) => number
  actionLabel: (actionKey: string) => string
  openHeaderMenu: (event: MouseEvent, column: FlowDeskColumn, columnIndex: number) => void
  startHeaderLongPress: (event: PointerEvent, column: FlowDeskColumn, columnIndex: number) => void
  primaryRowActionKeys: (row: Record<string, unknown>, column: FlowDeskColumn) => string[]
  isActionDisabled: (actionKey: string) => boolean
  openRowActionMenu: (event: MouseEvent, actionKey: string, row: Record<string, unknown>) => void
  overflowRowActionKeys: (row: Record<string, unknown>, column: FlowDeskColumn) => string[]
  emitOverflowRowAction: (actionKey: string | number | object, row: Record<string, unknown>) => void
  rowActionVisible: (row: Record<string, unknown>, actionKey: string) => boolean
  switchCellValue: (row: Record<string, unknown>, column: FlowDeskColumn) => 0 | 1
  emitCellAction: (row: Record<string, unknown>, column: FlowDeskColumn, value: unknown) => void
  selectCellValue: (row: Record<string, unknown>, column: FlowDeskColumn) => string | number
  cellActionFieldValue: (row: Record<string, unknown>, column: FlowDeskColumn) => unknown
  isInlineCellEditing: (row: Record<string, unknown>, column: FlowDeskColumn) => boolean
  inlineCellDraft: Ref<string>
  commitInlineCellEdit: (row: Record<string, unknown>, column: FlowDeskColumn, value: unknown) => void
  cancelInlineCellEdit: () => void
  startInlineCellEdit: (row: Record<string, unknown>, column: FlowDeskColumn) => void
  openCellDetail: (row: Record<string, unknown>, column: FlowDeskColumn) => void
  copyMenu: Ref<{
    visible: boolean
    x: number
    y: number
    text: string
    url: string
    copyAvailable: boolean
  }>
  rowActionMenu: Ref<{
    visible: boolean
    x: number
    y: number
    actionKey: string
    row: Record<string, unknown>
  }>
  emitRowEditTab: () => void
}

/**
 * Own inline editing, row commands, clipboard menus, and cell detail actions.
 * @param options Schema permissions, focus target, dialog/menu state, option readers, and event callbacks.
 * @returns Editing state, command guards, clipboard menus, and detail/row action handlers.
 */
export function useDeckCoreTableCellActions(options: UseDeckCoreTableCellActionsOptions): UseDeckCoreTableCellActionsReturn {
  const MAX_INLINE_ROW_ACTIONS = 2
  const copyMenu = ref({
    visible: false,
    x: 0,
    y: 0,
    text: '',
    url: '',
    copyAvailable: false
  })
  const rowActionMenu = ref<{
    visible: boolean
    x: number
    y: number
    actionKey: string
    row: Record<string, unknown>
  }>({
    visible: false,
    x: 0,
    y: 0,
    actionKey: '',
    row: {}
  })
  const activeInlineCellEditor = ref('')
  const inlineCellDraft = ref('')
  let activeInlineSession: { key: string; row: Record<string, unknown>; column: FlowDeskColumn } | null = null
  let inlineEditOutsideBound = false

  function unbindInlineEditOutsideListener() {
    if (!inlineEditOutsideBound || typeof document === 'undefined') {
      return
    }
    inlineEditOutsideBound = false
    document.removeEventListener('mousedown', handleInlineEditOutsideMouseDown, true)
  }

  function bindInlineEditOutsideListener() {
    if (inlineEditOutsideBound || typeof document === 'undefined') {
      return
    }
    inlineEditOutsideBound = true
    document.addEventListener('mousedown', handleInlineEditOutsideMouseDown, true)
  }

  /** Clicking outside the active inline input exits/commits edit even when table mousedown prevents blur. */
  function handleInlineEditOutsideMouseDown(event: MouseEvent) {
    if (!activeInlineSession) {
      unbindInlineEditOutsideListener()
      return
    }
    const target = event.target instanceof Element ? event.target : null
    const activeWrapper = target?.closest('.fd-inline-cell-edit')
    if (activeWrapper && activeWrapper.querySelector('input')) {
      return
    }
    const session = activeInlineSession
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    if (activeEl instanceof HTMLElement && activeEl.closest('.fd-inline-cell-edit')) {
      activeEl.blur()
    }
    commitInlineCellEdit(session.row, session.column, inlineCellDraft.value)
  }

  function switchCellValue(row: Record<string, unknown>, column: FlowDeskColumn) {
    const value = cellActionFieldValue(row, column)
    return value === true || value === 1 || value === '1' ? 1 : 0
  }

  function switchCellText(column: FlowDeskColumn, value: 0 | 1) {
    const option = options.columnOptions.cellActionOptions(column)
      .find((item) => String(item.value) === String(value))
    return option?.label || ''
  }

  function switchCellHasText(column: FlowDeskColumn) {
    return switchCellText(column, 0) !== '' || switchCellText(column, 1) !== ''
  }

  function switchCellWidth(column: FlowDeskColumn) {
    const longest = Math.max(switchCellText(column, 0).length, switchCellText(column, 1).length)
    return longest > 0 ? Math.max(44, Math.min(96, longest * 14 + 24)) : 40
  }

  function cellActionFieldValue(row: Record<string, unknown>, column: FlowDeskColumn) {
    return row[column.cellAction?.field || column.key]
  }

  function selectCellValue(row: Record<string, unknown>, column: FlowDeskColumn) {
    const value = cellActionFieldValue(row, column)
    const matched = options.columnOptions.cellActionOptions(column)
      .find((option) => String(option.value) === String(value))
    if (matched) {
      return matched.value
    }
    if (typeof value === 'string' || typeof value === 'number') {
      return value
    }
    return value === undefined || value === null ? '' : String(value)
  }

  function handleNativeSelectCellChange(row: Record<string, unknown>, column: FlowDeskColumn, event: Event) {
    const target = event.target as HTMLSelectElement | null
    if (!target)
      return
    const raw = target.value
    const matched = options.columnOptions.cellActionOptions(column).find((option) => String(option.value) === raw)
    emitCellAction(row, column, matched ? matched.value : raw)
  }

  function inlineCellEditorKey(row: Record<string, unknown>, column: FlowDeskColumn) {
    return `${String(dataGridRowIdentity(row, options.props.schema.table.rowKey) ?? '')}:${column.key}`
  }

  function isInlineCellEditing(row: Record<string, unknown>, column: FlowDeskColumn) {
    return activeInlineCellEditor.value === inlineCellEditorKey(row, column)
  }

  function startInlineCellEdit(row: Record<string, unknown>, column: FlowDeskColumn) {
    if (isActionDisabled(column.cellAction?.action || '')) {
      return
    }
    const nextKey = inlineCellEditorKey(row, column)
    if (activeInlineSession && activeInlineSession.key !== nextKey) {
      commitInlineCellEdit(activeInlineSession.row, activeInlineSession.column, inlineCellDraft.value)
    }
    inlineCellDraft.value = String(cellActionFieldValue(row, column) ?? '')
    activeInlineSession = { key: nextKey, row, column }
    activeInlineCellEditor.value = nextKey
    bindInlineEditOutsideListener()
    nextTick(() => options.tableFrameRef.value?.querySelector<HTMLInputElement>('.fd-inline-cell-edit input')?.focus())
  }

  function cancelInlineCellEdit() {
    activeInlineSession = null
    activeInlineCellEditor.value = ''
    unbindInlineEditOutsideListener()
  }

  onDeactivated(cancelInlineCellEdit)
  onBeforeUnmount(cancelInlineCellEdit)

  function commitInlineCellEdit(row: Record<string, unknown>, column: FlowDeskColumn, value: unknown) {
    // Enter may unmount the input and trigger blur: only the active session submits.
    if (!isInlineCellEditing(row, column))
      return
    cancelInlineCellEdit()
    if (String(value ?? '') === String(cellActionFieldValue(row, column) ?? ''))
      return
    emitCellAction(row, column, value)
  }

  function emitCellAction(row: Record<string, unknown>, column: FlowDeskColumn, value: unknown) {
    const cellAction = column.cellAction
    if (String(value ?? '') === String(cellActionFieldValue(row, column) ?? ''))
      return
    if (!cellAction) {
      return
    }
    options.emit('cell-action', {
      actionKey: cellAction.action,
      columnKey: column.key,
      field: cellAction.field,
      value,
      row
    })
  }

  function openHeaderMenu(event: MouseEvent, column: FlowDeskColumn, columnIndex: number) {
    options.headerMenu.value = computeHeaderMenuModel({
      column,
      columnIndex,
      visibleCount: options.columns.visibleColumns.value.length,
      activeFreezeLeft: options.columns.activeFreezeLeft.value,
      activeFreezeRight: options.columns.activeFreezeRight.value,
      x: event.clientX || event.pageX,
      y: event.clientY || event.pageY
    })
  }

  function openCellDetail(row: Record<string, unknown>, column: FlowDeskColumn) {
    options.cellDetail.value = {
      visible: true,
      title: column.title || column.key,
      columnKey: column.key,
      data: rawCellValue(row, column.key),
      detailMode: column.detail?.mode === 'diff' ? 'diff' : (column.detail?.mode === 'json' ? 'json' : 'auto'),
      before: rawCellValue(row, 'before'),
      after: rawCellValue(row, 'event')
    }
    closeFloatingMenus()
  }

  function openCellCopyMenu(event: MouseEvent, row: Record<string, unknown>, column: FlowDeskColumn) {
    openCellMenuAt(event.clientX || event.pageX, event.clientY || event.pageY, row, column)
  }

  /** Disabled cell menus return immediately so scroll-hot virtual cells skip menu work. */
  function handleCellContextMenu(event: MouseEvent, row: Record<string, unknown>, column: FlowDeskColumn) {
    if (!options.cellContextMenuEnabled.value) {
      return
    }
    event.preventDefault()
    event.stopPropagation()
    openCellCopyMenu(event, row, column)
  }

  function handleCellLongPress(event: PointerEvent, row: Record<string, unknown>, column: FlowDeskColumn) {
    if (options.cellContextMenuEnabled.value) {
      startCellLongPress(event, row, column)
    }
  }

  function handleCellClickCapture(event: MouseEvent) {
    if (options.cellContextMenuEnabled.value) {
      options.suppressTouchLongPressClick(event)
    }
  }

  function openCellMenuAt(x: number, y: number, row: Record<string, unknown>, column: FlowDeskColumn) {
    const copyAvailable = options.cellCopyEnabled.value && isCopyableColumn(column)
    const linkValue = column.type === 'link' ? options.columnOptions.linkCell(row, column.key) : { url: '', text: options.columnOptions.plainCellText(row, column) }
    const position = floatingMenuPosition(x, y, 232, copyAvailable ? 270 : 210)
    copyMenu.value = {
      visible: true,
      x: position.x,
      y: position.y,
      text: String(linkValue.text || ''),
      url: linkValue.url || '',
      copyAvailable
    }
    options.headerMenu.value.visible = false
    rowActionMenu.value.visible = false
  }

  function startCellLongPress(event: PointerEvent, row: Record<string, unknown>, column: FlowDeskColumn) {
    options.scheduleTouchLongPress(event, () => {
      openCellMenuAt(event.clientX, event.clientY, row, column)
    })
  }

  function startHeaderLongPress(event: PointerEvent, column: FlowDeskColumn, columnIndex: number) {
    options.scheduleTouchLongPress(event, () => {
      openHeaderMenu(event, column, columnIndex)
    })
  }

  async function copyText(text: string) {
    if (!text) {
      closeFloatingMenus()
      return
    }
    try {
      await writeClipboardText(text)
      flowDeskToast.success('已复制')
    }
    catch (error) {
      flowDeskToast.error('复制失败')
    }
    finally {
      closeFloatingMenus()
    }
  }

  function closeFloatingMenus() {
    copyMenu.value.visible = false
    options.headerMenu.value.visible = false
    rowActionMenu.value.visible = false
  }

  function openRowActionMenu(event: MouseEvent, actionKey: string, row: Record<string, unknown>) {
    const action = options.props.schema.actions.find((item) => item.key === actionKey)
    if (!action?.form || isActionDisabled(actionKey)) {
      return
    }
    rowActionMenu.value = {
      visible: true,
      x: event.pageX,
      y: event.pageY,
      actionKey,
      row
    }
    copyMenu.value.visible = false
    options.headerMenu.value.visible = false
  }

  function emitRowEditTab() {
    if (!rowActionMenu.value.actionKey) {
      return
    }
    options.emit('row-edit-tab', rowActionMenu.value.actionKey, rowActionMenu.value.row)
    rowActionMenu.value.visible = false
  }

  function actionLabel(actionKey: string) {
    return options.props.schema.actions.find((action) => action.key === actionKey)?.label || actionKey
  }

  function inlineRowActionLimit(column: FlowDeskColumn) {
    const configured = Number(column.inlineActionLimit)
    return Number.isFinite(configured) && configured >= 0
      ? Math.floor(configured)
      : MAX_INLINE_ROW_ACTIONS
  }

  function visibleRowActionKeys(row: Record<string, unknown>, column: FlowDeskColumn) {
    return (column.actions || []).filter((actionKey) => rowActionVisible(row, actionKey))
  }

  function primaryRowActionKeys(row: Record<string, unknown>, column: FlowDeskColumn) {
    return visibleRowActionKeys(row, column).slice(0, inlineRowActionLimit(column))
  }

  function overflowRowActionKeys(row: Record<string, unknown>, column: FlowDeskColumn) {
    return visibleRowActionKeys(row, column).slice(inlineRowActionLimit(column))
  }

  function emitOverflowRowAction(actionKey: string | number | object, row: Record<string, unknown>) {
    if (typeof actionKey !== 'string' && typeof actionKey !== 'number') {
      return
    }
    options.emit('row-action', String(actionKey), row)
  }

  /** Row-level business state only controls visibility; API authorization still runs on the server. */
  function rowActionVisible(row: Record<string, unknown>, actionKey: string) {
    const allowed = row.__fd_actions
    if (!Array.isArray(allowed)) {
      return true
    }
    return allowed.map(String).includes(String(actionKey))
  }

  function isActionDisabled(actionKey: string) {
    const action = options.props.schema.actions.find((item) => item.key === actionKey)
    if (action?.enabled === false) {
      return true
    }
    const permission = action?.permission || actionKey
    return options.props.schema.permissions[permission] === false
  }

  return {
    copyText,
    closeFloatingMenus,
    handleCellContextMenu,
    handleCellLongPress,
    handleCellClickCapture,
    visibleRowActionKeys,
    inlineRowActionLimit,
    actionLabel,
    openHeaderMenu,
    startHeaderLongPress,
    primaryRowActionKeys,
    isActionDisabled,
    openRowActionMenu,
    overflowRowActionKeys,
    emitOverflowRowAction,
    rowActionVisible,
    switchCellValue,
    emitCellAction,
    selectCellValue,
    cellActionFieldValue,
    isInlineCellEditing,
    inlineCellDraft,
    commitInlineCellEdit,
    cancelInlineCellEdit,
    startInlineCellEdit,
    openCellDetail,
    copyMenu,
    rowActionMenu,
    emitRowEditTab
  }
}
