import type { FlowDeskField } from '../../schema/types'
import type {
  FieldAdapter,
  FieldAdapterConsumer,
  FieldAdapterContext,
  FieldAdapterRuntime
} from './types'

export type FieldAdapterRegistryErrorCode = 'UNKNOWN_FIELD_TYPE' | 'FIELD_ADAPTER_ALREADY_REGISTERED'

/** Stable error raised for unknown or duplicate field adapters. */
export class FieldAdapterRegistryError extends Error {
  readonly code: FieldAdapterRegistryErrorCode
  readonly fieldType: string

  constructor(code: FieldAdapterRegistryErrorCode, fieldType: string) {
    const message = code === 'UNKNOWN_FIELD_TYPE'
      ? `Unknown FlowDesk field type: ${fieldType}`
      : `FlowDesk field adapter already registered: ${fieldType}`
    super(message)
    this.name = 'FieldAdapterRegistryError'
    this.code = code
    this.fieldType = fieldType
  }
}
/**
 * Registry for custom field behavior shared by modal and embedded form consumers.
 * Registration is explicit so a business module cannot silently replace a built-in type.
 */
export class FieldAdapterRegistry {
  private readonly adapters = new Map<string, FieldAdapter>()

  /** Register one field type and reject accidental replacement. */
  register(fieldType: string, adapter: FieldAdapter) {
    const normalizedType = fieldType.trim()
    if (this.adapters.has(normalizedType)) {
      throw new FieldAdapterRegistryError('FIELD_ADAPTER_ALREADY_REGISTERED', normalizedType)
    }
    this.adapters.set(normalizedType, adapter)
    return this
  }

  /** Register aliases that intentionally share one adapter implementation. */
  registerMany(fieldTypes: readonly string[], adapter: FieldAdapter) {
    fieldTypes.forEach((fieldType) => this.register(fieldType, adapter))
    return this
  }

  /** Resolve one adapter or fail early before a field is rendered/submitted. */
  resolve(fieldType: string) {
    const adapter = this.adapters.get(fieldType)
    if (!adapter) {
      throw new FieldAdapterRegistryError('UNKNOWN_FIELD_TYPE', fieldType)
    }
    return adapter
  }

  /** Bind the consumer once and expose a minimal adapter runtime to form components. */
  forConsumer(consumer: FieldAdapterConsumer): FieldAdapterRuntime {
    const run = <T>(
      field: FlowDeskField,
      values: Readonly<Record<string, unknown>> | undefined,
      operation: (adapter: FieldAdapter, context: FieldAdapterContext) => T
    ) => operation(this.resolve(field.type), { field, consumer, values })

    return {
      normalizeInitial: (field, value, values) => run(
        field,
        values,
        (adapter, context) => adapter.normalizeInitial(value, context)
      ),
      serialize: (field, value, values) => run(
        field,
        values,
        (adapter, context) => adapter.serialize(value, context)
      ),
      validate: (field, value, values) => run(
        field,
        values,
        (adapter, context) => adapter.validate(value, context)
      ),
      detail: (field, value, values) => run(
        field,
        values,
        (adapter, context) => adapter.detail(value, context)
      )
    }
  }
}
