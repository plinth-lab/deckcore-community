import type { FlowDeskMenuItem, FlowDeskTabItem } from '../components/layout/types'
import type { FlowDeskRequestOptions } from '../services/http'

export type FlowDeskCustomPageMenu = Readonly<Pick<
  FlowDeskMenuItem,
  'id' | 'name' | 'path' | 'customPageKey'
>>

export type FlowDeskCustomPageTab = Readonly<Pick<
  FlowDeskTabItem,
  'id' | 'name' | 'path' | 'kind' | 'refreshKey'
>>

/** Navigation and lifecycle capabilities supplied to a hand-written custom Vue page. */
export interface FlowDeskCustomPageContext {
  menu?: FlowDeskCustomPageMenu
  tab: FlowDeskCustomPageTab
  filters: Readonly<Record<string, unknown>>
  active: boolean
  requestJson<T>(url: string, options?: FlowDeskRequestOptions): Promise<T>
  refresh(): void
  updateFilters(filters: Record<string, unknown>): void
  openTab(tabId: string): void
}
