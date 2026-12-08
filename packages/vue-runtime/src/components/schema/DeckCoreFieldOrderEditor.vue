<template>
  <div class="fd-field-order" :data-fd-field-order-key="fieldKey">
    <div class="fd-field-order__toolbar">{{ summary }}</div>
    <div v-if="value.sections.length === 0" class="fd-field-order__empty">
      请选择表名后加载字段
    </div>
    <div v-else class="fd-field-order__columns">
      <section
        class="fd-field-order__panel fd-field-order__panel--ungrouped"
        @dragover.prevent="setOverSection(ungroupedIndex)"
        @drop.prevent.stop="dropFieldToSection(ungroupedIndex)"
      >
        <header class="fd-field-order__section-header">
          <strong>未分组</strong>
          <span>{{ ungrouped.fields.length }} 个字段</span>
        </header>
        <div class="fd-field-order__fields">
          <FieldOrderItem
            v-for="(item, itemIndex) in ungrouped.fields"
            :key="itemKey(item)"
            :item="item"
            :index="itemIndex"
            :section-index="ungroupedIndex"
            :drag="drag"
            :disabled="disabled"
            @start="startFieldDrag"
            @over="setOverField"
            @drop="dropField"
            @end="clearDrag"
          />
          <div class="fd-field-order__drop-zone">拖到这里移出分组</div>
        </div>
      </section>
      <div class="fd-field-order__groups">
        <section
          v-for="(section, groupedIndex) in groupedSections"
          :key="section.section_key"
          class="fd-field-order__section"
          :data-fd-field-order-section="section.section_key"
          draggable="true"
          @dragstart.stop="startSectionDrag(groupOriginalIndex(groupedIndex), $event)"
          @dragover.prevent="setOverSection(groupOriginalIndex(groupedIndex))"
          @drop.prevent.stop="dropSection(groupOriginalIndex(groupedIndex))"
        >
          <header class="fd-field-order__section-header fd-field-order__section-header--drop">
            <button type="button" class="fd-field-order__section-title" :data-fd-field-order-section-toggle="section.section_key" @click="toggleSection(groupOriginalIndex(groupedIndex))">
              <strong>{{ section.section_title }}</strong>
              <span>{{ section.fields.length }} 个字段</span>
            </button>
            <button type="button" class="fd-field-order__collapse" @click="toggleSection(groupOriginalIndex(groupedIndex))">
              {{ section.collapsed ? '展开' : '收起' }}
            </button>
          </header>
          <div
            v-if="!section.collapsed"
            class="fd-field-order__fields"
            @dragover.prevent="setOverSection(groupOriginalIndex(groupedIndex))"
            @drop.prevent.stop="dropFieldToSection(groupOriginalIndex(groupedIndex))"
          >
            <FieldOrderItem
              v-for="(item, itemIndex) in section.fields"
              :key="itemKey(item)"
              :item="item"
              :index="itemIndex"
              :section-index="groupOriginalIndex(groupedIndex)"
              :drag="drag"
              :disabled="disabled"
              @start="startFieldDrag"
              @over="setOverField"
              @drop="dropField"
              @end="clearDrag"
            />
            <div class="fd-field-order__drop-zone">拖到这里移入 {{ section.section_title }}</div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, reactive, defineComponent, h, type PropType } from 'vue'
import type { FlowDeskFieldOrderItem, FlowDeskFieldOrderSection, FlowDeskFieldOrderValue } from '../../schema/types'

type DragState = {
  type: '' | 'section' | 'field'
  sectionIndex: number
  fieldIndex: number
  overSectionIndex: number
  overFieldIndex: number
}

const props = defineProps<{
  fieldKey: string
  value: FlowDeskFieldOrderValue
  summary: string
  disabled: boolean
}>()

const emit = defineEmits<{ 'update:value': [value: FlowDeskFieldOrderValue] }>()
const drag = reactive<DragState>({ type: '', sectionIndex: -1, fieldIndex: -1, overSectionIndex: -1, overFieldIndex: -1 })
const sectionList = computed(() => props.value.sections || [])
const ungroupedIndex = computed(() => sectionList.value.findIndex(section => section.section_key === ''))
const ungrouped = computed<FlowDeskFieldOrderSection>(() => sectionList.value[ungroupedIndex.value] || {
  section_key: '', section_title: '未分组', collapsed: false, fields: []
})
const groupedSections = computed(() => sectionList.value.filter(section => section.section_key !== ''))

function cloneValue(): FlowDeskFieldOrderValue {
  return JSON.parse(JSON.stringify(props.value)) as FlowDeskFieldOrderValue
}

function itemKey(item: FlowDeskFieldOrderItem) { return String(item.id ?? item.field_key) }
function groupOriginalIndex(groupedIndex: number) {
  const key = groupedSections.value[groupedIndex]?.section_key
  return sectionList.value.findIndex(section => section.section_key === key)
}
function setOverSection(sectionIndex: number) {
  drag.overSectionIndex = sectionIndex
  drag.overFieldIndex = -1
}
function setOverField(sectionIndex: number, fieldIndex: number) {
  drag.overSectionIndex = sectionIndex
  drag.overFieldIndex = fieldIndex
}
function startSectionDrag(sectionIndex: number, event: DragEvent) {
  if (props.disabled) { event.preventDefault(); return }
  drag.type = 'section'; drag.sectionIndex = sectionIndex; drag.fieldIndex = -1
  setOverSection(sectionIndex)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function startFieldDrag(sectionIndex: number, fieldIndex: number, event: DragEvent) {
  if (props.disabled) { event.preventDefault(); return }
  drag.type = 'field'; drag.sectionIndex = sectionIndex; drag.fieldIndex = fieldIndex
  setOverField(sectionIndex, fieldIndex)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function dropSection(sectionIndex: number) {
  if (drag.type !== 'section' || drag.sectionIndex < 0 || drag.sectionIndex === sectionIndex) { clearDrag(); return }
  const next = cloneValue()
  const [moved] = next.sections.splice(drag.sectionIndex, 1)
  if (moved) next.sections.splice(sectionIndex, 0, moved)
  emit('update:value', next); clearDrag()
}
function dropField(sectionIndex: number, fieldIndex: number) {
  if (drag.type !== 'field') { clearDrag(); return }
  const next = cloneValue()
  const source = next.sections[drag.sectionIndex]
  const target = next.sections[sectionIndex]
  const moved = source?.fields.splice(drag.fieldIndex, 1)[0]
  if (!source || !target || !moved) { clearDrag(); return }
  moved.section_key = target.section_key; moved.section_title = target.section_title
  target.fields.splice(Math.max(0, Math.min(fieldIndex, target.fields.length)), 0, moved)
  emit('update:value', next); clearDrag()
}
function dropFieldToSection(sectionIndex: number) {
  const target = sectionList.value[sectionIndex]
  dropField(sectionIndex, target?.fields.length || 0)
}
function toggleSection(sectionIndex: number) {
  const next = cloneValue()
  const section = next.sections[sectionIndex]
  if (!section) return
  section.collapsed = !section.collapsed
  emit('update:value', next)
}
function clearDrag() {
  drag.type = ''; drag.sectionIndex = -1; drag.fieldIndex = -1; drag.overSectionIndex = -1; drag.overFieldIndex = -1
}

const FieldOrderItem = defineComponent({
  name: 'FlowDeskFieldOrderItem',
  props: {
    item: { type: Object as PropType<FlowDeskFieldOrderItem>, required: true },
    index: { type: Number, required: true },
    sectionIndex: { type: Number, required: true },
    drag: { type: Object as PropType<DragState>, required: true },
    disabled: { type: Boolean, required: true }
  },
  emits: ['start', 'over', 'drop', 'end'],
  setup(itemProps, { emit: itemEmit }) {
    return () => h('article', {
      class: ['fd-field-order__field', {
        'fd-field-order__field--drag-over': itemProps.drag.type === 'field'
          && itemProps.drag.overSectionIndex === itemProps.sectionIndex
          && itemProps.drag.overFieldIndex === itemProps.index
      }],
      'data-fd-field-order-field': itemProps.item.field_key,
      draggable: true,
      onDragstart: (event: DragEvent) => itemEmit('start', itemProps.sectionIndex, itemProps.index, event),
      onDragover: (event: DragEvent) => { event.preventDefault(); itemEmit('over', itemProps.sectionIndex, itemProps.index) },
      onDrop: (event: DragEvent) => { event.preventDefault(); itemEmit('drop', itemProps.sectionIndex, itemProps.index) },
      onDragend: () => itemEmit('end')
    }, [
      h('button', { type: 'button', class: 'fd-field-order__drag-handle', disabled: itemProps.disabled, 'aria-label': '拖拽字段' }, '⋮⋮'),
      h('div', { class: 'fd-field-order__field-main' }, [
        h('strong', itemProps.item.field_label || itemProps.item.field_key),
        h('span', itemProps.item.field_key)
      ]),
      h('span', { class: 'fd-field-order__component' }, itemProps.item.component || '-')
    ])
  }
})
</script>

<style scoped>
.fd-field-order { display: grid; gap: 8px; width: 100%; max-height: min(58vh, 620px); min-width: 0; overflow: auto; padding-right: 2px; overscroll-behavior: none; }
.fd-field-order__toolbar { position: sticky; top: 0; z-index: 3; display: flex; align-items: center; min-height: 32px; padding: 6px 8px; border: 1px solid var(--fd-soft-border); border-radius: 6px; color: #46566c; background: #f8fafc; font-size: 13px; }
.fd-field-order__columns { display: grid; grid-template-columns: minmax(260px, 38%) minmax(0, 1fr); align-items: start; gap: 12px; }
.fd-field-order__panel, .fd-field-order__groups { min-width: 0; }
.fd-field-order__panel { border: 1px solid var(--fd-soft-border); border-radius: 6px; background: #fff; overflow: hidden; }
.fd-field-order__groups { display: grid; gap: 8px; }
.fd-field-order__empty { padding: 18px; border: 1px dashed var(--fd-soft-border); border-radius: 6px; color: #8a94a6; text-align: center; }
.fd-field-order__section { display: grid; min-width: 0; border: 1px solid var(--fd-soft-border); border-radius: 6px; background: #fff; overflow: hidden; }
.fd-field-order__section-header { display: grid; grid-template-columns: 30px minmax(0, 1fr) 52px; align-items: center; gap: 6px; padding: 7px 8px; background: #f7f9fc; }
.fd-field-order__section-title, .fd-field-order__collapse { min-width: 0; border: 0; background: transparent; cursor: pointer; text-align: left; }
.fd-field-order__section-title { display: grid; gap: 1px; }
.fd-field-order__section-title strong, .fd-field-order__field-main strong { min-width: 0; color: #26354a; font-size: 13px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.fd-field-order__section-title span, .fd-field-order__field-main span, .fd-field-order__component { color: #8a94a6; font-size: 12px; line-height: 18px; }
.fd-field-order__collapse { color: #4b6b9f; font-size: 12px; text-align: right; }
.fd-field-order__fields { display: grid; gap: 6px; padding: 8px; }
.fd-field-order__field { display: grid; grid-template-columns: 28px minmax(0, 1fr) 88px; align-items: center; gap: 8px; min-width: 0; padding: 7px 8px; border: 1px solid #e5ebf3; border-radius: 5px; background: #fff; }
.fd-field-order__field--drag-over { border-color: #3b82f6; background: #f5f9ff; box-shadow: inset 0 2px 0 #3b82f6; }
.fd-field-order__drag-handle { width: 24px; height: 24px; border: 0; border-radius: 4px; background: transparent; color: #7b8798; cursor: grab; line-height: 1; }
.fd-field-order__drag-handle:disabled { cursor: not-allowed; opacity: .4; }
.fd-field-order__field-main { min-width: 0; display: grid; gap: 1px; }
.fd-field-order__component { min-width: 0; padding: 2px 6px; border-radius: 4px; background: #f1f5f9; text-align: center; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.fd-field-order__drop-zone { padding: 8px; border: 1px dashed #cbd5e1; border-radius: 5px; color: #7b8798; background: #f8fafc; font-size: 12px; text-align: center; }
</style>
