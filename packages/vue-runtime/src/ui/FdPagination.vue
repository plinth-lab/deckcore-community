<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import FdSelect from './FdSelect.vue'

defineOptions({ name: 'FdPagination' })

const props = withDefaults(defineProps<{
  currentPage?: number
  pageSize?: number
  total?: number
  totalLabel?: string
  pageSizes?: number[]
  disabled?: boolean
}>(), {
  currentPage: 1,
  pageSize: 20,
  total: 0,
  totalLabel: '',
  pageSizes: () => [20, 50, 100, 200],
  disabled: false
})

const emit = defineEmits<{
  'current-change': [page: number]
  'size-change': [size: number]
}>()

const totalPages = computed(() => Math.max(1, Math.ceil(Math.max(0, props.total) / Math.max(1, props.pageSize))))
const jumperDraft = ref(String(props.currentPage))

watch(() => props.currentPage, (p) => {
  jumperDraft.value = String(p)
})

const sizeOptions = computed(() => props.pageSizes.map((s) => ({
  label: `${s}条/页`,
  value: s
})))

type PageToken = { kind: 'page'; page: number } | { kind: 'ellipsis'; key: string }

const pageTokens = computed<PageToken[]>(() => {
  const total = totalPages.value
  const cur = Math.min(Math.max(1, props.currentPage), total)
  if (total <= 7) {
    return Array.from({ length: total }, (_, i) => ({ kind: 'page' as const, page: i + 1 }))
  }
  const tokens: PageToken[] = [{ kind: 'page', page: 1 }]
  const start = Math.max(2, cur - 2)
  const end = Math.min(total - 1, cur + 2)
  if (start > 2) tokens.push({ kind: 'ellipsis', key: 'left' })
  for (let p = start; p <= end; p++) tokens.push({ kind: 'page', page: p })
  if (end < total - 1) tokens.push({ kind: 'ellipsis', key: 'right' })
  tokens.push({ kind: 'page', page: total })
  return tokens
})

function goToPage(page: number) {
  if (props.disabled) return
  const clamped = Math.min(Math.max(1, Math.trunc(page)), totalPages.value)
  if (clamped !== props.currentPage) {
    emit('current-change', clamped)
  }
  jumperDraft.value = String(clamped)
}

function handleSizeChange(val: string | number | null | undefined) {
  const num = Number(val)
  if (!Number.isFinite(num) || num <= 0 || num === props.pageSize) return
  emit('size-change', num)
}

function commitJump() {
  const num = Number(jumperDraft.value)
  if (Number.isFinite(num) && num >= 1) {
    goToPage(num)
  } else {
    jumperDraft.value = String(props.currentPage)
  }
}
</script>

<template>
  <nav class="fd-ui-pagination inline-flex flex-wrap items-center gap-2 text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-secondary)] select-none" aria-label="分页导航">
    <span class="tabular-nums text-[var(--fd-text-muted)]">{{ totalLabel || `共 ${total.toLocaleString()} 条` }}</span>

    <FdSelect
      size="sm"
      :model-value="pageSize"
      :options="sizeOptions"
      :disabled="disabled"
      class="w-[92px]"
      @update:model-value="handleSizeChange"
    />

    <div class="inline-flex items-center gap-1">
      <button
        type="button"
        aria-label="上一页"
        :disabled="disabled || currentPage <= 1"
        class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border border-solid border-transparent bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
        @click="goToPage(currentPage - 1)"
      >
        <ChevronLeft :size="14" aria-hidden="true" />
      </button>

      <template v-for="token in pageTokens" :key="token.kind === 'page' ? token.page : token.key">
        <span v-if="token.kind === 'ellipsis'" class="px-1 text-[var(--fd-text-muted)]">…</span>
        <button
          v-else
          type="button"
          :disabled="disabled"
          :aria-current="token.page === currentPage ? 'page' : undefined"
          class="inline-flex items-center justify-center min-w-6 h-6 px-1.5 rounded-[var(--fd-radius-xs)] border border-solid text-[length:var(--fd-font-size-xs)] tabular-nums cursor-pointer transition-colors"
          :class="token.page === currentPage
            ? 'border-[var(--fd-primary)] bg-[var(--fd-primary-soft)] text-[var(--fd-primary)] font-semibold'
            : 'border-transparent bg-transparent text-[var(--fd-text-primary)] hover:bg-[var(--fd-bg-subtle)]'"
          @click="goToPage(token.page)"
        >
          {{ token.page }}
        </button>
      </template>

      <button
        type="button"
        aria-label="下一页"
        :disabled="disabled || currentPage >= totalPages"
        class="inline-flex items-center justify-center w-6 h-6 rounded-[var(--fd-radius-xs)] border border-solid border-transparent bg-transparent text-[var(--fd-text-secondary)] hover:bg-[var(--fd-bg-subtle)] disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
        @click="goToPage(currentPage + 1)"
      >
        <ChevronRight :size="14" aria-hidden="true" />
      </button>
    </div>

    <span class="inline-flex items-center gap-1 text-[var(--fd-text-muted)]">
      <span>前往</span>
      <input
        v-model="jumperDraft"
        type="text"
        inputmode="numeric"
        aria-label="跳转页码"
        :disabled="disabled"
        class="w-11 h-6 px-1.5 text-center rounded-[var(--fd-radius-xs)] border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-primary)] text-[length:var(--fd-font-size-xs)] tabular-nums outline-none focus:border-[var(--fd-primary)]"
        @keydown.enter.prevent="commitJump"
        @blur="commitJump"
      />
      <span>页</span>
    </span>
  </nav>
</template>
