<template>
  <div class="fd-notify-page">
    <div class="fd-notify-page__header">
      <div class="fd-notify-page__title-group">
        <h2 class="fd-notify-page__title">消息中心</h2>
        <FdTag size="sm" :tone="unreadCount > 0 ? 'danger' : 'neutral'">
          未读 {{ unreadCount }} 条
        </FdTag>
      </div>
      <div class="fd-notify-page__actions">
        <FdCheckbox
          :model-value="unreadOnly"
          label="仅看未读"
          @update:model-value="unreadOnly = $event === true; loadList()"
        />
        <div class="fd-notify-page__sync-control">
          <FdCheckbox
            :model-value="feishuSync"
            label="飞书同步通知"
            :disabled="savingPrefs || !feishuBound"
            @update:model-value="onFeishuSyncChange"
          />
          <span
            v-if="!feishuBound"
            class="fd-notify-page__sync-hint"
          >
            请先绑定飞书账号后再开启同步
          </span>
        </div>
        <FdButton size="sm" class="fd-refresh-btn" :loading="loading" @click="loadList">
          刷新
        </FdButton>
        <FdButton size="sm" variant="secondary" :disabled="unreadCount === 0" @click="markAllRead">
          全部已读
        </FdButton>
      </div>
    </div>

    <div v-if="loadError" class="fd-notify-page__load-error" role="alert">
      <AlertTriangle :size="15" aria-hidden="true" />
      <span class="fd-notify-page__load-error-text">{{ loadError }}</span>
      <FdButton size="sm" variant="secondary" @click="loadList">重试</FdButton>
    </div>

    <div class="fd-notify-page__filters">
      <FdRadioGroup
        v-model="categoryFilter"
        variant="button"
        size="sm"
        :options="CATEGORY_FILTER_OPTIONS"
      />
      <span class="fd-notify-page__count">共 {{ filteredItems.length }} 条消息</span>
    </div>

    <div class="fd-notify-page__table-wrap" :class="{ 'is-loading': loading }">
      <table class="fd-notify-page__table">
        <thead>
          <tr>
            <th style="width: 64px; text-align: center">状态</th>
            <th style="width: 96px; text-align: center">分类</th>
            <th style="width: 210px">标题</th>
            <th>消息内容</th>
            <th style="width: 96px">来源</th>
            <th style="width: 156px">时间</th>
            <th style="width: 130px; text-align: center">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!filteredItems.length">
            <td colspan="7" class="fd-notify-page__empty-cell">
              {{ emptyTableText }}
            </td>
          </tr>
          <tr v-for="row in filteredItems" :key="row.id">
            <td style="text-align: center">
              <span class="fd-notify-page__dot" :class="{ 'is-unread': !row.is_read }" />
            </td>
            <td style="text-align: center">
              <FdTag size="sm" :tone="categoryTagTone(row.category)">
                {{ categoryLabel(row.category) }}
              </FdTag>
            </td>
            <td>
              <strong :class="{ 'fd-notify-page__read-text': row.is_read }">{{ row.title }}</strong>
            </td>
            <td>
              <div class="fd-notify-page__content">{{ row.content }}</div>
            </td>
            <td>{{ row.sender }}</td>
            <td>{{ row.created_at }}</td>
            <td style="text-align: center">
              <div class="fd-notify-page__row-ops">
                <FdButton v-if="row.link_type" variant="link" size="sm" @click="openTarget(row)">
                  前往处理
                </FdButton>
                <FdButton v-if="!row.is_read" variant="ghost" size="sm" @click="markOneRead(row.id)">
                  已读
                </FdButton>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onActivated, onMounted, ref } from 'vue'
import { AlertTriangle } from '@lucide/vue'
import { FdButton, FdCheckbox, FdRadioGroup, FdTag } from '../ui'
import { flowDeskErrorMessage, requestJson } from '../services/http'
import { flowDeskMessage } from '../services/flowDeskAlert'

defineOptions({ name: 'NotificationCenterPage' })

const CATEGORY_FILTER_OPTIONS = [
  { label: '全部', value: '' },
  { label: '数据导出', value: 'export' },
  { label: '权限审批', value: 'export_access' },
  { label: '文档', value: 'doc' },
  { label: '任务', value: 'task' },
  { label: '系统', value: 'system' }
]

interface NotificationRow {
  id: number
  category: string
  title: string
  content: string
  link_type: string
  link_target: string
  is_read: boolean
  sender: string
  created_at: string
}

const loading = ref(false)
const loadError = ref('')
const unreadOnly = ref(false)
const categoryFilter = ref('')
const feishuSync = ref(false)
const feishuBound = ref(false)
const savingPrefs = ref(false)
const items = ref<NotificationRow[]>([])
const unreadCount = ref(0)

const filteredItems = computed(() => {
  if (!categoryFilter.value) return items.value
  return items.value.filter((x) => x.category === categoryFilter.value)
})

const emptyTableText = computed(() => {
  if (loading.value) {
    return '加载中...'
  }
  if (loadError.value) {
    return '消息加载失败，请点击上方「重试」'
  }
  return '暂无站内消息'
})

function categoryLabel(cat: string): string {
  const map: Record<string, string> = {
    doc: '文档',
    export: '数据导出',
    export_access: '权限审批',
    task: '任务',
    system: '系统'
  }
  return map[cat] || '通知'
}

function categoryTagTone(cat: string): 'primary' | 'success' | 'warning' | 'neutral' {
  if (cat === 'doc') return 'primary'
  if (cat === 'export') return 'success'
  if (cat === 'export_access' || cat === 'task') return 'warning'
  return 'neutral'
}

function broadcastUnread(count: number) {
  window.dispatchEvent(new CustomEvent('flowdesk:unread-change', { detail: { count } }))
}

async function loadList() {
  loading.value = true
  loadError.value = ''
  try {
    const data = await requestJson<{
      items?: NotificationRow[]
      unread_count?: number
      feishu_sync?: boolean
      feishu_bound?: boolean
    }>('/api/flowdesk/notifications/list', {
      params: { unread_only: unreadOnly.value ? 1 : 0, limit: 80 }
    })
    items.value = Array.isArray(data?.items) ? data.items : []
    unreadCount.value = Number(data?.unread_count || 0)
    feishuBound.value = !!data?.feishu_bound
    feishuSync.value = feishuBound.value && !!data?.feishu_sync
    broadcastUnread(unreadCount.value)
  } catch (err) {
    loadError.value = flowDeskErrorMessage(err, '加载站内消息失败，请稍后重试')
  } finally {
    loading.value = false
  }
}

function onFeishuSyncChange(value: unknown) {
  if (!feishuBound.value) {
    flowDeskMessage.warning('请先绑定飞书账号后再开启同步')
    return
  }
  feishuSync.value = value === true
  void toggleFeishuSync()
}

async function toggleFeishuSync() {
  if (!feishuBound.value) {
    feishuSync.value = false
    flowDeskMessage.warning('请先绑定飞书账号后再开启同步')
    return
  }
  const prev = !feishuSync.value
  savingPrefs.value = true
  try {
    await requestJson('/api/flowdesk/notifications/prefs', {
      method: 'POST',
      body: { feishu_sync: feishuSync.value }
    })
    flowDeskMessage.success(feishuSync.value ? '已开启飞书同步通知' : '已关闭飞书同步通知')
  } catch (_err) {
    feishuSync.value = prev
    flowDeskMessage.error('保存飞书同步设置失败')
  } finally {
    savingPrefs.value = false
  }
}

async function markOneRead(id: number) {
  try {
    const data = await requestJson<{
      items?: NotificationRow[]
      unread_count?: number
    }>('/api/flowdesk/notifications/read', {
      method: 'POST',
      body: { id, unread_only: unreadOnly.value ? 1 : 0, limit: 80 }
    })
    items.value = Array.isArray(data?.items) ? data.items : items.value
    unreadCount.value = Number(data?.unread_count || 0)
    broadcastUnread(unreadCount.value)
  } catch (err) {
    flowDeskMessage.error(flowDeskErrorMessage(err, '标记消息已读失败'))
  }
}

async function markAllRead() {
  try {
    const data = await requestJson<{
      items?: NotificationRow[]
      unread_count?: number
    }>('/api/flowdesk/notifications/read', {
      method: 'POST',
      body: { all: true, unread_only: unreadOnly.value ? 1 : 0, limit: 80 }
    })
    items.value = Array.isArray(data?.items) ? data.items : items.value
    unreadCount.value = Number(data?.unread_count || 0)
    broadcastUnread(unreadCount.value)
    flowDeskMessage.success('已全部标为已读')
  } catch (err) {
    flowDeskMessage.error(flowDeskErrorMessage(err, '全部标记已读失败'))
  }
}

async function openTarget(row: NotificationRow) {
  if (!row.is_read) {
    await markOneRead(row.id)
  }
  window.dispatchEvent(new CustomEvent('flowdesk:notification-navigate', {
    detail: { linkType: row.link_type, linkTarget: row.link_target }
  }))
}

let initialMounted = false
onMounted(() => {
  initialMounted = true
  void loadList()
})

onActivated(() => {
  if (initialMounted) {
    initialMounted = false
    return
  }
  void loadList()
})
</script>

<style scoped>
.fd-notify-page {
  display: flex;
  flex-direction: column;
  height: 100%;
  padding: 16px 20px;
  background: var(--fd-page-backdrop, var(--fd-bg-canvas, #f6f8fa));
  color: var(--fd-text-primary, #1f2937);
  box-sizing: border-box;
  gap: 12px;
  overflow: hidden;
}

.fd-notify-page__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  background: var(--fd-surface-card, var(--fd-bg-surface, #ffffff));
  border: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
  border-radius: 8px;
  padding: 12px 16px;
}

.fd-notify-page__title-group {
  display: flex;
  align-items: center;
  gap: 10px;
}

.fd-notify-page__title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: var(--fd-text-primary, #1f2937);
}

.fd-notify-page__actions {
  display: flex;
  align-items: center;
  gap: 12px;
}

.fd-notify-page__sync-control {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fd-notify-page__sync-hint {
  font-size: 11px;
  line-height: 1.4;
  color: var(--fd-warning-strong, #b45309);
  white-space: nowrap;
}

.fd-notify-page__load-error {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border: 1px solid var(--fd-danger-soft, #fecaca);
  border-radius: 6px;
  background: var(--fd-danger-soft, #fef2f2);
  color: var(--fd-danger, #b91c1c);
  font-size: 12px;
}

.fd-notify-page__load-error-text {
  flex: 1;
  min-width: 0;
}

.fd-notify-page__filters {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.fd-notify-page__count {
  font-size: 12px;
  color: var(--fd-text-muted, #6b7280);
}

.fd-notify-page__table-wrap {
  background: var(--fd-surface-card, var(--fd-bg-surface, #ffffff));
  border: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
  border-radius: 8px;
  padding: 12px;
  flex: 1;
  min-height: 0;
  overflow: auto;
}

.fd-notify-page__table-wrap.is-loading {
  opacity: 0.72;
}

.fd-notify-page__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
  color: var(--fd-text-primary, #1f2937);
}

.fd-notify-page__table th,
.fd-notify-page__table td {
  padding: 8px 10px;
  border: 1px solid var(--fd-border-subtle, #e5e7eb);
  text-align: left;
  vertical-align: top;
}

.fd-notify-page__table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: var(--fd-table-header-bg, #f8fafc);
  color: var(--fd-table-header-text, #475569);
  font-weight: 600;
}

.fd-notify-page__table tbody tr:nth-child(even) {
  background: var(--fd-table-stripe-bg, #fafbfc);
}

.fd-notify-page__table tbody tr:hover {
  background: var(--fd-table-hover-bg, #f1f5f9);
}

.fd-notify-page__empty-cell {
  text-align: center !important;
  color: var(--fd-text-muted, #9ca3af);
  padding: 36px 12px !important;
}

.fd-notify-page__dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--fd-border-strong, #d1d5db);
}

.fd-notify-page__dot.is-unread {
  background: var(--fd-danger, #ef4444);
}

.fd-notify-page__read-text {
  font-weight: 500;
  color: var(--fd-text-secondary, #4b5563);
}

.fd-notify-page__content {
  white-space: pre-wrap;
  line-height: 1.5;
  color: var(--fd-text-secondary, #374151);
}

.fd-notify-page__row-ops {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
</style>
