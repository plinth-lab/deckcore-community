let scheduled = false

/**
 * 保持自定义页面（含数据导出 / CodeMirror / 富文本 / 研发工具箱等重型 chunk）严格按需加载，
 * 避免冷启动首屏空耗 1MB+ JS 带宽与主线程解析时间。
 */
export function scheduleOptionalRuntimePreload() {
  if (scheduled || typeof window === 'undefined' || typeof document === 'undefined') {
    return
  }
  scheduled = true
}
