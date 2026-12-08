/** Minimal worksheet surface used by report export. */
export interface ExcelRuntimeSheet {
  [key: string]: unknown
}

/** Minimal workbook surface used by report export. */
export interface ExcelRuntimeWorkbook {
  SheetNames: string[]
  Sheets: Record<string, ExcelRuntimeSheet>
}

/** Minimal SheetJS global contract kept outside the initial runtime bundle. */
export interface ExcelRuntime {
  utils: {
    aoa_to_sheet: (rows: unknown[][]) => ExcelRuntimeSheet
    book_new: () => ExcelRuntimeWorkbook
    book_append_sheet: (
      workbook: ExcelRuntimeWorkbook,
      sheet: ExcelRuntimeSheet,
      name: string
    ) => void
  }
  write: (
    workbook: ExcelRuntimeWorkbook,
    options: { bookType: 'xlsx'; type: 'array'; compression: boolean }
  ) => ArrayBuffer
}

declare global {
  interface Window {
    XLSX?: ExcelRuntime
  }
}

const EXCEL_ASSET_PATH = '/static/flowdesk/vendor/xlsx.min.js'
const EXCEL_LOAD_TIMEOUT_MS = 10_000
let runtimePromise: Promise<ExcelRuntime> | null = null

/** Deduplicate versioned SheetJS loading and keep Excel code out of the first screen. */
export function loadExcelRuntime(): Promise<ExcelRuntime> {
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return Promise.reject(new Error('Excel runtime requires a browser environment'))
  }
  if (window.XLSX) {
    return Promise.resolve(window.XLSX)
  }
  if (!runtimePromise) {
    runtimePromise = startRuntime().catch((error) => {
      runtimePromise = null
      throw error
    })
  }
  return runtimePromise
}

function startRuntime(): Promise<ExcelRuntime> {
  const assetSource = versionedExcelAssetUrl()
  const existing = findRuntimeScript(assetSource)
  const script = existing || document.createElement('script')

  return new Promise((resolve, reject) => {
    let timeoutId: number | null = null
    const cleanup = () => {
      script.removeEventListener('load', handleLoad)
      script.removeEventListener('error', handleError)
      if (timeoutId !== null) {
        window.clearTimeout(timeoutId)
        timeoutId = null
      }
    }
    const fail = (message: string) => {
      cleanup()
      script.remove()
      reject(new Error(message))
    }
    const handleLoad = () => {
      if (!window.XLSX) {
        fail('Excel runtime loaded without exposing window.XLSX')
        return
      }
      cleanup()
      resolve(window.XLSX)
    }
    const handleError = () => fail(`Failed to load Excel runtime: ${assetSource}`)

    script.addEventListener('load', handleLoad)
    script.addEventListener('error', handleError)
    timeoutId = window.setTimeout(
      () => fail(`Excel runtime timed out: ${assetSource}`),
      EXCEL_LOAD_TIMEOUT_MS
    )
    if (!existing) {
      script.async = true
      script.dataset.flowdeskRuntime = 'excel'
      script.src = assetSource
      document.head.appendChild(script)
    }
  })
}

function versionedExcelAssetUrl() {
  const version = readFlowDeskAssetVersion()
  return version
    ? `${EXCEL_ASSET_PATH}?v=${encodeURIComponent(version)}`
    : EXCEL_ASSET_PATH
}

function readFlowDeskAssetVersion() {
  const scripts = Array.from(document.scripts).reverse()
  for (const script of scripts) {
    const source = script.getAttribute('src') || ''
    if (!source) {
      continue
    }
    try {
      const url = new URL(source, window.location.href)
      if (url.pathname.endsWith('/static/flowdesk/flowdesk.umd.js')) {
        return url.searchParams.get('v') || ''
      }
    } catch (error) {
      // Ignore malformed unrelated script URLs.
    }
  }
  return ''
}

function findRuntimeScript(assetSource: string) {
  const expected = new URL(assetSource, window.location.href).href
  return Array.from(document.scripts).find((script) => script.src === expected)
}
