/**
 * FlowDesk 前端插件与扩展槽注册中心（SDK 核心运行时）。
 *
 * 允许外部业务模块在不改 FlowDesk 核心源码的前提下，按契约注册自定义字段适配器、
 * 表格列渲染器、工具栏挂件，并与内置 FieldAdapterRegistry 安全隔离与组合。
 */
import { markRaw, shallowRef, type Component, type VNode } from 'vue'
import {
  builtinFieldAdapterRegistry,
  FieldAdapterRegistry,
  type FieldAdapter
} from '../runtime/fields'
import type { FlowDeskColumn, FlowDeskPageSchema } from '../schema/types'

/** 表格自定义单元格渲染上下文。 */
export interface FlowDeskCellRendererContext {
  value: unknown
  row: Record<string, unknown>
  column: FlowDeskColumn
  rowIndex: number
  schema: FlowDeskPageSchema
}

/** 自定义单元格渲染函数契约，返回 VNode 或纯文本（返回 null/undefined 时回退默认渲染）。 */
export type FlowDeskCellRenderer = (context: FlowDeskCellRendererContext) => VNode | string | number | null | undefined

/** 工具栏自定义挂件渲染上下文。 */
export interface FlowDeskToolbarWidgetContext {
  schema: FlowDeskPageSchema
  filters: Record<string, unknown>
  selectedRowCount: number
  loading: boolean
}

/** 工具栏扩展挂件定义。 */
export interface FlowDeskToolbarWidget {
  id: string
  label?: string
  position?: 'before' | 'after'
  order?: number
  match?: (schema: FlowDeskPageSchema) => boolean
  component?: Component
  render?: (context: FlowDeskToolbarWidgetContext) => VNode | string | null | undefined
}

/** 字段适配器注册选项。 */
export interface RegisterFieldAdapterOptions {
  replace?: boolean
}

interface StoredToolbarWidget extends FlowDeskToolbarWidget {
  sequence: number
}

const sdkFieldAdapters = new Map<string, FieldAdapter>()
const sdkCellRenderers = new Map<string, FlowDeskCellRenderer>()
const sdkToolbarWidgets = new Map<string, StoredToolbarWidget>()

const pluginRegistryRevision = shallowRef(0)
let toolbarWidgetSeq = 0
let cachedDefaultFieldRegistry: FieldAdapterRegistry | null = null

function bumpRevision() {
  cachedDefaultFieldRegistry = null
  pluginRegistryRevision.value += 1
}

/** 读取插件注册版本号，供组件在响应式计算中感知动态插件变化。 */
export function getPluginRegistryRevision(): number {
  return pluginRegistryRevision.value
}

/**
 * 注册自定义表单字段适配器（支持校验、序列化、详情展示与自定义 Vue 控件）。
 * 默认不允许静默覆盖同名已注册适配器，除非显式传入 `{ replace: true }`。
 */
export function registerFieldAdapter(
  fieldType: string,
  adapter: FieldAdapter,
  options: RegisterFieldAdapterOptions = {}
): () => void {
  const normalizedType = String(fieldType || '').trim()
  if (!normalizedType) {
    throw new Error('registerFieldAdapter requires a non-empty fieldType.')
  }
  if (!options.replace && sdkFieldAdapters.has(normalizedType)) {
    throw new Error(`FlowDesk SDK field adapter already registered: ${normalizedType}`)
  }
  const normalizedAdapter: FieldAdapter = adapter.control
    ? { ...adapter, control: markRaw(adapter.control) }
    : adapter
  sdkFieldAdapters.set(normalizedType, normalizedAdapter)
  bumpRevision()
  return () => {
    if (sdkFieldAdapters.get(normalizedType) === normalizedAdapter) {
      sdkFieldAdapters.delete(normalizedType)
      bumpRevision()
    }
  }
}

/**
 * 基于内置适配器构建一份合并了全部 SDK 字段适配器的新注册表实例。
 * 当提供 overrideRegistry 时，也会把 SDK 自定义适配器叠加至副本中。
 */
export function createSdkFieldAdapterRegistry(): FieldAdapterRegistry {
  const registry = new FieldAdapterRegistry()
  const builtinTypes = [
    'text',
    'password',
    'textarea',
    'richText',
    'number',
    'switch',
    'upload',
    'imageUpload',
    'staticText',
    'hidden',
    'fieldOrder',
    'custom',
    'select',
    'multiSelect',
    'radio',
    'checkbox',
    'date',
    'monthDay',
    'dateRange',
    'monthRange',
    'dateTime',
    'dateTimeRange',
    'selectionTable',
    'structuredRows'
  ]

  for (const builtinType of builtinTypes) {
    const adapter = sdkFieldAdapters.get(builtinType) || builtinFieldAdapterRegistry.resolve(builtinType)
    registry.register(builtinType, adapter)
  }

  for (const [fieldType, adapter] of sdkFieldAdapters.entries()) {
    if (!builtinTypes.includes(fieldType)) {
      registry.register(fieldType, adapter)
    }
  }

  return registry
}

/** 获取共享的默认字段适配器注册表（包含内置 + SDK 注册适配器）。 */
export function getDefaultFieldAdapterRegistry(): FieldAdapterRegistry {
  void pluginRegistryRevision.value
  if (!cachedDefaultFieldRegistry) {
    cachedDefaultFieldRegistry = createSdkFieldAdapterRegistry()
  }
  return cachedDefaultFieldRegistry
}

/**
 * 注册表格单元格自定义渲染器。
 * 支持按以下键匹配（优先级从高到低）：
 * 1) `${pageKey}:${column.key}`
 * 2) `type:${column.type}` 或直接 `${column.type}`
 * 3) `column:${column.key}`
 */
export function registerCellRenderer(target: string, renderer: FlowDeskCellRenderer): () => void {
  const key = String(target || '').trim()
  if (!key) {
    throw new Error('registerCellRenderer requires a non-empty target key.')
  }
  sdkCellRenderers.set(key, renderer)
  bumpRevision()
  return () => {
    if (sdkCellRenderers.get(key) === renderer) {
      sdkCellRenderers.delete(key)
      bumpRevision()
    }
  }
}

/** 解析当前列命中的自定义单元格渲染器，未命中时返回 null。 */
export function resolveRegisteredCellRenderer(
  column: FlowDeskColumn,
  pageKey = ''
): FlowDeskCellRenderer | null {
  void pluginRegistryRevision.value
  if (sdkCellRenderers.size === 0) {
    return null
  }
  const candidates = [
    pageKey ? `${pageKey}:${column.key}` : '',
    `type:${column.type}`,
    column.type,
    `column:${column.key}`
  ].filter(Boolean)

  for (const candidate of candidates) {
    const found = sdkCellRenderers.get(candidate)
    if (found) {
      return found
    }
  }
  return null
}

/**
 * 注册页面工具栏扩展挂件（如快捷说明胶囊、业务跳转按钮、外部状态指示器）。
 * 可通过 `match(schema)` 精确控制生效页面，通过 `position` 指定渲染于查询区前后。
 */
export function registerToolbarWidget(
  id: string,
  widget: Omit<FlowDeskToolbarWidget, 'id'> | FlowDeskToolbarWidget
): () => void {
  const normalizedId = String(id || '').trim()
  if (!normalizedId) {
    throw new Error('registerToolbarWidget requires a non-empty widget id.')
  }
  const stored: StoredToolbarWidget = {
    ...widget,
    id: normalizedId,
    position: widget.position || 'after',
    order: typeof widget.order === 'number' ? widget.order : 100,
    component: widget.component ? markRaw(widget.component) : undefined,
    sequence: ++toolbarWidgetSeq
  }
  sdkToolbarWidgets.set(normalizedId, stored)
  bumpRevision()
  return () => {
    if (sdkToolbarWidgets.get(normalizedId) === stored) {
      sdkToolbarWidgets.delete(normalizedId)
      bumpRevision()
    }
  }
}

/** 列出指定页面和位置命中的全部工具栏扩展挂件（按 order 与注册顺序稳定排序）。 */
export function listRegisteredToolbarWidgets(
  schema?: FlowDeskPageSchema | null,
  position?: 'before' | 'after'
): FlowDeskToolbarWidget[] {
  void pluginRegistryRevision.value
  if (!schema || sdkToolbarWidgets.size === 0) {
    return []
  }
  return Array.from(sdkToolbarWidgets.values())
    .filter((widget) => {
      if (position && (widget.position || 'after') !== position) {
        return false
      }
      if (typeof widget.match === 'function') {
        try {
          return Boolean(widget.match(schema))
        } catch {
          return false
        }
      }
      return true
    })
    .sort((a, b) => (a.order! - b.order!) || (a.sequence - b.sequence))
}

/** 清空全部 SDK 扩展注册项（主要用于自动化单测隔离）。 */
export function clearPluginRegistries(): void {
  sdkFieldAdapters.clear()
  sdkCellRenderers.clear()
  sdkToolbarWidgets.clear()
  bumpRevision()
}
