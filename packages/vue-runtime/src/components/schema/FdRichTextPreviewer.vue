<script setup lang="ts">
/**
 * Multi-device rich text previewer with sandboxed iframe rendering, skin switching,
 * layout safety linting, and HTML/plain-text inspection.
 */
import { computed, onBeforeUnmount, onMounted, shallowRef, useTemplateRef, watch } from 'vue'
import { Check, ChevronDown, ChevronRight, Copy, Maximize2, Minimize2, Minus, Monitor, Printer, RotateCw, ShieldCheck } from 'lucide-vue-next'
import { FdButton, FdInput, FdSelect, FdTag } from '../../ui'
import {
  buildPreviewSrcdoc,
  devicePresets,
  lintRichTextLayout,
  resolveDeviceDimensions,
  summarizeRichText,
  type RichTextPreviewSkin
} from '../../services/richTextPreview'
import { openCleanPrintWindow } from '../../services/printExport'

defineOptions({ name: 'FdRichTextPreviewer' })

const props = withDefaults(defineProps<{
  html: string
  title?: string
  previewUrl?: string
  initialPreset?: string
  compact?: boolean
  showWindowControls?: boolean
  maximized?: boolean
  minimized?: boolean
}>(), {
  title: '多设备预览',
  initialPreset: 'pc',
  compact: false,
  showWindowControls: false,
  maximized: false,
  minimized: false
})

const emit = defineEmits<{
  'toggle-maximize': []
  'toggle-minimize': []
}>()

const presetId = shallowRef(props.initialPreset)
const rotated = shallowRef(false)
const customWidth = shallowRef<string | number | undefined>(640)
const customHeight = shallowRef<string | number | undefined>(480)
const zoom = shallowRef('fit')
const skin = shallowRef<RichTextPreviewSkin>('light')
const mode = shallowRef('render')
const lintOpen = shallowRef(false)
const copyStatus = shallowRef('')

const stage = useTemplateRef<HTMLDivElement>('stage')
const stageWidth = shallowRef(680)
const stageHeight = shallowRef(560)

let observer: ResizeObserver | undefined
let copyTimer: ReturnType<typeof setTimeout> | undefined

const presets = [
  ...devicePresets.map((preset) => ({ label: preset.label, value: preset.id })),
  { label: '自定义', value: 'custom' }
]
const zoomOptions = [
  { label: '自适应', value: 'fit' },
  { label: '50%', value: '0.5' },
  { label: '75%', value: '0.75' },
  { label: '100%', value: '1' },
  { label: '125%', value: '1.25' },
  { label: '150%', value: '1.5' },
  { label: '200%', value: '2' }
]
const skinOptions = [
  { label: '明亮', value: 'light' },
  { label: '深色', value: 'dark' },
  { label: '游戏深色', value: 'game-dark' }
]
const modes = [
  { id: 'render', label: '渲染预览' },
  { id: 'source', label: 'HTML 源码' },
  { id: 'text', label: '纯文本统计' }
]

const dimensions = computed(() =>
  resolveDeviceDimensions(presetId.value, rotated.value, Number(customWidth.value), Number(customHeight.value))
)
const srcdoc = computed(() => buildPreviewSrcdoc(props.html, { ...dimensions.value, skin: skin.value }))
const issues = computed(() => lintRichTextLayout(props.html, dimensions.value.width))
const summary = computed(() => summarizeRichText(props.html))

const scale = computed(() => {
  if (zoom.value !== 'fit') {
    return Math.max(0.5, Math.min(2, Number(zoom.value)))
  }
  const availW = Math.max(120, stageWidth.value - 32)
  const availH = Math.max(120, stageHeight.value - 32)
  const widthRatio = availW / dimensions.value.width
  const heightRatio = availH / dimensions.value.height
  return Math.max(0.05, Math.min(2, widthRatio, heightRatio))
})

const frameStyle = computed(() => ({
  width: `${dimensions.value.width}px`,
  height: `${dimensions.value.height}px`,
  transform: `scale(${scale.value})`
}))

const footprintStyle = computed(() => ({
  width: `${dimensions.value.width * scale.value}px`,
  height: `${dimensions.value.height * scale.value}px`
}))

const stats = computed(() => [
  { label: '字符', value: summary.value.charCount },
  { label: '词（按空白分隔）', value: summary.value.wordCount },
  { label: '图片', value: summary.value.imageCount },
  { label: '链接', value: summary.value.linkCount }
])

watch(
  presetId,
  () => {
    skin.value = dimensions.value.defaultSkin
    rotated.value = false
  },
  { immediate: true }
)

watch(
  () => props.previewUrl,
  () => {
    copyStatus.value = ''
  }
)

function selectPreset(value: string | number | null | undefined) {
  presetId.value = String(value ?? 'pc')
}

function selectZoom(value: string | number | null | undefined) {
  zoom.value = String(value ?? 'fit')
}

function selectSkin(value: string | number | null | undefined) {
  if (value === 'light' || value === 'dark' || value === 'game-dark') {
    skin.value = value
  }
}

function measureStage() {
  if (!stage.value || stage.value.clientWidth === 0) {
    return
  }
  stageWidth.value = stage.value.clientWidth
  stageHeight.value = stage.value.clientHeight
}

onMounted(() => {
  measureStage()
  if (typeof ResizeObserver !== 'undefined' && stage.value) {
    observer = new ResizeObserver(measureStage)
    observer.observe(stage.value)
  }
})

onBeforeUnmount(() => {
  observer?.disconnect()
  clearTimeout(copyTimer)
})

async function copyPreviewUrl() {
  if (!props.previewUrl) {
    return
  }
  clearTimeout(copyTimer)
  try {
    await navigator.clipboard.writeText(props.previewUrl)
    copyStatus.value = '已复制'
  } catch {
    copyStatus.value = '复制失败，请检查剪贴板权限'
  }
  copyTimer = setTimeout(() => {
    copyStatus.value = ''
  }, 2500)
}

function handlePrintPreview() {
  const opened = openCleanPrintWindow(props.title, props.html, {
    orientation: rotated.value ? 'landscape' : 'portrait'
  })
  if (!opened) {
    clearTimeout(copyTimer)
    copyStatus.value = '打印窗口被浏览器拦截'
    copyTimer = setTimeout(() => {
      copyStatus.value = ''
    }, 2500)
  }
}
</script>

<template>
  <section
    class="fd-rich-preview"
    :class="{ 'is-compact': compact }"
    :aria-label="title"
  >
    <header class="fd-rich-preview__bar">
      <div class="fd-rich-preview__heading">
        <Monitor :size="16" aria-hidden="true" />
        <strong>{{ title }}</strong>
        <span class="fd-rich-preview__size">{{ dimensions.width }} × {{ dimensions.height }}</span>
      </div>

      <div class="fd-rich-preview__controls">
        <label class="fd-rich-preview__control">
          <span>设备</span>
          <FdSelect
            :model-value="presetId"
            :options="presets"
            size="sm"
            aria-label="预览设备"
            @update:model-value="selectPreset"
          />
        </label>

        <div v-if="presetId === 'custom'" class="fd-rich-preview__custom">
          <FdInput v-model="customWidth" type="number" size="sm" aria-label="自定义宽度" />
          <span>×</span>
          <FdInput v-model="customHeight" type="number" size="sm" aria-label="自定义高度" />
        </div>

        <FdButton
          size="xs"
          variant="ghost"
          :aria-pressed="rotated"
          aria-label="旋转设备"
          @click="rotated = !rotated"
        >
          <RotateCw :size="14" />
          旋转
        </FdButton>

        <label class="fd-rich-preview__control">
          <span>缩放</span>
          <FdSelect
            :model-value="zoom"
            :options="zoomOptions"
            size="sm"
            aria-label="预览缩放"
            @update:model-value="selectZoom"
          />
        </label>

        <label class="fd-rich-preview__control">
          <span>皮肤</span>
          <FdSelect
            :model-value="skin"
            :options="skinOptions"
            size="sm"
            aria-label="预览皮肤"
            @update:model-value="selectSkin"
          />
        </label>
      </div>

      <div class="fd-rich-preview__actions">
        <FdButton
          size="xs"
          variant="ghost"
          data-fd-rich-preview-print
          @click="handlePrintPreview"
        >
          <Printer :size="14" />
          打印 / PDF
        </FdButton>
        <FdButton
          v-if="previewUrl"
          size="xs"
          variant="ghost"
          @click="copyPreviewUrl"
        >
          <Check v-if="copyStatus === '已复制'" :size="14" />
          <Copy v-else :size="14" />
          复制链接
        </FdButton>
        <FdButton
          v-if="showWindowControls"
          size="xs"
          variant="ghost"
          title="最小化预览"
          aria-label="最小化预览"
          @click="emit('toggle-minimize')"
        >
          <Minus :size="14" />
        </FdButton>
        <FdButton
          v-if="showWindowControls"
          size="xs"
          variant="ghost"
          :title="maximized ? '还原窗口' : '最大化窗口'"
          :aria-label="maximized ? '还原窗口' : '最大化窗口'"
          @click="emit('toggle-maximize')"
        >
          <Minimize2 v-if="maximized" :size="14" />
          <Maximize2 v-else :size="14" />
        </FdButton>
        <span v-if="copyStatus" role="status" class="fd-rich-preview__muted">{{ copyStatus }}</span>
      </div>
    </header>

    <div class="fd-rich-preview__tabs" role="group" aria-label="预览模式">
      <FdButton
        v-for="tab in modes"
        :key="tab.id"
        size="xs"
        :variant="mode === tab.id ? 'secondary' : 'ghost'"
        :aria-pressed="mode === tab.id"
        @click="mode = tab.id"
      >
        {{ tab.label }}
      </FdButton>
    </div>

    <div
      v-show="mode === 'render'"
      ref="stage"
      class="fd-rich-preview__stage"
      :class="{ 'is-fit': zoom === 'fit' }"
    >
      <div class="fd-rich-preview__footprint" :style="footprintStyle">
        <div
          class="fd-rich-preview__device"
          :class="{ 'has-notch': dimensions.notch && !rotated }"
          :style="frameStyle"
        >
          <iframe
            class="fd-rich-preview__iframe"
            :title="`${title} · ${presetId}`"
            sandbox="allow-same-origin"
            referrerpolicy="no-referrer"
            :width="dimensions.width"
            :height="dimensions.height"
            :srcdoc="srcdoc"
          />
          <div
            v-if="dimensions.notch && !rotated"
            class="fd-rich-preview__notch"
            aria-hidden="true"
          />
        </div>
      </div>
    </div>

    <pre
      v-if="mode === 'source'"
      class="fd-rich-preview__source"
      tabindex="0"
      aria-label="HTML 源码"
    >{{ html }}</pre>

    <div v-if="mode === 'text'" class="fd-rich-preview__text">
      <dl class="fd-rich-preview__stats">
        <div v-for="stat in stats" :key="stat.label">
          <dt>{{ stat.label }}</dt>
          <dd>{{ stat.value }}</dd>
        </div>
      </dl>
      <pre class="fd-rich-preview__plain">{{ summary.plainText || '暂无文本内容' }}</pre>
    </div>

    <footer class="fd-rich-preview__lint">
      <FdButton
        size="xs"
        variant="ghost"
        :aria-expanded="lintOpen"
        @click="lintOpen = !lintOpen"
      >
        <ChevronDown v-if="lintOpen" :size="14" />
        <ChevronRight v-else :size="14" />
        <ShieldCheck :size="15" />
        布局检查
        <FdTag :variant="issues.length ? 'warning' : 'success'" size="sm">
          {{ issues.length ? `${issues.length} 项提示` : '通过' }}
        </FdTag>
      </FdButton>

      <span class="fd-rich-preview__muted">{{ Math.round(scale * 100) }}% · CSS 像素</span>

      <div v-if="lintOpen" class="fd-rich-preview__issues">
        <p v-if="!issues.length">当前视口未发现布局问题。</p>
        <ul v-else>
          <li v-for="(issue, index) in issues" :key="`${issue.code}-${index}`">
            <FdTag :variant="issue.severity === 'error' ? 'danger' : 'warning'" size="sm">
              {{ issue.severity === 'error' ? '错误' : '注意' }}
            </FdTag>
            <span>
              {{ issue.message }}
              <small>{{ issue.detail }}</small>
            </span>
          </li>
        </ul>
      </div>
    </footer>
  </section>
</template>

<style scoped>
.fd-rich-preview {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  border: 1px solid var(--fd-border-default, #d0d5dd);
  border-radius: 10px;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #182230);
  font-size: 13px;
}

.fd-rich-preview__bar,
.fd-rich-preview__heading,
.fd-rich-preview__controls,
.fd-rich-preview__actions,
.fd-rich-preview__custom,
.fd-rich-preview__tabs,
.fd-rich-preview__lint {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.fd-rich-preview__bar {
  justify-content: space-between;
  padding: 10px 14px;
  background: var(--fd-bg-subtle, #f8fafc);
  border-bottom: 1px solid var(--fd-border-subtle, #eaecf0);
  flex-shrink: 0;
}

.fd-rich-preview__heading {
  flex: 0 0 auto;
}

.fd-rich-preview__controls {
  flex: 1 1 auto;
}

.fd-rich-preview__actions {
  margin-left: auto;
  flex-shrink: 0;
}

.fd-rich-preview__size {
  font-variant-numeric: tabular-nums;
  color: var(--fd-text-muted, #667085);
  font-size: 12px;
}

.fd-rich-preview__control {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
  color: var(--fd-text-secondary, #475467);
}

.fd-rich-preview__control :deep(.fd-ui-select-trigger) {
  min-width: 92px;
}

.fd-rich-preview__custom {
  width: 180px;
  flex-wrap: nowrap;
}

.fd-rich-preview__custom > * {
  min-width: 0;
}

.fd-rich-preview__tabs {
  padding: 8px 16px;
  border-block: 1px solid var(--fd-border-subtle, #eaecf0);
}

.fd-rich-preview__stage {
  flex: 1 1 auto;
  min-height: 260px;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: auto;
  padding: 16px;
  box-sizing: border-box;
  background: var(--fd-bg-canvas, #f3f5f8);
}

.fd-rich-preview__stage.is-fit {
  overflow: hidden;
}

.fd-rich-preview__footprint {
  position: relative;
  flex-shrink: 0;
  margin: auto;
}

.fd-rich-preview__device {
  position: relative;
  transform-origin: top left;
  outline: 1px solid var(--fd-border-default, #d0d5dd);
  background: var(--fd-bg-elevated, #ffffff);
}

.fd-rich-preview__iframe {
  display: block;
  border: 0;
  background: var(--fd-bg-surface, #ffffff);
}

.has-notch {
  border-radius: 24px;
  overflow: hidden;
}

.fd-rich-preview__notch {
  position: absolute;
  top: 0;
  left: 50%;
  transform: translateX(-50%);
  width: 126px;
  height: 26px;
  border-radius: 0 0 18px 18px;
  background: var(--fd-text-primary, #182230);
  pointer-events: none;
}

.fd-rich-preview__source,
.fd-rich-preview__plain {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  line-height: 1.7;
  font-size: 13px;
}

.fd-rich-preview__source,
.fd-rich-preview__text {
  padding: 20px;
  min-height: 280px;
  max-height: 560px;
  overflow: auto;
  box-sizing: border-box;
  background: var(--fd-bg-canvas, #f8fafc);
}

.fd-rich-preview__stats {
  display: flex;
  flex-wrap: wrap;
  gap: 32px;
  margin: 0 0 24px;
}

.fd-rich-preview__stats dt {
  color: var(--fd-text-secondary, #475467);
  font-size: 12px;
}

.fd-rich-preview__stats dd {
  margin: 4px 0 0;
  font-size: 26px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.fd-rich-preview__lint {
  padding: 10px 16px;
  border-top: 1px solid var(--fd-border-subtle, #eaecf0);
  justify-content: space-between;
}

.fd-rich-preview__muted {
  color: var(--fd-text-muted, #667085);
  font-size: 12px;
}

.fd-rich-preview__issues {
  flex-basis: 100%;
}

.fd-rich-preview__issues ul {
  list-style: none;
  margin: 0;
  padding: 0;
}

.fd-rich-preview__issues li {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 0;
  border-top: 1px solid var(--fd-border-subtle, #eaecf0);
}

.fd-rich-preview__issues small {
  display: block;
  overflow-wrap: anywhere;
  margin-top: 4px;
  color: var(--fd-text-muted, #667085);
}

.is-compact .fd-rich-preview__stage {
  height: 380px;
}

.is-compact .fd-rich-preview__toolbar {
  padding: 8px 12px;
}

@media (max-width: 600px) {
  .fd-rich-preview__toolbar {
    gap: 8px;
  }

  .fd-rich-preview__stage {
    height: 420px;
  }

  .fd-rich-preview__stats {
    gap: 18px;
  }
}
</style>
