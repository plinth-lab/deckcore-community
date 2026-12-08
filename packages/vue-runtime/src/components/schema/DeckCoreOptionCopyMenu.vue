<template>
  <Teleport :to="host || 'body'">
    <div
      v-if="visible"
      class="fd-floating-menu fd-option-copy-menu"
      :style="{ left: `${x}px`, top: `${y}px` }"
      @pointerdown.stop
      @mousedown.stop.prevent
      @click.stop
    >
      <button v-if="canPin" type="button" @click="actions.pin()">
        {{ pinned ? '取消置顶' : '置顶' }}
      </button>
      <button type="button" @click="actions.copy(value)">复制选项值</button>
      <button type="button" @click="actions.copy(label)">复制选项文案</button>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
export interface DeckCoreOptionCopyMenuActions {
  pin: () => void
  copy: (text: string) => void | Promise<void>
}

withDefaults(defineProps<{
  visible: boolean
  x: number
  y: number
  value: string
  label: string
  host?: HTMLElement | null
  canPin: boolean
  pinned: boolean
  actions: DeckCoreOptionCopyMenuActions
}>(), {
  host: null
})
</script>
