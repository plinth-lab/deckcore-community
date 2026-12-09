/** Search dropdown query, focus, width and incremental scrolling lifecycle. */

import { nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import type { FlowDeskFilter, FlowDeskOption } from '../../schema/types'

import { measureOptionPanelWidth, observeOptionPanelWidth } from '../../services/optionPanelWidth'

import { isMultiValueField, isSharedLookup } from '../../services/searchFormOptionHelpers'

import { FD_SELECT_ALL_VALUE, optionMatchesQuery } from '../../services/selectDisplay'

import { SelectControlRuntime } from '../../runtime/options/SelectControlRuntime'

import type { SearchOptionSourceProps, SearchOptionSource } from './useSearchOptionSource'
import type { SearchSelection } from './useSearchSelection'
import type { Ref } from 'vue'

/** Preserve the search control id and popover class convention for arbitrary schema keys. */
export function safeDomKey(key: string) {
  return key.replace(/[^a-zA-Z0-9_-]/g, '-')
}

/** Keeps option panel DOM listeners and measurements scoped to one mounted search form. */
export function useSearchSelectPanel(
  props: SearchOptionSourceProps,
  source: SearchOptionSource,
  selection: SearchSelection,
  searchPanelRef: Ref<HTMLElement | undefined>,
  blurActiveSearchControl: () => void
) {
  const { loadRemoteOptions, hasNestedOptions, optionSubjectKey } = source
  const { filterOptions, fieldValue, selectedOptionKeys, optionPinningEnabled } = selection
  const openVirtualTreePopovers = ref<Record<string, boolean>>({})
  const selectControlRuntime = new SelectControlRuntime()
  const selectSearchRefs = new Map<string, { focus?: () => void }>()
  const INCREMENTAL_OPTION_INITIAL = 500
  const INCREMENTAL_OPTION_STEP = 500
  const incrementalOptionLimits = reactive<Record<string, number>>({})
  const incrementalOptionScrollBindings = new Map<string, {
    popper: HTMLElement
    handler: (event: Event) => void
  }>()

  const observedOptionWidths = reactive<Record<string, number>>({})
  const optionPanelWidthDisposers = new Map<string, () => void>()
  const optionPanelInitialWidthCache = new Map<string, {
    source: FlowDeskOption[]
    pinnable: boolean
    width: number
  }>()
  const optionPanelViewportWidth = ref(typeof window === 'undefined' ? 1024 : window.innerWidth)

  function optionPanelMaxWidth(field: FlowDeskFilter) {
    const viewportLimit = Math.max(120, optionPanelViewportWidth.value - 24)
    const configured = Number(field.optionPanel?.maxWidth)
    return Number.isFinite(configured) && configured > 0
      ? Math.min(viewportLimit, Math.max(120, configured))
      : viewportLimit
  }

  function virtualTreePopoverWidth(field: FlowDeskFilter) {
    const options = filterOptions(field)
    const pinnable = optionPinningEnabled(field) && !hasNestedOptions(field)
    let cached = optionPanelInitialWidthCache.get(field.key)
    if (!cached || cached.source !== options || cached.pinnable !== pinnable) {
      const measuredOptions = isSharedLookup(field)
        ? options.slice(0, INCREMENTAL_OPTION_INITIAL)
        : options
      cached = { source: options, pinnable, width: measureOptionPanelWidth(measuredOptions, { pinnable }) }
      optionPanelInitialWidthCache.set(field.key, cached)
    }
    return Math.min(
      optionPanelMaxWidth(field),
      Math.max(Number(field.width || 150), cached.width, observedOptionWidths[field.key] || 0)
    )
  }

  /** Observe only mounted option rows; width changes never replace the option source. */
  function attachOptionPanelWidth(field: FlowDeskFilter, popperClass: string) {
    detachOptionPanelWidth(field.key)
    const panel = document.querySelector<HTMLElement>(`.${popperClass.split(' ').pop()}`)
    if (!panel) return
    optionPanelWidthDisposers.set(field.key, observeOptionPanelWidth(panel, (width, viewportWidth) => {
      optionPanelViewportWidth.value = viewportWidth
      observedOptionWidths[field.key] = Math.max(observedOptionWidths[field.key] || 0, width)
    }))
  }

  function detachOptionPanelWidth(fieldKey: string) {
    optionPanelWidthDisposers.get(fieldKey)?.()
    optionPanelWidthDisposers.delete(fieldKey)
  }

  function selectPopperClass(field: FlowDeskFilter) {
    const mode = isMultiValueField(field) ? 'multi' : 'single'
    return `fd-select-options-popper fd-select-options-popper--${mode}`
      + ` fd-select-options-popper--${safeDomKey(field.key)}`
  }

  function virtualTreePopperClass(field: FlowDeskFilter) {
    return `fd-virtual-tree-select-popper fd-virtual-tree-select-popper--${safeDomKey(field.key)}`
  }
  function setVirtualTreePopoverVisible(field: FlowDeskFilter, visible: boolean) {
    openVirtualTreePopovers.value = {
      ...openVirtualTreePopovers.value,
      [field.key]: visible
    }
    if (visible) {
      void nextTick(() => {
        attachOptionPanelWidth(field, virtualTreePopperClass(field))
        focusSelectSearch(field)
      })
    } else {
      setSelectQuery(field, '')
      detachOptionPanelWidth(field.key)
      blurActiveSearchControl()
    }
  }
  function closeVirtualTreePopoverOnOutside(event: PointerEvent) {
    if (!Object.values(openVirtualTreePopovers.value).some(Boolean)) {
      return
    }
    const path = typeof event.composedPath === 'function' ? event.composedPath() : []
    const target = event.target
    if (!(target instanceof Element) && path.length === 0) {
      return
    }
    const insideFlowDeskTree = path.some((entry) => (
      entry instanceof Element
      && entry.matches('.fd-virtual-tree-select__trigger, .fd-virtual-tree-select-popper, .fd-option-copy-menu')
    ))
    if (insideFlowDeskTree || (target instanceof Element && target.closest(
      '.fd-virtual-tree-select__trigger, .fd-virtual-tree-select-popper, .fd-option-copy-menu'
    ))) {
      return
    }
    openVirtualTreePopovers.value = {}
    props.filters.forEach((field) => {
      setSelectQuery(field, '')
      detachOptionPanelWidth(field.key)
    })
    blurActiveSearchControl()
  }

  function selectPopperStyle(field: FlowDeskFilter) {
    const width = virtualTreePopoverWidth(field)
    const triggerEl = searchPanelRef.value?.querySelector<HTMLElement>(
      `[data-fd-search-key="${safeDomKey(field.key)}"] .fd-ui-select-trigger, `
        + `[data-fd-search-key="${safeDomKey(field.key)}"] .fd-ui-vselect`
    )
    const triggerWidth = triggerEl ? Math.ceil(triggerEl.getBoundingClientRect().width) : 0
    const maxWidth = optionPanelMaxWidth(field)
    const effectiveMinWidth = Math.min(maxWidth, Math.max(Number(field.width || 150), width, triggerWidth))
    return {
      minWidth: `${effectiveMinWidth}px`,
      maxWidth: `${maxWidth}px`
    }
  }

  function virtualTreeOptions(field: FlowDeskFilter) {
    return selectControlRuntime.filteredTreeOptions(
      field.key,
      filterOptions(field),
      true,
      selectedOptionKeys(field)
    )
  }

  function selectQuery(field: FlowDeskFilter) {
    return selectControlRuntime.query(field.key)
  }

  function setSelectQuery(field: FlowDeskFilter, value: unknown) {
    if (isSharedLookup(field) && selectControlRuntime.query(field.key) !== String(value || '')) {
      incrementalOptionLimits[field.key] = INCREMENTAL_OPTION_INITIAL
    }
    selectControlRuntime.setQuery(field.key, value)
  }

  function selectSearchRefSetter(fieldKey: string) {
    return (instance: unknown) => {
      if (instance && typeof instance === 'object') {
        selectSearchRefs.set(fieldKey, instance as { focus?: () => void })
      } else {
        selectSearchRefs.delete(fieldKey)
      }
    }
  }

  function focusSelectSearch(field: FlowDeskFilter) {
    void nextTick(() => {
      const focusNativeInput = () => {
        const poppers = document.querySelectorAll<HTMLElement>(
          `.${selectPopperClass(field).split(' ').pop()}, .${virtualTreePopperClass(field).split(' ').pop()}`
        )
        const popper = Array.from(poppers).find((item) => item.getBoundingClientRect().width > 0)
        const nativeInput = popper?.querySelector<HTMLInputElement>('.fd-select-panel__search input')
        if (nativeInput) {
          nativeInput.focus()
          return true
        }
        const input = selectSearchRefs.get(field.key)
        if (input && typeof input.focus === 'function') {
          input.focus()
          return true
        }
        return false
      }
      focusNativeInput()
      window.setTimeout(focusNativeInput, 80)
    })
  }
  function virtualTreeExpandedKeys(field: FlowDeskFilter) {
    return selectControlRuntime.expandedTreeKeys(field.key, field, filterOptions(field))
  }
  function virtualSelectOptions(field: FlowDeskFilter) {
    // Search scans the complete source, but both empty and filtered projections
    // stay bounded; scrolling expands the matching projection on demand.
    const renderLimit = isSharedLookup(field)
      ? incrementalOptionLimits[field.key] || INCREMENTAL_OPTION_INITIAL
      : 0
    return selectControlRuntime.virtualOptions(
      field.key,
      filterOptions(field),
      isMultiValueField(field),
      renderLimit
    )
  }

  function virtualSelectFilterMethod(field: FlowDeskFilter) {
    return selectControlRuntime.filterMethod(field.key)
  }

  function isEmptySelectValue(field: FlowDeskFilter) {
    const value = fieldValue(field.key)
    return value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0)
  }
  function handleSelectVisibleChange(field: FlowDeskFilter, visible: boolean) {
    if (!visible) {
      setSelectQuery(field, '')
      detachOptionPanelWidth(field.key)
      detachIncrementalOptionScroll(field.key)
      blurActiveSearchControl()
      return
    }
    // Shared lookup snapshots can be large; load once on open instead of competing
    // with initial report data, and defer panel width measurement to the next frame
    // so opening the virtual dropdown paints immediately without layout thrashing.
    if (isSharedLookup(field)) {
      loadRemoteOptions(field)
      initializeIncrementalOptionLimit(field)
      void nextTick(() => attachIncrementalOptionScroll(field))
    }
    scheduleSelectDropdownReset(selectPopperClass(field))
    void nextTick(() => {
      focusSelectSearch(field)
      const popperClass = selectPopperClass(field)
      if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
        window.requestAnimationFrame(() => attachOptionPanelWidth(field, popperClass))
      } else {
        attachOptionPanelWidth(field, popperClass)
      }
    })
  }

  /** Initialize the first rendered batch without affecting the full option model. */
  function initializeIncrementalOptionLimit(field: FlowDeskFilter) {
    if (!isSharedLookup(field)) {
      return
    }
    if (!incrementalOptionLimits[field.key]) {
      incrementalOptionLimits[field.key] = INCREMENTAL_OPTION_INITIAL
    }
  }

  function expandIncrementalOptionLimit(field: FlowDeskFilter) {
    if (!isSharedLookup(field)) {
      return false
    }
    const current = incrementalOptionLimits[field.key] || INCREMENTAL_OPTION_INITIAL
    const options = filterOptions(field)
    const projection = selectControlRuntime.virtualOptions(field.key, options, isMultiValueField(field), current)
    // A short filtered page is exhausted. A full page may have further matches;
    // one extra expansion at an exact boundary is harmless and avoids truncation.
    if (projection.length < current) {
      return false
    }
    const total = options.length + (isMultiValueField(field) ? 1 : 0)
    if (current >= total) {
      return false
    }
    incrementalOptionLimits[field.key] = Math.min(total, current + INCREMENTAL_OPTION_STEP)
    return true
  }

  /**
   * Grow the option projection at its boundary while preserving the current viewport.
   * SelectV2 resets scroll after replacing filtered options; restore after its queued
   * reset and notify the virtual list so DOM rows agree with the native offset.
   * Closing/reopening the panel or changing the query cancels a pending restoration.
   */
  function attachIncrementalOptionScroll(field: FlowDeskFilter) {
    const popperClass = selectPopperClass(field).split(' ').pop() || ''
    const popper = document.querySelector<HTMLElement>(`.${popperClass}`)
    if (!popper) {
      return
    }
    detachIncrementalOptionScroll(field.key)
    const handler = (event: Event) => {
      const target = event.target
      if (!(target instanceof HTMLElement)) {
        return
      }
      // Empty and short lists can still emit scroll resets. Expand only when the
      // virtual list is actually scrollable and the user has reached its boundary.
      if (target.scrollHeight <= target.clientHeight + 80) {
        return
      }
      const distance = target.scrollHeight - target.scrollTop - target.clientHeight
      if (distance <= 80) {
        const scrollTop = target.scrollTop
        const query = selectControlRuntime.query(field.key)
        if (!expandIncrementalOptionLimit(field)) {
          return
        }
        void nextTick(() => nextTick(() => {
          if (incrementalOptionScrollBindings.get(field.key) !== binding
            || !target.isConnected
            || selectControlRuntime.query(field.key) !== query) {
            return
          }
          target.scrollTop = scrollTop
          target.dispatchEvent(new Event('scroll'))
        }))
      }
    }
    const binding = { popper, handler }
    popper.addEventListener('scroll', handler, { capture: true, passive: true })
    incrementalOptionScrollBindings.set(field.key, binding)
  }

  function detachIncrementalOptionScroll(fieldKey: string) {
    const binding = incrementalOptionScrollBindings.get(fieldKey)
    if (!binding) {
      return
    }
    binding.popper.removeEventListener('scroll', binding.handler, { capture: true })
    incrementalOptionScrollBindings.delete(fieldKey)
  }
  function scheduleSelectDropdownReset(popperClass: string, delayed = false) {
    const reset = () => {
      const selector = `.${popperClass.split(' ').pop()}`
      document.querySelectorAll<HTMLElement>(selector).forEach((popper) => {
        popper.querySelectorAll<HTMLElement>([
          '[role="listbox"]'
        ].join(',')).forEach((element) => {
          element.scrollTop = 0
          element.dispatchEvent(new Event('scroll'))
        })
      })
    }
    nextTick(reset)
    if (delayed) {
      // The column search input is focused again after 80ms; Element Plus may
      // restore the last selected option during that focus, so reset afterwards.
      window.setTimeout(reset, 120)
    }
  }

  function selectFilterMethod(field: FlowDeskFilter) {
    return (query: string) => {
      const visibleValues = new Set<string>()
      if (isMultiValueField(field)) {
        visibleValues.add(FD_SELECT_ALL_VALUE)
      }
      filterOptions(field).forEach((option) => {
        if (option.children?.length) {
          option.children.forEach((child) => {
            if (optionMatchesQuery(child, query, option.label)) {
              visibleValues.add(String(child.value))
            }
          })
        } else if (optionMatchesQuery(option, query)) {
          visibleValues.add(String(option.value))
        }
      })
      document.querySelectorAll<HTMLElement>(`[data-fd-option-owner="${safeDomKey(field.key)}"]`).forEach((element) => {
        element.hidden = !visibleValues.has(String(element.dataset.fdOptionValue || ''))
      })
    }
  }

  function selectDropdownOptions(field: FlowDeskFilter) {
    const options = filterOptions(field)
    const query = selectQuery(field).trim()
    const filtered = query
      ? options.flatMap((option) => {
        if (!option.children?.length) {
          return optionMatchesQuery(option, query) ? [option] : []
        }
        const children = option.children.filter((child) =>
          optionMatchesQuery(child, query, option.label))
        return children.length ? [{ ...option, children }] : []
      })
      : options
    return isMultiValueField(field) && filtered.length
      ? [{ label: '全选', value: FD_SELECT_ALL_VALUE }, ...filtered]
      : filtered
  }

  function resetPanels() {
    selectControlRuntime.clearTreeOptions()
    props.filters.forEach((field) => detachIncrementalOptionScroll(field.key))
    optionPanelWidthDisposers.forEach((dispose) => dispose())
    optionPanelWidthDisposers.clear()
    optionPanelInitialWidthCache.clear()
    Object.keys(observedOptionWidths).forEach((key) => delete observedOptionWidths[key])
    Object.keys(incrementalOptionLimits).forEach((key) => delete incrementalOptionLimits[key])
  }

  watch(() => optionSubjectKey(), resetPanels)
  onBeforeUnmount(resetPanels)

  return {
    openVirtualTreePopovers, selectControlRuntime, selectSearchRefSetter, focusSelectSearch,
    selectQuery, setSelectQuery, selectPopperClass, selectPopperStyle, virtualTreePopperClass,
    virtualTreePopoverWidth, setVirtualTreePopoverVisible, closeVirtualTreePopoverOnOutside,
    detachOptionPanelWidth, virtualTreeOptions, virtualTreeExpandedKeys, virtualSelectOptions,
    virtualSelectFilterMethod, isEmptySelectValue, handleSelectVisibleChange, selectFilterMethod,
    selectDropdownOptions
  }
}

export type SearchSelectPanel = ReturnType<typeof useSearchSelectPanel>
