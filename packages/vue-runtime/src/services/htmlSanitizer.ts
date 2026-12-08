import DOMPurify from 'dompurify'

/** Remove unsafe markup before preview; the server remains the persistence trust boundary. */
export function sanitizeHtml(value: unknown) {
  return DOMPurify.sanitize(String(value ?? ''), {
    USE_PROFILES: { html: true },
    ADD_ATTR: ['data-type', 'data-checked', 'colspan', 'rowspan', 'target', 'rel', 'start']
  })
}
