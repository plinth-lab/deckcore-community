import { requestJson } from './http'

export interface PermissionGameTreeNode {
  mother_id: string
  mother_name: string
  apps: Array<{ app_id: string; app_name: string }>
}

let cachedTree: PermissionGameTreeNode[] | null = null
let inFlightPromise: Promise<PermissionGameTreeNode[]> | null = null

/**
 * Fetch and cache the active mother/sub-app game tree at module scope so permission
 * edit/detail dialogs share one request and properly surface AUTH_EXPIRED via requestJson.
 */
export async function fetchPermissionGameTree(forceRefresh = false): Promise<PermissionGameTreeNode[]> {
  if (!forceRefresh && cachedTree && cachedTree.length > 0) {
    return cachedTree
  }
  if (!forceRefresh && inFlightPromise) {
    return inFlightPromise
  }
  inFlightPromise = requestJson<{ tree?: PermissionGameTreeNode[] }>('/api/flowdesk/admin/permission/gameTree')
    .then((data) => {
      const list = Array.isArray(data?.tree) ? data.tree : []
      if (list.length > 0) {
        cachedTree = list
      }
      return list
    })
    .finally(() => {
      inFlightPromise = null
    })
  return inFlightPromise
}

export function peekCachedPermissionGameTree(): PermissionGameTreeNode[] {
  return cachedTree || []
}

export function clearPermissionGameTreeCache() {
  cachedTree = null
}
