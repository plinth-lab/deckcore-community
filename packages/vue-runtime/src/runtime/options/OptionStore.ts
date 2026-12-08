import { OptionDataRuntime } from './OptionDataRuntime'
import { SelectorSessionCache, sharedSelectorSessionCache } from './SelectorSessionCache'
import {
  SelectorNotCacheableError,
  fetchVersionedSelector,
  resolveSelectorSessionSubject
} from '../../services/versionedSelectorOptions'

/** 单次快照选项加载描述，供搜索栏、表格和表单统一复用。 */
export interface OptionStoreSnapshotRequest<T> {
  /** 本次加载在调用方内部的去重/缓存键（如 requestKey 或 api）。 */
  key: string
  /** 订阅槽位唯一标识（同一组件多个控件共享同一来源时用于避免重复订阅）。 */
  subscriptionKey: string
  /** 远程选项接口地址。 */
  api: string
  /** 当前认证主体缓存键（subjectCacheKey）。 */
  subjectCacheKey: string
  /** 是否声明支持跨页 sessionStorage 版本缓存。 */
  sessionCache?: boolean
  /** 跨页缓存来源身份标识，缺省回落到 api。 */
  sourceIdentity?: string
  /** 是否仅刷新缓存不触发当前次 onUpdate（用于后台静默刷新）。 */
  refreshOnly?: boolean
  /** 选项项归一化函数。 */
  normalizeItems: (items: unknown) => T[]
  /** 异步回调生效前的存活守卫（防止卸载/切换主体/切换表单后写入陈旧数据）。 */
  isCurrent: () => boolean
  /** 普通非版本缓存路径的加载实现（通常委派给 OptionDataRuntime）。 */
  loadFallback: () => Promise<T[]>
  /** 当版本缓存后台刷新拿到新数据时触发。 */
  onUpdate?: (items: T[]) => void
  /** 当版本缓存失效或降级时触发。 */
  onInvalidate?: (error: unknown) => void
}

/**
 * FlowDesk 前端统一选项加载门面（OptionStore）。
 *
 * 将原本散落在搜索栏、表格和表单中的“跨页版本缓存（SelectorSessionCache）
 * + 订阅清理 + SelectorNotCacheableError 自动降级到页内 OptionDataRuntime”
 * 三份重复状态机收敛到单一入口，避免各消费者行为漂移。
 */
export class OptionStore {
  readonly runtime: OptionDataRuntime
  readonly ownsRuntime: boolean
  private readonly sessionCache: SelectorSessionCache
  private readonly subscriptions = new Map<string, () => void>()
  private readonly nonCacheableKeys = new Set<string>()

  constructor(options: {
    runtime?: OptionDataRuntime
    sessionCache?: SelectorSessionCache
  } = {}) {
    this.ownsRuntime = !options.runtime
    this.runtime = options.runtime || new OptionDataRuntime()
    this.sessionCache = options.sessionCache || sharedSelectorSessionCache()
  }

  /** 按主体和接口能力统一加载完整选项快照，必要时自动降级到普通页内加载。 */
  async loadSnapshot<T>(request: OptionStoreSnapshotRequest<T>): Promise<T[]> {
    const sessionSubject = request.sessionCache && !this.nonCacheableKeys.has(request.key)
      ? resolveSelectorSessionSubject(request.subjectCacheKey)
      : ''
    if (!sessionSubject) {
      return request.loadFallback()
    }

    const source = request.sourceIdentity || request.api
    if (!this.subscriptions.has(request.subscriptionKey)) {
      this.subscriptions.set(
        request.subscriptionKey,
        this.sessionCache.subscribe<T>(sessionSubject, source, ({ items, error }) => {
          if (!request.isCurrent()) {
            return
          }
          if (items) {
            request.onUpdate?.(items)
            return
          }
          if (error instanceof SelectorNotCacheableError) {
            this.nonCacheableKeys.add(request.key)
          }
          request.onInvalidate?.(error)
        })
      )
    }

    try {
      const items = await this.sessionCache.load<T>(
        sessionSubject,
        source,
        (version) => fetchVersionedSelector(request.api, version, request.normalizeItems)
      )
      if (!request.refreshOnly && request.isCurrent()) {
        request.onUpdate?.(items)
      }
      return items
    } catch (error) {
      if (!(error instanceof SelectorNotCacheableError)) {
        throw error
      }
      this.nonCacheableKeys.add(request.key)
      return request.isCurrent() ? request.loadFallback() : []
    }
  }

  /** 判断指定缓存键是否已被标记为不支持跨页版本缓存。 */
  isNonCacheable(key: string): boolean {
    return this.nonCacheableKeys.has(key)
  }

  /** 只读视图，兼容旧调用方读取非缓存键集合。 */
  get nonCacheable(): Set<string> {
    return this.nonCacheableKeys
  }

  /** 取消当前组件挂载期间建立的全部跨页选项订阅。 */
  clearSubscriptions(): void {
    this.subscriptions.forEach((unsubscribe) => unsubscribe())
    this.subscriptions.clear()
  }

  /** 账号切换时重置主体缓存与订阅，防止跨账号复用旧选项。 */
  resetSubject(previousSubject?: string): void {
    this.clearSubscriptions()
    this.nonCacheableKeys.clear()
    if (this.ownsRuntime && previousSubject) {
      this.runtime.disposeSubject(previousSubject)
    }
  }

  /** 组件卸载时释放所有订阅与自有运行时。 */
  dispose(): void {
    this.clearSubscriptions()
    this.nonCacheableKeys.clear()
    if (this.ownsRuntime) {
      this.runtime.disposeAll()
    }
  }
}
