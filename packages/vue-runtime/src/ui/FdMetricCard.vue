<script setup lang="ts">
/** 展示 KPI 数值、趋势与迷你折线，所有色彩来自 FlowDesk 语义 Token。 */
import { computed } from 'vue'
import { Minus, TrendingDown, TrendingUp } from 'lucide-vue-next'
import { buildSparklineSvgPath } from './lib/sparkline'

defineOptions({ name: 'FdMetricCard' })

const props = withDefaults(defineProps<{
  title: string
  value: string | number
  prefix?: string
  suffix?: string
  subtitle?: string
  delta?: number | string
  deltaLabel?: string
  trend?: 'up' | 'down' | 'flat' | 'auto'
  invertTrendColors?: boolean
  sparkline?: readonly number[]
  tone?: 'primary' | 'success' | 'warning' | 'danger' | 'info'
  clickable?: boolean
  loading?: boolean
}>(), {
  trend: 'auto',
  tone: 'primary',
  clickable: false,
  loading: false
})

const emit = defineEmits<{
  click: [event: MouseEvent]
}>()

const paths = computed(() => buildSparklineSvgPath(props.sparkline ?? [], 120, 36))
const direction = computed(() => {
  if (props.trend !== 'auto') return props.trend
  const number = typeof props.delta === 'number' ? props.delta : Number.parseFloat(props.delta ?? '')
  if (!Number.isFinite(number) || number === 0) return 'flat'
  return number > 0 ? 'up' : 'down'
})
const trendIcon = computed(() => ({ up: TrendingUp, down: TrendingDown, flat: Minus })[direction.value])
const deltaTone = computed(() => {
  if (direction.value === 'flat') return 'info'
  const favorable = (direction.value === 'up') !== props.invertTrendColors
  return favorable ? 'success' : 'danger'
})
const deltaText = computed(() => {
  if (typeof props.delta !== 'number') return props.delta
  return `${props.delta > 0 ? '+' : ''}${props.delta}%`
})

function handleClick(event: MouseEvent) {
  if (props.clickable && !props.loading) emit('click', event)
}

function handleKeyboard(event: KeyboardEvent) {
  if (!props.clickable || props.loading) return
  event.preventDefault()
  const target = event.currentTarget as HTMLElement
  target.click()
}
</script>

<template>
  <article
    class="fd-ui-metric-card"
    :class="{ 'is-clickable': clickable, 'is-loading': loading }"
    :style="{ '--metric-tone': `var(--fd-${tone})` }"
    :role="clickable ? 'button' : undefined"
    :tabindex="clickable && !loading ? 0 : undefined"
    :aria-busy="loading"
    :aria-disabled="clickable && loading ? true : undefined"
    @click="handleClick"
    @keydown.enter="handleKeyboard"
    @keydown.space="handleKeyboard"
  >
    <header class="metric-heading">
      <span class="metric-title">{{ title }}</span>
      <span v-if="$slots.icon" class="metric-icon">
        <slot name="icon" />
      </span>
      <slot name="extra" />
    </header>
    <div class="metric-main">
      <div>
        <div class="metric-value" :class="{ 'metric-skeleton': loading }">
          <span v-if="prefix" class="metric-unit">{{ prefix }}</span>
          <span>{{ loading ? '—' : value }}</span>
          <span v-if="suffix" class="metric-unit">{{ suffix }}</span>
        </div>
        <p v-if="subtitle" class="metric-subtitle">{{ subtitle }}</p>
      </div>
      <svg
        v-if="paths.linePath && !loading"
        viewBox="0 0 120 36"
        class="metric-sparkline"
        role="img"
        :aria-label="`${title}趋势`"
      >
        <path :d="paths.areaPath" fill="currentColor" opacity="0.12" />
        <path
          :d="paths.linePath"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          vector-effect="non-scaling-stroke"
        />
      </svg>
    </div>
    <footer v-if="delta !== undefined || $slots.footer" class="metric-footer">
      <span
        v-if="delta !== undefined && !loading"
        class="metric-delta"
        :data-trend="direction"
        :style="{ color: `var(--fd-${deltaTone}-text)`, background: `var(--fd-${deltaTone}-soft)` }"
      >
        <component :is="trendIcon" :size="13" aria-hidden="true" />
        {{ deltaText }}
      </span>
      <span v-if="deltaLabel" class="metric-subtitle">{{ deltaLabel }}</span>
      <slot name="footer" />
    </footer>
  </article>
</template>

<style scoped>
.fd-ui-metric-card {
  padding: 18px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-lg);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font-family: var(--fd-font-sans, sans-serif);
}

.is-clickable {
  cursor: pointer;
  transition: border-color 150ms, box-shadow 150ms;
}

.is-clickable:hover,
.is-clickable:focus-visible {
  border-color: var(--metric-tone);
  outline: none;
  box-shadow: var(--fd-focus-ring);
}

.is-loading {
  cursor: default;
}

.metric-heading,
.metric-main,
.metric-footer {
  display: flex;
  align-items: center;
  gap: 8px;
}

.metric-heading {
  margin-bottom: 12px;
}

.metric-title {
  flex: 1;
  font-size: 13px;
  color: var(--fd-text-secondary);
}

.metric-icon,
.metric-sparkline {
  color: var(--metric-tone);
}

.metric-main {
  justify-content: space-between;
}

.metric-value {
  display: flex;
  align-items: baseline;
  gap: 4px;
  font-size: 28px;
  font-weight: 650;
  letter-spacing: -0.6px;
  font-variant-numeric: tabular-nums;
}

.metric-unit,
.metric-subtitle {
  margin: 0;
  color: var(--fd-text-muted);
  font-size: 12px;
  font-weight: normal;
}

.metric-sparkline {
  width: 120px;
  height: 36px;
  flex-shrink: 0;
  overflow: visible;
}

.metric-footer {
  margin-top: 14px;
  flex-wrap: wrap;
}

.metric-delta {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px 6px;
  border-radius: var(--fd-radius-sm);
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.metric-skeleton {
  opacity: 0.4;
}
</style>
