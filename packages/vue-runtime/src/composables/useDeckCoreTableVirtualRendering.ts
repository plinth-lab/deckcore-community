/** Render virtual table headers, selectable rows, and typed cells using the shared table capabilities. */
import { ChevronDown, Info, Pencil } from 'lucide-vue-next'
import type { Component, ComputedRef, Ref } from 'vue'
import {
  computed,
  h,
  nextTick,
  ref,
  type VNode
} from 'vue'
import DeckCoreEmailTagsCell from '../components/schema/DeckCoreEmailTagsCell.vue'
import { dataGridRowIdentity } from '../runtime/grid/DataGridRowStore'
import { resolveRegisteredCellRenderer } from '../sdk/pluginRegistry'
import type { FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'
import {
  hasLinkDisplay,
  imageCell,
  isMultiTagCell,
  linkCellHint,
  money,
  rawCellValue,
  safeExternalUrl,
  stripHtmlTags,
  tagListItems,
  tagType,
  type FlowDeskTagSemanticType
} from '../services/tableCellFormat'
import { columnHint, isCopyableColumn, sortable } from '../services/tableClipboardAndMenus'
import type { ReportSortRule } from '../services/reportRowSort'
import {
  FdButton,
  FdCheckbox,
  FdDropdown,
  FdInput,
  FdSelect,
  FdSwitch,
  FdTooltip
} from '../ui'
import type { UseDeckCoreTableCellActionsReturn } from './useDeckCoreTableCellActions'
import type { UseDeckCoreTableColumnOptionsReturn } from './useDeckCoreTableColumnOptions'
import type { UseDeckCoreTableColumnsReturn } from './useDeckCoreTableColumns'
import type { UseDeckCoreTableMediaReturn } from './useDeckCoreTableMedia'

export interface FlowDeskVirtualColumn {
  [key: string]: unknown
  key: string
  dataKey: string
  title: string
  width: number
  flexShrink: number
  align?: FlowDeskColumn['align']
  fixed?: 'left' | 'right'
  sortable?: boolean
  headerCellRenderer: () => VNode
  cellRenderer: (cell: {
    rowData: Record<string, unknown>
    rowIndex: number
  }) => VNode
}

export interface UseDeckCoreTableVirtualRenderingOptions {
  props: Readonly<{
    schema: FlowDeskPageSchema
    rows: Array<Record<string, unknown>>
    forceRegularTable?: boolean
  }>
  VIRTUAL_TABLE_ROW_THRESHOLD: number
  VIRTUAL_TABLE_COLUMN_THRESHOLD: number
  multilineEnabled: ComputedRef<boolean>
  tableFontScale: ComputedRef<number>
  virtualSortBy: Ref<{
    key: string
    order: "asc" | "desc"
  }>
  sortRules: Ref<ReportSortRule[]>
  columnWidth: (column: FlowDeskColumn) => number
  virtualTableRowKey: ComputedRef<string>
  TableV2FixedDir: {
    LEFT: "left"
    RIGHT: "right"
  }
  FlowDeskVirtualHeaderCell: Component
  FlowDeskVirtualCell: Component
  virtualCellRevision: (column: FlowDeskColumn) => string
  VIRTUAL_COMPOSITE_ROW_KEY: "__fd_composite_row_key"
  emit: {
    (event: 'sort-change', payload: {
      key: string
      order: 'asc' | 'desc' | ''
      rules?: ReportSortRule[]
    }): void
    (event: 'selection-change', rows: Array<Record<string, unknown>>): void
    (event: 'row-action', actionKey: string, row: Record<string, unknown>): void
  }
  TableV2SortOrder: {
    ASC: "asc"
    DESC: "desc"
  }
  intrinsicColumnWidth: (column: FlowDeskColumn) => number
  suppressTouchLongPressClick: (event: MouseEvent) => void
  cellCopyEnabled: ComputedRef<boolean>
  cellContextMenuEnabled: ComputedRef<boolean>
  tagMaxVisible: (column: FlowDeskColumn) => number
  isEmptyDetailValue: (row: Record<string, unknown>, column: FlowDeskColumn) => boolean
  isEmptyTagText: (text: string) => boolean
  renderVirtualVideoThumb: (videoUrl: string) => VNode
  renderLiteTagVNode: (label: string, type: FlowDeskTagSemanticType, extraClass?: string | undefined, key?: string | undefined) => VNode
  metricLineColorStyle: (color?: string) => {
    color: string
  } | undefined
  tableRef: Ref<{
    doLayout?: () => void
  } | undefined>
  columns: Pick<UseDeckCoreTableColumnsReturn, 'visibleColumns' | 'draggedColumnKey' | 'dropIndicator' | 'canDragHeader' | 'renderedColumns' | 'columnFixed' | 'selectionColumnFixed' | 'handleResizePointerDown' | 'stopColumnResizeClick' | 'canDragColumn' | 'startColumnDrag' | 'cancelColumnDrag' | 'previewColumnDrop' | 'dropColumn'>
  cellActions: Pick<UseDeckCoreTableCellActionsReturn, 'openHeaderMenu' | 'startHeaderLongPress' | 'primaryRowActionKeys' | 'isActionDisabled' | 'openRowActionMenu' | 'actionLabel' | 'overflowRowActionKeys' | 'emitOverflowRowAction' | 'rowActionVisible' | 'switchCellValue' | 'emitCellAction' | 'selectCellValue' | 'cellActionFieldValue' | 'isInlineCellEditing' | 'inlineCellDraft' | 'commitInlineCellEdit' | 'cancelInlineCellEdit' | 'startInlineCellEdit' | 'openCellDetail'>
  columnOptions: Pick<UseDeckCoreTableColumnOptionsReturn, 'cellActionOptions' | 'htmlCellValue' | 'cellValue' | 'linkCell' | 'mediaCell' | 'metricRows'>
  media: Pick<UseDeckCoreTableMediaReturn, 'shouldDeferMediaThumb' | 'markMediaThumbLoaded' | 'openMediaPreview' | 'renderVirtualMediaThumb' | 'renderMediaPlayBadge'>
}

export interface UseDeckCoreTableVirtualRenderingReturn {
  hasMediaColumn: ComputedRef<boolean>
  hasDynamicRowHeight: ComputedRef<boolean>
  virtualFixedRowCount: ComputedRef<number>
  isTagColumnExpanded: (columnKey: string) => boolean
  virtualTableEnabled: ComputedRef<boolean>
  virtualSelectedKeys: Ref<Set<string>>
  virtualRowKey: (row: Record<string, unknown>) => string
  emitVirtualSelection: () => void
  virtualRowHeight: ComputedRef<number>
  virtualHeaderHeight: ComputedRef<number>
  virtualFixedRows: ComputedRef<Array<Record<string, unknown>>>
  virtualBodyRows: ComputedRef<Array<Record<string, unknown>>>
  virtualColumns: ComputedRef<FlowDeskVirtualColumn[]>
  removeSortRule: (columnKey: string) => void
  clearSortRules: () => void
}

/**
 * Render virtual table headers, selectable rows, and typed cells using the shared table capabilities.
 * @param options Reactive row/schema inputs, memoized wrappers, and shared column, action, option, and media capabilities.
 * @returns Virtual rows and column renderers, selection state, and tag expansion state.
 */
export function useDeckCoreTableVirtualRendering(options: UseDeckCoreTableVirtualRenderingOptions): UseDeckCoreTableVirtualRenderingReturn {
  const virtualSelectedKeys = ref<Set<string>>(new Set())

  const virtualTableEnabled = computed(() => {
    return !options.props.forceRegularTable
      && (options.props.schema.table.pagination.mode === 'none'
        || options.props.rows.length > options.VIRTUAL_TABLE_ROW_THRESHOLD
        || options.columns.visibleColumns.value.length > options.VIRTUAL_TABLE_COLUMN_THRESHOLD)
  })
  const EMPTY_VIRTUAL_ROWS: Array<Record<string, unknown>> = []
  const compositeVirtualRowCache = new WeakMap<Record<string, unknown>, {
    keySig: string
    row: Record<string, unknown>
  }>()

  const hasMediaColumn = computed(() => options.columns.visibleColumns.value.some((column) => column.type === 'image' || column.type === 'media'))

  const virtualRowHeight = computed(() => {
    // Keep virtual and regular tables on the same compact baseline. The regular
    // Element table reaches 38px because action/switch controls are 30px high
    // inside 2px cell padding; a 26px virtual row clips that same content.
    const mediaRowHeight = hasMediaColumn.value ? 48 : 38
    if (!options.multilineEnabled.value) {
      return Math.round(mediaRowHeight * options.tableFontScale.value)
    }
    const maxLines = options.columns.visibleColumns.value.reduce((count, column) => {
      return Math.max(count, column.type === 'multiline' ? Object.keys(column.metricLines || {}).length : 1)
    }, 1)
    return Math.round(Math.max(mediaRowHeight, maxLines * 18 + 2) * options.tableFontScale.value)
  })

  const virtualHeaderHeight = computed(() => Math.round(36 * options.tableFontScale.value))

  const virtualFixedRowCount = computed(() => Math.max(0, options.props.schema.table.freeze?.rows?.top || 0))

  const virtualFixedRows = computed(() => {
    const fixedCount = virtualFixedRowCount.value
    if (fixedCount <= 0 || options.props.rows.length === 0) {
      return EMPTY_VIRTUAL_ROWS
    }
    const slice = options.props.rows.slice(0, fixedCount)
    return Array.isArray(options.props.schema.table.rowKey) ? slice.map(virtualRow) : slice
  })

  const virtualBodyRows = computed(() => {
    const fixedCount = virtualFixedRowCount.value
    const isCompositeKey = Array.isArray(options.props.schema.table.rowKey)
    if (fixedCount <= 0) {
      return isCompositeKey ? options.props.rows.map(virtualRow) : options.props.rows
    }
    const slice = options.props.rows.slice(fixedCount)
    return isCompositeKey ? slice.map(virtualRow) : slice
  })

  function isInteractiveVirtualColumn(column: FlowDeskColumn): boolean {
    return column.type === 'actions'
      || column.cellAction?.type === 'switch'
      || column.cellAction?.type === 'select'
      || column.cellAction?.type === 'edit'
  }

  function sortRuleIndex(columnKey: string) {
    return options.sortRules.value.findIndex((rule) => rule.key === columnKey)
  }

  function virtualHeaderRevision(column: FlowDeskColumn, columnIndex: number): string {
    const ruleIdx = sortRuleIndex(column.key)
    const rule = ruleIdx >= 0 ? options.sortRules.value[ruleIdx] : null
    const sortState = rule ? `${rule.order}:${ruleIdx + 1}:${options.sortRules.value.length > 1 ? 1 : 0}` : ''
    const dragState = options.columns.draggedColumnKey.value === column.key ? '1' : '0'
    const dropState = options.columns.dropIndicator.value?.key === column.key ? options.columns.dropIndicator.value.position : ''
    const widthVal = options.columnWidth(column)
    return `${columnIndex}:${widthVal}:${sortState}:${dragState}:${dropState}:${options.columns.canDragHeader(column, columnIndex) ? 1 : 0}`
  }

  const virtualColumns = computed(() => {
    const columns = options.columns.renderedColumns.value.map((column, columnIndex) => {
      const interactive = isInteractiveVirtualColumn(column)
      return {
        key: column.key,
        dataKey: column.type === 'actions' ? options.virtualTableRowKey.value : column.key,
        title: column.title,
        width: options.columnWidth(column),
        flexShrink: 0,
        align: column.align || 'left',
        fixed: options.columns.columnFixed(column, columnIndex) === 'left'
          ? options.TableV2FixedDir.LEFT
          : options.columns.columnFixed(column, columnIndex) === 'right'
            ? options.TableV2FixedDir.RIGHT
            : undefined,
        sortable: Boolean(sortable(column)),
        headerCellRenderer: () => h(options.FlowDeskVirtualHeaderCell, {
          column,
          columnIndex,
          revision: virtualHeaderRevision(column, columnIndex),
          renderHeader: renderVirtualHeader
        }),
        cellRenderer: interactive
          ? ({ rowData, rowIndex }: {
            rowData: Record<string, unknown>
            rowIndex: number
          }) => renderVirtualCell(rowData, column, rowIndex)
          : ({ rowData, rowIndex }: {
            rowData: Record<string, unknown>
            rowIndex: number
          }) => h(options.FlowDeskVirtualCell, {
            row: rowData,
            column,
            rowIndex,
            revision: options.virtualCellRevision(column),
            renderCell: renderVirtualCell
          })
      }
    })
    if (options.props.schema.table.selection !== 'multiple') {
      return columns
    }
    return [virtualSelectionColumn(), ...columns]
  })

  function virtualRowProps({ rowIndex }: {
    rowIndex: number
  }) {
    return {
      'data-fd-row-index': rowIndex
    }
  }

  function virtualSelectionColumn() {
    return {
      key: '__fd_selection',
      dataKey: '__fd_selection',
      title: '',
      width: 42,
      flexShrink: 0,
      fixed: options.columns.selectionColumnFixed.value ? options.TableV2FixedDir.LEFT : undefined,
      headerCellRenderer: () => {
        const allSelected = options.props.rows.length > 0 && virtualSelectedKeys.value.size === options.props.rows.length
        const partiallySelected = virtualSelectedKeys.value.size > 0 && !allSelected
        return h(FdCheckbox, {
          modelValue: partiallySelected ? 'indeterminate' : allSelected,
          'aria-label': '全选当前数据',
          'onUpdate:modelValue': (checked: boolean | 'indeterminate') => {
            virtualSelectedKeys.value = checked === true
              ? new Set(options.props.rows.map(virtualRowKey))
              : new Set()
            emitVirtualSelection()
          }
        })
      },
      cellRenderer: ({ rowData }: {
        rowData: Record<string, unknown>
      }) => {
        const rowKey = virtualRowKey(rowData)
        return h(FdCheckbox, {
          modelValue: virtualSelectedKeys.value.has(rowKey),
          'aria-label': `选择行 ${rowKey}`,
          'onUpdate:modelValue': (checked: boolean | 'indeterminate') => {
            const next = new Set(virtualSelectedKeys.value)
            if (checked === true) {
              next.add(rowKey)
            }
            else {
              next.delete(rowKey)
            }
            virtualSelectedKeys.value = next
            emitVirtualSelection()
          }
        })
      }
    }
  }

  function virtualRowKey(row: Record<string, unknown>) {
    return String(dataGridRowIdentity(row, options.props.schema.table.rowKey) ?? '')
  }

  function virtualRow(row: Record<string, unknown>) {
    const rowKey = options.props.schema.table.rowKey
    if (!Array.isArray(rowKey)) {
      return row
    }
    const keySig = rowKey.join('\u0000')
    const cached = compositeVirtualRowCache.get(row)
    if (cached && cached.keySig === keySig) {
      return cached.row
    }
    const wrapped = {
      ...row,
      [options.VIRTUAL_COMPOSITE_ROW_KEY]: dataGridRowIdentity(row, rowKey) || ''
    }
    compositeVirtualRowCache.set(row, { keySig, row: wrapped })
    return wrapped
  }

  function emitVirtualSelection() {
    const selected = virtualSelectedKeys.value
    options.emit('selection-change', options.props.rows.filter((row) => selected.has(virtualRowKey(row))))
  }

  function renderVirtualHeader(column: FlowDeskColumn, columnIndex: number) {
    const children = [
      h('span', { class: 'fd-table-header-cell__title' }, column.title)
    ]
    const hint = columnHint(column)
    if (hint) {
      children.push(h(FdTooltip, { content: hint, side: 'top' }, {
        default: () => h('span', { class: 'fd-help-icon fd-table-header-cell__hint' }, [h(Info, { size: 13 })])
      }))
    }
    if (sortable(column)) {
      const ruleIdx = sortRuleIndex(column.key)
      const activeRule = ruleIdx >= 0 ? options.sortRules.value[ruleIdx] : null
      const sortNodes = [
        h('span', { class: 'fd-sort-icon', 'aria-hidden': 'true' }, [
          h('span', {
            class: [
              'fd-sort-arrow fd-sort-arrow--up',
              activeRule && activeRule.order === 'asc' ? 'fd-sort-arrow--active' : ''
            ]
          }),
          h('span', {
            class: [
              'fd-sort-arrow fd-sort-arrow--down',
              activeRule && activeRule.order === 'desc' ? 'fd-sort-arrow--active' : ''
            ]
          })
        ])
      ]
      if (activeRule && options.sortRules.value.length > 1) {
        sortNodes.push(h('span', {
          class: 'fd-sort-priority',
          title: `多列排序优先级 #${ruleIdx + 1}`
        }, String(ruleIdx + 1)))
      }
      children.push(...sortNodes)
    }
    children.push(h('span', {
      class: 'fd-column-resize-handle',
      style: { right: '-6px' },
      'data-fd-column-key': column.key,
      draggable: false,
      onMousedown: options.columns.handleResizePointerDown,
      onDragstart: (event: DragEvent) => {
        event.preventDefault()
        event.stopPropagation()
      },
      onClick: options.columns.stopColumnResizeClick
    }))
    return h('div', {
      class: [
        'fd-table-header-cell',
        column.type === 'actions' ? 'fd-table-header-cell--actions' : '',
        options.columns.canDragColumn(column, columnIndex) ? 'fd-table-header-cell--draggable' : 'fd-table-header-cell--locked',
        options.columns.draggedColumnKey.value === column.key ? 'fd-table-header-cell--dragging' : '',
        options.columns.dropIndicator.value?.key === column.key && options.columns.dropIndicator.value.position === 'before'
          ? 'fd-table-header-cell--drop-before'
          : '',
        options.columns.dropIndicator.value?.key === column.key && options.columns.dropIndicator.value.position === 'after'
          ? 'fd-table-header-cell--drop-after'
          : ''
      ],
      'data-fd-column-key': column.key,
      'data-fd-column-width': options.columnWidth(column),
      'data-fd-column-intrinsic-width': options.intrinsicColumnWidth(column),
      draggable: options.columns.canDragHeader(column, columnIndex),
      onDragstart: (event: DragEvent) => options.columns.startColumnDrag(event, column.key),
      onDragend: options.columns.cancelColumnDrag,
      onDragover: (event: DragEvent) => {
        event.preventDefault()
        options.columns.previewColumnDrop(event, column.key)
      },
      onDrop: (event: DragEvent) => {
        event.preventDefault()
        options.columns.dropColumn(event, column.key)
      },
      onContextmenu: (event: MouseEvent) => {
        event.preventDefault()
        event.stopPropagation()
        options.cellActions.openHeaderMenu(event, column, columnIndex)
      },
      onPointerdown: (event: PointerEvent) => options.cellActions.startHeaderLongPress(event, column, columnIndex),
      onClickCapture: options.suppressTouchLongPressClick,
      onClick: () => {
        if (!sortable(column))
          return
        toggleColumnMultiSort(column.key)
      }
    }, children)
  }

  function renderVirtualCell(row: Record<string, unknown>, column: FlowDeskColumn, rowIndex: number) {
    // 虚拟表将顶部固定汇总行(virtualFixedRows)与主体行(virtualBodyRows)分开传给 el-table-v2，
    // 两者都会从 rowIndex=0 开始计数，这里还原为 props.rows 的绝对行号，保证框选与 TSV 复制完全精确。
    const absoluteRowIndex = virtualFixedRowCount.value > 0 && virtualFixedRows.value[rowIndex] !== row
      ? rowIndex + virtualFixedRowCount.value
      : rowIndex
    const copyClass = options.cellCopyEnabled.value && isCopyableColumn(column) ? 'fd-cell fd-cell--copyable' : 'fd-cell'
    const showTitle = options.cellContextMenuEnabled.value
    // 右键复制与触摸长按由外层 tableFrameRef 统一事件委托，彻底省去每格闭包分配。
    const buildCellProps = (title?: string, extraClass?: string) => ({
      class: extraClass ? `${copyClass} ${extraClass}` : copyClass,
      'data-fd-column-key': column.key,
      'data-fd-row-index': absoluteRowIndex,
      ...(title !== undefined ? { title } : {})
    })
    const sdkCellRenderer = resolveRegisteredCellRenderer(column, options.props.schema.page.key)
    if (sdkCellRenderer) {
      const rendered = sdkCellRenderer({
        value: rawCellValue(row, column.key),
        row,
        column,
        rowIndex: absoluteRowIndex,
        schema: options.props.schema
      })
      if (rendered !== null && rendered !== undefined) {
        return h(
          'div',
          buildCellProps(showTitle && typeof rendered !== 'object' ? String(rendered) : undefined),
          [rendered]
        )
      }
    }
    if (column.type === 'actions') {
      const primary = options.cellActions.primaryRowActionKeys(row, column).map((actionKey) => h(FdButton, {
        variant: 'link', size: 'sm', disabled: options.cellActions.isActionDisabled(actionKey),
        'data-fd-inline-row-action': '',
        onClick: () => options.emit('row-action', actionKey, row),
        onContextmenu: (event: MouseEvent) => {
          event.preventDefault()
          event.stopPropagation()
          options.cellActions.openRowActionMenu(event, actionKey, row)
        }
      }, () => options.cellActions.actionLabel(actionKey)))
      const overflow = options.cellActions.overflowRowActionKeys(row, column)
      if (overflow.length) {
        primary.push(h(FdDropdown, {
          class: 'fd-row-actions__overflow',
          items: overflow.map((actionKey) => ({
            key: actionKey,
            label: options.cellActions.actionLabel(actionKey),
            disabled: options.cellActions.isActionDisabled(actionKey)
          })),
          onSelect: (actionKey: string) => options.cellActions.emitOverflowRowAction(actionKey, row)
        }, {
          trigger: () => h(FdButton, {
            class: 'fd-row-actions__more', variant: 'link', size: 'sm',
            'data-fd-row-actions-more': '', 'aria-label': '更多操作', 'aria-haspopup': 'menu'
          }, () => ['更多', h(ChevronDown, { size: 12 })])
        }))
      }
      return h('div', buildCellProps(undefined, 'fd-cell--actions'), primary)
    }
    if (column.cellAction?.type === 'switch' && options.cellActions.rowActionVisible(row, column.cellAction.action)) {
      const subjectName = String(row.name || row.title || row.app_name || row.game_name || row.id || '').trim()
      const fieldLabel = column.title || column.key
      return h('div', buildCellProps(), [h(FdSwitch, {
        modelValue: Number(options.cellActions.switchCellValue(row, column)) === 1,
        size: 'sm',
        ariaLabel: subjectName ? `${subjectName} ${fieldLabel}` : fieldLabel,
        disabled: options.cellActions.isActionDisabled(column.cellAction.action),
        'data-fd-cell-action': 'switch',
        'onUpdate:modelValue': (value: unknown) => options.cellActions.emitCellAction(row, column, value ? 1 : 0)
      })])
    }
    if (column.cellAction?.type === 'select' && options.cellActions.rowActionVisible(row, column.cellAction.action)) {
      return h('div', buildCellProps(), [h(FdSelect, {
        modelValue: options.cellActions.selectCellValue(row, column) as string | number | undefined,
        options: options.columnOptions.cellActionOptions(column).map((option) => ({ label: option.label, value: option.value })),
        disabled: options.cellActions.isActionDisabled(column.cellAction.action),
        size: 'sm',
        'data-fd-cell-action': 'select',
        'onUpdate:modelValue': (value: unknown) => options.cellActions.emitCellAction(row, column, value)
      })])
    }
    if (column.cellAction?.type === 'edit' && options.cellActions.rowActionVisible(row, column.cellAction.action)) {
      const fieldText = String(options.cellActions.cellActionFieldValue(row, column) ?? '')
      const editing = options.cellActions.isInlineCellEditing(row, column)
      const content = editing
        ? h(FdInput, {
          class: 'fd-inline-cell-edit__input',
          modelValue: options.cellActions.inlineCellDraft.value,
          disabled: options.cellActions.isActionDisabled(column.cellAction.action),
          size: 'sm',
          'onUpdate:modelValue': (value: string | number | undefined) => { options.cellActions.inlineCellDraft.value = String(value ?? '') },
          onBlur: () => options.cellActions.commitInlineCellEdit(row, column, options.cellActions.inlineCellDraft.value),
          onKeydown: (event: Event | KeyboardEvent) => {
            if ('key' in event && event.key === 'Enter') {
              event.preventDefault()
              options.cellActions.commitInlineCellEdit(row, column, options.cellActions.inlineCellDraft.value)
            }
            if ('key' in event && event.key === 'Escape') {
              options.cellActions.cancelInlineCellEdit()
            }
          }
        })
        : [
          h('span', { class: 'fd-inline-cell-edit__text' }, fieldText),
          h('button', {
            type: 'button',
            class: 'fd-inline-cell-edit__trigger',
            'data-fd-cell-edit-trigger': column.key,
            'aria-label': `编辑${column.title}`,
            disabled: options.cellActions.isActionDisabled(column.cellAction.action),
            onClick: (event: MouseEvent) => {
              event.stopPropagation()
              options.cellActions.startInlineCellEdit(row, column)
            }
          }, [h(Pencil, { size: 12 })])
        ]
      return h(
        'div',
        buildCellProps(showTitle && !editing ? fieldText : undefined, editing ? 'fd-cell--inline-editing' : undefined),
        [h('span', {
          class: ['fd-inline-cell-edit', editing ? 'fd-inline-cell-edit--editing' : ''],
          'data-fd-cell-action': 'edit'
        }, content)]
      )
    }
    if (column.type === 'html') {
      const html = options.columnOptions.htmlCellValue(row, column)
      return h('div', buildCellProps(showTitle ? stripHtmlTags(html) : undefined), [h('span', { class: 'fd-html-cell', innerHTML: html })])
    }
    if (column.type === 'tag') {
      if (isMultiTagCell(row, column)) {
        const allItems = tagListItems(row, column)
        if (!allItems.length) {
          return h('div', buildCellProps(showTitle ? '-' : undefined), [h('span', { class: 'fd-cell-text' }, '-')])
        }
        const limit = options.tagMaxVisible(column)
        const unlimited = limit === 0
        const interactive = !unlimited && columnHasOverflowTags(column)
        const userExpanded = !unlimited && isTagColumnExpanded(column.key)
        const showAll = unlimited || userExpanded
        const hiddenCount = showAll ? 0 : Math.max(0, allItems.length - limit)
        const visibleItems = showAll ? allItems : allItems.slice(0, limit)
        const children = visibleItems.map((item, idx) => options.renderLiteTagVNode(item.label, item.type, 'fd-tag-list__item', `${item.label}-${idx}`))
        if (hiddenCount > 0) {
          children.push(h('span', { class: 'fd-tag-list__more', 'data-fd-tag-expand': '' }, `+${hiddenCount}`))
        }
        else if (userExpanded && allItems.length > limit) {
          children.push(h('span', { class: 'fd-tag-list__collapse', 'data-fd-tag-collapse': '' }, '收起'))
        }
        const joinedLabels = allItems.map((item) => item.label).join('、')
        // Only wrap into multiple lines when the user explicitly clicked +N to expand;
        // tagMaxVisible(0) stays single-line to keep table row heights uniform.
        return h('div', buildCellProps(undefined, userExpanded ? 'fd-cell--tag-expanded' : undefined), [
          h('div', {
            class: [
              'fd-tag-list',
              userExpanded ? 'fd-tag-list--expanded' : '',
              interactive ? 'fd-tag-list--interactive' : ''
            ],
            title: interactive ? (userExpanded ? '点击收起本列全部标签' : '点击展开本列全部标签') : joinedLabels,
            onClick: (event: MouseEvent) => {
              if (!interactive)
                return
              event.stopPropagation()
              toggleTagColumnExpand(column.key)
            }
          }, children)
        ])
      }
      const text = options.columnOptions.cellValue(row, column)
      if (options.isEmptyTagText(text)) {
        return h('div', buildCellProps(showTitle ? text : undefined), [h('span', { class: 'fd-cell-text' }, text)])
      }
      return h('div', buildCellProps(showTitle ? text : undefined), [options.renderLiteTagVNode(text, tagType(row, column))])
    }
    if (column.type === 'email_tags') {
      return h('div', buildCellProps(undefined), [
        h(DeckCoreEmailTagsCell, { value: rawCellValue(row, column.key) })
      ])
    }
    if (column.type === 'money') {
      const formatted = money(rawCellValue(row, column.key))
      return h('div', buildCellProps(showTitle ? formatted : undefined), [h('span', { class: 'fd-cell-text' }, formatted)])
    }
    if (column.type === 'link') {
      const link = options.columnOptions.linkCell(row, column.key)
      const url = safeExternalUrl(link.url)
      const linkText = String(link.text)
      return h('div', buildCellProps(showTitle ? linkText : undefined), [url
        ? h('a', {
          class: 'fd-table-link',
          href: url,
          target: '_blank',
          rel: 'noopener noreferrer',
          onClick: (event: MouseEvent) => event.stopPropagation()
        }, linkText)
        : hasLinkDisplay(row, column.key)
          ? h('span', { title: linkCellHint(row, column.key) }, linkText)
          : h(FdButton, {
            variant: 'link', size: 'sm',
            onClick: () => options.emit('row-action', column.action || 'openDetail', row)
          }, () => link.text)])
    }
    if (column.type === 'image') {
      const image = imageCell(row, column.key)
      const src = safeExternalUrl(image.src)
      return h('div', buildCellProps(), [src
        ? (options.media.shouldDeferMediaThumb(src)
          ? h('span', { class: 'fd-table-media-placeholder', 'aria-hidden': 'true' })
          : h('img', {
            class: 'fd-table-image',
            src,
            alt: image.alt,
            loading: 'lazy',
            decoding: 'async',
            fetchpriority: 'low',
            referrerpolicy: 'no-referrer',
            onLoad: () => options.media.markMediaThumbLoaded(src)
          }))
        : '-'])
    }
    if (column.type === 'media') {
      const media = options.columnOptions.mediaCell(row, column.key)
      if (media.video && media.image) {
        return h('div', buildCellProps(), [h('button', {
          type: 'button',
          class: 'fd-table-media-trigger fd-table-media-trigger--video',
          title: '点击预览视频',
          onClick: (event: MouseEvent) => {
            event.preventDefault()
            event.stopPropagation()
            options.media.openMediaPreview(row, column)
          }
        }, [
          options.media.renderVirtualMediaThumb(media.image, media.alt || column.title, true),
          options.media.renderMediaPlayBadge()
        ])])
      }
      if (media.video) {
        return h('div', buildCellProps(), [h('button', {
          type: 'button',
          class: 'fd-table-media-trigger fd-table-media-trigger--video',
          title: '点击预览视频',
          onClick: (event: MouseEvent) => {
            event.preventDefault()
            event.stopPropagation()
            options.media.openMediaPreview(row, column)
          }
        }, [
          options.renderVirtualVideoThumb(media.video),
          options.media.renderMediaPlayBadge()
        ])])
      }
      if (media.image) {
        return h('div', buildCellProps(), [h('button', {
          type: 'button',
          class: 'fd-table-media-trigger fd-table-media-trigger--image',
          title: '点击预览图片',
          onClick: (event: MouseEvent) => {
            event.preventDefault()
            event.stopPropagation()
            options.media.openMediaPreview(row, column)
          }
        }, [
          options.media.renderVirtualMediaThumb(media.image, media.alt || column.title, false)
        ])])
      }
      return h('div', buildCellProps(), [h('span', { class: 'fd-cell-text' }, '-')])
    }
    if (column.type === 'detail') {
      if (options.isEmptyDetailValue(row, column)) {
        return h('div', buildCellProps(), [h('span', { class: 'fd-cell-text' }, column.emptyValue !== undefined ? column.emptyValue : '-')])
      }
      return h('div', buildCellProps(), [h('button', {
        type: 'button', class: 'fd-table-detail-button',
        onClick: (event: MouseEvent) => {
          event.preventDefault()
          event.stopPropagation()
          options.cellActions.openCellDetail(row, column)
        }
      }, '详情')])
    }
    if (column.type === 'multiline') {
      // Tooltip handling is delegated once at the table frame; static alignment lives in CSS
      // and color styles are interned so Vue's patchStyle never mutates unchanged DOM nodes.
      const lines = options.columnOptions.metricRows(row, column)
      return h('div', buildCellProps(), [h('div', {
        class: 'fd-metric-cell'
      }, lines.map((line) => h('div', { class: 'fd-metric-cell__row' }, [
        h('span', {
          class: 'fd-metric-cell__value',
          'data-fd-metric-label': line.label,
          style: options.metricLineColorStyle(line.color)
        }, line.displayValue)
      ])))])
    }
    const text = options.columnOptions.cellValue(row, column)
    return h('div', buildCellProps(showTitle ? stripHtmlTags(text) : undefined), [h('span', { class: 'fd-cell-text' }, text)])
  }
  const expandedTagColumns = ref<Record<string, boolean>>({})

  function isTagColumnExpanded(columnKey: string) {
    return expandedTagColumns.value[columnKey] === true
  }

  function toggleTagColumnExpand(columnKey: string) {
    expandedTagColumns.value = {
      ...expandedTagColumns.value,
      [columnKey]: !expandedTagColumns.value[columnKey]
    }
    nextTick(() => {
      options.tableRef.value?.doLayout?.()
    })
  }

  const overflowTagColumns = computed(() => {
    const result = new Set<string>()
    const tagCols = options.columns.visibleColumns.value.filter((column) => column.type === 'tag')
    const rows = options.props.rows
    if (!tagCols.length || !rows.length) {
      return result
    }
    for (let c = 0; c < tagCols.length; c += 1) {
      const column = tagCols[c]
      const key = column.key
      const limit = options.tagMaxVisible(column)
      if (limit === 0) {
        continue
      }
      for (let i = 0; i < rows.length; i += 1) {
        const raw = rows[i][key]
        if (!Array.isArray(raw) || raw.length <= limit) {
          continue
        }
        if (tagListItems(rows[i], column).length > limit) {
          result.add(key)
          break
        }
      }
    }
    return result
  })

  function columnHasOverflowTags(column: FlowDeskColumn) {
    return overflowTagColumns.value.has(column.key)
  }

  function visibleTagListItems(row: Record<string, unknown>, column: FlowDeskColumn) {
    const items = tagListItems(row, column)
    const limit = options.tagMaxVisible(column)
    if (limit === 0 || isTagColumnExpanded(column.key)) {
      return items
    }
    return items.slice(0, limit)
  }

  function hiddenTagListCount(row: Record<string, unknown>, column: FlowDeskColumn) {
    const limit = options.tagMaxVisible(column)
    if (limit === 0 || isTagColumnExpanded(column.key)) {
      return 0
    }
    return Math.max(0, tagListItems(row, column).length - limit)
  }

  function emitSortRules(nextRules: ReportSortRule[]) {
    options.sortRules.value = nextRules
    const primary = nextRules[0]
    if (!primary) {
      options.virtualSortBy.value = {
        key: '',
        order: options.TableV2SortOrder.ASC
      }
      options.emit('sort-change', { key: '', order: '', rules: [] })
      return
    }
    options.virtualSortBy.value = {
      key: primary.key,
      order: primary.order === 'desc' ? options.TableV2SortOrder.DESC : options.TableV2SortOrder.ASC
    }
    options.emit('sort-change', {
      key: primary.key,
      order: primary.order,
      rules: nextRules.slice()
    })
  }

  /** Cycle a column through asc -> desc -> removed while keeping other active sort columns intact. */
  function toggleColumnMultiSort(columnKey: string) {
    const key = String(columnKey || '')
    if (!key) {
      return
    }
    const existingIndex = sortRuleIndex(key)
    const nextRules = options.sortRules.value.slice()
    if (existingIndex < 0) {
      nextRules.push({ key, order: 'asc' })
    } else if (nextRules[existingIndex].order === 'asc') {
      nextRules[existingIndex] = { key, order: 'desc' }
    } else {
      nextRules.splice(existingIndex, 1)
    }
    emitSortRules(nextRules)
  }

  function removeSortRule(columnKey: string) {
    const nextRules = options.sortRules.value.filter((rule) => rule.key !== columnKey)
    emitSortRules(nextRules)
  }

  function clearSortRules() {
    if (!options.sortRules.value.length) {
      return
    }
    emitSortRules([])
  }

  const hasDynamicRowHeight = computed(() => options.columns.visibleColumns.value.some((column) => (
    column.type === 'tag' && options.tagMaxVisible(column) !== 0 && isTagColumnExpanded(column.key)
  )))

  return {
    hasMediaColumn,
    hasDynamicRowHeight,
    virtualFixedRowCount,
    isTagColumnExpanded,
    virtualTableEnabled,
    virtualSelectedKeys,
    virtualRowKey,
    emitVirtualSelection,
    virtualRowHeight,
    virtualHeaderHeight,
    virtualFixedRows,
    virtualBodyRows,
    virtualColumns,
    removeSortRule,
    clearSortRules
  }
}
