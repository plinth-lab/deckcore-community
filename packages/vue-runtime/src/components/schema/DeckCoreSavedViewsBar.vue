<script setup lang="ts">
/**
 * Horizontal saved-view preset bar rendered above schema tables for one-click
 * filter/column/sort restoration and view management.
 */
import { computed, shallowRef, watch } from 'vue'
import { Bookmark, Copy, MoreHorizontal, Plus, RotateCcw, Star, Trash2 } from 'lucide-vue-next'
import { FdButton, FdInput, FdPopover } from '../../ui'
import type { FlowDeskSavedView } from '../../services/savedViews'

defineOptions({ name: 'DeckCoreSavedViewsBar' })

const props = defineProps<{
  pageKey: string
  views: FlowDeskSavedView[]
  activeViewId?: string | null
}>()

const emit = defineEmits<{
  select: [view: FlowDeskSavedView]
  'reset-default': []
  'save-current': [name: string]
  rename: [id: string, name: string]
  remove: [id: string]
  'copy-share': [view: FlowDeskSavedView]
}>()

const saveOpen = shallowRef(false)
const newName = shallowRef<string | number | undefined>('')
const managingId = shallowRef<string | null>(null)
const renameName = shallowRef<string | number | undefined>('')

const pageViews = computed(() => props.views.filter((view) => view.pageKey === props.pageKey))
const cleanName = computed(() => String(newName.value ?? '').trim())
const cleanRename = computed(() => String(renameName.value ?? '').trim())
const validNewName = computed(() => cleanName.value.length > 0 && cleanName.value.length <= 100)
const validRename = computed(() => cleanRename.value.length > 0 && cleanRename.value.length <= 100)

watch(
  () => props.pageKey,
  () => {
    saveOpen.value = false
    managingId.value = null
    newName.value = ''
  }
)

watch(pageViews, (views) => {
  if (!views.some((view) => view.id === managingId.value)) {
    managingId.value = null
  }
})

function saveCurrent() {
  if (!validNewName.value) {
    return
  }
  emit('save-current', cleanName.value)
  newName.value = ''
  saveOpen.value = false
}

function manage(view: FlowDeskSavedView, open: boolean) {
  if (open) {
    managingId.value = view.id
    renameName.value = view.name
  } else if (managingId.value === view.id) {
    managingId.value = null
  }
}

function renameView(id: string) {
  if (!validRename.value) {
    return
  }
  emit('rename', id, cleanRename.value)
  managingId.value = null
}

function removeView(id: string) {
  emit('remove', id)
  managingId.value = null
}

function copyShare(view: FlowDeskSavedView) {
  emit('copy-share', view)
  managingId.value = null
}
</script>

<template>
  <nav class="fd-saved-views" aria-label="视图预设">
    <span class="fd-saved-views__label">
      <Bookmark :size="15" aria-hidden="true" />
      视图预设
    </span>

    <div class="fd-saved-views__list" role="group" aria-label="已保存的视图">
      <span v-if="!pageViews.length" class="fd-saved-views__empty">保存常用筛选与列布局</span>

      <div
        v-for="view in pageViews"
        :key="view.id"
        class="fd-saved-views__pill"
        :class="{ 'is-active': activeViewId === view.id }"
      >
        <FdButton
          size="xs"
          variant="ghost"
          :aria-pressed="activeViewId === view.id"
          :title="view.name"
          @click="emit('select', view)"
        >
          <Star v-if="view.isDefault" :size="12" aria-label="默认视图" />
          <span class="fd-saved-views__name">{{ view.name }}</span>
        </FdButton>

        <FdPopover
          :open="managingId === view.id"
          align="start"
          :width="264"
          @update:open="manage(view, $event ?? false)"
        >
          <template #trigger>
            <FdButton size="xs" variant="ghost" :aria-label="`管理视图：${view.name}`">
              <MoreHorizontal :size="14" />
            </FdButton>
          </template>

          <form class="fd-saved-views__form" @submit.prevent="renameView(view.id)">
            <label class="fd-saved-views__field">
              视图名称
              <FdInput v-model="renameName" :maxlength="100" aria-label="视图名称" />
            </label>
            <FdButton native-type="submit" size="xs" variant="primary" :disabled="!validRename">
              重命名
            </FdButton>
          </form>

          <div class="fd-saved-views__actions">
            <FdButton size="xs" variant="ghost" @click="copyShare(view)">
              <Copy :size="14" />
              复制分享
            </FdButton>
            <FdButton size="xs" variant="ghost" class="fd-saved-views__remove" @click="removeView(view.id)">
              <Trash2 :size="14" />
              删除视图
            </FdButton>
          </div>
        </FdPopover>
      </div>
    </div>

    <div class="fd-saved-views__controls">
      <FdPopover v-model:open="saveOpen" align="end" :width="280">
        <template #trigger>
          <FdButton size="xs" variant="ghost">
            <Plus :size="14" />
            保存当前视图
          </FdButton>
        </template>

        <form class="fd-saved-views__form" @submit.prevent="saveCurrent">
          <label class="fd-saved-views__field">
            保存为新视图
            <FdInput
              v-model="newName"
              placeholder="例如：本周待处理"
              :maxlength="100"
              aria-label="新视图名称"
            />
          </label>
          <p class="fd-saved-views__hint">保存当前筛选、排序与列布局。</p>
          <FdButton native-type="submit" size="xs" variant="primary" :disabled="!validNewName">
            保存视图
          </FdButton>
        </form>
      </FdPopover>

      <FdButton size="xs" variant="ghost" @click="emit('reset-default')">
        <RotateCcw :size="14" />
        恢复默认
      </FdButton>
    </div>
  </nav>
</template>

<style scoped>
.fd-saved-views {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  min-width: 0;
  background: var(--fd-bg-surface, #ffffff);
  border: 1px solid var(--fd-border-subtle, #eaecf0);
  border-radius: 8px;
  color: var(--fd-text-primary, #182230);
  font-size: 12px;
}

.fd-saved-views__label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
  color: var(--fd-text-secondary, #475467);
  font-weight: 600;
}

.fd-saved-views__list {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: 1;
  min-width: 0;
  overflow-x: auto;
  padding: 3px 1px;
  scrollbar-width: thin;
}

.fd-saved-views__empty {
  white-space: nowrap;
  color: var(--fd-text-muted, #667085);
}

.fd-saved-views__pill {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  border: 1px solid var(--fd-border-default, #d0d5dd);
  border-radius: 999px;
  background: var(--fd-bg-subtle, #f8fafc);
  overflow: hidden;
}

.fd-saved-views__pill.is-active {
  border-color: var(--fd-primary, #2563eb);
  background: var(--fd-primary-soft, #eff6ff);
  color: var(--fd-primary, #2563eb);
}

.fd-saved-views__pill.is-active :deep(.fd-ui-button) {
  color: inherit;
}

.fd-saved-views__name {
  max-width: 160px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-saved-views__controls {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
  border-left: 1px solid var(--fd-border-subtle, #eaecf0);
  padding-left: 8px;
}

.fd-saved-views__form {
  display: grid;
  gap: 12px;
  color: var(--fd-text-primary, #182230);
}

.fd-saved-views__field {
  display: grid;
  gap: 8px;
  font-size: 12px;
  font-weight: 600;
}

.fd-saved-views__hint {
  margin: 0;
  color: var(--fd-text-muted, #667085);
  font-size: 12px;
  line-height: 1.5;
}

.fd-saved-views__actions {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px solid var(--fd-border-subtle, #eaecf0);
}

.fd-saved-views__remove {
  color: var(--fd-danger, #dc2626);
}

@media (max-width: 680px) {
  .fd-saved-views {
    flex-wrap: wrap;
    gap: 8px;
  }

  .fd-saved-views__list {
    flex-basis: calc(100% - 90px);
  }

  .fd-saved-views__controls {
    border-left: 0;
    padding-left: 0;
    margin-left: auto;
  }
}
</style>
