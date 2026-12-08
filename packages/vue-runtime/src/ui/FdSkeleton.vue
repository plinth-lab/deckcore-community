<script setup lang="ts">
/** Theme-aware loading placeholders with bounded table geometry and reduced-motion support. */
import { computed } from 'vue'

defineOptions({ name: 'FdSkeleton' })

const {
  variant = 'text',
  rows = 3,
  columns = 4,
  width,
  height,
  animated = true
} = defineProps<{
  variant?: 'text' | 'rect' | 'circle' | 'card' | 'table'
  rows?: number
  columns?: number
  width?: string
  height?: string
  animated?: boolean
}>()

// Loading UI must remain cheap even when its dimensions originate in remote metadata.
const rowCount = computed(() => boundedCount(rows, 3, 50))
const columnCount = computed(() => boundedCount(columns, 4, 20))
const rootStyle = computed(() => ({
  width: width ?? (variant === 'circle' ? height ?? '2.5rem' : undefined),
  height: height ?? (variant === 'circle' ? width ?? '2.5rem' : undefined)
}))

function boundedCount(value: number, fallback: number, max: number): number {
  return Number.isFinite(value) ? Math.max(1, Math.min(max, Math.floor(value))) : fallback
}
</script>

<template>
  <div
    role="status"
    aria-busy="true"
    aria-label="正在加载"
    :data-variant="variant"
    :style="rootStyle"
    class="fd-ui-skeleton"
    :class="{ 'fd-ui-skeleton--animated': animated }"
  >
    <template v-if="variant === 'text'">
      <div
        v-for="row in rowCount"
        :key="row"
        class="fd-ui-skeleton__shape fd-ui-skeleton__text"
        :style="{ width: row === rowCount && rowCount > 1 ? '65%' : '100%' }"
      />
    </template>
    <div v-else-if="variant === 'card'" class="fd-ui-skeleton__card">
      <div class="fd-ui-skeleton__shape fd-ui-skeleton__cover" />
      <div class="fd-ui-skeleton__body">
        <div
          v-for="row in rowCount"
          :key="row"
          class="fd-ui-skeleton__shape fd-ui-skeleton__text"
          :style="{ width: row === 1 ? '60%' : '100%' }"
        />
      </div>
    </div>
    <div v-else-if="variant === 'table'" class="fd-ui-skeleton__table">
      <div
        v-for="row in rowCount"
        :key="row"
        class="fd-ui-skeleton__row"
        :style="{ gridTemplateColumns: `repeat(${columnCount}, minmax(0, 1fr))` }"
      >
        <div
          v-for="column in columnCount"
          :key="column"
          class="fd-ui-skeleton__shape fd-ui-skeleton__cell"
        />
      </div>
    </div>
    <div
      v-else
      class="fd-ui-skeleton__shape"
      :style="{ minHeight: height ? '0' : undefined }"
      :class="variant === 'circle' ? 'fd-ui-skeleton__circle' : 'fd-ui-skeleton__rect'"
    />
  </div>
</template>

<style scoped>
.fd-ui-skeleton {
  width: 100%;
}

.fd-ui-skeleton__shape {
  position: relative;
  overflow: hidden;
  background: var(--fd-bg-subtle);
  border-radius: var(--fd-radius-sm);
}

.fd-ui-skeleton--animated .fd-ui-skeleton__shape::after {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(90deg, transparent, var(--fd-border-subtle), transparent);
  transform: translateX(-100%);
  animation: fd-skeleton-shimmer 1.6s ease-in-out infinite;
}

.fd-ui-skeleton__text {
  height: 0.875rem;
  margin-bottom: 0.625rem;
}

.fd-ui-skeleton__text:last-child {
  margin-bottom: 0;
}

.fd-ui-skeleton__rect {
  height: 100%;
  min-height: 6rem;
}

.fd-ui-skeleton__circle {
  width: 100%;
  height: 100%;
  min-height: 2.5rem;
  aspect-ratio: 1;
  border-radius: 50%;
}

.fd-ui-skeleton__card {
  overflow: hidden;
  border: 1px solid var(--fd-border-subtle);
  border-radius: var(--fd-radius-lg);
}

.fd-ui-skeleton__cover {
  height: 8rem;
  border-radius: 0;
}

.fd-ui-skeleton__body {
  padding: 1rem;
}

.fd-ui-skeleton__row {
  display: grid;
  gap: 1rem;
  padding: 0.875rem;
  border-bottom: 1px solid var(--fd-border-subtle);
}

.fd-ui-skeleton__row:last-child {
  border-bottom: 0;
}

.fd-ui-skeleton__cell {
  height: 0.875rem;
}

@keyframes fd-skeleton-shimmer {
  to {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .fd-ui-skeleton--animated .fd-ui-skeleton__shape::after {
    animation: none;
  }
}
</style>
