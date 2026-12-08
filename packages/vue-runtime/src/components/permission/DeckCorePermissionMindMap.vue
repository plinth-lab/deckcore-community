<script setup lang="ts">
/**
 * Framework-level interactive Mind-Map Permission Manager (`DeckCorePermissionMindMap`).
 *
 * Full-width top-down layout:
 * - Compact command header (mode switch, target account/role, TTL, sync toggle, save, role-pool toggle)
 * - Unified single backend scope bar + collapsible horizontal multi-column tiled role pool
 * - Full-width XMind wrapped multi-column cluster canvas (default 100% zoom, natural scroll pan,
 *   tightly clamped content bounds, drag-anywhere panning by default, optional drag-to-sort menus,
 *   and full-name node sizing without ellipsis truncation).
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import {
  AlertTriangle,
  ArrowUpDown,
  ChevronDown,
  ChevronRight,
  ChevronUp,
  Eye,
  Focus,
  GripVertical,
  Minus,
  Pencil,
  Plus,
  RotateCcw,
  Save,
  Search,
  Shield,
  ShieldCheck,
  Sparkles,
  UserCheck
} from 'lucide-vue-next'
import { FdButton, FdInput, FdSelect, FdSwitch } from '../../ui'
import {
  buildDefaultCollapsedIds,
  collectLeafPermissionsForNode,
  computeMindMapLayout,
  findSimilarRoles,
  permissionSetMatches,
  type MindMapClusterItem,
  type MindMapEffectiveContext,
  type MindMapInlineLeaf,
  type MindMapLayoutNode,
  type MindMapRoleTemplate,
  type MindMapTopology
} from '../../services/permissionMindMap'

export interface MindMapSaveRolePayload {
  nodeKey: string
  roleKey: string
  roleName: string
  description: string
  permissions: string[]
  status?: number
  syncImmediately: boolean
}

export interface MindMapSaveSubjectPayload {
  username: string
  nodeKey: string
  roles: string[]
  extraGrants: string[]
  extraDenies: string[]
  expiresAt: string
  preserveExpiry?: boolean
  syncImmediately: boolean
}

export interface MindMapReorderMenusPayload {
  groupKey: string
  orderedMenuKeys: string[]
}

const MIN_SCALE = 0.35
const MAX_SCALE = 1.5
const MENU_ORDER_STORAGE_KEY = 'deckcore.mindmap.menu_order.v1'
const PAN_PAD_LEFT = 24
const PAN_PAD_RIGHT = 28
const PAN_PAD_TOP = 56
const PAN_PAD_BOTTOM = 44

const props = withDefaults(defineProps<{
  topology: MindMapTopology
  loading?: boolean
  saving?: boolean
  initialMode?: 'role' | 'subject'
}>(), {
  loading: false,
  saving: false,
  initialMode: 'subject'
})

const emit = defineEmits<{
  'save-role': [payload: MindMapSaveRolePayload]
  'save-subject': [payload: MindMapSaveSubjectPayload]
  'reorder-menus': [payload: MindMapReorderMenusPayload]
  refresh: []
}>()

const mode = ref<'subject' | 'role'>(props.initialMode)
const selectedUsername = ref('')
const selectedRoleKey = ref('')
const selectedRoleNodeKey = ref('')
const isCreatingRole = ref(false)
const draftRoleKey = ref('')
const draftRoleName = ref('')
const draftRoleDesc = ref('')
const draftRoleStatus = ref<number>(1)
const draftRolePerms = ref<Set<string>>(new Set())

// Subject-mode editable drafts per spoke node
const draftSubjectRoles = ref<Record<string, Set<string>>>({})
const draftExtraGrants = ref<Record<string, Set<string>>>({})
const draftExtraDenies = ref<Record<string, Set<string>>>({})
const draftExistingExpiresAt = ref<Record<string, string>>({})
const initialSubjectSnapshots = ref<Record<string, string>>({})
const draftGrantTtl = ref('keep')
const syncImmediately = ref(true)

// Unified backend scope filter (controls BOTH tiled roles and mind-map canvas together)
const activeSpokeFilter = ref('')
const rolePanelCollapsed = ref(false)
const roleSearchQuery = ref('')
const roleOnlyChecked = ref(false)

// Canvas viewport, zoom, pan & sort state (defaults to 100% zoom, drag-anywhere pan)
const viewportRef = ref<HTMLElement | null>(null)
const scale = ref(1)
const panX = ref(PAN_PAD_LEFT)
const panY = ref(PAN_PAD_TOP)
const dragging = ref(false)
let pointerDownActive = false
let pointerMoved = false
let suppressNextClick = false
let dragStartX = 0
let dragStartY = 0
let dragOriginX = 0
let dragOriginY = 0

const searchQuery = ref('')
const onlyLit = ref(false)
const sortMode = ref(false)
const collapsedIds = ref<Set<string>>(new Set())
const customMenuOrder = ref<Record<string, string[]>>(loadStoredMenuOrder())

// Drag-and-drop menu sort state (active only when sortMode === true)
const draggingSortItem = ref<{ groupKey: string; menuKey: string } | null>(null)
const dragOverSortKey = ref('')

const ttlOptions = [
  { label: '保持各节点原有效期', value: 'keep' },
  { label: '永久特批', value: 'permanent' },
  { label: '7 天特批', value: '7d' },
  { label: '30 天特批', value: '30d' },
  { label: '90 天特批', value: '90d' }
]

const spokeOptions = computed(() => props.topology.spokes.map((s) => ({
  label: s.nodeName,
  value: s.nodeKey
})))

const spokeNameMap = computed(() => {
  const map = new Map<string, string>()
  for (const spoke of props.topology.spokes) {
    map.set(spoke.nodeKey, spoke.nodeName)
  }
  return map
})

const roleTemplatesBySpoke = computed(() => {
  const map = new Map<string, MindMapRoleTemplate[]>()
  for (const spoke of props.topology.spokes) {
    map.set(spoke.nodeKey, [])
  }
  for (const role of props.topology.roleTemplates) {
    const list = map.get(role.nodeKey) || []
    list.push(role)
    map.set(role.nodeKey, list)
  }
  return map
})

const filteredTiledRoles = computed(() => {
  const q = roleSearchQuery.value.trim().toLowerCase()
  return props.topology.roleTemplates.filter((tpl) => {
    if (activeSpokeFilter.value && tpl.nodeKey !== activeSpokeFilter.value) {
      return false
    }
    if (roleOnlyChecked.value && !draftSubjectRoles.value[tpl.nodeKey]?.has(tpl.roleKey)) {
      return false
    }
    if (q) {
      const spokeName = (spokeNameMap.value.get(tpl.nodeKey) || '').toLowerCase()
      const hay = `${tpl.roleName} ${tpl.roleKey} ${tpl.nodeKey} ${spokeName}`.toLowerCase()
      if (!hay.includes(q)) {
        return false
      }
    }
    return true
  })
})

const currentSubject = computed(() => (
  props.topology.subjects.find((s) => s.username === selectedUsername.value) || null
))

const scalePercent = computed(() => Math.round(scale.value * 100))

const sliderProgressPercent = computed(() => {
  const ratio = (scale.value - MIN_SCALE) / (MAX_SCALE - MIN_SCALE)
  return Math.max(0, Math.min(100, Math.round(ratio * 100)))
})

/** Sliding toggle switch: ON = all groups expanded, OFF = collapsed to group level. */
const allExpanded = computed<boolean>({
  get() {
    return collapsedIds.value.size === 0
  },
  set(expand: boolean) {
    if (expand) {
      collapsedIds.value = new Set()
    } else {
      collapsedIds.value = buildDefaultCollapsedIds(props.topology, 'groups')
    }
    void nextTick(() => alignViewport(false))
  }
})

function loadStoredMenuOrder(): Record<string, string[]> {
  if (typeof window === 'undefined') return {}
  try {
    const raw = window.localStorage.getItem(MENU_ORDER_STORAGE_KEY)
    const parsed = raw ? JSON.parse(raw) : {}
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

function saveStoredMenuOrder(next: Record<string, string[]>) {
  if (typeof window === 'undefined') return
  try {
    window.localStorage.setItem(MENU_ORDER_STORAGE_KEY, JSON.stringify(next))
  } catch {
    // Ignore storage quota errors.
  }
}

function syncInitialSelection() {
  if (!selectedUsername.value && props.topology.subjects.length > 0) {
    selectedUsername.value = props.topology.subjects[0].username
  }
  if (!selectedRoleNodeKey.value && props.topology.spokes.length > 0) {
    selectedRoleNodeKey.value = props.topology.spokes[0].nodeKey
  }
  if (!selectedRoleKey.value && props.topology.roleTemplates.length > 0) {
    const first = props.topology.roleTemplates[0]
    selectedRoleNodeKey.value = first.nodeKey
    selectedRoleKey.value = first.roleKey
  }
  hydrateSubjectDraft()
  hydrateRoleDraft()
}

function serializeNodeBinding(roles: Set<string>, grants: Set<string>, denies: Set<string>): string {
  return JSON.stringify({
    roles: Array.from(roles).sort(),
    grants: Array.from(grants).sort(),
    denies: Array.from(denies).sort()
  })
}

function hydrateSubjectDraft() {
  const subj = currentSubject.value
  const rolesMap: Record<string, Set<string>> = {}
  const grantsMap: Record<string, Set<string>> = {}
  const deniesMap: Record<string, Set<string>> = {}
  const expiresMap: Record<string, string> = {}
  const snapshots: Record<string, string> = {}
  for (const spoke of props.topology.spokes) {
    rolesMap[spoke.nodeKey] = new Set()
    grantsMap[spoke.nodeKey] = new Set()
    deniesMap[spoke.nodeKey] = new Set()
    expiresMap[spoke.nodeKey] = ''
  }
  if (subj) {
    for (const b of subj.bindings) {
      rolesMap[b.nodeKey] = new Set(b.roles || [])
      grantsMap[b.nodeKey] = new Set(b.extraGrants || [])
      deniesMap[b.nodeKey] = new Set(b.extraDenies || [])
      expiresMap[b.nodeKey] = b.expiresAt ? String(b.expiresAt) : ''
    }
  }
  for (const spoke of props.topology.spokes) {
    const nk = spoke.nodeKey
    snapshots[nk] = serializeNodeBinding(rolesMap[nk], grantsMap[nk], deniesMap[nk])
  }
  draftSubjectRoles.value = rolesMap
  draftExtraGrants.value = grantsMap
  draftExtraDenies.value = deniesMap
  draftExistingExpiresAt.value = expiresMap
  initialSubjectSnapshots.value = snapshots
  draftGrantTtl.value = 'keep'
}

function collectMatchedLeafKeys(menus: MindMapTopology['spokes'][number]['groups'][number]['menus'], declaredSet: Set<string>, out: Set<string>) {
  for (const menu of menus) {
    for (const leaf of menu.leaves) {
      if (permissionSetMatches(declaredSet, leaf.permKey)) {
        out.add(leaf.permKey)
      }
    }
    if (menu.children?.length) {
      collectMatchedLeafKeys(menu.children, declaredSet, out)
    }
  }
}

function hydrateRoleDraft() {
  if (isCreatingRole.value) {
    return
  }
  const found = props.topology.roleTemplates.find(
    (r) => r.nodeKey === selectedRoleNodeKey.value && r.roleKey === selectedRoleKey.value
  )
  if (!found) {
    draftRoleKey.value = ''
    draftRoleName.value = ''
    draftRoleDesc.value = ''
    draftRoleStatus.value = 1
    draftRolePerms.value = new Set()
    return
  }
  draftRoleKey.value = found.roleKey
  draftRoleName.value = found.roleName
  draftRoleDesc.value = found.description || ''
  draftRoleStatus.value = typeof found.status === 'number' ? found.status : 1
  const declaredSet = new Set(found.permissions || [])
  const leaves = new Set<string>()
  const spoke = props.topology.spokes.find((s) => s.nodeKey === found.nodeKey)
  if (spoke) {
    for (const g of spoke.groups) {
      collectMatchedLeafKeys(g.menus, declaredSet, leaves)
    }
  }
  draftRolePerms.value = leaves
}

watch(() => props.topology, () => {
  syncInitialSelection()
  void nextTick(() => alignViewport(true))
}, { immediate: true, deep: false })

watch(selectedUsername, () => {
  hydrateSubjectDraft()
})

watch(selectedRoleNodeKey, (nextNodeKey) => {
  if (isCreatingRole.value) {
    draftRolePerms.value = new Set()
    return
  }
  const spokeRoles = roleTemplatesBySpoke.value.get(nextNodeKey) || []
  if (!spokeRoles.some((r) => r.roleKey === selectedRoleKey.value)) {
    selectedRoleKey.value = spokeRoles[0]?.roleKey || ''
  }
  hydrateRoleDraft()
})

watch(selectedRoleKey, () => {
  if (!isCreatingRole.value) {
    hydrateRoleDraft()
  }
})

watch([activeSpokeFilter, mode], () => {
  void nextTick(() => alignViewport(true))
})

const effectiveContext = computed<MindMapEffectiveContext>(() => {
  if (mode.value === 'role') {
    return {
      rolePermissionsByNode: {
        [selectedRoleNodeKey.value]: new Set(draftRolePerms.value)
      },
      extraGrantsByNode: {},
      extraDeniesByNode: {}
    }
  }
  const rolePermissionsByNode: Record<string, Set<string>> = {}
  const extraGrantsByNode: Record<string, Set<string>> = {}
  const extraDeniesByNode: Record<string, Set<string>> = {}
  for (const spoke of props.topology.spokes) {
    const nk = spoke.nodeKey
    const permAcc = new Set<string>()
    const checkedRoles = draftSubjectRoles.value[nk] || new Set<string>()
    for (const tpl of props.topology.roleTemplates) {
      if (tpl.nodeKey === nk && checkedRoles.has(tpl.roleKey)) {
        for (const p of tpl.permissions) {
          permAcc.add(p)
        }
      }
    }
    rolePermissionsByNode[nk] = permAcc
    extraGrantsByNode[nk] = new Set(draftExtraGrants.value[nk] || [])
    extraDeniesByNode[nk] = new Set(draftExtraDenies.value[nk] || [])
  }
  return { rolePermissionsByNode, extraGrantsByNode, extraDeniesByNode }
})

const activeFocusNodeKey = computed(() => (
  mode.value === 'role' ? selectedRoleNodeKey.value : activeSpokeFilter.value
))

const layout = computed(() => computeMindMapLayout(props.topology, effectiveContext.value, {
  collapsedIds: collapsedIds.value,
  onlyLit: onlyLit.value,
  searchQuery: searchQuery.value,
  focusNodeKey: activeFocusNodeKey.value,
  clusterMenus: true,
  inlineLeaves: true,
  menuOrderByGroup: customMenuOrder.value
}))

const similarRoles = computed(() => {
  if (mode.value !== 'role' || !selectedRoleNodeKey.value) {
    return []
  }
  return findSimilarRoles(
    selectedRoleNodeKey.value,
    Array.from(draftRolePerms.value),
    props.topology,
    { excludeRoleKey: isCreatingRole.value ? undefined : selectedRoleKey.value, threshold: 0.85 }
  )
})

function shortSpokeLabel(nodeKey: string): string {
  const full = spokeNameMap.value.get(nodeKey) || nodeKey
  return full.replace(/后台$/, '')
}

function toggleSubjectRole(nodeKey: string, roleKey: string) {
  const next = { ...draftSubjectRoles.value }
  const set = new Set(next[nodeKey] || [])
  if (set.has(roleKey)) {
    set.delete(roleKey)
  } else {
    set.add(roleKey)
  }
  next[nodeKey] = set
  draftSubjectRoles.value = next
}

function selectRoleToEdit(role: MindMapRoleTemplate) {
  isCreatingRole.value = false
  mode.value = 'role'
  rolePanelCollapsed.value = false
  selectedRoleNodeKey.value = role.nodeKey
  selectedRoleKey.value = role.roleKey
  hydrateRoleDraft()
  void nextTick(() => alignViewport(true))
}

function startCreateRole() {
  mode.value = 'role'
  rolePanelCollapsed.value = false
  isCreatingRole.value = true
  draftRoleKey.value = ''
  draftRoleName.value = ''
  draftRoleDesc.value = ''
  draftRoleStatus.value = 1
  draftRolePerms.value = new Set()
  if (!selectedRoleNodeKey.value && props.topology.spokes.length > 0) {
    selectedRoleNodeKey.value = activeSpokeFilter.value || props.topology.spokes[0].nodeKey
  }
}

function toggleCollapse(nodeId: string, event: Event) {
  event.stopPropagation()
  if (suppressNextClick) return
  const next = new Set(collapsedIds.value)
  if (next.has(nodeId)) {
    next.delete(nodeId)
  } else {
    next.add(nodeId)
  }
  collapsedIds.value = next
  void nextTick(() => {
    const clamped = clampPan(panX.value, panY.value, scale.value)
    panX.value = clamped.x
    panY.value = clamped.y
  })
}

/** Toggle a single leaf capability directly. */
function applySingleLeafToggle(nodeKey: string, permKey: string, forceDeny = false) {
  if (!permKey) return
  if (mode.value === 'role') {
    if (nodeKey !== selectedRoleNodeKey.value) return
    const next = new Set(draftRolePerms.value)
    if (next.has(permKey)) {
      next.delete(permKey)
    } else {
      next.add(permKey)
    }
    draftRolePerms.value = next
    return
  }

  const nextGrants = { ...draftExtraGrants.value }
  const nextDenies = { ...draftExtraDenies.value }
  const gSet = new Set(nextGrants[nodeKey] || [])
  const dSet = new Set(nextDenies[nodeKey] || [])
  const roleHas = permissionSetMatches(effectiveContext.value.rolePermissionsByNode[nodeKey], permKey)

  if (forceDeny) {
    if (dSet.has(permKey)) {
      dSet.delete(permKey)
    } else {
      gSet.delete(permKey)
      dSet.add(permKey)
    }
  } else if (dSet.has(permKey)) {
    dSet.delete(permKey)
  } else if (gSet.has(permKey)) {
    gSet.delete(permKey)
  } else if (roleHas) {
    dSet.add(permKey)
  } else {
    gSet.add(permKey)
  }

  nextGrants[nodeKey] = gSet
  nextDenies[nodeKey] = dSet
  draftExtraGrants.value = nextGrants
  draftExtraDenies.value = nextDenies
}

function handleInlineLeafClick(nodeKey: string, leaf: MindMapInlineLeaf, event: MouseEvent) {
  event.stopPropagation()
  if (suppressNextClick || sortMode.value) return
  applySingleLeafToggle(nodeKey, leaf.permKey, event.shiftKey)
}

function handleInlineLeafContextMenu(nodeKey: string, leaf: MindMapInlineLeaf, event: MouseEvent) {
  if (mode.value !== 'subject' || sortMode.value) return
  event.preventDefault()
  event.stopPropagation()
  applySingleLeafToggle(nodeKey, leaf.permKey, true)
}

function toggleBranchPermissions(targetId: string, allGranted: boolean) {
  const leaves = collectLeafPermissionsForNode(props.topology, targetId)
  if (leaves.length === 0) {
    return
  }
  if (mode.value === 'role') {
    const next = new Set(draftRolePerms.value)
    for (const item of leaves) {
      if (item.nodeKey !== selectedRoleNodeKey.value) continue
      if (allGranted) next.delete(item.permKey)
      else next.add(item.permKey)
    }
    draftRolePerms.value = next
    return
  }

  const nextGrants = { ...draftExtraGrants.value }
  const nextDenies = { ...draftExtraDenies.value }
  for (const item of leaves) {
    const gSet = new Set(nextGrants[item.nodeKey] || [])
    const dSet = new Set(nextDenies[item.nodeKey] || [])
    const roleHas = permissionSetMatches(effectiveContext.value.rolePermissionsByNode[item.nodeKey], item.permKey)
    if (allGranted) {
      gSet.delete(item.permKey)
      if (roleHas) dSet.add(item.permKey)
    } else {
      dSet.delete(item.permKey)
      if (!roleHas) gSet.add(item.permKey)
    }
    nextGrants[item.nodeKey] = gSet
    nextDenies[item.nodeKey] = dSet
  }
  draftExtraGrants.value = nextGrants
  draftExtraDenies.value = nextDenies
}

function handleClusterItemClick(item: MindMapClusterItem, event: MouseEvent) {
  event.stopPropagation()
  if (suppressNextClick || sortMode.value) return
  toggleBranchPermissions(item.id, item.allGranted)
}

function handleNodeClick(node: MindMapLayoutNode) {
  if (suppressNextClick || sortMode.value || node.kind === 'root') {
    return
  }
  toggleBranchPermissions(node.id, node.allGranted)
}

// Drag-to-sort handlers for menu cells when sortMode === true
function handleCellDragStart(item: MindMapClusterItem, event: DragEvent) {
  if (!sortMode.value) {
    event.preventDefault()
    return
  }
  draggingSortItem.value = { groupKey: item.groupKey, menuKey: item.menuKey }
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    event.dataTransfer.setData('text/plain', item.menuKey)
  }
}

function handleCellDragOver(item: MindMapClusterItem, event: DragEvent) {
  if (!sortMode.value || !draggingSortItem.value) return
  if (draggingSortItem.value.groupKey !== item.groupKey || draggingSortItem.value.menuKey === item.menuKey) {
    return
  }
  event.preventDefault()
  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = 'move'
  }
  dragOverSortKey.value = item.id
}

function handleCellDragLeave(item: MindMapClusterItem) {
  if (dragOverSortKey.value === item.id) {
    dragOverSortKey.value = ''
  }
}

function findFullSiblingMenuKeys(ownerKey: string): string[] {
  function findInMenus(spokeKey: string, menus: MindMapTopology['spokes'][number]['groups'][number]['menus']): string[] | null {
    for (const menu of menus) {
      if (`menu:${spokeKey}:${menu.menuKey}` === ownerKey) {
        return (menu.children || []).map((c) => c.menuKey)
      }
      if (menu.children?.length) {
        const nested = findInMenus(spokeKey, menu.children)
        if (nested) return nested
      }
    }
    return null
  }
  for (const spoke of props.topology.spokes) {
    for (const group of spoke.groups) {
      if (`group:${spoke.nodeKey}:${group.groupKey}` === ownerKey) {
        return group.menus.map((m) => m.menuKey)
      }
      const nested = findInMenus(spoke.nodeKey, group.menus)
      if (nested) return nested
    }
  }
  return []
}

function handleCellDrop(clusterNode: MindMapLayoutNode, targetItem: MindMapClusterItem, event: DragEvent) {
  event.preventDefault()
  const source = draggingSortItem.value
  dragOverSortKey.value = ''
  draggingSortItem.value = null
  if (!sortMode.value || !source || source.groupKey !== targetItem.groupKey || source.menuKey === targetItem.menuKey) {
    return
  }
  // Merge the move into the complete sibling order so hidden filtered menus never lose their relative slots.
  const fullSourceKeys = findFullSiblingMenuKeys(source.groupKey)
  const existingOrder = customMenuOrder.value[source.groupKey] || []
  const orderIdx = new Map(existingOrder.map((k, i) => [k, i]))
  const baseKeys = fullSourceKeys.length > 0
    ? [...fullSourceKeys].sort((a, b) => {
        const ia = orderIdx.has(a) ? (orderIdx.get(a) as number) : Number.MAX_SAFE_INTEGER
        const ib = orderIdx.has(b) ? (orderIdx.get(b) as number) : Number.MAX_SAFE_INTEGER
        return ia - ib
      })
    : (clusterNode.clusterItems || []).map((i) => i.menuKey)

  const fromIdx = baseKeys.indexOf(source.menuKey)
  const toIdx = baseKeys.indexOf(targetItem.menuKey)
  if (fromIdx < 0 || toIdx < 0) return
  const reordered = [...baseKeys]
  const [moved] = reordered.splice(fromIdx, 1)
  reordered.splice(toIdx, 0, moved)
  const nextMap = { ...customMenuOrder.value, [source.groupKey]: reordered }
  customMenuOrder.value = nextMap
  saveStoredMenuOrder(nextMap)
  emit('reorder-menus', { groupKey: source.groupKey, orderedMenuKeys: reordered })
}

function handleCellDragEnd() {
  draggingSortItem.value = null
  dragOverSortKey.value = ''
}

function resolveExplicitExpiresAt(): string {
  if (draftGrantTtl.value === 'permanent') return ''
  const days = Number.parseInt(draftGrantTtl.value, 10) || 30
  const date = new Date(Date.now() + days * 86400 * 1000)
  return date.toISOString().slice(0, 19).replace('T', ' ')
}

function submitSave() {
  if (mode.value === 'role') {
    const key = draftRoleKey.value.trim()
    const name = draftRoleName.value.trim()
    if (!key || !name || !selectedRoleNodeKey.value) {
      return
    }
    emit('save-role', {
      nodeKey: selectedRoleNodeKey.value,
      roleKey: key,
      roleName: name,
      description: draftRoleDesc.value.trim(),
      permissions: Array.from(draftRolePerms.value).sort(),
      status: isCreatingRole.value ? 1 : draftRoleStatus.value,
      syncImmediately: syncImmediately.value
    })
    isCreatingRole.value = false
    selectedRoleKey.value = key
    return
  }

  if (!selectedUsername.value) {
    return
  }
  const keepExistingExpiry = draftGrantTtl.value === 'keep'
  const explicitExpiresAt = keepExistingExpiry ? '' : resolveExplicitExpiresAt()
  // Only submit spokes whose binding actually changed (or whose extra grants receive an explicit TTL override)
  // so editing one backend never rewrites another backend's independent exception expiry.
  const targetSpokes = props.topology.spokes.filter((spoke) => {
    const nk = spoke.nodeKey
    const currentSnapshot = serializeNodeBinding(
      draftSubjectRoles.value[nk] || new Set(),
      draftExtraGrants.value[nk] || new Set(),
      draftExtraDenies.value[nk] || new Set()
    )
    const changed = currentSnapshot !== (initialSubjectSnapshots.value[nk] || '')
    const hasGrantsWithExplicitTtl = !keepExistingExpiry && (draftExtraGrants.value[nk]?.size || 0) > 0
    return changed || hasGrantsWithExplicitTtl
  })
  const spokesToSave = targetSpokes.length > 0 ? targetSpokes : props.topology.spokes
  for (const spoke of spokesToSave) {
    const nk = spoke.nodeKey
    const nodeExpiresAt = keepExistingExpiry
      ? (draftExistingExpiresAt.value[nk] || '')
      : explicitExpiresAt
    emit('save-subject', {
      username: selectedUsername.value,
      nodeKey: nk,
      roles: Array.from(draftSubjectRoles.value[nk] || []).sort(),
      extraGrants: Array.from(draftExtraGrants.value[nk] || []).sort(),
      extraDenies: Array.from(draftExtraDenies.value[nk] || []).sort(),
      expiresAt: nodeExpiresAt,
      preserveExpiry: keepExistingExpiry,
      syncImmediately: syncImmediately.value
    })
  }
}

/** Clamp pan tightly around diagram bounds so users can never drag off into infinite blank space. */
function clampPan(nextX: number, nextY: number, targetScale = scale.value): { x: number; y: number } {
  const el = viewportRef.value
  if (!el) {
    return { x: Math.round(nextX), y: Math.round(nextY) }
  }
  const vw = Math.max(320, el.clientWidth)
  const vh = Math.max(240, el.clientHeight)
  const contentW = layout.value.bounds.width * targetScale
  const contentH = layout.value.bounds.height * targetScale

  let clampedX: number
  if (contentW + PAN_PAD_LEFT + PAN_PAD_RIGHT <= vw) {
    const minX = PAN_PAD_LEFT
    const maxX = Math.max(PAN_PAD_LEFT, vw - contentW - PAN_PAD_RIGHT)
    clampedX = Math.min(maxX, Math.max(minX, nextX))
  } else {
    const minX = vw - contentW - PAN_PAD_RIGHT
    const maxX = PAN_PAD_LEFT
    clampedX = Math.min(maxX, Math.max(minX, nextX))
  }

  let clampedY: number
  if (contentH + PAN_PAD_TOP + PAN_PAD_BOTTOM <= vh) {
    const minY = PAN_PAD_TOP
    const maxY = Math.max(PAN_PAD_TOP, vh - contentH - PAN_PAD_BOTTOM)
    clampedY = Math.min(maxY, Math.max(minY, nextY))
  } else {
    const minY = vh - contentH - PAN_PAD_BOTTOM
    const maxY = PAN_PAD_TOP
    clampedY = Math.min(maxY, Math.max(minY, nextY))
  }

  return { x: Math.round(clampedX), y: Math.round(clampedY) }
}

/** Align viewport cleanly at 100% zoom (or current zoom) within bounded margins. */
function alignViewport(resetTo100 = true) {
  const el = viewportRef.value
  if (resetTo100) {
    scale.value = 1
  }
  if (!el) return
  const vw = Math.max(320, el.clientWidth)
  const vh = Math.max(240, el.clientHeight)
  const contentW = layout.value.bounds.width * scale.value
  const contentH = layout.value.bounds.height * scale.value

  const idealX = contentW + PAN_PAD_LEFT + PAN_PAD_RIGHT <= vw
    ? Math.round((vw - contentW) / 2)
    : PAN_PAD_LEFT
  const usableH = vh - PAN_PAD_TOP - PAN_PAD_BOTTOM
  const idealY = contentH <= usableH
    ? Math.round(PAN_PAD_TOP + (usableH - contentH) / 2)
    : PAN_PAD_TOP

  const clamped = clampPan(idealX, idealY, scale.value)
  panX.value = clamped.x
  panY.value = clamped.y
}

function fitView() {
  const el = viewportRef.value
  if (!el) return
  const vw = Math.max(320, el.clientWidth - PAN_PAD_LEFT - PAN_PAD_RIGHT)
  const vh = Math.max(240, el.clientHeight - PAN_PAD_TOP - PAN_PAD_BOTTOM)
  const bw = Math.max(200, layout.value.bounds.width)
  const bh = Math.max(160, layout.value.bounds.height)
  const nextScale = Math.min(1, Math.max(MIN_SCALE, Math.min(vw / bw, vh / bh)))
  scale.value = Number(nextScale.toFixed(3))
  alignViewport(false)
}

// Drag-anywhere panning when sortMode is OFF; when sortMode is ON, dragging menu cells reorders them.
function handleCanvasPointerDown(event: PointerEvent) {
  if (event.button !== 0) return
  const target = event.target as Element | null
  if (target?.closest('.dc-mm-toolbar, .dc-mm-legend, input')) {
    return
  }
  if (sortMode.value && target?.closest('.dc-mm-cluster-cell')) {
    return
  }
  pointerDownActive = true
  pointerMoved = false
  dragStartX = event.clientX
  dragStartY = event.clientY
  dragOriginX = panX.value
  dragOriginY = panY.value
  window.addEventListener('pointermove', handleCanvasPointerMove)
  window.addEventListener('pointerup', handleCanvasPointerUp)
}

function handleCanvasPointerMove(event: PointerEvent) {
  if (!pointerDownActive) return
  const dx = event.clientX - dragStartX
  const dy = event.clientY - dragStartY
  if (!pointerMoved && Math.hypot(dx, dy) < 5) {
    return
  }
  pointerMoved = true
  dragging.value = true
  const clamped = clampPan(dragOriginX + dx, dragOriginY + dy)
  panX.value = clamped.x
  panY.value = clamped.y
}

function handleCanvasPointerUp() {
  if (pointerMoved) {
    suppressNextClick = true
    window.setTimeout(() => {
      suppressNextClick = false
    }, 60)
  }
  pointerDownActive = false
  pointerMoved = false
  dragging.value = false
  window.removeEventListener('pointermove', handleCanvasPointerMove)
  window.removeEventListener('pointerup', handleCanvasPointerUp)
}

function setScaleAnchored(nextRaw: number, anchorX?: number, anchorY?: number) {
  const prev = scale.value
  const next = Number(Math.min(MAX_SCALE, Math.max(MIN_SCALE, nextRaw)).toFixed(3))
  if (next === prev) return
  const el = viewportRef.value
  if (el) {
    const ax = anchorX ?? (el.clientWidth / 2)
    const ay = anchorY ?? (el.clientHeight / 2)
    const ratio = next / prev
    const rawX = ax - (ax - panX.value) * ratio
    const rawY = ay - (ay - panY.value) * ratio
    const clamped = clampPan(rawX, rawY, next)
    panX.value = clamped.x
    panY.value = clamped.y
  }
  scale.value = next
}

/** Natural 2D trackpad/wheel scrolling pans within bounds; Ctrl/Cmd + wheel zooms smoothly. */
function handleWheel(event: WheelEvent) {
  event.preventDefault()
  if (event.ctrlKey || event.metaKey) {
    const step = Math.max(-0.025, Math.min(0.025, -event.deltaY * 0.0005))
    const el = viewportRef.value
    if (el) {
      const rect = el.getBoundingClientRect()
      setScaleAnchored(scale.value + step, event.clientX - rect.left, event.clientY - rect.top)
    } else {
      setScaleAnchored(scale.value + step)
    }
    return
  }
  const dx = event.shiftKey && event.deltaX === 0 ? event.deltaY : event.deltaX
  const dy = event.shiftKey && event.deltaX === 0 ? 0 : event.deltaY
  const clamped = clampPan(panX.value - dx, panY.value - dy)
  panX.value = clamped.x
  panY.value = clamped.y
}

function zoomBy(delta: number) {
  setScaleAnchored(scale.value + delta)
}

function handleZoomSliderInput(event: Event) {
  const raw = Number((event.target as HTMLInputElement).value)
  if (!Number.isFinite(raw)) return
  setScaleAnchored(raw / 100)
}

function resetZoomOneToOne() {
  alignViewport(true)
}

function capabilityShortText(cap?: string): string {
  if (cap === 'read') return '读'
  if (cap === 'write') return '写'
  if (cap === 'export') return '导'
  if (cap === 'sensitive') return '敏'
  return '•'
}

function capabilityFullTitle(leaf: MindMapInlineLeaf): string {
  const stateLabel = leaf.state === 'role'
    ? '角色已授权（点击可显式拒绝）'
    : leaf.state === 'extra_grant'
      ? '额外特批（点击撤销）'
      : leaf.state === 'deny'
        ? '已显式拒绝（点击取消拒绝）'
        : '未授权（点击特批，右键拒绝）'
  return `${leaf.label} (${leaf.permKey}) · ${stateLabel}`
}

const subjectSummary = computed(() => {
  let rolesCount = 0
  let grantsCount = 0
  let deniesCount = 0
  for (const spoke of props.topology.spokes) {
    rolesCount += (draftSubjectRoles.value[spoke.nodeKey]?.size || 0)
    grantsCount += (draftExtraGrants.value[spoke.nodeKey]?.size || 0)
    deniesCount += (draftExtraDenies.value[spoke.nodeKey]?.size || 0)
  }
  return { rolesCount, grantsCount, deniesCount }
})

watch(
  () => [layout.value.bounds.width, layout.value.bounds.height],
  () => {
    const clamped = clampPan(panX.value, panY.value, scale.value)
    panX.value = clamped.x
    panY.value = clamped.y
  }
)

function handleWindowResize() {
  const clamped = clampPan(panX.value, panY.value, scale.value)
  panX.value = clamped.x
  panY.value = clamped.y
}

if (typeof window !== 'undefined') {
  window.addEventListener('resize', handleWindowResize)
}

onBeforeUnmount(() => {
  handleCanvasPointerUp()
  if (typeof window !== 'undefined') {
    window.removeEventListener('resize', handleWindowResize)
  }
})
</script>

<template>
  <section class="dc-mm" data-dc-permission-mindmap>
    <!-- Top Compact Command Strip -->
    <header class="dc-mm-header">
      <div class="dc-mm-header__left">
        <div class="dc-mm-mode-tabs" role="tablist">
          <button
            type="button"
            role="tab"
            class="dc-mm-mode-tab"
            :class="{ 'is-active': mode === 'subject' }"
            :aria-selected="mode === 'subject'"
            @click="mode = 'subject'"
          >
            <UserCheck :size="13" />
            <span>按账号授权</span>
          </button>
          <button
            type="button"
            role="tab"
            class="dc-mm-mode-tab"
            :class="{ 'is-active': mode === 'role' }"
            :aria-selected="mode === 'role'"
            @click="mode = 'role'"
          >
            <Shield :size="13" />
            <span>编辑角色模板</span>
          </button>
        </div>

        <template v-if="mode === 'subject'">
          <div class="dc-mm-account-pick">
            <FdSelect
              v-model="selectedUsername"
              size="sm"
              :options="topology.subjects.map((s) => ({ label: `${s.nickname} (${s.username})`, value: s.username }))"
              placeholder="选择目标账号"
            />
          </div>
          <div class="dc-mm-stat-chips">
            <span class="dc-mm-chip dc-mm-chip--ok">点亮 {{ layout.grantedLeafCount }}/{{ layout.totalLeafCount }}</span>
            <span v-if="subjectSummary.grantsCount > 0" class="dc-mm-chip dc-mm-chip--grant">特批 +{{ subjectSummary.grantsCount }}</span>
            <span v-if="subjectSummary.deniesCount > 0" class="dc-mm-chip dc-mm-chip--deny">拒绝 {{ subjectSummary.deniesCount }}</span>
          </div>
        </template>

        <template v-else>
          <div class="dc-mm-account-pick">
            <FdSelect v-model="selectedRoleNodeKey" size="sm" :options="spokeOptions" />
          </div>
          <FdButton variant="default" size="sm" @click="startCreateRole">
            <Plus :size="13" />
            <span>新建角色</span>
          </FdButton>
          <span v-if="similarRoles.length > 0" class="dc-mm-chip dc-mm-chip--warn" role="alert">
            <AlertTriangle :size="12" />
            <span>与「{{ similarRoles[0].roleName }}」重合 {{ Math.round(similarRoles[0].similarity * 100) }}%</span>
          </span>
        </template>
      </div>

      <div class="dc-mm-header__right">
        <div v-if="mode === 'subject'" class="dc-mm-ttl-pick">
          <FdSelect v-model="draftGrantTtl" size="sm" :options="ttlOptions" />
        </div>

        <label class="dc-mm-sync-toggle" title="保存后立即通过 HMAC 协议同步到对应子后台">
          <FdSwitch v-model="syncImmediately" size="sm" />
          <span>立即同步</span>
        </label>

        <button
          type="button"
          class="dc-mm-drawer-toggle"
          :class="{ 'is-collapsed': rolePanelCollapsed }"
          @click="rolePanelCollapsed = !rolePanelCollapsed"
        >
          <span>
            {{ mode === 'subject' ? `角色池 (${subjectSummary.rolesCount}/${topology.roleTemplates.length})` : '角色配置' }}
          </span>
          <ChevronDown v-if="rolePanelCollapsed" :size="13" />
          <ChevronUp v-else :size="13" />
        </button>

        <FdButton
          variant="primary"
          size="sm"
          :disabled="saving || (mode === 'subject' ? !selectedUsername : (!draftRoleKey.trim() || !draftRoleName.trim()))"
          @click="submitSave"
        >
          <Save :size="13" />
          <span>
            {{ saving ? '保存中…' : (mode === 'subject' ? '保存账号权限' : `保存角色 (${draftRolePerms.size})`) }}
          </span>
        </FdButton>
      </div>
    </header>

    <!-- Single Unified Backend Scope Bar + Collapsible Horizontal Tiled Role Drawer -->
    <section v-if="mode === 'subject'" class="dc-mm-scope-strip">
      <div class="dc-mm-role-tabs" role="tablist" aria-label="切换后台（同步联动角色池与导图）">
        <button
          type="button"
          class="dc-mm-role-tab"
          :class="{ 'is-active': activeSpokeFilter === '' }"
          @click="activeSpokeFilter = ''"
        >
          全部后台 ({{ topology.roleTemplates.length }})
        </button>
        <button
          v-for="spoke in topology.spokes"
          :key="`scope:${spoke.nodeKey}`"
          type="button"
          class="dc-mm-role-tab"
          :class="{ 'is-active': activeSpokeFilter === spoke.nodeKey }"
          @click="activeSpokeFilter = spoke.nodeKey"
        >
          {{ shortSpokeLabel(spoke.nodeKey) }} ({{ (roleTemplatesBySpoke.get(spoke.nodeKey) || []).length }})
        </button>
      </div>

      <div v-show="!rolePanelCollapsed" class="dc-mm-role-bar__tools">
        <div class="dc-mm-role-search">
          <Search :size="12" class="dc-mm-search__icon" />
          <input
            v-model="roleSearchQuery"
            type="text"
            class="dc-mm-search__input"
            placeholder="筛选角色名称 / Key…"
          />
        </div>
        <button
          type="button"
          class="dc-mm-mini-btn"
          :class="{ 'is-active': roleOnlyChecked }"
          @click="roleOnlyChecked = !roleOnlyChecked"
        >
          仅看已选 ({{ subjectSummary.rolesCount }})
        </button>
      </div>
    </section>

    <section v-show="!rolePanelCollapsed" class="dc-mm-role-drawer">
      <!-- Subject Mode: Searchable Multi-Column Tiled Role Matrix -->
      <template v-if="mode === 'subject'">
        <div v-if="filteredTiledRoles.length === 0" class="dc-mm-role-empty">
          没有匹配的角色模板
        </div>
        <div v-else class="dc-mm-role-grid">
          <label
            v-for="tpl in filteredTiledRoles"
            :key="`${tpl.nodeKey}:${tpl.roleKey}`"
            class="dc-mm-role-tile"
            :class="{ 'is-checked': draftSubjectRoles[tpl.nodeKey]?.has(tpl.roleKey) }"
            :title="`${tpl.roleName} (${tpl.roleKey}) · ${shortSpokeLabel(tpl.nodeKey)}`"
          >
            <input
              type="checkbox"
              class="dc-mm-role-tile__cb"
              :checked="draftSubjectRoles[tpl.nodeKey]?.has(tpl.roleKey)"
              @change="toggleSubjectRole(tpl.nodeKey, tpl.roleKey)"
            />
            <span class="dc-mm-role-tile__name">{{ tpl.roleName }}</span>
            <span v-if="!activeSpokeFilter" class="dc-mm-role-tile__spoke">
              {{ shortSpokeLabel(tpl.nodeKey) }}
            </span>
            <span v-if="tpl.userCount === 0" class="dc-mm-badge dc-mm-badge--zombie">0人</span>
            <button
              type="button"
              class="dc-mm-role-tile__edit"
              title="编辑此角色模板"
              @click.prevent="selectRoleToEdit(tpl)"
            >
              <Pencil :size="11" />
            </button>
          </label>
        </div>
      </template>

      <!-- Role Template Editor Mode: Horizontal Form + Tiled Role Switcher -->
      <template v-else>
        <div class="dc-mm-role-form-row">
          <div class="dc-mm-inline-field">
            <label>角色 Key</label>
            <FdInput v-model="draftRoleKey" size="sm" :disabled="!isCreatingRole" placeholder="例如 ua_senior_buyer" />
          </div>
          <div class="dc-mm-inline-field">
            <label>角色名称</label>
            <FdInput v-model="draftRoleName" size="sm" placeholder="例如 海外高级买量" />
          </div>
          <div class="dc-mm-inline-field dc-mm-inline-field--wide">
            <label>职责说明</label>
            <FdInput v-model="draftRoleDesc" size="sm" placeholder="简述适用岗位与权限边界" />
          </div>
        </div>

        <div class="dc-mm-role-grid dc-mm-role-grid--picker">
          <button
            v-for="tpl in (roleTemplatesBySpoke.get(selectedRoleNodeKey) || [])"
            :key="`edit:${tpl.roleKey}`"
            type="button"
            class="dc-mm-role-tile dc-mm-role-tile--btn"
            :class="{ 'is-checked': !isCreatingRole && selectedRoleKey === tpl.roleKey }"
            @click="selectRoleToEdit(tpl)"
          >
            <span class="dc-mm-role-tile__name">{{ tpl.roleName }}</span>
            <span class="dc-mm-role-tile__spoke">{{ tpl.permissions.length }} 项</span>
          </button>
        </div>
      </template>
    </section>

    <!-- Full-Width Interactive Mind-Map Canvas -->
    <div
      ref="viewportRef"
      class="dc-mm-canvas"
      :class="{ 'is-dragging': dragging, 'is-sort-mode': sortMode }"
      @pointerdown="handleCanvasPointerDown"
      @wheel="handleWheel"
    >
      <!-- Floating Top Toolbar: Search + Switches + Fine Zoom Slider -->
      <div class="dc-mm-toolbar">
        <div class="dc-mm-search">
          <Search :size="12" class="dc-mm-search__icon" />
          <input
            v-model="searchQuery"
            type="text"
            class="dc-mm-search__input"
            placeholder="搜索菜单 / 权限…"
          />
        </div>

        <button
          type="button"
          class="dc-mm-tool-btn"
          :class="{ 'is-active': onlyLit }"
          title="仅展示已授权或显式拒绝的路径"
          @click="onlyLit = !onlyLit"
        >
          <Eye :size="12" />
          <span>仅看已授权</span>
        </button>

        <!-- Sliding Switch: Expand All <-> Collapse to Groups -->
        <label class="dc-mm-switch-pill" title="关闭可一键收起到一级分组，开启则展开全部菜单大格子">
          <FdSwitch v-model="allExpanded" size="sm" />
          <span>{{ allExpanded ? '已全展开' : '已收起到组' }}</span>
        </label>

        <!-- Sliding Switch: Drag-to-Sort Mode (default OFF = drag anywhere to pan) -->
        <label
          class="dc-mm-switch-pill"
          :class="{ 'is-active': sortMode }"
          title="默认关闭：按住任意位置拖拽移动画布；开启后：拖拽格子内菜单可调整顺序"
        >
          <ArrowUpDown :size="12" />
          <span>菜单排序</span>
          <FdSwitch v-model="sortMode" size="sm" />
        </label>

        <!-- Low-Sensitivity Zoom Bar + Range Progress Slider -->
        <div class="dc-mm-zoom">
          <button
            type="button"
            class="dc-mm-icon-btn"
            title="微幅缩小 (-4%)"
            aria-label="缩小画布"
            @click="zoomBy(-0.04)"
          >
            <Minus :size="12" />
          </button>
          <input
            type="range"
            class="dc-mm-zoom__slider"
            :min="Math.round(MIN_SCALE * 100)"
            :max="Math.round(MAX_SCALE * 100)"
            step="1"
            :value="scalePercent"
            :style="{ '--dc-slider-pct': `${sliderProgressPercent}%` }"
            aria-label="画布缩放进度条"
            @input="handleZoomSliderInput"
          />
          <button
            type="button"
            class="dc-mm-icon-btn"
            title="微幅放大 (+4%)"
            aria-label="放大画布"
            @click="zoomBy(0.04)"
          >
            <Plus :size="12" />
          </button>
          <button
            type="button"
            class="dc-mm-zoom__pct"
            title="点击恢复 100% 原始缩放"
            @click="resetZoomOneToOne"
          >
            {{ scalePercent }}%
          </button>
          <button
            type="button"
            class="dc-mm-icon-btn"
            title="一屏全览适配"
            aria-label="一屏全览适配"
            @click="fitView"
          >
            <Focus :size="12" />
          </button>
          <button
            type="button"
            class="dc-mm-icon-btn"
            title="刷新拓扑"
            aria-label="刷新拓扑"
            @click="emit('refresh')"
          >
            <RotateCcw :size="12" />
          </button>
        </div>
      </div>

      <!-- Legend Bar -->
      <div class="dc-mm-legend">
        <span class="dc-mm-legend__item"><i class="dc-mm-dot dc-mm-dot--role" />角色点亮</span>
        <span class="dc-mm-legend__item"><i class="dc-mm-dot dc-mm-dot--grant" />额外特批</span>
        <span class="dc-mm-legend__item"><i class="dc-mm-dot dc-mm-dot--deny" />显式拒绝</span>
        <span class="dc-mm-legend__item"><i class="dc-mm-dot dc-mm-dot--none" />未授权</span>
        <span class="dc-mm-legend__tip">
          {{ sortMode ? '排序模式已开启：拖拽大格子内的菜单即可调整顺序' : '按住任意处拖拽或双指滑动移动画布 · 点击「读/写/导/敏」开关权限（右键拒绝）' }}
        </span>
      </div>

      <!-- Transformed World (SVG Edges + HTML Nodes & Wrapped Cluster Boxes) -->
      <div
        class="dc-mm-world"
        :style="{
          width: `${layout.bounds.width}px`,
          height: `${layout.bounds.height}px`,
          transform: `translate(${panX}px, ${panY}px) scale(${scale})`
        }"
      >
        <svg
          class="dc-mm-edges"
          :width="layout.bounds.width"
          :height="layout.bounds.height"
        >
          <path
            v-for="edge in layout.edges"
            :key="edge.id"
            :d="edge.path"
            class="dc-mm-edge"
            :class="{
              'is-lit': edge.lit,
              'is-grant': edge.extraGrant,
              'is-denied': edge.denied
            }"
          />
        </svg>

        <template v-for="node in layout.nodes" :key="node.id">
          <!-- Multi-Column Wrapped Menu Cluster Box (XMind 大格子) -->
          <div
            v-if="node.kind === 'cluster'"
            class="dc-mm-cluster"
            :class="{
              'is-lit': node.lit,
              'is-denied': node.hasDeny && !node.lit,
              'is-matched': node.matched
            }"
            :style="{
              left: `${node.x}px`,
              top: `${node.y}px`,
              width: `${node.width}px`,
              height: `${node.height}px`
            }"
          >
            <div
              v-if="node.clusterHasHeader"
              class="dc-mm-cluster__head"
              title="点击切换此子菜单组全部权限"
              @click="handleNodeClick(node)"
            >
              <span class="dc-mm-cluster__head-title">↳ {{ node.label }}</span>
              <span class="dc-mm-node__ratio">{{ node.grantedCount }}/{{ node.totalLeafCount }}</span>
            </div>

            <div
              class="dc-mm-cluster__grid"
              :style="{ gridTemplateColumns: `repeat(${node.clusterCols || 1}, ${node.clusterCellWidth || 246}px)` }"
            >
              <div
                v-for="item in (node.clusterItems || [])"
                :key="item.id"
                class="dc-mm-cluster-cell"
                :class="{
                  'is-lit': item.lit,
                  'is-all': item.allGranted,
                  'is-denied': item.hasDeny && !item.lit,
                  'is-matched': item.matched,
                  'is-sortable': sortMode,
                  'is-drag-over': dragOverSortKey === item.id
                }"
                :draggable="sortMode"
                :title="sortMode ? `拖拽排序：${item.label}` : `${item.label} (${item.menuKey}) · 点击切换整项权限`"
                @click="handleClusterItemClick(item, $event)"
                @dragstart="handleCellDragStart(item, $event)"
                @dragover="handleCellDragOver(item, $event)"
                @dragleave="handleCellDragLeave(item)"
                @drop="handleCellDrop(node, item, $event)"
                @dragend="handleCellDragEnd"
              >
                <GripVertical v-if="sortMode" :size="12" class="dc-mm-sort-grip" />
                <span class="dc-mm-cluster-cell__label">{{ item.label }}</span>

                <div class="dc-mm-inline-caps" @click.stop>
                  <button
                    v-for="leaf in item.inlineLeaves"
                    :key="leaf.id"
                    type="button"
                    class="dc-mm-inline-pill"
                    :class="[
                      `is-state-${leaf.state}`,
                      `is-cap-${leaf.capability}`,
                      { 'is-matched': leaf.matched }
                    ]"
                    :title="capabilityFullTitle(leaf)"
                    @click="handleInlineLeafClick(item.nodeKey, leaf, $event)"
                    @contextmenu="handleInlineLeafContextMenu(item.nodeKey, leaf, $event)"
                  >
                    <span>{{ capabilityShortText(leaf.capability) }}</span>
                  </button>
                </div>

                <button
                  v-if="item.hasChildren"
                  type="button"
                  class="dc-mm-cell-branch-btn"
                  :title="item.childCollapsed ? '展开子菜单大格子' : '收起子菜单大格子'"
                  @click="toggleCollapse(item.id, $event)"
                >
                  <template v-if="item.childCollapsed">+{{ item.childCount }}</template>
                  <ChevronRight v-else :size="11" class="is-open" />
                </button>
              </div>
            </div>
          </div>

          <!-- Standard Tree Nodes (Root / Spoke / Group) — Full Names Without Ellipsis -->
          <div
            v-else
            class="dc-mm-node"
            :class="[
              `dc-mm-node--${node.kind}`,
              {
                'is-lit': node.lit,
                'is-all': node.allGranted,
                'is-denied': node.hasDeny && !node.lit,
                'is-matched': node.matched
              }
            ]"
            :style="{
              left: `${node.x}px`,
              top: `${node.y}px`,
              width: `${node.width}px`,
              height: `${node.height}px`
            }"
            :title="node.sublabel || node.label"
            @click="handleNodeClick(node)"
          >
            <ShieldCheck v-if="node.kind === 'root'" :size="15" class="dc-mm-node__icon" />
            <Sparkles v-else-if="node.kind === 'spoke'" :size="13" class="dc-mm-node__icon" />

            <span class="dc-mm-node__label">{{ node.label }}</span>

            <span class="dc-mm-node__ratio">
              {{ node.grantedCount }}/{{ node.totalLeafCount }}
            </span>

            <button
              v-if="node.childCount > 0"
              type="button"
              class="dc-mm-collapse-btn"
              :title="node.collapsed ? '展开子节点' : '收起子节点'"
              @click="toggleCollapse(node.id, $event)"
            >
              <template v-if="node.collapsed">+{{ node.hiddenChildCount || node.childCount }}</template>
              <ChevronRight v-else :size="11" class="is-open" />
            </button>
          </div>
        </template>
      </div>
    </div>
  </section>
</template>

<style scoped src="./DeckCorePermissionMindMap.css"></style>
