import type { OptionDataRuntime, OptionDataSource } from '../runtime/options/OptionDataRuntime'
import { readFlowDeskBootstrap } from '../bootstrap'
import { requestJson } from './http'

/** Complete option payload returned by a FlowDesk endpoint after envelope unwrapping. */
export interface RemoteOptionChunkPayload {
  items?: unknown
  hasMore?: boolean
  nextCursor?: unknown
}

/** Configuration shared by search and form option consumers. */
export interface RemoteOptionSourceConfig<T> {
  api: string
  key?: string
  normalizeItems: (items: unknown) => T[]
}

/**
 * Loads a complete option snapshot with one request while preserving dependency scope.
 * A legacy partial response is rejected rather than cached as complete or followed by
 * further requests. Runtime caching and request deduplication remain shared by callers.
 */
export function createRemoteOptionSource<T>(config: RemoteOptionSourceConfig<T>): OptionDataSource<T> {
  return {
    key: config.key || config.api,
    fetchChunk: async ({ dependencies, signal }) => {
      // Flat shared lookups opt into the complete JSON encoder; other option APIs
      // retain their existing parameter contract.
      const flatLookup = /(?:[?&])flat=1(?:[&#]|$)/.test(config.api)
      const payload = await requestJson<RemoteOptionChunkPayload>(config.api, {
        params: flatLookup ? { ...dependencies, __fd_single_json: 1 } : { ...dependencies },
        signal
      })
      if (payload.hasMore === true) {
        throw new Error('选项接口未返回完整结果（incomplete option response）')
      }
      return {
        items: config.normalizeItems(payload.items || []),
        hasMore: false,
        nextCursor: null
      }
    }
  }
}

/**
 * Share the untouched payload across consumers, then normalize independently: table,
 * search and form preserve different metadata. Session revision is part of the source
 * identity so a new login cannot reuse a previous session's pending request or cache.
 */
export async function loadRemoteOptions<T>(
  runtime: OptionDataRuntime, subject: string, api: string,
  dependencies: Record<string, unknown>, normalizeItems: (items: unknown) => T[]
): Promise<T[]> {
  const user = readFlowDeskBootstrap().user
  const revision = user?.subjectCacheKey === subject ? String(user.sessionRevision || '') : ''
  const source = createRemoteOptionSource<unknown>({
    api, key: JSON.stringify(['raw-options', api, revision]),
    normalizeItems: (items) => [items]
  })
  const result = await runtime.load<unknown>({ subject, source, dependencies })
  return normalizeItems(result.items[0])
}
