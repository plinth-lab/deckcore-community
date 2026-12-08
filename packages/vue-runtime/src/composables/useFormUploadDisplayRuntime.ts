import type { FlowDeskField } from '../schema/types'

export interface FormUploadDisplayContext {
  values: Record<string, unknown>
}

/** Projects stored upload values to display/download metadata without parsing or mutating files. */
export function useFormUploadDisplayRuntime(context: FormUploadDisplayContext) {
  function valueText(value: unknown) {
    if (typeof value === 'object' && value !== null) {
      const record = value as Record<string, unknown>
      return String(record.name || record.path || '')
    }
    return String(value)
  }

  function displayValue(field: FlowDeskField) {
    const value = context.values[field.key]
    if (value === undefined || value === null || value === '') return ''
    if (Array.isArray(value)) return value.map(valueText).filter(Boolean).join('，')
    return valueText(value)
  }

  function isUploadField(field: FlowDeskField) {
    return field.type === 'upload' || field.type === 'imageUpload'
  }

  function isUrlLike(text: string) {
    return /^(https?:\/\/|\/|data:)/i.test(text)
  }

  function fileNameFromUrl(url: string) {
    if (!url || /^data:/i.test(url)) return ''
    const clean = url.split('?')[0].split('#')[0]
    const seg = clean.split('/').pop() || ''
    try {
      return decodeURIComponent(seg)
    } catch {
      return seg
    }
  }

  function downloadHrefFromValue(value: unknown) {
    if (typeof value === 'string') {
      const trimmed = value.trim()
      if (!trimmed) return ''
      if (isUrlLike(trimmed)) return trimmed
      return `data:text/plain;charset=utf-8,${encodeURIComponent(value)}`
    }
    if (typeof value !== 'object' || value === null) return ''
    const record = value as Record<string, unknown>
    const url = String(record.downloadUrl || record.url || '').trim()
    if (url) return url
    if (record.content === undefined || record.content === null || record.content === '') return ''
    const content = String(record.content)
    if (/^data:/i.test(content)) return content
    return `data:text/plain;charset=utf-8,${encodeURIComponent(content)}`
  }

  function downloadRecord(field: FlowDeskField) {
    const value = context.values[field.key]
    const item = Array.isArray(value) ? value.find(candidate => downloadHrefFromValue(candidate)) : value
    return typeof item === 'object' && item !== null ? item as Record<string, unknown> : null
  }

  function downloadName(field: FlowDeskField) {
    const record = downloadRecord(field)
    if (record) {
      const explicit = String(record.name || record.filename || record.path || '').trim()
      if (explicit) return explicit
      const fromUrl = fileNameFromUrl(String(record.downloadUrl || record.url || ''))
      if (fromUrl) return fromUrl
    }
    const raw = context.values[field.key]
    if (typeof raw === 'string') {
      const trimmed = raw.trim()
      const fromUrl = isUrlLike(trimmed) ? fileNameFromUrl(trimmed) : ''
      if (fromUrl) return fromUrl
      if (trimmed.startsWith('{') || trimmed.startsWith('[')) return `${field.key}.json`
      if (trimmed.includes('\n') || trimmed.length > 120) return `${field.key}.txt`
      return trimmed || `${field.key}.txt`
    }
    return displayValue(field) || `${field.key}.txt`
  }

  function downloadHref(field: FlowDeskField) {
    const value = context.values[field.key]
    const item = Array.isArray(value) ? value.find(candidate => downloadHrefFromValue(candidate)) : value
    return downloadHrefFromValue(item)
  }

  return { valueText, displayValue, isUploadField, downloadRecord, downloadName, downloadHref, downloadHrefFromValue }
}
