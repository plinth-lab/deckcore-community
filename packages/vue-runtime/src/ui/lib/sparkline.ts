/** KPI 卡片的有限坐标 sparkline 与趋势计算，不依赖业务服务。 */

function normalizePercent(value: number, min: number, max: number): number {
  // 先缩放再相减，避免两个有限极值的差溢出到 Infinity。
  const scale = Math.max(Math.abs(min), Math.abs(max), 1)
  const ratio = (value / scale - min / scale) / (max / scale - min / scale)
  return Math.min(100, Math.max(0, ratio * 100))
}

/** 生成折线和闭合面积路径；无效值被过滤，平坦序列位于中线。 */
export function buildSparklineSvgPath(points: readonly number[], width = 80, height = 24) {
  const values = points.filter(Number.isFinite)
  if (!values.length) return { linePath: '', areaPath: '', min: 0, max: 0 }
  const safeWidth = Number.isFinite(width) && width > 0 ? width : 80
  const safeHeight = Number.isFinite(height) && height > 0 ? height : 24
  const min = values.reduce((lowest, value) => Math.min(lowest, value), Infinity)
  const max = values.reduce((highest, value) => Math.max(highest, value), -Infinity)
  const format = (value: number) => Number(value.toFixed(3)).toString()
  const coordinates = values.map((value, index) => {
    const x = values.length === 1 ? safeWidth / 2 : index * safeWidth / (values.length - 1)
    const y = min === max ? safeHeight / 2 : safeHeight * (1 - normalizePercent(value, min, max) / 100)
    return `${format(x)},${format(y)}`
  })
  const linePath = coordinates.map((point, index) => `${index ? 'L' : 'M'}${point}`).join(' ')
  const firstX = coordinates[0].split(',')[0]
  const lastX = coordinates[coordinates.length - 1].split(',')[0]
  const areaPath = `${linePath} L${lastX},${format(safeHeight)} L${firstX},${format(safeHeight)} Z`
  return { linePath, areaPath, min, max }
}

/** 相对前值的百分比变化；零基数用 ±100% 表示从零开始的变化。 */
export function computeTrendDelta(current: number, previous: number): {
  deltaPercent: number
  direction: 'up' | 'down' | 'flat'
} {
  if (!Number.isFinite(current) || !Number.isFinite(previous) || current === previous) {
    return { deltaPercent: 0, direction: 'flat' }
  }
  const direction = current > previous ? 'up' : 'down'
  const scale = Math.max(Math.abs(current), Math.abs(previous), 1)
  const difference = current - previous
  const deltaPercent = previous === 0
    ? (current > 0 ? 100 : -100)
    : Number.isFinite(difference)
      ? difference / Math.abs(previous) * 100
      : ((current / scale - previous / scale) / (Math.abs(previous) / scale)) * 100
  return { deltaPercent, direction }
}
