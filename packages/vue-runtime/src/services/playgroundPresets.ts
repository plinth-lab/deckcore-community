/**
 * FlowDesk 在线 Schema Playground 内置 4 套经典商业范例及本地模拟数据集。
 *
 * 覆盖 CRUD 业务管理台、多维数据报表、动态表单联动、多端富文本公告四大核心场景，
 * 所有数据完全在浏览器本地模拟运行，无需依赖后端接口即可完整演示交互。
 */
import type { FlowDeskPageSchema } from '../schema/types'

export type PlaygroundPresetKey = 'crud' | 'report' | 'form-logic' | 'rich-text'

export interface PlaygroundPresetDefinition {
  key: PlaygroundPresetKey
  title: string
  badge: string
  description: string
  schema: FlowDeskPageSchema
  rows: Array<Record<string, unknown>>
}

const CRUD_SCHEMA: FlowDeskPageSchema = {
  schemaVersion: 'flowdesk.page.v1',
  page: {
    key: 'playground.channel-crud',
    title: '游戏渠道发行配置台',
    density: 'compact'
  },
  api: {
    list: '/__playground/crud/list',
    create: '/__playground/crud/create',
    edit: '/__playground/crud/edit',
    delete: '/__playground/crud/delete',
    toggle: '/__playground/crud/toggle'
  },
  filters: [
    {
      key: 'app_id',
      label: '应用编号',
      type: 'text',
      placeholder: '输入 app_id 或名称搜索',
      width: 210
    },
    {
      key: 'region',
      label: '发行区域',
      type: 'select',
      width: 160,
      options: [
        { label: '日韩服', value: 'jp_kr' },
        { label: '欧美服', value: 'na_eu' },
        { label: '东南亚', value: 'sea' },
        { label: '港澳台', value: 'hk_tw' }
      ]
    },
    {
      key: 'status',
      label: '上线状态',
      type: 'select',
      width: 140,
      options: [
        { label: '正式运营', value: 'active' },
        { label: '灰度校验', value: 'canary' },
        { label: '维护暂停', value: 'paused' }
      ]
    }
  ],
  table: {
    kind: 'functional',
    rowKey: 'id',
    selection: 'multiple',
    pagination: {
      mode: 'server',
      pageSize: 10,
      pageSizes: [10, 20, 50]
    },
    columns: [
      { key: 'app_id', title: 'AppID', type: 'text', width: 120, fixed: 'left', copyable: true },
      { key: 'game_name', title: '项目与渠道名称', type: 'text', width: 200 },
      {
        key: 'region',
        title: '区域',
        type: 'tag',
        width: 110,
        options: [
          { label: '日韩服', value: 'jp_kr', color: 'primary' },
          { label: '欧美服', value: 'na_eu', color: 'info' },
          { label: '东南亚', value: 'sea', color: 'success' },
          { label: '港澳台', value: 'hk_tw', color: 'warning' }
        ]
      },
      {
        key: 'status',
        title: '状态',
        type: 'tag',
        width: 110,
        options: [
          { label: '正式运营', value: 'active', color: 'success' },
          { label: '灰度校验', value: 'canary', color: 'warning' },
          { label: '维护暂停', value: 'paused', color: 'danger' }
        ]
      },
      {
        key: 'enabled',
        title: '支付开关',
        type: 'switch',
        width: 100,
        cellAction: { type: 'switch', action: 'toggleEnabled', field: 'enabled' }
      },
      { key: 'pkg_config', title: '渠道参数 JSON', type: 'detail', width: 110, detail: { mode: 'json' } },
      { key: 'updated_at', title: '更新时间', type: 'text', width: 165 },
      { key: 'actions', title: '操作', type: 'actions', width: 150, fixed: 'right', actions: ['edit', 'detail', 'delete'] }
    ]
  },
  forms: {
    main: {
      key: 'main',
      title: '渠道发行配置',
      layout: 'modal',
      width: 640,
      sections: [
        {
          key: 'base',
          title: '基础档案',
          fields: [
            {
              key: 'app_id',
              label: 'AppID',
              type: 'text',
              placeholder: '如 h1000291',
              validation: { required: true, requiredMessage: '请输入 AppID' }
            },
            {
              key: 'game_name',
              label: '项目名称',
              type: 'text',
              placeholder: '如 星陨战线 · 日本区',
              validation: { required: true }
            },
            {
              key: 'region',
              label: '发行区域',
              type: 'select',
              defaultValue: 'jp_kr',
              options: {
                items: [
                  { label: '日韩服', value: 'jp_kr' },
                  { label: '欧美服', value: 'na_eu' },
                  { label: '东南亚', value: 'sea' },
                  { label: '港澳台', value: 'hk_tw' }
                ]
              }
            },
            {
              key: 'status',
              label: '上线状态',
              type: 'radio',
              defaultValue: 'active',
              options: {
                items: [
                  { label: '正式运营', value: 'active' },
                  { label: '灰度校验', value: 'canary' },
                  { label: '维护暂停', value: 'paused' }
                ]
              }
            },
            {
              key: 'enabled',
              label: '开启 WebPay 支付',
              type: 'switch',
              defaultValue: 1
            },
            {
              key: 'pkg_config',
              label: '扩展配置 JSON',
              type: 'textarea',
              defaultValue: '{\n  "currency": "JPY",\n  "sandbox": false\n}'
            }
          ]
        }
      ]
    }
  },
  actions: [
    {
      key: 'create',
      label: '新增渠道配置',
      scope: 'toolbar',
      style: 'primary',
      form: 'main',
      api: '/__playground/crud/create',
      reload: true
    },
    {
      key: 'edit',
      label: '编辑',
      scope: 'row',
      form: 'main',
      api: '/__playground/crud/edit',
      reload: true
    },
    {
      key: 'detail',
      label: '详情',
      scope: 'row',
      type: 'detail',
      form: 'main'
    },
    {
      key: 'delete',
      label: '删除',
      scope: 'row',
      style: 'danger',
      api: '/__playground/crud/delete',
      confirm: { title: '确认删除', message: '将从当前 Playground 沙盒中移除此记录，是否继续？' },
      reload: true
    },
    {
      key: 'toggleEnabled',
      label: '切换支付开关',
      scope: 'row',
      api: '/__playground/crud/toggle'
    }
  ],
  permissions: {
    create: true,
    edit: true,
    detail: true,
    delete: true,
    toggleEnabled: true
  },
  preferences: {},
  features: {
    initialQuery: true,
    columnPrefs: true,
    searchPresets: false,
    export: false,
    tablePreferences: false,
    cellCopy: true
  },
  watermark: { enabled: false, text: '' },
  ui: {
    description: '<p><strong>Schema Playground CRUD 范例：</strong>支持条件筛选、新增/编辑弹窗、行内开关与详情 JSON 展开，全部操作在内存沙盒即时生效。</p>'
  }
}

const CRUD_ROWS = [
  {
    id: 101,
    app_id: 'h1000291',
    game_name: '星陨战线 · 日本旗舰服',
    region: 'jp_kr',
    status: 'active',
    enabled: 1,
    pkg_config: { currency: 'JPY', apple_pay: true, webpay_bonus: '12%' },
    updated_at: '2026-12-04 18:10:22'
  },
  {
    id: 102,
    app_id: 'h1000315',
    game_name: '苍穹纪元 · 新马双端',
    region: 'sea',
    status: 'active',
    enabled: 1,
    pkg_config: { currency: 'SGD', channels: ['grabpay', 'razer'], sandbox: false },
    updated_at: '2026-12-04 17:42:09'
  },
  {
    id: 103,
    app_id: 'h1000408',
    game_name: '幻境旅团 · 欧美公测',
    region: 'na_eu',
    status: 'canary',
    enabled: 1,
    pkg_config: { currency: 'USD', vat_mode: 'exclusive', gray_ratio: 0.25 },
    updated_at: '2026-12-04 16:30:11'
  },
  {
    id: 104,
    app_id: 'h1000512',
    game_name: '风之契约 · 港澳台专服',
    region: 'hk_tw',
    status: 'paused',
    enabled: 0,
    pkg_config: { currency: 'TWD', maintenance_window: '02:00-04:00' },
    updated_at: '2026-12-04 15:18:45'
  }
]

const REPORT_SCHEMA: FlowDeskPageSchema = {
  schemaVersion: 'flowdesk.page.v1',
  page: {
    key: 'playground.revenue-report',
    title: '全球发行多维营收日报',
    density: 'compact'
  },
  api: {
    list: '/__playground/report/list'
  },
  filters: [
    {
      key: 'recdate',
      label: '统计日期',
      type: 'dateRange',
      width: 260,
      defaultValue: ['2026-12-01', '2026-12-04']
    },
    {
      key: 'region',
      label: '发行区域',
      type: 'select',
      width: 150,
      options: [
        { label: '日韩区', value: '日韩区' },
        { label: '欧美区', value: '欧美区' },
        { label: '东南亚', value: '东南亚' }
      ]
    }
  ],
  table: {
    kind: 'data',
    rowKey: 'row_id',
    selection: 'none',
    pagination: {
      mode: 'none',
      pageSize: 50,
      pageSizes: [20, 50, 100]
    },
    chart: {
      downloads: true,
      types: ['bar', 'line', 'area', 'stacked'],
      defaultType: 'bar',
      dimensions: [
        { key: 'recdate', title: '按日期', fields: ['recdate'] },
        { key: 'region', title: '按区域', fields: ['region'] }
      ],
      defaultDimension: 'recdate',
      defaultMetrics: ['revenue_usd', 'active_users']
    },
    columns: [
      { key: 'recdate', title: '日期', type: 'text', width: 115, fixed: 'left', reportRole: 'dimension' },
      { key: 'region', title: '区域', type: 'tag', width: 110, reportRole: 'dimension' },
      { key: 'game_name', title: '产品名称', type: 'text', width: 170, reportRole: 'dimension' },
      { key: 'active_users', title: '日活跃 (DAU)', type: 'number', width: 120, align: 'right', reportRole: 'metric' },
      { key: 'new_users', title: '新增注册', type: 'number', width: 110, align: 'right', reportRole: 'metric' },
      { key: 'pay_users', title: '付费人数', type: 'number', width: 110, align: 'right', reportRole: 'metric' },
      { key: 'revenue_usd', title: '流水 ($)', type: 'money', width: 130, align: 'right', reportRole: 'metric' },
      { key: 'arpu', title: 'ARPU', type: 'number', width: 100, align: 'right', reportRole: 'metric' }
    ]
  },
  forms: {},
  actions: [],
  permissions: {},
  preferences: {},
  features: {
    initialQuery: true,
    columnPrefs: true,
    reportCharts: true,
    tablePreferences: false,
    cellCopy: true
  },
  watermark: { enabled: false, text: '' },
  ui: {
    description: '<p><strong>多维数据报表范例：</strong>打开工具栏右上角「图表」开关，可实时使用 ECharts 进行柱状/折线/面积图切换与框选作图。</p>'
  }
}

const REPORT_ROWS = [
  { row_id: 'r1', recdate: '2026-12-01', region: '日韩区', game_name: '星陨战线', active_users: 124500, new_users: 18420, pay_users: 6820, revenue_usd: 94210.5, arpu: 0.76 },
  { row_id: 'r2', recdate: '2026-12-02', region: '日韩区', game_name: '星陨战线', active_users: 131200, new_users: 21100, pay_users: 7410, revenue_usd: 105840.2, arpu: 0.81 },
  { row_id: 'r3', recdate: '2026-12-03', region: '欧美区', game_name: '幻境旅团', active_users: 88400, new_users: 14900, pay_users: 4210, revenue_usd: 78300.0, arpu: 0.89 },
  { row_id: 'r4', recdate: '2026-12-04', region: '东南亚', game_name: '苍穹纪元', active_users: 96300, new_users: 19300, pay_users: 4850, revenue_usd: 54920.8, arpu: 0.57 },
  { row_id: 'r5', recdate: '2026-12-04', region: '日韩区', game_name: '星陨战线', active_users: 138900, new_users: 22600, pay_users: 8090, revenue_usd: 118450.0, arpu: 0.85 }
]

const FORM_LOGIC_SCHEMA: FlowDeskPageSchema = {
  schemaVersion: 'flowdesk.page.v1',
  page: {
    key: 'playground.form-logic',
    title: '自动化任务与表单联动规则',
    density: 'comfortable'
  },
  api: {
    submit: '/__playground/form/submit'
  },
  filters: [],
  table: {
    kind: 'functional',
    rowKey: 'id',
    selection: 'none',
    pagination: { mode: 'none', pageSize: 20, pageSizes: [20] },
    columns: []
  },
  forms: {
    main: {
      key: 'main',
      title: '定时任务策略配置',
      layout: 'embedded',
      sections: [
        {
          key: 'trigger',
          title: '触发方式与目标区域（切换字段观察条件联动显隐）',
          fields: [
            {
              key: 'task_name',
              label: '策略名称',
              type: 'text',
              defaultValue: '每日凌晨收益对账汇总',
              validation: { required: true }
            },
            {
              key: 'trigger_mode',
              label: '调度模式',
              type: 'radio',
              defaultValue: 'cron',
              options: {
                items: [
                  { label: '定时周期 (Cron)', value: 'cron' },
                  { label: '手动触发', value: 'manual' },
                  { label: '事件 Webhook', value: 'webhook' }
                ]
              }
            },
            {
              key: 'cron_expr',
              label: 'Cron 表达式',
              type: 'text',
              defaultValue: '30 2 * * *',
              placeholder: '如 30 2 * * *',
              visibleWhen: {
                logic: 'and',
                conditions: [{ field: 'trigger_mode', operator: '=', value: 'cron' }]
              },
              validation: {
                requiredWhen: {
                  when: { logic: 'and', conditions: [{ field: 'trigger_mode', operator: '=', value: 'cron' }] },
                  message: '定时周期模式必须填写 Cron 表达式'
                }
              }
            },
            {
              key: 'webhook_url',
              label: 'Webhook 回调地址',
              type: 'text',
              placeholder: 'https://open.feishu.cn/open-apis/...',
              visibleWhen: {
                logic: 'and',
                conditions: [{ field: 'trigger_mode', operator: '=', value: 'webhook' }]
              }
            },
            {
              key: 'notify_feishu',
              label: '推送飞书群通知',
              type: 'switch',
              defaultValue: 1
            },
            {
              key: 'notify_receivers',
              label: '通知接收人',
              type: 'text',
              defaultValue: 'ops-oncall, finance-lead',
              visibleWhen: {
                logic: 'and',
                conditions: [{ field: 'notify_feishu', operator: '=', value: 1 }]
              }
            }
          ]
        }
      ]
    }
  },
  actions: [
    {
      key: 'submit',
      label: '验证并生成配置快照',
      scope: 'toolbar',
      style: 'primary',
      form: 'main',
      api: '/__playground/form/submit'
    }
  ],
  permissions: { submit: true },
  preferences: {},
  features: { initialQuery: false },
  watermark: { enabled: false, text: '' },
  ui: {
    pageForm: 'main'
  }
}

const RICH_TEXT_SCHEMA: FlowDeskPageSchema = {
  schemaVersion: 'flowdesk.page.v1',
  page: {
    key: 'playground.rich-text-notice',
    title: '游戏公告多端富文本工作台',
    density: 'comfortable'
  },
  api: {
    submit: '/__playground/notice/publish'
  },
  filters: [],
  table: {
    kind: 'functional',
    rowKey: 'id',
    selection: 'none',
    pagination: { mode: 'none', pageSize: 20, pageSizes: [20] },
    columns: []
  },
  forms: {
    notice: {
      key: 'notice',
      title: '多端活动公告发布器（点击编辑器右上角「多端实时预览」体验 iOS / Android / 游戏弹窗仿真）',
      layout: 'embedded',
      sections: [
        {
          key: 'meta',
          title: '公告投放范围',
          fields: [
            {
              key: 'notice_title',
              label: '公告标题',
              type: 'text',
              defaultValue: '《星陨战线》12月周年庆停服维护与补偿公告',
              validation: { required: true }
            },
            {
              key: 'target_terminals',
              label: '投放终端',
              type: 'checkbox',
              defaultValue: ['ios', 'android', 'ingame'],
              options: {
                items: [
                  { label: 'iOS 客户端', value: 'ios' },
                  { label: 'Android 客户端', value: 'android' },
                  { label: '游戏内弹窗', value: 'ingame' },
                  { label: '官网落地页', value: 'web' }
                ]
              }
            },
            {
              key: 'content_html',
              label: '公告正文（TipTap）',
              type: 'richText',
              defaultValue: [
                '<h2>亲爱的指挥官：</h2>',
                '<p>我们将于 <strong>2026年12月8日 02:00 - 06:00 (UTC+8)</strong> 进行版本更新维护，期间暂时无法登录游戏。</p>',
                '<ul><li><strong>补偿内容：</strong>星钻 × 600、体力补给箱 × 3</li><li><strong>新增活动：</strong>冬日庆典双倍掉落开启</li></ul>',
                '<p>更多详情请访问 <a href="https://www.example.com">官方活动专题页</a>。</p>'
              ].join('')
            }
          ]
        }
      ]
    }
  },
  actions: [
    {
      key: 'publish',
      label: '预览并生成公告 Payload',
      scope: 'toolbar',
      style: 'primary',
      form: 'notice',
      api: '/__playground/notice/publish'
    }
  ],
  permissions: { publish: true },
  preferences: {},
  features: { initialQuery: false },
  watermark: { enabled: false, text: '' },
  ui: {
    pageForm: 'notice'
  }
}

export const PLAYGROUND_PRESETS: ReadonlyArray<PlaygroundPresetDefinition> = [
  {
    key: 'crud',
    title: 'CRUD 业务管理台',
    badge: '列表 + 表单 + 开关',
    description: '完整演示筛选区、虚拟表格、行内开关、详情 JSON 弹层与新增/编辑弹窗',
    schema: CRUD_SCHEMA,
    rows: CRUD_ROWS
  },
  {
    key: 'report',
    title: '多维数据报表',
    badge: '报表 + ECharts',
    description: '演示维度/指标列、日期范围、图表分析面板联动与数据透视',
    schema: REPORT_SCHEMA,
    rows: REPORT_ROWS
  },
  {
    key: 'form-logic',
    title: '动态表单联动',
    badge: 'visibleWhen + 校验',
    description: '演示嵌入式配置表单、字段条件显隐、动态必填与本地提交预览',
    schema: FORM_LOGIC_SCHEMA,
    rows: []
  },
  {
    key: 'rich-text',
    title: '多端富文本公告',
    badge: 'TipTap + 多端预览',
    description: '演示富文本编辑器与 iOS / Android / 游戏内弹窗多端仿真预览及版式体检',
    schema: RICH_TEXT_SCHEMA,
    rows: []
  }
]

/** 根据预设 Key 获取对应的 Playground 范例定义。 */
export function getPlaygroundPreset(key: PlaygroundPresetKey): PlaygroundPresetDefinition {
  return PLAYGROUND_PRESETS.find((item) => item.key === key) || PLAYGROUND_PRESETS[0]
}
