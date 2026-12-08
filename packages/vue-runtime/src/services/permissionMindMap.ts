/**
 * Pure layout, RBAC deny-first evaluation, and role-bloat governance engine for
 * DeckCore's interactive Mind-Map Permission Manager.
 *
 * Designed as a zero-DOM framework service so the same tree math, capability resolution,
 * and Jaccard similarity guard power both the Mind-Map canvas and unit tests.
 */

export type MindMapNodeKind = 'root' | 'spoke' | 'group' | 'cluster' | 'menu' | 'leaf'
export type MindMapCapabilityType = 'read' | 'write' | 'export' | 'sensitive'
export type MindMapLeafState = 'none' | 'role' | 'extra_grant' | 'deny'

export interface MindMapLeafInput {
  permKey: string
  capability: MindMapCapabilityType
  label: string
}

export interface MindMapMenuInput {
  menuKey: string
  label: string
  path?: string
  leaves: MindMapLeafInput[]
  children?: MindMapMenuInput[]
}

export interface MindMapGroupInput {
  groupKey: string
  label: string
  menus: MindMapMenuInput[]
}

export interface MindMapSpokeInput {
  nodeKey: string
  nodeName: string
  healthTag?: string
  healthLabel?: string
  groups: MindMapGroupInput[]
}

export interface MindMapRoleTemplate {
  nodeKey: string
  roleKey: string
  roleName: string
  description?: string
  source?: 'spoke_builtin' | 'hub_custom' | string
  permissions: string[]
  userCount?: number
  status?: number
}

export interface MindMapSubjectBinding {
  username: string
  nickname: string
  email?: string
  status?: number
  bindings: Array<{
    nodeKey: string
    roles: string[]
    extraGrants: string[]
    extraDenies: string[]
    expiresAt?: string
  }>
}

export interface MindMapTopology {
  title?: string
  spokes: MindMapSpokeInput[]
  roleTemplates: MindMapRoleTemplate[]
  subjects: MindMapSubjectBinding[]
}

export interface MindMapEffectiveContext {
  rolePermissionsByNode: Record<string, Set<string>>
  extraGrantsByNode: Record<string, Set<string>>
  extraDeniesByNode: Record<string, Set<string>>
}

export interface MindMapInlineLeaf {
  id: string
  permKey: string
  capability: MindMapCapabilityType
  label: string
  state: MindMapLeafState
  matched: boolean
}

export interface MindMapClusterItem {
  id: string
  nodeKey: string
  groupKey: string
  menuKey: string
  label: string
  sublabel?: string
  grantedCount: number
  deniedCount: number
  totalLeafCount: number
  lit: boolean
  allGranted: boolean
  hasDeny: boolean
  matched: boolean
  hasChildren: boolean
  childCollapsed: boolean
  childCount: number
  inlineLeaves: MindMapInlineLeaf[]
}

export interface MindMapLayoutNode {
  id: string
  parentId: string | null
  kind: MindMapNodeKind
  nodeKey: string
  label: string
  sublabel?: string
  permKey?: string
  capability?: MindMapCapabilityType
  inlineLeaves?: MindMapInlineLeaf[]
  clusterItems?: MindMapClusterItem[]
  clusterCols?: number
  clusterCellWidth?: number
  clusterHasHeader?: boolean
  x: number
  y: number
  width: number
  height: number
  depth: number
  collapsed: boolean
  childCount: number
  hiddenChildCount: number
  leafState: MindMapLeafState
  grantedCount: number
  deniedCount: number
  totalLeafCount: number
  lit: boolean
  allGranted: boolean
  hasDeny: boolean
  matched: boolean
}

export interface MindMapLayoutEdge {
  id: string
  sourceId: string
  targetId: string
  path: string
  lit: boolean
  denied: boolean
  extraGrant: boolean
}

export interface MindMapLayoutResult {
  nodes: MindMapLayoutNode[]
  edges: MindMapLayoutEdge[]
  bounds: { width: number; height: number }
  matchedIds: string[]
  totalLeafCount: number
  grantedLeafCount: number
  deniedLeafCount: number
}

export interface RoleSimilarityMatch {
  nodeKey: string
  roleKey: string
  roleName: string
  similarity: number
  sharedCount: number
  unionCount: number
}

interface InternalTreeNode {
  id: string
  parentId: string | null
  kind: MindMapNodeKind
  nodeKey: string
  label: string
  sublabel?: string
  permKey?: string
  capability?: MindMapCapabilityType
  depth: number
  children: InternalTreeNode[]
  customWidth?: number
  customHeight?: number
  clusterItems?: MindMapClusterItem[]
  clusterCols?: number
  clusterCellWidth?: number
  clusterHasHeader?: boolean
  anchorItemIndex?: number
  leafState: MindMapLeafState
  grantedCount: number
  deniedCount: number
  totalLeafCount: number
  lit: boolean
  allGranted: boolean
  hasDeny: boolean
  matched: boolean
  descendantMatched: boolean
}

const NODE_WIDTH_BY_KIND: Record<MindMapNodeKind, number> = {
  root: 168,
  spoke: 204,
  group: 172,
  cluster: 772,
  menu: 196,
  leaf: 112
}

const COMPACT_NODE_WIDTH_BY_KIND: Record<MindMapNodeKind, number> = {
  root: 138,
  spoke: 174,
  group: 148,
  cluster: 772,
  menu: 332,
  leaf: 112
}

const NODE_HEIGHT_BY_KIND: Record<MindMapNodeKind, number> = {
  root: 48,
  spoke: 46,
  group: 38,
  cluster: 48,
  menu: 38,
  leaf: 32
}

const COMPACT_NODE_HEIGHT_BY_KIND: Record<MindMapNodeKind, number> = {
  root: 40,
  spoke: 36,
  group: 32,
  cluster: 46,
  menu: 32,
  leaf: 28
}

const LEVEL_GAP_X = 64
const COMPACT_LEVEL_GAP_X = 40
const SIBLING_GAP_Y = 12
const COMPACT_SIBLING_GAP_Y = 8
const GROUP_GAP_Y = 20
const COMPACT_GROUP_GAP_Y = 14
const CANVAS_PAD_X = 40
const CANVAS_PAD_Y = 36

// Multi-column wrapped cluster container dimensions (XMind 大格子)
const CLUSTER_CELL_W = 246
const CLUSTER_CELL_H = 32
const CLUSTER_GAP_X = 6
const CLUSTER_GAP_Y = 6
const CLUSTER_PAD_X = 8
const CLUSTER_PAD_Y = 8
const CLUSTER_HEADER_H = 22

/** Estimate rendered pixel width for CJK + Latin labels so node boxes display full names without ellipsis. */
export function estimateLabelWidthPx(label: string, fontSize = 12): number {
  let width = 0
  for (const ch of String(label || '')) {
    const code = ch.codePointAt(0) || 0
    if (code > 0x2e7f) {
      width += fontSize * 1.06
    } else if (code >= 65 && code <= 90) {
      width += fontSize * 0.7
    } else {
      width += fontSize * 0.6
    }
  }
  return Math.ceil(width)
}

/** Normalize legacy `menu:foo` keys alongside structured `menu:foo:read` / `menu:foo:write` keys. */
export function permissionSetMatches(permSet: Set<string> | undefined, permKey: string): boolean {
  if (!permSet || permSet.size === 0 || !permKey) {
    return false
  }
  if (permSet.has('*') || permSet.has(permKey)) {
    return true
  }
  // Legacy shorthand `menu:<key>` implies both read & write access on that menu.
  const parts = permKey.split(':')
  if (parts.length >= 3 && (parts[2] === 'read' || parts[2] === 'write')) {
    const baseMenuKey = `${parts[0]}:${parts[1]}`
    if (permSet.has(baseMenuKey) || permSet.has(`${baseMenuKey}:*`)) {
      return true
    }
  }
  return false
}

/** Resolve deny-first effective leaf state: deny > extra_grant > role > none. */
export function resolveLeafState(
  nodeKey: string,
  permKey: string,
  context: MindMapEffectiveContext
): MindMapLeafState {
  const globalDenies = context.extraDeniesByNode['*']
  const nodeDenies = context.extraDeniesByNode[nodeKey]
  if (permissionSetMatches(globalDenies, permKey) || permissionSetMatches(nodeDenies, permKey)) {
    return 'deny'
  }
  const globalGrants = context.extraGrantsByNode['*']
  const nodeGrants = context.extraGrantsByNode[nodeKey]
  if (permissionSetMatches(globalGrants, permKey) || permissionSetMatches(nodeGrants, permKey)) {
    return 'extra_grant'
  }
  const globalRoles = context.rolePermissionsByNode['*']
  const nodeRoles = context.rolePermissionsByNode[nodeKey]
  if (permissionSetMatches(globalRoles, permKey) || permissionSetMatches(nodeRoles, permKey)) {
    return 'role'
  }
  return 'none'
}

/** Expand a role's declared permissions into concrete leaf keys for accurate similarity scoring. */
export function expandPermissionsToLeafKeys(
  nodeKey: string,
  declaredPermissions: string[],
  topology: MindMapTopology
): Set<string> {
  const result = new Set<string>()
  const permSet = new Set(declaredPermissions.map((item) => String(item || '').trim()).filter(Boolean))
  if (permSet.size === 0) {
    return result
  }
  function walkMenu(spokeKey: string, menu: MindMapMenuInput) {
    for (const leaf of menu.leaves) {
      if (permissionSetMatches(permSet, leaf.permKey)) {
        result.add(`${spokeKey}::${leaf.permKey}`)
      }
    }
    for (const child of menu.children || []) {
      walkMenu(spokeKey, child)
    }
  }
  for (const spoke of topology.spokes) {
    if (nodeKey !== '*' && spoke.nodeKey !== nodeKey) {
      continue
    }
    for (const group of spoke.groups) {
      for (const menu of group.menus) {
        walkMenu(spoke.nodeKey, menu)
      }
    }
  }
  return result
}

/**
 * Compute Jaccard similarity against existing sibling roles to warn admins before
 * creating near-duplicate roles that cause role bloat.
 */
export function findSimilarRoles(
  nodeKey: string,
  candidatePermissions: string[],
  topology: MindMapTopology,
  options: { excludeRoleKey?: string; threshold?: number } = {}
): RoleSimilarityMatch[] {
  const threshold = options.threshold ?? 0.85
  const candidateLeaves = expandPermissionsToLeafKeys(nodeKey, candidatePermissions, topology)
  if (candidateLeaves.size === 0) {
    return []
  }
  const matches: RoleSimilarityMatch[] = []
  for (const role of topology.roleTemplates) {
    if (role.nodeKey !== nodeKey) {
      continue
    }
    if (options.excludeRoleKey && role.roleKey === options.excludeRoleKey) {
      continue
    }
    const existingLeaves = expandPermissionsToLeafKeys(nodeKey, role.permissions, topology)
    if (existingLeaves.size === 0) {
      continue
    }
    let shared = 0
    for (const key of candidateLeaves) {
      if (existingLeaves.has(key)) {
        shared += 1
      }
    }
    const union = candidateLeaves.size + existingLeaves.size - shared
    const similarity = union > 0 ? shared / union : 0
    if (similarity >= threshold) {
      matches.push({
        nodeKey: role.nodeKey,
        roleKey: role.roleKey,
        roleName: role.roleName,
        similarity: Number(similarity.toFixed(4)),
        sharedCount: shared,
        unionCount: union
      })
    }
  }
  return matches.sort((a, b) => b.similarity - a.similarity)
}

/** Collect all leaf permission keys under any Mind-Map node ID (root / spoke / group / cluster / menu / leaf). */
export function collectLeafPermissionsForNode(
  topology: MindMapTopology,
  targetId: string
): Array<{ nodeKey: string; permKey: string }> {
  const collected: Array<{ nodeKey: string; permKey: string }> = []
  function walkMenu(spokeKey: string, menu: MindMapMenuInput, inheritedMatch: boolean) {
    const menuId = `menu:${spokeKey}:${menu.menuKey}`
    const menuClusterId = `cluster:${menuId}`
    const selfMatched = inheritedMatch || targetId === menuId || targetId === menuClusterId
    for (const leaf of menu.leaves) {
      const leafId = `leaf:${spokeKey}:${leaf.permKey}`
      if (selfMatched || targetId === leafId) {
        collected.push({ nodeKey: spokeKey, permKey: leaf.permKey })
      }
    }
    for (const child of menu.children || []) {
      walkMenu(spokeKey, child, selfMatched)
    }
  }
  for (const spoke of topology.spokes) {
    const spokeId = `spoke:${spoke.nodeKey}`
    const spokeMatch = targetId === 'root' || targetId === spokeId
    for (const group of spoke.groups) {
      const groupId = `group:${spoke.nodeKey}:${group.groupKey}`
      const groupClusterId = `cluster:${groupId}`
      const groupMatch = spokeMatch || targetId === groupId || targetId === groupClusterId
      for (const menu of group.menus) {
        walkMenu(spoke.nodeKey, menu, groupMatch)
      }
    }
  }
  return collected
}

/** Build the default collapsed IDs (collapsed at menu level so spoke -> group -> menu stays readable). */
export function buildDefaultCollapsedIds(topology: MindMapTopology, collapseDepth: 'groups' | 'menus' | 'none' = 'none'): Set<string> {
  const collapsed = new Set<string>()
  if (collapseDepth === 'none') {
    return collapsed
  }
  for (const spoke of topology.spokes) {
    for (const group of spoke.groups) {
      if (collapseDepth === 'groups') {
        collapsed.add(`group:${spoke.nodeKey}:${group.groupKey}`)
      }
      if (collapseDepth === 'menus') {
        for (const menu of group.menus) {
          collapsed.add(`menu:${spoke.nodeKey}:${menu.menuKey}`)
        }
      }
    }
  }
  return collapsed
}

/**
 * Compute left-to-right mind-map node coordinates and smooth cubic Bezier edges.
 * Supports node collapsing, "only show granted" filtering, and search highlighting.
 */
export function computeMindMapLayout(
  topology: MindMapTopology,
  context: MindMapEffectiveContext,
  options: {
    collapsedIds?: Set<string>
    onlyLit?: boolean
    searchQuery?: string
    focusNodeKey?: string
    inlineLeaves?: boolean
    clusterMenus?: boolean
    clusterMaxCols?: number
    menuOrderByGroup?: Record<string, string[]>
  } = {}
): MindMapLayoutResult {
  const collapsedIds = options.collapsedIds ?? new Set<string>()
  const onlyLit = options.onlyLit === true
  const needle = String(options.searchQuery || '').trim().toLowerCase()
  const focusNodeKey = String(options.focusNodeKey || '').trim()
  const clusterMenus = options.clusterMenus === true
  const inlineLeaves = clusterMenus || options.inlineLeaves === true
  const baseMaxCols = Math.max(1, options.clusterMaxCols ?? 3)
  const menuOrderByGroup = options.menuOrderByGroup || {}
  const widthMap = inlineLeaves ? COMPACT_NODE_WIDTH_BY_KIND : NODE_WIDTH_BY_KIND
  const heightMap = inlineLeaves ? COMPACT_NODE_HEIGHT_BY_KIND : NODE_HEIGHT_BY_KIND
  const levelGapX = inlineLeaves ? COMPACT_LEVEL_GAP_X : LEVEL_GAP_X
  const siblingGapY = inlineLeaves ? COMPACT_SIBLING_GAP_Y : SIBLING_GAP_Y
  const groupGapY = inlineLeaves ? COMPACT_GROUP_GAP_Y : GROUP_GAP_Y

  function applyCustomMenuOrder(ownerKey: string, menus: MindMapMenuInput[]): MindMapMenuInput[] {
    const customOrder = menuOrderByGroup[ownerKey]
    if (!Array.isArray(customOrder) || customOrder.length === 0) {
      return menus
    }
    const orderIndex = new Map<string, number>()
    customOrder.forEach((key, idx) => orderIndex.set(key, idx))
    return [...menus].sort((a, b) => {
      const ia = orderIndex.has(a.menuKey) ? (orderIndex.get(a.menuKey) as number) : Number.MAX_SAFE_INTEGER
      const ib = orderIndex.has(b.menuKey) ? (orderIndex.get(b.menuKey) as number) : Number.MAX_SAFE_INTEGER
      return ia - ib
    })
  }

  function buildMenuTreeNode(
    spokeKey: string,
    menu: MindMapMenuInput,
    parentId: string,
    depth: number
  ): InternalTreeNode {
    const menuId = `menu:${spokeKey}:${menu.menuKey}`
    const menuNode: InternalTreeNode = {
      id: menuId,
      parentId,
      kind: 'menu',
      nodeKey: spokeKey,
      label: menu.label,
      sublabel: menu.menuKey,
      depth,
      children: [],
      leafState: 'none',
      grantedCount: 0,
      deniedCount: 0,
      totalLeafCount: 0,
      lit: false,
      allGranted: false,
      hasDeny: false,
      matched: Boolean(needle && (`${menu.label} ${menu.menuKey} ${menu.path || ''}`).toLowerCase().includes(needle)),
      descendantMatched: false
    }

    for (const leaf of menu.leaves) {
      const leafState = resolveLeafState(spokeKey, leaf.permKey, context)
      const granted = leafState === 'role' || leafState === 'extra_grant'
      const denied = leafState === 'deny'
      menuNode.children.push({
        id: `leaf:${spokeKey}:${leaf.permKey}`,
        parentId: menuId,
        kind: 'leaf',
        nodeKey: spokeKey,
        label: leaf.label,
        permKey: leaf.permKey,
        capability: leaf.capability,
        depth: depth + 1,
        children: [],
        leafState,
        grantedCount: granted ? 1 : 0,
        deniedCount: denied ? 1 : 0,
        totalLeafCount: 1,
        lit: granted,
        allGranted: granted,
        hasDeny: denied,
        matched: Boolean(needle && (`${leaf.label} ${leaf.permKey}`).toLowerCase().includes(needle)),
        descendantMatched: false
      })
    }

    for (const subMenu of applyCustomMenuOrder(menuId, menu.children || [])) {
      menuNode.children.push(buildMenuTreeNode(spokeKey, subMenu, menuId, depth + 1))
    }

    return menuNode
  }

  const root: InternalTreeNode = {
    id: 'root',
    parentId: null,
    kind: 'root',
    nodeKey: '*',
    label: topology.title || '全网权限拓扑',
    sublabel: `${topology.spokes.length} 个后台节点`,
    depth: 0,
    children: [],
    leafState: 'none',
    grantedCount: 0,
    deniedCount: 0,
    totalLeafCount: 0,
    lit: false,
    allGranted: false,
    hasDeny: false,
    matched: false,
    descendantMatched: false
  }

  for (const spoke of topology.spokes) {
    if (focusNodeKey && spoke.nodeKey !== focusNodeKey) {
      continue
    }
    const spokeId = `spoke:${spoke.nodeKey}`
    const spokeNode: InternalTreeNode = {
      id: spokeId,
      parentId: root.id,
      kind: 'spoke',
      nodeKey: spoke.nodeKey,
      label: spoke.nodeName,
      sublabel: spoke.nodeKey,
      depth: 1,
      children: [],
      leafState: 'none',
      grantedCount: 0,
      deniedCount: 0,
      totalLeafCount: 0,
      lit: false,
      allGranted: false,
      hasDeny: false,
      matched: Boolean(needle && (`${spoke.nodeName} ${spoke.nodeKey}`).toLowerCase().includes(needle)),
      descendantMatched: false
    }

    for (const group of spoke.groups) {
      const groupId = `group:${spoke.nodeKey}:${group.groupKey}`
      const groupNode: InternalTreeNode = {
        id: groupId,
        parentId: spokeId,
        kind: 'group',
        nodeKey: spoke.nodeKey,
        label: group.label,
        depth: 2,
        children: [],
        leafState: 'none',
        grantedCount: 0,
        deniedCount: 0,
        totalLeafCount: 0,
        lit: false,
        allGranted: false,
        hasDeny: false,
        matched: Boolean(needle && (`${group.label} ${group.groupKey}`).toLowerCase().includes(needle)),
        descendantMatched: false
      }

      for (const menu of applyCustomMenuOrder(groupId, group.menus)) {
        groupNode.children.push(buildMenuTreeNode(spoke.nodeKey, menu, groupId, 3))
      }
      spokeNode.children.push(groupNode)
    }
    root.children.push(spokeNode)
  }

  // Bottom-up aggregation of permission counts and search match flags.
  function aggregate(node: InternalTreeNode) {
    if (node.kind === 'leaf') {
      return
    }
    let granted = 0
    let denied = 0
    let total = 0
    let childMatch = false
    for (const child of node.children) {
      aggregate(child)
      granted += child.grantedCount
      denied += child.deniedCount
      total += child.totalLeafCount
      if (child.matched || child.descendantMatched) {
        childMatch = true
      }
    }
    node.grantedCount = granted
    node.deniedCount = denied
    node.totalLeafCount = total
    node.lit = granted > 0
    node.hasDeny = denied > 0
    node.allGranted = total > 0 && granted === total && denied === 0
    node.descendantMatched = childMatch
  }
  aggregate(root)

  // Pack sibling menus into wrapped multi-column cluster boxes (XMind 大格子) with recursive 3rd-level clusters.
  function buildClusterNode(
    spokeKey: string,
    ownerId: string,
    ownerLabel: string,
    menuNodes: InternalTreeNode[],
    depth: number,
    hasHeader: boolean,
    anchorItemIndex?: number
  ): InternalTreeNode | null {
    const visibleMenus = onlyLit
      ? menuNodes.filter((m) => m.lit || m.hasDeny || (needle && (m.matched || m.descendantMatched)))
      : menuNodes
    if (visibleMenus.length === 0) {
      return null
    }
    const effectiveMaxCols = visibleMenus.length >= 10 ? Math.max(baseMaxCols, 4) : baseMaxCols
    const cols = Math.max(1, Math.min(effectiveMaxCols, visibleMenus.length))
    const rows = Math.ceil(visibleMenus.length / cols)
    // Fit every menu's full Chinese/English name cleanly without ellipsis truncation.
    const maxLabelPx = visibleMenus.reduce((max, m) => Math.max(max, estimateLabelWidthPx(m.label, 12)), 88)
    const maxCapCount = visibleMenus.reduce((max, m) => Math.max(max, m.children.filter((c) => c.kind === 'leaf').length), 4)
    const anySubMenu = visibleMenus.some((m) => m.children.some((c) => c.kind === 'menu'))
    const minHeaderW = hasHeader ? estimateLabelWidthPx(ownerLabel, 11.5) + 84 : 0
    const cellWidth = Math.max(CLUSTER_CELL_W, maxLabelPx + maxCapCount * 24 + (anySubMenu ? 54 : 34))
    const width = Math.max(minHeaderW, CLUSTER_PAD_X * 2 + cols * cellWidth + (cols - 1) * CLUSTER_GAP_X)
    const headerH = hasHeader ? CLUSTER_HEADER_H : 0
    const height = headerH + CLUSTER_PAD_Y * 2 + rows * CLUSTER_CELL_H + (rows - 1) * CLUSTER_GAP_Y

    const clusterId = `cluster:${ownerId}`
    const clusterItems: MindMapClusterItem[] = []
    const childClusters: InternalTreeNode[] = []
    let granted = 0
    let denied = 0
    let total = 0
    let anyMatch = false

    visibleMenus.forEach((menuNode, idx) => {
      const leafKids = menuNode.children.filter((c) => c.kind === 'leaf')
      const subMenuKids = menuNode.children.filter((c) => c.kind === 'menu')
      const subMatched = subMenuKids.some((c) => c.matched || c.descendantMatched)
      const subCollapsed = subMenuKids.length > 0 && collapsedIds.has(menuNode.id) && !(needle && subMatched)
      const leafMatched = leafKids.some((l) => l.matched)
      const itemMatched = menuNode.matched || leafMatched
      if (itemMatched || subMatched) {
        anyMatch = true
      }
      granted += menuNode.grantedCount
      denied += menuNode.deniedCount
      total += menuNode.totalLeafCount

      clusterItems.push({
        id: menuNode.id,
        nodeKey: spokeKey,
        groupKey: ownerId,
        menuKey: menuNode.sublabel || menuNode.id,
        label: menuNode.label,
        sublabel: menuNode.sublabel,
        grantedCount: menuNode.grantedCount,
        deniedCount: menuNode.deniedCount,
        totalLeafCount: menuNode.totalLeafCount,
        lit: menuNode.lit,
        allGranted: menuNode.allGranted,
        hasDeny: menuNode.hasDeny,
        matched: itemMatched,
        hasChildren: subMenuKids.length > 0,
        childCollapsed: subCollapsed,
        childCount: subMenuKids.length,
        inlineLeaves: leafKids.map((leaf) => ({
          id: leaf.id,
          permKey: leaf.permKey || '',
          capability: leaf.capability || 'read',
          label: leaf.label,
          state: leaf.leafState,
          matched: leaf.matched
        }))
      })

      if (subMenuKids.length > 0 && !subCollapsed) {
        const childCluster = buildClusterNode(
          spokeKey,
          menuNode.id,
          menuNode.label,
          subMenuKids,
          depth + 1,
          true,
          idx
        )
        if (childCluster) {
          childClusters.push(childCluster)
        }
      }
    })

    return {
      id: clusterId,
      parentId: ownerId,
      kind: 'cluster',
      nodeKey: spokeKey,
      label: ownerLabel,
      depth,
      children: childClusters,
      customWidth: width,
      customHeight: height,
      clusterItems,
      clusterCols: cols,
      clusterCellWidth: cellWidth,
      clusterHasHeader: hasHeader,
      anchorItemIndex,
      leafState: 'none',
      grantedCount: granted,
      deniedCount: denied,
      totalLeafCount: total,
      lit: granted > 0,
      allGranted: total > 0 && granted === total && denied === 0,
      hasDeny: denied > 0,
      matched: anyMatch,
      descendantMatched: anyMatch || childClusters.some((c) => c.matched || c.descendantMatched)
    }
  }

  // Record original menu count per group and compute full-name column widths so nothing truncates with "...".
  const groupMenuCountMap = new Map<string, number>()
  if (clusterMenus) {
    root.customWidth = Math.max(156, estimateLabelWidthPx(root.label, 13) + 92)
    let maxSpokeW = 168
    let maxGroupW = 136
    for (const spokeNode of root.children) {
      maxSpokeW = Math.max(maxSpokeW, estimateLabelWidthPx(spokeNode.label, 12.5) + 90)
      for (const groupNode of spokeNode.children) {
        maxGroupW = Math.max(maxGroupW, estimateLabelWidthPx(groupNode.label, 12) + 74)
      }
    }
    for (const spokeNode of root.children) {
      spokeNode.customWidth = maxSpokeW
      for (const groupNode of spokeNode.children) {
        groupNode.customWidth = maxGroupW
        groupMenuCountMap.set(groupNode.id, groupNode.children.length)
        const clusterNode = buildClusterNode(
          spokeNode.nodeKey,
          groupNode.id,
          groupNode.label,
          groupNode.children,
          3,
          false
        )
        groupNode.children = clusterNode ? [clusterNode] : []
      }
    }
  }

  function nodeWidth(node: InternalTreeNode): number {
    return node.customWidth ?? widthMap[node.kind]
  }

  function nodeHeight(node: InternalTreeNode): number {
    return node.customHeight ?? heightMap[node.kind]
  }

  function visibleChildren(node: InternalTreeNode): InternalTreeNode[] {
    if (node.children.length === 0) {
      return []
    }
    if (inlineLeaves && node.kind === 'menu') {
      return node.children.filter((c) => c.kind === 'menu')
    }
    const isCollapsed = collapsedIds.has(node.id) && !(needle && node.descendantMatched)
    if (isCollapsed) {
      return []
    }
    if (!onlyLit) {
      return node.children
    }
    return node.children.filter((child) => child.lit || child.hasDeny || (needle && (child.matched || child.descendantMatched)))
  }

  const subtreeHeights = new Map<string, number>()
  function measureHeight(node: InternalTreeNode): number {
    const kids = visibleChildren(node)
    const selfH = nodeHeight(node)
    if (kids.length === 0) {
      subtreeHeights.set(node.id, selfH)
      return selfH
    }
    const gap = node.kind === 'root' ? groupGapY + 4 : (node.kind === 'spoke' ? groupGapY : siblingGapY)
    let sum = 0
    kids.forEach((child, idx) => {
      sum += measureHeight(child) + (idx > 0 ? gap : 0)
    })
    const height = Math.max(selfH, sum)
    subtreeHeights.set(node.id, height)
    return height
  }
  const totalHeight = measureHeight(root)

  const layoutNodes: MindMapLayoutNode[] = []
  const layoutEdges: MindMapLayoutEdge[] = []
  const matchedIds: string[] = []
  let maxRight = CANVAS_PAD_X + widthMap.root

  function place(node: InternalTreeNode, x: number, topY: number) {
    const subH = subtreeHeights.get(node.id) || nodeHeight(node)
    const w = nodeWidth(node)
    const h = nodeHeight(node)
    const y = topY + (subH - h) / 2
    maxRight = Math.max(maxRight, x + w)

    const kids = visibleChildren(node)
    const effectiveChildCount = node.kind === 'group' && clusterMenus
      ? (groupMenuCountMap.get(node.id) ?? node.children.length)
      : (inlineLeaves && node.kind === 'menu'
          ? node.children.filter((c) => c.kind === 'menu').length
          : node.children.length)
    const isCollapsed = effectiveChildCount > 0 && collapsedIds.has(node.id) && !(needle && node.descendantMatched)
    const nodeMatched = node.matched || Boolean(inlineLeaves && node.kind === 'menu' && node.descendantMatched)
    if (nodeMatched) {
      matchedIds.push(node.id)
    }

    const embeddedLeaves: MindMapInlineLeaf[] | undefined = inlineLeaves && node.kind === 'menu'
      ? node.children
          .filter((c) => c.kind === 'leaf')
          .map((leaf) => ({
            id: leaf.id,
            permKey: leaf.permKey || '',
            capability: leaf.capability || 'read',
            label: leaf.label,
            state: leaf.leafState,
            matched: leaf.matched
          }))
      : undefined

    const laidOut: MindMapLayoutNode = {
      id: node.id,
      parentId: node.parentId,
      kind: node.kind,
      nodeKey: node.nodeKey,
      label: node.label,
      sublabel: node.sublabel,
      permKey: node.permKey,
      capability: node.capability,
      inlineLeaves: embeddedLeaves,
      clusterItems: node.clusterItems,
      clusterCols: node.clusterCols,
      clusterCellWidth: node.clusterCellWidth,
      clusterHasHeader: node.clusterHasHeader,
      x,
      y,
      width: w,
      height: h,
      depth: node.depth,
      collapsed: isCollapsed,
      childCount: node.kind === 'cluster' ? 0 : effectiveChildCount,
      hiddenChildCount: isCollapsed ? effectiveChildCount : Math.max(0, effectiveChildCount - kids.length),
      leafState: node.leafState,
      grantedCount: node.grantedCount,
      deniedCount: node.deniedCount,
      totalLeafCount: node.totalLeafCount,
      lit: node.lit,
      allGranted: node.allGranted,
      hasDeny: node.hasDeny,
      matched: nodeMatched
    }
    layoutNodes.push(laidOut)

    if (kids.length === 0) {
      return
    }
    const gap = node.kind === 'root' ? groupGapY + 4 : (node.kind === 'spoke' ? groupGapY : siblingGapY)
    let cursorY = topY
    const totalKidsH = kids.reduce((acc, child, idx) => acc + (subtreeHeights.get(child.id) || 0) + (idx > 0 ? gap : 0), 0)
    if (totalKidsH < subH) {
      cursorY += (subH - totalKidsH) / 2
    }

    const srcX = x + w
    const childX = srcX + levelGapX
    for (const child of kids) {
      const childSubH = subtreeHeights.get(child.id) || nodeHeight(child)
      place(child, childX, cursorY)
      const childH = nodeHeight(child)
      let srcY = y + h / 2
      if (node.kind === 'cluster' && child.anchorItemIndex !== undefined) {
        const cols = node.clusterCols || 1
        const rowIdx = Math.floor(child.anchorItemIndex / cols)
        const headerOffset = node.clusterHasHeader ? CLUSTER_HEADER_H : 0
        srcY = y + headerOffset + CLUSTER_PAD_Y + rowIdx * (CLUSTER_CELL_H + CLUSTER_GAP_Y) + CLUSTER_CELL_H / 2
      }
      const dstX = childX
      const dstY = cursorY + (childSubH - childH) / 2 + childH / 2
      const midX = srcX + (dstX - srcX) * 0.52
      layoutEdges.push({
        id: `${node.id}->${child.id}`,
        sourceId: node.id,
        targetId: child.id,
        path: `M ${srcX} ${srcY} C ${midX} ${srcY}, ${midX} ${dstY}, ${dstX} ${dstY}`,
        lit: child.lit,
        denied: child.leafState === 'deny' || (child.hasDeny && !child.lit),
        extraGrant: child.leafState === 'extra_grant'
      })
      cursorY += childSubH + gap
    }
  }

  place(root, CANVAS_PAD_X, CANVAS_PAD_Y)

  return {
    nodes: layoutNodes,
    edges: layoutEdges,
    bounds: {
      width: Math.ceil(maxRight + CANVAS_PAD_X),
      height: Math.ceil(totalHeight + CANVAS_PAD_Y * 2)
    },
    matchedIds,
    totalLeafCount: root.totalLeafCount,
    grantedLeafCount: root.grantedCount,
    deniedLeafCount: root.deniedCount
  }
}
