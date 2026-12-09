<template>
  <div
    ref="pageRef"
    class="fd-schema-page"
    :class="{ 'fd-schema-page--mobile-chrome-hidden': effectiveMobileChromeHidden }"
    :style="pageDisplayStyle"
    :data-fd-page-scale="displayPreferences.pageScale"
    :data-fd-mobile-chrome-hidden="effectiveMobileChromeHidden ? 'true' : 'false'"
    @touchstart.passive="handleMobileTouchStart"
    @touchmove.passive="handleMobileTouchMove"
    @touchend.passive="resetMobileTouchGesture"
    @touchcancel.passive="resetMobileTouchGesture"
  >
    <template v-if="schema">
      <div v-if="editTabForm" class="fd-edit-tab-form">
        <DeckCoreFormDialog
          :visible="true"
          embedded
          :form="editTabForm"
          :initial-values="editTabRow"
          :subject-cache-key="subjectCacheKey"
          :option-data-runtime="optionDataRuntime"
          :field-adapter-registry="fieldAdapterRegistry"
          :mode="'edit'"
          operation="edit"
          :submitting="formSubmitting"
          @update:visible="noop"
          @submit="submitForm"
          @open-schema-tab="openSchemaTab"
          @open-schema-form-tab="openSchemaFormTab"
        />
      </div>
      <div v-else-if="embeddedPageForm" class="fd-page-form">
        <DeckCoreFormDialog
          :visible="true"
          embedded
          :form="embeddedPageForm"
          :initial-values="embeddedPageFormDefaults"
          :subject-cache-key="subjectCacheKey"
          :option-data-runtime="optionDataRuntime"
          :field-adapter-registry="fieldAdapterRegistry"
          :cancel-visible="false"
          :submit-visible="Boolean(embeddedPageFormAction)"
          :submitting="formSubmitting"
          :submit-label="embeddedPageFormAction?.label || '提交'"
          mode="edit"
          operation="create"
          @update:visible="noop"
          @submit="submitEmbeddedPageForm"
          @open-schema-tab="openSchemaTab"
          @open-schema-form-tab="openSchemaFormTab"
        />
        <section v-if="embeddedFormResult" ref="embeddedFormResultRef" class="fd-page-form__result">
          <div class="fd-page-form__result-head">
            <div class="fd-page-form__result-title">
              <span>{{ embeddedFormResult.title }}</span>
              <span v-if="embeddedFormResult.updatedAt" class="fd-page-form__result-time">{{ embeddedFormResult.updatedAt }}</span>
            </div>
            <FdButton variant="link" size="sm" @click="embeddedFormResult = null">清空结果</FdButton>
          </div>
          <div class="fd-page-form__result-body">
            <DeckCoreDetailValue :value="embeddedFormResult.value" :mode="embeddedFormResult.mode" />
          </div>
        </section>
      </div>
      <template v-else>
      <DeckCoreSearchForm
        v-show="!effectiveMobileChromeHidden"
        :filters="schema.filters"
        :search-width="searchWidth"
        :values="filters"
        :loading="loading"
        :column-prefs-enabled="schema.features?.columnPrefs === true"
        :search-presets-enabled="schema.features?.searchPresets === true || (schema.features?.searchPresets !== false && schema.table.kind !== 'functional' && !isFormExtTab && schema.features?.columnPrefs === true && schema.features?.tablePreferences === true)"
        :has-description="true"
        :ordered-columns="orderedColumns"
        :visible-column-keys="visibleColumnKeys"
        :toolbar-actions="toolbarActions"
        :selected-row-count="selectedRows.length"
        :locked-column-keys="lockedColumnKeys"
        :preset-tags="tablePreferences.search?.presets || []"
        :active-preset-key="activePresetKey"
        :export-enabled="schema.features?.export === true && Boolean(exportToolbarAction)"
        :export-formats="schema.table.export?.formats"
        :report-charts-enabled="reportChartsEnabled"
        :chart-open="chartOpen"
        :copilot-enabled="copilotEnabled"
        :fully-selected-filter-keys="fullySelectedFilterKeys"
        :page-schema="schema || undefined"
        :subject-cache-key="subjectCacheKey"
        :option-data-runtime="optionDataRuntime"
        :remote-option-prefetch-ready="remoteOptionPrefetchReady"
        @set-filter="setFilter"
        @search="search"
        @reset="resetFilters"
        @toolbar-action="handleToolbarAction"
        @column-visible-keys-change="setVisibleColumnKeys"
        @save-search-preset="saveSearchPreset"
        @apply-search-preset="applySearchPreset"
        @delete-search-preset="deleteSearchPreset"
        @show-table-description="showTableDescription"
        @chart-open-change="setChartOpen"
        @open-copilot="copilotOpen = true"
        @fully-selected-keys-change="setFullySelectedFilterKeys"
      />
      <div
        class="fd-schema-page__content"
        :class="{
          'fd-schema-page__content--report': reportChartsEnabled,
          'fd-schema-page__content--chart-open': reportChartsEnabled && chartOpen
        }"
        :data-fd-report-content="reportChartsEnabled ? '' : undefined"
      >
        <DeckCoreReportChartPanel
          v-if="reportChartsEnabled && chartOpen"
          :columns="orderedColumns"
          :rows="displayRows"
          :open="chartOpen"
          :title="schema.page.title"
          :downloads-enabled="schema.table.chart?.downloads === true"
          :chart-config="schema.table.chart"
          @close="setChartOpen(false)"
        />
        <div
          v-if="streamingProgress"
          class="fd-streaming-progress"
          role="status"
          aria-live="polite"
        >
          <span class="fd-streaming-progress__dot" aria-hidden="true"></span>
          <span>
            已加载 {{ streamingProgress.loaded.toLocaleString('zh-CN') }}<template v-if="streamingProgress.total > 0"> / {{ streamingProgress.total.toLocaleString('zh-CN') }}</template> 行，后台流式补齐中…
          </span>
        </div>
        <DeckCoreTable
          :schema="schema"
          :rows="displayRows"
          :empty-state="emptyState || undefined"
          :pagination="pagination"
          :preferences="tablePreferences"
          :loading="loading"
          :error-message="error"
          :ordered-columns="orderedColumns"
          :visible-column-keys="visibleColumnKeys"
          :locked-column-keys="lockedColumnKeys"
          :temporary-freeze-left="effectiveFreezeLeft"
          :temporary-freeze-right="effectiveFreezeRight"
          :display-preferences="displayPreferences"
          :force-regular-table="isFormExtTab"
          :style="reportTableStyle"
          :subject-cache-key="subjectCacheKey"
          :option-data-runtime="optionDataRuntime"
          @sort-change="handleSortChange"
          @selection-change="selectedRows = $event"
          @page-change="changePage"
          @size-change="changePageSize"
          @row-action="handleRowAction"
          @cell-action="handleCellAction"
          @column-visible-keys-change="setVisibleColumnKeys"
          @column-reorder="setColumnOrder"
          @column-width-change="setColumnWidth"
          @column-widths-reset="resetColumnWidths"
          @temporary-freeze-change="setTemporaryFreeze"
          @temporary-freeze-right-change="setTemporaryFreezeRight"
          @display-preferences-change="setDisplayPreferences"
          @row-edit-tab="openEditAsTab"
          @quick-filter="handleQuickFilterFromCell"
          @retry="search"
        />
      </div>
      <DeckCoreFormDialog
        v-if="formVisible"
        v-model:visible="formVisible"
        :form="activeForm"
        :loading="formLoading"
        :submitting="formSubmitting"
        :loading-error="formLoadingError"
          :subject-cache-key="subjectCacheKey"
          :option-data-runtime="optionDataRuntime"
          :field-adapter-registry="fieldAdapterRegistry"
          :initial-values="activeRow"
          :mode="formMode"
          :operation="formOperation"
          :dialog-append-to="pageRef || undefined"
          @submit="submitForm"
          @open-schema-tab="openSchemaTab"
          @open-schema-form-tab="openSchemaFormTab"
      />
      <DeckCoreDiffConfirmDialog
        v-if="conflictDiff.visible"
        v-model:visible="conflictDiff.visible"
        :append-to="pageRef || 'body'"
        :title="conflictDiff.title"
        :summary="conflictDiff.summary"
        old-label="线上最新数据"
        new-label="您当前编辑"
        confirm-label="基于最新基线覆盖提交"
        :confirm-loading="formSubmitting"
        :changes="conflictDiff.changes"
        @cancel="cancelConflictDiff"
        @confirm="confirmConflictOverwrite"
      />
      </template>
    </template>
    <FdDialog
      v-if="schema"
      v-model:open="featureDescriptionVisible"
      width="min(920px, calc(100% - 32px))"
      max-width="calc(100% - 24px)"
      content-class="fd-feature-description-dialog"
      overlay-class="fd-table-detail-dialog-overlay"
      :to="pageRef || undefined"
      :show-close="false"
      @close="flushActiveFeatureDoc"
    >
      <template #header>
        <div class="fd-doc-dialog__header">
          <div class="fd-doc-dialog__tabs" role="tablist">
            <button
              type="button"
              role="tab"
              class="fd-doc-dialog__tab"
              :class="{ 'is-active': featureDocTab === 'shared' }"
              :aria-selected="featureDocTab === 'shared'"
              @click="switchFeatureDocTab('shared')"
            >
              <span>通用说明</span>
              <span class="fd-doc-dialog__tag">{{ featureDescriptionCanEdit ? '全员可见 · 可发布' : '全员可见 · 只读' }}</span>
            </button>
            <button
              type="button"
              role="tab"
              class="fd-doc-dialog__tab"
              :class="{ 'is-active': featureDocTab === 'personal' }"
              :aria-selected="featureDocTab === 'personal'"
              @click="switchFeatureDocTab('personal')"
            >
              <span>个人笔记</span>
              <span class="fd-doc-dialog__tag">仅自己可见</span>
            </button>
          </div>
          <div class="fd-doc-dialog__actions">
            <span
              v-if="activeFeatureDocStatusText"
              class="fd-doc-dialog__status"
              :class="`is-${activeFeatureDocStatus}`"
            >
              {{ activeFeatureDocStatusText }}
            </span>
            <template v-if="featureDocTab === 'shared' && featureDescriptionCanEdit">
              <FdButton
                size="sm"
                :disabled="!sharedDocHasDraftChanges && !sharedDocDiffOpen"
                @click="sharedDocDiffOpen = !sharedDocDiffOpen"
              >
                {{ sharedDocDiffOpen ? '返回编辑' : '对比上一版' }}
              </FdButton>
              <FdButton
                v-if="sharedDocHasDraftChanges"
                size="sm"
                @click="revertSharedDocDraft"
              >
                还原
              </FdButton>
              <FdButton
                size="sm"
                variant="primary"
                :loading="featureDocSaveStatus.shared === 'saving'"
                :disabled="!sharedDocHasDraftChanges"
                @click="publishSharedFeatureDoc"
              >
                发布
              </FdButton>
            </template>
            <FdButton size="sm" @click="closeFeatureDescriptionDialog">关闭</FdButton>
          </div>
        </div>
      </template>
      <div class="fd-feature-description">
        <div v-if="featureDocTab === 'shared' && sharedDocDiffOpen" class="fd-doc-diff">
          <div class="fd-doc-diff__col">
            <div class="fd-doc-diff__head">
              <span>上一版已发布</span>
              <span v-if="featureDescriptionPublishedMeta" class="fd-doc-diff__meta">{{ featureDescriptionPublishedMeta }}</span>
            </div>
            <div class="fd-doc-diff__body" v-html="sharedDocPublishedSanitizedHtml || '<p class=&quot;fd-doc-diff__empty&quot;>（暂无已发布内容）</p>'" />
          </div>
          <div class="fd-doc-diff__col">
            <div class="fd-doc-diff__head is-draft">
              <span>当前草稿（待发布）</span>
              <span class="fd-doc-diff__meta">点击右上角“发布”后对全员生效</span>
            </div>
            <div class="fd-doc-diff__body" v-html="sharedDocDraftSanitizedHtml || '<p class=&quot;fd-doc-diff__empty&quot;>（空白）</p>'" />
          </div>
        </div>
        <DeckCoreDocEditor
          v-else-if="featureDocTab === 'shared'"
          key="shared"
          :model-value="featureDescriptionDisplayHtml"
          :editable="featureDescriptionCanEdit"
          :show-multi-device-preview="false"
          placeholder="输入通用说明（所有人可见，管理员编辑后点击右上角“发布”生效），输入 / 可快速插入标题、列表、表格..."
          @update:model-value="handleSharedDocInput"
        />
        <DeckCoreDocEditor
          v-else
          key="personal"
          :model-value="personalNoteDisplayHtml"
          :editable="true"
          :show-multi-device-preview="false"
          placeholder="记录你的个人笔记（仅自己可见，输入后自动保存），输入 / 可快速插入标题、列表、表格..."
          @update:model-value="handlePersonalNoteInput"
          @blur="flushDocSave('personal')"
        />
      </div>
    </FdDialog>
    <div
      v-else
      class="fd-schema-page__skeleton"
      aria-busy="true"
      aria-label="页面加载中"
    >
      <div v-for="i in 8" :key="i" class="fd-schema-page__skeleton-row" />
    </div>
    <DeckCoreCopilotDrawer
      v-if="schema && copilotEnabled"
      :open="copilotOpen"
      :page-key="schema.page.key"
      :page-title="schema.page.title"
      :columns="orderedColumns"
      :filters="schema.filters || []"
      :rows="rows"
      :api-url="copilotApiUrl"
      :default-intent="copilotDefaultIntent"
      @update:open="copilotOpen = $event"
      @apply-filters="applyCopilotFilters"
    />
  </div>
</template>

<script setup lang="ts">
import { useDeckCoreSchemaPagePreferences } from '../../composables/useDeckCoreSchemaPagePreferences'
import { useDeckCoreSchemaPageFeatureDocs } from '../../composables/useDeckCoreSchemaPageFeatureDocs'
import { useDeckCoreSchemaPageExport } from '../../composables/useDeckCoreSchemaPageExport'
import { useDeckCoreSchemaPageActions } from '../../composables/useDeckCoreSchemaPageActions'
import { FdButton, FdDialog } from '../../ui'
import { defineResilientAsyncComponent } from '../../services/resilientAsyncComponent'
const DeckCoreCopilotDrawer = defineResilientAsyncComponent(() => import('./DeckCoreCopilotDrawer.vue'), 'AI 副驾驶', 'overlay')
/*
 * This is the schema-page coordinator: it keeps filters, row chunks, preferences and actions in
 * one request generation.  Child controls render state but never start a second data mutation path.
 */
import {
  computed,
  defineAsyncComponent,
  nextTick,
  onActivated,
  onDeactivated,
  onMounted,
  onUnmounted,
  reactive,
  ref,
  shallowRef,
  watch
} from 'vue'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import { publishActivePageContext } from '../../services/activePageContext'
import {
  onPageSchemaInvalidated,
  readCachedPageSchema,
  resolvePageSchemaCacheScope,
  writeCachedPageSchema
} from '../../services/pageSchemaCache'
const DeckCoreDetailValue = defineResilientAsyncComponent(() => import('./DeckCoreDetailValue.vue'), '详情查看', 'inline')
const DeckCoreDiffConfirmDialog = defineResilientAsyncComponent(() => import('./DeckCoreDiffConfirmDialog.vue'), '变更对比', 'overlay')
const loadDeckCoreFormDialog = () => import('./DeckCoreFormDialog.vue')
const DeckCoreFormDialog = defineResilientAsyncComponent(loadDeckCoreFormDialog, '表单弹窗', 'overlay')
const DeckCoreReportChartPanel = defineResilientAsyncComponent(() => import('./DeckCoreReportChartPanel.vue'), '报表图表', 'page')
import DeckCoreSearchForm from './DeckCoreSearchForm.vue'
const DeckCoreDocEditor = defineResilientAsyncComponent(() => import('./DeckCoreDocEditor.vue'), '功能说明', 'page')
import { hasOpenFlowDeskDialog } from '../../services/keyboardScope'
import DeckCoreTable from './DeckCoreTable.vue'
import type { FlowDeskAction, FlowDeskColumn, FlowDeskEmptyState, FlowDeskPageSchema } from '../../schema/types'
import { getDefaultFieldAdapterRegistry } from '../../sdk/pluginRegistry'
import { executePlaygroundMutation, executePlaygroundQuery } from '../../services/playgroundSimulator'
import {
  flowDeskErrorMessage,
  isAuthExpiredError,
  isQueryCancelledError,
  requestJson,
  requestNdjson
} from '../../services/http'

import { buildSearchRequestValues, normalizeSearchFilters } from '../../services/searchFilters'

import {
  hydrateRowset,
  isAbortError,
  isLegacySummaryRow,
  normalizeEmptyState,
  normalizeReportSummary
} from '../../services/schemaPageHelpers'
import {
  createMultiReportRowSortPlan,
  sortReportRowsMulti,
  type ReportSortRule,
  type ResolvedReportSortRule
} from '../../services/reportRowSort'
import {
  beaconCancelServerQuery,
  cancelServerQuery,
  cancelStaleQuery,
  createQueryRequestId,
  ServerQueryHandoff
} from '../../services/queryCancellation'

import { DataGridRowStore } from '../../runtime/grid/DataGridRowStore'
import { OptionDataRuntime } from '../../runtime/options/OptionDataRuntime'
import type { FieldAdapterRegistry } from '../../runtime/fields'
import { FLOWDESK_DISPLAY_PREFERENCES_EVENT, loadFlowDeskDisplayPreferences } from '../../runtime/preferences/displayPreferences'
import { useMobileViewport } from '../../runtime/viewport/useMobileViewport'
import { useDeckCoreOperationTableSelection } from '../../composables/useDeckCoreOperationTableSelection'

defineOptions({ name: 'DeckCoreSchemaPage' })

const props = defineProps<{
  schemaApi: string
  listApi?: string
  initialSchema?: FlowDeskPageSchema
  playgroundMode?: boolean
  localRows?: Array<Record<string, unknown>>
  subjectCacheKey?: string
  fieldAdapterRegistry?: FieldAdapterRegistry
  mobileChromeHidden?: boolean
  tab?: {
    id?: string
    filters?: Record<string, unknown>
    refreshKey?: number
    refreshMode?: 'search' | 'schema'
  }
}>()

const optionDataRuntime = new OptionDataRuntime({
  disableRemote: () => props.playgroundMode === true
})
const fieldAdapterRegistry = computed(() => props.fieldAdapterRegistry || getDefaultFieldAdapterRegistry())
const localSandboxRows = ref<Array<Record<string, unknown>>>((props.localRows || []).map((row) => ({ ...row })))
const isFormExtTab = computed(() => props.tab?.id?.startsWith('formExt:') === true)

const emit = defineEmits<{
  (event: 'update-filters', tabId: string, filters: Record<string, unknown>): void
  (event: 'open-edit-tab', payload: {
    sourceTabId?: string
    title: string
    formKey: string
    rowKey: string
    row: Record<string, unknown>
  }): void
  (event: 'open-schema-tab', payload: {
    sourceTabId?: string
    tabId: string
    title?: string
    filters?: Record<string, unknown>
    replaceFilters?: boolean
    autoSearch?: boolean
  }): void
  (event: 'open-schema-form-tab', payload: {
    sourceTabId?: string
    tabId: string
    title: string
    formKey: string
    rowKey: string
    row: Record<string, unknown>
  }): void
  (event: 'open-form-ext-tab', payload: {
    sourceTabId?: string
    title: string
    schemaApi: string
  }): void
  (event: 'mobile-chrome-change', hidden: boolean): void
}>()

const schema = ref<FlowDeskPageSchema | null>(null)
const isMobileViewport = useMobileViewport()
const localMobileChromeHidden = ref(props.mobileChromeHidden === true)
const effectiveMobileChromeHidden = computed(() => localMobileChromeHidden.value)
const filters = reactive<Record<string, unknown>>({})
const fullySelectedFilterKeys = ref<string[]>([])
const rows = shallowRef<Array<Record<string, unknown>>>([])
const emptyState = ref<FlowDeskEmptyState | null>(null)
const selectedRows = ref<Array<Record<string, unknown>>>([])
const pagination = reactive({
  page: 1,
  pageSize: 50,
  total: 0,
  hasMore: false
})
const sortState = reactive({
  key: '',
  order: '' as 'asc' | 'desc' | ''
})
const sortRules = ref<ReportSortRule[]>([])

function resolveActiveSortRules(columns: FlowDeskColumn[]): ResolvedReportSortRule[] {
  const sourceRules: ReportSortRule[] = sortRules.value.length > 0
    ? sortRules.value
    : (sortState.key && sortState.order ? [{ key: sortState.key, order: sortState.order }] : [])
  const resolved: ResolvedReportSortRule[] = []
  for (let i = 0; i < sourceRules.length; i += 1) {
    const rule = sourceRules[i]
    const column = columns.find((item) => item.key === rule.key)
    if (column) {
      resolved.push({ column, order: rule.order })
    }
  }
  return resolved
}
const loading = ref(false)
const streamingProgress = ref<{ loaded: number; total: number } | null>(null)
const error = ref('')
const pageRef = ref<HTMLElement | null>(null)
const chartOpen = ref(false)
let suppressFilterWatch = false
let keydownListenerBound = false
let listRequestSequence = 0
let listAbortController: AbortController | null = null
let schemaRequestSequence = 0
let schemaAbortController: AbortController | null = null
let rowStore: DataGridRowStore<Record<string, unknown>> | null = null
let resultFilterSnapshot: { values: Record<string, unknown>; normalized: string } | null = null
const queryCancelScope = computed(() => props.tab?.id || props.listApi || props.schemaApi || '')
const serverQueryHandoff = new ServerQueryHandoff(createQueryRequestId, queryCancelScope.value)
const remoteOptionPrefetchReady = ref(false)
const FULLY_SELECTED_FILTER_KEYS_PARAM = '__fd_all_filter_keys'
const MOBILE_CHROME_SWIPE_THRESHOLD = 32
let mobileTouchStartY: number | null = null
let mobileTouchStartedInTable = false
let mobileTouchStartedAtTableTop = false
let mobileTouchGestureHandled = false

const operationTableSelection = useDeckCoreOperationTableSelection({
  rows: () => selectedRows.value,
  selectionKey: () => schema.value?.table.selectionKey || schema.value?.table.rowKey || 'id'
})

const toolbarActions = computed(() => schema.value?.actions.filter((action) => action.scope === 'toolbar' || action.scope === 'batch') || [])
const exportToolbarAction = computed(() => toolbarActions.value.find((action) => action.type === 'export' || action.key === 'export'))
const reportChartsEnabled = computed(() => schema.value?.features?.reportCharts === true)
const copilotOpen = ref(false)
const copilotEnabled = computed(() => Boolean(schema.value?.features?.copilot))
const copilotApiUrl = computed(() => {
  const cfg = schema.value?.features?.copilot
  return typeof cfg === 'object' && cfg && typeof cfg.api === 'string' && cfg.api.trim()
    ? cfg.api.trim()
    : '/api/deckcore/copilot/analyze'
})
const copilotDefaultIntent = computed(() => {
  const cfg = schema.value?.features?.copilot
  return typeof cfg === 'object' && cfg && cfg.defaultIntent ? cfg.defaultIntent : 'anomaly'
})
function applyCopilotFilters(values: Record<string, unknown>) {
  Object.entries(values).forEach(([key, value]) => {
    setFilter(key, value)
  })
  void search()
}
const searchWidth = computed(() => {
  const width = schema.value?.ui?.searchWidth
  return typeof width === 'number' && Number.isFinite(width) && width > 0 ? Math.round(width) : undefined
})
const measuredReportTableHeight = ref(0)
const clientResultMode = computed(() => schema.value?.table.pagination.mode === 'none')
const serverSortEnabled = computed(() => {
  if (schema.value?.table.sort?.mode === 'server') {
    return true
  }
  const tableKind = schema.value?.table.kind
  return !clientResultMode.value && (tableKind === 'functional' || (tableKind === 'data' && reportChartsEnabled.value))
})
const reportTableStyle = computed(() => {
  if (!reportChartsEnabled.value || !chartOpen.value) {
    return undefined
  }
  const configuredHeight = Number(schema.value?.ui?.tableHeight)
  const height = Number.isFinite(configuredHeight) && configuredHeight > 0
    ? configuredHeight
    : measuredReportTableHeight.value
  if (height <= 0) {
    return undefined
  }
  return {
    height: `${height}px`,
    minHeight: `${height}px`,
    flex: '0 0 auto'
  }
})

function setChartOpen(open: boolean) {
  if (open && !chartOpen.value) {
    const configuredHeight = Number(schema.value?.ui?.tableHeight)
    if (!Number.isFinite(configuredHeight) || configuredHeight <= 0) {
      const tablePanel = pageRef.value?.querySelector<HTMLElement>('.fd-table-panel')
      const measuredHeight = Math.round(tablePanel?.getBoundingClientRect().height || 0)
      if (measuredHeight > 0) {
        measuredReportTableHeight.value = measuredHeight
      }
    }
  }
  chartOpen.value = open
}

const displayRows = computed(() => {
  if (rowStore || serverSortEnabled.value || schema.value?.table.kind !== 'data') {
    return rows.value
  }
  const resolved = resolveActiveSortRules(schema.value.table.columns)
  return resolved.length > 0 ? sortReportRowsMulti(rows.value, resolved) : rows.value
})

const {
  tablePreferences,
  displayPreferences,
  temporaryFreezeLeft,
  temporaryFreezeRight,
  effectiveFreezeLeft,
  effectiveFreezeRight,
  activePresetKey,
  pageDisplayStyle,
  orderedColumns,
  lockedColumnKeys,
  visibleColumnKeys,
  loadPreferences,
  setVisibleColumnKeys,
  setColumnOrder,
  setColumnWidth,
  resetColumnWidths,
  setTemporaryFreeze,
  setTemporaryFreezeRight,
  setDisplayPreferences,
  handleDisplayPreferencesEvent,
  saveSearchPreset,
  applySearchPreset,
  deleteSearchPreset
} = useDeckCoreSchemaPagePreferences({
  schema,
  subjectCacheKey: () => props.subjectCacheKey,
  isMobileViewport,
  filters,
  fullySelectedFilterKeys,
  replaceFilters,
  fullySelectedFilterKeysParam: FULLY_SELECTED_FILTER_KEYS_PARAM,
  disableRemote: () => props.playgroundMode === true,
  sortState,
  onApplySortState: (nextSort) => {
    if (sortState.key === nextSort.key && sortState.order === nextSort.order) {
      return
    }
    void handleSortChange(nextSort)
  },
  onResetDefault: () => {
    sortState.key = ''
    sortState.order = ''
    sortRules.value = []
    resetFilters()
  }
})

const {
  featureDocSaveStatus,
  featureDescriptionPublishedMeta,
  flushDocSave,
  featureDescriptionVisible,
  featureDocTab,
  featureDescriptionCanEdit,
  featureDescriptionDisplayHtml,
  personalNoteDisplayHtml,
  sharedDocDiffOpen,
  sharedDocPublishedSanitizedHtml,
  sharedDocDraftSanitizedHtml,
  sharedDocHasDraftChanges,
  activeFeatureDocStatus,
  activeFeatureDocStatusText,
  loadFeatureDescriptionPreference,
  showTableDescription,
  switchFeatureDocTab,
  closeFeatureDescriptionDialog,
  flushActiveFeatureDoc,
  handleSharedDocInput,
  revertSharedDocDraft,
  publishSharedFeatureDoc,
  handlePersonalNoteInput,
  resetFeatureDescriptionState
} = useDeckCoreSchemaPageFeatureDocs({
  schema,
  disableRemote: () => props.playgroundMode === true
})

const {
  exportRows
} = useDeckCoreSchemaPageExport({
  schema,
  filters,
  fullySelectedFilterKeys,
  orderedColumns,
  visibleColumnKeys,
  selectedRows,
  displayRows,
  clientResultMode,
  serverSortEnabled,
  sortState,
  pagination,
  loading,
  operationTableSelection,
  resultFilterSnapshot: () => resultFilterSnapshot,
  disableRemote: () => props.playgroundMode === true
})

const {
  formVisible,
  formLoading,
  formSubmitting,
  formLoadingError,
  conflictDiff,
  activeForm,
  activeAction,
  activeRow,
  formMode,
  formOperation,
  embeddedPageFormValues,
  editTabPayload,
  editTabForm,
  editTabRow,
  embeddedPageForm,
  embeddedPageFormAction,
  embeddedPageFormDefaults,
  handleToolbarAction,
  handleRowAction,
  handleCellAction,
  openEditAsTab,
  cancelConflictDiff,
  confirmConflictOverwrite,
  submitForm,
  submitEmbeddedPageForm,
  embeddedFormResult,
  embeddedFormResultRef
} = useDeckCoreSchemaPageActions({
  schema,
  props,
  filters,
  fullySelectedFilterKeys,
  rows,
  selectedRows,
  loading,
  pagination,
  operationTableSelection,
  loadRows,
  exportRows,
  playgroundMode: () => props.playgroundMode === true,
  onPlaygroundMutate: (action, payload) => {
    if (!schema.value) {
      return { rows: localSandboxRows.value, message: 'Schema 未就绪' }
    }
    const mutated = executePlaygroundMutation(
      schema.value,
      localSandboxRows.value,
      action,
      payload
    )
    localSandboxRows.value = mutated.rows
    return mutated
  },
  openSchemaTab,
  onOpenEditTab: (payload) => emit('open-edit-tab', payload),
  onOpenFormExtTab: (payload) => emit('open-form-ext-tab', payload)
})

const pageActive = ref(true)
let componentUnmounted = false
let pendingReloadOnActivate: 'none' | 'rows' | 'schema' = 'none'

function syncActivePageContext() {
  if (props.playgroundMode || !pageActive.value || !schema.value) {
    return
  }
  const visibleSet = new Set(visibleColumnKeys.value)
  const visibleCols = orderedColumns.value.filter((col) => visibleSet.size === 0 || visibleSet.has(col.key))
  const currentNormalized = JSON.stringify(
    buildSearchRequestValues(schema.value.filters, filters, fullySelectedFilterKeys.value)
  )
  const hasUnqueriedFilterChanges = Boolean(
    resultFilterSnapshot && resultFilterSnapshot.normalized !== currentNormalized
  )
  const effectiveFilters = resultFilterSnapshot ? resultFilterSnapshot.values : { ...filters }
  publishActivePageContext({
    pageKey: schema.value.page.key || props.schemaApi,
    pageTitle: schema.value.page.title || schema.value.page.key || '业务页面',
    filters: effectiveFilters,
    hasUnqueriedFilterChanges,
    visibleColumns: visibleCols.map((col) => ({ key: col.key, title: col.title || col.key })),
    selectedRows: selectedRows.value,
    totalRows: pagination.total || rows.value.length
  })
}

function handleQuickFilterFromCell(payload: { colKey: string; value: string }) {
  const currentSchema = schema.value
  const colKey = String(payload?.colKey || '').trim()
  const rawValue = String(payload?.value || '').trim()
  if (!currentSchema || !colKey || !rawValue) {
    return
  }
  const matched = currentSchema.filters.find((item) => item.key === colKey)
  if (!matched) {
    flowDeskMessage.info(`当前页面未配置「${colKey}」筛选条件`)
    return
  }
  const nextVal = matched.multiple ? [rawValue] : rawValue
  setFilter(matched.key, nextVal)
  flowDeskMessage.success(`已按 ${matched.label || matched.key} = ${rawValue} 筛选`)
  void search()
}

watch(
  [
    () => schema.value?.page.key,
    () => schema.value?.page.title,
    () => visibleColumnKeys.value.join(','),
    () => selectedRows.value.length,
    () => pagination.total,
    () => JSON.stringify(filters)
  ],
  () => {
    syncActivePageContext()
  }
)

onMounted(async () => {
  pageActive.value = true
  componentUnmounted = false
  window.addEventListener(FLOWDESK_DISPLAY_PREFERENCES_EVENT, handleDisplayPreferencesEvent)
  window.addEventListener('pagehide', handlePageHide)
  applyTabFilters()
  const cachedHit = !props.playgroundMode && !props.initialSchema && props.schemaApi
    ? readCachedPageSchema(resolvePageSchemaCacheScope(props.subjectCacheKey), props.schemaApi)
    : null
  if (cachedHit) {
    // Hydrate cached schema synchronously on mount so refreshes skip the full-page skeleton
    // and kick off `/data` in parallel with silent `/schema` revalidation.
    applyLoadedSchema(cachedHit.schema, true)
  }
  if (!props.playgroundMode) {
    await cancelStaleQuery(queryCancelScope.value)
  }
  if (!pageActive.value || componentUnmounted) {
    return
  }
  if (cachedHit) {
    await Promise.all([
      loadRuntimeAfterSchema(
        !editTabPayload.value
        && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())
      ),
      revalidateSchemaInBackground(cachedHit.serialized)
    ])
  } else {
    await loadSchema()
    if (!pageActive.value || componentUnmounted) {
      return
    }
    // Some large fact-table pages intentionally wait for an explicit Search on first mount.
    // Later tab refreshes and user searches still call loadRows through their normal paths.
    await loadRuntimeAfterSchema(
      !editTabPayload.value
      && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())
    )
  }
  if (!pageActive.value || componentUnmounted) {
    return
  }
  bindGlobalKeydown()
  // Warm the form dialog chunk during idle time so the first Edit click renders without chunk fetch delay.
  if (schema.value?.forms && Object.keys(schema.value.forms).length > 0 && typeof window !== 'undefined') {
    const prefetch = () => {
      if (!componentUnmounted) {
        void loadDeckCoreFormDialog().catch(() => {})
      }
    }
    const ric = (window as unknown as { requestIdleCallback?: (cb: () => void, opts?: { timeout: number }) => void }).requestIdleCallback
    if (typeof ric === 'function') {
      ric(prefetch, { timeout: 1500 })
    } else {
      window.setTimeout(prefetch, 800)
    }
  }
})

onActivated(() => {
  pageActive.value = true
  bindGlobalKeydown()
  setMobileChromeHidden(false)
  syncActivePageContext()
  const pending = pendingReloadOnActivate
  pendingReloadOnActivate = 'none'
  if (pending === 'schema') {
    void (async () => {
      await loadSchema()
      if (!pageActive.value || componentUnmounted) {
        return
      }
      await loadRuntimeAfterSchema(
        !editTabPayload.value
        && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())
      )
    })()
  } else if (pending === 'rows' && schema.value && !editTabPayload.value) {
    void loadRows(pagination.page || 1)
  }
})

onDeactivated(() => {
  pageActive.value = false
  unbindGlobalKeydown()
  setMobileChromeHidden(false)
  cancelListRequest(true)
  cancelSchemaRequest(true)
})

const unsubscribeSchemaInvalidation = onPageSchemaInvalidated((invalidatedApi) => {
  if (invalidatedApi !== props.schemaApi) {
    return
  }
  if (pageActive.value) {
    void loadSchema()
  } else {
    pendingReloadOnActivate = 'schema'
  }
})

onUnmounted(() => {
  unsubscribeSchemaInvalidation()
  componentUnmounted = true
  pageActive.value = false
  pendingReloadOnActivate = 'none'
  window.removeEventListener(FLOWDESK_DISPLAY_PREFERENCES_EVENT, handleDisplayPreferencesEvent)
  unbindGlobalKeydown()
  cancelListRequest()
  cancelSchemaRequest()
  rowStore?.dispose()
  rowStore = null
  optionDataRuntime.disposeAll()
  window.removeEventListener('pagehide', handlePageHide)
})

watch(
  () => String(props.subjectCacheKey || 'anonymous'),
  (_nextSubject, previousSubject) => {
    if (previousSubject) {
      optionDataRuntime.disposeSubject(previousSubject)
    }
    displayPreferences.value = loadFlowDeskDisplayPreferences(localStorage, props.subjectCacheKey)
  }
)

watch(isMobileViewport, (mobile) => {
  if (!mobile) {
    setMobileChromeHidden(false)
  }
})

watch(() => props.mobileChromeHidden, (hidden) => {
  localMobileChromeHidden.value = isMobileViewport.value && hidden === true
})

/**
 * 移动端上划用于腾出数据视口；下划必须从表格首行开始，避免一次回滚动作同时展开顶部区域。
 */
function handleMobileTouchStart(event: TouchEvent) {
  resetMobileTouchGesture()
  if (!isMobileViewport.value || editTabForm.value || embeddedPageForm.value || event.touches.length !== 1) {
    return
  }
  const touch = event.touches[0]
  const target = event.target instanceof Element ? event.target : null
  const tablePanel = target?.closest<HTMLElement>('.fd-table-panel') || null
  mobileTouchStartY = touch.clientY
  mobileTouchStartedInTable = Boolean(tablePanel && pageRef.value?.contains(tablePanel))
  mobileTouchStartedAtTableTop = mobileTouchStartedInTable && isMobileTableAtTop(tablePanel)
}

function handleMobileTouchMove(event: TouchEvent) {
  if (mobileTouchStartY === null || mobileTouchGestureHandled || event.touches.length !== 1) {
    return
  }
  const distance = event.touches[0].clientY - mobileTouchStartY
  if (distance <= -MOBILE_CHROME_SWIPE_THRESHOLD) {
    mobileTouchGestureHandled = true
    setMobileChromeHidden(true)
    return
  }
  if (
    distance >= MOBILE_CHROME_SWIPE_THRESHOLD
    && effectiveMobileChromeHidden.value
    && mobileTouchStartedInTable
    && mobileTouchStartedAtTableTop
  ) {
    mobileTouchGestureHandled = true
    setMobileChromeHidden(false)
  }
}

function resetMobileTouchGesture() {
  mobileTouchStartY = null
  mobileTouchStartedInTable = false
  mobileTouchStartedAtTableTop = false
  mobileTouchGestureHandled = false
}

function isMobileTableAtTop(tablePanel: HTMLElement | null) {
  if (!tablePanel) {
    return false
  }
  const scrollElements = [tablePanel, ...Array.from(tablePanel.querySelectorAll<HTMLElement>('*'))]
  return scrollElements.every((element) => element.scrollTop <= 1)
}

function setMobileChromeHidden(hidden: boolean) {
  const nextHidden = isMobileViewport.value && hidden
  if (effectiveMobileChromeHidden.value === nextHidden) {
    localMobileChromeHidden.value = nextHidden
    return
  }
  localMobileChromeHidden.value = nextHidden
  emit('mobile-chrome-change', nextHidden)
  void nextTick(() => {
    if (pageRef.value) {
      pageRef.value.scrollTop = 0
    }
  })
}

function hasExplicitTabFilters(): boolean {
  const raw = props.tab?.filters
  if (!raw || typeof raw !== 'object') {
    return false
  }
  return Object.entries(raw).some(([key, value]) => {
    if (!key || key.startsWith('__fd_')) {
      return false
    }
    if (Array.isArray(value)) {
      return value.length > 0
    }
    return value !== undefined && value !== null && String(value).trim() !== ''
  })
}

watch(
  () => props.tab?.refreshKey,
  async (refreshKey, previousRefreshKey) => {
    if (!pageActive.value || refreshKey === previousRefreshKey) {
      return
    }
    if (refreshKey) {
      applyTabFilters()
      if (props.tab?.refreshMode === 'schema') {
        embeddedPageFormValues.value = {}
        cancelListRequest()
        await loadSchema()
        const shouldQuery = !editTabPayload.value
          && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())
        await loadRuntimeAfterSchema(shouldQuery)
        return
      }
      if (!editTabPayload.value && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())) {
        await loadRows(1)
      }
    }
  }
)

watch(
  () => props.schemaApi,
  async (schemaApi, previousSchemaApi) => {
    if (!pageActive.value || !previousSchemaApi || schemaApi === previousSchemaApi) {
      return
    }
    applyTabFilters()
    embeddedPageFormValues.value = {}
    cancelListRequest()
    await loadSchema()
    const shouldQuery = !editTabPayload.value
      && (schema.value?.features?.initialQuery !== false || hasExplicitTabFilters())
    await loadRuntimeAfterSchema(shouldQuery)
  }
)

watch(
  () => props.localRows,
  (nextRows) => {
    if (props.playgroundMode) {
      localSandboxRows.value = (nextRows || []).map((row) => ({ ...row }))
    }
  }
)

watch(
  filters,
  () => {
    if (!suppressFilterWatch) {
      emitFilters()
    }
  },
  { deep: true }
)

function applyLoadedSchema(nextSchema: FlowDeskPageSchema, resetViewState: boolean) {
  if (resetViewState) {
    resetFeatureDescriptionState()
    remoteOptionPrefetchReady.value = false
    emptyState.value = null
    temporaryFreezeLeft.value = null
    temporaryFreezeRight.value = null
  }
  schema.value = nextSchema
  if (resetViewState) {
    setInitialQueryEmptyState(schema.value)
    pagination.pageSize = schema.value.table.pagination.pageSize
  }
  pruneUnknownFilters()
  initDefaults()
}

async function revalidateSchemaInBackground(baselineSerialized: string) {
  if (props.playgroundMode || !props.schemaApi) {
    return
  }
  schemaAbortController?.abort()
  const abortController = new AbortController()
  schemaAbortController = abortController
  const requestSequence = ++schemaRequestSequence
  try {
    const data = await requestJson<{ schema: FlowDeskPageSchema }>(props.schemaApi, {
      signal: abortController.signal
    })
    if (requestSequence !== schemaRequestSequence || componentUnmounted) {
      return
    }
    const freshSchema = data.schema as FlowDeskPageSchema
    const freshSerialized = writeCachedPageSchema(
      resolvePageSchemaCacheScope(props.subjectCacheKey),
      props.schemaApi,
      freshSchema
    )
    if (freshSerialized !== baselineSerialized) {
      applyLoadedSchema(freshSchema, false)
    }
  } catch {
    // Keep the hydrated cached schema usable when background revalidation is aborted or transiently fails.
  } finally {
    if (schemaAbortController === abortController) {
      schemaAbortController = null
    }
  }
}

async function loadSchema() {
  if (props.initialSchema && (props.playgroundMode || schema.value === null)) {
    applyLoadedSchema(props.initialSchema, true)
    return
  }

  schemaAbortController?.abort()
  const abortController = new AbortController()
  schemaAbortController = abortController
  const requestSequence = ++schemaRequestSequence
  loading.value = true
  error.value = ''
  pagination.hasMore = false
  try {
    const data = await requestJson<{ schema: FlowDeskPageSchema }>(props.schemaApi, {
      signal: abortController.signal
    })
    if (requestSequence !== schemaRequestSequence) {
      return
    }
    const freshSchema = data.schema as FlowDeskPageSchema
    if (!props.playgroundMode) {
      writeCachedPageSchema(
        resolvePageSchemaCacheScope(props.subjectCacheKey),
        props.schemaApi,
        freshSchema
      )
    }
    applyLoadedSchema(freshSchema, true)
  } catch (err) {
    if (requestSequence === schemaRequestSequence && !isAbortError(err) && !isAuthExpiredError(err)) {
      error.value = flowDeskErrorMessage(err, '加载 Schema 失败')
      flowDeskMessage.error(error.value)
    }
  } finally {
    if (requestSequence === schemaRequestSequence) {
      loading.value = false
    }
    if (schemaAbortController === abortController) {
      schemaAbortController = null
    }
  }
}

/** Start schema-dependent data immediately while optional user preferences load independently. */
async function loadRuntimeAfterSchema(queryRows: boolean) {
  // A skipped initial query has no loadRows finally block to release deferred sources.
  if (!queryRows) remoteOptionPrefetchReady.value = true
  const rowsPromise = queryRows ? loadRows(1) : Promise.resolve()
  await Promise.all([
    rowsPromise,
    loadPreferences(),
    loadFeatureDescriptionPreference()
  ])
}

async function loadRows(page = pagination.page) {
  if (!schema.value || embeddedPageForm.value) {
    return
  }

  if (props.playgroundMode) {
    // Playground 沙盒模式下全部查询在内存中执行，避免发出真实请求或触发取消信标。
    const currentSchema = schema.value
    const requestSequence = ++listRequestSequence
    loading.value = true
    error.value = ''
    emptyState.value = null
    try {
      const requestFilters = buildSearchRequestValues(currentSchema.filters, filters, fullySelectedFilterKeys.value)
      const listResult = executePlaygroundQuery(currentSchema, localSandboxRows.value, {
        filters: requestFilters,
        page: clientResultMode.value ? 1 : page,
        pageSize: pagination.pageSize,
        sortField: sortState.key,
        sortOrder: sortState.order
      })
      if (clientResultMode.value) {
        const nextRowStore = new DataGridRowStore<Record<string, unknown>>({
          rowKey: currentSchema.table.rowKey
        })
        nextRowStore.ingestChunk(listResult.rows)
        const previousRowStore = rowStore
        rowStore = nextRowStore
        if (!await applyActiveClientSort(nextRowStore, currentSchema, requestSequence)) {
          return
        }
        rows.value = nextRowStore.toDisplayRows()
        previousRowStore?.dispose()
      } else {
        rows.value = listResult.rows
        rowStore?.dispose()
        rowStore = null
      }
      pagination.page = listResult.pagination.page
      pagination.pageSize = listResult.pagination.pageSize
      pagination.total = listResult.pagination.total
      pagination.hasMore = listResult.pagination.hasMore
      resultFilterSnapshot = {
        values: JSON.parse(JSON.stringify(requestFilters)) as Record<string, unknown>,
        normalized: JSON.stringify(normalizeSearchFilters(currentSchema.filters, requestFilters))
      }
      emitFilters()
    } finally {
      if (requestSequence === listRequestSequence) {
        loading.value = false
        streamingProgress.value = null
        remoteOptionPrefetchReady.value = true
      }
    }
    return
  }

  loading.value = true
  streamingProgress.value = null
  error.value = ''
  emptyState.value = null

  const requestSequence = ++listRequestSequence
  listAbortController?.abort()
  listAbortController = null
  const requestId = await serverQueryHandoff.replace(cancelServerQuery)
  if (!requestId || requestSequence !== listRequestSequence) {
    return
  }
  const abortController = new AbortController()
  listAbortController = abortController
  try {
    const currentSchema = schema.value
    const requestFilters = buildSearchRequestValues(currentSchema.filters, filters, fullySelectedFilterKeys.value)
    type ListData = {
      columns?: FlowDeskColumn[]
      rows?: Array<Record<string, unknown>>
      summary?: Record<string, unknown>
      emptyState?: FlowDeskEmptyState
      pagination?: {
        page?: number
        pageSize?: number
        total?: number
        hasMore?: boolean
      }
    }
    const chunkSizeValue = Number(currentSchema.table.pagination.chunkSize || 0)
    const chunkSize = clientResultMode.value && Number.isFinite(chunkSizeValue) && chunkSizeValue > 0
      ? Math.max(1, Math.round(chunkSizeValue))
      : 0
    const params = {
      ...requestFilters,
      __fd_filters: JSON.stringify(normalizeSearchFilters(currentSchema.filters, requestFilters)),
      ...(!clientResultMode.value ? {
        page,
        pageSize: pagination.pageSize
      } : {}),
      ...(chunkSize > 0 ? {
        __fd_chunked: 1,
        __fd_chunk_size: chunkSize
      } : {}),
      __fd_request_id: requestId,
      ...(serverSortEnabled.value && (sortRules.value.length > 0 || (sortState.key && sortState.order)) ? {
        sort_field: sortState.key,
        sort_order: sortState.order,
        ...(sortRules.value.length > 1 ? { sort_rules: JSON.stringify(sortRules.value) } : {})
      } : {})
    }
    // Freeze the request inputs before awaiting the response: filter controls may change meanwhile.
    const queryFilterSnapshot = {
      values: JSON.parse(JSON.stringify(requestFilters)) as Record<string, unknown>,
      normalized: params.__fd_filters
    }
    if (chunkSize > 0) {
      type ChunkFrame =
        | { type: 'meta'; ret: number; msg?: string; content?: ListData }
        | { type: 'rows'; columns?: string[]; rows?: Array<Record<string, unknown>> }
        | { type: 'done' }
      let meta: ListData | null = null
      let rowsetColumns: string[] | null = null
      const nextRowStore = new DataGridRowStore<Record<string, unknown>>({
        rowKey: currentSchema.table.rowKey
      })
      let completed = false
      let columnsApplied = false
      let firstChunkPainted = false
      let expectedTotal = -1
      const hasClientSortPending = currentSchema.table.sort?.mode !== 'server'
        && Boolean(sortState.key && sortState.order)

      await requestNdjson<ChunkFrame>(props.listApi || currentSchema.api.list, {
        params,
        signal: abortController.signal
      }, (frame) => {
        if (requestSequence !== listRequestSequence) {
          return
        }
        if (frame.type === 'meta') {
          if (frame.ret !== 1) {
            throw new Error(frame.msg || '加载列表失败，请稍后重试')
          }
          meta = frame.content || {}
          expectedTotal = typeof meta.pagination?.total === 'number' ? meta.pagination.total : -1
          nextRowStore.setSummary(normalizeReportSummary(meta.summary))
        } else if (frame.type === 'rows') {
          nextRowStore.ingestChunk(hydrateRowset(frame, rowsetColumns))
          if (Array.isArray(frame.columns)) {
            rowsetColumns = frame.columns
          }
          if (!firstChunkPainted && !hasClientSortPending && nextRowStore.size > 0 && expectedTotal > nextRowStore.size) {
            const responseMeta = meta as ListData | null
            if (responseMeta && Array.isArray(responseMeta.columns) && responseMeta.columns.length && !columnsApplied) {
              applyDynamicColumns(responseMeta.columns)
              columnsApplied = true
            }
            if (responseMeta) {
              emptyState.value = normalizeEmptyState(responseMeta.emptyState)
            }
            rows.value = nextRowStore.toDisplayRows()
            loading.value = false
            firstChunkPainted = true
            streamingProgress.value = { loaded: nextRowStore.size, total: expectedTotal }
          } else if (firstChunkPainted) {
            streamingProgress.value = { loaded: nextRowStore.size, total: expectedTotal }
          }
        } else if (frame.type === 'done') {
          completed = true
        }
      })
      if (requestSequence !== listRequestSequence) {
        return
      }
      if (!completed || !meta) {
        throw new Error('分片响应未完整结束')
      }
      const responseMeta = meta as ListData
      const total = typeof responseMeta.pagination?.total === 'number' ? responseMeta.pagination.total : nextRowStore.size
      if (nextRowStore.size !== total) {
        throw new Error(`分片数据校验失败：应加载 ${total} 行，实际 ${nextRowStore.size} 行`)
      }
      if (Array.isArray(responseMeta.columns) && responseMeta.columns.length && !columnsApplied) {
        applyDynamicColumns(responseMeta.columns)
      }
      const previousRowStore = rowStore
      rowStore = nextRowStore
      emptyState.value = normalizeEmptyState(responseMeta.emptyState)
      if (!await applyActiveClientSort(nextRowStore, currentSchema, requestSequence)) {
        return
      }
      streamingProgress.value = null
      rows.value = nextRowStore.toDisplayRows()
      previousRowStore?.dispose()
      pagination.page = 1
      pagination.pageSize = chunkSize
      pagination.total = total
      pagination.hasMore = false
    } else {
      const data = await requestJson<ListData>(props.listApi || currentSchema.api.list, {
        params,
        signal: abortController.signal
      })
      if (requestSequence !== listRequestSequence) {
        return
      }
      if (Array.isArray(data.columns) && data.columns.length) {
        applyDynamicColumns(data.columns)
      }
      emptyState.value = normalizeEmptyState(data.emptyState)
      if (clientResultMode.value) {
        const nextRowStore = new DataGridRowStore<Record<string, unknown>>({
          rowKey: currentSchema.table.rowKey
        })
        const responseRows = data.rows || []
        const summary = normalizeReportSummary(data.summary)
          || responseRows.find((row) => isLegacySummaryRow(row, currentSchema.table.rowKey))
          || null
        const detailRows = responseRows.filter((row) => (
          row !== summary && !isLegacySummaryRow(row, currentSchema.table.rowKey)
        ))
        nextRowStore.ingestChunk(detailRows)
        nextRowStore.setSummary(summary)
        const previousRowStore = rowStore
        rowStore = nextRowStore
        if (!await applyActiveClientSort(nextRowStore, currentSchema, requestSequence)) {
          return
        }
        rows.value = nextRowStore.toDisplayRows()
        previousRowStore?.dispose()
      } else {
        const responseRows = data.rows || []
        const summary = normalizeReportSummary(data.summary)
          || responseRows.find((row) => isLegacySummaryRow(row, currentSchema.table.rowKey))
          || null
        const detailRows = responseRows.filter((row) => (
          row !== summary && !isLegacySummaryRow(row, currentSchema.table.rowKey)
        ))
        rows.value = summary ? [summary, ...detailRows] : detailRows
        rowStore?.dispose()
        rowStore = null
      }
      pagination.page = data.pagination?.page || page
      pagination.pageSize = data.pagination?.pageSize || pagination.pageSize
      pagination.total = typeof data.pagination?.total === 'number' ? data.pagination.total : rows.value.length
      pagination.hasMore = data.pagination?.hasMore === true
    }
    resultFilterSnapshot = queryFilterSnapshot
    emitFilters()
    syncActivePageContext()
  } catch (err) {
    if (requestSequence === listRequestSequence && !isAbortError(err) && !isAuthExpiredError(err) && !isQueryCancelledError(err)) {
      error.value = flowDeskErrorMessage(err, '加载数据失败')
      // Only toast when this tab is still active so backgrounded tabs never pollute the newly opened tab.
      if (pageActive.value) {
        flowDeskMessage.error(error.value)
      }
      rows.value = []
      resultFilterSnapshot = null
      emptyState.value = null
      pagination.total = 0
      pagination.hasMore = false
    }
  } finally {
    if (requestSequence === listRequestSequence) {
      loading.value = false
      streamingProgress.value = null
      // Failed initial queries also settle the page lifecycle; option loading must remain retryable afterwards.
      remoteOptionPrefetchReady.value = true
    }
    if (listAbortController === abortController) {
      listAbortController = null
    }
    serverQueryHandoff.release(requestId)
  }
}

/**
 * Restore report objects from the compact aligned-array NDJSON format while
 * preserving object-row compatibility with older FlowDesk backends.
 */
function applyRankInStore(store: DataGridRowStore<Record<string, unknown>>, rankKey?: string) {
  const key = String(rankKey || '').trim()
  if (!key) {
    return
  }
  store.forEachRow((row, index) => {
    row[key] = index + 1
  })
}

async function applyActiveClientSort(
  store: DataGridRowStore<Record<string, unknown>>,
  currentSchema: FlowDeskPageSchema,
  requestSequence: number
) {
  if (currentSchema.table.sort?.mode === 'server') {
    return requestSequence === listRequestSequence && rowStore === store
  }
  const resolved = resolveActiveSortRules(currentSchema.table.columns)
  if (!resolved.length) {
    return requestSequence === listRequestSequence && rowStore === store
  }
  const group = currentSchema.table.sort?.group
  const plan = createMultiReportRowSortPlan(
    group && group.keys.length > 0 ? store.rows() : [],
    resolved,
    group
  )
  const applied = await store.sortBy(plan.select, plan.compare)
  if (applied) {
    applyRankInStore(store, currentSchema.table.sort?.rankKey)
  }
  return applied && requestSequence === listRequestSequence && rowStore === store
}

function cancelListRequest(markPending = false) {
  const wasInFlight = loading.value || listAbortController !== null
  listRequestSequence += 1
  loading.value = false
  streamingProgress.value = null
  if (markPending && wasInFlight && pendingReloadOnActivate === 'none') {
    pendingReloadOnActivate = 'rows'
  }
  listAbortController?.abort()
  listAbortController = null
  const activeServerRequestId = serverQueryHandoff.current()
  if (activeServerRequestId) {
    if (!props.playgroundMode) {
      beaconCancelServerQuery(activeServerRequestId)
    }
    serverQueryHandoff.release(activeServerRequestId)
  }
}

function cancelSchemaRequest(markPending = false) {
  const wasInFlight = schemaAbortController !== null
  schemaRequestSequence += 1
  if (markPending && wasInFlight) {
    pendingReloadOnActivate = 'schema'
  }
  schemaAbortController?.abort()
  schemaAbortController = null
}

function handlePageHide() {
  const activeServerRequestId = serverQueryHandoff.current()
  if (activeServerRequestId && !props.playgroundMode) {
    beaconCancelServerQuery(activeServerRequestId)
  }
}

function applyDynamicColumns(columns: FlowDeskColumn[]) {
  if (!schema.value) {
    return
  }
  /* Report responses own data columns only; schema-declared row actions remain stable across every chunk refresh. */
  const actionColumns = schema.value.table.columns.filter((column) => column.type === 'actions')
  const nextColumns = [
    ...columns.filter((column) => column.type !== 'actions'),
    ...actionColumns
  ]
  const previousKeys = schema.value.table.columns.map((column) => column.key).join('|')
  const nextKeys = nextColumns.map((column) => column.key).join('|')
  schema.value.table.columns = nextColumns
  if (previousKeys !== nextKeys) {
    tablePreferences.value = {
      ...tablePreferences.value,
      columns: {
        ...tablePreferences.value.columns,
        orderKeys: [],
        visibleKeys: nextColumns.map((column) => column.key)
      }
    }
  }
}

function initDefaults() {
  if (!schema.value) {
    return
  }
  schema.value.filters.forEach((field) => {
    if (filters[field.key] !== undefined) {
      return
    }
    if (field.defaultValue !== undefined) {
      filters[field.key] = field.defaultValue
    }
    if (field.type === 'sliderRange') {
      filters[field.key] = [field.min ?? 0, field.max ?? 100]
    }
  })
}

function pruneUnknownFilters() {
  if (!schema.value) {
    return
  }
  const validKeys = new Set(schema.value.filters.map((field) => field.key))
  Object.keys(filters).forEach((key) => {
    if (!validKeys.has(key)) {
      delete filters[key]
    }
  })
  emitFilters()
}

function applyTabFilters() {
  const tabFilters = { ...(props.tab?.filters || {}) }
  delete tabFilters.__fd_edit_form_key
  delete tabFilters.__fd_edit_row_key
  delete tabFilters.__fd_edit_row
  delete tabFilters.sourceTabId
  replaceFilters(tabFilters, true)
}

function noop() {}

function replaceFilters(nextFilters: Record<string, unknown>, shouldEmit: boolean) {
  const filterState = { ...nextFilters }
  fullySelectedFilterKeys.value = normalizeFullySelectedFilterKeys(filterState[FULLY_SELECTED_FILTER_KEYS_PARAM])
  delete filterState[FULLY_SELECTED_FILTER_KEYS_PARAM]
  suppressFilterWatch = true
  Object.keys(filters).forEach((key) => delete filters[key])
  Object.assign(filters, filterState)
  if (shouldEmit) {
    emitFilters()
  }
  nextTick(() => {
    suppressFilterWatch = false
  })
}

/** Keep explicit clears in tab state and requests so server defaults cannot reappear on query/reopen. */
function setFilter(key: string, value: unknown) {
  if (value === undefined || value === null) {
    delete filters[key]
    return
  }
  filters[key] = value
}

function normalizeFullySelectedFilterKeys(value: unknown) {
  if (!Array.isArray(value)) {
    return []
  }
  return Array.from(new Set(value.map(String).filter(Boolean)))
}

function setFullySelectedFilterKeys(keys: string[]) {
  const normalized = normalizeFullySelectedFilterKeys(keys)
  if (normalized.join('|') === fullySelectedFilterKeys.value.join('|')) {
    return
  }
  fullySelectedFilterKeys.value = normalized
  emitFilters()
}

function emitFilters() {
  if (!props.tab?.id) {
    return
  }
  const tabFilters = props.tab?.filters || {}
  emit('update-filters', props.tab.id, {
    ...(typeof tabFilters.__fd_edit_form_key === 'string' ? {
      __fd_edit_form_key: tabFilters.__fd_edit_form_key,
      __fd_edit_row_key: tabFilters.__fd_edit_row_key,
      __fd_edit_row: tabFilters.__fd_edit_row,
      sourceTabId: tabFilters.sourceTabId
    } : {}),
    ...(fullySelectedFilterKeys.value.length > 0 ? {
      [FULLY_SELECTED_FILTER_KEYS_PARAM]: fullySelectedFilterKeys.value.slice()
    } : {}),
    ...filters
  })
}

function search() {
  pagination.page = 1
  loadRows(1)
}

function handleGlobalKeydown(event: KeyboardEvent) {
  if (event.key !== 'Enter' || event.defaultPrevented || event.isComposing || loading.value) {
    return
  }
  if (!pageRef.value?.isConnected) {
    return
  }
  if (hasOpenFlowDeskDialog()) {
    return
  }
  event.preventDefault()
  search()
}

function bindGlobalKeydown() {
  if (keydownListenerBound) {
    return
  }
  window.addEventListener('keydown', handleGlobalKeydown)
  keydownListenerBound = true
}

function unbindGlobalKeydown() {
  if (!keydownListenerBound) {
    return
  }
  window.removeEventListener('keydown', handleGlobalKeydown)
  keydownListenerBound = false
}

function resetFilters() {
  fullySelectedFilterKeys.value = []
  Object.keys(filters).forEach((key) => delete filters[key])
  pagination.page = 1
  initDefaults()
  loadRows(1)
}

function changePage(page: number) {
  loadRows(page)
}

function changePageSize(pageSize: number) {
  pagination.page = 1
  pagination.pageSize = pageSize
  loadRows(1)
}

async function handleSortChange(payload: { key: string; order: 'asc' | 'desc' | ''; rules?: ReportSortRule[] }) {
  const nextRules: ReportSortRule[] = Array.isArray(payload.rules)
    ? payload.rules.filter((rule) => Boolean(rule.key) && (rule.order === 'asc' || rule.order === 'desc'))
    : (payload.key && (payload.order === 'asc' || payload.order === 'desc')
        ? [{ key: payload.key, order: payload.order }]
        : [])
  sortRules.value = nextRules
  sortState.key = nextRules[0]?.key || ''
  sortState.order = nextRules[0]?.order || ''
  pagination.page = 1
  if (serverSortEnabled.value) {
    await loadRows(1)
    return
  }
  if (!rowStore || schema.value?.table.kind !== 'data') {
    return
  }
  const resolved = resolveActiveSortRules(schema.value.table.columns)
  if (!resolved.length) {
    rowStore.resetOrder()
    applyRankInStore(rowStore, schema.value.table.sort?.rankKey)
    rows.value = rowStore.toDisplayRows()
    return
  }
  const group = schema.value.table.sort?.group
  const plan = createMultiReportRowSortPlan(
    group && group.keys.length > 0 ? rowStore.rows() : [],
    resolved,
    group
  )
  const activeStore = rowStore
  const applied = await activeStore.sortBy(plan.select, plan.compare)
  if (applied && rowStore === activeStore) {
    applyRankInStore(activeStore, schema.value.table.sort?.rankKey)
    rows.value = activeStore.toDisplayRows()
  }
}

function openSchemaTab(payload: {
  tabId: string
  title?: string
  filters?: Record<string, unknown>
  replaceFilters?: boolean
  autoSearch?: boolean
}) {
  emit('open-schema-tab', {
    ...payload,
    sourceTabId: props.tab?.id
  })
}

function openSchemaFormTab(payload: {
  tabId: string
  title: string
  formKey: string
  rowKey: string
  row: Record<string, unknown>
}) {
  emit('open-schema-form-tab', {
    ...payload,
    sourceTabId: props.tab?.id
  })
}

function setInitialQueryEmptyState(currentSchema: FlowDeskPageSchema) {
  if (currentSchema.features?.initialQuery === false && !currentSchema.ui?.pageForm) {
    const hint = typeof currentSchema.features.initialQueryHint === 'string'
      ? currentSchema.features.initialQueryHint.trim()
      : ''
    emptyState.value = {
      title: '请先设置查询条件',
      description: hint || '设置查询条件后，点击“查询”查看数据。'
    }
  }
}

</script>

<style scoped src="./DeckCoreSchemaPage.css"></style>
