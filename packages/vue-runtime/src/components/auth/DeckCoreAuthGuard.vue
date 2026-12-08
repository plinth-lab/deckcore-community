<template>
  <FdDialog
    v-if="visible"
    v-model:open="visible"
    content-class="fd-auth-guard"
    width="min(36vw, 440px)"
    :show-close="false"
    :close-on-click-outside="false"
    :close-on-escape="false"
  >
    <div class="fd-auth-guard__content">
      <div class="fd-auth-guard__icon" aria-hidden="true"><Lock :size="22" /></div>
      <h3>登录失效</h3>
      <p>当前登录状态已失效，请重新登录后继续操作。</p>
      <div class="fd-auth-guard__actions">
        <FdButton variant="primary" :loading="checking" @click="startLogin">
          重新登录
        </FdButton>
        <FdButton v-if="popupBlocked" @click="openInCurrentPage">
          当前页跳转登录
        </FdButton>
      </div>
    </div>
  </FdDialog>
</template>

<script setup lang="ts">
/* A login-expired response blocks the page until the host session is restored; polling only closes the guard after confirmation. */
import { Lock } from 'lucide-vue-next'
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { FdButton, FdDialog } from '../../ui'
import { requestJson } from '../../services/http'
import { publishAuthRestored, subscribeAuthRestored } from '../../services/authSync'
import { flowDeskMessage } from '../../services/flowDeskAlert'
import { attemptFeishuInAppLogin, isFeishuClient } from '../../services/feishuAuth'

defineOptions({ name: 'DeckCoreAuthGuard' })

const props = defineProps<{
  statusApi?: string
  loginUrl?: string
  pollIntervalMs?: number
  currentSubjectCacheKey?: string
  feishuAppId?: string
  feishuInAppLoginApi?: string
}>()

const visible = ref(false)
const checking = ref(false)
const popupBlocked = ref(false)
const errorLoginUrl = ref('')
const errorStatusApi = ref('')
let pollTimer = 0
let loginPopup: Window | null = null
let statusCheckPromise: Promise<boolean> | null = null
let unsubscribeAuthRestored: () => void = () => undefined

onMounted(() => {
  window.addEventListener('flowdesk:auth-expired', handleAuthExpired as EventListener)
  window.addEventListener('focus', handleWindowFocus)
  document.addEventListener('visibilitychange', handleVisibilityChange)
  window.addEventListener('message', handleLoginMessage)
  unsubscribeAuthRestored = subscribeAuthRestored((detail) => {
    if (visible.value) {
      void checkStatus(false)
      return
    }
    const incomingSubject = typeof detail?.subjectCacheKey === 'string' ? detail.subjectCacheKey : ''
    const currentSubject = props.currentSubjectCacheKey || ''
    // If another tab switched to a DIFFERENT account while this tab is still open, immediately
    // re-verify and refresh identity so unsaved forms cannot be submitted under the wrong user.
    if (incomingSubject && currentSubject && incomingSubject !== currentSubject) {
      void checkStatus(false, true)
    }
  })
})

onUnmounted(() => {
  stopPolling()
  window.removeEventListener('flowdesk:auth-expired', handleAuthExpired as EventListener)
  window.removeEventListener('focus', handleWindowFocus)
  document.removeEventListener('visibilitychange', handleVisibilityChange)
  window.removeEventListener('message', handleLoginMessage)
  window.removeEventListener('keydown', blockBackgroundKeyboard, true)
  unsubscribeAuthRestored()
})

watch(visible, (blocked) => {
  if (blocked) {
    window.addEventListener('keydown', blockBackgroundKeyboard, true)
  } else {
    stopPolling()
    checking.value = false
    window.removeEventListener('keydown', blockBackgroundKeyboard, true)
  }
})

let feishuRenewPromise: Promise<void> | null = null

function handleAuthExpired(event: CustomEvent<{ loginUrl?: string; statusApi?: string }>) {
  errorLoginUrl.value = event.detail?.loginUrl || ''
  errorStatusApi.value = event.detail?.statusApi || ''
  if (props.feishuAppId && isFeishuClient()) {
    if (!feishuRenewPromise) {
      feishuRenewPromise = attemptFeishuInAppLogin({
        providers: ['feishu_inapp'],
        feishu: {
          appId: props.feishuAppId,
          inappLoginApi: props.feishuInAppLoginApi
        }
      })
        .then(async (result) => {
          if (result.status === 'authenticated') {
            const restored = await checkStatus(true)
            if (restored) {
              return
            }
          }
          visible.value = true
        })
        .catch(() => {
          visible.value = true
        })
        .finally(() => {
          feishuRenewPromise = null
        })
    }
    return
  }
  visible.value = true
}

function handleLoginMessage(event: MessageEvent) {
  if (event.origin !== window.location.origin || event.data?.type !== 'flowdesk-auth-restored') {
    return
  }
  if (visible.value) {
    void checkStatus()
  }
}

function blockBackgroundKeyboard(event: KeyboardEvent) {
  if (!visible.value) {
    return
  }
  const key = (event.key || '').toLowerCase()
  // Allow browser reload shortcuts (F5, Ctrl/Cmd+R) so the user is never trapped.
  if (key === 'f5' || ((event.ctrlKey || event.metaKey) && key === 'r')) {
    return
  }
  const target = event.target as HTMLElement | null
  if (target && target.closest('.fd-auth-guard')) {
    return
  }
  event.preventDefault()
  event.stopImmediatePropagation()
}

function openInCurrentPage() {
  const baseUrl = errorLoginUrl.value || props.loginUrl || '/flowdesk/auth/login?mode=popup'
  const pageUrl = baseUrl.replace(/mode=popup/i, 'mode=page')
  const returnPath = `${window.location.pathname}${window.location.search}`
  const sep = pageUrl.includes('?') ? '&' : '?'
  window.location.href = pageUrl.includes('return=')
    ? pageUrl
    : `${pageUrl}${sep}return=${encodeURIComponent(returnPath)}`
}

async function startLogin() {
  const url = errorLoginUrl.value || props.loginUrl || '/flowdesk/auth/login?mode=popup'
  popupBlocked.value = false
  // A named window can retain another tab's opener. Use a fresh target so the
  // callback message always returns to the tab that opened this guard.
  const popup = window.open(
    url,
    `flowdesk-auth-login-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    'width=960,height=720,resizable=yes,scrollbars=yes'
  )
  if (!popup) {
    loginPopup = null
    checking.value = false
    popupBlocked.value = true
    flowDeskMessage.warning('浏览器拦截了登录弹窗，请允许弹窗或点击「当前页跳转登录」')
    return
  }
  loginPopup = popup
  checking.value = true
  if (await checkStatus()) {
    return
  }
  startPolling()
}

function startPolling() {
  if (pollTimer) {
    return
  }
  pollTimer = window.setInterval(() => {
    if (loginPopup && loginPopup.closed) {
      loginPopup = null
      checking.value = false
      void checkStatus().then((restored) => {
        if (!restored && !loginPopup) {
          stopPolling()
        }
      })
      return
    }
    void checkStatus()
  }, Math.max(500, Number(props.pollIntervalMs || 2000)))
}

function stopPolling() {
  if (pollTimer) {
    window.clearInterval(pollTimer)
    pollTimer = 0
  }
}

async function checkStatus(announce = true, accountSwitchSync = false): Promise<boolean> {
  if (statusCheckPromise) {
    return statusCheckPromise
  }
  const statusApi = errorStatusApi.value || props.statusApi || '/api/flowdesk/auth/status'
  statusCheckPromise = (async () => {
    try {
      const status = await requestJson<{ authenticated?: boolean; subjectCacheKey?: string }>(statusApi, {
        suppressAuthEvent: true
      })
      if (status.authenticated === true) {
        const wasBlocked = visible.value
        stopPolling()
        loginPopup = null
        checking.value = false
        popupBlocked.value = false
        visible.value = false
        if (wasBlocked) {
          flowDeskMessage.success('登录成功')
        } else if (accountSwitchSync) {
          flowDeskMessage.warning('检测到其他标签页已切换账号，正在同步最新身份与权限')
        }
        if (announce) {
          publishAuthRestored(status)
        }
        window.dispatchEvent(new CustomEvent('flowdesk:auth-restored', { detail: status }))
        return true
      }
      if (accountSwitchSync) {
        visible.value = true
      }
    } catch (_error) {
      // Keep the blocking dialog open while the login window is unfinished.
    } finally {
      statusCheckPromise = null
    }
    return false
  })()
  return statusCheckPromise
}

function handleWindowFocus() {
  if (visible.value) {
    void checkStatus()
  }
}

function handleVisibilityChange() {
  if (!document.hidden && visible.value) {
    void checkStatus()
  }
}
</script>

<style scoped>
.fd-auth-guard__content {
  padding: 12px 20px 18px;
  text-align: center;
}

.fd-auth-guard__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  margin-bottom: 10px;
  border-radius: 50%;
  color: var(--fd-danger-text, #b42318);
  background: var(--fd-danger-soft, #fef3f2);
  font-size: 22px;
}

.fd-auth-guard__content h3 {
  margin: 0 0 8px;
  color: var(--fd-text-primary, #1d2939);
  font-size: 18px;
}

.fd-auth-guard__content p {
  margin: 0 0 20px;
  color: var(--fd-text-secondary, #667085);
  font-size: 14px;
}

.fd-auth-guard__actions {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}
</style>
