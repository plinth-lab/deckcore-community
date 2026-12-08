import type { FlowDeskLocaleMessages } from './zhCN'

export const enUS: FlowDeskLocaleMessages = {
  common: {
    confirm: 'Confirm',
    cancel: 'Cancel',
    reset: 'Reset',
    clear: 'Clear',
    close: 'Close',
    save: 'Save',
    search: 'Search',
    selectAll: 'Select All',
    reload: 'Reload',
    copy: 'Copy',
    copied: 'Copied',
    loading: 'Loading...',
    empty: 'No data',
    noMatch: 'No matching results',
    placeholderSelect: 'Please select',
    placeholderInput: 'Please enter'
  },
  select: {
    placeholder: 'Please select',
    searchPlaceholder: 'Search options...',
    treeSearchPlaceholder: 'Search nodes...',
    selectAll: 'Select all',
    clear: 'Clear',
    empty: 'No matching options',
    selectedCount: '{count} selected'
  },
  pagination: {
    navLabel: 'Pagination',
    total: '{total} total',
    pageSize: '{size} / page',
    prev: 'Previous page',
    next: 'Next page',
    goto: 'Go to',
    pageUnit: 'page',
    jumpInputLabel: 'Jump to page'
  },
  table: {
    empty: 'No data',
    loading: 'Loading...',
    totalSummary: 'Total',
    actions: 'Actions',
    resetWidth: 'Reset column widths'
  },
  dialog: {
    confirmTitle: 'Notice',
    confirmAction: 'Confirm',
    cancelAction: 'Cancel',
    close: 'Close'
  },
  datePicker: {
    placeholder: 'Select date',
    today: 'Today',
    now: 'Now',
    clear: 'Clear',
    confirm: 'Confirm'
  },
  errorBoundary: {
    title: 'Tab failed to render',
    description: 'This tab encountered a runtime error. Other tabs and the workspace remain unaffected.',
    reload: 'Reload',
    copyDiagnostics: 'Copy diagnostics',
    copiedDiagnostics: 'Diagnostics copied',
    copyFailed: 'Copy failed, please copy manually',
    tabIdLabel: 'Tab ID',
    tabTitleLabel: 'Tab Title',
    timeLabel: 'Occurred At',
    errorLabel: 'Error'
  }
}
