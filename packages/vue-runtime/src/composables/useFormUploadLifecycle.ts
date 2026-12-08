import { watch } from 'vue'
import type { FlowDeskUploadFilePayload as UploadFile } from '../components/schema/DeckCoreUploadField.vue'
import type { FlowDeskField } from '../schema/types'

/** Keeps upload visibility/dependency reparse rules separate from ordinary field rendering. */
export function useFormUploadLifecycle(context: Record<string, any>) {
  watch(
    () => context.fields().filter((field: FlowDeskField) => field.uploadApi).map((field: FlowDeskField) => ({
      key: field.key,
      visible: context.isVisible(field),
      signature: context.signature(field.uploadDependsOn?.map((key: string) => context.values[key]))
    })),
    (current: Array<{ key: string; visible: boolean; signature: string }>, previous: Array<{ key: string; visible: boolean; signature: string }> | undefined) => {
      if (context.initializing()) return
      current.forEach(({ key, visible, signature }) => {
        const old = previous?.find((item: { key: string }) => item.key === key)
        const file = context.selectedFiles.get(key)
        const field = context.fields().find((item: FlowDeskField) => item.key === key)
        if (!old || !field || context.applyingResults.has(key)) return
        if (!visible) {
          if (old.visible && file) context.upload.invalidate(key)
          delete context.parseStates[key]
          delete context.warnings[key]
          return
        }
        if (file && (!old.visible || old.signature !== signature)) context.upload.parse(field, file)
      })
    },
    { flush: 'sync' }
  )

  return {
    update(field: FlowDeskField, file: UploadFile) { context.upload.update(field, file) },
    parse(field: FlowDeskField, file: Record<string, unknown>) { return context.upload.parse(field, file) },
    clear(field: FlowDeskField) { context.upload.clear(field) },
    backingFieldKey(fieldKey: string) { return fieldKey.endsWith('_file') ? fieldKey.slice(0, -'_file'.length) : '' }
  }
}
