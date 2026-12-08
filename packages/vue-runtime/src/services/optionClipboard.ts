/** Copy option text on HTTP and HTTPS while restoring focus inside the open selector. */
export async function copyOptionToClipboard(text: string, host?: HTMLElement | null): Promise<boolean> {
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text)
      return true
    }
  } catch (_error) { /* Fall back for local HTTP or denied clipboard permission. */ }
  const active = document.activeElement instanceof HTMLElement ? document.activeElement : null
  const textarea = document.createElement('textarea')
  textarea.value = text
  textarea.readOnly = true
  textarea.style.cssText = 'position:fixed;left:-9999px;top:0'
  ;(host || document.body).appendChild(textarea)
  try {
    textarea.select()
    return document.execCommand('copy')
  } catch (_error) {
    return false
  } finally {
    active?.focus({ preventScroll: true })
    textarea.remove()
  }
}
