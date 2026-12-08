<script setup lang="ts">
/**
 * `@flowdesk/ui` 交互式组件展厅自定义页包装器。
 *
 * 延迟加载 `FdComponentShowcase`，避免将全量展厅代码打入首屏入口 Chunk。
 */
import { defineAsyncComponent } from 'vue'

const FdComponentShowcase = defineAsyncComponent(() => import('../components/showcase/FdComponentShowcase.vue'))

defineOptions({ name: 'UiShowcasePage' })
</script>

<template>
  <FdComponentShowcase />
</template>
