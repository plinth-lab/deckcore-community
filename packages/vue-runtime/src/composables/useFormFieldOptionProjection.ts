import type { FlowDeskField, FlowDeskOption, FlowDeskOptionSortMode, FlowDeskSharedLookupSource } from '../schema/types'
import type { CascadingOptionIndex, CascadingOptionLevel } from '../services/cascadingOptions'

export interface FormFieldOptionProjectionContext {
  values: Record<string, unknown>
  optionRevision: { value: number }
  pinOrder: (fieldKey: string, options: FlowDeskOption[]) => FlowDeskOption[]
  sortOptions?: (options: FlowDeskOption[], mode?: FlowDeskOptionSortMode) => FlowDeskOption[]
  normalizeItems: (items: unknown) => FlowDeskOption[]
  fieldOptionsForValues: (field: FlowDeskField, values: Record<string, unknown>) => FlowDeskOption[]
  sharedSource: (field: FlowDeskField) => FlowDeskSharedLookupSource | null
  sharedLevels: (source: FlowDeskSharedLookupSource) => CascadingOptionLevel[]
  sharedIndex: (field: FlowDeskField, levels: CascadingOptionLevel[]) => CascadingOptionIndex
  cascadingOptions: (
    index: CascadingOptionIndex,
    fieldKey: string,
    values: Record<string, unknown>,
    levels: CascadingOptionLevel[]
  ) => FlowDeskOption[]
  cache: Record<string, FlowDeskOption[]>
  cacheKey: (api: string, dependencies?: string[], values?: Record<string, unknown>, includeDependencies?: boolean) => string
  leaf: (options: FlowDeskOption[]) => FlowDeskOption[]
  splitValue: (value: unknown) => unknown[]
  isEmpty: (value: unknown) => boolean
}

/** Projects ordinary field options without owning remote loading, lookup state, or value writes. */
export function useFormFieldOptionProjection(context: FormFieldOptionProjectionContext) {
  function rawOptions(field: FlowDeskField) {
    if (field.flowdeskFieldConfig?.option_filter_rules?.length) {
      return context.fieldOptionsForValues(field, context.values)
    }
    const rawStaticItems = Array.isArray(field.options) ? field.options : (field.options?.items || [])
    const staticOptions = context.normalizeItems(rawStaticItems)
    if (staticOptions.length) return staticOptions

    const source = context.sharedSource(field)
    if (source) {
      const levels = context.sharedLevels(source)
      return context.cascadingOptions(
        context.sharedIndex(field, levels),
        field.key,
        context.values,
        levels
      )
    }
    if (field.optionsApi) {
      return context.cache[context.cacheKey(
        field.optionsApi,
        field.options?.dependsOn,
        {},
        field.options?.remoteOnDependencyChange === true
      )] || []
    }
    return []
  }

  function options(field: FlowDeskField) {
    const projected = rawOptions(field)
    if (!projected.length) return projected
    void context.optionRevision.value
    const sorted = context.sortOptions ? context.sortOptions(projected, field.optionSort) : projected
    return context.pinOrder(field.key, sorted)
  }

  function selectionRows(field: FlowDeskField) {
    return context.leaf(options(field))
  }

  function selectionColumns(field: FlowDeskField) {
    return field.selectionTable?.columns || []
  }

  function selectedValues(field: FlowDeskField): (string | number)[] {
    const current = context.values[field.key]
    return context.splitValue(current)
      .filter(value => !context.isEmpty(value) && (typeof value === 'string' || typeof value === 'number')) as (string | number)[]
  }

  return { rawOptions, options, selectionRows, selectionColumns, selectedValues }
}
