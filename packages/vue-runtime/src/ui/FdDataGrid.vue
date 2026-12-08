<script setup lang="ts">
/** High-density virtualized data grid with sticky pinned left/right columns and custom cell renderers. */
import { computed, defineComponent, h, nextTick, ref, watch, type CSSProperties, type VNodeChild } from 'vue'
import { useVirtualizer } from '@tanstack/vue-virtual'
import FdSpinner from './FdSpinner.vue'

defineOptions({ name: 'FdDataGrid' })

/** Public column contract accepted by `FdDataGrid` and exposed from `@flowdesk/ui`. */
export interface FdDataGridColumn {
  key: string
  dataKey?: string
  title?: string
  width: number
  fixed?: 'left' | 'right' | boolean
  align?: 'left' | 'center' | 'right'
  headerClass?: string
  class?: string
  headerCellRenderer?: (params: { column: FdDataGridColumn; columnIndex: number }) => VNodeChild
  cellRenderer?: (params: { rowData: Record<string, unknown>; rowIndex: number; column: FdDataGridColumn; columnIndex: number; cellData: unknown }) => VNodeChild
  [key: string]: unknown
}

const RenderNode = defineComponent({
  name: 'FdDataGridRenderNode',
  props: {
    render: { type: Function, required: true }
  },
  setup(props) {
    return () => (props.render as () => VNodeChild)()
  }
})

const props = withDefaults(defineProps<{
  columns: FdDataGridColumn[]
  data: Array<Record<string, unknown>>
  fixedData?: Array<Record<string, unknown>>
  rowKey?: string | ((row: Record<string, unknown>, index: number) => string | number)
  rowHeight?: number
  headerHeight?: number
  estimatedRowHeight?: number
  loading?: boolean
  rowClass?: (params: { rowData: Record<string, unknown>; rowIndex: number }) => string
  rowEventHandlers?: Record<string, (params: { rowData: Record<string, unknown>; rowIndex: number; event: Event }) => void>
  emptyText?: string
}>(), {
  rowKey: 'id',
  rowHeight: 36,
  headerHeight: 36,
  loading: false,
  emptyText: '暂无数据'
})

const emit = defineEmits<{
  scroll: [payload: { scrollLeft: number; scrollTop: number; target: HTMLElement }]
}>()

const scrollRef = ref<HTMLElement | null>(null)

const columnLayouts = computed(() => {
  const cols = props.columns || []
  const leftOffsets = new Array<number>(cols.length).fill(0)
  const rightOffsets = new Array<number>(cols.length).fill(0)
  let accLeft = 0
  let lastLeftIdx = -1
  for (let i = 0; i < cols.length; i++) {
    const f = cols[i].fixed
    if (f === 'left' || f === true) {
      leftOffsets[i] = accLeft
      accLeft += Math.max(40, Number(cols[i].width || 120))
      lastLeftIdx = i
    }
  }
  let accRight = 0
  let firstRightIdx = -1
  for (let i = cols.length - 1; i >= 0; i--) {
    if (cols[i].fixed === 'right') {
      rightOffsets[i] = accRight
      accRight += Math.max(40, Number(cols[i].width || 120))
      firstRightIdx = i
    }
  }
  const totalWidth = cols.reduce((sum, c) => sum + Math.max(40, Number(c.width || 120)), 0)
  return { cols, leftOffsets, rightOffsets, lastLeftIdx, firstRightIdx, totalWidth }
})

function cellPinStyle(index: number, isHeader: boolean): CSSProperties {
  const { cols, leftOffsets, rightOffsets } = columnLayouts.value
  const col = cols[index]
  const w = Math.max(40, Number(col.width || 120))
  const style: CSSProperties = {
    width: `${w}px`,
    minWidth: `${w}px`,
    maxWidth: `${w}px`,
    textAlign: col.align || 'left'
  }
  if (col.fixed === 'left' || col.fixed === true) {
    style.position = 'sticky'
    style.left = `${leftOffsets[index]}px`
    style.zIndex = isHeader ? 4 : 2
  } else if (col.fixed === 'right') {
    style.position = 'sticky'
    style.right = `${rightOffsets[index]}px`
    style.zIndex = isHeader ? 4 : 2
  }
  return style
}

function cellPinClasses(index: number): Record<string, boolean> {
  const { cols, lastLeftIdx, firstRightIdx } = columnLayouts.value
  const col = cols[index]
  const isLeft = col.fixed === 'left' || col.fixed === true
  const isRight = col.fixed === 'right'
  return {
    'fd-dg__cell--fixed-left': isLeft,
    'fd-dg__cell--fixed-left-last': isLeft && index === lastLeftIdx,
    'fd-dg__cell--fixed-right': isRight,
    'fd-dg__cell--fixed-right-first': isRight && index === firstRightIdx
  }
}

const useDynamicRowHeight = computed(() => Boolean(props.estimatedRowHeight && props.estimatedRowHeight > 0))
const baseRowHeight = computed(() => Math.max(24, Number(props.estimatedRowHeight || props.rowHeight || 36)))

const virtualizer = useVirtualizer(
  computed(() => ({
    count: props.data.length,
    getScrollElement: () => scrollRef.value,
    estimateSize: () => baseRowHeight.value,
    overscan: 10
  }))
)

const virtualItems = computed(() => virtualizer.value.getVirtualItems())
const totalBodyHeight = computed(() => virtualizer.value.getTotalSize())

function resolveRowKey(row: Record<string, unknown>, index: number): string | number {
  if (typeof props.rowKey === 'function') return props.rowKey(row, index)
  const val = row?.[props.rowKey]
  return val !== undefined && val !== null && val !== '' ? String(val) : index
}

function onScroll(event: Event) {
  const target = event.target as HTMLElement | null
  if (!target) return
  emit('scroll', {
    scrollLeft: target.scrollLeft,
    scrollTop: target.scrollTop,
    target
  })
}

function invokeRowEvent(name: string, rowData: Record<string, unknown>, rowIndex: number, event: Event) {
  const handler = props.rowEventHandlers?.[name]
  if (typeof handler === 'function') {
    handler({ rowData, rowIndex, event })
  }
}

watch(() => [props.data.length, props.rowHeight, props.estimatedRowHeight, columnLayouts.value.totalWidth], () => {
  void nextTick(() => virtualizer.value.measure())
})

defineExpose({
  scrollTo: (opts: { scrollTop?: number; scrollLeft?: number }) => {
    const el = scrollRef.value
    if (!el) return
    if (typeof opts.scrollTop === 'number') el.scrollTop = opts.scrollTop
    if (typeof opts.scrollLeft === 'number') el.scrollLeft = opts.scrollLeft
  },
  scrollToTop: (top: number) => {
    if (scrollRef.value) scrollRef.value.scrollTop = top
  },
  scrollToRow: (index: number) => {
    virtualizer.value.scrollToIndex(index, { align: 'auto' })
  },
  getScrollElement: () => scrollRef.value
})
</script>

<template>
  <div class="fd-dg" :class="{ 'is-loading': loading }">
    <div
      ref="scrollRef"
      class="fd-dg__scroll"
      @scroll.passive="onScroll"
    >
      <div
        class="fd-dg__canvas"
        :style="{ width: `${columnLayouts.totalWidth}px` }"
      >
        <!-- Sticky Header -->
        <div
          class="fd-dg__header"
          role="row"
          :style="{ height: `${headerHeight}px` }"
        >
          <div
            v-for="(col, colIdx) in columnLayouts.cols"
            :key="col.key"
            role="columnheader"
            :aria-label="col.title || col.key"
            class="fd-dg__header-cell"
            :class="[col.headerClass, cellPinClasses(colIdx)]"
            :style="cellPinStyle(colIdx, true)"
          >
            <RenderNode
              v-if="col.headerCellRenderer"
              :render="() => col.headerCellRenderer!({ column: col, columnIndex: colIdx })"
            />
            <span v-else class="truncate">{{ col.title ?? col.key }}</span>
          </div>
        </div>

        <!-- Optional Sticky Fixed Summary Rows -->
        <div
          v-if="fixedData && fixedData.length > 0"
          class="fd-dg__fixed-rows"
          :style="{ top: `${headerHeight}px` }"
        >
          <div
            v-for="(fRow, fIdx) in fixedData"
            :key="`fixed:${resolveRowKey(fRow, fIdx)}`"
            role="row"
            class="fd-dg__row fd-dg__row--fixed"
            :class="rowClass ? rowClass({ rowData: fRow, rowIndex: fIdx }) : ''"
            :style="{ minHeight: `${baseRowHeight}px` }"
          >
            <div
              v-for="(col, colIdx) in columnLayouts.cols"
              :key="col.key"
              role="gridcell"
              class="fd-dg__cell"
              :class="[col.class, cellPinClasses(colIdx)]"
              :style="cellPinStyle(colIdx, false)"
            >
              <RenderNode
                v-if="col.cellRenderer"
                :render="() => col.cellRenderer!({
                  rowData: fRow,
                  rowIndex: fIdx,
                  column: col,
                  columnIndex: colIdx,
                  cellData: fRow[col.dataKey || col.key]
                })"
              />
              <span v-else class="truncate">{{ fRow[col.dataKey || col.key] ?? '' }}</span>
            </div>
          </div>
        </div>

        <!-- Virtualized Rows -->
        <div
          v-if="data.length > 0"
          class="fd-dg__body"
          :style="{ height: `${totalBodyHeight}px` }"
        >
          <div
            v-for="vItem in virtualItems"
            :key="resolveRowKey(data[vItem.index], vItem.index)"
            :ref="useDynamicRowHeight ? (el) => { if (el) virtualizer.measureElement(el as HTMLElement) } : undefined"
            :data-index="vItem.index"
            role="row"
            class="fd-dg__row"
            :class="[
              vItem.index % 2 === 1 ? 'fd-dg__row--striped' : '',
              rowClass ? rowClass({ rowData: data[vItem.index], rowIndex: vItem.index }) : ''
            ]"
            :style="{
              position: 'absolute',
              top: 0,
              left: 0,
              width: '100%',
              minHeight: `${baseRowHeight}px`,
              height: useDynamicRowHeight ? undefined : `${vItem.size}px`,
              transform: `translateY(${vItem.start}px)`
            }"
            @click="invokeRowEvent('onClick', data[vItem.index], vItem.index, $event)"
            @dblclick="invokeRowEvent('onDblclick', data[vItem.index], vItem.index, $event)"
            @contextmenu="invokeRowEvent('onContextmenu', data[vItem.index], vItem.index, $event)"
          >
            <div
              v-for="(col, colIdx) in columnLayouts.cols"
              :key="col.key"
              role="gridcell"
              class="fd-dg__cell"
              :class="[col.class, cellPinClasses(colIdx)]"
              :style="cellPinStyle(colIdx, false)"
            >
              <RenderNode
                v-if="col.cellRenderer"
                :render="() => col.cellRenderer!({
                  rowData: data[vItem.index],
                  rowIndex: vItem.index,
                  column: col,
                  columnIndex: colIdx,
                  cellData: data[vItem.index][col.dataKey || col.key]
                })"
              />
              <span v-else class="truncate">{{ data[vItem.index][col.dataKey || col.key] ?? '' }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Empty state: spans full visible scroll width cleanly even on narrow tables -->
      <div
        v-if="!data.length && !(fixedData && fixedData.length)"
        class="fd-dg__empty"
      >
        <slot name="empty">
          <span>{{ emptyText }}</span>
        </slot>
      </div>
    </div>

    <div
      v-if="loading"
      class="fd-dg__loading-mask"
      role="status"
      aria-live="polite"
    >
      <div class="fd-dg__loading-pill">
        <FdSpinner size="lg" class="text-[var(--fd-primary)]" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.fd-dg {
  position: relative;
  display: flex;
  flex-direction: column;
  width: 100%;
  height: 100%;
  min-height: 0;
  overflow: hidden;
  background: var(--fd-surface-card, var(--fd-bg-surface, #ffffff));
  color: var(--fd-table-text, var(--fd-text-secondary, #555e6d));
  font-size: var(--fd-table-font-size, 13px);
}

.fd-dg__scroll {
  flex: 1 1 auto;
  min-height: 0;
  overflow: auto;
  overflow: overlay;
  position: relative;
}

.fd-dg__canvas {
  position: relative;
}

.fd-dg__header {
  position: sticky;
  top: 0;
  z-index: 5;
  display: flex;
  align-items: stretch;
  background: var(--fd-surface-table-header, var(--fd-table-header-bg, var(--fd-bg-subtle, #f7f9fc)));
  border-bottom: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e2e8f0));
}

.fd-dg__header-cell {
  position: relative;
  box-sizing: border-box;
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  padding: 1px 5px;
  font-weight: 600;
  color: var(--fd-table-header-text, var(--fd-text-secondary, #475569));
  background: transparent;
  border-right: 1px solid var(--fd-border-subtle, #eef2f6);
  overflow: visible;
  user-select: none;
}

.fd-dg__header-cell.fd-dg__cell--fixed-left,
.fd-dg__header-cell.fd-dg__cell--fixed-right {
  background: var(--fd-surface-table-header, var(--fd-table-header-bg, var(--fd-bg-subtle, #f7f9fc)));
}

.fd-dg__body {
  position: relative;
  width: 100%;
}

.fd-dg__fixed-rows {
  position: sticky;
  z-index: 4;
  background: var(--fd-table-header-bg, var(--fd-bg-subtle, #f8fafc));
  border-bottom: 1px solid var(--fd-border-default, #cbd5e1);
}

.fd-dg__row--fixed {
  background: var(--fd-table-header-bg, var(--fd-bg-subtle, #f8fafc));
  font-weight: 600;
}

.fd-dg__row {
  display: flex;
  align-items: stretch;
  border-bottom: 1px solid var(--fd-border-subtle, #edf1f5);
  background: var(--fd-surface-table-row, var(--fd-bg-surface, #ffffff));
  box-sizing: border-box;
}

.fd-dg__row--striped {
  background: var(--fd-surface-table-stripe, var(--fd-table-stripe-bg, var(--fd-bg-subtle, #fafbfc)));
}

.fd-dg__row:hover,
.fd-dg__row:hover .fd-dg__cell {
  background: var(--fd-table-hover-bg, var(--fd-primary-soft, #f0f9f8));
}

.fd-dg__cell {
  box-sizing: border-box;
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  padding: 0 5px;
  background: inherit;
  border-right: 1px solid var(--fd-border-subtle, #f1f5f9);
  overflow: hidden;
  min-width: 0;
}

.fd-dg__cell.fd-dg__cell--fixed-left,
.fd-dg__cell.fd-dg__cell--fixed-right {
  background: var(--fd-surface-table-fixed, var(--fd-bg-surface, #ffffff));
  z-index: 3;
}

.fd-dg__row--striped .fd-dg__cell.fd-dg__cell--fixed-left,
.fd-dg__row--striped .fd-dg__cell.fd-dg__cell--fixed-right {
  background: color-mix(
    in srgb,
    var(--fd-surface-table-stripe, var(--fd-bg-subtle, #fafbfc)) 96%,
    var(--fd-surface-table-fixed, var(--fd-bg-surface, #ffffff))
  );
}

/* 悬浮某行时，左右冻结列必须保持 100% 不透明纯色混合，防止横向滚动经过的普通列数据从底层透出 */
.fd-dg__row:hover .fd-dg__cell.fd-dg__cell--fixed-left,
.fd-dg__row:hover .fd-dg__cell.fd-dg__cell--fixed-right {
  background: color-mix(
    in srgb,
    var(--fd-primary, #0b8579) 10%,
    var(--fd-surface-table-fixed, var(--fd-bg-surface, #ffffff))
  );
}

.fd-dg__row--fixed .fd-dg__cell.fd-dg__cell--fixed-left,
.fd-dg__row--fixed .fd-dg__cell.fd-dg__cell--fixed-right,
.fd-dg__row--fixed:hover .fd-dg__cell.fd-dg__cell--fixed-left,
.fd-dg__row--fixed:hover .fd-dg__cell.fd-dg__cell--fixed-right {
  background: var(--fd-table-header-bg, var(--fd-bg-subtle, #f8fafc));
}

.fd-dg__cell--fixed-left-last {
  box-shadow: 4px 0 8px -4px rgba(15, 23, 42, 0.14);
}

.fd-dg__cell--fixed-right-first {
  box-shadow: -4px 0 8px -4px rgba(15, 23, 42, 0.14);
}

.fd-dg__empty {
  position: sticky;
  left: 0;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 160px;
  padding: 24px;
  box-sizing: border-box;
  color: var(--fd-text-muted, #94a3b8);
}

.fd-dg__loading-mask {
  position: absolute;
  inset: 0;
  z-index: 10;
  display: flex;
  align-items: center;
  justify-content: center;
  background: color-mix(in srgb, var(--fd-bg-surface, #ffffff) 46%, transparent);
  pointer-events: none;
}

.fd-dg__loading-pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 50px;
  height: 50px;
  border-radius: 14px;
  background: color-mix(in srgb, var(--fd-bg-elevated, #ffffff) 94%, transparent);
  border: 1px solid var(--fd-border-subtle, #ebeef5);
  box-shadow: var(--fd-shadow-md, 0 8px 24px rgba(15, 23, 42, 0.10));
  transform: translateZ(0);
}
</style>
