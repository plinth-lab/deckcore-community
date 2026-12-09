/** One selectable value; nested children turn the option list into a tree. */
export type FlowDeskOptionSortMode = 'none' | 'value_asc' | 'value_desc' | 'label_asc' | 'label_desc'

export interface FlowDeskOption {
  label: string
  value: string | number
  help?: string
  desc?: string
  field_key?: string
  field_label?: string
  table_name?: string
  field_kind?: string
  config_field_kind?: string
  source?: string
  scope_key?: string
  parent_json_field?: string[]
  json_field?: string
  additional_values?: Record<string, unknown>
  additionalValues?: Record<string, unknown>
  parentValue?: string | number
  disabled?: boolean
  color?: string
  children?: FlowDeskOption[]
}

/** Normalized option payload accepted from inline schema or remote APIs. */
export interface FlowDeskOptionItems {
  items?: FlowDeskOption[]
  defaultExpandedKeys?: Array<string | number>
  defaultExpandAll?: boolean
}

/** One field level populated from a shared multi-level lookup response. */
export interface FlowDeskSharedLookupLevel {
  fieldKey: string
  level: number
  valueField?: string
  labelField?: string
}

/** Shared option source fetched once and split across linked select fields in the browser. */
export interface FlowDeskSharedLookupSource {
  mode?: 'sharedLookup' | string
  key?: string
  fieldKey?: string
  levels?: FlowDeskSharedLookupLevel[]
  chunkSize?: number
  [key: string]: unknown
}

/** Option loading, caching, linkage and presentation contract for a field. */
export interface FlowDeskOptionConfig {
  type: 'fixed' | 'dynamic' | 'dict'
  items?: FlowDeskOption[]
  sourceTable?: string
  keyField?: string
  valueField?: string
  dictKey?: string
  whereClause?: string
  orderBy?: string
  cacheEnabled?: boolean
  cacheTTL?: number
  groupBy?: {
    parentField?: string
    dependsOn: string
    cascadeMode?: 'filter' | 'reset'
  }
}

/** Standard response for one option source, including optional chunk continuation. */
export interface FlowDeskOptionResponse {
  options: FlowDeskOption[]
  total: number
  fieldKey: string
  appliedDataScope?: {
    mode: 'all' | 'explicit' | 'none'
    allowedValues: Array<string | number>
    deniedValues: Array<string | number>
  }
}

/** Batch response keyed by requested field/source identity. */
export interface FlowDeskBatchOptionResponse {
  fields: Record<string, FlowDeskOption[]>
  total: number
}

/** Search-control schema and its structured server-filter semantics. */
export interface FlowDeskFilter {
  key: string
  label?: string
  type: string
  /** Week UI for a dateRange; values remain dates and do not change dimensions. */
  datePicker?: 'week'
  placeholder?: string | string[]
  width?: number | string
  span?: number
  colspan?: number
  hint?: string
  help?: string
  defaultValue?: unknown
  step?: number | string
  /** Clear operations restore defaultValue immediately when enabled. */
  forceDefault?: boolean
  options?: FlowDeskOption[] | FlowDeskOptionItems
  optionsApi?: string
  /** Internal framework marker for independent, generated table option sources. */
  optionSessionCache?: boolean
  /** Server-derived source and authorization identity; API URL still authorizes each fetch. */
  optionIdentity?: string
  frontendCacheApi?: boolean
  deferRemoteOptions?: boolean
  remoteOnOpen?: boolean
  dependsOn?: string[]
  remoteOnDependencyChange?: boolean
  optionPinning?: {
    enabled: boolean
    limit: number
  }
  optionSort?: FlowDeskOptionSortMode
  optionPanel?: {
    maxWidth?: number
  }
  optionSource?: {
    mode: 'sharedLookup' | string
    key?: string
    fieldKey?: string
    levels?: Array<{
      fieldKey: string
      level: number
      valueField?: string
      labelField?: string
    }>
    chunkSize?: number
    /** Load the first chunk only; the dropdown-open event resumes the remainder. */
    lazyRender?: boolean
  }
  min?: number
  max?: number
  multiple?: boolean
  selectAll?: boolean
  submitAllSelectedValues?: boolean
  filterable?: boolean
  virtualThreshold?: number
  operator?: string
  match?: {
    operator?: 'exact' | 'like' | string
    likeMode?: 'contains' | 'prefix' | 'suffix' | 'manual' | string
  }
  multi?: {
    enabled?: boolean
    mode?: 'auto' | 'in' | 'likeOr' | string
    separators?: string[]
    negationPrefix?: string
  }
  tree?: {
    defaultExpandedKeys?: Array<string | number>
    defaultExpandAll?: boolean
  }
  defaultExpandedKeys?: Array<string | number>
  defaultExpandAll?: boolean
  reportGranularity?: {
    target: string
    default: 'day' | 'week' | 'month'
    items: Array<{
      value: 'day' | 'week' | 'month'
      label: string
      dimensionKey: string
    }>
  }
  layout?: {
    breakAfter?: boolean
  }
}

/** Table column display, export, sorting and cell-action contract. */
export interface FlowDeskColumn {
  key: string
  title: string
  type: string
  format?: 'value' | 'label' | '[value]label' | 'value-label'
  reportRole?: 'dimension' | 'metric'
  width?: number
  maxWidth?: number
  emptyValue?: string
  fixed?: 'left' | 'right'
  copyable?: boolean
  align?: 'left' | 'center' | 'right'
  action?: string
  cellAction?: {
    type: 'switch' | 'select' | 'edit'
    action: string
    field: string
    options?: FlowDeskOptionItems
    optionsApi?: string
  }
  actions?: string[]
  inlineActionLimit?: number
  hint?: string
  help?: string
  options?: FlowDeskOption[] | FlowDeskOptionItems
  optionsApi?: string
  /** Internal framework marker for independent, generated table option sources. */
  optionSessionCache?: boolean
  /** Server-derived source and authorization identity; API URL still authorizes each fetch. */
  optionIdentity?: string
  frontendCacheApi?: boolean
  display?: {
    mode?: 'optionLabel' | 'raw' | string
    template?: string
  }
  detail?: {
    mode?: 'auto' | 'json' | string
  }
  tag?: {
    typeField?: string
    maxVisible?: number
  }
  export?: {
    enabled: boolean
    format: 'text' | 'number' | 'money' | 'dateTime' | 'plainText'
  }
  sort?: {
    empty: 'first' | 'last' | 'natural'
    multiLine: 'plainText' | 'firstLine'
  }
  html?: {
    mode: 'trusted'
    sanitize: boolean
  }
  metricLines?: Record<string, string>
}

/** Values submitted by an inline edit/select/switch action. */
export interface FlowDeskCellActionPayload {
  actionKey: string
  columnKey: string
  field: string
  value: unknown
  row: Record<string, unknown>
}

/** User-selected export column projected from a visible table column. */
export interface FlowDeskExportColumn {
  key: string
  title: string
  type: string
  export?: FlowDeskColumn['export']
}

/** Structured link value rendered without trusting raw HTML. */
export interface FlowDeskLinkCellValue {
  url: string
  text: string | number
}

/** Structured image value; raw HTML is never accepted for image cells. */
export interface FlowDeskImageCellValue {
  src: string
  alt?: string
}

/** Structured media preview value supporting video, cover/image and optional detail link. */
export interface FlowDeskMediaCellValue {
  video: string
  image: string
  detailUrl: string
  needManageId: string
  alt: string
  width?: number
  height?: number
  duration?: number
  size?: number
}

/** Persistable row height, density and viewport layout preferences. */
export interface DeckCoreTableLayout {
  /** Auto-sized columns default to 300px; explicit and user widths take priority. */
  autoWidthMax?: number
  multiline?: {
    enabled: boolean
    preserveEmptyLines: boolean
    rowHeightBy: 'maxLineCount'
    verticalAlignRest: 'middle'
    lineHeight: number
    minLines: number
    maxLines: number
    overflow: 'expand' | 'clip'
  }
}

/** Fixed-column policy applied by the virtual and ordinary table renderers. */
export interface DeckCoreTableFreeze {
  columns?: {
    left: number
    right?: number
    lockReorder: boolean
    lockVisibility?: boolean
  }
  rows?: {
    top: number
    lockDrag: boolean
  }
}

/** Server-selected empty result copy; omitted responses keep the standard table empty state. */
export interface FlowDeskEmptyState {
  title: string
  description?: string
}

/** Toolbar/row/batch action including permission-pruned submit and form metadata. */
export interface FlowDeskAction {
  key: string
  label: string
  scope: 'toolbar' | 'row' | 'batch'
  style?: 'default' | 'primary' | 'danger'
  type?: 'default' | 'export' | 'detail' | 'command' | 'navigate' | 'formExt' | 'formExtExport'
  exportFormat?: 'excel' | 'csv' | string
  permission?: string
  form?: string
  defaults?: Record<string, unknown>
  recordQuery?: Record<string, unknown>
  api?: string
  previewApi?: string
  preview?: boolean
  submit?: {
    method: string
    permission: string
  }
  confirm?: {
    title: string
    message: string
  }
  idempotencyField?: string
  reload?: boolean
  enabled?: boolean
  requiresSelection?: boolean
  disabledReason?: string
  formExt?: {
    jsonFields?: string[]
    groups?: Record<string, string>
    schemaApi?: string
  }
  navigation?: {
    tabField: string
    filtersField: string
    replaceFilters?: boolean
    autoSearch?: boolean
  }
  audit?: {
    operation: string
    includeFilters: boolean
    includeSelectedIds: boolean
    includeColumns: boolean
  }
}

/** One declarative comparison used by visibility and required rules. */
export interface FlowDeskRuleCondition {
  field: string
  operator?: '=' | '!=' | 'in' | 'notIn' | string
  value?: string | number | boolean | Array<string | number | boolean>
  values?: Array<string | number | boolean>
}

/** AND/OR condition group evaluated against current form values. */
export interface FlowDeskRuleGroup {
  logic?: 'and' | 'or' | string
  conditions: FlowDeskRuleCondition[]
}

/** One editable column inside a repeatable structured-row field. */
export interface FlowDeskStructuredRowField {
  key: string
  label: string
  type?: string
  placeholder?: string
  width?: number
  height?: number | 'auto'
  autoHeight?: boolean
  visibleWhen?: FlowDeskRuleGroup
  clearWhenHidden?: boolean
  options?: FlowDeskOption[]
  optionsApi?: string
  dependsOn?: string[]
  optionSourceField?: string
  remoteOnDependencyChange?: boolean
  valueType?: 'string' | 'number' | 'boolean' | 'json'
  required?: boolean
  readonly?: boolean
  multiple?: boolean
  optionPanel?: {
    maxWidth?: number
  }
  virtualThreshold?: number
  optionPinning?: {
    enabled: boolean
    limit: number
  }
  optionSort?: FlowDeskOptionSortMode
  freeInput?: boolean
  storageKey?: boolean
  multiline?: boolean
  complex?: boolean
  storageMode?: 'auto' | 'text' | 'json' | string
  defaultValue?: unknown
  /** Clear operations restore defaultValue immediately when enabled. */
  forceDefault?: boolean
  tree?: {
    defaultExpandedKeys?: Array<string | number>
    defaultExpandAll?: boolean
  }
  defaultExpandedKeys?: Array<string | number>
  defaultExpandAll?: boolean
}

/** Storage, parsing and layout contract for repeatable structured rows. */
export interface DeckCoreStructuredRowsConfig {
  format?: 'csv' | 'tabCsv' | string
  storage?: 'jsonRecord' | 'rows' | 'tabText' | string
  fields: FlowDeskStructuredRowField[]
  configFields?: FlowDeskStructuredRowField[]
  defaults?: Record<string, unknown>
  defaultMode?: 'card' | 'table' | 'csv' | string
  presentation?: 'card' | 'table' | 'csv' | 'auto' | string
  csvRole?: 'importExport' | string
  fixedRows?: boolean
  /** Minimum placeholder rows rendered in table mode when empty or below threshold (default 3). */
  emptyRows?: number
  /** Alias for `emptyRows`. */
  minRows?: number
}

/** One compact display column inside a form selection table. */
export interface DeckCoreSelectionTableColumn {
  key: string
  title: string
  type?: 'text' | 'money' | 'tag' | string
  width?: number
  align?: 'left' | 'center' | 'right'
}

/** Remote rows and value projection for a checkbox selection table. */
export interface DeckCoreSelectionTableConfig {
  columns: DeckCoreSelectionTableColumn[]
  rowKey?: string
  valueField?: string
  maxHeight?: number
}

/** One field entry in an operator-managed order definition. */
export interface FlowDeskFieldOrderItem {
  id?: string | number
  field_key: string
  field_label?: string
  component?: string
  sort_order?: number
  section_key?: string
  section_title?: string
  [key: string]: unknown
}

/** Named field-order group shown in the ordering editor. */
export interface FlowDeskFieldOrderSection {
  section_key: string
  section_title: string
  collapsed?: boolean
  fields: FlowDeskFieldOrderItem[]
  [key: string]: unknown
}

/** Persisted ordering value grouped by form section. */
export interface FlowDeskFieldOrderValue {
  table_name?: string
  sections: FlowDeskFieldOrderSection[]
}

/** Canonical form/detail field contract emitted by PHP builders. */
export interface FlowDeskField {
  key: string
  label?: string
  type: string
  componentKey?: string
  componentProps?: Record<string, unknown>
  placeholder?: string
  help?: string
  note?: string
  operationNotes?: Record<string, string>
  width?: number | string
  height?: number
  autoHeight?: boolean
  unit?: string
  step?: number | string
  readonly?: boolean
  readonlyInput?: boolean
  submit?: boolean
  copyable?: boolean
  disabled?: boolean
  operationDisabled?: Record<string, boolean>
  operationVisible?: Record<string, boolean>
  editMode?: 'component' | 'label'
  detailVisible?: boolean
  visibleWhen?: FlowDeskRuleGroup
  clearWhenHidden?: boolean
  defaultValue?: unknown
  /** Clear operations restore defaultValue immediately when enabled. */
  forceDefault?: boolean
  noEmpty?: boolean
  multiple?: boolean
  optionPanel?: {
    maxWidth?: number
  }
  virtualThreshold?: number
  optionPinning?: {
    enabled: boolean
    limit: number
  }
  optionSort?: FlowDeskOptionSortMode
  validation?: {
    required?: boolean
    requiredMessage?: string
    requiredWhen?: {
      when: FlowDeskRuleGroup
      message?: string
    }
    requiredRules?: Array<{
      required_type?: 'create' | 'edit' | 'field' | 'custom' | string
      scene?: string
      when: FlowDeskRuleGroup
      message?: string
    }>
    maxLength?: number
  }
  options?: {
    dict?: string
    items?: FlowDeskOption[]
    dependsOn?: string[]
    api?: string
    source?: FlowDeskSharedLookupSource
    config?: FlowDeskOptionConfig
    remoteOnDependencyChange?: boolean
    defaultExpandedKeys?: Array<string | number>
    defaultExpandAll?: boolean
  }
  optionsApi?: string
  /** Internal marker for framework-generated independent selector sources. */
  optionSessionCache?: boolean
  /** Server-derived source and authorization identity; API URL still authorizes each fetch. */
  optionIdentity?: string
  frontendCacheApi?: boolean
  orderApi?: string
  uploadApi?: string
  uploadDependsOn?: string[]
  uploadRequestFields?: string[]
  valueJsonPath?: string
  definitionJsonPath?: string
  allowAddColumns?: boolean
  structuredRows?: DeckCoreStructuredRowsConfig
  selectionTable?: DeckCoreSelectionTableConfig
  flowdeskFieldConfig?: {
    option_filter_rules?: FlowDeskImportedRule[]
    field_visibility_rules?: FlowDeskImportedRule[]
    [key: string]: unknown
  }
  tree?: {
    defaultExpandedKeys?: Array<string | number>
    defaultExpandAll?: boolean
  }
  defaultExpandedKeys?: Array<string | number>
  defaultExpandAll?: boolean
}

/** Imported field rule retained for compatibility with legacy metadata. */
export interface FlowDeskImportedRule {
  logic?: 'and' | 'or' | string
  conditions?: FlowDeskRuleCondition[]
  field?: string
  driver?: string
  operator?: string
  value?: string | number | boolean | Array<string | number | boolean>
  values?: Array<string | number | boolean>
  visible?: string | number | boolean
  option_values?: string | Array<string | number | boolean>
  option_groups?: string | Array<string | number | boolean>
  option_order?: string | number | boolean
  option_labels?: string
}

/** One labeled group of form fields. */
export interface FlowDeskFormSection {
  key: string
  title: string
  fields: FlowDeskField[]
}

/** Side-effect-free form lookup whose result becomes stale when any request field changes. */
export interface FlowDeskFormLookup {
  api: string
  buttonLabel?: string
  requestFields: string[]
  clearFields?: string[]
  requiredBeforeSubmit?: boolean
  submitWhen?: FlowDeskRuleGroup
  submitBlockedMessage?: string
}

/** Complete modal/embedded form contract for create, edit, detail or custom actions. */
/** Form-level “reuse another configured record” behavior. */
export interface FlowDeskFormReuse {
  field: string
  recordApi: string
  preserve?: string[]
}

export interface FlowDeskForm {
  key: string
  title: string
  layout: 'modal' | 'drawer' | string
  width?: number
  detailWidth?: number
  detailFields?: string[]
  detailSection?: string
  sections: FlowDeskFormSection[]
  lookup?: FlowDeskFormLookup
  deriveFieldsApi?: string
  deriveFieldsContextFields?: string[]
  reuse?: FlowDeskFormReuse
  edit?: {
    diffConfirm: boolean
    diffApi?: string
    conflictPolicy?: 'reject' | 'overwrite' | string
    preserveInitialSourceChange?: boolean
    submitGroups?: Array<{ fields: string[]; triggers: string[] }>
  }
  bulkCreate?: {
    enabled: boolean
    templateApi: string
    previewApi: string
    commitApi: string
    permission: string
  }
}

/** Data-grid behavior, transport and persistence configuration. */
export interface DeckCoreTable {
  kind: 'data' | 'functional'
  rowKey: string | string[]
  selectionKey?: string
  selection: 'none' | 'single' | 'multiple'
  pagination: {
    mode: 'server' | 'none'
    totalMode?: 'exact' | 'none'
    pageSize: number
    pageSizes: number[]
    chunkSize?: number
  }
  sort?: {
    mode?: 'server'
    rankKey?: string
    group?: {
      keys: string[]
      headerField: string
      headerValue: string
    }
  }
  layout?: DeckCoreTableLayout
  freeze?: DeckCoreTableFreeze
  reorder?: {
    columns: boolean
    rows: boolean
  }
  cell?: {
    copyEnabled?: boolean
    contextMenu?: boolean
  }
  chart?: {
    downloads?: boolean
    types?: Array<'bar' | 'line' | 'area' | 'stacked' | 'funnel'>
    defaultType?: 'bar' | 'line' | 'area' | 'stacked' | 'funnel'
    dimensions?: Array<{
      key: string
      title: string
      fields: string[]
      separator?: string
    }>
    defaultDimension?: string
    defaultMetrics?: string[]
    funnel?: {
      mainSteps: string[]
      branchSteps?: string[]
    }
  }
  export?: {
    maxRows?: number
    formats?: Array<'excel' | 'csv' | string>
  }
  columns: FlowDeskColumn[]
}

/** User-selected column visibility, order and widths. */
export interface DeckCoreTableColumnPreferences {
  visibleKeys?: string[]
  orderKeys?: string[]
  widths?: Record<string, number>
  /** Columns whose persisted width was explicitly changed by the user. */
  resizedKeys?: string[]
  freeze?: {
    left?: number
    right?: number
  }
}

/** Optional column layout and sort snapshot bundled with a search preset. */
export interface FlowDeskSearchPresetLayout {
  orderKeys?: string[]
  visibleKeys?: string[]
  widths?: Record<string, number>
  freeze?: {
    left?: number
    right?: number
  }
  sort?: {
    key: string
    order: 'asc' | 'desc' | ''
  }
}

/** Named filter + optional layout preset persisted under table preferences. */
export interface FlowDeskSearchPreset {
  key: string
  name: string
  filters: Record<string, unknown>
  layout?: FlowDeskSearchPresetLayout
}

/** Complete persisted table preference payload. */
export interface DeckCoreTablePreferences {
  columns?: DeckCoreTableColumnPreferences
  cell?: {
    copyEnabled?: boolean
    contextMenu?: boolean
  }
  search?: {
    activePresetKey?: string
    presets?: FlowDeskSearchPreset[]
  }
  _meta?: {
    revision?: number
    updatedAt?: string
    /** 已合并过旧 btable 组合缓存的 legacy 键集合，避免删除标签后刷新又恢复。 */
    legacyMigratedKeys?: string[]
  }
}

/** Resolved field visibility/edit permission delivered to the runtime. */
export interface FlowDeskFieldPermission {
  view: boolean
  edit?: boolean
  export?: boolean
  mask?: 'none' | 'hidden' | 'partial' | 'hash' | 'custom' | string
  disabledReason?: string
}

/** Human-readable summary of one effective data-scope dimension. */
export interface FlowDeskDataScopeSummary {
  dimension: string
  label: string
  mode: 'all' | 'none' | 'own' | 'department' | 'explicit' | 'expression' | string
  values?: Array<string | number>
}

/** Effective data-scope metadata attached to the current page schema. */
export interface FlowDeskDataScope {
  featureKey: string
  summary: FlowDeskDataScopeSummary[]
  revision: number
}

/** Runtime field metadata and option dictionaries for one scope. */
/** Root PHP-to-Vue wire contract for a schema-driven page. */
export interface FlowDeskPageSchema {
  schemaVersion: 'flowdesk.page' | 'flowdesk.page.v1'
  page: {
    key: string
    title: string
    density: 'compact' | 'comfortable'
  }
  api: Record<string, string>
  filters: FlowDeskFilter[]
  table: DeckCoreTable
  forms: Record<string, FlowDeskForm>
  actions: FlowDeskAction[]
  permissions: Record<string, boolean | string>
  preferences: {
    get?: string
    save?: string
    reset?: string
    featureToggle?: string
  }
  features: {
    initialQuery?: boolean
    initialQueryHint?: string
    columnPrefs?: boolean
    searchPresets?: boolean
    export?: boolean
    watermark?: boolean
    tablePreferences?: boolean
    backendTablePreferences?: boolean
    fieldPermissions?: boolean
    dataScope?: boolean
    cellCopy?: boolean
    reportCharts?: boolean
    copilot?: boolean | {
      api?: string
      defaultIntent?: 'summary' | 'anomaly' | 'trend' | 'actions'
    }
  }
  watermark: {
    enabled: boolean
    text: string
  }
  ui: Record<string, unknown>
  fieldPermissions?: Record<string, FlowDeskFieldPermission>
  dataScope?: FlowDeskDataScope
}
