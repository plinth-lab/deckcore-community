import type { FlowDeskField } from '../../schema/types'
import type { Component } from 'vue'

export type FieldAdapterConsumer = 'modal' | 'embedded'

/** Operation and current-value context supplied to every field adapter. */
export interface FieldAdapterContext {
  field: FlowDeskField
  consumer: FieldAdapterConsumer
  values?: Readonly<Record<string, unknown>>
}

/** One user-facing validation issue returned by an adapter. */
export interface FieldValidationIssue {
  code: string
  message: string
  path?: string
}

/** Aggregate adapter validation result. */
export interface FieldValidationResult {
  valid: boolean
  issues: FieldValidationIssue[]
}

/** One column used when an adapter renders a structured detail value. */
export interface FieldDetailColumn {
  key: string
  label: string
}

/** Adapter-normalized scalar or structured detail representation. */
export interface FieldDetailValue {
  value: unknown
  columns?: FieldDetailColumn[]
}

/** Extension point defining initial value, validation, serialization and detail rendering. */
export interface FieldAdapter {
  control?: Component
  normalizeInitial(value: unknown, context: FieldAdapterContext): unknown
  serialize(value: unknown, context: FieldAdapterContext): unknown
  validate(value: unknown, context: FieldAdapterContext): FieldValidationResult
  detail(value: unknown, context: FieldAdapterContext): FieldDetailValue
}

/** Runtime lookup contract used by schema forms without importing registry internals. */
export interface FieldAdapterRuntime {
  normalizeInitial(field: FlowDeskField, value: unknown, values?: Readonly<Record<string, unknown>>): unknown
  serialize(field: FlowDeskField, value: unknown, values?: Readonly<Record<string, unknown>>): unknown
  validate(field: FlowDeskField, value: unknown, values?: Readonly<Record<string, unknown>>): FieldValidationResult
  detail(field: FlowDeskField, value: unknown, values?: Readonly<Record<string, unknown>>): FieldDetailValue
}
