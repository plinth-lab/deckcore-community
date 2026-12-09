import { watch } from 'vue'
import type { FlowDeskField } from '../schema/types'

function isEmptyReuseValue(value: unknown): boolean {
  return value === undefined || value === null || value === ''
}

/** Owns reuse-record selection and stale-request protection for create/edit forms. */
export function useFormDialogReuseWatcher(context: Record<string, any>) {
  watch(
    () => {
      const reuse = context.form()?.reuse
      return reuse ? context.values[reuse.field] : undefined
    },
    async (selectedValue, previousValue) => {
      const reuse = context.form()?.reuse
      if (!reuse || !context.visible() || context.initializing?.()) return
      const generation = context.nextGeneration()
      const fieldKeys = context.form()?.sections.flatMap((section: any) => section.fields.map((field: FlowDeskField) => field.key)) || []
      const preserve = new Set([...(reuse.preserve || []), reuse.field])
      if (isEmptyReuseValue(selectedValue)) {
        // 仅当用户主动清空已选中的复用项时才重置表单，避免初始化阶段 undefined -> '' 误清空编辑数据。
        if (isEmptyReuseValue(previousValue)) return
        fieldKeys.forEach((key: string) => {
          if (preserve.has(key)) return
          const field = context.fields().find((item: FlowDeskField) => item.key === key)
          context.values[key] = field && (context.isArrayField(field) || field.type === 'structuredRows') ? [] : ''
        })
        context.reinitializeStructuredRows?.()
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
          const field = context.fields().find((item: FlowDeskField) => item.key === key)
          if (Object.prototype.hasOwnProperty.call(source, key)) {
            context.values[key] = JSON.parse(JSON.stringify(source[key]))
          } else {
            context.values[key] = field && (context.isArrayField(field) || field.type === 'structuredRows') ? [] : ''
          }
        })
        context.reinitializeStructuredRows?.()
      } catch (error) {
        if (generation === context.currentGeneration()) context.error(error, '加载复用配置失败')
      } finally {
        if (generation === context.currentGeneration()) context.setLoading(false)
      }
    }
  )
}
