/** Permission-filtered menu item supplied by the PHP resource registry. */
export interface FlowDeskMenuItem {
  id: string
  /** Stable resource navigation alias on an already permission-filtered AUC leaf. */
  resourceMenuId?: string
  name: string
  icon?: string
  path: string
  schemaApi?: string
  listApi?: string
  contentType?: 'schema' | 'iframe' | 'custom'
  iframeUrl?: string
  customPageKey?: string
  bootstrapSchema?: import('../../schema/types').FlowDeskPageSchema
  children?: FlowDeskMenuItem[]
}

/** Runtime tab state persisted only within the authenticated subject scope. */
export interface FlowDeskTabItem {
  id: string
  name: string
  path: string
  schemaApi?: string
  contentType?: 'schema' | 'iframe' | 'custom'
  iframeUrl?: string
  customPageKey?: string
  bootstrapSchema?: import('../../schema/types').FlowDeskPageSchema
  filters: Record<string, unknown>
  refreshKey: number
  renderKey?: number
  refreshMode?: 'search' | 'schema'
  kind?: 'menu' | 'edit'
}

/** Viewport coordinates for the tab context menu. */
export interface ContextMenuPosition {
  x: number
  y: number
}
