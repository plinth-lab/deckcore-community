/**
 * Own temporary per-column data bars and heatmaps for a table instance.
 * Bounds are derived lazily from enabled columns, excluding report summary rows;
 * cell styles use semantic theme colors and never change the underlying values.
 */
import { computed, shallowRef, type CSSProperties } from 'vue'
import { computeDataBarPercent } from '../services/gridCommercialKit'
import { rawCellValue } from '../services/tableCellFormat'
import { parseNumericCell } from './useTableRangeSelection'

/** Mutually exclusive visual treatments for a numeric column. */
export type TableColumnVisualMode = 'none' | 'dataBar' | 'heatmap'

/** Reactive row accessor; callers keep ownership of sorting and pagination. */
export interface UseTableColumnVisualsOptions {
  rows: () => ReadonlyArray<Record<string, unknown>>
}

/** Public actions keep temporary visual state scoped to a single table instance. */
export interface TableColumnVisuals {
  /** Select a treatment, or disable it when selected again. */
  toggleColumnVisual: (colKey: string, mode: TableColumnVisualMode) => void
  /** Read the selected treatment for a column. */
  getColumnVisualMode: (colKey: string) => TableColumnVisualMode
  /** Remove every temporary column treatment. */
  clearAllVisuals: () => void
  /** Return whether the currently loaded non-summary rows contain at least one numeric value for the column. */
  hasNumericValues: (colKey: string) => boolean
  /** Return an empty style for summaries, invalid values and disabled columns. */
  getCellVisualStyle: (colKey: string, rawValue: unknown, isSummaryRow?: boolean) => CSSProperties
}

interface NumericBounds {
  min: number
  max: number
}

/** Reject non-scalar and non-finite values instead of coercing blanks or booleans to zero. */
function numericValue(raw: unknown): number | null {
  if (typeof raw === 'number') return Number.isFinite(raw) ? raw : null
  if (typeof raw !== 'string') return null
  return parseNumericCell(raw)
}

function percentage(value: number): string {
  return String(Number(value.toFixed(4)))
}

/** Blend through amber continuously, keeping the final tint translucent in both themes. */
function heatmapColor(percent: number): string {
  const lowerHalf = percent <= 50
  const from = lowerHalf ? '--fd-success' : '--fd-warning'
  const to = lowerHalf ? '--fd-warning' : '--fd-danger'
  const weight = lowerHalf ? percent * 2 : (percent - 50) * 2
  const color = `color-mix(in srgb, var(${from}) ${percentage(100 - weight)}%, var(${to}))`
  return `color-mix(in srgb, ${color} 18%, transparent)`
}

/**
 * Provide column visual toggles and reactive cell styles for the currently loaded rows.
 * Selecting the current mode again disables it; selecting another mode replaces it.
 */
export function useTableColumnVisuals(options: UseTableColumnVisualsOptions): TableColumnVisuals {
  // Replace the map atomically so reads stay reactive without proxying table row data.
  const modes = shallowRef<ReadonlyMap<string, TableColumnVisualMode>>(new Map())

  const columnBounds = computed(() => {
    const result = new Map<string, NumericBounds>()
    const keys = Array.from(modes.value.keys())
    if (!keys.length) return result

    // Compute each enabled range once per data change, never once per rendered cell.
    for (const row of options.rows()) {
      if (row.__fd_report_row_id === '__sum') continue
      for (const key of keys) {
        const value = numericValue(rawCellValue(row, key))
        if (value === null) continue
        const bounds = result.get(key)
        if (bounds) {
          bounds.min = Math.min(bounds.min, value)
          bounds.max = Math.max(bounds.max, value)
        } else {
          result.set(key, { min: value, max: value })
        }
      }
    }
    return result
  })

  /** Return the current treatment, including for keys such as `constructor` or `__proto__`. */
  function getColumnVisualMode(colKey: string): TableColumnVisualMode {
    return modes.value.get(colKey) ?? 'none'
  }

  /** Toggle one mode off or replace the existing treatment for a column. */
  function toggleColumnVisual(colKey: string, mode: TableColumnVisualMode): void {
    if (!colKey) return
    const next = new Map(modes.value)
    if (mode === 'none' || next.get(colKey) === mode) {
      next.delete(colKey)
    } else {
      next.set(colKey, mode)
    }
    modes.value = next
  }

  /** Reset temporary treatments, for example when switching the table's subject. */
  function clearAllVisuals(): void {
    modes.value = new Map()
  }

  /**
   * Build a background for one raw cell; summaries and invalid values stay unstyled.
   * Flat columns use the shared kit's empty-bar policy and a neutral amber heatmap.
   */
  function getCellVisualStyle(
    colKey: string,
    rawValue: unknown,
    isSummaryRow = false
  ): CSSProperties {
    const mode = getColumnVisualMode(colKey)
    if (isSummaryRow || mode === 'none') return {}
    const value = numericValue(rawValue)
    if (value === null) return {}
    const bounds = columnBounds.value.get(colKey)
    if (!bounds) return {}

    const percent = computeDataBarPercent(value, bounds.min, bounds.max)
    if (mode === 'dataBar') {
      const stop = percentage(percent)
      const tint = 'color-mix(in srgb, var(--fd-primary) 16%, transparent)'
      // Background images preserve hover/selection background colors on the host cell.
      return {
        backgroundImage: `linear-gradient(to right, ${tint} 0%, ${tint} ${stop}%, transparent ${stop}%, transparent 100%)`
      }
    }

    const heatPercent = bounds.min === bounds.max ? 50 : percent
    // Use an image here too: the grid's selection background remains independently visible.
    const color = heatmapColor(heatPercent)
    return {
      backgroundImage: `linear-gradient(to right, ${color}, ${color})`
    }
  }

  /** Check whether a column has at least one parseable numeric value in current data rows (bounded sample). */
  function hasNumericValues(colKey: string): boolean {
    if (!colKey) return false
    const rows = options.rows()
    const limit = Math.min(rows.length, 200)
    for (let i = 0; i < limit; i += 1) {
      const row = rows[i]
      if (!row || row.__fd_report_row_id === '__sum') continue
      if (numericValue(rawCellValue(row, colKey)) !== null) return true
    }
    return false
  }

  return {
    toggleColumnVisual,
    getColumnVisualMode,
    clearAllVisuals,
    hasNumericValues,
    getCellVisualStyle
  }
}
