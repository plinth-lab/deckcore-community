<script setup lang="ts">
/** Theme configuration and live previews; persistence stays in the isolated theme runtime. */
import { computed, defineAsyncComponent, h, shallowRef, useId } from 'vue'
import {
  Bell,
  Check,
  Copy,
  Download,
  Layers,
  Moon,
  MousePointerClick,
  Palette,
  RotateCcw,
  ShieldCheck,
  Sun,
  Wand2
} from 'lucide-vue-next'
import { useThemeContrast } from '../../theme/themeContrast'
import { readFlowDeskBootstrap } from '../../bootstrap'
import { copyTextOffline } from '../../services/devToolbox'
import { flowDeskToast } from '../../services/flowDeskAlert'
import {
  BRAND_COLOR_PRESETS,
  DARK_TEXT_BRIGHTNESS_MAX,
  DARK_TEXT_BRIGHTNESS_MIN,
  DEFAULT_DARK_TEXT_BRIGHTNESS,
  THEME_BACKGROUND_FX_OPTIONS,
  THEME_CLICK_FX_OPTIONS,
  THEME_DENSITY_OPTIONS,
  themePresets,
  THEME_RADIUS_OPTIONS,
  THEME_VIBE_PRESETS,
  getFlowDeskThemeState,
  getThemePresetOption,
  isDarkThemePreset,
  normalizeHexColor,
  patchFlowDeskTheme,
  resetFlowDeskTheme,
  selectFlowDeskPreset,
  type FlowDeskBackgroundFx,
  type FlowDeskClickFx,
  type FlowDeskThemeConfig,
  type FlowDeskThemeDensity,
  type FlowDeskThemePreset,
  type FlowDeskThemeRadiusScale,
  type FlowDeskVibePreset
} from '../../theme/themeRuntime'
import {
  FdBadge,
  FdButton,
  FdCheckbox,
  FdConfirm,
  FdDataGrid,
  FdDatePicker,
  FdDialog,
  FdDrawer,
  FdInput,
  FdPagination,
  FdRadioGroup,
  FdSelect,
  FdSwitch,
  FdTabs,
  FdTag,
  type FdDataGridColumn,
  type FdRadioOption,
  type FdSelectOption,
  type FdTabItem
} from '../../ui'

defineOptions({ name: 'DeckCoreThemeWorkshop' })

const props = defineProps<{
  bootstrapTheme?: FlowDeskThemeConfig
}>()

const themeState = getFlowDeskThemeState()
const controlId = useId()
const activeVibe = computed(() => THEME_VIBE_PRESETS.find((vibe) =>
  Object.entries(vibe.patch).every(([key, value]) =>
    themeState.value[key as keyof typeof themeState.value] === value
  )
)?.key)
const presetFilter = shallowRef<'all' | 'light' | 'dark'>('all')
const hexInputDraft = shallowRef('')

const effectiveBootstrapTheme = computed<FlowDeskThemeConfig | undefined>(
  () => props.bootstrapTheme ?? readFlowDeskBootstrap().theme
)

const currentPresetOption = computed(() => getThemePresetOption(themeState.value.preset))
const isDarkPreset = computed(() => isDarkThemePreset(themeState.value.preset))
const currentDensityOption = computed(
  () => THEME_DENSITY_OPTIONS.find((d) => d.value === themeState.value.density) || THEME_DENSITY_OPTIONS[0]
)

const PRESET_FILTER_OPTIONS = computed<ReadonlyArray<FdRadioOption>>(() => [
  { value: 'all', label: `全部 (${themePresets.value.length})` },
  { value: 'light', label: '浅色' },
  { value: 'dark', label: '暗黑' }
])

const filteredPresets = computed(() => {
  if (presetFilter.value === 'light') {
    return themePresets.value.filter((item) => item.mode === 'light')
  }
  if (presetFilter.value === 'dark') {
    return themePresets.value.filter((item) => item.mode === 'dark')
  }
  return themePresets.value
})

const customColorDraft = computed({
  get: () => themeState.value.brandPrimary || currentPresetOption.value.actionPrimary,
  set: (value: string) => {
    const hex = normalizeHexColor(value)
    if (hex) {
      hexInputDraft.value = hex
      patchFlowDeskTheme({ brandPrimary: hex })
    }
  }
})

const displayHexValue = computed(() =>
  hexInputDraft.value || themeState.value.brandPrimary || currentPresetOption.value.actionPrimary
)

const contrastSummary = useThemeContrast()

function selectPreset(preset: FlowDeskThemePreset) {
  hexInputDraft.value = ''
  selectFlowDeskPreset(preset)
}

function selectBackgroundFx(backgroundFx: FlowDeskBackgroundFx) {
  patchFlowDeskTheme({ backgroundFx })
}

function selectClickFx(clickFx: FlowDeskClickFx) {
  patchFlowDeskTheme({ clickFx })
}

function toggleBorderBeam(value: string | number | boolean) {
  patchFlowDeskTheme({ borderBeam: Boolean(value) })
}

function applyVibePreset(vibe: FlowDeskVibePreset) {
  hexInputDraft.value = ''
  patchFlowDeskTheme(vibe.patch)
  flowDeskToast.success(`已应用「${vibe.label}」视觉组合`)
}

function selectDensity(density: FlowDeskThemeDensity) {
  patchFlowDeskTheme({ density })
}

function selectRadius(radiusScale: FlowDeskThemeRadiusScale) {
  patchFlowDeskTheme({ radiusScale })
}

const SHELL_STYLE_OPTIONS = [
  { value: 'classic' as const, label: '经典紧凑' },
  { value: 'deckcore' as const, label: '磐台悬浮' },
]

function selectShellStyle(shellStyle: 'classic' | 'deckcore') {
  patchFlowDeskTheme({ shellStyle })
}

function selectBrand(brandPrimary: string) {
  hexInputDraft.value = ''
  patchFlowDeskTheme({ brandPrimary: brandPrimary || null })
}

function handleDarkTextBrightnessInput(event: Event) {
  const target = event.target as HTMLInputElement | null
  if (!target) return
  patchFlowDeskTheme({ darkTextBrightness: Number(target.value) })
}

function resetDarkTextBrightness() {
  patchFlowDeskTheme({ darkTextBrightness: DEFAULT_DARK_TEXT_BRIGHTNESS })
}

function applyHexInput(raw: string) {
  hexInputDraft.value = raw
  const normalized = normalizeHexColor(raw)
  if (normalized) {
    hexInputDraft.value = ''
    patchFlowDeskTheme({ brandPrimary: normalized })
  }
}

function handleReset() {
  hexInputDraft.value = ''
  resetFlowDeskTheme(effectiveBootstrapTheme.value)
  flowDeskToast.info('已恢复默认外观配置')
}

async function copyThemeConfig() {
  const payload = JSON.stringify(themeState.value, null, 2)
  const ok = await copyTextOffline(payload)
  if (ok) {
    flowDeskToast.success('已复制当前主题配置 JSON')
  } else {
    flowDeskToast.warning('剪贴板不可用，请手动复制')
  }
}

function downloadThemeJson() {
  if (typeof document === 'undefined' || typeof URL === 'undefined') {
    return
  }
  const payload = JSON.stringify({ theme: themeState.value }, null, 2) + '\n'
  const blob = new Blob([payload], { type: 'application/json;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `deckcore-theme-${themeState.value.preset}.json`
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  URL.revokeObjectURL(url)
  flowDeskToast.success('已导出 theme.json')
}

/* Live interactive preview state */
const previewSearch = shallowRef('h1000291')
const previewStatus = shallowRef<string>('active')
const previewDate = shallowRef('2026-12-04')
const previewNotify = shallowRef(true)
const previewCompactCols = shallowRef(true)
const previewScope = shallowRef('all')
const previewPage = shallowRef(1)
const previewPageSize = shallowRef(20)
const previewDialogOpen = shallowRef(false)
const previewDrawerOpen = shallowRef(false)
const previewConfirmOpen = shallowRef(false)
const previewDialogTab = shallowRef('general')

const PREVIEW_STATUS_OPTIONS: ReadonlyArray<FdSelectOption> = [
  { value: 'all', label: '全部渠道状态' },
  { value: 'active', label: '正常运行' },
  { value: 'pending', label: '灰度发布中' },
  { value: 'paused', label: '维护暂停' }
]

const PREVIEW_SCOPE_OPTIONS: ReadonlyArray<FdRadioOption> = [
  { value: 'all', label: '全量区服' },
  { value: 'overseas', label: '海外发行' },
  { value: 'cn', label: '国内联运' }
]

const PREVIEW_DIALOG_TABS: FdTabItem[] = [
  { value: 'general', label: '基础外观' },
  { value: 'layout', label: '数据展示', badge: 3 }
]

interface SampleGameRow {
  [key: string]: unknown
  appId: string
  gameName: string
  region: string
  statusTone: 'success' | 'warning' | 'primary' | 'danger'
  statusLabel: string
  dau: string
  payRate: string
  updatedAt: string
}

const PREVIEW_GRID_ROWS: SampleGameRow[] = [
  {
    appId: 'h1000291',
    gameName: '星陨战线 · 海外旗舰服',
    region: '日韩 / 港澳台',
    statusTone: 'success',
    statusLabel: '稳定运行',
    dau: '128,450',
    payRate: '99.42%',
    updatedAt: '17:42:10'
  },
  {
    appId: 'h1000315',
    gameName: '苍穹纪元 · 东南亚服',
    region: '新加坡 / 马来',
    statusTone: 'primary',
    statusLabel: '活动高峰',
    dau: '86,920',
    payRate: '99.18%',
    updatedAt: '17:40:05'
  },
  {
    appId: 'h1000408',
    gameName: '幻境旅团 · 欧美公测',
    region: '北美 / 欧洲',
    statusTone: 'warning',
    statusLabel: '灰度校验',
    dau: '43,180',
    payRate: '98.75%',
    updatedAt: '17:38:49'
  },
  {
    appId: 'h1000512',
    gameName: '代号曙光 · 测试沙盒',
    region: '日本东京节点',
    statusTone: 'success',
    statusLabel: '稳定运行',
    dau: '19,604',
    payRate: '99.80%',
    updatedAt: '17:35:22'
  },
  {
    appId: 'h1000604',
    gameName: '风之契约 · 联运专服',
    region: '韩国首尔节点',
    statusTone: 'danger',
    statusLabel: '队列积压',
    dau: '12,090',
    payRate: '96.10%',
    updatedAt: '17:31:08'
  },
  {
    appId: 'h1000789',
    gameName: '深渊回响 · 周年典藏',
    region: '全球同服',
    statusTone: 'primary',
    statusLabel: '配置已同步',
    dau: '64,310',
    payRate: '99.34%',
    updatedAt: '17:28:44'
  }
]

const previewGridColumns: FdDataGridColumn[] = [
  { key: 'appId', dataKey: 'appId', title: '应用编号', width: 108, fixed: 'left' },
  { key: 'gameName', dataKey: 'gameName', title: '业务项目', width: 196 },
  { key: 'region', dataKey: 'region', title: '覆盖区域', width: 130 },
  {
    key: 'statusLabel',
    dataKey: 'statusLabel',
    title: '节点状态',
    width: 112,
    cellRenderer: ({ rowData }) => {
      const row = rowData as SampleGameRow
      return h(FdTag, { variant: row.statusTone, size: 'sm' }, () => row.statusLabel)
    }
  },
  { key: 'dau', dataKey: 'dau', title: '今日活跃', width: 100, align: 'right' },
  { key: 'payRate', dataKey: 'payRate', title: '支付到达率', width: 102, align: 'right' },
  { key: 'updatedAt', dataKey: 'updatedAt', title: '同步时间', width: 96, align: 'right' }
]

const gridRowHeight = computed(() => {
  if (themeState.value.density === 'comfortable') return 42
  if (themeState.value.density === 'default') return 36
  return 32
})

const AsyncComponentShowcase = defineAsyncComponent(
  () => import('../showcase/FdComponentShowcase.vue')
)
const workshopMode = shallowRef<'theme' | 'showcase'>('theme')

function triggerPreviewToast(type: 'success' | 'info') {
  if (type === 'success') {
    flowDeskToast.success(`已应用「${currentPresetOption.value.label}」主题风格`)
  } else {
    flowDeskToast.info(`当前密度：${currentDensityOption.value.label} · 对比度 ${contrastSummary.value.buttonRatio}:1`)
  }
}
</script>

<template>
  <div class="fd-workshop" data-fd-theme-workshop>
    <!-- Studio Header -->
    <header class="fd-workshop__header">
      <div class="fd-workshop__header-main">
        <span class="fd-workshop__emblem" aria-hidden="true">
          <Palette :size="16" />
        </span>
        <div class="min-w-0">
          <h1 class="fd-workshop__title">主题与外观</h1>
          <p class="fd-workshop__summary">
            {{ currentPresetOption.label }} · {{ currentDensityOption.label }}密度 · 设置自动保存
          </p>
          <p class="fd-workshop__subtitle">
            选择适合工作习惯的色彩与密度，实时预览并同步所有页签。
          </p>
        </div>
      </div>

      <div class="fd-workshop__header-actions">
        <FdRadioGroup
          v-model="workshopMode"
          :options="[{ value: 'theme', label: '主题外观' }, { value: 'showcase', label: '组件展厅' }]"
          variant="button"
          size="sm"
          aria-label="工坊视图"
        />
        <FdButton
          v-if="workshopMode === 'theme'"
          size="sm"
          variant="default"
          @click="copyThemeConfig"
        >
          <Copy :size="13" aria-hidden="true" />
          <span>复制配置</span>
        </FdButton>
        <FdButton
          v-if="workshopMode === 'theme'"
          size="sm"
          variant="default"
          data-fd-workshop-export
          @click="downloadThemeJson"
        >
          <Download :size="13" aria-hidden="true" />
          <span>导出 theme.json</span>
        </FdButton>
        <FdButton
          v-if="workshopMode === 'theme'"
          size="sm"
          variant="secondary"
          data-fd-workshop-reset
          @click="handleReset"
        >
          <RotateCcw :size="13" aria-hidden="true" />
          <span>恢复默认</span>
        </FdButton>
      </div>
    </header>

    <!-- Main 2-column Studio Body -->
    <div v-if="workshopMode === 'theme'" class="fd-workshop__body">
      <!-- Left Controls Rail -->
      <aside class="fd-workshop__controls" aria-label="外观配置面板">
        <!-- 0. One-click Vibe Presets -->
        <section class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title inline-flex items-center gap-1.5">
              <Wand2 :size="13" aria-hidden="true" />
              <span>一键视觉氛围</span>
            </span>
            <span class="fd-workshop__section-hint">静态办公或单一轻效</span>
          </div>
          <fieldset class="fd-workshop__segments">
            <legend class="sr-only">推荐氛围</legend>
            <label
              v-for="vibe in THEME_VIBE_PRESETS"
              :key="vibe.key"
              class="fd-workshop__segment"
              :class="{ 'is-active': activeVibe === vibe.key }"
              :title="vibe.description"
            >
              <input
                type="radio"
                :name="`${controlId}-vibe`"
                :value="vibe.key"
                :checked="activeVibe === vibe.key"
                :data-fd-workshop-vibe="vibe.key"
                @change="applyVibePreset(vibe)"
              />
              <span>{{ vibe.label }}</span>
            </label>
          </fieldset>
        </section>

        <!-- 1.5 Dynamic Background & Interactive FX -->
        <section class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title inline-flex items-center gap-1.5">
              <MousePointerClick :size="13" aria-hidden="true" />
              <span>动态背景与交互特效</span>
            </span>
            <span class="fd-workshop__section-hint">可自由组合开关 · 支持减少动画</span>
          </div>

          <div class="flex flex-col gap-2.5">
            <div class="flex flex-col gap-1.5">
              <span class="text-[13px] font-medium text-[var(--fd-text-secondary)]">动态背景氛围</span>
              <fieldset class="fd-workshop__segments">
                <legend class="sr-only">背景氛围</legend>
                <label
                  v-for="fx in THEME_BACKGROUND_FX_OPTIONS"
                  :key="fx.value"
                  class="fd-workshop__segment"
                  :class="{ 'is-active': themeState.backgroundFx === fx.value }"
                  :title="fx.hint"
                >
                  <input
                    type="radio"
                    :name="`${controlId}-bg-fx`"
                    :value="fx.value"
                    :checked="themeState.backgroundFx === fx.value"
                    :data-fd-workshop-bg-fx="fx.value"
                    @change="selectBackgroundFx(fx.value)"
                  />
                  <span>{{ fx.label }}</span>
                </label>
              </fieldset>
            </div>

            <div class="flex flex-col gap-1.5">
              <span class="text-[13px] font-medium text-[var(--fd-text-secondary)]">全局点击反馈</span>
              <fieldset class="fd-workshop__segments">
                <legend class="sr-only">点击反馈</legend>
                <label
                  v-for="fx in THEME_CLICK_FX_OPTIONS"
                  :key="fx.value"
                  class="fd-workshop__segment"
                  :class="{ 'is-active': themeState.clickFx === fx.value }"
                  :title="fx.hint"
                >
                  <input
                    type="radio"
                    :name="`${controlId}-click-fx`"
                    :value="fx.value"
                    :checked="themeState.clickFx === fx.value"
                    :data-fd-workshop-click-fx="fx.value"
                    @change="selectClickFx(fx.value)"
                  />
                  <span>{{ fx.label }}</span>
                </label>
              </fieldset>
            </div>

            <div class="pt-2 border-0 border-t border-solid border-[var(--fd-border-subtle)] flex items-center justify-between gap-3">
              <label class="inline-flex items-center gap-2 text-[13px] text-[var(--fd-text-primary)] cursor-pointer">
                <FdSwitch
                  :model-value="themeState.borderBeam"
                  data-fd-workshop-border-beam
                  @update:model-value="toggleBorderBeam"
                />
                <span>全局卡片与表格流光扫边</span>
              </label>
              <span class="text-[13px] text-[var(--fd-text-muted)]">覆盖查询栏、表格、弹窗与卡片</span>
            </div>
          </div>
        </section>

        <!-- 2. Preset Gallery -->
        <section class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">主题风格画廊</span>
            <FdRadioGroup
              v-model="presetFilter"
              :options="PRESET_FILTER_OPTIONS"
              variant="button"
              size="sm"
            />
          </div>

          <div class="grid grid-cols-2 gap-2">
            <button
              v-for="item in filteredPresets"
              :key="item.value"
              type="button"
              :data-fd-workshop-preset="item.value"
              class="fd-workshop__preset-card"
              :class="{ 'is-active': themeState.preset === item.value }"
              @click="selectPreset(item.value)"
            >
              <span
                class="fd-workshop__preset-thumb"
                :style="{
                  background: item.auraSwatches
                    ? `radial-gradient(circle at 18% 18%, ${item.auraSwatches[0]}66, transparent 62%), radial-gradient(circle at 86% 82%, ${item.auraSwatches[1]}5c, transparent 62%), ${item.swatches[0]}`
                    : item.swatches[0]
                }"
                aria-hidden="true"
              >
                <span class="fd-workshop__preset-sidebar" :style="{ backgroundColor: item.swatches[2] }" />
                <span class="fd-workshop__preset-main">
                  <span class="fd-workshop__preset-bar" :style="{ backgroundColor: item.swatches[1] }" />
                  <span class="fd-workshop__preset-lines">
                    <span class="fd-workshop__preset-cta" :style="{ backgroundColor: item.accentPrimary }" />
                    <span class="fd-workshop__preset-line" :style="{ backgroundColor: item.swatches[1] }" />
                  </span>
                </span>
              </span>

              <span class="fd-workshop__preset-meta">
                <span class="fd-workshop__preset-name">
                  <Sun
                    v-if="item.mode === 'light'"
                    :size="11"
                    class="shrink-0 opacity-70"
                    aria-hidden="true"
                  />
                  <Moon
                    v-else
                    :size="11"
                    class="shrink-0 opacity-70"
                    aria-hidden="true"
                  />
                  <span class="truncate">{{ item.label }}</span>
                  <Check
                    v-if="themeState.preset === item.value"
                    :size="12"
                    class="ml-auto shrink-0 text-[var(--accent-foreground)]"
                    aria-hidden="true"
                  />
                </span>
                <span class="fd-workshop__preset-desc">{{ item.description }}</span>
              </span>
            </button>
          </div>
        </section>

        <!-- 3. Density & Radius -->
        <section class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">信息密度与圆角</span>
          </div>
          <fieldset class="fd-workshop__segments">
            <legend class="sr-only">信息密度</legend>
            <label
              v-for="item in THEME_DENSITY_OPTIONS"
              :key="item.value"
              class="fd-workshop__segment"
              :class="{ 'is-active': themeState.density === item.value }"
              :title="item.hint"
            >
              <input
                type="radio"
                :name="`${controlId}-density`"
                :value="item.value"
                :checked="themeState.density === item.value"
                :data-fd-workshop-density="item.value"
                @change="selectDensity(item.value)"
              />
              <span>{{ item.label }}</span>
            </label>
          </fieldset>
          <div class="mt-2.5 pt-2.5 border-0 border-t border-solid border-[var(--fd-border-subtle)] flex items-center justify-between">
            <span class="text-[13px] font-medium text-[var(--fd-text-secondary)]">组件圆角尺度</span>
            <fieldset class="fd-workshop__segments">
              <legend class="sr-only">组件圆角</legend>
              <label
                v-for="item in THEME_RADIUS_OPTIONS"
                :key="item.value"
                class="fd-workshop__segment"
                :class="{ 'is-active': themeState.radiusScale === item.value }"
                :title="item.label"
              >
                <input
                  type="radio"
                  :name="`${controlId}-radius`"
                  :value="item.value"
                  :checked="themeState.radiusScale === item.value"
                  :data-fd-workshop-radius="item.value"
                  @change="selectRadius(item.value)"
                />
                <span>{{ item.label }}</span>
              </label>
            </fieldset>
          </div>

          <div
            class="mt-2.5 pt-2.5 border-0 border-t border-solid border-[var(--fd-border-subtle)] flex items-center justify-between"
          >
            <span class="text-[13px] font-medium text-[var(--fd-text-secondary)]">工作台外壳风格</span>
            <fieldset class="fd-workshop__segments">
              <legend class="sr-only">工作台外壳风格</legend>
              <label
                v-for="item in SHELL_STYLE_OPTIONS"
                :key="item.value"
                class="fd-workshop__segment"
                :class="{ 'is-active': themeState.shellStyle === item.value }"
                :title="item.label"
              >
                <input
                  type="radio"
                  :name="`${controlId}-shell`"
                  :value="item.value"
                  :checked="themeState.shellStyle === item.value"
                  :data-fd-workshop-shell="item.value"
                  @change="selectShellStyle(item.value)"
                />
                <span>{{ item.label }}</span>
              </label>
            </fieldset>
          </div>

          <div
            v-if="isDarkPreset"
            class="mt-2.5 pt-2.5 border-0 border-t border-solid border-[var(--fd-border-subtle)] flex flex-col gap-1.5"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="text-[13px] font-medium text-[var(--fd-text-secondary)]">暗黑文字亮度</span>
              <div class="inline-flex items-center gap-2">
                <span class="tabular-nums text-[13px] text-[var(--fd-text-primary)]">{{ themeState.darkTextBrightness }}%</span>
                <button
                  v-if="themeState.darkTextBrightness !== DEFAULT_DARK_TEXT_BRIGHTNESS"
                  type="button"
                  class="box-border m-0 p-0 border-0 bg-transparent text-[13px] text-[var(--accent-foreground)] cursor-pointer hover:underline"
                  @click="resetDarkTextBrightness"
                >
                  默认
                </button>
              </div>
            </div>
            <div class="flex items-center gap-2">
              <span class="text-[13px] text-[var(--fd-text-muted)] shrink-0">柔和</span>
              <input
                type="range"
                data-fd-workshop-dark-text-brightness
                aria-label="暗黑模式文字亮度"
                :min="DARK_TEXT_BRIGHTNESS_MIN"
                :max="DARK_TEXT_BRIGHTNESS_MAX"
                step="1"
                :value="themeState.darkTextBrightness"
                class="w-full h-1.5 cursor-pointer accent-[var(--fd-primary)]"
                @input="handleDarkTextBrightnessInput"
              />
              <span class="text-[13px] text-[var(--fd-text-muted)] shrink-0">纯白</span>
            </div>
          </div>
        </section>

        <!-- 4. Brand Color & WCAG AA Check -->
        <section class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">品牌点缀主色</span>
            <span class="tabular-nums text-[13px] text-[var(--fd-text-muted)]">{{ themeState.brandPrimary || '跟随主题默认' }}</span>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button
              v-for="swatch in BRAND_COLOR_PRESETS"
              :key="swatch.label"
              type="button"
              :title="swatch.label"
              :aria-label="swatch.label"
              class="box-border m-0 p-0 inline-flex h-6 w-6 items-center justify-center rounded-full border-2 border-solid cursor-pointer transition-transform hover:scale-110"
              :class="(themeState.brandPrimary || '') === swatch.value
                ? 'border-[var(--fd-text-primary)] scale-105'
                : 'border-transparent'"
              :style="{ backgroundColor: swatch.value || currentPresetOption.defaultPrimary }"
              @click="selectBrand(swatch.value)"
            >
              <Check
                v-if="(themeState.brandPrimary || '') === swatch.value"
                :size="12"
                :class="!swatch.value && isDarkPreset ? 'text-[#020617]' : 'text-white'"
                aria-hidden="true"
              />
            </button>
            <input
              v-model="customColorDraft"
              type="color"
              aria-label="拾取自定义主色"
              class="h-6 w-8 cursor-pointer rounded-[var(--fd-radius-xs)] border border-solid border-[var(--fd-border-default)] bg-transparent p-0"
            />
            <FdInput
              :model-value="displayHexValue"
              size="sm"
              class="w-[112px] tabular-nums"
              placeholder="#0f766e"
              @update:model-value="applyHexInput(String($event ?? ''))"
            />
          </div>

          <div class="mt-2.5 flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-[var(--fd-radius-sm)] bg-[var(--fd-bg-subtle)] border border-solid border-[var(--fd-border-subtle)] text-[13px]">
            <span class="inline-flex items-center gap-1.5 text-[var(--fd-text-secondary)]">
              <ShieldCheck :size="14" class="text-[var(--fd-success-text)] shrink-0" aria-hidden="true" />
              <span>按钮对比度 <strong class="tabular-nums text-[var(--fd-text-primary)]">{{ contrastSummary.buttonRatio }}:1</strong> · 文本 <strong class="tabular-nums text-[var(--fd-text-primary)]">{{ contrastSummary.textRatio }}:1</strong></span>
            </span>
            <span
              :class="contrastSummary.aaCompliant ? 'text-[var(--fd-success-text)]' : 'text-[var(--fd-warning-text)]'"
              title="按钮文字与填充色、主色文本与表面色的 AA 标准均为 4.5:1"
            >
              {{ !contrastSummary.measurable ? '当前颜色无法检测' : contrastSummary.aaCompliant ? 'WCAG AA 达标' : '对比度不足，建议加深主色' }}
            </span>
          </div>
        </section>
      </aside>

      <!-- Right Live Preview Stage -->
      <section class="fd-workshop__stage" aria-label="实时组件与表格预览区">
        <!-- Mini Shell Preview Bar -->
        <div class="fd-workshop__card fd-workshop__mock-shell">
          <div class="fd-workshop__mock-topbar">
            <span class="fd-workshop__mock-brand">磐台 DeckCore</span>
            <div class="fd-workshop__mock-tabs">
              <span class="fd-workshop__mock-tab is-active">运营总览</span>
              <span class="fd-workshop__mock-tab">配置审计</span>
              <span class="fd-workshop__mock-tab">导出队列</span>
            </div>
            <div class="ml-auto flex items-center gap-2">
              <FdBadge :value="3" variant="danger">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)]">
                  <Bell :size="12" aria-hidden="true" />
                </span>
              </FdBadge>
              <FdTag variant="primary" size="sm">{{ currentPresetOption.label }}</FdTag>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-2 pt-2.5">
            <span class="text-[13px] text-[var(--fd-text-muted)]">语义标签：</span>
            <FdTag variant="primary" size="sm">主色标签</FdTag>
            <FdTag variant="success" size="sm">同步成功</FdTag>
            <FdTag variant="warning" size="sm">灰度校验</FdTag>
            <FdTag variant="danger" size="sm">异常告警</FdTag>
            <FdTag variant="info" size="sm">系统消息</FdTag>
            <FdTag variant="outline" size="sm">只读快照</FdTag>
          </div>
        </div>

        <!-- Form Controls & Buttons Preview -->
        <div class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">表单控件与交互原语预览</span>
            <span class="fd-workshop__section-hint">随当前主题、密度与圆角实时联动</span>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-3 gap-2.5">
            <div class="flex flex-col gap-1">
              <label class="text-[13px] font-medium text-[var(--fd-text-secondary)]">应用关键词</label>
              <FdInput v-model="previewSearch" clearable placeholder="输入应用编号或名称" />
            </div>
            <div class="flex flex-col gap-1">
              <label class="text-[13px] font-medium text-[var(--fd-text-secondary)]">运行状态</label>
              <FdSelect v-model="previewStatus" :options="PREVIEW_STATUS_OPTIONS" />
            </div>
            <div class="flex flex-col gap-1">
              <label class="text-[13px] font-medium text-[var(--fd-text-secondary)]">统计基准日</label>
              <FdDatePicker v-model="previewDate" />
            </div>
          </div>

          <div class="mt-3 flex flex-wrap items-center gap-3">
            <FdRadioGroup v-model="previewScope" :options="PREVIEW_SCOPE_OPTIONS" variant="button" />
            <FdSwitch v-model="previewNotify" active-text="实时通知" inactive-text="静默模式" />
            <FdCheckbox v-model="previewCompactCols" label="保留表头吸顶磨砂" />
          </div>

          <div class="mt-3 pt-2.5 border-0 border-t border-solid border-[var(--fd-border-subtle)] flex flex-wrap items-center gap-2">
            <FdButton variant="primary">主要操作</FdButton>
            <FdButton variant="default">次级操作</FdButton>
            <FdButton variant="secondary">柔和强调</FdButton>
            <FdButton variant="ghost">幽灵按钮</FdButton>
            <FdButton variant="danger">危险操作</FdButton>
            <FdButton variant="link" @click="triggerPreviewToast('info')">查看详情</FdButton>
          </div>
        </div>

        <!-- High-Density Data Grid Readability Preview -->
        <div class="fd-workshop__card fd-workshop__grid-card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">数据表格可读性预览</span>
            <span class="fd-workshop__section-hint">紧凑高密度数据表格与吸顶表头实时预览</span>
          </div>
          <div class="fd-workshop__grid-box">
            <FdDataGrid
              :columns="previewGridColumns"
              :data="PREVIEW_GRID_ROWS"
              row-key="appId"
              :row-height="gridRowHeight"
              :header-height="gridRowHeight"
            />
          </div>
          <div class="mt-2 flex items-center justify-end">
            <FdPagination
              :current-page="previewPage"
              :page-size="previewPageSize"
              :total="128"
              @current-change="previewPage = $event"
              @size-change="previewPageSize = $event"
            />
          </div>
        </div>

        <!-- Overlay & Feedback Triggers -->
        <div class="fd-workshop__card">
          <div class="fd-workshop__section-head">
            <span class="fd-workshop__section-title">浮层弹窗与反馈体验</span>
            <span class="fd-workshop__section-hint">点击体验真实弹窗、抽屉、确认框与顶部提示</span>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <FdButton size="sm" variant="primary" @click="triggerPreviewToast('success')">
              预览成功提示
            </FdButton>
            <FdButton
              size="sm"
              variant="default"
              data-fd-workshop-open-confirm
              @click="previewConfirmOpen = true"
            >
              打开确认弹窗
            </FdButton>
            <FdButton
              size="sm"
              variant="default"
              data-fd-workshop-open-dialog
              @click="previewDialogOpen = true"
            >
              打开模态窗口
            </FdButton>
            <FdButton
              size="sm"
              variant="default"
              data-fd-workshop-open-drawer
              @click="previewDrawerOpen = true"
            >
              打开侧边抽屉
            </FdButton>
          </div>
        </div>
      </section>
    </div>

    <div
      v-else
      class="fd-workshop__showcase"
      data-fd-workshop-showcase
    >
      <AsyncComponentShowcase />
    </div>

    <!-- Interactive Preview Overlays -->
    <FdConfirm
      v-model:open="previewConfirmOpen"
      tone="question"
      title="确认应用当前外观配置"
      message="当前确认弹窗用于实时预览遮罩背景、磨砂边框与文字对比度。所有更改已即时生效，点击确定即可返回工作台。"
      confirm-text="效果满意"
      cancel-text="继续调整"
    />

    <FdDialog
      v-model:open="previewDialogOpen"
      title="外观样式窗口预览"
      description="展示弹窗头部、主体与底部操作栏在当前主题下的视觉表现"
      width="500px"
    >
      <FdTabs v-model="previewDialogTab" :items="PREVIEW_DIALOG_TABS" variant="pill">
        <template #tab-general>
          <div class="flex flex-col gap-3 text-[13px] text-[var(--fd-text-secondary)]">
            <p class="m-0 leading-relaxed">
              当前主题为 <strong class="text-[var(--fd-text-primary)]">{{ currentPresetOption.label }}</strong>，密度为
              <strong class="text-[var(--fd-text-primary)]">{{ currentDensityOption.label }}</strong>。
            </p>
            <div class="flex flex-col gap-1">
              <label class="text-[13px] font-medium text-[var(--fd-text-secondary)]">内嵌选择器层级测试</label>
              <FdSelect v-model="previewStatus" :options="PREVIEW_STATUS_OPTIONS" />
            </div>
          </div>
        </template>
        <template #tab-layout>
          <div class="flex flex-col gap-2 text-[13px] text-[var(--fd-text-secondary)]">
            <div class="flex items-center justify-between py-1.5 border-0 border-b border-solid border-[var(--fd-border-subtle)]">
              <span>信息密度</span>
              <FdTag variant="primary" size="sm">{{ currentDensityOption.label }} ({{ currentDensityOption.hint }})</FdTag>
            </div>
            <div class="flex items-center justify-between py-1.5 border-0 border-b border-solid border-[var(--fd-border-subtle)]">
              <span>按钮对比度</span>
              <FdTag
                :variant="contrastSummary.aaCompliant ? 'success' : 'warning'"
                size="sm"
              >
                {{ contrastSummary.buttonRatio }}:1
              </FdTag>
            </div>
            <div class="flex items-center justify-between py-1.5">
              <span>主色文本对比度</span>
              <FdTag
                :variant="contrastSummary.aaCompliant ? 'success' : 'warning'"
                size="sm"
              >
                {{ contrastSummary.textRatio }}:1
              </FdTag>
            </div>
          </div>
        </template>
      </FdTabs>
      <template #footer>
        <FdButton variant="default" @click="previewDialogOpen = false">关闭</FdButton>
        <FdButton variant="primary" @click="previewDialogOpen = false; triggerPreviewToast('success')">确认保存</FdButton>
      </template>
    </FdDialog>

    <FdDrawer
      v-model:open="previewDrawerOpen"
      title="外观配置摘要抽屉"
      description="实时查看当前导出的外观 Token 状态"
      size="380px"
    >
      <div class="flex flex-col gap-3">
        <div class="p-3 rounded-[var(--fd-radius-md)] bg-[var(--fd-bg-subtle)] border border-solid border-[var(--fd-border-subtle)]">
          <div class="text-[13px] font-semibold text-[var(--fd-text-primary)] mb-1.5">当前生效参数</div>
          <pre class="m-0 font-mono text-[13px] leading-relaxed text-[var(--fd-text-secondary)] whitespace-pre-wrap">{{ JSON.stringify(themeState, null, 2) }}</pre>
        </div>
        <FdButton variant="primary" block @click="copyThemeConfig">
          <Copy :size="13" aria-hidden="true" />
          <span>复制配置 JSON</span>
        </FdButton>
      </div>
    </FdDrawer>
  </div>
</template>

<style scoped src="./DeckCoreThemeWorkshop.css"></style>
