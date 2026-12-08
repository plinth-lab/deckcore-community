import { onMounted, onUnmounted, ref } from 'vue'

export const FLOWDESK_MOBILE_MAX_WIDTH = 992

/**
 * 跟踪 FlowDesk 统一移动端断点，并在窗口缩放或设备旋转后更新。
 * 外壳和 SchemaPage 共用同一边界，避免脚本状态与 CSS 媒体查询不一致。
 */
export function useMobileViewport() {
  const isMobileViewport = ref(readMobileViewport())

  function updateMobileViewport() {
    isMobileViewport.value = readMobileViewport()
  }

  onMounted(() => {
    updateMobileViewport()
    window.addEventListener('resize', updateMobileViewport, { passive: true })
  })

  onUnmounted(() => {
    window.removeEventListener('resize', updateMobileViewport)
  })

  return isMobileViewport
}

function readMobileViewport() {
  return typeof window !== 'undefined' && window.innerWidth <= FLOWDESK_MOBILE_MAX_WIDTH
}
