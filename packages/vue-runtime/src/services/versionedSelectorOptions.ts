import { readFlowDeskBootstrap } from '../bootstrap'
import { requestEnvelope } from './http'
import type { SelectorCacheResponse } from '../runtime/options/SelectorSessionCache'

/**
 * 解析当前登录主体与会话版本组合的跨页选择器缓存键。
 * 任一条件不满足（未登录、主体不匹配、缺少 sessionRevision）返回空串，调用方回退到页内 OptionDataRuntime。
 */
export function resolveSelectorSessionSubject(subjectCacheKey: string): string {
  const user = readFlowDeskBootstrap().user
  if (!user?.subjectCacheKey || !user.sessionRevision || user.subjectCacheKey !== subjectCacheKey) {
    return ''
  }
  return `${user.subjectCacheKey}:${user.sessionRevision}`
}

/** Signals that the caller must use the existing paginated/special-option path. */
export class SelectorNotCacheableError extends Error {
  readonly code = 'OPTION_NOT_CACHEABLE'
  constructor() { super('选项需要按原方式加载') }
}

/**
 * Fetch a first, bounded snapshot for an already-authorized feature endpoint.
 * Missing versions or incomplete pages must fall back to the pagination runtime.
 * The first-request sentinel is nonempty because the query encoder omits empty values.
 */
export async function fetchVersionedSelector<T>(
  api: string, version: string, normalizeItems: (items: unknown) => T[]
): Promise<SelectorCacheResponse<T>> {
  const envelope = await requestEnvelope<{ items?: unknown; hasMore?: boolean; __fd_version?: unknown }>(api, {
    params: {
      __fd_option_version: version || 'initial',
      __fd_option_snapshot: 1
    }
  })
  const content = envelope.content
  if (!content || typeof content.__fd_version !== 'string' || !content.__fd_version) {
    if (envelope.ret === 1) throw new SelectorNotCacheableError()
    throw new Error('选择器版本信息无效')
  }
  if (envelope.ret === 2) return { ret: 2, version: content.__fd_version }
  if (envelope.ret !== 1) throw new Error('选择器响应状态异常')
  if (content.hasMore !== false || !Array.isArray(content.items)) {
    throw new SelectorNotCacheableError()
  }
  return { ret: 1, version: content.__fd_version, items: normalizeItems(content.items) }
}
