import { watch } from 'vue'
import type { FlowDeskField, FlowDeskForm } from '../schema/types'

/** Owns reuse-record selection and stale-request protection for create/edit forms. */
export function useFormDialogReuseWatcher(context: Record<string, any>) {
  watch(
    () => {
      const reuse = context.form()?.reuse
      return reuse ? context.values[reuse.field] : undefined
    },
    async (selectedValue) => {
      const reuse = context.form()?.reuse
      if (!reuse || !context.visible()) return
      const generation = context.nextGeneration()
      const fieldKeys = context.form()?.sections.flatMap((section: any) => section.fields.map((field: FlowDeskField) => field.key)) || []
      const preserve = new Set([...(reuse.preserve || []), reuse.field])
      if (selectedValue === undefined || selectedValue === null || selectedValue === '') {
        fieldKeys.forEach((key: string) => {
          if (preserve.has(key)) return
          const field = context.fields().find((item: FlowDeskField) => item.key === key)
          context.values[key] = field && context.isArrayField(field) ? [] : ''
        })
        return
      }
      context.setLoading(true)
      try {
        const query = new URLSearchParams({ id: String(selectedValue) })
        const result = await context.request(`${reuse.recordApi}?${query.toString()}`) as { row?: Record<string, unknown> }
        if (generation !== context.currentGeneration()) return
        const source = result.row && typeof result.row === 'object' ? result.row : {}
        fieldKeys.forEach((key: string) => {
          if (preserve.has(key)) return
          context.values[key] = Object.prototype.hasOwnProperty.call(source, key)
            ? JSON.parse(JSON.stringify(source[key]))
            : ''
        })
      } catch (error) {
        if (generation === context.currentGeneration()) context.error(error, '加载复用配置失败')
      } finally {
        if (generation === context.currentGeneration()) context.setLoading(false)
      }
    }
  )
}
