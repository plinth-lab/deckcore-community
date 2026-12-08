import type { FlowDeskFilter } from '../schema/types'

/** Calculated filter position within one visual search row. */
export interface FlowDeskSearchLayoutItem {
  key: string
  field: FlowDeskFilter
  colspan: number
  startColumn: number
  width: number
}

const DEFAULT_FIELD_WIDTH = 150
const DEFAULT_RANGE_WIDTH = 225
const DEFAULT_DATETIME_RANGE_WIDTH = 320
const DEFAULT_REPORT_RANGE_WIDTH = DEFAULT_RANGE_WIDTH + 8 + 54
const DEFAULT_MAX_ROW_WIDTH = 1700

function normalizedColspan(field: FlowDeskFilter) {
  const raw = Number(field.colspan ?? field.span ?? 1)
  if (!Number.isFinite(raw)) {
    return 1
  }
  return Math.max(1, Math.round(raw))
}

function labelAllowance(field: FlowDeskFilter) {
  const label = String(field.label || '').trim()
  const hasHelp = Boolean(String(field.help || '').trim())
  if (!label && !hasHelp) {
    return 0
  }
  const textWidth = label ? Math.min(84, Math.ceil(label.length * 12) + 4) : 0
  const helpWidth = hasHelp ? 19 : 0
  const innerGap = label && hasHelp ? 4 : 0
  // 4px item gap between label block and input control
  return textWidth + helpWidth + innerGap + 4
}

function baseFieldWidth(field: FlowDeskFilter) {
  const configured = Number(field.width)
  let controlWidth = DEFAULT_FIELD_WIDTH
  if (field.type === 'monthRange') {
    controlWidth = Number.isFinite(configured) && configured > 0
      ? Math.min(Math.round(configured), COMPACT_MONTH_RANGE_WIDTH)
      : COMPACT_MONTH_RANGE_WIDTH
  } else if (field.type === 'dateRange' && field.reportGranularity) {
    controlWidth = Number.isFinite(configured) && configured > 0
      ? Math.min(Math.round(configured), COMPACT_REPORT_DATE_RANGE_WIDTH)
      : COMPACT_REPORT_DATE_RANGE_WIDTH
  } else if (field.type === 'dateRange') {
    controlWidth = Number.isFinite(configured) && configured > 0
      ? Math.min(Math.round(configured), COMPACT_DATE_RANGE_WIDTH)
      : COMPACT_DATE_RANGE_WIDTH
  } else if (Number.isFinite(configured) && configured > 0) {
    controlWidth = Math.round(configured)
  } else if (field.type === 'dateTimeRange') {
    controlWidth = DEFAULT_DATETIME_RANGE_WIDTH
  }
  return controlWidth + labelAllowance(field)
}

function groupRows(filters: FlowDeskFilter[]) {
  const rows: FlowDeskFilter[][] = [[]]
  filters.forEach((field) => {
    rows[rows.length - 1].push(field)
    if (field.layout?.breakAfter) {
      rows.push([])
    }
  })
  return rows.filter((row) => row.length > 0)
}

function distributeWidth(widths: number[], startColumn: number, colspan: number, targetWidth: number) {
  const coveredWidth = widths.slice(startColumn, startColumn + colspan).reduce((total, width) => total + width, 0)
  if (coveredWidth >= targetWidth) {
    return
  }
  const gap = targetWidth - coveredWidth
  const current = coveredWidth > 0 ? coveredWidth : colspan
  for (let offset = 0; offset < colspan; offset += 1) {
    const columnIndex = startColumn + offset
    const ratio = (widths[columnIndex] || 1) / current
    widths[columnIndex] = Math.round((widths[columnIndex] || 0) + gap * ratio)
  }
}

const MIN_INLINE_CHECKBOX_GROUP_WIDTH = 260
const COMPACT_MONTH_RANGE_WIDTH = 156
const COMPACT_DATE_RANGE_WIDTH = 188
const COMPACT_REPORT_DATE_RANGE_WIDTH = 256

function isFlexibleCheckboxGroup(field: FlowDeskFilter) {
  return field.type === 'checkboxGroup'
}

function compactInlineFieldWidth(field: FlowDeskFilter) {
  if (field.type === 'dateRange' && field.reportGranularity) {
    return COMPACT_REPORT_DATE_RANGE_WIDTH + labelAllowance(field)
  }
  if (field.type === 'monthRange') {
    return Math.min(baseFieldWidth(field), COMPACT_MONTH_RANGE_WIDTH + labelAllowance(field))
  }
  if (field.type === 'dateRange') {
    return Math.min(baseFieldWidth(field), COMPACT_DATE_RANGE_WIDTH + labelAllowance(field))
  }
  return baseFieldWidth(field)
}

function splitItemsByWidth<T>(
  items: T[],
  itemWidth: (item: T) => number,
  columnGap: number,
  maxRowWidth: number,
  canFlexInline?: (item: T) => boolean
) {
  const rows: T[][] = []
  let current: T[] = []
  let currentWidth = 0
  items.forEach((item) => {
    const width = Math.min(itemWidth(item), maxRowWidth)
    const remaining = maxRowWidth - currentWidth - (current.length > 0 ? columnGap : 0)
    if (current.length > 0 && width > remaining) {
      // 维度等多选框组允许在同行剩余空间内自然折行，避免整块被挤到下一行留下大段空白
      if (canFlexInline?.(item) && remaining >= MIN_INLINE_CHECKBOX_GROUP_WIDTH) {
        current.push(item)
        currentWidth = maxRowWidth
        return
      }
      rows.push(current)
      current = [item]
      currentWidth = width
      return
    }
    current.push(item)
    currentWidth += (current.length > 1 ? columnGap : 0) + width
  })
  if (current.length > 0) {
    rows.push(current)
  }
  return rows
}

function splitFieldsByWidth(fields: FlowDeskFilter[], columnGap: number, maxRowWidth: number) {
  return splitItemsByWidth(fields, baseFieldWidth, columnGap, maxRowWidth, isFlexibleCheckboxGroup)
}

function hasConfiguredWidth(field: FlowDeskFilter) {
  const configured = Number(field.width)
  return Number.isFinite(configured) && configured > 0
}

function resolveRows(fieldsByRow: FlowDeskFilter[][], columnGap: number, maxRowWidth: number) {
  const columnWidths: number[] = []
  fieldsByRow.forEach((row) => {
    let columnIndex = 0
    row.forEach((field) => {
      const colspan = normalizedColspan(field)
      const width = Math.min(baseFieldWidth(field), maxRowWidth)
      if (colspan === 1) {
        columnWidths[columnIndex] = Math.max(columnWidths[columnIndex] || 0, width)
      } else if (hasConfiguredWidth(field)) {
        distributeWidth(columnWidths, columnIndex, colspan, Math.max(0, width - columnGap * (colspan - 1)))
      } else {
        for (let offset = 0; offset < colspan; offset += 1) {
          columnWidths[columnIndex + offset] = Math.max(columnWidths[columnIndex + offset] || 0, DEFAULT_FIELD_WIDTH)
        }
      }
      columnIndex += colspan
    })
  })

  return fieldsByRow.map((row) => {
    const hasTrailingCheckboxGroup = row.length > 1 && isFlexibleCheckboxGroup(row[row.length - 1])
    let columnIndex = 0
    const items = row.map((field) => {
      const colspan = normalizedColspan(field)
      const startColumn = columnIndex
      // 同列严格按该列所有行的最大宽度对齐，跨列项按所跨列轨道总宽对齐；
      // 若本行末尾为维度多选框组（报表顶栏），前置日期/应用/指标按紧凑自然宽度排布，
      // 避免日期框被下方 2 列轨道拉宽出大段空白，同时为“维度”腾出更多同行空间。
      const sharedTrackWidth = columnWidths
        .slice(columnIndex, columnIndex + colspan)
        .reduce((total, columnWidth) => total + columnWidth, 0) + columnGap * (colspan - 1)
      const naturalWidth = hasTrailingCheckboxGroup && !isFlexibleCheckboxGroup(field)
        ? compactInlineFieldWidth(field)
        : Math.max(sharedTrackWidth, baseFieldWidth(field))
      const width = Math.min(naturalWidth, maxRowWidth)
      columnIndex += colspan
      return {
        key: field.key,
        field,
        colspan,
        startColumn,
        width
      }
    })
    // 若同行末尾是 checkboxGroup（如“维度”）且导致整行略超 maxRowWidth，
    // 按剩余可用宽度收口，让多选框留在同行内自然排布而不被踢到下一行。
    if (hasTrailingCheckboxGroup) {
      const last = items[items.length - 1]
      const prefixWidth = items
        .slice(0, -1)
        .reduce((total, item) => total + item.width, 0) + columnGap * (items.length - 1)
      const remaining = maxRowWidth - prefixWidth
      if (remaining >= MIN_INLINE_CHECKBOX_GROUP_WIDTH && last.width > remaining) {
        last.width = remaining
      }
    }
    return items
  })
}

function rowWidth(row: FlowDeskSearchLayoutItem[], columnGap: number) {
  return row.reduce((total, item) => total + item.width, 0) + Math.max(0, row.length - 1) * columnGap
}

/**
 * Return the widest naturally-required row before the panel budget is applied.
 *
 * Narrow panels currently constrain themselves to the host width and force large
 * controls to wrap. Search panels intentionally scroll internally, so the visual
 * row budget is max(panel width, natural row width, up to the framework maximum).
 */
export function preferredSearchRowWidth(
  filters: FlowDeskFilter[],
  columnGap = 8,
  maxRowWidth = DEFAULT_MAX_ROW_WIDTH
) {
  const bound = Number.isFinite(maxRowWidth) && maxRowWidth > 0
    ? Math.round(maxRowWidth)
    : DEFAULT_MAX_ROW_WIDTH
  let preferred = 0
  let current = 0
  filters.forEach((field) => {
    const width = Math.min(baseFieldWidth(field), bound)
    current += (current > 0 ? columnGap : 0) + width
    preferred = Math.max(preferred, current)
    if (field.layout?.breakAfter) {
      current = 0
    }
  })
  return Math.min(preferred, bound)
}

function splitGroupByColumnWidths(
  group: FlowDeskFilter[],
  columnWidths: number[],
  columnGap: number,
  maxRowWidth: number
): FlowDeskFilter[][] {
  const rows: FlowDeskFilter[][] = []
  let current: FlowDeskFilter[] = []
  let currentWidth = 0
  let columnIndex = 0

  group.forEach((field) => {
    const colspan = normalizedColspan(field)
    const measureAt = (startCol: number) => {
      const covered = columnWidths
        .slice(startCol, startCol + colspan)
        .reduce((total, w) => total + (w || 0), 0) + columnGap * (colspan - 1)
      return Math.min(Math.max(covered, baseFieldWidth(field)), maxRowWidth)
    }
    const widthAtCurrent = measureAt(columnIndex)
    const remaining = maxRowWidth - currentWidth - (current.length > 0 ? columnGap : 0)
    if (current.length > 0 && widthAtCurrent > remaining) {
      if (isFlexibleCheckboxGroup(field) && remaining >= MIN_INLINE_CHECKBOX_GROUP_WIDTH) {
        current.push(field)
        currentWidth = maxRowWidth
        columnIndex += colspan
        return
      }
      rows.push(current)
      current = [field]
      currentWidth = measureAt(0)
      columnIndex = colspan
      return
    }
    current.push(field)
    currentWidth += (current.length > 1 ? columnGap : 0) + widthAtCurrent
    columnIndex += colspan
  })

  if (current.length > 0) {
    rows.push(current)
  }
  return rows
}

/** Build aligned rows and wrap each explicit row at the shared search-width budget. */
export function buildSearchLayoutRows(
  filters: FlowDeskFilter[],
  columnGap = 8,
  maxRowWidth = DEFAULT_MAX_ROW_WIDTH
): FlowDeskSearchLayoutItem[][] {
  const groupedRows = groupRows(filters)
  const boundedMaxRowWidth = Number.isFinite(maxRowWidth) && maxRowWidth > 0
    ? Math.round(maxRowWidth)
    : DEFAULT_MAX_ROW_WIDTH
  let visualRows = groupedRows.reduce<FlowDeskFilter[][]>((rows, row) => {
    rows.push(...splitFieldsByWidth(row, columnGap, boundedMaxRowWidth))
    return rows
  }, [])

  // Shared tracks can widen a row after its first split. Reflow each explicit group
  // continuously against the widened track widths so wrapped items never form 1-item orphans.
  for (let pass = 0; pass < filters.length; pass += 1) {
    const resolvedRows = resolveRows(visualRows, columnGap, boundedMaxRowWidth)
    if (resolvedRows.every((row) => rowWidth(row, columnGap) <= boundedMaxRowWidth)) {
      return resolvedRows
    }
    const trackWidths: number[] = []
    resolvedRows.forEach((row) => {
      row.forEach((item) => {
        if (item.colspan === 1) {
          trackWidths[item.startColumn] = Math.max(trackWidths[item.startColumn] || 0, item.width)
        }
      })
    })
    const nextVisualRows = groupedRows.reduce<FlowDeskFilter[][]>((rows, group) => {
      rows.push(...splitGroupByColumnWidths(group, trackWidths, columnGap, boundedMaxRowWidth))
      return rows
    }, [])
    const changed = nextVisualRows.length !== visualRows.length
      || nextVisualRows.some((row, idx) => row.length !== (visualRows[idx]?.length || 0))
    if (!changed) {
      visualRows = resolvedRows.reduce<FlowDeskFilter[][]>((rows, row) => {
        const splitRows = splitItemsByWidth(row, (item) => item.width, columnGap, boundedMaxRowWidth)
        rows.push(...splitRows.map((items) => items.map((item) => item.field)))
        return rows
      }, [])
    } else {
      visualRows = nextVisualRows
    }
  }

  return resolveRows(visualRows, columnGap, boundedMaxRowWidth)
}
