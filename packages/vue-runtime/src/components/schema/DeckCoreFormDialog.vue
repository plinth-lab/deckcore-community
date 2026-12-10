<template>
  <DeckCoreFormShell
    :embedded="embedded"
    :model-value="visible"
    :title="dialogTitle"
    :width="dialogWidth"
    :close-on-click-modal="mode === 'detail'"
    :class="['fd-form-dialog', { 'fd-form-dialog--detail': mode === 'detail' }]"
    :style="dialogStyle"
    :append-to="dialogAppendTarget"
    modal-class="fd-form-dialog-overlay"
    top="0"
    destroy-on-close
    @opened="dialogGeometry.opened"
    @update:model-value="$emit('update:visible', $event)"
  >
    <div
      ref="formDialogBody"
      class="fd-form-dialog__body"
      :class="{ 'fd-form-embedded__body': embedded }"
      @keydown.capture="handleSubmitShortcut"
    >
      <div v-if="loading" class="fd-form-dialog__loading" role="status" aria-live="polite">
        <Loader2 :size="16" class="animate-spin" aria-hidden="true" />
        <span>{{ loadingMessage || '正在加载，请稍候…' }}</span>
      </div>
      <div
        v-else-if="loadingError"
        class="fd-form-dialog__loading-error fd-form-alert fd-form-alert--error"
        role="alert"
      >
        {{ loadingError }}
      </div>
      <template v-else-if="form">
        <div
          v-if="pendingDraft && mode !== 'detail'"
          class="fd-form-draft-banner"
          role="status"
          data-fd-form-draft-banner
        >
          <span class="fd-form-draft-banner__text">
            检测到未提交的本地草稿（保存于 {{ pendingDraft.updatedAtText }}）
          </span>
          <div class="fd-form-draft-banner__actions">
            <FdButton
              size="xs"
              variant="primary"
              data-fd-action="restore-form-draft"
              @click="restoreDraft"
            >
              恢复草稿
            </FdButton>
            <FdButton
              size="xs"
              variant="ghost"
              data-fd-action="discard-form-draft"
              @click="discardDraft"
            >
              删除草稿
            </FdButton>
          </div>
        </div>
        <form
          class="fd-form"
          :style="{ '--fd-form-label-width': formLabelWidth }"
          @submit.prevent
        >
        <template v-for="section in renderedFormSections" :key="section.key">
          <div class="fd-form-section-divider" :style="sectionDividerStyle(section)">
            <div class="fd-form-divider" role="separator">
              <span class="fd-form-divider__text">{{ section.title }}</span>
            </div>
          </div>

          <DeckCoreFormDetailTable
            v-if="mode === 'detail'"
            :section="section"
            :actions="formDetailTableActions"
          />

          <DeckCoreFormSectionFields
            v-else
            :section="section"
            :values="values"
            :validation-errors="validationErrors"
            :server-derive-states="serverDeriveStates"
            :upload-parse-states="uploadParseStates"
            :upload-warnings="uploadWarnings"
            :actions="formSectionFieldsActions"
          />
        </template>
        </form>
        <div
          v-if="form.lookup && mode !== 'detail'"
          class="fd-form-lookup__status"
          :class="`fd-form-lookup__status--${formLookupState.status}`"
        >
          <div
            class="fd-form-alert"
            :class="`fd-form-alert--${formLookupStatusType || 'info'}`"
            role="status"
          >
            {{ formLookupStatusText }}
          </div>
        </div>
      </template>
    </div>

    <template #footer>
      <DeckCoreFormFooter
        :mode="mode"
        :embedded="embedded"
        :cancel-visible="cancelVisible"
        :submit-visible="submitVisible"
        :submit-label="submitLabel"
        :loading="loading"
        :submitting="props.submitting"
        :loading-error="loadingError"
        :lookup="form?.lookup"
        :lookup-state="formLookupState"
        :lookup-submit-disabled="formLookupSubmitDisabled"
        :actions="formFooterActions"
      />
    </template>
  </DeckCoreFormShell>
  <DeckCoreOptionCopyMenu
    :visible="optionCopyMenu.visible"
    :x="optionCopyMenu.x"
    :y="optionCopyMenu.y"
    :value="optionCopyMenu.value"
    :label="optionCopyMenu.label"
    :host="optionMenuHost"
    :can-pin="Boolean(optionMenuField) && optionCopyMenu.value !== FD_SELECT_ALL_VALUE"
    :pinned="Boolean(optionMenuField && isFieldOptionPinned(optionMenuField, { value: optionCopyMenu.value, label: optionCopyMenu.label }))"
    :actions="optionCopyMenuActions"
  />
  <DeckCoreDiffConfirmDialog
    v-model:visible="diffConfirm.visible"
    :append-to="dialogAppendTarget"
    :changes="diffConfirm.changes"
    @opened="dialogGeometry.syncOverlayPosition"
    @cancel="cancelDiffConfirm"
    @confirm="confirmDiffSave"
  />
</template>

<script setup lang="ts">
import './DeckCoreFormDialog.base.css'
import './DeckCoreFormDialog.virtual-tree.css'
import './DeckCoreFormDialog.structured-rows.css'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Loader2 } from '@lucide/vue'
import { FdButton } from '../../ui'
import DeckCoreFormShell from './DeckCoreFormShell.vue'
import DeckCoreFormDetailTable from './DeckCoreFormDetailTable.vue'
import DeckCoreFormFooter from './DeckCoreFormFooter.vue'
import DeckCoreFormSectionFields from './DeckCoreFormSectionFields.vue'
import DeckCoreOptionCopyMenu from './DeckCoreOptionCopyMenu.vue'
import DeckCoreDiffConfirmDialog from './DeckCoreDiffConfirmDialog.vue'
import { useFormDialogDraft } from '../../composables/useFormDialogDraft'
import {
  useDeckCoreFormDialogRuntime,
  type DeckCoreFormDialogEmit,
  type DeckCoreFormDialogProps
} from '../../composables/useDeckCoreFormDialogRuntime'

defineOptions({ name: 'DeckCoreFormDialog' })

const props = withDefaults(defineProps<DeckCoreFormDialogProps>(), {
  mode: 'edit',
  operation: 'create',
  embedded: false,
  cancelVisible: true,
  submitVisible: true,
  submitLabel: '提交',
  loading: false,
  submitting: false,
  loadingMessage: '',
  loadingError: ''
})
const emit = defineEmits<DeckCoreFormDialogEmit>()
const runtime = useDeckCoreFormDialogRuntime(props, emit)
const {
  visible,
  form,
  mode,
  embedded,
  cancelVisible,
  submitVisible,
  submitLabel,
  loading,
  loadingMessage,
  loadingError,
  dialogTitle,
  dialogWidth,
  dialogStyle,
  dialogAppendTarget,
  dialogGeometry,
  formDialogBody,
  formLabelWidth,
  visibleFormSections,
  sectionDividerStyle,
  formDetailTableActions,
  formSectionFieldsActions,
  values,
  validationErrors,
  serverDeriveStates,
  uploadParseStates,
  uploadWarnings,
  formLookupState,
  formLookupSubmitDisabled,
  formLookupStatusText,
  formLookupStatusType,
  formFooterActions,
  optionCopyMenu,
  optionMenuHost,
  optionMenuField,
  isFieldOptionPinned,
  optionCopyMenuActions,
  FD_SELECT_ALL_VALUE,
  diffConfirm,
  cancelDiffConfirm,
  confirmDiffSave
} = runtime

function handleSubmitShortcut(event: KeyboardEvent) {
  if (event.isComposing || event.repeat) {
    return
  }
  if (!(event.ctrlKey || event.metaKey) || event.key !== 'Enter') {
    return
  }
  if (
    props.submitting
    || loading.value
    || loadingError.value
    || mode.value === 'detail'
    || !submitVisible.value
  ) {
    return
  }
  event.preventDefault()
  event.stopPropagation()
  formFooterActions.submit()
}

const {
  pendingDraft,
  restoreDraft,
  discardDraft
} = useFormDialogDraft({
  visible: () => visible.value,
  form: () => props.form,
  mode: () => mode.value,
  operation: () => props.operation,
  loading: () => loading.value,
  submitting: () => props.submitting,
  subjectCacheKey: () => props.subjectCacheKey,
  initialValues: () => props.initialValues,
  values
})

// Progressively mount very large forms (>45 fields) across animation frames so the
// first two visible sections paint immediately without blocking the main thread.
const PROGRESSIVE_FIELD_THRESHOLD = 45
const INITIAL_SECTION_BATCH = 2
const NEXT_SECTION_BATCH = 2
const allVisibleSections = computed(() => visibleFormSections())
const mountedSectionLimit = ref(Number.POSITIVE_INFINITY)
let progressiveMountRaf = 0

function cancelProgressiveMount() {
  if (progressiveMountRaf && typeof window !== 'undefined') {
    window.cancelAnimationFrame(progressiveMountRaf)
    progressiveMountRaf = 0
  }
}

function scheduleProgressiveSections(totalSections: number) {
  cancelProgressiveMount()
  if (typeof window === 'undefined' || typeof window.requestAnimationFrame !== 'function') {
    mountedSectionLimit.value = totalSections
    return
  }
  const step = () => {
    progressiveMountRaf = 0
    if (!visible.value || loading.value) return
    if (mountedSectionLimit.value >= totalSections) return
    mountedSectionLimit.value = Math.min(totalSections, mountedSectionLimit.value + NEXT_SECTION_BATCH)
    if (mountedSectionLimit.value < totalSections) {
      progressiveMountRaf = window.requestAnimationFrame(step)
    }
  }
  progressiveMountRaf = window.requestAnimationFrame(step)
}

watch(
  () => [visible.value, loading.value, props.form?.key || '', allVisibleSections.value.length] as const,
  ([isVisible, isLoading, _formKey, sectionCount]) => {
    cancelProgressiveMount()
    if (!isVisible || isLoading || sectionCount <= INITIAL_SECTION_BATCH) {
      mountedSectionLimit.value = Number.POSITIVE_INFINITY
      return
    }
    const totalFields = allVisibleSections.value.reduce((sum, s) => sum + s.fields.length, 0)
    if (totalFields <= PROGRESSIVE_FIELD_THRESHOLD) {
      mountedSectionLimit.value = Number.POSITIVE_INFINITY
      return
    }
    mountedSectionLimit.value = INITIAL_SECTION_BATCH
    scheduleProgressiveSections(sectionCount)
  },
  { immediate: true }
)

onBeforeUnmount(cancelProgressiveMount)

const renderedFormSections = computed(() => (
  mountedSectionLimit.value >= allVisibleSections.value.length
    ? allVisibleSections.value
    : allVisibleSections.value.slice(0, mountedSectionLimit.value)
))
</script>
