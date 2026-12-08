export interface FlowDeskLocaleMessages {
  common: {
    confirm: string
    cancel: string
    reset: string
    clear: string
    close: string
    save: string
    search: string
    selectAll: string
    reload: string
    copy: string
    copied: string
    loading: string
    empty: string
    noMatch: string
    placeholderSelect: string
    placeholderInput: string
  }
  select: {
    placeholder: string
    searchPlaceholder: string
    treeSearchPlaceholder: string
    selectAll: string
    clear: string
    empty: string
    selectedCount: string
  }
  pagination: {
    navLabel: string
    total: string
    pageSize: string
    prev: string
    next: string
    goto: string
    pageUnit: string
    jumpInputLabel: string
  }
  table: {
    empty: string
    loading: string
    totalSummary: string
    actions: string
    resetWidth: string
  }
  dialog: {
    confirmTitle: string
    confirmAction: string
    cancelAction: string
    close: string
  }
  datePicker: {
    placeholder: string
    today: string
    now: string
    clear: string
    confirm: string
  }
  errorBoundary: {
    title: string
    description: string
    reload: string
    copyDiagnostics: string
    copiedDiagnostics: string
    copyFailed: string
    tabIdLabel: string
    tabTitleLabel: string
    timeLabel: string
    errorLabel: string
  }
}

export const zhCN: FlowDeskLocaleMessages = {
  common: {
    confirm: '确认',
    cancel: '取消',
    reset: '重置',
    clear: '清空',
    close: '关闭',
    save: '保存',
    search: '搜索',
    selectAll: '全选',
    reload: '重新加载',
    copy: '复制',
    copied: '已复制',
    loading: '加载中...',
    empty: '暂无数据',
    noMatch: '暂无匹配项',
    placeholderSelect: '请选择',
    placeholderInput: '请输入'
  },
  select: {
    placeholder: '请选择',
    searchPlaceholder: '搜索选项...',
    treeSearchPlaceholder: '搜索节点...',
    selectAll: '全选',
    clear: '清空',
    empty: '暂无匹配项',
    selectedCount: '已选 {count} 项'
  },
  pagination: {
    navLabel: '分页导航',
    total: '共 {total} 条',
    pageSize: '{size}条/页',
    prev: '上一页',
    next: '下一页',
    goto: '前往',
    pageUnit: '页',
    jumpInputLabel: '跳转页码'
  },
  table: {
    empty: '暂无数据',
    loading: '加载中...',
    totalSummary: '合计',
    actions: '操作',
    resetWidth: '重置列宽'
  },
  dialog: {
    confirmTitle: '提示',
    confirmAction: '确定',
    cancelAction: '取消',
    close: '关闭'
  },
  datePicker: {
    placeholder: '选择日期',
    today: '今天',
    now: '此刻',
    clear: '清空',
    confirm: '确定'
  },
  errorBoundary: {
    title: '当前标签页渲染异常',
    description: '该页面发生运行时错误，其余标签页与主工作台不受影响。',
    reload: '重新加载',
    copyDiagnostics: '复制诊断信息',
    copiedDiagnostics: '已复制诊断信息',
    copyFailed: '复制失败，请手动复制',
    tabIdLabel: '标签页 ID',
    tabTitleLabel: '标签页标题',
    timeLabel: '发生时间',
    errorLabel: '错误信息'
  }
}
