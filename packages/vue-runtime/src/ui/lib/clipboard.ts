/** DeckCore clipboard support for secure contexts and legacy modal focus scopes. */
/**
 * 兼容 HTTP 非安全上下文（如本地自定义域名）的剪贴板写入。
 * 优先使用 navigator.clipboard.writeText，不可用时自动回退到 execCommand('copy')。
 */
export async function copyTextOffline(text: string): Promise<boolean> {
  const value = String(text ?? '')
  if (!value) return false
  if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(value)
      return true
    } catch {
      // 非 HTTPS 或权限受限时回退到传统 textarea 复制
    }
  }
  if (typeof document === 'undefined') return false
  // 挂载到当前弹窗/抽屉内部，避免弹窗焦点限制抢走 textarea 焦点导致 execCommand('copy') 失败
  const activeEl = document.activeElement instanceof HTMLElement ? document.activeElement : null
  const host = activeEl?.closest(
    '.fd-ui-confirm-content, .fd-ui-drawer-content, .fd-ui-dialog-content, .fd-wmodal__box'
  ) || document.body
  const textarea = document.createElement('textarea')
  textarea.value = value
  textarea.readOnly = true
  textarea.style.position = 'fixed'
  textarea.style.left = '-9999px'
  textarea.style.top = '0'
  host.appendChild(textarea)
  textarea.focus({ preventScroll: true })
  textarea.select()
  textarea.setSelectionRange(0, value.length)
  let copied = false
  try {
    copied = document.execCommand('copy')
  } catch {
    copied = false
  }
  textarea.remove()
  activeEl?.focus?.({ preventScroll: true })
  return copied
}

