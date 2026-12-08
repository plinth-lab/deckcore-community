/** DeckCore overlay stacking and optional container-aware portal resolution. */
import { computed, inject, onBeforeUnmount, provide, watch, type InjectionKey, type Ref } from 'vue'

export type FdOverlayKind = 'dropdown' | 'contextMenu' | 'popover' | 'tooltip'

export interface FdModalOverlayLayer {
  modalZIndex: Ref<number>
  portalTarget: Ref<HTMLElement | undefined>
}

const FD_MODAL_OVERLAY_LAYER_KEY: InjectionKey<FdModalOverlayLayer> = Symbol('fd-modal-overlay-layer')

const BASE_DROPDOWN_Z = 2100
const BASE_POPOVER_Z = 2200
const BASE_MODAL_Z = 2300
const BASE_TOOLTIP_Z = 2500

const activeModalZIndexes: number[] = []

function registerActiveModalZIndex(z: number) {
  activeModalZIndexes.push(z)
}

function unregisterActiveModalZIndex(z: number) {
  const idx = activeModalZIndexes.indexOf(z)
  if (idx !== -1) {
    activeModalZIndexes.splice(idx, 1)
  }
}

export function getTopModalZIndex(): number {
  if (activeModalZIndexes.length === 0) return 0
  return Math.max(...activeModalZIndexes)
}

/** Allocate and provide a stacked z-index + portal host for overlays rendered inside a modal/drawer. */
export function useProvideFdModalLayer(
  isOpen: () => boolean,
  portalTarget: Ref<HTMLElement | undefined>
) {
  const parent = inject(FD_MODAL_OVERLAY_LAYER_KEY, null)
  const modalZIndex = computed(() => (parent ? parent.modalZIndex.value + 20 : BASE_MODAL_Z))

  let registeredZ: number | null = null

  watch(
    [isOpen, modalZIndex],
    ([open, z]) => {
      if (registeredZ !== null && (!open || registeredZ !== z)) {
        unregisterActiveModalZIndex(registeredZ)
        registeredZ = null
      }
      if (open && registeredZ === null) {
        registerActiveModalZIndex(z)
        registeredZ = z
      }
    },
    { immediate: true }
  )

  onBeforeUnmount(() => {
    if (registeredZ !== null) {
      unregisterActiveModalZIndex(registeredZ)
      registeredZ = null
    }
  })

  provide(FD_MODAL_OVERLAY_LAYER_KEY, {
    modalZIndex,
    portalTarget
  })

  return { modalZIndex }
}

/** Resolve the nearest local theme boundary, preserving body portals for root-only hosts. */
export function resolveOverlayPortalTarget(anchor?: Element | null): HTMLElement | 'body' {
  const boundary = anchor?.closest<HTMLElement>('[data-fd-theme-mode], [data-fd-theme]')
  const doc = anchor?.ownerDocument
  return boundary && boundary !== doc?.documentElement && boundary !== doc?.body ? boundary : 'body'
}

/** Resolve portal target and z-index so popovers/menus inside dialogs sit above the modal & stay inside its focus scope. */
export function useFdOverlayLayer(
  kind: FdOverlayKind,
  explicitTo?: () => string | HTMLElement | undefined,
  themeAnchor?: () => Element | null | undefined
) {
  const parent = inject(FD_MODAL_OVERLAY_LAYER_KEY, null)

  const portalTarget = computed<string | HTMLElement>(() => {
    const custom = explicitTo?.()
    if (custom !== undefined) {
      return custom
    }
    // Modal hosts retain priority so focus trapping and nested overlay stacking remain compatible.
    return parent?.portalTarget.value || resolveOverlayPortalTarget(themeAnchor?.())
  })

  const zIndex = computed<number>(() => {
    const modalZ = parent?.modalZIndex.value ?? 0
    if (kind === 'tooltip') {
      return modalZ > 0 ? Math.max(BASE_TOOLTIP_Z, modalZ + 15) : BASE_TOOLTIP_Z
    }
    if (kind === 'popover') {
      return modalZ > 0 ? modalZ + 12 : BASE_POPOVER_Z
    }
    return modalZ > 0 ? modalZ + 10 : BASE_DROPDOWN_Z
  })

  return { portalTarget, zIndex }
}
