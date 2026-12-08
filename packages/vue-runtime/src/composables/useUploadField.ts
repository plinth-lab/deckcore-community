import { reactive } from 'vue'
import type { FlowDeskUploadFilePayload as UploadFile } from '../components/schema/DeckCoreUploadField.vue'
import type { FlowDeskField } from '../schema/types'

type UploadState = { status: 'pending' | 'error'; message: string }

export interface UploadFieldContext {
  values: Record<string, unknown>
  parseStates: Record<string, UploadState>
  warnings: Record<string, string>
  inputRevisions: Record<string, number>
  hasField: (key: string) => boolean
  isVisible: (field: FlowDeskField) => boolean
  signature: (value: unknown) => string
  request: <T>(url: string, options: Record<string, unknown>) => Promise<T>
  errorMessage: (error: unknown, fallback: string) => string
  reportError: (message: string) => void
}

/** Owns upload parsing and stale-response protection; field values remain in the form context. */
export function useUploadField(context: UploadFieldContext) {
  let generation = 0
  const fieldGenerations = new Map<string, number>()
  const selectedFiles = new Map<string, Record<string, unknown>>()
  const applyingResults = new Set<string>()

  function reset() {
    generation += 1
    fieldGenerations.clear()
    selectedFiles.clear()
    Object.keys(context.parseStates).forEach((key) => delete context.parseStates[key])
    Object.keys(context.warnings).forEach((key) => delete context.warnings[key])
  }

  async function parse(field: FlowDeskField, fileValue: Record<string, unknown>) {
    if (!field.uploadApi || !context.isVisible(field)) return
    const requestGeneration = generation
    const fieldGeneration = (fieldGenerations.get(field.key) || 0) + 1
    fieldGenerations.set(field.key, fieldGeneration)
    const current = () => requestGeneration === generation && fieldGenerations.get(field.key) === fieldGeneration
    context.parseStates[field.key] = { status: 'pending', message: '' }
    delete context.warnings[field.key]
    try {
      const nextValues = { ...context.values, [field.key]: fileValue }
      const requestValues = Array.isArray(field.uploadRequestFields)
        ? Object.fromEntries(field.uploadRequestFields.filter((key) => Object.prototype.hasOwnProperty.call(context.values, key)).map((key) => [key, context.values[key]]))
        : nextValues
      const valueSignatures = Object.fromEntries(Object.entries(context.values).map(([key, value]) => [key, context.signature(value)]))
      const response = await context.request<{
        values?: Record<string, unknown>
        errors?: Record<string, string[]>
        warnings?: string[]
      }>(field.uploadApi, {
        method: 'POST',
        body: { field_key: field.key, file: fileValue, values: requestValues }
      })
      if (!current()) return
      const errors = Object.values(response.errors || {}).flat().filter(Boolean)
      if (errors.length) {
        const message = errors.join('\n')
        context.parseStates[field.key] = { status: 'error', message }
        context.reportError(message)
        return
      }
      if (response.values && typeof response.values === 'object') {
        const conflicted = Object.entries(response.values).some(([key, value]) => {
          const currentValue = context.signature(context.values[key])
          return currentValue !== (valueSignatures[key] ?? context.signature(undefined))
            && currentValue !== context.signature(value)
        })
        if (conflicted) {
          const message = '解析期间回填字段被修改'
          context.parseStates[field.key] = { status: 'error', message }
          context.reportError(`${message}，请重新上传或清除文件`)
          return
        }
        const dependencySignature = context.signature(field.uploadDependsOn?.map((key) => context.values[key]))
        applyingResults.add(field.key)
        try {
          Object.entries(response.values).forEach(([key, value]) => {
            if (current() && context.signature(context.values[key]) === (valueSignatures[key] ?? context.signature(undefined))) {
              context.values[key] = value
            }
          })
        } finally {
          applyingResults.delete(field.key)
        }
        if (current() && dependencySignature !== context.signature(field.uploadDependsOn?.map((key) => context.values[key]))) {
          void parse(field, fileValue)
        }
      }
      if (current()) {
        delete context.parseStates[field.key]
        if (Array.isArray(response.warnings)) context.warnings[field.key] = response.warnings.filter(Boolean).join('；')
      }
    } catch (error) {
      if (!current()) return
      const message = context.errorMessage(error, '上传解析失败')
      context.parseStates[field.key] = { status: 'error', message }
      context.reportError(message)
    }
  }

  function update(field: FlowDeskField, file: UploadFile) {
    const requestGeneration = generation
    const fieldGeneration = (fieldGenerations.get(field.key) || 0) + 1
    fieldGenerations.set(field.key, fieldGeneration)
    selectedFiles.delete(field.key)
    const current = () => requestGeneration === generation && fieldGenerations.get(field.key) === fieldGeneration
    const rawFile = file.raw
    const payload: Record<string, unknown> = { name: file.name || rawFile?.name || '' }
    context.values[field.key] = payload
    delete context.parseStates[field.key]
    delete context.warnings[field.key]
    if (field.uploadApi) context.parseStates[field.key] = { status: 'pending', message: '' }
    if (!rawFile || typeof FileReader === 'undefined') {
      if (field.uploadApi) context.parseStates[field.key] = { status: 'error', message: '无法读取上传文件' }
      return
    }
    const reader = new FileReader()
    reader.onload = () => {
      if (!current()) return
      const fileValue = { ...payload, content: String(reader.result || '') }
      context.values[field.key] = fileValue
      if (!field.uploadApi) return
      selectedFiles.set(field.key, fileValue)
      void parse(field, fileValue)
    }
    reader.onerror = () => {
      if (!current()) return
      if (field.uploadApi) context.parseStates[field.key] = { status: 'error', message: '读取上传文件失败' }
      context.reportError('读取上传文件失败')
    }
    reader.readAsText(rawFile)
  }

  function clear(field: FlowDeskField) {
    context.inputRevisions[field.key] = (context.inputRevisions[field.key] || 0) + 1
    fieldGenerations.set(field.key, (fieldGenerations.get(field.key) || 0) + 1)
    selectedFiles.delete(field.key)
    delete context.parseStates[field.key]
    delete context.warnings[field.key]
    context.values[field.key] = ''
    const backingKey = field.key.endsWith('_file') ? field.key.slice(0, -'_file'.length) : ''
    if (backingKey && context.hasField(backingKey)) context.values[backingKey] = ''
  }

  function invalidate(fieldKey: string) {
    fieldGenerations.set(fieldKey, (fieldGenerations.get(fieldKey) || 0) + 1)
  }

  return { parseStates: context.parseStates, warnings: context.warnings, selectedFiles, applyingResults, reset, invalidate, parse, update, clear }
}
