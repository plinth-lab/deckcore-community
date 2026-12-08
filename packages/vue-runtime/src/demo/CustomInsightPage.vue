<script setup lang="ts">
/**
 * 磐台 DeckCore 经营概览与 AI 副驾驶工作台（演示用自定义 Vue 页面）。
 *
 * 复用主壳主题变量与登录态，实时聚合商业订阅订单与经营营收日报接口，
 * 并直接调用内置 Page Copilot 后端 `/api/deckcore/copilot/analyze` 执行离线离群异常检测。
 */
import { computed, onMounted, ref } from 'vue'
import type { FlowDeskCustomPageContext } from '../custom-pages/types'

interface OrderRow {
  id: number
  order_no: string
  customer_name: string
  plan_tier: string
  plan_tier_label?: string
  region: string
  seats: number
  amount_cny: number
  status: string
  status_label?: string
  owner_name: string
  created_at: string
}

interface RevenueRow {
  stat_date: string
  region: string
  channel: string
  new_tenants: number
  active_seats: number
  gross_revenue: number
  net_revenue: number
  refund_rate: number
}

interface CopilotFinding {
  severity?: string
  title?: string
  summary?: string
  detail?: string
  metric?: string
}

defineProps<{
  context: FlowDeskCustomPageContext
}>()

const loading = ref(true)
const loadError = ref('')
const orders = ref<OrderRow[]>([])
const revenues = ref<RevenueRow[]>([])

const copilotLoading = ref(false)
const copilotError = ref('')
const copilotSummary = ref('')
const copilotFindings = ref<CopilotFinding[]>([])
const copilotEngine = ref('启发式数学引擎')

const totalContractAmount = computed(() =>
  orders.value.reduce((sum, row) => sum + Number(row.amount_cny || 0), 0)
)

const activeOrderCount = computed(() =>
  orders.value.filter((row) => row.status === 'active').length
)

const totalSeats = computed(() =>
  orders.value.reduce((sum, row) => sum + Number(row.seats || 0), 0)
)

const recentNetRevenue = computed(() =>
  revenues.value.reduce((sum, row) => sum + Number(row.net_revenue || 0), 0)
)

const avgRefundRate = computed(() => {
  if (revenues.value.length === 0) {
    return 0
  }
  const sum = revenues.value.reduce((acc, row) => acc + Number(row.refund_rate || 0), 0)
  return sum / revenues.value.length
})

const dailySeries = computed(() => {
  const map = new Map<string, number>()
  revenues.value.forEach((row) => {
    const key = String(row.stat_date || '')
    if (!key) return
    map.set(key, (map.get(key) || 0) + Number(row.net_revenue || 0))
  })
  const entries = Array.from(map.entries())
    .sort((a, b) => a[0].localeCompare(b[0]))
    .slice(-10)
  const maxVal = entries.reduce((m, [, val]) => Math.max(m, val), 1)
  return entries.map(([date, value]) => ({
    date: date.slice(5),
    fullDate: date,
    value,
    pct: Math.max(8, Math.round((value / maxVal) * 100))
  }))
})

const regionBreakdown = computed(() => {
  const map = new Map<string, number>()
  orders.value.forEach((row) => {
    const key = String(row.region || '其他')
    map.set(key, (map.get(key) || 0) + Number(row.amount_cny || 0))
  })
  const entries = Array.from(map.entries()).sort((a, b) => b[1] - a[1])
  const total = entries.reduce((sum, [, val]) => sum + val, 0) || 1
  return entries.map(([region, amount]) => ({
    region,
    amount,
    share: Math.round((amount / total) * 100)
  }))
})

function formatCurrency(val: number): string {
  return '¥' + Math.round(val).toLocaleString('zh-CN')
}

async function fetchJson<T>(url: string, init?: RequestInit): Promise<T> {
  const res = await fetch(url, {
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    ...init
  })
  const json = await res.json()
  if (!res.ok || Number(json?.ret) !== 1) {
    throw new Error(String(json?.msg || `HTTP ${res.status}`))
  }
  return (json.content ?? json) as T
}

async function runCopilotAnalysis() {
  copilotLoading.value = true
  copilotError.value = ''
  try {
    const sampleRows = revenues.value.slice(0, 40).map((r) => ({
      stat_date: r.stat_date,
      region: r.region,
      channel: r.channel,
      net_revenue: r.net_revenue,
      refund_rate: r.refund_rate,
      new_tenants: r.new_tenants
    }))
    const payload = await fetchJson<Record<string, unknown>>('/api/deckcore/copilot/analyze', {
      method: 'POST',
      body: JSON.stringify({
        question: '请扫描近期各区域与渠道的净营收和退款率，识别高价值增长点与潜在异常波动。',
        intent: 'anomaly',
        language: 'zh-CN',
        page_context: {
          page_key: 'demo-revenue',
          page_title: '经营营收分析',
          rows: sampleRows,
          columns: [
            { key: 'stat_date', title: '统计日期' },
            { key: 'region', title: '大区' },
            { key: 'channel', title: '签约渠道' },
            { key: 'net_revenue', title: '净营收 (元)' },
            { key: 'refund_rate', title: '退款率 (%)' },
            { key: 'new_tenants', title: '新增租户' }
          ]
        }
      })
    })
    const headline = String(payload.headline || '').trim()
    const summary = String(payload.summary || '').trim()
    copilotSummary.value = [headline, summary].filter(Boolean).join(' — ')
      || '已完成当前经营数据扫描，各区域净营收分布平稳。'
    const anomalies = Array.isArray(payload.anomalies) ? payload.anomalies : []
    const drivers = Array.isArray(payload.drivers) ? payload.drivers : []
    const recs = Array.isArray(payload.recommendations) ? payload.recommendations : []
    const combined: CopilotFinding[] = []
    anomalies.forEach((item: unknown) => {
      if (item && typeof item === 'object') {
        const rec = item as Record<string, unknown>
        combined.push({
          title: String(rec.metric || rec.title || '指标异常'),
          summary: String(rec.reason || rec.detail || rec.summary || '')
        })
      } else if (typeof item === 'string') {
        combined.push({ title: '异常波动', summary: item })
      }
    })
    drivers.forEach((item: unknown) => {
      if (typeof item === 'string') {
        combined.push({ title: '关键驱动因素', summary: item })
      } else if (item && typeof item === 'object') {
        const rec = item as Record<string, unknown>
        combined.push({
          title: String(rec.title || rec.dimension || '关键驱动'),
          summary: String(rec.summary || rec.detail || rec.reason || '')
        })
      }
    })
    recs.forEach((item: unknown) => {
      if (typeof item === 'string') {
        combined.push({ title: '建议动作', summary: item })
      } else if (item && typeof item === 'object') {
        const rec = item as Record<string, unknown>
        combined.push({
          title: String(rec.title || '建议动作'),
          summary: String(rec.detail || rec.action || rec.summary || '')
        })
      }
    })
    copilotFindings.value = combined.slice(0, 4)
    copilotEngine.value = payload.mode === 'llm' ? 'LLM 增强分析' : '离线数学离群引擎'
  } catch (err) {
    copilotError.value = err instanceof Error ? err.message : 'AI 副驾驶诊断请求失败'
  } finally {
    copilotLoading.value = false
  }
}

async function loadDashboard() {
  loading.value = true
  loadError.value = ''
  try {
    const [orderRes, revRes] = await Promise.all([
      fetchJson<{ rows?: OrderRow[] }>('/api/deckcore/demo/orders/list?page=1&pageSize=100'),
      fetchJson<{ rows?: RevenueRow[] }>('/api/deckcore/demo/revenue/list?page=1&pageSize=60')
    ])
    orders.value = Array.isArray(orderRes.rows) ? orderRes.rows : []
    revenues.value = Array.isArray(revRes.rows) ? revRes.rows : []
    await runCopilotAnalysis()
  } catch (err) {
    loadError.value = err instanceof Error ? err.message : '经营看板数据加载失败'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  void loadDashboard()
})
</script>

<template>
  <section class="dc-insight">
    <header class="dc-insight__header">
      <div>
        <span class="dc-insight__eyebrow">PLINTH DECKCORE · EXECUTIVE OVERVIEW</span>
        <h2 class="dc-insight__title">经营概览与 AI 副驾驶工作台</h2>
        <p class="dc-insight__subtitle">
          实时汇总订阅订单与经营营收数据，内置零外部依赖 Page Copilot 离群检测引擎，支持一键切换 14 套主题。
        </p>
      </div>
      <div class="dc-insight__header-actions">
        <button
          type="button"
          class="dc-insight__btn"
          :disabled="loading"
          @click="loadDashboard"
        >
          {{ loading ? '同步中...' : '刷新经营数据' }}
        </button>
        <button
          type="button"
          class="dc-insight__btn dc-insight__btn--primary"
          :disabled="copilotLoading || loading"
          @click="runCopilotAnalysis"
        >
          {{ copilotLoading ? 'AI 诊断中...' : '一键 AI 异常诊断' }}
        </button>
      </div>
    </header>

    <div
      v-if="loadError"
      class="dc-insight__alert"
    >
      {{ loadError }}
    </div>

    <div class="dc-insight__kpi-grid">
      <article class="dc-insight__kpi-card">
        <span class="dc-insight__kpi-label">累计签约合同额</span>
        <strong class="dc-insight__kpi-value">{{ formatCurrency(totalContractAmount) }}</strong>
        <span class="dc-insight__kpi-meta">共 {{ orders.length }} 笔商业订阅订单</span>
      </article>
      <article class="dc-insight__kpi-card">
        <span class="dc-insight__kpi-label">在服企业客户</span>
        <strong class="dc-insight__kpi-value">{{ activeOrderCount }} 家</strong>
        <span class="dc-insight__kpi-meta">累计授权席位 {{ totalSeats.toLocaleString('zh-CN') }} 个</span>
      </article>
      <article class="dc-insight__kpi-card">
        <span class="dc-insight__kpi-label">近阶段净营收</span>
        <strong class="dc-insight__kpi-value">{{ formatCurrency(recentNetRevenue) }}</strong>
        <span class="dc-insight__kpi-meta">覆盖 {{ revenues.length }} 条渠道日报记录</span>
      </article>
      <article class="dc-insight__kpi-card">
        <span class="dc-insight__kpi-label">平均退款率</span>
        <strong class="dc-insight__kpi-value">{{ avgRefundRate.toFixed(2) }}%</strong>
        <span class="dc-insight__kpi-meta">处于健康阈值 (&lt; 2.0%)</span>
      </article>
    </div>

    <div class="dc-insight__main-grid">
      <article class="dc-insight__panel">
        <div class="dc-insight__panel-head">
          <h3>近 10 日净营收趋势</h3>
          <span class="dc-insight__badge">实时 SQLite 聚合</span>
        </div>
        <div class="dc-insight__bars">
          <div
            v-for="item in dailySeries"
            :key="item.fullDate"
            class="dc-insight__bar-col"
            :title="`${item.fullDate}: ${formatCurrency(item.value)}`"
          >
            <span class="dc-insight__bar-val">{{ Math.round(item.value / 1000) }}k</span>
            <div class="dc-insight__bar-track">
              <div
                class="dc-insight__bar-fill"
                :style="{ height: `${item.pct}%` }"
              />
            </div>
            <span class="dc-insight__bar-label">{{ item.date }}</span>
          </div>
        </div>

        <div class="dc-insight__region-list">
          <h4>各区域合同额占比</h4>
          <div
            v-for="row in regionBreakdown"
            :key="row.region"
            class="dc-insight__region-row"
          >
            <span class="dc-insight__region-name">{{ row.region }}</span>
            <div class="dc-insight__region-track">
              <div
                class="dc-insight__region-fill"
                :style="{ width: `${row.share}%` }"
              />
            </div>
            <span class="dc-insight__region-meta">{{ formatCurrency(row.amount) }} ({{ row.share }}%)</span>
          </div>
        </div>
      </article>

      <article class="dc-insight__panel dc-insight__panel--copilot">
        <div class="dc-insight__panel-head">
          <h3>AI 副驾驶 · 经营异常洞察</h3>
          <span class="dc-insight__badge dc-insight__badge--accent">{{ copilotEngine }}</span>
        </div>
        <p
          v-if="copilotError"
          class="dc-insight__alert"
        >
          {{ copilotError }}
        </p>
        <p class="dc-insight__copilot-summary">
          {{ copilotSummary || '点击右上角「一键 AI 异常诊断」，即可对当前经营指标执行实时离群检测与归因分析。' }}
        </p>
        <ul
          v-if="copilotFindings.length > 0"
          class="dc-insight__findings"
        >
          <li
            v-for="(finding, idx) in copilotFindings"
            :key="idx"
            class="dc-insight__finding-item"
          >
            <strong>{{ finding.title || finding.metric || `洞察 #${idx + 1}` }}</strong>
            <span>{{ finding.summary || finding.detail || '' }}</span>
          </li>
        </ul>
        <div class="dc-insight__tips">
          <div class="dc-insight__tip">
            <strong>万行级虚拟表格</strong>
            <span>左侧进入「万行数据压测」体验 10,000 行秒级排序、表头图钉冻结与热力色阶。</span>
          </div>
          <div class="dc-insight__tip">
            <strong>Schema 驱动 CRUD</strong>
            <span>左侧进入「商业订阅订单」体验搜索、行内编辑/删除与金额状态徽章。</span>
          </div>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.dc-insight {
  box-sizing: border-box;
  min-height: 100%;
  padding: 20px 24px 28px;
  color: var(--fd-text-primary, #1f2329);
  background: var(--fd-bg-canvas, #f7f8fc);
}

.dc-insight__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 18px;
}

.dc-insight__eyebrow {
  display: inline-block;
  color: var(--fd-primary, #6d28d9);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.1em;
}

.dc-insight__title {
  margin: 4px 0 6px;
  font-size: 22px;
  font-weight: 700;
  line-height: 1.25;
}

.dc-insight__subtitle {
  margin: 0;
  color: var(--fd-text-muted, #64748b);
  font-size: 13px;
}

.dc-insight__header-actions {
  display: flex;
  gap: 10px;
}

.dc-insight__btn {
  height: 34px;
  padding: 0 14px;
  border: 1px solid var(--fd-border-default, #dcdce8);
  border-radius: 8px;
  background: var(--fd-bg-surface, #ffffff);
  color: var(--fd-text-primary, #1f2329);
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  transition: opacity 0.15s ease, border-color 0.15s ease;
}

.dc-insight__btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.dc-insight__btn--primary {
  border-color: var(--fd-primary, #6d28d9);
  background: var(--fd-primary, #6d28d9);
  color: #ffffff;
}

.dc-insight__alert {
  margin-bottom: 14px;
  padding: 10px 14px;
  border: 1px solid rgba(220, 38, 38, 0.25);
  border-radius: 8px;
  background: rgba(220, 38, 38, 0.08);
  color: #b91c1c;
  font-size: 13px;
}

.dc-insight__kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 18px;
}

.dc-insight__kpi-card {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 16px 18px;
  border: 1px solid var(--fd-border-subtle, #e8e8f2);
  border-radius: 12px;
  background: var(--fd-bg-surface, #ffffff);
}

.dc-insight__kpi-label {
  color: var(--fd-text-muted, #64748b);
  font-size: 12px;
  font-weight: 500;
}

.dc-insight__kpi-value {
  font-size: 24px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.dc-insight__kpi-meta {
  color: var(--fd-text-muted, #64748b);
  font-size: 12px;
}

.dc-insight__main-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr);
  gap: 16px;
}

.dc-insight__panel {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 18px 20px;
  border: 1px solid var(--fd-border-subtle, #e8e8f2);
  border-radius: 12px;
  background: var(--fd-bg-surface, #ffffff);
}

.dc-insight__panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.dc-insight__panel-head h3 {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
}

.dc-insight__badge {
  padding: 2px 8px;
  border-radius: 999px;
  background: var(--fd-bg-subtle, #f3f4f8);
  color: var(--fd-text-muted, #64748b);
  font-size: 11px;
  font-weight: 600;
}

.dc-insight__badge--accent {
  background: color-mix(in srgb, var(--fd-primary, #6d28d9) 14%, transparent);
  color: var(--fd-primary, #6d28d9);
}

.dc-insight__bars {
  display: grid;
  grid-template-columns: repeat(10, minmax(0, 1fr));
  gap: 8px;
  align-items: end;
  height: 176px;
  padding-top: 8px;
}

.dc-insight__bar-col {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  height: 100%;
}

.dc-insight__bar-val {
  color: var(--fd-text-muted, #64748b);
  font-size: 11px;
  font-variant-numeric: tabular-nums;
}

.dc-insight__bar-track {
  display: flex;
  align-items: flex-end;
  width: 100%;
  max-width: 28px;
  flex: 1;
  border-radius: 6px;
  background: var(--fd-bg-subtle, #f1f2f8);
  overflow: hidden;
}

.dc-insight__bar-fill {
  width: 100%;
  border-radius: 6px;
  background: linear-gradient(180deg, var(--fd-primary, #6d28d9) 0%, color-mix(in srgb, var(--fd-primary, #6d28d9) 62%, #ffffff) 100%);
  transition: height 0.25s ease;
}

.dc-insight__bar-label {
  color: var(--fd-text-muted, #64748b);
  font-size: 11px;
}

.dc-insight__region-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--fd-border-subtle, #ececf4);
}

.dc-insight__region-list h4 {
  margin: 0 0 2px;
  font-size: 13px;
  font-weight: 600;
}

.dc-insight__region-row {
  display: grid;
  grid-template-columns: 44px minmax(0, 1fr) 128px;
  align-items: center;
  gap: 10px;
  font-size: 12px;
}

.dc-insight__region-track {
  height: 8px;
  border-radius: 999px;
  background: var(--fd-bg-subtle, #f1f2f8);
  overflow: hidden;
}

.dc-insight__region-fill {
  height: 100%;
  border-radius: 999px;
  background: var(--fd-primary, #6d28d9);
}

.dc-insight__region-meta {
  text-align: right;
  color: var(--fd-text-muted, #64748b);
  font-variant-numeric: tabular-nums;
}

.dc-insight__copilot-summary {
  margin: 0;
  padding: 12px 14px;
  border-radius: 10px;
  background: var(--fd-bg-subtle, #f5f3ff);
  font-size: 13px;
  line-height: 1.65;
}

.dc-insight__findings {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.dc-insight__finding-item {
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 10px 12px;
  border: 1px solid var(--fd-border-subtle, #e8e8f2);
  border-radius: 8px;
  font-size: 12px;
}

.dc-insight__finding-item span {
  color: var(--fd-text-muted, #64748b);
  line-height: 1.5;
}

.dc-insight__tips {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  margin-top: auto;
  padding-top: 8px;
  border-top: 1px solid var(--fd-border-subtle, #ececf4);
}

.dc-insight__tip {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--fd-bg-subtle, #f7f8fc);
  font-size: 12px;
}

.dc-insight__tip span {
  color: var(--fd-text-muted, #64748b);
  line-height: 1.45;
}

@media (max-width: 1080px) {
  .dc-insight__kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .dc-insight__main-grid {
    grid-template-columns: 1fr;
  }
}
</style>
