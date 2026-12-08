/**
 * Visible dialogs/drawers/window modals own Enter and copy shortcuts, including
 * teleported form content and Reka UI confirm/alert dialogs. Search poppers remain usable;
 * hidden mounted dialogs (e.g. inside KeepAlive tabs) must not disable page actions.
 */
export function hasOpenFlowDeskDialog(): boolean {
  if (typeof document === 'undefined' || typeof window === 'undefined') {
    return false
  }
  return Array.from(document.querySelectorAll(
    '.fd-wmodal__overlay, .fd-report-chart__workspace--modal, .fd-ui-confirm-content, .fd-ui-dialog-content, .fd-ui-drawer-content, [role="dialog"], [role="alertdialog"], [aria-modal="true"]'
  )).some((element) => {
    if (element.closest('[aria-hidden="true"]') || !element.getClientRects().length) {
      return false
    }
    const style = window.getComputedStyle(element)
    return style.display !== 'none' && style.visibility !== 'hidden'
  })
}
