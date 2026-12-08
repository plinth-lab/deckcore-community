<script setup lang="ts">
/** Accessible step navigation with optional per-step content and explicit numeric values. */
import type { Component } from 'vue'
import {
  StepperRoot,
  StepperItem,
  StepperTrigger,
  StepperIndicator,
  StepperTitle,
  StepperDescription,
  StepperSeparator
} from 'reka-ui'
import { Check } from 'lucide-vue-next'
import { cn } from './lib/utils'

defineOptions({ name: 'FdStepper' })

/** A navigable step; omitted values use a one-based position. */
export interface FdStepItem {
  value?: number
  title: string
  description?: string
  icon?: Component
  disabled?: boolean
  completed?: boolean
}

const model = defineModel<number>({ default: 1 })
const {
  steps,
  orientation = 'horizontal',
  linear = false,
  compact = false
} = defineProps<{
  steps: readonly FdStepItem[]
  orientation?: 'horizontal' | 'vertical'
  linear?: boolean
  compact?: boolean
}>()

const emit = defineEmits<{
  change: [step: number]
}>()

function handleClick(item: FdStepItem, index: number, event: MouseEvent) {
  const step = item.value ?? index + 1
  // Reka handles mouse-down and keyboard; click also supports assistive activation.
  if (event.ctrlKey || item.disabled || (linear && step > model.value + 1)) return
  handleUpdate(step)
}

function handleUpdate(step: number | undefined) {
  if (step === undefined || step === model.value) return
  model.value = step
  emit('change', step)
}
</script>

<template>
  <div class="fd-ui-stepper text-[var(--fd-text-primary)] font-sans">
    <StepperRoot
      :model-value="model"
      :orientation="orientation"
      :linear="linear"
      :class="cn('flex gap-3', orientation === 'vertical' ? 'flex-col' : 'items-start')"
      @update:model-value="handleUpdate"
    >
      <StepperItem
        v-for="(item, index) in steps"
        :key="item.value ?? index + 1"
        v-slot="{ state }"
        :step="item.value ?? index + 1"
        :disabled="item.disabled"
        :completed="item.completed"
        :class="cn('group relative min-w-0 flex-1', orientation === 'vertical' && 'pb-3')"
      >
        <StepperTrigger
          @click="handleClick(item, index, $event)"
          :class="cn(
            'flex items-center gap-2 p-0 border-0 bg-transparent text-inherit text-left cursor-pointer',
            'rounded-[var(--fd-radius-md)] focus-visible:outline-none focus-visible:shadow-[var(--fd-focus-ring)]',
            'disabled:opacity-45 disabled:cursor-not-allowed'
          )"
        >
          <StepperIndicator
            :class="cn(
              'flex shrink-0 items-center justify-center rounded-full border border-solid border-[var(--fd-border-default)]',
              'bg-[var(--fd-bg-subtle)] text-[var(--fd-text-muted)]',
              compact ? 'w-6 h-6 text-xs' : 'w-8 h-8 text-sm',
              state === 'active' && 'border-[var(--fd-primary)] text-[var(--fd-primary)] bg-[var(--fd-primary-soft)]',
              state === 'completed' && 'border-transparent bg-[var(--fd-primary)] text-[var(--fd-primary-foreground)]'
            )"
          >
            <Check v-if="state === 'completed'" :size="14" aria-hidden="true" />
            <component
              :is="item.icon"
              v-else-if="item.icon"
              :size="14"
              aria-hidden="true"
            />
            <span v-else>{{ item.value ?? index + 1 }}</span>
          </StepperIndicator>
          <span class="min-w-0">
            <StepperTitle class="block text-[length:var(--fd-font-size-sm)] font-medium">
              {{ item.title }}
            </StepperTitle>
            <StepperDescription
              v-if="item.description && !compact"
              class="block mt-1 text-[length:var(--fd-font-size-xs)] text-[var(--fd-text-muted)]"
            >
              {{ item.description }}
            </StepperDescription>
          </span>
        </StepperTrigger>
        <StepperSeparator
          v-if="index < steps.length - 1"
          :class="cn(
            'bg-[var(--fd-border-default)] group-data-[state=completed]:bg-[var(--fd-primary)]',
            orientation === 'vertical' ? 'absolute left-4 top-9 bottom-0 w-px' : 'h-px mt-3 mr-3'
          )"
        />
      </StepperItem>
    </StepperRoot>
    <div v-if="$slots[`step-${model}`] || $slots.content" class="pt-4">
      <slot :name="`step-${model}`" :step="model">
        <slot name="content" :step="model" />
      </slot>
    </div>
  </div>
</template>
