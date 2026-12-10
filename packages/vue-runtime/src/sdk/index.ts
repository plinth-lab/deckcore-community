/**
 * FlowDesk 前端插件与扩展槽官方 SDK 出口。
 *
 * 对外统一暴露字段适配器、单元格渲染器、工具栏挂件、命令面板实体检索、
 * 自定义页面与表单控件注册 API，以及完整的 FlowDesk Schema TypeScript 协议类型。
 */
export {
  clearPluginRegistries,
  createSdkFieldAdapterRegistry,
  getDefaultFieldAdapterRegistry,
  getPluginRegistryRevision,
  listRegisteredToolbarWidgets,
  registerCellRenderer,
  registerFieldAdapter,
  registerToolbarWidget,
  resolveRegisteredCellRenderer,
  type FlowDeskCellRenderer,
  type FlowDeskCellRendererContext,
  type FlowDeskToolbarWidget,
  type FlowDeskToolbarWidgetContext,
  type RegisterFieldAdapterOptions
} from './pluginRegistry'

export {
  clearCommandEntityResolvers,
  registerCommandEntityResolver,
  type CommandPaletteEntityResolver,
  type CommandPaletteGroup,
  type CommandPaletteItem
} from '../services/commandPalette'

export {
  registerCustomPage,
  type FlowDeskCustomPageManifestEntry,
  type FlowDeskCustomPageModule,
  type FlowDeskCustomPageRegistration
} from '../custom-pages/registry'

export type { FlowDeskCustomPageContext } from '../custom-pages/types'

export type { FlowDeskRequestOptions } from '../services/http'

export {
  registerDeckCoreCustomField,
  resolveDeckCoreCustomField,
  registerFlowDeskCustomField,
  resolveFlowDeskCustomField
} from '../runtime/customFieldRegistry'

export {
  builtinFieldAdapterRegistry,
  createBuiltinFieldAdapterRegistry,
  FieldAdapterRegistry,
  FieldAdapterRegistryError,
  type FieldAdapter,
  type FieldAdapterConsumer,
  type FieldAdapterContext,
  type FieldAdapterRegistryErrorCode,
  type FieldAdapterRuntime,
  type FieldDetailColumn,
  type FieldDetailValue,
  type FieldValidationIssue,
  type FieldValidationResult
} from '../runtime/fields'

export type {
  FlowDeskAction,
  FlowDeskBatchOptionResponse,
  FlowDeskCellActionPayload,
  FlowDeskColumn,
  FlowDeskDataScope,
  FlowDeskDataScopeSummary,
  FlowDeskEmptyState,
  FlowDeskExportColumn,
  FlowDeskField,
  FlowDeskFieldOrderItem,
  FlowDeskFieldOrderSection,
  FlowDeskFieldOrderValue,
  FlowDeskFieldPermission,
  FlowDeskFilter,
  FlowDeskForm,
  FlowDeskFormLookup,
  FlowDeskFormReuse,
  FlowDeskFormSection,
  FlowDeskImageCellValue,
  FlowDeskImportedRule,
  FlowDeskLinkCellValue,
  FlowDeskMediaCellValue,
  FlowDeskOption,
  FlowDeskOptionConfig,
  FlowDeskOptionItems,
  FlowDeskOptionResponse,
  FlowDeskOptionSortMode,
  FlowDeskPageSchema,
  FlowDeskSearchPreset,
  FlowDeskSearchPresetLayout,
  FlowDeskRuleCondition,
  FlowDeskRuleGroup,
  DeckCoreSelectionTableColumn,
  DeckCoreSelectionTableConfig,
  FlowDeskSharedLookupLevel,
  FlowDeskSharedLookupSource,
  FlowDeskStructuredRowField,
  DeckCoreStructuredRowsConfig,
  DeckCoreTable,
  DeckCoreTableColumnPreferences,
  DeckCoreTableFreeze,
  DeckCoreTableLayout,
  DeckCoreTablePreferences
} from '../schema/types'
