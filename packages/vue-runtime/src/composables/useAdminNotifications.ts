import { ref } from 'vue'
import { requestJson } from '../services/http'

export interface UseAdminNotificationsOptions {
  openDocCenter: () => void
  openDataExport: () => void
  openTaskCenter: () => void
}

export function useAdminNotifications(options: UseAdminNotificationsOptions) {
  const notifyMounted = ref(false)
  const notifyVisible = ref(false)
  const unreadNotificationCount = ref(0)
  let notificationPollTimer = 0

  async function pollUnreadNotifications() {
    try {
      const data = await requestJson<{ unread_count?: number }>('/api/flowdesk/notifications/list', {
        params: { unread_only: 1, limit: 1 }
      })
      unreadNotificationCount.value = Number(data?.unread_count || 0)
    } catch {
      // Silent background poll failure.
    }
  }

  function handleNotificationNavigate(payload: { linkType: string; linkTarget: string }) {
    if (payload.linkType === 'doc') {
      const docId = Number(payload.linkTarget || 0)
      if (docId > 0) {
        try {
          sessionStorage.setItem('__fd_doc_deeplink', JSON.stringify({ id: docId, token: '' }))
        } catch {
          // Ignore storage error.
        }
      }
      options.openDocCenter()
    } else if (payload.linkType === 'export') {
      const exportId = Number(payload.linkTarget || 0)
      if (exportId > 0) {
        try {
          sessionStorage.setItem('__fd_export_deeplink', JSON.stringify({ id: exportId }))
        } catch {
          // Ignore storage error.
        }
        window.dispatchEvent(new CustomEvent('flowdesk:open-export', { detail: { id: exportId } }))
      }
      options.openDataExport()
    } else if (payload.linkType === 'task') {
      options.openTaskCenter()
    }
  }

  function handleUnreadChangeEvent(ev: Event) {
    const detail = (ev as CustomEvent<{ count?: number }>)?.detail
    if (detail && typeof detail.count === 'number') {
      unreadNotificationCount.value = detail.count
    }
  }

  function handleNotificationNavEvent(ev: Event) {
    const detail = (ev as CustomEvent<{ linkType?: string; linkTarget?: string }>)?.detail
    if (detail?.linkType) {
      handleNotificationNavigate({
        linkType: detail.linkType,
        linkTarget: detail.linkTarget || ''
      })
    }
  }

  function startNotificationPolling(intervalMs = 30000) {
    void pollUnreadNotifications()
    if (notificationPollTimer) {
      window.clearInterval(notificationPollTimer)
    }
    notificationPollTimer = window.setInterval(() => {
      if (document.hidden) return
      void pollUnreadNotifications()
    }, intervalMs)
  }

  function stopNotificationPolling() {
    if (notificationPollTimer) {
      window.clearInterval(notificationPollTimer)
      notificationPollTimer = 0
    }
  }

  function bindNotificationEvents() {
    window.addEventListener('flowdesk:unread-change', handleUnreadChangeEvent)
    window.addEventListener('flowdesk:notification-navigate', handleNotificationNavEvent)
  }

  function unbindNotificationEvents() {
    window.removeEventListener('flowdesk:unread-change', handleUnreadChangeEvent)
    window.removeEventListener('flowdesk:notification-navigate', handleNotificationNavEvent)
  }

  return {
    notifyMounted,
    notifyVisible,
    unreadNotificationCount,
    pollUnreadNotifications,
    handleNotificationNavigate,
    startNotificationPolling,
    stopNotificationPolling,
    bindNotificationEvents,
    unbindNotificationEvents
  }
}
