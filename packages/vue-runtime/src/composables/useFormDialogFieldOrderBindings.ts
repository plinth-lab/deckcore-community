import type { FlowDeskField, FlowDeskFieldOrderValue } from '../schema/types'

/** Exposes field-order runtime bindings without moving request/cache ownership into the dialog view. */
export function useFormDialogFieldOrderBindings(runtime: Record<string, any>) {
  return {
    load: (field: FlowDeskField) => runtime.load(field),
    value: (field: FlowDeskField): FlowDeskFieldOrderValue => runtime.value(field),
    tableName: (field: FlowDeskField) => runtime.tableName(field),
    sections: (field: FlowDeskField) => runtime.sections(field),
    ungrouped: (field: FlowDeskField) => runtime.ungrouped(field),
    grouped: (field: FlowDeskField) => runtime.grouped(field),
    ungroupedIndex: (field: FlowDeskField) => runtime.ungroupedIndex(field),
    groupOriginalIndex: (field: FlowDeskField, index: number) => runtime.groupOriginalIndex(field, index),
    setValue: (field: FlowDeskField, value: unknown) => runtime.setValue(field, value),
    normalize: (value: unknown, fallback = '') => runtime.normalize(value, fallback),
    summary: (field: FlowDeskField) => runtime.summary(field),
    itemKey: (item: { id?: string | number; field_key: string }) => runtime.itemKey(item),
    toggleSection: (field: FlowDeskField, index: number) => runtime.toggleSection(field, index)
  }
}
