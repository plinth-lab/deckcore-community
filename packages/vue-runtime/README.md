# FlowDesk 前端运行时

本目录是 FlowDesk 前端运行时源码。框架总体接入说明见上级 `README.md`。

## 正式入口

- 后端页面壳：`php/src/ThinkPHP5/Controller/FlowDeskHostController.php` 和 `ThinkPHP5/View/admin-index.html`
- 前端源码入口：`src/main.ts`
- 后台布局组件：`src/FlowDeskAdminLayout.vue`
- 构建产物：`public/static/flowdesk/flowdesk.umd.js`、`flowdesk.es.js`、`flowdesk.css`、`version.json`、`assets-manifest.json`，以及哈希共享 chunk、独立页面 chunk 和可选 vendor 资源

`version.json` 由每次 `npm run build` 自动生成；ThinkPHP 后台壳读取该版本并为 FlowDesk CSS/JS 追加统一的 `?v=` 缓存参数。

宿主通过 `application/flowdesk/route.php` 提供后台 API：

```text
/api/flowdesk/admin/motherApp/schema
/api/flowdesk/admin/app/schema
/api/flowdesk/admin/payConf/schema
/api/flowdesk/admin/columns/schema
```

## 认证与查询取消

FlowDesk 不把具体登录系统写进前端。宿主通过 `AuthAdapterInterface` 提供 `status()`、`challenge()`、`complete()` 和 `authorize()`；需要账号密码或退出能力时，再实现对应的小接口。框架统一暴露：

- `GET /api/flowdesk/auth/status`：返回当前会话状态。
- `GET /flowdesk/auth/login?mode=page|popup&return=...`：框架登录入口。
- `GET /flowdesk/auth/callback`：认证提供方回调。
- `GET|POST /flowdesk/auth/credentials`：开放系统使用的 FlowDesk 自有账号密码页。
- `GET /flowdesk/auth/logout`：清理当前 Adapter 会话并进入提供方退出流程。
- `POST /api/flowdesk/query/cancel`：按当前会话取消自己的查询请求。

当前内置 `AucAuthAdapter` 在 FlowDesk 内独立完成 AUC 登录回调验签、session、用户/角色、菜单权限、开放系统账号密码和退出，不调用 `adminui` 的 PHP 类、模板或静态资源。宿主通过 `auth.driver=auc` 和 `auth.auc` 传入系统参数；AUC 数据库凭据由宿主配置或 `FLOWDESK_AUC_DB_HOST/PORT/USER/PASSWORD/NAME` 环境变量提供，不在框架中保存。只有显式 `auth.driver=local` 才使用本地放行 Adapter，未配置认证默认拒绝。

FlowDesk 自己负责失效响应、阻断弹层、登录轮询和页面恢复。报表查询会在 StarRocks 同一连接登记 processlist id，由独立连接执行 `KILL QUERY`；浏览器刷新通过 `pagehide/sendBeacon` 尽力触发，不能保证浏览器关闭时等待取消完成。

当前后台示例用于验证母应用、子应用、支付配置和字段配置。TP5 混编入口会优先读取模板 bootstrap，缺失时再走 schema/list API。

## 自定义 Vue 页面

复杂页面通过 `registerCustomPage(key, { component })` 或 `registerCustomPage(key, { loader })` 接入同一后台壳。菜单的 `customPageKey` 与注册 key 一致即可；页面仍在当前顶部标签中运行，不创建 iframe。

异步 loader 在浏览器空闲阶段和 ECharts/Quill 一起预加载，实际打开时复用缓存。页面获得的 `context.requestJson()` 会进入 FlowDesk 的统一登录失效和错误处理，`context.openTab()`、`refresh()`、`updateFilters()` 分别接入菜单标签、刷新和标签筛选缓存。

最小示例见 `src/demo/CustomInsightPage.vue` 及 `src/main.ts` 的 `demo.custom-insight` 注册。

独立业务页面不修改 `src/main.ts`，由宿主 manifest 加载：

```php
'customPages' => [[
    'key' => 'business.order-board',
    'module' => '/static/business/order-board.js?v=业务构建版本',
]],
```

该 ESM 必须 `export default` Vue component，PHP `ResourceDefinition::customPage('business.order-board')` 使用相同 key。业务模块、CSS、图片和其余 chunk 由业务项目构建发布；不要导入 `public/static/flowdesk/chunks` 下的内部哈希文件。

## 运行入口

- `src/main.ts`：稳定公共入口；后台同步挂载，standalone Runtime 通过异步 chunk 加载。
- `src/standalone/StandaloneRuntimeHost.ts`：仅用于 standalone schema/list 挂载，不进入后台初始 chunk。
- `src/main-admin.ts`：开发调试的薄包装，同样调用公共 `mount({ admin: true })`，不维护第二套后台启动逻辑。

## Schema 页面扩展

一个 `FlowDeskSchemaPage` 内的搜索、表格和表单共用同一个选项数据运行时。相同账号、数据源 key 和依赖参数只发起一次请求；pending、TTL 缓存和分片结果会在三个消费者之间复用，页面卸载或账号切换时由页面统一释放。业务组件不需要自行管理缓存生命周期。

自定义字段不仅可以改初始化、校验、序列化和详情展示，也可以通过 Adapter 的 `control` 提供真实 Vue 控件，并把注册表注入 Schema 页面：

```ts
import { defineComponent, h } from 'vue'
import { createBuiltinFieldAdapterRegistry } from './src/runtime/fields'

const BusinessCodeControl = defineComponent({
  props: ['modelValue', 'field', 'values'],
  emits: ['update:modelValue'],
  setup(props, { emit }) {
    return () => h('input', {
      value: props.modelValue,
      onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value)
    })
  }
})

const fieldAdapters = createBuiltinFieldAdapterRegistry().register('businessCode', {
  control: BusinessCodeControl,
  normalizeInitial: (value) => String(value || ''),
  serialize: (value) => String(value || '').trim(),
  validate: () => ({ valid: true, issues: [] }),
  detail: (value) => ({ value })
})
```

```vue
<FlowDeskSchemaPage :field-adapter-registry="fieldAdapters" ... />
```

自定义控件接收 `modelValue`、`field`、`values`，通过 `update:modelValue` 回写。字段数据规则仍由同一个 Adapter 负责，modal 与 embedded 表单走同一 Interface。

## 表格能力

- `table.freeze.columns.left` 控制前 N 列冻结。
- `table.freeze.rows.top` 控制前 N 行冻结。
- 移动端默认不冻结列；用户通过表头菜单选择的左右冻结数量保存在 `columns.freeze.left/right` 表格偏好中，可显式覆盖列级 `fixedLeft/fixedRight`。
- 移动端页面可纵向滑走搜索区，表格保持一个内容视口高度；单元格长按菜单可调整表格字体和页面缩放，显示偏好按账号保存在本地，不写入业务 Schema。
- `table.layout.multiline.enabled` 控制多行单元格展示。
- 行内操作通过 action key 渲染，并按 schema permissions 控制禁用状态。

## 已移除内容

旧 `AdminLayout*`、旧 `pages/`、旧手写测试 HTML/PHP/JS、旧 `FlowDeskTable`/`VirtualTable` demo 不再作为正式源码保留。
