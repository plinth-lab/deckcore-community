<template>
  <div
    v-if="mode !== 'detail' && (cancelVisible || submitVisible)"
    class="fd-form-dialog__footer"
    :class="{ 'fd-form-embedded__footer': embedded }"
  >
    <FdButton v-if="cancelVisible" :disabled="submitting" @click="actions.resetFormState()">重置</FdButton>
    <FdButton
      v-if="lookup"
      class="fd-form-lookup__button"
      :loading="lookupState.status === 'loading'"
      :disabled="loading || submitting || Boolean(loadingError)"
      @click="actions.runFormLookup()"
    >
      <Search :size="13" aria-hidden="true" />
      <span>{{ lookup.buttonLabel || '查询' }}</span>
    </FdButton>
    <FdButton
      v-if="submitVisible"
      variant="primary"
      :loading="submitting"
      :disabled="loading || submitting || Boolean(loadingError) || lookupSubmitDisabled"
      @click="actions.submit()"
    >{{ submitLabel }}</FdButton>
  </div>
</template>

<script setup lang="ts">
import { Search } from 'lucide-vue-next'
import { FdButton } from '../../ui'
import type { FlowDeskFormLookup } from '../../schema/types'

export interface DeckCoreFormFooterActions {
  resetFormState: () => void
  runFormLookup: () => void | Promise<void>
  submit: () => void
  startResize: (event: PointerEvent) => void
}

defineProps<{
  mode: 'edit' | 'detail'
  embedded: boolean
  cancelVisible: boolean
  submitVisible: boolean
  submitLabel: string
  loading: boolean
  submitting?: boolean
  loadingError: string
  lookup?: FlowDeskFormLookup
  lookupState: { status: string }
  lookupSubmitDisabled: boolean
  actions: DeckCoreFormFooterActions
}>()
</script>
