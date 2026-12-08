/** Minimal ECharts instance surface used by the report chart panel. */
export interface EChartsRuntimeInstance {
  setOption: (option: unknown, options?: boolean | Record<string, unknown>) => void
  resize: () => void
  dispose: () => void
  getDataURL: (options?: { type?: 'svg' | 'png' }) => string
}

/** Minimal ECharts global contract kept outside the initial runtime bundle. */
export interface EChartsRuntime {
  init: (
    element: HTMLElement,
    theme?: string | null,
    options?: { renderer?: 'canvas' | 'svg' }
  ) => EChartsRuntimeInstance
}

declare global {
  interface Window {
    echarts?: EChartsRuntime
  }
}

const ECHARTS_ASSET_PATH = '/static/flowdesk/vendor/echarts.min.js'
const ECHARTS_LOAD_TIMEOUT_MS = 10_000
let pendingRuntime: Promise<EChartsRuntime> | null = null

/** Deduplicate versioned ECharts loading so opening charts never blocks page bootstrap. */
export function loadEChartsRuntime(): Promise<EChartsRuntime> {
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return Promise.reject(new Error('ECharts runtime requires a browser environment'))
  }
  if (window.echarts) {
    return Promise.resolve(window.echarts)
  }
  if (pendingRuntime) {
    return pendingRuntime
  }

  pendingRuntime = new Promise<EChartsRuntime>((resolve, reject) => {
    const assetSource = echartsAssetSource()
    const existing = findRuntimeScript(assetSource)
    const script = existing || document.createElement('script')
    let timeoutId: number | null = null

    const cleanupListeners = () => {
      script.removeEventListener('load', handleLoad)
      script.removeEventListener('error', handleError)
      if (timeoutId !== null) {
        window.clearTimeout(timeoutId)
        timeoutId = null
      }
    }
    const fail = (message: string) => {
      cleanupListeners()
      script.remove()
      reject(new Error(message))
    }
    const handleLoad = () => {
      if (!window.echarts) {
        fail('ECharts runtime loaded without exposing window.echarts')
        return
      }
      cleanupListeners()
      resolve(window.echarts)
    }
    const handleError = () => fail(`Failed to load ECharts runtime: ${assetSource}`)

    script.addEventListener('load', handleLoad)
    script.addEventListener('error', handleError)
    timeoutId = window.setTimeout(() => {
      fail(`ECharts runtime timed out: ${assetSource}`)
    }, ECHARTS_LOAD_TIMEOUT_MS)
    if (!existing) {
      script.async = true
      script.dataset.flowdeskRuntime = 'echarts'
      script.setAttribute('src', assetSource)
      document.head.appendChild(script)
    }
  }).finally(() => {
    pendingRuntime = null
  })

  return pendingRuntime
}

function echartsAssetSource() {
  const version = flowDeskAssetVersion()
  return version
    ? `${ECHARTS_ASSET_PATH}?v=${encodeURIComponent(version)}`
    : ECHARTS_ASSET_PATH
}

function flowDeskAssetVersion() {
  const scripts = Array.from(document.scripts)
  for (let index = scripts.length - 1; index >= 0; index -= 1) {
    const source = scripts[index].getAttribute('src') || ''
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
