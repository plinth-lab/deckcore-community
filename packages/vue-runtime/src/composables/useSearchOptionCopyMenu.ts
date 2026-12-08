import { ref, shallowRef } from 'vue'
import type { DeckCoreOptionCopyMenuActions } from '../components/schema/DeckCoreOptionCopyMenu.vue'
import type { FlowDeskFilter, FlowDeskOption } from '../schema/types'
import { flowDeskToast } from '../services/flowDeskAlert'
import { copyOptionToClipboard } from '../services/optionClipboard'

export interface SearchOptionCopyMenuState {
  visible: boolean
  x: number
  y: number
  value: string
  label: string
}

export interface UseSearchOptionCopyMenuOptions {
  onTogglePin: (field: FlowDeskFilter, option: { label: string; value: string }) => void
  copyToClipboard?: (text: string, host: HTMLElement | null) => Promise<boolean>
  onCopied?: () => void
  onCopyFailed?: () => void
}

export function useSearchOptionCopyMenu(options: UseSearchOptionCopyMenuOptions) {
  const optionMenuHost = shallowRef<HTMLElement | null>(null)
  const optionMenuField = shallowRef<FlowDeskFilter | null>(null)
  const optionCopyMenu = ref<SearchOptionCopyMenuState>({
    visible: false,
    x: 0,
    y: 0,
    value: '',
    label: ''
  })

  function handleOptionCopyMenuOutsidePointerDown(event: PointerEvent) {
    // The right-button pointerdown opens the copy menu on the option itself.
    // Do not treat that initiating event as an outside click before contextmenu
    // finishes dispatching.
    if (event.button === 2) {
      return
    }
    const target = event.target as HTMLElement | null
    if (target?.closest('.fd-option-copy-menu')) {
      return
    }
    optionCopyMenu.value.visible = false
    document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
  }

  function closeOptionCopyMenu() {
    optionCopyMenu.value.visible = false
    document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
  }

  function openOptionCopyMenu(event: MouseEvent, option: FlowDeskOption, field?: FlowDeskFilter) {
    optionMenuField.value = field || null
    optionMenuHost.value = (event.target as HTMLElement)?.closest<HTMLElement>('.fd-ui-select-content, .fd-ui-vselect-content, .fd-ui-popover-content') || null
    event.preventDefault()
    event.stopPropagation()
    optionCopyMenu.value = {
      visible: true,
      x: event.clientX,
      y: event.clientY,
      value: String(option.value ?? ''),
      label: String(option.label ?? '')
    }
    document.addEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
  }

  async function copyOptionText(text: string) {
    const copyFn = options.copyToClipboard || copyOptionToClipboard
    const copied = await copyFn(text, optionMenuHost.value)
    if (copied) {
      if (options.onCopied) {
        options.onCopied()
      } else {
        flowDeskToast.success('已复制')
      }
    } else if (options.onCopyFailed) {
      options.onCopyFailed()
    } else {
      flowDeskToast.error('复制失败')
    }
    closeOptionCopyMenu()
  }

  function pinContextOption() {
    if (!optionMenuField.value) return
    options.onTogglePin(optionMenuField.value, {
      label: optionCopyMenu.value.label,
      value: optionCopyMenu.value.value
    })
    closeOptionCopyMenu()
  }

  const optionCopyMenuActions: DeckCoreOptionCopyMenuActions = {
    pin: pinContextOption,
    copy: copyOptionText
  }

  function disposeOptionCopyMenu() {
    document.removeEventListener('pointerdown', handleOptionCopyMenuOutsidePointerDown, true)
  }

  return {
    optionMenuHost,
    optionMenuField,
    optionCopyMenu,
    openOptionCopyMenu,
    handleOptionCopyMenuOutsidePointerDown,
    copyOptionText,
    pinContextOption,
    closeOptionCopyMenu,
    optionCopyMenuActions,
    disposeOptionCopyMenu
  }
}
