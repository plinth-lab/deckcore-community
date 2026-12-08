<template>
  <FdDrawer
    :open="visible"
    title="站内消息通知"
    size="420px"
    @update:open="$emit('update:visible', $event)"
  >
    <div class="fd-notify">
      <div class="fd-notify__toolbar">
        <div class="fd-notify__toolbar-checks">
          <FdCheckbox
            :model-value="unreadOnly"
            label="仅看未读"
            @update:model-value="unreadOnly = $event === true; loadList()"
          />
          <span :title="feishuBound ? '开启后站内消息同步发到飞书' : '请先在「数据导出」页绑定飞书账号'">
            <FdCheckbox
              :model-value="feishuSync"
              label="飞书同步通知"
              :disabled="savingPrefs"
              @update:model-value="feishuSync = $event === true; toggleFeishuSync()"
            />
          </span>
        </div>
        <div class="fd-notify__toolbar-actions">
          <FdButton size="sm" class="fd-refresh-btn" :loading="loading" @click="loadList">
            刷新
          </FdButton>
          <FdButton
            size="sm"
            variant="secondary"
            :disabled="unreadCount === 0"
            data-fd-notify-read-all
            @click="markAllRead"
          >
            全部已读
          </FdButton>
        </div>
      </div>

      <div v-if="!items.length" class="fd-notify__empty">
        {{ unreadOnly ? '暂无未读消息' : '暂无站内消息' }}
      </div>

      <div v-else class="fd-notify__list">
        <div
          v-for="item in items"
          :key="item.id"
          class="fd-notify__item"
          :class="{ 'is-unread': !item.is_read }"
          data-fd-notify-item
          @click="handleItemClick(item)"
        >
          <div class="fd-notify__item-head">
            <div class="fd-notify__item-title-wrap">
              <span v-if="!item.is_read" class="fd-notify__dot" />
              <FdTag size="sm" :tone="categoryTagTone(item.category)">
                {{ categoryLabel(item.category) }}
              </FdTag>
              <strong class="fd-notify__item-title">{{ item.title }}</strong>
            </div>
            <span class="fd-notify__time">{{ item.created_at }}</span>
          </div>
          <div class="fd-notify__item-body">{{ item.content }}</div>
        </div>
      </div>
    </div>
  </FdDrawer>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { FdButton, FdCheckbox, FdDrawer, FdTag } from '../../ui'
import { requestJson } from '../../services/http'

export interface FlowDeskNotificationItem {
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

const props = defineProps<{
  visible: boolean
}>()

const emit = defineEmits<{
  (event: 'update:visible', value: boolean): void
  (event: 'unread-change', count: number): void
  (event: 'navigate', payload: { linkType: string; linkTarget: string }): void
}>()

const loading = ref(false)
const unreadOnly = ref(false)
const feishuSync = ref(false)
const feishuBound = ref(false)
const savingPrefs = ref(false)
const items = ref<FlowDeskNotificationItem[]>([])
const unreadCount = ref(0)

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

async function loadList() {
  loading.value = true
  try {
    const data = await requestJson<{
      items?: FlowDeskNotificationItem[]
      unread_count?: number
      feishu_sync?: boolean
      feishu_bound?: boolean
    }>('/api/flowdesk/notifications/list', {
      params: { unread_only: unreadOnly.value ? 1 : 0, limit: 30 }
    })
    items.value = Array.isArray(data?.items) ? data.items : []
    unreadCount.value = Number(data?.unread_count || 0)
    feishuSync.value = !!data?.feishu_sync
    feishuBound.value = !!data?.feishu_bound
    emit('unread-change', unreadCount.value)
  } finally {
    loading.value = false
  }
}

async function toggleFeishuSync() {
  savingPrefs.value = true
  try {
    await requestJson('/api/flowdesk/notifications/prefs', {
      method: 'POST',
      body: { feishu_sync: feishuSync.value }
    })
  } finally {
    savingPrefs.value = false
  }
}

async function markAllRead() {
  const data = await requestJson<{
    items?: FlowDeskNotificationItem[]
    unread_count?: number
  }>('/api/flowdesk/notifications/read', {
    method: 'POST',
    body: { all: true }
  })
  items.value = Array.isArray(data?.items) ? data.items : []
  unreadCount.value = Number(data?.unread_count || 0)
  emit('unread-change', unreadCount.value)
}

async function handleItemClick(item: FlowDeskNotificationItem) {
  if (!item.is_read) {
    const data = await requestJson<{
      items?: FlowDeskNotificationItem[]
      unread_count?: number
    }>('/api/flowdesk/notifications/read', {
      method: 'POST',
      body: { id: item.id }
    })
    items.value = Array.isArray(data?.items) ? data.items : items.value
    unreadCount.value = Number(data?.unread_count || 0)
    emit('unread-change', unreadCount.value)
  }
  if (item.link_type) {
    emit('update:visible', false)
    emit('navigate', { linkType: item.link_type, linkTarget: item.link_target })
  }
}

watch(
  () => props.visible,
  (open) => {
    if (open) {
      void loadList()
    }
  },
  { immediate: true }
)
</script>

<style scoped>
.fd-notify {
  display: flex;
  flex-direction: column;
  gap: 12px;
  height: 100%;
}

.fd-notify__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: 10px;
  border-bottom: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
}

.fd-notify__toolbar-actions {
  display: flex;
  gap: 8px;
}

.fd-notify__empty {
  padding: 40px 12px;
  text-align: center;
  color: var(--fd-text-muted, #9ca3af);
  font-size: 13px;
}

.fd-notify__list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  overflow-y: auto;
  flex: 1;
}

.fd-notify__item {
  padding: 10px 12px;
  border: 1px solid var(--fd-glass-border, var(--fd-border-subtle, #e5e7eb));
  border-radius: 8px;
  background: var(--fd-surface-card, var(--fd-bg-surface, #ffffff));
  cursor: pointer;
  transition: background-color 0.15s ease, border-color 0.15s ease;
}

.fd-notify__item:hover {
  background: var(--fd-bg-subtle, #f9fafb);
}

.fd-notify__item.is-unread {
  background: var(--fd-primary-soft, #f0f7ff);
  border-color: color-mix(in srgb, var(--fd-primary, #0b8579) 34%, var(--fd-border-subtle, #e5e7eb));
}

.fd-notify__item.is-unread:hover {
  background: color-mix(in srgb, var(--fd-primary, #0b8579) 18%, var(--fd-bg-surface, #ffffff));
  border-color: color-mix(in srgb, var(--fd-primary, #0b8579) 48%, var(--fd-border-subtle, #e5e7eb));
}

.fd-notify__item-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 6px;
}

.fd-notify__item-title-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.fd-notify__dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--fd-danger, #ef4444);
  flex-shrink: 0;
}

.fd-notify__item-title {
  font-size: 13px;
  color: var(--fd-text-primary, #1f2937);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-notify__time {
  font-size: 11px;
  color: var(--fd-text-muted, #9ca3af);
  flex-shrink: 0;
}

.fd-notify__item-body {
  font-size: 12px;
  color: var(--fd-text-secondary, #4b5563);
  line-height: 1.5;
  white-space: pre-wrap;
}
</style>
