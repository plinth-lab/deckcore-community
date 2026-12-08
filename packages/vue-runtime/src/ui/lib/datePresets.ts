/** 本地日历日期快捷范围；按日历日运算以跨越夏令时与月末。 */

/** 日期范围快捷项的稳定标识。 */
export type FdDatePresetKey = 'today' | 'yesterday' | 'last7d' | 'last30d' | 'thisMonth' | 'lastMonth'

/** 可直接用于界面渲染的日期范围快捷项。 */
export interface FdDateRangePreset {
  key: FdDatePresetKey
  label: string
  range: [string, string]
}

const LABELS: Record<FdDatePresetKey, string> = {
  today: '今天',
  yesterday: '昨天',
  last7d: '近7天',
  last30d: '近30天',
  thisMonth: '本月',
  lastMonth: '上月'
}

function formatDate(date: Date, format: 'date' | 'datetime', end: boolean): string {
  const pad = (value: number) => String(value).padStart(2, '0')
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
  return format === 'date' ? day : `${day} ${end ? '23:59:59' : '00:00:00'}`
}

/** 近 N 天含今天，本月截至今天；datetime 包含起止日的完整时间。 */
export function resolveDateRangePreset(
  key: FdDatePresetKey,
  now: Date = new Date(),
  format: 'date' | 'datetime' = 'date'
): [string, string] {
  if (!Number.isFinite(now.getTime())) throw new RangeError('无效的日期')
  const start = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  const end = new Date(start)
  switch (key) {
    case 'today':
      break
    case 'yesterday':
      start.setDate(start.getDate() - 1)
      end.setDate(end.getDate() - 1)
      break
    case 'last7d':
      start.setDate(start.getDate() - 6)
      break
    case 'last30d':
      start.setDate(start.getDate() - 29)
      break
    case 'thisMonth':
      start.setDate(1)
      break
    case 'lastMonth':
      start.setDate(1)
      start.setMonth(start.getMonth() - 1)
      end.setDate(0)
      break
  }
  return [formatDate(start, format, false), formatDate(end, format, true)]
}

/** 按产品约定顺序构建六个默认快捷范围。 */
export function buildDefaultDateRangePresets(
  now: Date = new Date(),
  format: 'date' | 'datetime' = 'date'
): FdDateRangePreset[] {
  return (Object.keys(LABELS) as FdDatePresetKey[]).map((key) => ({
    key,
    label: LABELS[key],
    range: resolveDateRangePreset(key, now, format)
  }))
}
