/**
 * Resilient async component helper with immediate loading feedback and automatic
 * chunk-404 recovery so heavy modals, drawers, and pages never feel unresponsive
 * on click and never crash the parent business tab after a fresh deployment.
 */
import { defineAsyncComponent, defineComponent, h, type AsyncComponentLoader, type Component } from 'vue'

export type AsyncLoadingMode = 'page' | 'inline' | 'overlay'

const CHUNK_ERROR_PATTERN = /Failed to fetch dynamically imported module|Importing a module script failed|ChunkLoadError|Loading chunk [\w-]+ failed|Unable to preload CSS|error loading dynamically imported module/i

/**
 * Returns true when an error represents a stale/missing dynamic JS/CSS chunk fetch.
 */
export function isChunkLoadError(err: unknown): boolean {
  if (!err) {
    return false
  }
  const message = err instanceof Error
    ? `${err.name}: ${err.message}`
    : typeof err === 'string'
      ? err
      : String((err as { message?: unknown })?.message || err)
  return CHUNK_ERROR_PATTERN.test(message)
}

/**
 * Triggers a safe single page reload when stale frontend assets are detected.
 */
export function reloadForUpdatedAssets(): void {
  if (typeof window === 'undefined') {
    return
  }
  try {
    sessionStorage.setItem('__fd_chunk_reload_at', String(Date.now()))
  } catch {
    // Ignore storage quota / privacy mode restrictions.
  }
  window.location.reload()
}

function createLocalizedAsyncLoadingComponent(label: string, mode: AsyncLoadingMode) {
  return defineComponent({
    name: 'FdAsyncChunkLoading',
    setup() {
      return () => {
        const isOverlay = mode === 'overlay'
        const isPage = mode === 'page'
        return h(
          'div',
          {
            role: 'status',
            'aria-live': 'polite',
            class: `fd-async-loading fd-async-loading--${mode}`,
            style: isOverlay
              ? {
                  position: 'fixed',
                  inset: '0',
                  zIndex: '2400',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  background: 'rgba(15, 23, 42, 0.24)',
                  backdropFilter: 'blur(2px)',
                  pointerEvents: 'auto'
                }
              : isPage
                ? {
                    display: 'flex',
                    flexDirection: 'column',
                    alignItems: 'center',
                    justifyContent: 'center',
                    gap: '12px',
                    minHeight: '320px',
                    width: '100%',
                    height: '100%',
                    color: 'var(--fd-text-secondary, #64748b)',
                    fontSize: '13px'
                  }
                : {
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: '8px',
                    padding: '10px 14px',
                    borderRadius: '8px',
                    border: '1px solid var(--fd-border-subtle, #e2e8f0)',
                    background: 'var(--fd-bg-surface, #ffffff)',
                    color: 'var(--fd-text-secondary, #64748b)',
                    fontSize: '12.5px'
                  }
          },
          [
            h(
              'div',
              {
                style: isOverlay
                  ? {
                      display: 'inline-flex',
                      alignItems: 'center',
                      gap: '10px',
                      padding: '12px 18px',
                      borderRadius: '10px',
                      border: '1px solid var(--fd-border-default, #cbd5e1)',
                      background: 'var(--fd-surface-elevated, var(--fd-bg-surface, #ffffff))',
                      color: 'var(--fd-text-primary, #0f172a)',
                      boxShadow: '0 12px 32px rgba(15, 23, 42, 0.18)',
                      fontSize: '13px',
                      fontWeight: '600'
                    }
                  : {
                      display: 'inline-flex',
                      alignItems: 'center',
                      gap: '9px'
                    }
              },
              [
                h('span', {
                  'aria-hidden': 'true',
                  style: {
                    width: '16px',
                    height: '16px',
                    borderRadius: '999px',
                    border: '2px solid color-mix(in srgb, var(--fd-primary, #0f766e) 24%, transparent)',
                    borderTopColor: 'var(--fd-primary, #0f766e)',
                    display: 'inline-block',
                    animation: 'fd-spin 0.72s linear infinite'
                  }
                }),
                h('span', {}, `正在加载「${label}」…`)
              ]
            )
          ]
        )
      }
    }
  })
}

function createLocalizedAsyncErrorComponent(label: string) {
  return defineComponent({
    name: 'FdAsyncChunkFallback',
    setup() {
      return () => h(
        'div',
        {
          role: 'alert',
          class: 'fd-async-fallback',
          style: {
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            flexWrap: 'wrap',
            gap: '10px',
            padding: '12px 14px',
            margin: '8px 0',
            borderRadius: '8px',
            border: '1px solid var(--fd-border-default, #d7dee9)',
            background: 'var(--fd-surface-elevated, var(--fd-bg-surface, #fff))',
            color: 'var(--fd-text-primary, #0f172a)',
            fontSize: '13px'
          }
        },
        [
          h('span', {}, `「${label}」模块资源已更新或加载失败，请刷新页面后重试（当前列表数据未受影响）。`),
          h(
            'button',
            {
              type: 'button',
              style: {
                padding: '4px 12px',
                borderRadius: '6px',
                border: '1px solid var(--fd-primary, #0d9488)',
                background: 'var(--fd-primary, #0d9488)',
                color: '#fff',
                fontSize: '12px',
                cursor: 'pointer'
              },
              onClick: () => reloadForUpdatedAssets()
            },
            '立即刷新页面'
          )
        ]
      )
    }
  })
}

/**
 * Wraps `defineAsyncComponent` with immediate loading feedback (60ms anti-flicker delay),
 * automatic single retry, and localized fallback UI so heavy chunks never feel unresponsive.
 */
export function defineResilientAsyncComponent<T extends Component = Component>(
  loader: AsyncComponentLoader<T>,
  label = '功能模块',
  loadingMode: AsyncLoadingMode = 'inline'
): T {
  return defineAsyncComponent({
    loader,
    delay: 60,
    timeout: 60000,
    loadingComponent: createLocalizedAsyncLoadingComponent(label, loadingMode),
    errorComponent: createLocalizedAsyncErrorComponent(label),
    onError(error, retry, fail, attempts) {
      if (attempts <= 1 && !isChunkLoadError(error)) {
        retry()
        return
      }
      fail()
    }
  })
}
