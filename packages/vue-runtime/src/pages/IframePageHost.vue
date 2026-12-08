<template>
  <div class="fd-iframe-page">
    <iframe
      v-if="src"
      :src="src"
      class="fd-iframe-page__frame"
      frameborder="0"
      referrerpolicy="same-origin"
    />
    <div v-else class="fd-iframe-page__empty">页面地址为空</div>
  </div>
</template>

<script setup lang="ts">
/* Legacy iframe pages are an explicit compatibility boundary and do not share schema-page state. */
import { computed } from 'vue'
import type { FlowDeskTabItem } from '../components/layout/types'

defineOptions({ name: 'IframePageHost' })

const props = defineProps<{
  tab?: FlowDeskTabItem
}>()

const src = computed(() => props.tab?.iframeUrl || '')
</script>

<style scoped>
.fd-iframe-page {
  height: 100%;
  min-height: 0;
  overflow: hidden;
  background: #fff;
}

.fd-iframe-page__frame {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
  background: #fff;
}

.fd-iframe-page__empty {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  color: var(--fd-text-muted, #64748b);
  font-size: 13px;
}
</style>
