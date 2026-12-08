<script setup lang="ts">
/** 日期选择器：保留单日期行为，按需增加完整日范围、范围高亮与快捷项。 */
import { computed, shallowRef, useAttrs, watch, type CSSProperties } from 'vue'
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui'
import { Calendar, ChevronLeft, ChevronRight, X } from 'lucide-vue-next'
import { cn } from './lib/utils'
import { useFdOverlayLayer } from './lib/overlayLayer'
import { buildDefaultDateRangePresets, type FdDatePresetKey } from './lib/datePresets'

defineOptions({
  name: 'FdDatePicker',
  inheritAttrs: false
})

const props = withDefaults(defineProps<{
  modelValue?: string | number | Date | [string, string] | null
  type?: 'date' | 'datetime' | 'week' | 'month' | 'year' | 'daterange' | 'datetimerange'
  range?: boolean
  /** Displays range quick shortcuts even on paired single-date pickers and emits `select-range`. */
  rangeShortcuts?: boolean
  showShortcuts?: boolean
  shortcuts?: readonly FdDatePresetKey[]
  format?: string
  valueFormat?: string
  placeholder?: string
  clearable?: boolean
  disabled?: boolean
  readonly?: boolean
  editable?: boolean
  showWeekNumber?: boolean
  hideIcon?: boolean
  defaultValue?: Date
  size?: 'sm' | 'md'
  id?: string
  name?: string
  to?: string | HTMLElement
}>(), {
  type: 'date',
  showShortcuts: undefined,
  shortcuts: () => ['today', 'yesterday', 'last7d', 'last30d', 'thisMonth', 'lastMonth'],
  placeholder: '选择日期',
  clearable: true,
  disabled: false,
  readonly: false,
  editable: true,
  showWeekNumber: false,
  hideIcon: false,
  size: 'md'
})

const emit = defineEmits<{
  'update:modelValue': [value: string | [string, string]]
  change: [value: string | [string, string]]
  'select-range': [range: [string, string]]
  'visible-change': [visible: boolean]
  blur: [event: FocusEvent]
}>()

const attrs = useAttrs()
const { portalTarget, zIndex } = useFdOverlayLayer('popover', () => props.to)

const open = shallowRef(false)
const isRange = computed(() => props.range || props.type === 'daterange' || props.type === 'datetimerange')
const isDatetime = computed(() => props.type === 'datetime' || props.type === 'datetimerange')
const shortcutsEnabled = computed(() => props.showShortcuts ?? isRange.value)
const showRangeSidebar = computed(() => (isRange.value || props.rangeShortcuts === true) && shortcutsEnabled.value)
const pendingStart = shallowRef<Date | null>(null)
const rangePresets = computed(() => buildDefaultDateRangePresets(new Date(), isDatetime.value ? 'datetime' : 'date')
  .filter((preset) => props.shortcuts.includes(preset.key)))
const singlePresets = [
  { label: '今天', days: 0 },
  { label: '昨天', days: 1 },
  { label: '7天前', days: 7 },
  { label: '30天前', days: 30 }
]

const pad2 = (n: number) => String(n).padStart(2, '0')

function parseByPattern(str: string, pattern: string): Date | null {
  const tokens: string[] = []
  const regexSrc = pattern.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/YYYY|MM|DD|HH|mm|ss/g, (tok) => {
    tokens.push(tok)
    return tok === 'YYYY' ? '(\\d{4})' : '(\\d{1,2})'
  })
  const m = str.match(new RegExp(`^${regexSrc}$`))
  if (!m) return null
  const parts: Record<string, number> = {
    YYYY: (props.defaultValue || new Date()).getFullYear(),
    MM: 1,
    DD: 1,
    HH: 0,
    mm: 0,
    ss: 0
  }
  tokens.forEach((tok, idx) => {
    parts[tok] = Number(m[idx + 1])
  })
  const d = new Date(parts.YYYY, parts.MM - 1, parts.DD, parts.HH, parts.mm, parts.ss)
  return Number.isNaN(d.getTime()) ? null : d
}

function isoWeekInfo(date: Date): { year: number; week: number } {
  const tmp = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
  const dayNum = tmp.getUTCDay() || 7
  tmp.setUTCDate(tmp.getUTCDate() + 4 - dayNum)
  const yearStart = new Date(Date.UTC(tmp.getUTCFullYear(), 0, 1))
  const week = Math.ceil((((tmp.getTime() - yearStart.getTime()) / 86400000) + 1) / 7)
  return { year: tmp.getUTCFullYear(), week }
}

function mondayOfIsoWeek(year: number, week: number): Date {
  const jan4 = new Date(year, 0, 4)
  const day = jan4.getDay() || 7
  const jan4Monday = new Date(year, 0, 4 - (day - 1))
  return new Date(jan4Monday.getFullYear(), jan4Monday.getMonth(), jan4Monday.getDate() + (week - 1) * 7)
}

function startOfWeekMonday(date: Date): Date {
  const mondayOffset = (date.getDay() + 6) % 7
  return new Date(date.getFullYear(), date.getMonth(), date.getDate() - mondayOffset)
}

function parseDateValue(raw: unknown, preferredPattern?: string): Date | null {
  if (raw === null || raw === undefined || raw === '') return null
  if (raw instanceof Date) return Number.isNaN(raw.getTime()) ? null : raw
  if (typeof raw === 'number' && Number.isFinite(raw)) {
    const d = new Date(raw)
    return Number.isNaN(d.getTime()) ? null : d
  }
  const str = String(raw).trim()
  if (!str) return null
  if (/^\d{10}$/.test(str) || /^\d{13}$/.test(str)) {
    const ts = Number(str.length === 10 ? `${str}000` : str)
    const d = new Date(ts)
    return Number.isNaN(d.getTime()) ? null : d
  }
  const isoWeekMatch = str.match(/^(\d{4})[- ]?(?:[Ww]|第\s*)?(\d{1,2})\s*周?$/)
  if (isoWeekMatch && (/[Ww周第]/.test(str) || props.type === 'week')) {
    const weekNum = Number(isoWeekMatch[2])
    if (weekNum >= 1 && weekNum <= 53) {
      return mondayOfIsoWeek(Number(isoWeekMatch[1]), weekNum)
    }
  }
  if (preferredPattern && preferredPattern !== 'x' && preferredPattern !== 'X') {
    const byPreferred = parseByPattern(str, preferredPattern)
    if (byPreferred) return byPreferred
  }
  if (props.valueFormat && props.valueFormat !== preferredPattern && props.valueFormat !== 'x' && props.valueFormat !== 'X') {
    const byValueFmt = parseByPattern(str, props.valueFormat)
    if (byValueFmt) return byValueFmt
  }
  const m = str.match(/^(\d{4})-(\d{1,2})(?:-(\d{1,2}))?(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/)
  if (m) {
    const year = Number(m[1])
    const month = Number(m[2]) - 1
    const day = m[3] ? Number(m[3]) : 1
    const hh = m[4] ? Number(m[4]) : 0
    const mm = m[5] ? Number(m[5]) : 0
    const ss = m[6] ? Number(m[6]) : 0
    const d = new Date(year, month, day, hh, mm, ss)
    return Number.isNaN(d.getTime()) ? null : d
  }
  const parsed = new Date(str)
  return Number.isNaN(parsed.getTime()) ? null : parsed
}

function formatByPattern(date: Date, pattern: string): string {
  if (pattern === 'x') return String(date.getTime())
  if (pattern === 'X') return String(Math.floor(date.getTime() / 1000))
  const yyyy = String(date.getFullYear())
  const MM = pad2(date.getMonth() + 1)
  const DD = pad2(date.getDate())
  const HH = pad2(date.getHours())
  const mm = pad2(date.getMinutes())
  const ss = pad2(date.getSeconds())
  const iso = isoWeekInfo(date)
  return pattern
    .replace(/gggg|GGGG/g, String(iso.year))
    .replace(/ww|WW/g, pad2(iso.week))
    .replace(/YYYY/g, yyyy)
    .replace(/MM/g, MM)
    .replace(/DD/g, DD)
    .replace(/HH/g, HH)
    .replace(/mm/g, mm)
    .replace(/ss/g, ss)
}

const effectiveValueFormat = computed(() => {
  if (props.valueFormat) return props.valueFormat
  if (isDatetime.value) return 'YYYY-MM-DD HH:mm:ss'
  if (props.type === 'month') return 'YYYY-MM'
  if (props.type === 'year') return 'YYYY'
  return 'YYYY-MM-DD'
})

const effectiveDisplayFormat = computed(() => props.format || effectiveValueFormat.value)

const parsedRange = computed(() => Array.isArray(props.modelValue)
  ? props.modelValue.map((value) => parseDateValue(value))
  : [null, null])
const parsedModel = computed(() => isRange.value ? parsedRange.value[0] : parseDateValue(props.modelValue))
const viewYear = shallowRef((parsedModel.value || props.defaultValue || new Date()).getFullYear())
const viewMonth = shallowRef((parsedModel.value || props.defaultValue || new Date()).getMonth())
const timeHour = shallowRef(parsedModel.value ? parsedModel.value.getHours() : 0)
const timeMinute = shallowRef(parsedModel.value ? parsedModel.value.getMinutes() : 0)
const timeSecond = shallowRef(parsedModel.value ? parsedModel.value.getSeconds() : 0)

const inputDraft = shallowRef('')
const draftDirty = shallowRef(false)

function syncDraftFromModel() {
  draftDirty.value = false
  if (isRange.value) {
    const [start, end] = parsedRange.value
    inputDraft.value = start && end
      ? `${formatByPattern(start, effectiveDisplayFormat.value)} ~ ${formatByPattern(end, effectiveDisplayFormat.value)}`
      : ''
    if (start) {
      viewYear.value = start.getFullYear()
      viewMonth.value = start.getMonth()
    }
    pendingStart.value = null
    return
  }
  if (parsedModel.value) {
    inputDraft.value = formatByPattern(parsedModel.value, effectiveDisplayFormat.value)
    viewYear.value = parsedModel.value.getFullYear()
    viewMonth.value = parsedModel.value.getMonth()
    timeHour.value = parsedModel.value.getHours()
    timeMinute.value = parsedModel.value.getMinutes()
    timeSecond.value = parsedModel.value.getSeconds()
  } else {
    inputDraft.value = typeof props.modelValue === 'string' ? props.modelValue : ''
  }
}

watch(() => [props.modelValue, props.format, props.valueFormat, props.type, props.range], syncDraftFromModel, { immediate: true })

const WEEK_LABELS = ['一', '二', '三', '四', '五', '六', '日']
const MONTH_LABELS = ['1月', '2月', '3月', '4月', '5月', '6月', '7月', '8月', '9月', '10月', '11月', '12月']

function isoWeekNumber(date: Date): number {
  return isoWeekInfo(date).week
}

interface CalendarCell {
  date: Date
  day: number
  inMonth: boolean
  isToday: boolean
  isSelected: boolean
  inRange: boolean
  weekNumber: number
}

const calendarWeeks = computed<CalendarCell[][]>(() => {
  const year = viewYear.value
  const month = viewMonth.value
  const firstDay = new Date(year, month, 1)
  const mondayOffset = (firstDay.getDay() + 6) % 7
  const start = new Date(year, month, 1 - mondayOffset)
  const today = new Date()
  const sel = pendingStart.value || parsedModel.value

  const weeks: CalendarCell[][] = []
  for (let w = 0; w < 6; w++) {
    const row: CalendarCell[] = []
    for (let d = 0; d < 7; d++) {
      const cellDate = new Date(start.getFullYear(), start.getMonth(), start.getDate() + w * 7 + d)
      const isSameDay = Boolean(
        sel
        && sel.getFullYear() === cellDate.getFullYear()
        && sel.getMonth() === cellDate.getMonth()
        && sel.getDate() === cellDate.getDate()
      )
      const selIso = props.type === 'week' && sel ? isoWeekInfo(sel) : null
      const cellIso = props.type === 'week' ? isoWeekInfo(cellDate) : null
      const isSameWeek = Boolean(
        selIso && cellIso
        && selIso.week === cellIso.week
        && selIso.year === cellIso.year
      )
      const [rangeStart, rangeEnd] = parsedRange.value
      const isRangeEnd = isRange.value && !pendingStart.value && rangeEnd
        && formatByPattern(cellDate, 'YYYY-MM-DD') === formatByPattern(rangeEnd, 'YYYY-MM-DD')
      const between = isRange.value && !pendingStart.value && rangeStart && rangeEnd
        && cellDate.getTime() >= new Date(rangeStart.getFullYear(), rangeStart.getMonth(), rangeStart.getDate()).getTime()
        && cellDate.getTime() <= rangeEnd.getTime()
      row.push({
        date: cellDate,
        day: cellDate.getDate(),
        inMonth: cellDate.getMonth() === month,
        isToday:
          today.getFullYear() === cellDate.getFullYear()
          && today.getMonth() === cellDate.getMonth()
          && today.getDate() === cellDate.getDate(),
        isSelected: isSameDay || isSameWeek || Boolean(isRangeEnd),
        inRange: Boolean(between),
        weekNumber: isoWeekNumber(cellDate)
      })
    }
    weeks.push(row)
  }
  return weeks
})

function commitDate(date: Date, closePopover = true) {
  const finalDate = props.type === 'datetime'
    ? new Date(date.getFullYear(), date.getMonth(), date.getDate(), timeHour.value, timeMinute.value, timeSecond.value)
    : date
  const formatted = formatByPattern(finalDate, effectiveValueFormat.value)
  emit('update:modelValue', formatted)
  emit('change', formatted)
  if (closePopover) {
    handleOpenChange(false)
  }
}

function selectDay(cell: CalendarCell) {
  if (isRange.value) {
    if (!pendingStart.value) {
      pendingStart.value = cell.date
      inputDraft.value = `${formatByPattern(cell.date, effectiveDisplayFormat.value)} ~ …`
    } else {
      commitRange(pendingStart.value, cell.date)
    }
    return
  }
  let target = cell.date
  if (props.type === 'week') {
    target = startOfWeekMonday(target)
  }
  commitDate(target, props.type !== 'datetime')
}

function selectMonth(monthIndex: number) {
  viewMonth.value = monthIndex
  commitDate(new Date(viewYear.value, monthIndex, 1), true)
}

function stepMonth(delta: number) {
  const next = new Date(viewYear.value, viewMonth.value + delta, 1)
  viewYear.value = next.getFullYear()
  viewMonth.value = next.getMonth()
}

function handleOpenChange(next: boolean) {
  if ((props.disabled || props.readonly) && next) return
  open.value = next
  if (!next && pendingStart.value) syncDraftFromModel()
  emit('visible-change', next)
}

function handleManualBlur(event: FocusEvent) {
  if (!draftDirty.value) {
    emit('blur', event)
    return
  }
  draftDirty.value = false
  const raw = inputDraft.value.trim()
  if (isRange.value) {
    if (!raw && props.clearable) handleClear()
    else {
      const parts = raw.split(/\s*~\s*/)
      const start = parts.length === 2 ? parseDateValue(parts[0], effectiveDisplayFormat.value) : null
      const end = parts.length === 2 ? parseDateValue(parts[1], effectiveDisplayFormat.value) : null
      if (start && end) commitRange(start, end, false, false)
      else syncDraftFromModel()
    }
    emit('blur', event)
    return
  }
  if (!raw) {
    if (props.clearable && props.modelValue) {
      emit('update:modelValue', '')
      emit('change', '')
    }
  } else {
    const parsed = parseDateValue(raw, effectiveDisplayFormat.value)
    if (parsed) {
      const formatted = formatByPattern(parsed, effectiveValueFormat.value)
      if (formatted !== props.modelValue) {
        emit('update:modelValue', formatted)
        emit('change', formatted)
      }
    } else {
      emit('update:modelValue', raw)
      emit('change', raw)
    }
  }
  emit('blur', event)
}

function handleClear() {
  if (props.disabled || props.readonly) return
  inputDraft.value = ''
  pendingStart.value = null
  const empty: string | [string, string] = isRange.value ? ['', ''] : ''
  emit('update:modelValue', empty)
  emit('change', empty)
}

/** 排序起止日；日历和快捷范围覆盖完整日，手动输入保留明确的时间。 */
function commitRange(first: Date, second: Date, closePopover = true, fullDay = true) {
  if (props.disabled || props.readonly) return
  const ordered = first <= second ? [new Date(first), new Date(second)] : [new Date(second), new Date(first)]
  if (isDatetime.value && fullDay) {
    ordered[0].setHours(0, 0, 0, 0)
    ordered[1].setHours(23, 59, 59, 0)
  }
  const range: [string, string] = [
    formatByPattern(ordered[0], effectiveValueFormat.value),
    formatByPattern(ordered[1], effectiveValueFormat.value)
  ]
  inputDraft.value = `${formatByPattern(ordered[0], effectiveDisplayFormat.value)} ~ ${formatByPattern(ordered[1], effectiveDisplayFormat.value)}`
  pendingStart.value = null
  emit('update:modelValue', range)
  emit('change', range)
  if (closePopover) handleOpenChange(false)
}

function selectRangePreset(range: [string, string]) {
  const start = parseDateValue(range[0])
  const end = parseDateValue(range[1])
  if (!start || !end) {
    return
  }
  if (!isRange.value && props.rangeShortcuts) {
    const ordered = start <= end ? [new Date(start), new Date(end)] : [new Date(end), new Date(start)]
    if (isDatetime.value) {
      ordered[0].setHours(0, 0, 0, 0)
      ordered[1].setHours(23, 59, 59, 0)
    }
    emit('select-range', [
      formatByPattern(ordered[0], effectiveValueFormat.value),
      formatByPattern(ordered[1], effectiveValueFormat.value)
    ])
    handleOpenChange(false)
    return
  }
  commitRange(start, end)
}

function selectSinglePreset(days: number) {
  const date = new Date()
  date.setDate(date.getDate() - days)
  commitDate(date, true)
}

function selectToday() {
  const now = new Date()
  if (isRange.value) {
    commitRange(now, now)
  } else if (props.type === 'week') {
    commitDate(startOfWeekMonday(now), true)
  } else if (props.type === 'month') {
    commitDate(new Date(now.getFullYear(), now.getMonth(), 1), true)
  } else {
    commitDate(now, true)
  }
}

function handleEnter(event: KeyboardEvent) {
  handleManualBlur(event as unknown as FocusEvent)
  handleOpenChange(false)
}

function clearAndClose() {
  handleClear()
  handleOpenChange(false)
}

const shellClass = computed(() =>
  cn(
    'fd-ui-datepicker box-border inline-flex items-center gap-1.5 w-full min-w-0',
    'bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] font-sans',
    'border border-solid transition-all duration-150',
    open.value
      ? 'border-[var(--fd-primary)] shadow-[var(--fd-focus-ring)]'
      : 'border-[var(--fd-border-default)] hover:border-[var(--fd-border-strong)] focus-within:border-[var(--fd-primary)] focus-within:shadow-[var(--fd-focus-ring)]',
    props.size === 'sm'
      ? 'h-[var(--fd-control-height-sm)] px-2 text-[length:var(--fd-font-size-xs)] rounded-[var(--fd-radius-md)]'
      : props.hideIcon
        ? 'h-[var(--fd-control-height)] px-2 text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]'
        : 'h-[var(--fd-control-height)] px-2.5 text-[length:var(--fd-font-size-sm)] rounded-[var(--fd-radius-md)]',
    props.disabled ? 'opacity-60 cursor-not-allowed bg-[var(--fd-bg-subtle)]' : '',
    attrs.class as string | undefined
  )
)

const passthroughAttrs = computed(() => {
  const { class: _class, style: _style, ...rest } = attrs
  return rest
})
</script>

<template>
  <PopoverRoot :open="open" @update:open="handleOpenChange">
    <PopoverTrigger as-child>
      <div :class="shellClass" :style="(attrs.style as CSSProperties | undefined)">
        <Calendar
          v-if="!hideIcon"
          :size="13"
          class="shrink-0 text-[var(--fd-text-muted)]"
          aria-hidden="true"
        />
        <input
          :id="id"
          :name="name"
          v-model="inputDraft"
          type="text"
          :placeholder="placeholder"
          :disabled="disabled"
          :readonly="readonly || !editable"
          class="w-full min-w-0 flex-1 border-0 bg-transparent text-[length:inherit] text-[var(--fd-text-secondary)] placeholder:text-[var(--fd-text-placeholder)] outline-none"
          v-bind="passthroughAttrs"
          @input="draftDirty = true"
          @blur="handleManualBlur"
          @keydown.enter.prevent="handleEnter"
        />
        <button
          v-if="clearable && inputDraft && !disabled && !readonly"
          type="button"
          aria-label="清空日期"
          class="inline-flex shrink-0 items-center justify-center border-0 bg-transparent p-0.5 rounded-full text-[var(--fd-text-muted)] hover:bg-[var(--fd-bg-subtle)] hover:text-[var(--fd-text-primary)] cursor-pointer"
          @click.stop="handleClear"
        >
          <X :size="12" aria-hidden="true" />
        </button>
      </div>
    </PopoverTrigger>

    <PopoverPortal :to="portalTarget">
      <PopoverContent
        side="bottom"
        align="start"
        :side-offset="4"
        :collision-padding="8"
        class="fd-ui-datepicker-content box-border w-[256px] p-2.5 rounded-[var(--fd-radius-md)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] border border-solid border-[var(--fd-border-default)] shadow-[var(--fd-shadow-md)]"
        :style="{
          zIndex,
          ...(showRangeSidebar ? { width: '380px', paddingLeft: '116px', position: 'relative' } : {})
        }"
      >
        <aside v-if="showRangeSidebar" class="fd-date-range-shortcuts" aria-label="快捷日期范围">
          <button
            v-for="preset in rangePresets"
            :key="preset.key"
            type="button"
            :data-preset="preset.key"
            @click="selectRangePreset(preset.range)"
          >
            {{ preset.label }}
          </button>
        </aside>
        <div v-else-if="shortcutsEnabled" class="fd-date-single-shortcuts">
          <button
            v-for="preset in singlePresets"
            :key="preset.days"
            type="button"
            @click="selectSinglePreset(preset.days)"
          >
            {{ preset.label }}
          </button>
        </div>
        <div class="flex items-center justify-between mb-2">
          <button
            type="button"
            aria-label="上一年"
            class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border-0 bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] cursor-pointer"
            @click="viewYear -= 1"
          >
            «
          </button>
          <button
            v-if="type !== 'month' && type !== 'year'"
            type="button"
            aria-label="上一月"
            class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border-0 bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] cursor-pointer"
            @click="stepMonth(-1)"
          >
            <ChevronLeft :size="14" />
          </button>
          <span class="text-[length:var(--fd-font-size-xs)] font-semibold">
            {{ type === 'month' || type === 'year' ? `${viewYear} 年` : `${viewYear} 年 ${viewMonth + 1} 月` }}
          </span>
          <button
            v-if="type !== 'month' && type !== 'year'"
            type="button"
            aria-label="下一月"
            class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border-0 bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] cursor-pointer"
            @click="stepMonth(1)"
          >
            <ChevronRight :size="14" />
          </button>
          <button
            type="button"
            aria-label="下一年"
            class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border-0 bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] cursor-pointer"
            @click="viewYear += 1"
          >
            »
          </button>
        </div>

        <div v-if="type === 'month'" class="grid grid-cols-3 gap-1.5">
          <button
            v-for="(label, idx) in MONTH_LABELS"
            :key="label"
            type="button"
            class="h-8 rounded-[var(--fd-radius-xs)] border-0 text-[length:var(--fd-font-size-xs)] cursor-pointer"
            :class="parsedModel && parsedModel.getFullYear() === viewYear && parsedModel.getMonth() === idx
              ? 'bg-[var(--fd-primary)] text-white font-medium'
              : 'bg-transparent text-[var(--fd-text-primary)] hover:bg-[var(--fd-bg-subtle)]'"
            @click="selectMonth(idx)"
          >
            {{ label }}
          </button>
        </div>

        <template v-else>
          <div
            class="grid gap-0.5 text-center text-[11px] text-[var(--fd-text-muted)] mb-1"
            :style="{ gridTemplateColumns: showWeekNumber ? '24px repeat(7, 1fr)' : 'repeat(7, 1fr)' }"
          >
            <span v-if="showWeekNumber">周</span>
            <span v-for="w in WEEK_LABELS" :key="w">{{ w }}</span>
          </div>
          <div class="flex flex-col gap-0.5">
            <div
              v-for="(week, wi) in calendarWeeks"
              :key="wi"
              class="grid gap-0.5 items-center"
              :class="type === 'week' ? (week[0].isSelected ? 'fd-date-week-row is-selected' : 'fd-date-week-row') : ''"
              :style="{ gridTemplateColumns: showWeekNumber ? '24px repeat(7, 1fr)' : 'repeat(7, 1fr)' }"
            >
              <button
                v-if="showWeekNumber && type === 'week'"
                type="button"
                class="h-7 border-0 bg-transparent text-center text-[10px] font-medium cursor-pointer"
                :class="week[0].isSelected ? 'text-white' : 'text-[var(--fd-text-muted)]'"
                :title="`选择第 ${week[0].weekNumber} 周`"
                @click="selectDay(week[0])"
              >
                {{ week[0].weekNumber }}
              </button>
              <span v-else-if="showWeekNumber" class="text-center text-[10px] text-[var(--fd-text-muted)]">
                {{ week[0].weekNumber }}
              </span>
              <button
                v-for="(cell, di) in week"
                :key="di"
                type="button"
                class="h-7 rounded-[var(--fd-radius-xs)] border-0 text-[12px] cursor-pointer transition-colors"
                :class="[
                  type === 'week'
                    ? (cell.isSelected
                        ? 'bg-transparent text-white font-semibold'
                        : cell.isToday
                          ? 'bg-transparent text-[var(--fd-primary)] font-semibold'
                          : cell.inMonth
                            ? 'bg-transparent text-[var(--fd-text-primary)]'
                            : 'bg-transparent text-[var(--fd-text-muted)] opacity-55')
                    : cell.isSelected
                      ? 'bg-[var(--fd-primary)] text-white font-semibold'
                      : cell.inRange
                        ? 'bg-[var(--fd-primary-soft)] text-[var(--fd-primary)]'
                        : cell.isToday
                          ? 'bg-[var(--fd-primary-soft)] text-[var(--fd-primary)] font-semibold'
                          : cell.inMonth
                            ? 'bg-transparent text-[var(--fd-text-primary)] hover:bg-[var(--fd-bg-subtle)]'
                            : 'bg-transparent text-[var(--fd-text-muted)] opacity-55 hover:bg-[var(--fd-bg-subtle)]'
                ]"
                :aria-selected="isRange || type === 'week' ? cell.isSelected || cell.inRange : undefined"
                @click="selectDay(cell)"
              >
                {{ cell.day }}
              </button>
            </div>
          </div>

          <div
            v-if="type === 'datetime'"
            class="flex items-center justify-between gap-1 mt-2 pt-2 border-0 border-t border-solid border-[var(--fd-border-subtle)]"
          >
            <div class="inline-flex items-center gap-1 text-[12px]">
              <input
                v-model.number="timeHour"
                type="number"
                min="0"
                max="23"
                class="w-10 h-6 px-1 text-center rounded border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)]"
              />
              <span>:</span>
              <input
                v-model.number="timeMinute"
                type="number"
                min="0"
                max="59"
                class="w-10 h-6 px-1 text-center rounded border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)]"
              />
              <span>:</span>
              <input
                v-model.number="timeSecond"
                type="number"
                min="0"
                max="59"
                class="w-10 h-6 px-1 text-center rounded border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)]"
              />
            </div>
            <button
              type="button"
              class="h-6 px-2 rounded-[var(--fd-radius-xs)] border-0 bg-[var(--fd-primary)] text-white text-[11px] font-medium cursor-pointer"
              @click="commitDate(parsedModel || new Date(), true)"
            >
              确定
            </button>
          </div>
        </template>

        <div class="flex items-center justify-between mt-2 pt-1.5 border-0 border-t border-solid border-[var(--fd-border-subtle)]">
          <button
            type="button"
            class="border-0 bg-transparent text-[11px] text-[var(--fd-primary)] hover:underline cursor-pointer"
            @click="selectToday"
          >
            {{ type === 'week' ? '本周' : type === 'month' ? '本月' : '今天' }}
          </button>
          <button
            v-if="clearable"
            type="button"
            class="border-0 bg-transparent text-[11px] text-[var(--fd-text-muted)] hover:text-[var(--fd-text-primary)] cursor-pointer"
            @click="clearAndClose"
          >
            清空
          </button>
        </div>
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>

<style scoped>
.fd-date-range-shortcuts {
  position: absolute;
  inset: 10px auto 10px 10px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 94px;
  padding-right: 8px;
  border-right: 1px solid var(--fd-border-subtle);
}

.fd-date-range-shortcuts button,
.fd-date-single-shortcuts button {
  padding: 6px 8px;
  border: 0;
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-subtle);
  color: var(--fd-text-secondary);
  font-size: 12px;
  text-align: left;
  cursor: pointer;
}

.fd-date-range-shortcuts button:hover,
.fd-date-single-shortcuts button:hover {
  background: var(--fd-primary-soft);
  color: var(--fd-primary);
}

.fd-date-single-shortcuts {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin-bottom: 8px;
}

.fd-date-week-row {
  border-radius: var(--fd-radius-sm, 6px);
  transition: background-color 0.14s ease;
}

.fd-date-week-row:hover {
  background: var(--fd-primary-soft);
}

.fd-date-week-row.is-selected {
  background: var(--fd-primary);
}
</style>
