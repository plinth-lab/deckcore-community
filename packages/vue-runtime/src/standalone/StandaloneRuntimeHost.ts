import { defineComponent, h, reactive, ref, type PropType } from 'vue'
import App from '../runtime/App.vue'
import schemaFixture from '../../fixtures/vip-user-list.schema.json'
import { vipUserRows } from '../fixtures/vipUserRows'
import type { FlowDeskPageSchema } from '../schema/types'
import { flowDeskErrorMessage, requestJson } from '../services/http'

export default defineComponent({
  name: 'FlowDeskStandaloneRuntimeHost',
  props: {
    schema: Object as PropType<FlowDeskPageSchema>,
    rows: Array as PropType<Array<Record<string, unknown>>>,
    schemaApi: String,
    listApi: String
  },
  setup(props) {
    const initialSchema = props.schema || (schemaFixture as FlowDeskPageSchema)
    const filters = reactive<Record<string, unknown>>({})
    const rows = ref<Array<Record<string, unknown>>>(props.rows || (props.listApi ? [] : vipUserRows))
    const pageSchema = ref<FlowDeskPageSchema>(initialSchema)
    const pagination = reactive({
      page: 1,
      pageSize: initialSchema.table.pagination.pageSize,
      total: rows.value.length
    })
    const loading = ref(false)
    const error = ref('')

    async function loadSchema() {
      if (!props.schemaApi) {
        return
      }
      const payload = await requestJson<{ schema: FlowDeskPageSchema }>(props.schemaApi)
      pageSchema.value = payload.schema
      pagination.pageSize = pageSchema.value.table.pagination.pageSize
    }

    async function loadRows(page = pagination.page) {
      if (!props.listApi) {
        rows.value = props.rows || vipUserRows
        pagination.total = rows.value.length
        return
      }
      const payload = await requestJson<{
        rows?: Array<Record<string, unknown>>
        pagination?: { page?: number; pageSize?: number; total?: number }
      }>(props.listApi, {
        params: { ...filters, page, pageSize: pagination.pageSize }
      })
      rows.value = payload.rows || []
      pagination.page = payload.pagination?.page || page
      pagination.pageSize = payload.pagination?.pageSize || pagination.pageSize
      pagination.total = payload.pagination?.total || 0
    }

    async function reload(page = 1) {
      loading.value = true
      error.value = ''
      try {
        await loadRows(page)
      } catch (err) {
        error.value = flowDeskErrorMessage(err, '加载失败')
      } finally {
        loading.value = false
      }
    }

    async function boot() {
      loading.value = true
      error.value = ''
      try {
        await loadSchema()
        await loadRows(1)
      } catch (err) {
        error.value = flowDeskErrorMessage(err, '加载失败')
      } finally {
        loading.value = false
      }
    }

    void boot()

    return () => h(App, {
      schema: pageSchema.value,
      rows: rows.value,
      filters,
      pagination,
      loading: loading.value,
      error: error.value,
      'onUpdate:filter': (key: string, value: unknown) => {
        filters[key] = value
      },
      onSearch: () => reload(1),
      onReset: () => {
        Object.keys(filters).forEach((key) => {
          delete filters[key]
        })
      },
      onPage: (page: number) => reload(page)
    })
  }
})
