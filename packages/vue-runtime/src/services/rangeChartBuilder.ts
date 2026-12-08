export interface RangeChartMatrix {
  headers: string[]
  rowLabels: string[]
  cells: string[][]
}

export interface RangeChartSeries {
  name: string
  values: Array<number | null>
  isPercent: boolean
}

export interface RangeChartDataset {
  categories: string[]
  series: RangeChartSeries[]
  hasNumericData: boolean
}

/**
 * 解析单行单元格文本为数值（支持千分位、货币前缀与百分号）。
 */
export function parseRangeChartValue(raw: string): { value: number | null; isPercent: boolean } {
  const firstLine = String(raw ?? '').split('\n')[0]?.trim() || ''
  if (!firstLine || firstLine === '-') {
    return { value: null, isPercent: false }
  }
  const isPercent = firstLine.endsWith('%')
  let candidate = isPercent ? firstLine.slice(0, -1).trim() : firstLine
  if (candidate.startsWith('$') || candidate.startsWith('¥')) {
    candidate = candidate.slice(1).trim()
  }
  const normalized = candidate.replace(/,/g, '')
  if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(normalized)) {
    return { value: null, isPercent: false }
  }
  const num = Number(normalized)
  return Number.isFinite(num) ? { value: num, isPercent } : { value: null, isPercent: false }
}

/** 对重复标签自动追加序号，避免 ECharts 将多行相同日期合并成同一个图例项。 */
function makeUniqueLabels(labels: string[]): string[] {
  const counts = new Map<string, number>()
  labels.forEach((label) => {
    counts.set(label, (counts.get(label) || 0) + 1)
  })
  const seen = new Map<string, number>()
  return labels.map((label) => {
    if ((counts.get(label) || 0) <= 1) return label
    const idx = (seen.get(label) || 0) + 1
    seen.set(label, idx)
    return `${label} (#${idx})`
  })
}

/**
 * 若某列单元格包含多行数值（如 CTR 含 3 行、1日收入含 6 行），自动展开为多个独立子列。
 */
function expandMultilineColumns(matrix: RangeChartMatrix): RangeChartMatrix {
  const rowCount = matrix.cells.length
  const colCount = matrix.headers.length
  const expandedHeaders: string[] = []
  const expandedCells: string[][] = Array.from({ length: rowCount }, () => [])

  for (let c = 0; c < colCount; c += 1) {
    const header = matrix.headers[c] || `列 ${c + 1}`
    let maxLines = 1
    const splitCol = matrix.cells.map((row) => {
      const lines = String(row[c] ?? '').split('\n').map((s) => s.trim())
      if (lines.length > maxLines) maxLines = lines.length
      return lines
    })
    if (maxLines <= 1) {
      expandedHeaders.push(header)
      for (let r = 0; r < rowCount; r += 1) {
        expandedCells[r].push(splitCol[r][0] ?? '')
      }
    } else {
      for (let lineIdx = 0; lineIdx < maxLines; lineIdx += 1) {
        expandedHeaders.push(`${header} · 第${lineIdx + 1}行`)
        for (let r = 0; r < rowCount; r += 1) {
          expandedCells[r].push(splitCol[r][lineIdx] ?? '')
        }
      }
    }
  }

  return {
    headers: expandedHeaders,
    rowLabels: matrix.rowLabels,
    cells: expandedCells
  }
}

interface SortableCategoryKey {
  kind: 'date' | 'number'
  value: number
  tieBreaker: number
}

/**
 * 解析日期或数值类横轴标签为可比较排序键，确保图表默认按左到右从小到大排列
 * （即使列表为了浏览方便按日期倒序展示）。
 */
function parseSortableCategoryKey(label: string, index: number): SortableCategoryKey | null {
  const cleaned = String(label || '')
    .replace(/\s*\(#\d+\)$/, '')
    .trim()
  if (!cleaned) {
    return null
  }
  const isoDate = cleaned.match(/^(\d{4})[-/](\d{1,2})(?:[-/](\d{1,2}))?(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/)
  if (isoDate) {
    const year = Number(isoDate[1])
    const month = Number(isoDate[2])
    const day = Number(isoDate[3] || 1)
    const hour = Number(isoDate[4] || 0)
    const minute = Number(isoDate[5] || 0)
    const second = Number(isoDate[6] || 0)
    const ts = Date.UTC(year, month - 1, day, hour, minute, second)
    if (Number.isFinite(ts)) {
      return { kind: 'date', value: ts, tieBreaker: index }
    }
  }
  const compactDate = cleaned.match(/^(\d{4})(\d{2})(\d{2})$/)
  if (compactDate) {
    const ts = Date.UTC(Number(compactDate[1]), Number(compactDate[2]) - 1, Number(compactDate[3]))
    if (Number.isFinite(ts)) {
      return { kind: 'date', value: ts, tieBreaker: index }
    }
  }
  const monthDay = cleaned.match(/^(\d{1,2})[-/](\d{1,2})$/)
  if (monthDay) {
    const month = Number(monthDay[1])
    const day = Number(monthDay[2])
    if (month >= 1 && month <= 12 && day >= 1 && day <= 31) {
      return { kind: 'date', value: month * 100 + day, tieBreaker: index }
    }
  }
  const numericOrDay = cleaned.match(/^(?:[Dd]|第)?([+-]?(?:\d+(?:\.\d+)?))(?:\s*(?:日|天|月|周|时).*)?$/)
  if (numericOrDay) {
    const num = Number(numericOrDay[1])
    if (Number.isFinite(num)) {
      return { kind: 'number', value: num, tieBreaker: index }
    }
  }
  return null
}

function isSummaryCategoryLabel(label: string): boolean {
  const cleaned = String(label || '').replace(/\s*\(#\d+\)$/, '').trim()
  return cleaned === '总计行' || cleaned === '总计' || cleaned === '合计'
}

function sortDatasetCategories(
  categories: string[],
  series: RangeChartSeries[],
  sortOrder: 'asc' | 'desc' | 'original'
): { categories: string[]; series: RangeChartSeries[] } {
  if (sortOrder === 'original' || categories.length <= 1) {
    return { categories, series }
  }
  const summaryIndices: number[] = []
  const regularEntries: Array<{ idx: number; key: SortableCategoryKey | null }> = []
  categories.forEach((label, idx) => {
    if (isSummaryCategoryLabel(label)) {
      summaryIndices.push(idx)
    } else {
      regularEntries.push({ idx, key: parseSortableCategoryKey(label, idx) })
    }
  })
  const firstKind = regularEntries[0]?.key?.kind
  if (
    !firstKind
    || regularEntries.length <= 1
    || !regularEntries.every((entry) => entry.key !== null && entry.key.kind === firstKind)
  ) {
    return { categories, series }
  }
  const sortedRegularIndices = regularEntries
    .sort((a, b) => {
      const aVal = a.key!.value
      const bVal = b.key!.value
      const diff = sortOrder === 'desc' ? bVal - aVal : aVal - bVal
      return diff !== 0 ? diff : a.key!.tieBreaker - b.key!.tieBreaker
    })
    .map((entry) => entry.idx)

  const order = [...summaryIndices, ...sortedRegularIndices]
  return {
    categories: order.map((idx) => categories[idx]),
    series: series.map((s) => ({
      ...s,
      values: order.map((idx) => s.values[idx] ?? null)
    }))
  }
}

/**
 * 将表格矩形选区转换为可直接渲染 ECharts 的类目与多系列数据集。
 *
 * 规则：
 * - 自动将多行单元格按子行展开为多列（相当于选了多列指标）；
 * - 若首列超过一半为非数值文本，则自动将首列作为横轴类目，其余含数值的列（含百分比列）作为系列；
 * - 否则使用行标签作为横轴类目，所有含数值的列作为系列；
 * - 日期/数值类横轴默认按从小到大（左→右）升序排列，与列表倒序浏览互不干扰；
 * - 支持 `transpose`（按列对比：各指标作横轴、各行作图例）。
 */
export function buildRangeChartDataset(
  rawMatrix: RangeChartMatrix,
  options: { transpose?: boolean; sortOrder?: 'asc' | 'desc' | 'original' } = {}
): RangeChartDataset {
  const matrix = expandMultilineColumns(rawMatrix)
  const rowCount = matrix.cells.length
  const colCount = matrix.headers.length
  if (rowCount === 0 || colCount === 0) {
    return { categories: [], series: [], hasNumericData: false }
  }

  const parsedGrid = matrix.cells.map((row) => row.map((cell) => parseRangeChartValue(cell)))

  let useFirstColAsCategory = false
  if (colCount >= 2) {
    let firstColNonNumeric = 0
    for (let r = 0; r < rowCount; r += 1) {
      if (parsedGrid[r][0]?.value === null && String(matrix.cells[r][0] || '').trim() !== '') {
        firstColNonNumeric += 1
      }
    }
    useFirstColAsCategory = firstColNonNumeric >= Math.ceil(rowCount / 2)
  }

  const startCol = useFirstColAsCategory ? 1 : 0
  const baseCategories = makeUniqueLabels(Array.from({ length: rowCount }, (_, r) => {
    const firstColText = useFirstColAsCategory
      ? String(matrix.cells[r][0] || '').split('\n')[0].trim()
      : ''
    const rowLabelText = String(matrix.rowLabels[r] || '').trim()
    const rawLabel = firstColText && firstColText !== '-' ? firstColText : rowLabelText
    return rawLabel || `第 ${r + 1} 行`
  }))

  const baseSeries: RangeChartSeries[] = []
  for (let c = startCol; c < colCount; c += 1) {
    let numericCount = 0
    let percentCount = 0
    const values: Array<number | null> = []
    for (let r = 0; r < rowCount; r += 1) {
      const cell = parsedGrid[r][c] || { value: null, isPercent: false }
      values.push(cell.value)
      if (cell.value !== null) {
        numericCount += 1
        if (cell.isPercent) percentCount += 1
      }
    }
    if (numericCount > 0) {
      baseSeries.push({
        name: matrix.headers[c] || `列 ${c + 1}`,
        values,
        isPercent: percentCount >= Math.ceil(numericCount / 2)
      })
    }
  }

  if (baseSeries.length === 0) {
    return { categories: baseCategories, series: [], hasNumericData: false }
  }

  const sortOrder = options.sortOrder ?? 'asc'

  if (!options.transpose) {
    const sorted = sortDatasetCategories(baseCategories, baseSeries, sortOrder)
    return {
      categories: sorted.categories,
      series: sorted.series,
      hasNumericData: true
    }
  }

  // 按列对比（转置）：各指标名成为横轴，每一行成为一组对比柱/折线
  const transposedCategories = baseSeries.map((s) => s.name)
  const transposedSeries: RangeChartSeries[] = baseCategories.map((rowLabel, rIdx) => {
    const vals = baseSeries.map((s) => s.values[rIdx] ?? null)
    const allPercent = baseSeries.every((s) => s.isPercent)
    return {
      name: rowLabel,
      values: vals,
      isPercent: allPercent
    }
  })
  const sortedTransposed = sortDatasetCategories(transposedCategories, transposedSeries, sortOrder)

  return {
    categories: sortedTransposed.categories,
    series: sortedTransposed.series,
    hasNumericData: true
  }
}
