import { ref, watch, type ComputedRef } from 'vue'
import type { FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'
import { keepLockedColumnKeys, reorderColumnKeysForDrop } from '../services/tableClipboardAndMenus'

export interface UseTableColumnDragOptions {
  getSchema: () => FlowDeskPageSchema
  activeFreezeLeft: ComputedRef<number>
  baseOrderedColumns: ComputedRef<FlowDeskColumn[]>
  getVisibleColumns: () => FlowDeskColumn[]
  onColumnReorder: (orderKeys: string[]) => void
}

export function useTableColumnDrag(options: UseTableColumnDragOptions) {
  const draggedColumnKey = ref('')
  const previewOrderKeys = ref<string[]>([])
  const committedOrderKeys = ref<string[]>([])
  const lastDropTarget = ref('')
  const dropIndicator = ref<{ key: string; position: 'before' | 'after' } | null>(null)

  watch(
    () => options.baseOrderedColumns.value.map((column) => column.key).join('|'),
    (orderKeySignature) => {
      if (committedOrderKeys.value.length && committedOrderKeys.value.join('|') === orderKeySignature) {
        committedOrderKeys.value = []
      }
    }
  )

  function canDragColumn(column: FlowDeskColumn, columnIndex: number) {
    const schema = options.getSchema()
    if (!schema.table.reorder?.columns) {
      return false
    }
    const freezeConfig = schema.table.freeze?.columns
    if (!freezeConfig?.lockReorder) {
      return true
    }
    const frozenCount = Math.min(1, freezeConfig.left || 0)
    const sourceIndex = schema.table.columns.findIndex((item) => item.key === column.key)
    return sourceIndex >= frozenCount
      && columnIndex >= options.activeFreezeLeft.value
  }

  function canDragHeader(column: FlowDeskColumn, columnIndex: number) {
    return column.type !== 'actions' && canDragColumn(column, columnIndex)
  }

  function lockedColumnOrderKeys(): string[] {
    const schema = options.getSchema()
    const frozenCount = Math.min(1, schema.table.freeze?.columns?.left || 0)
    const lockReorder = schema.table.freeze?.columns?.lockReorder === true
    if (!lockReorder || frozenCount <= 0) {
      return []
    }
    return schema.table.columns.slice(0, frozenCount).map((column) => column.key)
  }

  function keepLockedColumns(orderKeys: string[]) {
    return keepLockedColumnKeys(orderKeys, lockedColumnOrderKeys())
  }

  function cancelColumnDrag() {
    draggedColumnKey.value = ''
    previewOrderKeys.value = []
    lastDropTarget.value = ''
    dropIndicator.value = null
  }

  function buildColumnDropOrder(targetColumnKey: string, position: 'before' | 'after') {
    if (!draggedColumnKey.value || draggedColumnKey.value === targetColumnKey) {
      return null
    }
    const visible = options.getVisibleColumns()
    const targetVisibleIndex = visible.findIndex((column) => column.key === targetColumnKey)
    const targetColumn = visible[targetVisibleIndex]
    if (!targetColumn || !canDragColumn(targetColumn, targetVisibleIndex)) {
      return null
    }
    const currentKeys = previewOrderKeys.value.length
      ? previewOrderKeys.value
      : options.baseOrderedColumns.value.map((column) => column.key)
    return reorderColumnKeysForDrop(
      currentKeys,
      draggedColumnKey.value,
      targetColumnKey,
      position,
      lockedColumnOrderKeys()
    )
  }

  function startColumnDrag(event: DragEvent, columnKey: string) {
    const visible = options.getVisibleColumns()
    const columnIndex = visible.findIndex((column) => column.key === columnKey)
    const column = visible[columnIndex]
    if (!column || !canDragHeader(column, columnIndex)) {
      cancelColumnDrag()
      return
    }
    event.dataTransfer?.setData('text/plain', columnKey)
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = canDragColumn(column, columnIndex) ? 'move' : 'copyMove'
    }
    if (!canDragColumn(column, columnIndex)) {
      cancelColumnDrag()
      return
    }
    draggedColumnKey.value = columnKey
    previewOrderKeys.value = options.baseOrderedColumns.value.map((columnItem) => columnItem.key)
    lastDropTarget.value = ''
  }

  function previewColumnDrop(event: DragEvent, targetColumnKey: string) {
    if (!draggedColumnKey.value || draggedColumnKey.value === targetColumnKey) {
      return
    }
    const targetElement = event.currentTarget as HTMLElement
    const rect = targetElement.getBoundingClientRect()
    const position: 'before' | 'after' = event.clientX < rect.left + rect.width / 2 ? 'before' : 'after'
    const signature = `${targetColumnKey}:${position}`
    if (lastDropTarget.value === signature) {
      return
    }
    const visible = options.getVisibleColumns()
    const targetVisibleIndex = visible.findIndex((column) => column.key === targetColumnKey)
    const targetColumn = visible[targetVisibleIndex]
    if (!targetColumn || !canDragColumn(targetColumn, targetVisibleIndex)) {
      return
    }

    const nextOrder = buildColumnDropOrder(targetColumnKey, position)
    if (!nextOrder) {
      return
    }
    if (!nextOrder.changed) {
      dropIndicator.value = { key: targetColumnKey, position }
      lastDropTarget.value = signature
      return
    }

    previewOrderKeys.value = nextOrder.orderKeys
    dropIndicator.value = { key: targetColumnKey, position }
    lastDropTarget.value = signature
  }

  function dropColumn(event: DragEvent, targetColumnKey: string) {
    if (!draggedColumnKey.value || !previewOrderKeys.value.length) {
      cancelColumnDrag()
      return
    }
    const targetElement = event.currentTarget as HTMLElement
    const rect = targetElement.getBoundingClientRect()
    const position: 'before' | 'after' = event.clientX < rect.left + rect.width / 2 ? 'before' : 'after'
    const finalOrder = buildColumnDropOrder(targetColumnKey, position)
    const nextOrderKeys = finalOrder?.orderKeys || keepLockedColumns(previewOrderKeys.value)
    const currentOrderKeys = options.baseOrderedColumns.value.map((column) => column.key)
    const previewChanged = previewOrderKeys.value.join('|') !== currentOrderKeys.join('|')
    if (!previewChanged && nextOrderKeys.join('|') === currentOrderKeys.join('|')) {
      cancelColumnDrag()
      return
    }
    committedOrderKeys.value = nextOrderKeys
    options.onColumnReorder(nextOrderKeys)
    cancelColumnDrag()
  }

  return {
    draggedColumnKey,
    previewOrderKeys,
    committedOrderKeys,
    lastDropTarget,
    dropIndicator,
    canDragColumn,
    canDragHeader,
    startColumnDrag,
    previewColumnDrop,
    dropColumn,
    buildColumnDropOrder,
    cancelColumnDrag,
    lockedColumnOrderKeys,
    keepLockedColumns
  }
}
