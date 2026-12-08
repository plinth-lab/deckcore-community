<script setup lang="ts">
/**
 * DeckCore 商业组件交互式展厅。
 *
 * 按分类集中演示分栏、步骤向导、嵌套筛选器、批量悬浮操作栏、骨架/空态、
 * 灯箱缩放、CodeMirror JSON 查看器、KPI Sparkline 卡片、批量标签、Cron 与范围日期。
 */
import { computed, shallowRef } from 'vue'
import { Check, Layers, RotateCcw, Sparkles, Trash2 } from 'lucide-vue-next'
import {
  createFilterGroup,
  createFilterRule,
  evaluateFilterGroup,
  FdBulkActionBar,
  FdButton,
  FdCodeViewer,
  FdConfirm,
  FdCronInput,
  FdDatePicker,
  FdDialog,
  FdDrawer,
  FdEmptyState,
  FdFilterBuilder,
  FdImageLightbox,
  FdMetricCard,
  FdRadioGroup,
  FdSkeleton,
  FdSplitPane,
  FdStepper,
  FdSwitch,
  FdTag,
  FdTagInput,
  showFdToast,
  showFdToastPromise,
  type FdBulkActionItem,
  type FdFilterFieldDef,
  type FdFilterGroup,
  type FdLightboxImage,
  type FdStepItem
} from '../../ui'

defineOptions({ name: 'FdComponentShowcase' })

type ShowcaseCategory = 'all' | 'form' | 'table' | 'chart' | 'dialog' | 'layout'

const categories: ReadonlyArray<{ key: ShowcaseCategory; label: string }> = [
  { key: 'all', label: '全部' },
  { key: 'form', label: '表单' },
  { key: 'table', label: '表格' },
  { key: 'chart', label: '图表' },
  { key: 'dialog', label: '弹窗' },
  { key: 'layout', label: '布局与媒体' }
]

const activeCategory = shallowRef<ShowcaseCategory>('all')

function showGroup(group: Exclude<ShowcaseCategory, 'all'>): boolean {
  return activeCategory.value === 'all' || activeCategory.value === group
}

// 1. 真实分栏向导场景：多租户版本发布向导（Stepper + SplitPane + 可切换 Skeleton + EmptyState）
interface ReleaseNode {
  id: string
  name: string
  region: string
  version: string
  status: string
  changes: string[]
}

const releaseNodes: readonly ReleaseNode[] = [
  {
    id: 'cn-east',
    name: '华东核心集群',
    region: '上海可用区 A/B',
    version: 'v2.4.0 → v2.5.0',
    status: '待灰度',
    changes: ['启用商业主题动态注册表', '升级多容器主题视觉隔离', '优化 3 万行网格冷排序']
  },
  {
    id: 'ap-sg',
    name: '东南亚边缘集群',
    region: '新加坡可用区 A',
    version: 'v2.4.0 → v2.5.0',
    status: '待检查',
    changes: ['同步知识文档中心增量索引', '开启只读报表流式取消']
  },
  {
    id: 'eu-west',
    name: '欧洲合规集群',
    region: '法兰克福可用区 B',
    version: 'v2.4.0 → v2.5.0',
    status: '已就绪',
    changes: ['更新审计日志 30 天最小留存策略', '验证同源写防线白名单']
  }
]

const stepValue = shallowRef(1)
const selectedNodeId = shallowRef<string | null>('cn-east')
const simulateNodeLoading = shallowRef(false)
const stepperItems: readonly FdStepItem[] = [
  { value: 1, title: '选择发布节点', description: '勾选本次灰度升级的业务集群' },
  { value: 2, title: '核对配置变更', description: '确认当前节点待生效的改动清单' },
  { value: 3, title: '确认灰度发布', description: '执行发布并监听健康检查状态' }
]
const activeReleaseNode = computed(() =>
  releaseNodes.find((item) => item.id === selectedNodeId.value) ?? null
)
const lastActionLog = shallowRef('准备就绪')

// 弹窗与抽屉交互示例
const demoDialogOpen = shallowRef(false)
const demoPageDialogOpen = shallowRef(false)
const demoNestedParentOpen = shallowRef(false)
const demoNestedChildOpen = shallowRef(false)
const demoDrawerOpen = shallowRef(false)
const demoConfirmOpen = shallowRef(false)

function confirmReleaseWizardStep() {
  const node = activeReleaseNode.value
  if (!node) return
  if (stepValue.value < 3) {
    const finished = stepValue.value
    stepValue.value = finished + 1
    showFdToast({
      type: 'success',
      message: `「${node.name}」第 ${finished} 步已确认，已自动进入第 ${stepValue.value} 步`
    })
    return
  }
  showFdToast({
    type: 'success',
    message: `已向「${node.name}」下发 ${node.version} 灰度发布任务`
  })
}

// 2. KPI Sparkline 与动态筛选器
const filterFields: readonly FdFilterFieldDef[] = [
  { key: 'region', label: '大区', type: 'select', options: [
    { label: 'jp_kr（日韩）', value: 'jp_kr' },
    { label: 'na_eu（欧美）', value: 'na_eu' },
    { label: 'sea（东南亚）', value: 'sea' }
  ] },
  { key: 'dau', label: '日活人数', type: 'number' },
  { key: 'channel', label: '渠道名', type: 'text' }
]

const sampleRows = [
  { id: '101', channel: 'JP AppStore 主渠道', region: 'jp_kr', dau: 84200 },
  { id: '102', channel: 'KR Google Play', region: 'jp_kr', dau: 51900 },
  { id: '103', channel: 'NA Steam 联运', region: 'na_eu', dau: 12800 },
  { id: '104', channel: 'SEA 官方官网包', region: 'sea', dau: 34500 }
]

function createInitialFilterGroup(): FdFilterGroup {
  return createFilterGroup('and', [
    createFilterRule('dau', 'gte', 30000),
    createFilterGroup('or', [
      createFilterRule('region', 'eq', 'jp_kr'),
      createFilterRule('region', 'eq', 'sea')
    ])
  ])
}

const filterGroup = shallowRef<FdFilterGroup>(createInitialFilterGroup())
const matchedRows = computed(() => sampleRows.filter((row) => evaluateFilterGroup(row, filterGroup.value)))

function resetFilterShowcase() {
  filterGroup.value = createInitialFilterGroup()
  lastActionLog.value = '已恢复默认嵌套筛选规则'
}

// 3. 批量操作底栏
const selectedRowIds = shallowRef<string[]>(['101', '102'])
const bulkActions: readonly FdBulkActionItem[] = [
  { key: 'publish', label: '批量上线', variant: 'primary', icon: Check },
  { key: 'archive', label: '归档选中', variant: 'default', icon: Layers },
  { key: 'remove', label: '批量移除', variant: 'danger', icon: Trash2 }
]

function toggleRowSelection(id: string) {
  if (selectedRowIds.value.includes(id)) {
    selectedRowIds.value = selectedRowIds.value.filter((item) => item !== id)
    return
  }
  selectedRowIds.value = [...selectedRowIds.value, id]
}

function handleBulkAction(actionKey: string) {
  const count = selectedRowIds.value.length
  lastActionLog.value = `对 ${count} 条记录执行了批量动作：${actionKey}`
  showFdToast({
    type: 'warning',
    message: `已执行批量动作 (${actionKey})：${count} 项`,
    undo: {
      label: '撤销选择变更',
      onUndo: () => {
        selectedRowIds.value = ['101', '102']
        lastActionLog.value = '已通过 Toast 撤销恢复选中状态'
      }
    }
  })
}

// 4. 媒体灯箱（使用内联 SVG Data URI，零外网图片依赖）
function createSvgPosterDataUri(title: string, accent: string, bg: string): string {
  const svg = [
    '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360" viewBox="0 0 640 360">',
    `<rect width="640" height="360" fill="${bg}"/>`,
    `<circle cx="500" cy="95" r="72" fill="${accent}" fill-opacity="0.22"/>`,
    `<rect x="44" y="54" width="220" height="14" rx="7" fill="${accent}"/>`,
    `<text x="44" y="132" font-family="sans-serif" font-size="30" font-weight="700" fill="#f8fafc">${title}</text>`,
    '<text x="44" y="176" font-family="sans-serif" font-size="16" fill="#cbd5e1">DeckCore Media Preview</text>',
    `<rect x="44" y="220" width="552" height="86" rx="12" fill="rgba(255,255,255,0.08)" stroke="${accent}" stroke-width="1.5"/>`,
    '<text x="64" y="270" font-family="monospace" font-size="15" fill="#e2e8f0">zoom · rotate · drag · keyboard Esc/Left/Right</text>',
    '</svg>'
  ].join('')
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

const lightboxOpen = shallowRef(false)
const lightboxIndex = shallowRef(0)
const lightboxImages: readonly FdLightboxImage[] = [
  {
    src: createSvgPosterDataUri('日韩周年活动头图', '#3b82f6', '#0f172a'),
    title: '日韩周年活动头图',
    alt: '日韩周年活动头图预览',
    sizeText: '640 × 360 SVG'
  },
  {
    src: createSvgPosterDataUri('全球版本结算看板', '#10b981', '#111827'),
    title: '全球版本结算看板',
    alt: '全球版本结算看板预览',
    sizeText: '640 × 360 SVG'
  }
]

function openLightboxAt(index: number) {
  lightboxIndex.value = index
  lightboxOpen.value = true
}

// 5. CodeViewer JSON 查看器
const sampleJson = shallowRef(JSON.stringify({
  product: '磐台 DeckCore',
  version: '2026.12.0',
  tokens: ['--fd-bg-surface', '--fd-primary', '--fd-border-default'],
  sdkHooks: ['registerFieldAdapter', 'registerCellRenderer', 'registerToolbarWidget']
}, null, 2))

// 6. 高级表单输入（TagInput / CronInput / DatePicker 范围）
const tagList = shallowRef<string[]>(['app_1001', 'app_1002', 'app_1005'])
const cronExpr = shallowRef('*/15 9-18 * * 1-5')
const dateRange = shallowRef<[string, string]>(['2026-11-28', '2026-12-04'])

function triggerStackedToasts() {
  showFdToast({ type: 'info', message: '第 1 条通知：正在扫描 Schema 契约', description: '检查字段适配器与权限边界' })
  showFdToast({ type: 'success', message: '第 2 条通知：AST 架构边界检查通过' })
  showFdToast({ type: 'warning', message: '第 3 条通知：存在 1 项待确认预设', undo: { label: '还原', onUndo: () => { lastActionLog.value = '触发了堆叠通知中的撤销回调' } } })
}

function triggerPromiseToast() {
  void showFdToastPromise(
    () => new Promise<number>((resolve) => {
      setTimeout(() => resolve(128), 320)
    }),
    {
      loading: '正在准备组件示例…',
      success: (count) => `构建完成，已生成 ${count} 个交互快照`,
      error: '构建失败'
    }
  )
}
</script>

<template>
  <section
    class="fd-ui-showcase"
    data-fd-ui-showcase
  >
    <header class="fd-ui-showcase__header">
      <div class="fd-ui-showcase__intro">
        <div class="fd-ui-showcase__title-row">
          <Sparkles
            :size="16"
            class="fd-ui-showcase__accent-icon"
            aria-hidden="true"
          />
          <h2 class="fd-ui-showcase__title">
            组件交互展厅
          </h2>
        </div>
        <p class="fd-ui-showcase__subtitle">
          预览并交互测试磐台内置的 12 套企业级 UI 组件，随当前主题、密度与圆角实时联动。
        </p>
      </div>

      <FdRadioGroup
        v-model="activeCategory"
        :options="categories.map((category) => ({ value: category.key, label: category.label }))"
        variant="button"
        size="sm"
        aria-label="组件分类筛选"
      />
    </header>

    <div class="fd-ui-showcase__grid">
      <article
        v-if="showGroup('layout')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              分栏与步骤向导：多租户版本发布示例
            </h3>
            <p class="fd-ui-showcase__card-desc">
              模拟真实灰度发布流程：点击左侧节点查看变更详情，可拖动中间分隔条、切换“模拟加载态”看骨架屏或清空选中看空态引导
            </p>
          </div>
          <div class="fd-ui-showcase__inline-controls">
            <label class="fd-ui-showcase__switch-label">
              <FdSwitch v-model="simulateNodeLoading" size="sm" />
              <span>模拟加载态</span>
            </label>
            <FdButton
              variant="default"
              size="sm"
              @click="selectedNodeId = selectedNodeId ? null : 'cn-east'"
            >
              {{ selectedNodeId ? '清空选中' : '恢复选中' }}
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              :disabled="stepValue <= 1"
              @click="stepValue = Math.max(1, stepValue - 1)"
            >
              上一步
            </FdButton>
            <FdButton
              variant="primary"
              size="sm"
              :disabled="stepValue >= 3"
              @click="stepValue = Math.min(3, stepValue + 1)"
            >
              下一步
            </FdButton>
          </div>
        </div>

        <FdStepper
          v-model="stepValue"
          :steps="stepperItems"
          compact
        />

        <div class="fd-ui-showcase__split-host">
          <FdSplitPane
            direction="horizontal"
            :default-sizes="[38, 62]"
            :min-sizes="[26, 36]"
          >
            <template #first>
              <div class="fd-ui-showcase__subpanel">
                <div class="fd-ui-showcase__sublabel">
                  待发布集群节点（{{ releaseNodes.length }}）
                </div>
                <FdSkeleton
                  v-if="simulateNodeLoading"
                  variant="card"
                  :rows="3"
                />
                <div
                  v-else
                  class="fd-ui-showcase__node-list"
                >
                  <button
                    v-for="node in releaseNodes"
                    :key="node.id"
                    type="button"
                    class="fd-ui-showcase__node-item"
                    :class="{ 'is-active': selectedNodeId === node.id }"
                    @click="selectedNodeId = node.id"
                  >
                    <span class="fd-ui-showcase__node-name">{{ node.name }}</span>
                    <span class="fd-ui-showcase__node-meta">{{ node.region }} · {{ node.status }}</span>
                  </button>
                </div>
              </div>
            </template>
            <template #second>
              <div class="fd-ui-showcase__subpanel">
                <FdSkeleton
                  v-if="simulateNodeLoading"
                  variant="card"
                  :rows="3"
                />
                <div
                  v-else-if="activeReleaseNode"
                  class="fd-ui-showcase__node-detail"
                >
                  <div class="fd-ui-showcase__node-detail-head">
                    <div>
                      <div class="fd-ui-showcase__node-detail-title">{{ activeReleaseNode.name }}</div>
                      <div class="fd-ui-showcase__node-meta">
                        {{ activeReleaseNode.region }} · 目标版本 {{ activeReleaseNode.version }}
                      </div>
                    </div>
                    <FdTag variant="primary" size="sm">步骤 {{ stepValue }} / 3</FdTag>
                  </div>
                  <ul class="fd-ui-showcase__change-list">
                    <li v-for="change in activeReleaseNode.changes" :key="change">{{ change }}</li>
                  </ul>
                  <div class="fd-ui-showcase__inline-controls">
                    <FdButton
                      variant="primary"
                      size="sm"
                      @click="confirmReleaseWizardStep"
                    >
                      {{ stepValue === 3 ? '立即执行灰度发布' : '确认本步并进入下一步' }}
                    </FdButton>
                  </div>
                </div>
                <FdEmptyState
                  v-else
                  title="未选择发布节点"
                  description="请从左侧列表任选一个集群节点，查看本次升级的变更清单"
                  size="sm"
                  action-label="选中默认节点"
                  action-variant="primary"
                  @action="selectedNodeId = 'cn-east'"
                />
              </div>
            </template>
          </FdSplitPane>
        </div>
      </article>

      <article
        v-if="showGroup('chart')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              经营指标卡与趋势微图
            </h3>
            <p class="fd-ui-showcase__card-desc">
              展示核心 KPI 数值、环比涨跌徽标与折线趋势微图（自动等宽数字对齐）
            </p>
          </div>
        </div>

        <div class="fd-ui-showcase__metrics">
          <FdMetricCard
            title="日活跃用户 DAU"
            value="183,400"
            :delta="14.6"
            delta-label="较上周"
            tone="primary"
            :sparkline="[120, 134, 141, 159, 168, 174, 183]"
          />
          <FdMetricCard
            title="7日付费转化率"
            value="8.92"
            suffix="%"
            :delta="2.1"
            delta-label="环比"
            tone="success"
            :sparkline="[6.4, 6.8, 7.1, 7.6, 8.2, 8.5, 8.92]"
          />
          <FdMetricCard
            title="接口 P99 耗时"
            :value="46"
            suffix="ms"
            :delta="-12.4"
            delta-label="优化降幅"
            invert-trend-colors
            tone="info"
            :sparkline="[68, 63, 59, 55, 51, 48, 46]"
          />
        </div>
      </article>

      <article
        v-if="showGroup('table')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              数据表格与批量操作栏
            </h3>
            <p class="fd-ui-showcase__card-desc">
              点击勾选任意数据行，实时联动底部批量操作条（支持批量上线、归档与撤销）
            </p>
          </div>
          <FdTag
            variant="info"
            size="sm"
          >
            当前命中 {{ matchedRows.length }} / {{ sampleRows.length }} 条
          </FdTag>
        </div>

        <div class="fd-ui-showcase__table-wrap">
          <table class="fd-ui-showcase__table">
            <thead>
              <tr>
                <th class="w-11 text-center">选择</th>
                <th>渠道名称</th>
                <th>所属大区</th>
                <th class="text-right">日活人数 (DAU)</th>
                <th>筛选状态</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in sampleRows"
                :key="row.id"
                :class="{ 'is-selected': selectedRowIds.includes(row.id) }"
                @click="toggleRowSelection(row.id)"
              >
                <td class="text-center">
                  <input
                    type="checkbox"
                    :checked="selectedRowIds.includes(row.id)"
                    :aria-label="`选择 ${row.channel}`"
                    @click.stop="toggleRowSelection(row.id)"
                  >
                </td>
                <td class="font-medium text-[var(--fd-text-primary)]">{{ row.channel }}</td>
                <td>{{ row.region }}</td>
                <td class="text-right tabular-nums font-medium">{{ row.dau.toLocaleString('zh-CN') }}</td>
                <td>
                  <FdTag
                    :variant="matchedRows.some((m) => m.id === row.id) ? 'success' : 'default'"
                    size="sm"
                  >
                    {{ matchedRows.some((m) => m.id === row.id) ? '命中条件' : '未命中' }}
                  </FdTag>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <FdBulkActionBar
          :selected-count="selectedRowIds.length"
          :actions="bulkActions"
          :sticky="false"
          show-when-empty
          unit-label="条渠道"
          @action="handleBulkAction"
          @clear="selectedRowIds = []"
        />
      </article>

      <article
        v-if="showGroup('form')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              多条件动态筛选构建器
            </h3>
            <p class="fd-ui-showcase__card-desc">
              支持多层嵌套 AND / OR 逻辑分组，修改规则后实时计算命中结果
            </p>
          </div>
          <div class="fd-ui-showcase__inline-controls">
            <FdTag
              variant="success"
              size="sm"
              data-fd-showcase-filter-match
            >
              筛选命中 {{ matchedRows.length }} / {{ sampleRows.length }} 条
            </FdTag>
            <FdButton
              variant="default"
              size="sm"
              @click="resetFilterShowcase"
            >
              <RotateCcw
                :size="12"
                aria-hidden="true"
              />
              <span>重置规则</span>
            </FdButton>
          </div>
        </div>

        <FdFilterBuilder
          v-model="filterGroup"
          :fields="filterFields"
          compact
        />
      </article>

      <article
        v-if="showGroup('layout')"
        class="fd-ui-showcase__card"
      >
        <div class="fd-ui-showcase__card-head">
          <h3 class="fd-ui-showcase__card-title">
            图片预览灯箱
          </h3>
          <FdButton
            variant="primary"
            size="sm"
            data-fd-showcase-open-lightbox
            @click="openLightboxAt(0)"
          >
            打开灯箱预览
          </FdButton>
        </div>
        <div class="fd-ui-showcase__thumbs">
          <button
            v-for="(img, idx) in lightboxImages"
            :key="img.title"
            type="button"
            class="fd-ui-showcase__thumb"
            @click="openLightboxAt(idx)"
          >
            <img
              :src="img.src"
              :alt="img.alt || img.title"
            >
            <span>{{ img.title }}</span>
          </button>
        </div>
        <FdImageLightbox
          v-model:open="lightboxOpen"
          v-model:index="lightboxIndex"
          :images="lightboxImages"
        />
      </article>

      <article
        v-if="showGroup('layout')"
        class="fd-ui-showcase__card"
      >
        <div class="fd-ui-showcase__card-head">
          <h3 class="fd-ui-showcase__card-title">
            结构化代码 / JSON 查看器
          </h3>
          <FdTag
            variant="info"
            size="sm"
          >
            支持编辑与折叠
          </FdTag>
        </div>
        <FdCodeViewer
          v-model="sampleJson"
          language="json"
          editable
          foldable
          height="200px"
        />
      </article>

      <article
        v-if="showGroup('form')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              批量标签、日期范围与 Cron 定时输入
            </h3>
            <p class="fd-ui-showcase__card-desc">
              统一控件高度与焦点态，支持粘贴批量拆解、快捷日期预设与触发时间预览
            </p>
          </div>
          <FdTag
            variant="default"
            size="sm"
          >
            当前日期范围：{{ dateRange[0] }} 至 {{ dateRange[1] }}
          </FdTag>
        </div>

        <div class="fd-ui-showcase__inputs-grid">
          <div class="fd-ui-showcase__field">
            <label class="fd-ui-showcase__sublabel">
              批量标签输入（支持逗号 / 换行 / 空格粘贴自动拆解）
            </label>
            <FdTagInput
              v-model="tagList"
              placeholder="输入或粘贴多个 ID"
            />
          </div>

          <div class="fd-ui-showcase__field">
            <label class="fd-ui-showcase__sublabel">
              日期范围选择器（今天 / 昨天 / 近7天 / 近30天 / 本月 / 上月）
            </label>
            <FdDatePicker
              v-model="dateRange"
              type="daterange"
              show-shortcuts
              placeholder="选择起止日期"
            />
          </div>
        </div>

        <div class="fd-ui-showcase__field">
          <label class="fd-ui-showcase__sublabel">
            可视化 Cron 选择器（未来 5 次触发预览）
          </label>
          <FdCronInput
            v-model="cronExpr"
            inline
            :preview-count="5"
          />
        </div>
      </article>

      <article
        v-if="showGroup('dialog')"
        class="fd-ui-showcase__card fd-ui-showcase__card--wide"
      >
        <div class="fd-ui-showcase__card-head">
          <div>
            <h3 class="fd-ui-showcase__card-title">
              弹窗、侧边抽屉与全局通知
            </h3>
            <p class="fd-ui-showcase__card-desc">
              覆盖模态弹窗、侧边抽屉、高危二次确认以及多条堆叠 / 撤销 / Promise 异步通知
            </p>
          </div>
          <div class="fd-ui-showcase__inline-controls">
            <FdButton
              variant="default"
              size="sm"
              @click="demoDialogOpen = true"
            >
              标准弹窗
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              @click="demoPageDialogOpen = true"
            >
              页面级大弹窗
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              @click="demoNestedParentOpen = true"
            >
              嵌套多层弹窗
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              @click="demoDrawerOpen = true"
            >
              侧边抽屉
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              @click="demoConfirmOpen = true"
            >
              二次确认弹窗
            </FdButton>
            <FdButton
              variant="default"
              size="sm"
              data-fd-showcase-stack-toast
              @click="triggerStackedToasts"
            >
              3 条堆叠通知
            </FdButton>
            <FdButton
              variant="primary"
              size="sm"
              data-fd-showcase-promise-toast
              @click="triggerPromiseToast"
            >
              异步进度通知
            </FdButton>
          </div>
        </div>
      </article>
    </div>

    <FdDialog
      v-model:open="demoDialogOpen"
      title="新建租户配额"
      description="演示标准模态弹窗的遮罩、焦点锁定与键盘 Esc 关闭。"
      width="460px"
    >
      <p class="m-0 text-[13px] leading-relaxed text-[var(--fd-text-secondary)]">
        弹窗内容区自动继承当前主题的表面、边框与字阶变量，支持自定义底部主/次操作按钮。
      </p>
      <template #footer>
        <FdButton variant="default" @click="demoDialogOpen = false">取消</FdButton>
        <FdButton variant="primary" @click="demoDialogOpen = false; showFdToast({ type: 'success', message: '已保存租户配额设置' })">保存</FdButton>
      </template>
    </FdDialog>

    <FdDialog
      v-model:open="demoPageDialogOpen"
      title="集群发布明细（页面级大弹窗）"
      description="适合承载宽表格、多区块明细与子页面预览，内容超出时在弹窗内独立滚动。"
      width="860px"
    >
      <div class="flex flex-col gap-3">
        <div class="grid grid-cols-3 gap-2.5">
          <div class="p-3 rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] bg-[var(--fd-bg-subtle)]">
            <div class="text-[12px] text-[var(--fd-text-muted)]">本次覆盖集群</div>
            <div class="mt-1 text-[18px] font-semibold tabular-nums text-[var(--fd-text-primary)]">3 个</div>
          </div>
          <div class="p-3 rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] bg-[var(--fd-bg-subtle)]">
            <div class="text-[12px] text-[var(--fd-text-muted)]">预计灰度时长</div>
            <div class="mt-1 text-[18px] font-semibold tabular-nums text-[var(--fd-text-primary)]">12 分钟</div>
          </div>
          <div class="p-3 rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] bg-[var(--fd-bg-subtle)]">
            <div class="text-[12px] text-[var(--fd-text-muted)]">回滚快照状态</div>
            <div class="mt-1 text-[18px] font-semibold text-[var(--fd-success)]">已就绪</div>
          </div>
        </div>
        <div class="rounded-[var(--fd-radius-md)] border border-solid border-[var(--fd-border-subtle)] overflow-hidden">
          <table class="w-full border-collapse text-[13px]">
            <thead>
              <tr class="bg-[var(--fd-bg-subtle)] text-left text-[var(--fd-text-muted)]">
                <th class="px-3 py-2 font-medium">集群名称</th>
                <th class="px-3 py-2 font-medium">可用区</th>
                <th class="px-3 py-2 font-medium">升级版本</th>
                <th class="px-3 py-2 font-medium">当前状态</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="node in releaseNodes"
                :key="node.id"
                class="border-t border-solid border-[var(--fd-border-subtle)]"
              >
                <td class="px-3 py-2 font-medium text-[var(--fd-text-primary)]">{{ node.name }}</td>
                <td class="px-3 py-2 text-[var(--fd-text-secondary)]">{{ node.region }}</td>
                <td class="px-3 py-2 tabular-nums text-[var(--fd-text-secondary)]">{{ node.version }}</td>
                <td class="px-3 py-2"><FdTag size="sm">{{ node.status }}</FdTag></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <template #footer>
        <FdButton variant="default" @click="demoPageDialogOpen = false">关闭</FdButton>
        <FdButton variant="primary" @click="demoPageDialogOpen = false; showFdToast({ type: 'success', message: '已确认页面弹窗明细' })">确认明细</FdButton>
      </template>
    </FdDialog>

    <FdDialog
      v-model:open="demoNestedParentOpen"
      title="第一层：发布策略配置"
      description="演示多层嵌套弹窗的 z-index 自动递增与 Esc 逐层关闭。"
      width="520px"
    >
      <div class="flex flex-col gap-3 text-[13px] text-[var(--fd-text-secondary)]">
        <p class="m-0 leading-relaxed">
          点击下方按钮可在当前弹窗之上继续打开第二层详情弹窗，或拉起二次确认弹窗；关闭子层时父层保持打开且状态不丢失。
        </p>
        <div class="flex flex-wrap gap-2">
          <FdButton variant="primary" size="sm" @click="demoNestedChildOpen = true">
            打开第二层子弹窗
          </FdButton>
          <FdButton variant="default" size="sm" @click="demoConfirmOpen = true">
            在弹窗内触发二次确认
          </FdButton>
        </div>
      </div>
      <template #footer>
        <FdButton variant="default" @click="demoNestedParentOpen = false">关闭父弹窗</FdButton>
      </template>
    </FdDialog>

    <FdDialog
      v-model:open="demoNestedChildOpen"
      title="第二层：灰度分流规则详情"
      description="按 Esc 或点击关闭仅关闭本层，不会误关第一层父弹窗。"
      width="400px"
    >
      <p class="m-0 text-[13px] leading-relaxed text-[var(--fd-text-secondary)]">
        当前处于第二层嵌套弹窗，由 overlayLayer 自动管理叠层优先级与焦点归还。
      </p>
      <template #footer>
        <FdButton variant="primary" @click="demoNestedChildOpen = false">返回上一层</FdButton>
      </template>
    </FdDialog>

    <FdDrawer
      v-model:open="demoDrawerOpen"
      title="节点运行详情抽屉"
      description="适合承载多字段详情、日志回溯与右侧配置面板。"
      size="380px"
    >
      <p class="m-0 text-[13px] leading-relaxed text-[var(--fd-text-secondary)]">
        侧边抽屉保持主表格上下文可见，关闭后自动将焦点归还到触发按钮。
      </p>
    </FdDrawer>

    <FdConfirm
      v-model:open="demoConfirmOpen"
      tone="warning"
      title="确认重置当前集群缓存？"
      message="重置后将重新拉取最新 Schema 与权限快照，不会影响正在进行的导出任务。"
      confirm-text="确认重置"
      @confirm="showFdToast({ type: 'success', message: '缓存已重置' })"
    />
  </section>
</template>

<style scoped>
.fd-ui-showcase {
  display: flex;
  flex-direction: column;
  gap: 20px;
  padding: 20px 24px 32px;
  background: var(--fd-bg-canvas);
  color: var(--fd-text-primary);
  box-sizing: border-box;
}

.fd-ui-showcase__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px 16px;
  padding: 2px 0 16px;
  border-bottom: 1px solid var(--fd-border-subtle);
  background: transparent;
}

.fd-ui-showcase__intro {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.fd-ui-showcase__title-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.fd-ui-showcase__accent-icon {
  color: var(--fd-primary);
}

.fd-ui-showcase__title {
  margin: 0;
  font-size: 16px;
  font-weight: 650;
  line-height: 1.3;
  color: var(--fd-text-primary);
}

.fd-ui-showcase__subtitle {
  margin: 0;
  font-size: 13px;
  line-height: 1.45;
  color: var(--fd-text-muted);
}

.fd-ui-showcase__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.fd-ui-showcase__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.fd-ui-showcase__card {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 20px 0;
  border-bottom: 1px solid var(--fd-border-subtle);
  min-width: 0;
}

.fd-ui-showcase__card--wide {
  grid-column: 1 / -1;
}

.fd-ui-showcase__table-wrap {
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  overflow-x: auto;
}

.fd-ui-showcase__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.fd-ui-showcase__table th {
  padding: 9px 12px;
  text-align: left;
  font-weight: 600;
  color: var(--fd-text-muted);
  background: var(--fd-bg-subtle);
  border-bottom: 1px solid var(--fd-border-default);
}

.fd-ui-showcase__table td {
  padding: 9px 12px;
  color: var(--fd-text-secondary);
  border-bottom: 1px solid var(--fd-border-subtle);
}

.fd-ui-showcase__table tbody tr {
  cursor: pointer;
  transition: background-color 140ms cubic-bezier(0.22, 1, 0.36, 1);
}

.fd-ui-showcase__table tbody tr:last-child td {
  border-bottom: 0;
}

.fd-ui-showcase__table tbody tr:hover {
  background: var(--fd-bg-subtle);
}

.fd-ui-showcase__table tbody tr.is-selected {
  background: var(--fd-primary-soft);
}

.fd-ui-showcase__card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fd-ui-showcase__card-title {
  margin: 0;
  font-size: 14px;
  font-weight: 650;
  color: var(--fd-text-primary);
}

.fd-ui-showcase__card-desc {
  margin: 3px 0 0;
  font-size: 13px;
  color: var(--fd-text-muted);
}

.fd-ui-showcase__inline-controls,
.fd-ui-showcase__selection-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.fd-ui-showcase__split-host {
  height: 224px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-surface);
  overflow: hidden;
}

.fd-ui-showcase__switch-label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--fd-text-secondary);
  cursor: pointer;
}

.fd-ui-showcase__node-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  overflow-y: auto;
}

.fd-ui-showcase__node-item {
  width: 100%;
  padding: 8px 10px;
  border: 1px solid var(--fd-border-subtle);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-canvas);
  text-align: left;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 2px;
  transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
}

.fd-ui-showcase__node-item:hover {
  border-color: var(--fd-border-strong);
}

.fd-ui-showcase__node-item.is-active {
  border-color: var(--fd-primary);
  background: var(--fd-primary-soft);
}

.fd-ui-showcase__node-name {
  font-size: 13px;
  font-weight: 600;
  color: var(--fd-text-primary);
}

.fd-ui-showcase__node-meta {
  font-size: 12px;
  color: var(--fd-text-muted);
}

.fd-ui-showcase__node-detail {
  display: flex;
  flex-direction: column;
  gap: 10px;
  height: 100%;
}

.fd-ui-showcase__node-detail-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.fd-ui-showcase__node-detail-title {
  font-size: 14px;
  font-weight: 650;
  color: var(--fd-text-primary);
}

.fd-ui-showcase__change-list {
  margin: 0;
  padding-left: 18px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 13px;
  line-height: 1.5;
  color: var(--fd-text-secondary);
}

.fd-ui-showcase__subpanel {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  height: 100%;
  box-sizing: border-box;
}

.fd-ui-showcase__sublabel {
  font-size: var(--fd-font-size-xs);
  color: var(--fd-text-secondary);
  font-weight: 500;
}

.fd-ui-showcase__metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 12px;
}

.fd-ui-showcase__thumbs {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.fd-ui-showcase__thumb {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 8px;
  border: 1px solid var(--fd-border-default);
  border-radius: var(--fd-radius-sm);
  background: var(--fd-bg-subtle);
  color: var(--fd-text-primary);
  font-size: var(--fd-font-size-xs);
  cursor: pointer;
  text-align: left;
  transition: border-color 150ms ease;
}

.fd-ui-showcase__thumb:hover {
  border-color: var(--fd-primary);
}

.fd-ui-showcase__thumb img {
  width: 100%;
  height: 108px;
  object-fit: cover;
  border-radius: var(--fd-radius-xs);
}

.fd-ui-showcase__inputs-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
  gap: 12px;
}

.fd-ui-showcase__field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

@media (max-width: 960px) {
  .fd-ui-showcase__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
