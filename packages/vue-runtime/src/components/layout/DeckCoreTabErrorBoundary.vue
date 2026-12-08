<script setup lang="ts">
import { computed, onBeforeUnmount, onErrorCaptured, shallowRef, watch } from 'vue'
import { AlertTriangle, Check, Copy, RotateCw } from 'lucide-vue-next'
import { FdButton, useFlowDeskLocale } from '../../ui'
import { copyTextOffline } from '../../services/devToolbox'
import { flowDeskToast } from '../../services/flowDeskAlert'
import { isChunkLoadError, reloadForUpdatedAssets } from '../../services/resilientAsyncComponent'

defineOptions({ name: 'DeckCoreTabErrorBoundary' })

export interface FlowDeskTabCapturedError {
  tabId: string
  tabTitle: string
  tabPath: string
  message: string
  stack: string
  info: string
  occurredAt: string
  error: unknown
}

const {
  tabId = '',
  tabTitle = '',
  tabPath = '',
  showDetails = false
} = defineProps<{
  tabId?: string
  tabTitle?: string
  tabPath?: string
  showDetails?: boolean
}>()

const emit = defineEmits<{
  error: [payload: FlowDeskTabCapturedError]
  reload: [tabId: string]
  copy: [payload: { text: string; ok: boolean }]
}>()

const { t } = useFlowDeskLocale()

const capturedError = shallowRef<FlowDeskTabCapturedError | null>(null)
const detailsExpanded = shallowRef(showDetails)
const renderEpoch = shallowRef(0)
const copyFeedback = shallowRef<'idle' | 'copied' | 'failed'>('idle')
let copyResetTimer: ReturnType<typeof setTimeout> | null = null

function clearCopyTimer() {
  if (copyResetTimer !== null) {
    clearTimeout(copyResetTimer)
    copyResetTimer = null
  }
}

watch(
  () => tabId,
  () => {
    clearCopyTimer()
    capturedError.value = null
    detailsExpanded.value = showDetails
    copyFeedback.value = 'idle'
  }
)

onBeforeUnmount(() => {
  clearCopyTimer()
})

function formatCapturedError(err: unknown, info: string): FlowDeskTabCapturedError {
  const occurredAt = new Date().toISOString()
  let message = 'Unknown error'
  let stack = ''

  if (err instanceof Error) {
    message = err.message || err.name || 'Error'
    stack = err.stack || `${err.name}: ${message}`
  } else if (typeof err === 'string') {
    message = err || 'Error'
    stack = message
  } else if (err !== undefined && err !== null) {
    try {
      message = JSON.stringify(err)
    } catch {
      message = String(err)
    }
    stack = message
  }

  return {
    tabId,
    tabTitle,
    tabPath,
    message,
    stack: stack || message,
    info: String(info || ''),
    occurredAt,
    error: err
  }
}

onErrorCaptured((err, _instance, info) => {
  const payload = formatCapturedError(err, info)
  clearCopyTimer()
  copyFeedback.value = 'idle'
  capturedError.value = payload
  emit('error', payload)
  // Stop propagation so a single crashed tab cannot bring down sibling tabs or the admin shell.
  return false
})

const diagnosticText = computed(() => {
  const current = capturedError.value
  if (!current) {
    return ''
  }
  const lines = [
    '[FlowDesk Tab Diagnostics]',
    `Tab ID: ${current.tabId || '-'}`,
    `Tab Title: ${current.tabTitle || '-'}`,
    ...(current.tabPath ? [`Tab Path: ${current.tabPath}`] : []),
    `Time: ${current.occurredAt}`,
    ...(current.info ? [`Lifecycle: ${current.info}`] : []),
    `Message: ${current.message}`,
    'Stack:',
    current.stack
  ]
  return lines.join('\n')
})

const isChunkError = computed(() => Boolean(capturedError.value && isChunkLoadError(capturedError.value.error)))

const copyButtonLabel = computed(() => {
  if (copyFeedback.value === 'copied') {
    return t('common.copied')
  }
  return t('errorBoundary.copyDiagnostics')
})

function reload() {
  clearCopyTimer()
  capturedError.value = null
  detailsExpanded.value = showDetails
  copyFeedback.value = 'idle'
  renderEpoch.value += 1
  emit('reload', tabId)
}

async function copyDiagnostics() {
  const text = diagnosticText.value
  if (!text) {
    return
  }
  const ok = await copyTextOffline(text)
  clearCopyTimer()
  copyFeedback.value = ok ? 'copied' : 'failed'
  if (ok) {
    flowDeskToast.success(t('errorBoundary.copiedDiagnostics'))
  } else {
    flowDeskToast.error(t('errorBoundary.copyFailed'))
  }
  emit('copy', { text, ok })
  copyResetTimer = setTimeout(() => {
    copyFeedback.value = 'idle'
    copyResetTimer = null
  }, 2000)
}

defineExpose({
  reload,
  copyDiagnostics,
  hasError: computed(() => capturedError.value !== null),
  getDiagnostics: () => diagnosticText.value
})
</script>

<template>
  <div
    v-if="capturedError"
    key="error-card"
    class="fd-tab-boundary"
    role="alert"
    aria-live="assertive"
    data-fd-tab-error-boundary
  >
    <div class="fd-tab-boundary__card">
      <div class="fd-tab-boundary__head">
        <span class="fd-tab-boundary__icon" aria-hidden="true">
          <AlertTriangle :size="20" />
        </span>
        <div class="fd-tab-boundary__titles">
          <h3 class="fd-tab-boundary__title">
            {{ isChunkError ? '页面资源已更新，请刷新恢复' : t('errorBoundary.title') }}
          </h3>
          <p class="fd-tab-boundary__desc">
            {{ isChunkError ? '系统刚发布了新版前端资源，当前标签页引用的旧模块已失效，刷新即可继续使用。' : t('errorBoundary.description') }}
          </p>
        </div>
      </div>

      <dl v-if="!isChunkError && detailsExpanded" class="fd-tab-boundary__meta">
        <div class="fd-tab-boundary__meta-row">
          <dt>{{ t('errorBoundary.tabTitleLabel') }}</dt>
          <dd data-fd-boundary-title>{{ capturedError.tabTitle || '-' }}</dd>
        </div>
        <div class="fd-tab-boundary__meta-row">
          <dt>{{ t('errorBoundary.tabIdLabel') }}</dt>
          <dd class="is-mono" data-fd-boundary-id>{{ capturedError.tabId || '-' }}</dd>
        </div>
        <div class="fd-tab-boundary__meta-row">
          <dt>{{ t('errorBoundary.timeLabel') }}</dt>
          <dd class="is-mono" data-fd-boundary-time>{{ capturedError.occurredAt }}</dd>
        </div>
        <div class="fd-tab-boundary__meta-row">
          <dt>{{ t('errorBoundary.errorLabel') }}</dt>
          <dd class="is-error" data-fd-boundary-message>{{ capturedError.message }}</dd>
        </div>
      </dl>

      <pre
        v-if="!isChunkError && detailsExpanded && capturedError.stack"
        class="fd-tab-boundary__stack"
        data-fd-boundary-stack
      >{{ capturedError.stack }}</pre>

      <div class="fd-tab-boundary__actions">
        <FdButton
          v-if="isChunkError"
          variant="primary"
          size="sm"
          data-fd-boundary-refresh-page
          @click="reloadForUpdatedAssets"
        >
          <RotateCw :size="14" aria-hidden="true" />
          <span>立即刷新页面</span>
        </FdButton>
        <FdButton
          v-else
          variant="primary"
          size="sm"
          data-fd-boundary-reload
          @click="reload"
        >
          <RotateCw :size="14" aria-hidden="true" />
          <span>{{ t('errorBoundary.reload') }}</span>
        </FdButton>
        <FdButton
          v-if="!isChunkError"
          variant="ghost"
          size="sm"
          :aria-expanded="detailsExpanded"
          data-fd-boundary-toggle-details
          @click="detailsExpanded = !detailsExpanded"
        >
          <span>{{ detailsExpanded ? '收起诊断信息' : '展开诊断信息' }}</span>
        </FdButton>
        <FdButton variant="secondary" size="sm" data-fd-boundary-copy @click="copyDiagnostics">
          <Check v-if="copyFeedback === 'copied'" :size="14" aria-hidden="true" />
          <Copy v-else :size="14" aria-hidden="true" />
          <span>{{ copyButtonLabel }}</span>
        </FdButton>
      </div>
    </div>
  </div>
  <div v-else :key="`slot-${renderEpoch}`" class="fd-tab-boundary__host" data-fd-tab-boundary-host>
    <slot />
  </div>
</template>

<style scoped>
.fd-tab-boundary__host {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  width: 100%;
  height: 100%;
  min-width: 0;
  min-height: 0;
}

.fd-tab-boundary {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  min-height: 240px;
  padding: 24px;
  box-sizing: border-box;
  background: var(--fd-page-backdrop, var(--fd-bg-canvas, #f5f7fa));
  color: var(--fd-text-primary, #303133);
}

.fd-tab-boundary__card {
  width: min(620px, 100%);
  max-height: 100%;
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 20px 22px;
  box-sizing: border-box;
  border-radius: var(--fd-radius-lg, 10px);
  border: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #ebeef5));
  background: var(--fd-surface-card, var(--fd-bg-surface, #ffffff));
  box-shadow: var(--fd-shadow-md, 0 8px 24px rgba(15, 23, 42, 0.1));
  overflow: hidden;
}

.fd-tab-boundary__head {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.fd-tab-boundary__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 38px;
  height: 38px;
  border-radius: var(--fd-radius-md, 6px);
  background: var(--fd-danger-soft, rgba(220, 38, 38, 0.12));
  color: var(--fd-danger-text, #b91c1c);
  flex-shrink: 0;
}

.fd-tab-boundary__titles {
  min-width: 0;
  flex: 1;
}

.fd-tab-boundary__title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--fd-text-primary, #303133);
}

.fd-tab-boundary__desc {
  margin: 4px 0 0;
  font-size: var(--fd-font-size-xs, 12px);
  line-height: 1.5;
  color: var(--fd-text-secondary, #606266);
}

.fd-tab-boundary__meta {
  margin: 0;
  padding: 10px 12px;
  border-radius: var(--fd-radius-md, 6px);
  border: 1px solid var(--fd-border-subtle, #ebeef5);
  background: var(--fd-surface-subtle, var(--fd-bg-subtle, #f7f9fc));
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fd-tab-boundary__meta-row {
  display: grid;
  grid-template-columns: 88px minmax(0, 1fr);
  gap: 8px;
  align-items: baseline;
  font-size: var(--fd-font-size-xs, 12px);
  line-height: 1.45;
}

.fd-tab-boundary__meta-row dt {
  margin: 0;
  color: var(--fd-text-muted, #606875);
  font-weight: 500;
}

.fd-tab-boundary__meta-row dd {
  margin: 0;
  min-width: 0;
  color: var(--fd-text-primary, #303133);
  word-break: break-word;
}

.fd-tab-boundary__meta-row dd.is-mono {
  font-family: var(--fd-font-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
}

.fd-tab-boundary__meta-row dd.is-error {
  color: var(--fd-danger-text, #b91c1c);
  font-weight: 500;
}

.fd-tab-boundary__stack {
  margin: 0;
  padding: 10px 12px;
  max-height: 160px;
  overflow: auto;
  border-radius: var(--fd-radius-md, 6px);
  border: 1px solid var(--fd-border-subtle, #ebeef5);
  background: var(--fd-bg-subtle, #f7f9fc);
  color: var(--fd-text-secondary, #606266);
  font-family: var(--fd-font-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
  font-size: 11px;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
}

.fd-tab-boundary__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 2px;
}
</style>
