<script setup lang="ts">
/**
 * FlowDesk 在线 Schema Playground 交互页。
 *
 * 采用左右可拖拽分栏，左侧通过 CodeMirror 6 实时编辑 `flowdesk.page.v1` Schema JSON，
 * 右侧由真实的 `DeckCoreSchemaPage` 沙盒模式实时渲染列表、报表、表单联动与多端富文本场景。
 */
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { Check, CheckCircle2, ChevronDown, Copy, Download, FolderOpen, Play, RotateCcw, Search, Sparkles, Wand2, X } from 'lucide-vue-next'
import { readFlowDeskBootstrap } from '../bootstrap'
import DeckCoreTabErrorBoundary from '../components/layout/DeckCoreTabErrorBoundary.vue'
import type { FlowDeskPageSchema } from '../schema/types'
import { copyTextOffline } from '../services/devToolbox'
import { flowDeskMessage } from '../services/flowDeskAlert'
import { flowDeskErrorMessage, requestJson } from '../services/http'
import {
  getPlaygroundPreset,
  PLAYGROUND_PRESETS,
  type PlaygroundPresetKey
} from '../services/playgroundPresets'
import {
  collectPlaygroundSchemaMenuPages,
  generatePlaygroundSampleRows,
  unwrapPlaygroundSchemaResponse,
  validatePlaygroundSchemaJson,
  type PlaygroundSchemaMenuPage
} from '../services/playgroundSimulator'
import { FdButton, FdCodeViewer, FdInput, FdPopover, FdSplitPane, FdTag } from '../ui'

const DeckCoreSchemaPage = defineAsyncComponent(() => import('../components/schema/DeckCoreSchemaPage.vue'))

defineOptions({ name: 'SchemaPlaygroundPage' })

const props = withDefaults(defineProps<{
  initialPreset?: PlaygroundPresetKey
  tab?: {
    id?: string
    filters?: Record<string, unknown>
  }
}>(), {
  initialPreset: 'crud'
})

function cloneValue<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

const initialPresetDef = getPlaygroundPreset(props.initialPreset)
const selectedPresetKey = shallowRef<PlaygroundPresetKey | ''>(initialPresetDef.key)
const selectedRealPageApi = shallowRef<string>('')
const realPagePickerOpen = shallowRef(false)
const realPageSearchQuery = shallowRef('')
const realPageSearchInputRef = ref<{ focus?: () => void } | null>(null)
const loadingRealPage = shallowRef(false)
const loadedRealPageLabel = shallowRef('')
const loadedRealPageSchema = shallowRef<FlowDeskPageSchema | null>(null)
const editorText = shallowRef(JSON.stringify(initialPresetDef.schema, null, 2))
const activeSchema = shallowRef<FlowDeskPageSchema>(cloneValue(initialPresetDef.schema))
const activeRows = shallowRef<Array<Record<string, unknown>>>(cloneValue(initialPresetDef.rows))
const renderRevision = shallowRef(1)
const autoApply = shallowRef(true)
const validationError = shallowRef('')
const hasPendingDraft = shallowRef(false)

let autoApplyTimer: ReturnType<typeof setTimeout> | null = null
let suppressNextEditorWatch = false
let realPageLoadSeq = 0

const realSchemaPages = computed(() => collectPlaygroundSchemaMenuPages(readFlowDeskBootstrap().menus))
const filteredRealPageGroups = computed(() => {
  const kw = realPageSearchQuery.value.trim().toLowerCase()
  const matched = kw
    ? realSchemaPages.value.filter((item) => (
      item.name.toLowerCase().includes(kw)
      || item.group.toLowerCase().includes(kw)
      || item.path.toLowerCase().includes(kw)
      || item.schemaApi.toLowerCase().includes(kw)
    ))
    : realSchemaPages.value
  const groupMap = new Map<string, PlaygroundSchemaMenuPage[]>()
  for (const item of matched) {
    const groupName = item.group || '默认菜单'
    const list = groupMap.get(groupName) || []
    list.push(item)
    groupMap.set(groupName, list)
  }
  return Array.from(groupMap.entries()).map(([group, items]) => ({ group, items }))
})
const activePreset = computed(() => getPlaygroundPreset(selectedPresetKey.value || 'crud'))
const headerSubtitle = computed(() => {
  if (loadedRealPageSchema.value && loadedRealPageLabel.value) {
    return `当前载入真实页面：${loadedRealPageLabel.value}（${selectedRealPageApi.value}）· 本地沙盒模拟数据，不改写线上库`
  }
  return `${activePreset.value.description} · 本地纯内存引擎运行，支持 CRUD / 报表 / 联动 / 富文本实时编辑预览`
})

async function handleRealPagePickerToggle(open: boolean) {
  realPagePickerOpen.value = open
  if (!open) {
    realPageSearchQuery.value = ''
    return
  }
  await nextTick()
  realPageSearchInputRef.value?.focus?.()
}

const validationTagLabel = computed(() => {
  if (validationError.value) {
    return 'Schema 存在错误'
  }
  if (hasPendingDraft.value) {
    return '草稿待应用'
  }
  return '校验通过'
})

function clearAutoApplyTimer() {
  if (autoApplyTimer !== null) {
    clearTimeout(autoApplyTimer)
    autoApplyTimer = null
  }
}

onBeforeUnmount(() => {
  clearAutoApplyTimer()
})

watch(editorText, (nextText) => {
  if (suppressNextEditorWatch) {
    suppressNextEditorWatch = false
    return
  }
  clearAutoApplyTimer()
  autoApplyTimer = setTimeout(() => {
    const validated = validatePlaygroundSchemaJson(nextText)
    if (!validated.valid || !validated.schema) {
      validationError.value = validated.error || 'Schema 校验失败'
      hasPendingDraft.value = false
      return
    }
    validationError.value = ''
    if (autoApply.value) {
      activeSchema.value = cloneValue(validated.schema)
      hasPendingDraft.value = false
      renderRevision.value += 1
      return
    }
    hasPendingDraft.value = true
  }, 320)
})

function selectPreset(key: PlaygroundPresetKey) {
  clearAutoApplyTimer()
  realPageLoadSeq += 1
  loadingRealPage.value = false
  selectedRealPageApi.value = ''
  loadedRealPageLabel.value = ''
  loadedRealPageSchema.value = null
  const preset = getPlaygroundPreset(key)
  const nextJson = JSON.stringify(preset.schema, null, 2)
  selectedPresetKey.value = preset.key
  // 仅当编辑器文本确实发生变更时屏蔽本次赋值触发的 watch；相同文本重置不应吞掉下一次用户输入。
  suppressNextEditorWatch = editorText.value !== nextJson
  editorText.value = nextJson
  activeSchema.value = cloneValue(preset.schema)
  activeRows.value = cloneValue(preset.rows)
  validationError.value = ''
  hasPendingDraft.value = false
  renderRevision.value += 1
}

async function selectRealPage(schemaApiValue: unknown) {
  const api = String(schemaApiValue || '').trim()
  realPagePickerOpen.value = false
  realPageSearchQuery.value = ''
  if (!api) {
    selectPreset('crud')
    return
  }
  const page = realSchemaPages.value.find((item) => item.schemaApi === api)
  if (!page) {
    return
  }
  const seq = ++realPageLoadSeq
  selectedRealPageApi.value = api
  loadingRealPage.value = true
  try {
    const bootstrap = readFlowDeskBootstrap()
    const rawResponse = page.bootstrapSchema
      || bootstrap.schemas?.[api]
      || await requestJson<{ schema?: FlowDeskPageSchema } | FlowDeskPageSchema>(api)
    if (seq !== realPageLoadSeq) {
      return
    }
    const unwrapped = unwrapPlaygroundSchemaResponse(rawResponse)
    const validated = validatePlaygroundSchemaJson(JSON.stringify(unwrapped))
    if (!validated.valid || !validated.schema) {
      throw new Error(validated.error || '目标页面 Schema 格式异常')
    }
    clearAutoApplyTimer()
    selectedPresetKey.value = ''
    loadedRealPageLabel.value = page.label
    loadedRealPageSchema.value = cloneValue(validated.schema)
    const nextJson = JSON.stringify(validated.schema, null, 2)
    suppressNextEditorWatch = editorText.value !== nextJson
    editorText.value = nextJson
    activeSchema.value = cloneValue(validated.schema)
    activeRows.value = generatePlaygroundSampleRows(validated.schema, 8)
    validationError.value = ''
    hasPendingDraft.value = false
    renderRevision.value += 1
    flowDeskMessage.success(`已载入真实页面「${page.name}」Schema，已自动生成沙盒模拟数据`)
  } catch (err) {
    if (seq === realPageLoadSeq) {
      flowDeskMessage.error(flowDeskErrorMessage(err, `载入页面「${page.name}」Schema 失败`))
    }
  } finally {
    if (seq === realPageLoadSeq) {
      loadingRealPage.value = false
    }
  }
}

function resetPreset() {
  if (loadedRealPageSchema.value && loadedRealPageLabel.value) {
    clearAutoApplyTimer()
    const baseSchema = cloneValue(loadedRealPageSchema.value)
    const nextJson = JSON.stringify(baseSchema, null, 2)
    suppressNextEditorWatch = editorText.value !== nextJson
    editorText.value = nextJson
    activeSchema.value = baseSchema
    activeRows.value = generatePlaygroundSampleRows(baseSchema, 8)
    validationError.value = ''
    hasPendingDraft.value = false
    renderRevision.value += 1
    flowDeskMessage.success(`已重置为页面原始 Schema：${loadedRealPageLabel.value}`)
    return
  }
  selectPreset(selectedPresetKey.value || 'crud')
  flowDeskMessage.success(`已重置为范例：${activePreset.value.title}`)
}

function applyEditorSchema() {
  clearAutoApplyTimer()
  const validated = validatePlaygroundSchemaJson(editorText.value)
  if (!validated.valid || !validated.schema) {
    validationError.value = validated.error || 'Schema 校验失败'
    flowDeskMessage.error(validationError.value)
    return
  }
  validationError.value = ''
  hasPendingDraft.value = false
  activeSchema.value = cloneValue(validated.schema)
  renderRevision.value += 1
  flowDeskMessage.success('已应用最新 Schema 并刷新预览')
}

function formatEditorJson() {
  try {
    const parsed = JSON.parse(editorText.value)
    editorText.value = JSON.stringify(parsed, null, 2)
    flowDeskMessage.success('已格式化 Schema JSON')
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err)
    validationError.value = `JSON 语法错误：${msg}`
    flowDeskMessage.error(validationError.value)
  }
}

async function copySchemaJson() {
  const ok = await copyTextOffline(editorText.value)
  if (ok) {
    flowDeskMessage.success('Schema JSON 已复制到剪贴板')
    return
  }
  flowDeskMessage.error('复制失败，请手动全选复制')
}

function downloadSchemaJson() {
  const pageKey = activeSchema.value.page.key || selectedPresetKey.value
  const blob = new Blob([editorText.value], { type: 'application/json;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `flowdesk-${pageKey}.schema.json`
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
  flowDeskMessage.success('已导出 Schema JSON 文件')
}

function handleSandboxNavigate(payload: { tabId: string; title?: string }) {
  flowDeskMessage.info(`沙盒内模拟跳转页面：${payload.title || payload.tabId}`)
}

function handleSandboxEditTab(payload: { title: string }) {
  flowDeskMessage.info(`沙盒内模拟打开编辑页签：${payload.title}`)
}

function handleSandboxFormExt(payload: { title: string }) {
  flowDeskMessage.info(`沙盒内模拟打开扩展表单：${payload.title}`)
}
</script>

<template>
  <section
    class="fd-playground-page"
    data-fd-schema-playground
  >
    <header class="fd-playground-page__header">
      <div class="fd-playground-page__title-block">
        <div class="fd-playground-page__heading">
          <Sparkles
            :size="16"
            class="fd-playground-page__icon"
            aria-hidden="true"
          />
          <h2 class="fd-playground-page__title">
            Schema Playground 交互沙盒
          </h2>
          <FdTag
            :variant="validationError ? 'danger' : (hasPendingDraft ? 'warning' : 'success')"
            size="sm"
            data-fd-playground-validation
          >
            <CheckCircle2
              v-if="!validationError && !hasPendingDraft"
              :size="12"
              aria-hidden="true"
            />
            <span>{{ validationTagLabel }}</span>
          </FdTag>
        </div>
        <p class="fd-playground-page__subtitle">
          {{ headerSubtitle }}
        </p>
      </div>

      <div class="fd-playground-page__toolbar">
        <div
          class="fd-playground-page__presets"
          role="group"
          aria-label="内置 Schema 范例与真实页面切换"
        >
          <FdPopover
            v-if="realSchemaPages.length > 0"
            :open="realPagePickerOpen"
            align="start"
            :width="360"
            @update:open="handleRealPagePickerToggle($event ?? false)"
          >
            <template #trigger>
              <button
                type="button"
                class="fd-playground-page__real-trigger"
                :class="{ 'is-active': Boolean(selectedRealPageApi) }"
                :disabled="loadingRealPage"
                data-fd-playground-real-page
              >
                <FolderOpen :size="13" class="fd-playground-page__real-icon" aria-hidden="true" />
                <span class="fd-playground-page__real-label">
                  {{ loadingRealPage ? '正在载入页面 Schema...' : (loadedRealPageLabel || '载入后台真实页面...') }}
                </span>
                <span
                  v-if="selectedRealPageApi && !loadingRealPage"
                  role="button"
                  tabindex="0"
                  class="fd-playground-page__real-clear"
                  aria-label="切回默认范例"
                  @click.stop="selectRealPage('')"
                  @keydown.enter.prevent.stop="selectRealPage('')"
                >
                  <X :size="12" aria-hidden="true" />
                </span>
                <ChevronDown :size="13" class="fd-playground-page__real-arrow" aria-hidden="true" />
              </button>
            </template>
            <div class="fd-playground-picker">
              <div class="fd-playground-picker__search">
                <Search :size="13" class="fd-playground-picker__search-icon" aria-hidden="true" />
                <FdInput
                  ref="realPageSearchInputRef"
                  v-model="realPageSearchQuery"
                  size="sm"
                  placeholder="搜索页面名 / 菜单分组 / 路径..."
                  clearable
                />
              </div>
              <div class="fd-playground-picker__list" role="listbox" aria-label="后台真实页面列表">
                <div v-if="filteredRealPageGroups.length === 0" class="fd-playground-picker__empty">
                  未找到匹配的后台页面
                </div>
                <div
                  v-for="section in filteredRealPageGroups"
                  :key="section.group"
                  class="fd-playground-picker__group"
                >
                  <div class="fd-playground-picker__group-title">
                    {{ section.group }}
                  </div>
                  <button
                    v-for="pageItem in section.items"
                    :key="pageItem.schemaApi"
                    type="button"
                    role="option"
                    class="fd-playground-picker__item"
                    :class="{ 'is-selected': pageItem.schemaApi === selectedRealPageApi }"
                    :aria-selected="pageItem.schemaApi === selectedRealPageApi"
                    @click="selectRealPage(pageItem.schemaApi)"
                  >
                    <span class="fd-playground-picker__item-main">
                      <span class="fd-playground-picker__item-name">{{ pageItem.name }}</span>
                      <span class="fd-playground-picker__item-path">{{ pageItem.path || pageItem.schemaApi }}</span>
                    </span>
                    <Check
                      v-if="pageItem.schemaApi === selectedRealPageApi"
                      :size="13"
                      class="fd-playground-picker__item-check"
                      aria-hidden="true"
                    />
                  </button>
                </div>
              </div>
            </div>
          </FdPopover>
          <FdButton
            v-for="preset in PLAYGROUND_PRESETS"
            :key="preset.key"
            :variant="selectedPresetKey === preset.key ? 'primary' : 'default'"
            size="sm"
            :data-fd-playground-preset="preset.key"
            @click="selectPreset(preset.key)"
          >
            {{ preset.title }}
          </FdButton>
        </div>

        <div class="fd-playground-page__actions">
          <FdButton
            variant="default"
            size="sm"
            data-fd-playground-auto-toggle
            @click="autoApply = !autoApply"
          >
            {{ autoApply ? '自动渲染: 开' : '自动渲染: 关' }}
          </FdButton>
          <FdButton
            variant="default"
            size="sm"
            data-fd-playground-format
            @click="formatEditorJson"
          >
            <Wand2
              :size="13"
              aria-hidden="true"
            />
            <span>格式化</span>
          </FdButton>
          <FdButton
            variant="primary"
            size="sm"
            data-fd-playground-apply
            @click="applyEditorSchema"
          >
            <Play
              :size="13"
              aria-hidden="true"
            />
            <span>应用渲染</span>
          </FdButton>
          <FdButton
            variant="default"
            size="sm"
            data-fd-playground-reset
            @click="resetPreset"
          >
            <RotateCcw
              :size="13"
              aria-hidden="true"
            />
            <span>重置</span>
          </FdButton>
          <FdButton
            variant="default"
            size="sm"
            data-fd-playground-copy
            @click="copySchemaJson"
          >
            <Copy
              :size="13"
              aria-hidden="true"
            />
            <span>复制 JSON</span>
          </FdButton>
          <FdButton
            variant="default"
            size="sm"
            data-fd-playground-export
            @click="downloadSchemaJson"
          >
            <Download
              :size="13"
              aria-hidden="true"
            />
            <span>导出</span>
          </FdButton>
        </div>
      </div>
    </header>

    <div class="fd-playground-page__workspace">
      <FdSplitPane
        direction="horizontal"
        :default-sizes="[44, 56]"
        :min-sizes="[28, 30]"
        :max-sizes="[72, 72]"
      >
        <template #first>
          <div class="fd-playground-pane fd-playground-pane--editor">
            <div class="fd-playground-pane__bar">
              <span class="fd-playground-pane__label">
                {{ activePreset.badge }} · flowdesk.page.v1
              </span>
              <span class="fd-playground-pane__meta">
                {{ editorText.length.toLocaleString('zh-CN') }} chars
              </span>
            </div>
            <div
              v-if="validationError"
              class="fd-playground-page__error"
              role="alert"
              data-fd-playground-error
            >
              {{ validationError }}（右侧保持最近一次有效渲染）
            </div>
            <div class="fd-playground-pane__code">
              <FdCodeViewer
                v-model="editorText"
                language="json"
                editable
                foldable
                height="100%"
                :show-toolbar="false"
              />
            </div>
          </div>
        </template>

        <template #second>
          <div class="fd-playground-pane fd-playground-pane--preview">
            <div class="fd-playground-pane__bar">
              <span class="fd-playground-pane__label">
                实时预览 · {{ activeSchema.page.title }}
              </span>
              <span class="fd-playground-pane__meta">
                PageKey: {{ activeSchema.page.key }} · {{ activeRows.length }} 条沙盒数据
              </span>
            </div>
            <div
              class="fd-playground-pane__preview-body"
              data-fd-playground-preview
            >
              <DeckCoreTabErrorBoundary
                :tab-id="`playground-${selectedPresetKey}-${renderRevision}`"
                :tab-title="activeSchema.page.title"
                @reload="applyEditorSchema"
              >
                <DeckCoreSchemaPage
                  :key="renderRevision"
                  schema-api=""
                  :initial-schema="activeSchema"
                  :local-rows="activeRows"
                  playground-mode
                  @open-schema-tab="handleSandboxNavigate"
                  @open-edit-tab="handleSandboxEditTab"
                  @open-form-ext-tab="handleSandboxFormExt"
                />
              </DeckCoreTabErrorBoundary>
            </div>
          </div>
        </template>
      </FdSplitPane>
    </div>
  </section>
</template>

<style scoped>
.fd-playground-page {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  gap: 10px;
  padding: 12px 16px;
  background: var(--fd-bg-canvas);
  color: var(--fd-text-primary);
  box-sizing: border-box;
}

.fd-playground-page__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px 16px;
  padding: 10px 14px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
}

.fd-playground-page__title-block {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 260px;
}

.fd-playground-page__heading {
  display: flex;
  align-items: center;
  gap: 8px;
}

.fd-playground-page__icon {
  color: var(--fd-primary);
  flex-shrink: 0;
}

.fd-playground-page__title {
  margin: 0;
  font-size: var(--fd-font-size-md);
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-playground-page__subtitle {
  margin: 0;
  font-size: var(--fd-font-size-xs);
  color: var(--fd-text-secondary);
}

.fd-playground-page__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.fd-playground-page__presets,
.fd-playground-page__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.fd-playground-page__real-trigger {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  width: 248px;
  height: var(--fd-control-height-sm, 28px);
  padding: 0 8px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font-size: var(--fd-font-size-xs);
  cursor: pointer;
  transition: border-color 0.14s ease, background-color 0.14s ease;
}

.fd-playground-page__real-trigger:hover:not(:disabled) {
  border-color: var(--fd-primary);
}

.fd-playground-page__real-trigger.is-active {
  border-color: var(--fd-primary);
  background: color-mix(in srgb, var(--fd-primary) 8%, var(--fd-bg-surface));
}

.fd-playground-page__real-trigger:disabled {
  opacity: 0.6;
  cursor: wait;
}

.fd-playground-page__real-icon,
.fd-playground-page__real-arrow {
  flex: 0 0 auto;
  color: var(--fd-text-muted);
}

.fd-playground-page__real-label {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-playground-page__real-clear {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  border-radius: 999px;
  color: var(--fd-text-muted);
  cursor: pointer;
}

.fd-playground-page__real-clear:hover {
  background: var(--fd-bg-subtle);
  color: var(--fd-text-primary);
}

.fd-playground-picker {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fd-playground-picker__search {
  display: flex;
  align-items: center;
  gap: 6px;
}

.fd-playground-picker__search-icon {
  flex: 0 0 auto;
  color: var(--fd-text-muted);
}

.fd-playground-picker__list {
  max-height: 320px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding-right: 2px;
}

.fd-playground-picker__empty {
  padding: 20px 8px;
  text-align: center;
  font-size: var(--fd-font-size-xs);
  color: var(--fd-text-muted);
}

.fd-playground-picker__group {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fd-playground-picker__group-title {
  padding: 3px 6px;
  font-size: 11px;
  font-weight: 600;
  color: var(--fd-text-muted);
}

.fd-playground-picker__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  padding: 6px 8px;
  border: 0;
  border-radius: var(--fd-radius-sm);
  background: transparent;
  color: var(--fd-text-primary);
  text-align: left;
  cursor: pointer;
  transition: background-color 0.12s ease;
}

.fd-playground-picker__item:hover {
  background: var(--fd-bg-subtle);
}

.fd-playground-picker__item.is-selected {
  background: color-mix(in srgb, var(--fd-primary) 12%, transparent);
  color: var(--fd-primary);
}

.fd-playground-picker__item-main {
  display: flex;
  flex-direction: column;
  min-width: 0;
  gap: 1px;
}

.fd-playground-picker__item-name {
  font-size: var(--fd-font-size-xs);
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-playground-picker__item-path {
  font-size: 11px;
  color: var(--fd-text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-playground-picker__item-check {
  flex: 0 0 auto;
  color: var(--fd-primary);
}

.fd-playground-page__workspace {
  flex: 1 1 0;
  min-height: 420px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  overflow: hidden;
}

.fd-playground-pane {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.fd-playground-pane__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 12px;
  border-bottom: 1px solid var(--fd-border-default);
  background: var(--fd-bg-subtle);
  flex-shrink: 0;
}

.fd-playground-pane__label {
  font-size: var(--fd-font-size-xs);
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-playground-pane__meta {
  font-size: var(--fd-font-size-xs);
  color: var(--fd-text-muted);
  font-family: var(--fd-font-mono);
}

.fd-playground-page__error {
  padding: 8px 12px;
  border-bottom: 1px solid var(--fd-danger-soft);
  background: var(--fd-danger-soft);
  color: var(--fd-danger-text);
  font-size: var(--fd-font-size-xs);
  flex-shrink: 0;
}

.fd-playground-pane__code {
  flex: 1 1 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.fd-playground-pane__preview-body {
  flex: 1 1 0;
  min-height: 0;
  overflow: auto;
  background: var(--fd-bg-canvas);
}
</style>
