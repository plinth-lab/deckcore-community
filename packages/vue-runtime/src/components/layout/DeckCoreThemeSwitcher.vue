<script setup lang="ts">
/** Compact theme picker; uses the same runtime and persisted contract as the full workshop. */
import { computed, shallowRef } from 'vue'
import { ArrowRight, Check, Moon, Palette, RotateCcw, SlidersHorizontal, Sun } from 'lucide-vue-next'
import {
  BRAND_COLOR_PRESETS,
  DARK_TEXT_BRIGHTNESS_MAX,
  DARK_TEXT_BRIGHTNESS_MIN,
  THEME_DENSITY_OPTIONS,
  themePresets,
  THEME_RADIUS_OPTIONS,
  getFlowDeskThemeState,
  getThemePresetOption,
  isDarkThemePreset,
  normalizeHexColor,
  patchFlowDeskTheme,
  resetFlowDeskTheme,
  selectFlowDeskPreset,
  type FlowDeskThemeConfig,
  type FlowDeskThemeDensity,
  type FlowDeskThemePreset,
  type FlowDeskThemeRadiusScale
} from '../../theme/themeRuntime'
import { FdButton, FdPopover, FdTooltip } from '../../ui'

defineOptions({ name: 'DeckCoreThemeSwitcher' })

const {
  bootstrapTheme
} = defineProps<{
  bootstrapTheme?: FlowDeskThemeConfig
}>()

const emit = defineEmits<{
  openWorkshop: []
}>()

const open = shallowRef(false)
const themeState = getFlowDeskThemeState()

const lightPresets = computed(() => themePresets.value.filter((item) => item.mode === 'light'))
const darkPresets = computed(() => themePresets.value.filter((item) => item.mode === 'dark'))

const currentPresetOption = computed(() => getThemePresetOption(themeState.value.preset))
const presetDefaultHex = computed(() => currentPresetOption.value.actionPrimary)
const isDarkPreset = computed(() => isDarkThemePreset(themeState.value.preset))

const customColorDraft = computed({
  get: () => themeState.value.brandPrimary || presetDefaultHex.value,
  set: (value: string) => {
    const hex = normalizeHexColor(value)
    if (hex) {
      patchFlowDeskTheme({ brandPrimary: hex })
    }
  }
})

function selectPreset(preset: FlowDeskThemePreset) {
  selectFlowDeskPreset(preset)
}

function selectDensity(density: FlowDeskThemeDensity) {
  patchFlowDeskTheme({ density })
}

function selectRadius(radiusScale: FlowDeskThemeRadiusScale) {
  patchFlowDeskTheme({ radiusScale })
}

function selectBrand(brandPrimary: string) {
  patchFlowDeskTheme({ brandPrimary: brandPrimary || null })
}

function handleDarkTextBrightnessInput(event: Event) {
  const target = event.target as HTMLInputElement | null
  if (!target) return
  patchFlowDeskTheme({ darkTextBrightness: Number(target.value) })
}

function resetTheme() {
  resetFlowDeskTheme(bootstrapTheme)
}

function handleOpenWorkshop() {
  open.value = false
  emit('openWorkshop')
}

function openPopover() {
  open.value = true
}

defineExpose({ open: openPopover })
</script>

<template>
  <FdPopover
    v-model:open="open"
    side="bottom"
    align="end"
    width="min(388px, calc(100vw - 16px))"
    content-class="p-3.5"
  >
    <template #trigger>
      <FdTooltip content="外观风格与界面密度（即时生效）" side="bottom">
        <button
          type="button"
          data-fd-theme-switcher
          aria-label="主题风格与界面密度设置"
          class="box-border m-0 p-0 inline-flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full border border-solid border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] hover:border-[var(--fd-primary)] hover:text-[var(--accent-foreground)] cursor-pointer transition-colors"
        >
          <Palette :size="14" aria-hidden="true" />
        </button>
      </FdTooltip>
    </template>

    <div class="flex max-h-[min(80vh,620px)] flex-col gap-2.5 overflow-y-auto pr-0.5 text-[var(--fd-text-primary)]" data-fd-theme-panel>
      <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-1.5 min-w-0">
          <span class="text-[13px] font-semibold">外观风格</span>
          <span class="text-[13px] text-[var(--fd-text-secondary)]">{{ currentPresetOption.label }}</span>
        </div>
        <FdButton
          variant="ghost"
          size="xs"
          title="恢复默认主题与密度"
          @click="resetTheme"
        >
          <RotateCcw :size="12" aria-hidden="true" />
          <span>重置</span>
        </FdButton>
      </div>

      <!-- Light Presets -->
      <div class="flex flex-col gap-1.5">
        <div class="flex items-center gap-1 text-[13px] font-medium text-[var(--fd-text-muted)]">
          <Sun :size="12" aria-hidden="true" />
          <span>浅色风格</span>
        </div>
        <div class="grid grid-cols-2 gap-1.5">
          <button
            v-for="item in lightPresets"
            :key="item.value"
            type="button"
            :data-fd-preset-option="item.value"
            :title="item.description"
            class="group box-border m-0 p-1.5 flex items-center gap-2 text-left font-sans rounded-[var(--fd-radius-md)] border border-solid cursor-pointer transition-[color,background-color,border-color,box-shadow] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none"
            :class="themeState.preset === item.value
              ? 'border-[var(--fd-primary)] bg-[var(--fd-primary-soft)] shadow-[var(--fd-shadow-sm)]'
              : 'border-[var(--fd-border-subtle)] bg-[var(--fd-bg-surface)] hover:border-[var(--fd-border-strong)]'"
            @click="selectPreset(item.value)"
          >
            <span
              class="relative shrink-0 w-9 h-7 rounded-[4px] overflow-hidden border border-solid border-black/10 flex"
              :style="{
                background: item.auraSwatches
                  ? `radial-gradient(circle at 20% 20%, ${item.auraSwatches[0]}55, transparent 65%), radial-gradient(circle at 85% 85%, ${item.auraSwatches[1]}50, transparent 65%), ${item.swatches[0]}`
                  : item.swatches[0]
              }"
              aria-hidden="true"
            >
              <span class="w-2.5 h-full shrink-0" :style="{ backgroundColor: item.swatches[2] }" />
              <span class="flex-1 p-1 flex flex-col gap-1">
                <span class="h-1.5 w-full rounded-[1px]" :style="{ backgroundColor: item.swatches[1] }" />
                <span class="h-1.5 w-3.5 rounded-[1px]" :style="{ backgroundColor: item.accentPrimary }" />
              </span>
            </span>
            <span class="min-w-0 flex-1 flex flex-col">
              <span
                class="text-[13px] font-medium leading-tight truncate inline-flex items-center gap-1"
                :class="themeState.preset === item.value ? 'text-[var(--accent-foreground)]' : 'text-[var(--fd-text-primary)]'"
              >
                <span class="truncate">{{ item.label }}</span>
              </span>
              <span class="text-[13px] leading-tight text-[var(--fd-text-muted)] truncate mt-0.5">
                {{ item.description.split(' · ')[0] }}
              </span>
            </span>
            <Check
              v-if="themeState.preset === item.value"
              :size="13"
              class="shrink-0 text-[var(--accent-foreground)]"
              aria-hidden="true"
            />
          </button>
        </div>
      </div>

      <!-- Dark Presets -->
      <div class="flex flex-col gap-1.5">
        <div class="flex items-center gap-1 text-[13px] font-medium text-[var(--fd-text-muted)]">
          <Moon :size="12" aria-hidden="true" />
          <span>暗色风格</span>
        </div>
        <div class="grid grid-cols-2 gap-1.5">
          <button
            v-for="item in darkPresets"
            :key="item.value"
            type="button"
            :data-fd-preset-option="item.value"
            :title="item.description"
            class="group box-border m-0 p-1.5 flex items-center gap-2 text-left font-sans rounded-[var(--fd-radius-md)] border border-solid cursor-pointer transition-[color,background-color,border-color,box-shadow] duration-[180ms] ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none"
            :class="themeState.preset === item.value
              ? 'border-[var(--fd-primary)] bg-[var(--fd-primary-soft)] shadow-[var(--fd-shadow-sm)]'
              : 'border-[var(--fd-border-subtle)] bg-[var(--fd-bg-surface)] hover:border-[var(--fd-border-strong)]'"
            @click="selectPreset(item.value)"
          >
            <span
              class="relative shrink-0 w-9 h-7 rounded-[4px] overflow-hidden border border-solid border-white/15 flex"
              :style="{
                background: item.auraSwatches
                  ? `radial-gradient(circle at 22% 20%, ${item.auraSwatches[0]}66, transparent 65%), radial-gradient(circle at 85% 85%, ${item.auraSwatches[1]}5e, transparent 65%), ${item.swatches[0]}`
                  : item.swatches[0]
              }"
              aria-hidden="true"
            >
              <span class="w-2.5 h-full shrink-0" :style="{ backgroundColor: item.swatches[2] }" />
              <span class="flex-1 p-1 flex flex-col gap-1">
                <span class="h-1.5 w-full rounded-[1px]" :style="{ backgroundColor: item.swatches[1] }" />
                <span class="h-1.5 w-3.5 rounded-[1px]" :style="{ backgroundColor: item.accentPrimary }" />
              </span>
            </span>
            <span class="min-w-0 flex-1 flex flex-col">
              <span
                class="text-[13px] font-medium leading-tight truncate inline-flex items-center gap-1"
                :class="themeState.preset === item.value ? 'text-[var(--accent-foreground)]' : 'text-[var(--fd-text-primary)]'"
              >
                <span class="truncate">{{ item.label }}</span>
              </span>
              <span class="text-[13px] leading-tight text-[var(--fd-text-muted)] truncate mt-0.5">
                {{ item.description.split(' · ')[0] }}
              </span>
            </span>
            <Check
              v-if="themeState.preset === item.value"
              :size="13"
              class="shrink-0 text-[var(--accent-foreground)]"
              aria-hidden="true"
            />
          </button>
        </div>
      </div>

      <!-- Density & Radius row -->
      <div class="grid grid-cols-[1fr_auto] gap-2.5 pt-1.5 border-0 border-t border-solid border-[var(--fd-border-subtle)]">
        <div class="flex flex-col gap-1">
          <span class="text-[13px] font-medium text-[var(--fd-text-muted)]">信息密度</span>
          <div class="grid grid-cols-3 gap-1">
            <button
              v-for="item in THEME_DENSITY_OPTIONS"
              :key="item.value"
              type="button"
              :data-fd-density-option="item.value"
              :title="item.hint"
              class="box-border m-0 px-1.5 py-1 text-center font-sans text-[13px] font-medium rounded-[var(--fd-radius-xs)] border border-solid cursor-pointer transition-colors"
              :class="themeState.density === item.value
                ? 'border-[var(--fd-primary)] bg-[var(--fd-primary-soft)] text-[var(--accent-foreground)]'
                : 'border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] hover:border-[var(--fd-border-strong)]'"
              @click="selectDensity(item.value)"
            >
              {{ item.label }}
            </button>
          </div>
        </div>

        <div class="flex flex-col gap-1">
          <span class="text-[13px] font-medium text-[var(--fd-text-muted)]">圆角</span>
          <div class="inline-flex gap-1">
            <button
              v-for="item in THEME_RADIUS_OPTIONS"
              :key="item.value"
              type="button"
              :data-fd-radius-option="item.value"
              class="box-border m-0 px-2 py-1 font-sans text-[13px] font-medium rounded-[var(--fd-radius-xs)] border border-solid cursor-pointer transition-colors"
              :class="themeState.radiusScale === item.value
                ? 'border-[var(--fd-primary)] bg-[var(--fd-primary-soft)] text-[var(--accent-foreground)]'
                : 'border-[var(--fd-border-default)] bg-[var(--fd-bg-surface)] text-[var(--fd-text-secondary)] hover:border-[var(--fd-border-strong)]'"
              @click="selectRadius(item.value)"
            >
              {{ item.label }}
            </button>
          </div>
        </div>
      </div>

      <!-- Brand Primary Override -->
      <div class="flex flex-col gap-1.5">
        <div class="flex items-center justify-between">
          <span class="text-[13px] font-medium text-[var(--fd-text-muted)]">点缀主色</span>
          <span class="tabular-nums text-[13px] text-[var(--fd-text-muted)]">{{ themeState.brandPrimary || '跟随主题' }}</span>
        </div>
        <div class="flex items-center gap-1.5">
          <button
            v-for="swatch in BRAND_COLOR_PRESETS"
            :key="swatch.label"
            type="button"
            :title="swatch.label"
            :aria-label="swatch.label"
            class="box-border m-0 p-0 inline-flex h-[22px] w-[22px] items-center justify-center rounded-full border-2 border-solid cursor-pointer transition-transform hover:scale-110"
            :class="(themeState.brandPrimary || '') === swatch.value
              ? 'border-[var(--fd-text-primary)]'
              : 'border-transparent'"
            :style="{ backgroundColor: swatch.value || presetDefaultHex }"
            @click="selectBrand(swatch.value)"
          >
            <Check
              v-if="(themeState.brandPrimary || '') === swatch.value"
              :size="11"
              :class="!swatch.value && isDarkPreset ? 'text-[#020617]' : 'text-white'"
              aria-hidden="true"
            />
          </button>
          <input
            v-model="customColorDraft"
            type="color"
            title="自定义品牌十六进制颜色"
            aria-label="自定义品牌颜色"
            class="ml-auto h-[22px] w-7 cursor-pointer rounded border border-solid border-[var(--fd-border-default)] bg-transparent p-0"
          />
        </div>
      </div>

      <!-- Dark Mode Text Brightness Slider -->
      <div
        v-if="isDarkPreset"
        class="flex flex-col gap-1.5 pt-1.5 border-0 border-t border-solid border-[var(--fd-border-subtle)]"
      >
        <div class="flex items-center justify-between">
          <span class="text-[13px] font-medium text-[var(--fd-text-muted)]">暗黑文字亮度</span>
          <span class="tabular-nums text-[13px] text-[var(--fd-text-secondary)]">{{ themeState.darkTextBrightness }}%</span>
        </div>
        <div class="flex items-center gap-2">
          <span class="text-[13px] text-[var(--fd-text-muted)] shrink-0">柔和</span>
          <input
            type="range"
            data-fd-dark-text-brightness-slider
            aria-label="暗黑模式文字亮度"
            :min="DARK_TEXT_BRIGHTNESS_MIN"
            :max="DARK_TEXT_BRIGHTNESS_MAX"
            step="1"
            :value="themeState.darkTextBrightness"
            class="w-full h-1.5 cursor-pointer accent-[var(--fd-primary)]"
            @input="handleDarkTextBrightnessInput"
          />
          <span class="text-[13px] text-[var(--fd-text-muted)] shrink-0">高亮</span>
        </div>
      </div>

      <!-- Direct Entry to Full Theme Workshop -->
      <div class="pt-1.5 border-0 border-t border-solid border-[var(--fd-border-subtle)]">
        <button
          type="button"
          data-fd-open-theme-workshop
          class="box-border m-0 w-full px-3 py-2 flex items-center justify-between gap-2 font-sans text-[13px] font-medium rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] bg-[var(--fd-primary-soft)] text-[var(--accent-foreground)] hover:border-[var(--fd-primary)] cursor-pointer transition-colors"
          @click="handleOpenWorkshop"
        >
          <span class="inline-flex items-center gap-1.5">
            <SlidersHorizontal :size="13" aria-hidden="true" />
            <span>打开主题工坊 · 更多外观与实时预览</span>
          </span>
          <ArrowRight :size="13" aria-hidden="true" />
        </button>
      </div>
    </div>
  </FdPopover>
</template>
