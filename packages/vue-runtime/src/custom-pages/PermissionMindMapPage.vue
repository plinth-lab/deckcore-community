<script setup lang="ts">
/**
 * Custom page host for DeckCore's Mind-Map Permission Studio (`deckcore.permission-mindmap`).
 * Loads federated node/menu/role/subject topology from Hub API and persists role or subject updates.
 */
import { onMounted, ref } from 'vue'
import DeckCorePermissionMindMap, {
  type MindMapSaveRolePayload,
  type MindMapSaveSubjectPayload
} from '../components/permission/DeckCorePermissionMindMap.vue'
import type { MindMapTopology } from '../services/permissionMindMap'
import { requestJson, flowDeskErrorMessage } from '../services/http'
import { flowDeskMessage } from '../services/flowDeskAlert'

const loading = ref(false)
const saving = ref(false)
const topology = ref<MindMapTopology>({
  title: '磐台全网权限拓扑',
  spokes: [],
  roleTemplates: [],
  subjects: []
})

const CAPABILITY_LABELS: Record<string, string> = {
  read: '只读',
  write: '写入',
  export: '导出',
  sensitive: '敏感'
}

/** Normalize snake_case or nested root.nodes backend payloads cleanly into MindMapTopology. */
function normalizeTopology(raw: Record<string, unknown>): MindMapTopology {
  const rootObj = (raw.root && typeof raw.root === 'object') ? (raw.root as Record<string, unknown>) : null
  const rawNodes = Array.isArray(raw.spokes)
    ? raw.spokes
    : (Array.isArray(raw.nodes)
      ? raw.nodes
      : (Array.isArray(rootObj?.nodes) ? rootObj.nodes : []))

  const spokes = rawNodes.map((item: any) => ({
    nodeKey: String(item.nodeKey || item.node_key || ''),
    nodeName: String(item.nodeName || item.node_name || item.name || item.nodeKey || item.node_key || ''),
    healthTag: item.healthTag || item.health_tag,
    healthLabel: item.healthLabel || item.health_label,
    groups: (Array.isArray(item.groups) ? item.groups : []).map((g: any, gIdx: number) => ({
      groupKey: String(g.groupKey || g.group_key || g.name || `group-${gIdx}`),
      label: String(g.label || g.group_label || g.name || '功能模块'),
      menus: (Array.isArray(g.menus) ? g.menus : []).map((m: any) => ({
        menuKey: String(m.menuKey || m.menu_key || m.menu_id || ''),
        label: String(m.label || m.menu_label || m.name || m.menuKey || m.menu_id || ''),
        path: m.path || m.route_path,
        leaves: (Array.isArray(m.leaves) ? m.leaves : []).map((l: any) => {
          const cap = String(l.capability || l.name || 'read') as 'read' | 'write' | 'export' | 'sensitive'
          return {
            permKey: String(l.permKey || l.perm_key || ''),
            capability: cap,
            label: String(l.label || CAPABILITY_LABELS[cap] || cap)
          }
        })
      }))
    }))
  }))

  const rawRoles = Array.isArray(raw.roleTemplates)
    ? raw.roleTemplates
    : (Array.isArray(raw.roles) ? raw.roles : [])
  const roleTemplates = rawRoles.map((r: any) => ({
    nodeKey: String(r.nodeKey || r.node_key || ''),
    roleKey: String(r.roleKey || r.role_key || ''),
    roleName: String(r.roleName || r.role_name || r.roleKey || ''),
    description: String(r.description || ''),
    source: String(r.source || 'hub_custom'),
    permissions: Array.isArray(r.permissions) ? r.permissions.map(String) : [],
    userCount: Number(r.userCount ?? r.user_count ?? 0),
    status: Number(r.status ?? 1)
  }))

  const rawSubjects = Array.isArray(raw.subjects) ? raw.subjects : []
  const subjectMap = new Map<string, {
    username: string
    nickname: string
    email: string
    status: number
    bindings: Array<{
      nodeKey: string
      roles: string[]
      extraGrants: string[]
      extraDenies: string[]
      expiresAt: string
    }>
  }>()

  for (const s of rawSubjects as any[]) {
    const uname = String(s.username || s.subject_key || '')
    if (!uname) {
      continue
    }
    let entry = subjectMap.get(uname)
    if (!entry) {
      entry = {
        username: uname,
        nickname: String(s.nickname || uname),
        email: String(s.email || ''),
        status: Number(s.status ?? 1),
        bindings: []
      }
      subjectMap.set(uname, entry)
    }
    if (Array.isArray(s.bindings)) {
      for (const b of s.bindings) {
        entry.bindings.push({
          nodeKey: String(b.nodeKey || b.node_key || ''),
          roles: Array.isArray(b.roles) ? b.roles.map(String) : [],
          extraGrants: Array.isArray(b.extraGrants || b.extra_grants) ? (b.extraGrants || b.extra_grants).map(String) : [],
          extraDenies: Array.isArray(b.extraDenies || b.extra_denies) ? (b.extraDenies || b.extra_denies).map(String) : [],
          expiresAt: b.expiresAt || b.expires_at || b.data_scope?.extra_grants_expires_at
            ? String(b.expiresAt || b.expires_at || b.data_scope?.extra_grants_expires_at)
            : ''
        })
      }
    } else if (s.node_key || s.nodeKey) {
      entry.bindings.push({
        nodeKey: String(s.nodeKey || s.node_key || ''),
        roles: Array.isArray(s.roles) ? s.roles.map(String) : [],
        extraGrants: Array.isArray(s.extraGrants || s.extra_grants) ? (s.extraGrants || s.extra_grants).map(String) : [],
        extraDenies: Array.isArray(s.extraDenies || s.extra_denies) ? (s.extraDenies || s.extra_denies).map(String) : [],
        expiresAt: s.expiresAt || s.expires_at || s.data_scope?.extra_grants_expires_at
          ? String(s.expiresAt || s.expires_at || s.data_scope?.extra_grants_expires_at)
          : ''
      })
    }
  }

  return {
    title: String(raw.title || rootObj?.name || '磐台全网权限拓扑'),
    spokes,
    roleTemplates,
    subjects: Array.from(subjectMap.values())
  }
}

function toUnixTimestamp(raw: string): number | null {
  const trimmed = (raw || '').trim()
  if (!trimmed) {
    return null
  }
  if (/^\d+$/.test(trimmed)) {
    const num = Number(trimmed)
    return Number.isFinite(num) && num > 0 ? num : null
  }
  const ms = Date.parse(trimmed)
  return Number.isFinite(ms) && ms > 0 ? Math.floor(ms / 1000) : null
}

async function loadTopology() {
  loading.value = true
  try {
    const data = await requestJson<Record<string, unknown>>('/api/hub/permissions/mindmap')
    topology.value = normalizeTopology(data)
  } catch (err) {
    flowDeskMessage.error(flowDeskErrorMessage(err, '加载权限拓扑失败'))
  } finally {
    loading.value = false
  }
}

async function handleSaveRole(payload: MindMapSaveRolePayload) {
  saving.value = true
  try {
    const res = await requestJson<Record<string, unknown>>('/api/hub/permissions/mindmap/save-role', {
      method: 'POST',
      body: {
        node_key: payload.nodeKey,
        role_key: payload.roleKey,
        role_name: payload.roleName,
        description: payload.description,
        permissions: payload.permissions,
        ...(typeof payload.status === 'number' ? { status: payload.status } : {}),
        sync_immediately: payload.syncImmediately ? 1 : 0
      }
    })
    const warnings = Array.isArray((res as any).warnings) ? (res as any).warnings : []
    const warningText = warnings.length
      ? warnings.map((w: any) => `与角色 ${w.role_key} 相似度 ${Math.round(Number(w.similarity || 0) * 100)}%`).join('；')
      : String((res as any).similarityWarning || (res as any).similarity_warning || '')
    flowDeskMessage.success(warningText ? `角色已保存（角色膨胀预警：${warningText}）` : '角色权限已保存并同步')
    await loadTopology()
  } catch (err) {
    flowDeskMessage.error(flowDeskErrorMessage(err, '保存角色权限失败'))
  } finally {
    saving.value = false
  }
}

let pendingSubjectSaves = 0

async function handleSaveSubject(payload: MindMapSaveSubjectPayload) {
  pendingSubjectSaves += 1
  saving.value = true
  try {
    await requestJson('/api/hub/permissions/mindmap/save-subject', {
      method: 'POST',
      body: {
        subject_key: payload.username,
        username: payload.username,
        node_key: payload.nodeKey,
        roles: payload.roles,
        extra_grants: payload.extraGrants,
        extra_denies: payload.extraDenies,
        expires_at: toUnixTimestamp(payload.expiresAt),
        preserve_expiry: payload.preserveExpiry === true ? 1 : 0,
        sync_immediately: payload.syncImmediately ? 1 : 0
      }
    })
  } catch (err) {
    flowDeskMessage.error(flowDeskErrorMessage(err, `保存节点 ${payload.nodeKey} 授权失败`))
  } finally {
    pendingSubjectSaves -= 1
    if (pendingSubjectSaves <= 0) {
      pendingSubjectSaves = 0
      saving.value = false
      flowDeskMessage.success(`账号 ${payload.username} 跨节点授权已更新`)
      await loadTopology()
    }
  }
}

onMounted(() => {
  void loadTopology()
})
</script>

<template>
  <div class="dc-mindmap-page">
    <DeckCorePermissionMindMap
      :topology="topology"
      :loading="loading"
      :saving="saving"
      @save-role="handleSaveRole"
      @save-subject="handleSaveSubject"
      @refresh="loadTopology"
    />
  </div>
</template>

<style scoped>
.dc-mindmap-page {
  width: 100%;
  height: 100%;
  min-height: 0;
  display: flex;
}
</style>
