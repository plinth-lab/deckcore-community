/**
 * Standalone sanitized print documents and PNG encoding for prepared canvases.
 * No runtime page styles or scripts are copied into the printable document.
 */
import DOMPurify from 'dompurify'

/** Presentation metadata for a clean, self-contained print document. */
export interface CleanPrintOptions {
  subtitle?: string
  orientation?: 'portrait' | 'landscape'
  generatedAt?: string
}

function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, (character) => {
    const entities: Record<string, string> = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }
    return entities[character]
  })
}

function printStyles(orientation: 'portrait' | 'landscape'): string {
  return `
    @page {
      size: A4 ${orientation};
      margin: 14mm;
    }

    body {
      margin: 0;
      color: #172033;
      background: #ffffff;
      font-family: system-ui, sans-serif;
      font-size: 12pt;
      line-height: 1.6;
      overflow-wrap: anywhere;
    }

    header {
      margin-bottom: 20px;
      border-bottom: 1px solid #d5d9e0;
    }

    h1 {
      margin: 0 0 8px;
      font-size: 22pt;
    }

    .fd-print-meta {
      color: #526075;
      white-space: pre-wrap;
    }

    table {
      width: 100%;
      border-collapse: collapse;
    }

    th, td {
      padding: 6px;
      border: 1px solid #d5d9e0;
      text-align: left;
      vertical-align: top;
    }

    img {
      max-width: 100%;
      height: auto;
    }

    pre {
      white-space: pre-wrap;
      overflow-wrap: anywhere;
    }

    @media print {
      body {
        background: #ffffff;
        print-color-adjust: exact;
      }

      nav, button, input, select, textarea, .no-print, [data-no-print] {
        display: none !important;
      }

      thead {
        display: table-header-group;
      }

      tr, img, blockquote {
        break-inside: avoid;
      }

      a {
        color: inherit;
        text-decoration: none;
      }
    }
  `
}

/** Sanitize rich text and escape metadata before placing it into a fresh document. */
export function buildCleanPrintDocument(
  title: string,
  bodyHtml: string,
  options: CleanPrintOptions = {}
): string {
  const orientation = options.orientation === 'landscape' ? 'landscape' : 'portrait'
  // Inline CSS can load remote resources or obscure the document; strip it too.
  const body = DOMPurify.sanitize(bodyHtml, {
    USE_PROFILES: { html: true },
    FORBID_TAGS: ['style', 'link', 'iframe', 'object', 'embed', 'form', 'base'],
    FORBID_ATTR: ['style', 'srcset'],
    SANITIZE_NAMED_PROPS: true
  })
  const subtitle = options.subtitle
    ? `<p class="fd-print-meta">${escapeHtml(options.subtitle)}</p>`
    : ''
  const generatedAt = options.generatedAt
    ? `<p class="fd-print-meta">${escapeHtml(options.generatedAt)}</p>`
    : ''
  return `<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src https: data: blob:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
  <title>${escapeHtml(title)}</title>
  <style>${printStyles(orientation)}</style>
</head>
<body>
  <header>
    <h1>${escapeHtml(title)}</h1>
    ${subtitle}
    ${generatedAt}
  </header>
  <main>${body}</main>
</body>
</html>`
}

/** Open and print a clean document; report blocked or unavailable browser windows. */
export function openCleanPrintWindow(
  title: string,
  bodyHtml: string,
  options: CleanPrintOptions = {}
): boolean {
  if (typeof window === 'undefined') {
    return false
  }
  const html = buildCleanPrintDocument(title, bodyHtml, options)
  let popup: Window | null = null
  try {
    popup = window.open('', '_blank')
    if (!popup) {
      return false
    }
    const printWindow = popup
    // Keep the initial same-origin document writable without retaining an opener.
    popup.opener = null
    popup.document.open()
    popup.document.write(html)
    popup.document.close()
    const print = () => {
      if (!printWindow.closed) {
        printWindow.focus()
        printWindow.print()
      }
    }
    if (popup.document.readyState === 'complete') {
      print()
    } else {
      popup.addEventListener('load', print, { once: true })
    }
    return true
  } catch {
    popup?.close()
    return false
  }
}

/** Encode a caller-rendered canvas; tainted/empty canvases yield no PNG payload. */
export function exportCanvasToPngDataUrl(canvas: HTMLCanvasElement): string {
  try {
    const dataUrl = canvas.toDataURL('image/png')
    return dataUrl.startsWith('data:image/png') ? dataUrl : ''
  } catch {
    return ''
  }
}
