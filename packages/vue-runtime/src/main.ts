import { createApp, defineAsyncComponent } from 'vue'
import 'dayjs/locale/zh-cn'
import DeckCoreAdminLayout from './DeckCoreAdminLayout.vue'
import type { FlowDeskPageSchema } from './schema/types'
import { scheduleOptionalRuntimePreload } from './services/optionalRuntimePreload'
import { registerCustomPage, registerCustomPageManifest } from './custom-pages/registry'
import { readFlowDeskBootstrap } from './bootstrap'
import { flowDeskToast, installGlobalToastClickToCopy } from './services/flowDeskAlert'
import { isChunkLoadError, reloadForUpdatedAssets } from './services/resilientAsyncComponent'
import { applyFlowDeskTheme, resolveInitialFlowDeskTheme } from './theme/themeRuntime'
import './theme/tokens.css'
import './theme/tailwind.css'
import './theme/glass.css'
import './theme/deckcoreShell.css'
import './styles/base.css'
import './styles/layui-icons.css'

installGlobalToastClickToCopy()
applyFlowDeskTheme(resolveInitialFlowDeskTheme(readFlowDeskBootstrap().theme))

let staleChunkNotifiedAt = 0

function notifyStaleChunkUpdate() {
  const now = Date.now()
  if (now - staleChunkNotifiedAt < 8000) {
    return
  }
  staleChunkNotifiedAt = now
  // Never force-reload silently: let resilientAsyncComponent isolate local popups and protect unsaved edits.
  flowDeskToast.undo(
    '前端资源已更新，部分模块需刷新后打开',
    () => reloadForUpdatedAssets(),
    { label: '立即刷新', duration: 10000, type: 'warning' }
  )
}

if (typeof window !== 'undefined') {
  window.addEventListener('vite:preloadError', (ev) => {
    ev.preventDefault()
    notifyStaleChunkUpdate()
  })
  window.addEventListener('unhandledrejection', (ev) => {
    if (isChunkLoadError(ev.reason)) {
      ev.preventDefault()
      notifyStaleChunkUpdate()
    }
  })
}

const FlowDeskStandaloneRuntimeHost = defineAsyncComponent(() => import('./standalone/StandaloneRuntimeHost'))
const DeckCoreLoginApp = defineAsyncComponent(() => import('./components/auth/DeckCoreLoginApp.vue'))
const DeckCorePortalApp = defineAsyncComponent(() => import('./components/portal/DeckCorePortalApp.vue'))

registerCustomPage('demo.custom-insight', {
  loader: () => import('./demo/CustomInsightPage.vue')
})

// Additive aliases preserve legacy menu manifests and lazy page entry points.
for (const prefix of ['flowdesk', 'deckcore']) {

  registerCustomPage(`${prefix}.notifications`, {
    loader: () => import('./custom-pages/NotificationCenterPage.vue')
  })

  registerCustomPage(`${prefix}.dev-toolbox`, {
    loader: () => import('./custom-pages/DevToolboxPage.vue')
  })

  registerCustomPage(`${prefix}.theme-workshop`, {
    loader: () => import('./custom-pages/ThemeWorkshopPage.vue')
  })

  registerCustomPage(`${prefix}.permission-mindmap`, {
    loader: () => import('./custom-pages/PermissionMindMapPage.vue')
  })
}

export { registerCustomPage } from './custom-pages/registry'
export type { FlowDeskCustomPageContext } from './custom-pages/types'
export * from './sdk'

/** Host-provided mount target, initial schema and optional runtime registrations. */
export interface FlowDeskBootOptions {
  el?: string | Element
  schema?: FlowDeskPageSchema
  rows?: Array<Record<string, unknown>>
  schemaApi?: string
  listApi?: string
  admin?: boolean
  login?: boolean
  portal?: boolean
}

/** Mount one FlowDesk runtime and return the Vue app so hosts may extend or unmount it. */
export function mount(options: FlowDeskBootOptions = {}) {
  const target = options.el || '#flowdesk-root'
  const bootstrap = readFlowDeskBootstrap()
  applyFlowDeskTheme(resolveInitialFlowDeskTheme(bootstrap.theme))
  if (options.login) {
    const app = createApp(DeckCoreLoginApp)
    installFlowDeskPlugins(app)
    return app.mount(target)
  }
  if (options.portal) {
    const app = createApp(DeckCorePortalApp)
    installFlowDeskPlugins(app)
    return app.mount(target)
  }
  if (options.admin) {
    registerCustomPageManifest(bootstrap.customPages || [])
    const app = createApp(DeckCoreAdminLayout)
    installFlowDeskPlugins(app)
    const mounted = app.mount(target)
    scheduleOptionalRuntimePreload()
    return mounted
  }

  const app = createApp(FlowDeskStandaloneRuntimeHost, {
    schema: options.schema,
    rows: options.rows,
    schemaApi: options.schemaApi,
    listApi: options.listApi
  })
  installFlowDeskPlugins(app)
  const mounted = app.mount(target)
  return mounted
}

export { DeckCoreAdminLayout as DeckCoreAdminLayout }
export function installFlowDeskPlugins(_app: ReturnType<typeof createApp>) {
  // Element Plus removed in Phase 3; FlowDesk UI runs natively on Reka UI + Lucide + Tailwind tokens.
}

declare global {
  interface Window {
    DeckCore?: Window['FlowDesk']
    FlowDesk?: {
      mount: typeof mount
      registerCustomPage: typeof registerCustomPage
    }
  }
}

if (typeof window !== 'undefined') {
  // UMD creates its export object before this module runs; keep that object so SDK exports
  // assigned by the wrapper remain available under both global names.
  const runtime = Object.assign(window.FlowDesk || {}, { mount, registerCustomPage })
  window.FlowDesk = runtime
  window.DeckCore = runtime

  const autoRoot = document.querySelector('#deckcore-root, #flowdesk-root')
  if (autoRoot) {
    mount({
      el: autoRoot,
      schemaApi: autoRoot.getAttribute('data-schema-api') || undefined,
      listApi: autoRoot.getAttribute('data-list-api') || undefined
    })
  }
}
