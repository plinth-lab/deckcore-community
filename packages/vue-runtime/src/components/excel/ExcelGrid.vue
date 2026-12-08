<template>
  <StructuredRowsGridTemplate v-bind="$attrs">
    <template v-for="(_, slotName) in $slots" #[slotName]="slotProps">
      <slot :name="slotName" v-bind="slotProps || {}" />
    </template>
  </StructuredRowsGridTemplate>
</template>

<script setup lang="ts">
import StructuredRowsGrid from '../schema/StructuredRowsGrid.vue'

defineOptions({ inheritAttrs: false })
const StructuredRowsGridTemplate = StructuredRowsGrid as any
</script>
