# DeckCore PHP 跨框架接入与业务迁移指南

`plinth-lab/deckcore` 是跨框架、Schema 驱动的后台运行时，支持 **PHP 7.2 ~ 8.5**，可在 **ThinkPHP 5 / ThinkPHP 8 / Laravel (10/11/12) / PSR-7 (Slim / Symfony / Mezzio) / 原生 PHP SAPI** 上运行同一套业务与核心能力。

## 核心能力与交付方式

- **报表内核**：纵表 `metricCompiler` 与声明式多事实表 `secondaryFact`，按复合维度合并主表与成本、收入等附加事实。
- **运营闭环**：覆盖定时报表、异常预警、企业飞书/企微/钉钉免密登录与多级审批。
- **安全交付**：字段级脱敏、导出水印、拒绝优先 RBAC 与追加式审计。
- **配置与 AI**：环境配置快照发布；可控 AI 网关按功能策略选择内置模型或 BYOK，并执行上下文降权与出站脱敏。

> 基于真实业务打造：连上自有数据库，配置字段与业务口径即可上线；支持一次性买断与私有化自托管。

> **English summary:** Built from real business workflows, DeckCore connects to your own database and goes live once fields and metric definitions are configured. One-time purchase and private self-hosting are supported.

---

## 15 分钟零摩擦上手指南

先准备宿主数据库与 PDO 驱动，使用 PHP >= 7.2；宿主框架的 PHP 最低版本仍以框架自身为准。
安装命令在宿主项目根目录执行，`vendor/bin/deckcore install` 默认把前端资产发布到
`public/static/deckcore`；旧版迁移仍可用 `--assets-dest` 指定 `public/static/flowdesk`。

### 1）安装 PHP 包与配套前端

```sh
composer require plinth-lab/deckcore
```

如果包尚未发布到你的 Composer 私有仓库，可先配置本地 path 仓库（路径指向本包目录）：

```sh
composer config repositories.deckcore path /absolute/path/to/deckcore/packages/php
composer require plinth-lab/deckcore:@dev
```

**PHP Composer 包不内嵌前端构建产物。** 请获取与 PHP 包版本匹配的前端发布包，或在源码仓库
`packages/vue-runtime` 执行 `npm ci && npm run build`。Vite 的运行时构建产物目录是
`packages/vue-runtime/dist-runtime`（可用 `DECKCORE_OUT_DIR` 或兼容变量 `FLOWDESK_OUT_DIR` 覆盖），
不是仓库根目录的 `public/static/flowdesk`，也不是 `dist`。发布时保留 `dist-runtime` 中的全部
JS、CSS、chunks、vendor、字体及 manifest；发布器兼容现有 `assets-manifest.json`，同时生成
`manifest.json`。默认外壳使用 `flowdesk.es.js` 和 `flowdesk.css`，不能随意更名；Vite 原生
manifest 可供自定义外壳使用，但仍须完整复制其输出目录。CLI 的 source 与 target 必须互不嵌套。

在宿主项目根目录执行一键安装时会按 migrate → publish-assets → bootstrap-admin → doctor 顺序运行，
并把 `--assets-src` 指向的完整 `dist-runtime` 发布到 `public/static/deckcore`：

```sh
cd /absolute/path/to/deckcore/packages/vue-runtime
npm ci && npm run build

cd /absolute/path/to/host
export FLOWDESK_DSN=sqlite:/absolute/path/to/host/storage/flowdesk.sqlite
export FLOWDESK_ADMIN_PASS='replace-with-a-strong-password'
vendor/bin/deckcore install \
  --assets-src=/absolute/path/to/deckcore/packages/vue-runtime/dist-runtime
unset FLOWDESK_ADMIN_PASS
```

旧版安装目录可用 `--assets-dest=/absolute/path/to/host/public/static/flowdesk` 覆盖；
未显式配置 `assetUrlPrefix` 时，HostHandler 会优先识别已存在的 `public/static/deckcore`，
找不到时回退到 `/static/flowdesk`，因此新旧安装都可继续工作。

### 2）四条 CLI 命令走通安装闭环

```sh
# 示例采用持久 SQLite；MySQL 可替换 DSN，并设置 FLOWDESK_USER/FLOWDESK_PASS。
export FLOWDESK_DSN=sqlite:/absolute/path/to/host/storage/flowdesk.sqlite
vendor/bin/deckcore migrate --dry-run
vendor/bin/deckcore migrate
vendor/bin/deckcore publish-assets \
  --assets-src=/absolute/path/to/deckcore/packages/vue-runtime/dist-runtime \
  --assets-dest=/absolute/path/to/host/public/static/deckcore
read -s FLOWDESK_ADMIN_PASS
export FLOWDESK_ADMIN_PASS
vendor/bin/deckcore bootstrap-admin --admin-user=admin
unset FLOWDESK_ADMIN_PASS
vendor/bin/deckcore doctor --assets-dest=/absolute/path/to/host/public/static/deckcore
```

也可设置 `FLOWDESK_ADMIN_PASS` 后执行一键 `vendor/bin/deckcore install --assets-src=...`，
按 migrate → publish-assets → bootstrap-admin → doctor 顺序运行，遇失败停止并返回非零退出码。
安装可能部分完成，可修正原因后重跑；新账号密码要求 6–72 字节，重复执行不会改已有密码。
若已有目标文件，审核版本后传 `--overwrite`。`--repair-existing` 仅用于显式恢复冲突的超级管理员
角色与权限；初始管理员冲突默认拒绝。数据库操作使用与宿主相同的 PDO DSN/账号。
CLI 支持 `--dsn`、`--user`、`--pass`、`--admin-pass`，密码优先通过环境传入，避免进入进程参数。

`migrate --dry-run` 仅返回完整 SQL 计划，不写数据库。`doctor` 返回 `ok/items` 并检查 PHP、PDO、
数据库方言、八项内置迁移、静态入口与登录策略。独立 CLI 无法自动读取宿主容器配置；
存在 SSO 时用 `--config=/absolute/path/to/trusted-doctor.php` 提供与运行时相同的配置：

```php
<?php
// 这是本机受信任的 PHP 配置文件，不接受来自 HTTP 的路径。
$options = require __DIR__ . '/config/flowdesk.php';
return [
    'loginPolicy' => $options['loginPolicy'],
    'providers' => $options['authProviders'],
];
```

不传配置时诊断默认本地登录。doctor 不替代真实 IdP 回调验收，不会主动联系 IdP。
安装引擎也可直接调用 `Core\Host\DeckCoreInstaller` 的四个方法；失败迁移摘要带迁移键与语句位置，
`bootstrapAdmin()` 返回安全账号摘要，绝不返回密码 hash。

### 3）复制完整宿主示例，注册路由并打开页面

- [Laravel 11 完整示例](examples/laravel-11/README.md)：provider、安装命令、四模式登录、订单 CRUD、收入报表。
- [ThinkPHP 8 完整示例](examples/thinkphp-8/README.md)：service、安装命令、认证、租户成员校验、CRUD 与报表。

示例自带可操作的 HTML 业务页面，默认 `/flowdesk-example/demo/items` 与
`/flowdesk-example/demo/revenue`。框架安装命令另外创建示例表与 demo 成员，通用 CLI
仅安装 DeckCore 自身表与账号。登录、菜单外壳和示例业务入口的区别在对应 README 中说明。

### 4）多租户防漏接：业务数据库只暴露工厂

```php
use Plinth\DeckCore\Core\Tenant\TenantContext;
use Plinth\DeckCore\Core\Tenant\TenantScopedResourceFactory;

$resources = new TenantScopedResourceFactory($db, new TenantContext());
// 先由宿主验证活跃租户及当前账号的成员身份，再进入 scope。
$rows = $resources->runInTenant($authorizedTenantId, function () use ($resources) {
    $node = $resources->scopedNodeKey('orders');
    // 使用 $node 在宿主做能力校验，然后调用 CRUD。
    return $resources->select('orders', [], [
        'columns' => ['id', 'title'],
        'orderBy' => ['id' => 'DESC'],
        'limit' => 50,
        'offset' => 0,
    ]);
});
```

工厂不返回裸 query builder，列表强制租户条件，插入强制盖章；主键读写先验证归属，
跨租户返回 403；更新和删除再次带主键及 tenant 条件，禁止修改 tenant 列。
`columns` 只允许简单字段列表，`orderBy` 只接受字段到 `ASC/DESC` 的映射；
`where` 为简单字段到 scalar/null 的等值映射，不接受原始表达式；`limit` 默认 100，最大 10000。
`tenantColumn` 默认 `tenant_id`。默认缺上下文返回 400，默认租户返回 403。
只有显式设置 `requireContext=false, allowDefaultTenant=true` 才允许回退到仍受过滤的 default 租户。

`runInTenant()` 在 `finally` 中完整恢复当前执行上下文的原租户及 metadata。
PHP 8.1+ Fiber 使用 WeakMap 隔离身份，Swoole/OpenSwoole 使用 getContext() 隔离身份，
支持交错挂起与恢复；普通同步请求继续兼容 PHP 7.2+。数据库连接与事务仍须由宿主隔离。
工厂负责数据边界，宿主仍须核验成员身份及使用 scoped RBAC 节点授权。

### 接入目录导航

| 路径 | 用途 |
| --- | --- |
| `bin/deckcore` | Composer 可执行安装与诊断 CLI |
| `src/Core/Host/DeckCoreInstaller.php` | 可编程安装、账号初始化、资源发布、doctor |
| `src/Core/Tenant/TenantScopedResourceFactory.php` | 默认封闭的多租户 CRUD 边界 |
| `examples/laravel-11/` | Laravel 11 可照抄接入骨架 |
| `examples/thinkphp-8/` | ThinkPHP 8 可照抄接入骨架 |

以下保留原跨框架接入、迁移与能力章节。

---

## 1. 包边界与目录分层

| 目录 | 职责 | 耦合门禁（由 `verify-framework-contract.php` 自动强制） |
| :--- | :--- | :--- |
| `src/Core/` | 零框架核心：HTTP (`RequestContext`/`ResponseSpec`/`HttpDispatcher`/`DeckCoreKernel`/各 Handler)、Database (`ConnectionInterface`/`PdoConnection`/`PdoQueryBuilder`)、Auth、Resource、Report、FieldConfig、DataScope、Preference、Query、Runtime (`HostRuntime`) | 严禁出现 `think\`、`ThinkPHP5\`、`DataExport\`、`APP_PATH`/`ROOT_PATH`/`RUNTIME_PATH` 与任何业务表/字段硬编码 |
| `src/DataExport/`、`src/Notification/`、`src/Task/`、`src/DocCenter/` | 四大标准功能中心（共 50 路由），全部实现 `registerRoutes(HttpDispatcher, $prefix)` | 严禁直接依赖 `think\`、`ThinkPHP5\` 或 TP5 路径常量 |
| `src/ThinkPHP8/`、`src/Laravel/`、`src/Psr/` | 目标框架薄适配器（HostBridge + HttpAdapter） | 严禁引用 `ThinkPHP5\` 或 TP5 路径常量，采用 duck-typing / `is_callable()` 避免硬 Composer 依赖 |
| `src/ThinkPHP5/` | 既有 ThinkPHP 5.0 生产适配层与 104 组向后兼容 `class_alias` 桩 | 保障 `prod-node`（PHP 7.2 + TP5 + MySQL 5.6）零回归 |
| `src/Demo/`、`src/Examples/` | 参考示例（已在 `composer.json` `exclude-from-classmap` 中排除） | 严禁在生产运行时代码引用 |

---

## 2. 各框架最小接入示例

### 2.1 ThinkPHP 8

```php
use Plinth\DeckCore\Core\Http\DeckCoreKernel;
use Plinth\DeckCore\DataExport\DataExportHandler;
use Plinth\DeckCore\DocCenter\DocCenterHandler;
use Plinth\DeckCore\Notification\NotificationHandler;
use Plinth\DeckCore\Task\TaskHandler;
use Plinth\DeckCore\ThinkPHP8\Http\ThinkPHP8HttpAdapter;
use Plinth\DeckCore\ThinkPHP8\ThinkPHP8HostBridge;

// 1. 启动阶段注册 HostRuntime（如 AppService::boot）
ThinkPHP8HostBridge::boot([
    'defaultDbConnection' => 'mysql',
]);

// 2. 组装 Kernel（一键挂载标准宿主 + 四大中心 + 自定义资源/报表页）
$kernel = (new DeckCoreKernel())
    ->mountStandardHost()
    ->mount(new NotificationHandler())
    ->mount(new TaskHandler())
    ->mount(new DocCenterHandler())
    ->mount(new DataExportHandler());

// 3. 在路由入口分发请求
$spec = $kernel->handle(ThinkPHP8HttpAdapter::fromRequest($request));
return ThinkPHP8HttpAdapter::toResponse($spec);
```

### 2.2 Laravel 10 / 11 / 12（及 Symfony HttpFoundation）

```php
use Plinth\DeckCore\Core\Http\DeckCoreKernel;
use Plinth\DeckCore\Laravel\Http\LaravelHttpAdapter;
use Plinth\DeckCore\Laravel\LaravelHostBridge;

// 1. AppServiceProvider::boot()
LaravelHostBridge::boot([
    'defaultDbConnection' => 'mysql',
]);

// 2. 组装 Kernel（或在容器单例中绑定）
$kernel = (new DeckCoreKernel())->mountStandardHost();

// 3. 路由分发（如 routes/web.php 或独立 Controller）
$spec = $kernel->handle(LaravelHttpAdapter::fromRequest($request));
return LaravelHttpAdapter::toResponse($spec);
```

### 2.3 PSR-7 / Slim / Symfony / 原生 PHP

```php
use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\Http\DeckCoreKernel;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Psr\PsrHttpAdapter;

$pdoConn = PdoConnection::fromDsn('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', $user, $pass);
HostRuntime::configure([
    'rootPath' => dirname(__DIR__),
    'runtimePath' => dirname(__DIR__) . '/runtime',
    'dbResolver' => function ($name = '') use ($pdoConn) { return $pdoConn; },
]);

$kernel = (new DeckCoreKernel())->mountStandardHost();
// PSR-7:
$psrResponse = PsrHttpAdapter::handle($kernel->dispatcher(), $psrRequest, $psr17ResponseFactory);
// 或原生 PHP SAPI:
// PsrHttpAdapter::emit($kernel->handle(RequestContext::fromGlobals()));
```

### 2.4 挂载通用 CRUD 资源页与报表页

```php
use Plinth\DeckCore\Core\Http\ReportPageHandler;
use Plinth\DeckCore\Core\Http\ResourcePageHandler;

// 通用 CRUD 资源页（自动注册 schema / data / save / record / fieldOptions / uploadField / inlineEdit / batch / export / deleteRow）
$kernel->mount(new ResourcePageHandler($resourcePageRuntime), '/api/flowdesk/demo/items');

// 通用报表页（自动注册 schema / data（含 NDJSON 流式分片）/ export（CSV & Excel）/ fieldOptions）
$kernel->mount(new ReportPageHandler([
    'schema' => $schemaArrayOrCallable,
    'model'  => $reportModel,
    'config' => $reportConfigBuilder,
]), '/api/flowdesk/report/revenue');
```

---

## 3. 业务模块迁移规范（参考 Stage B6 示范）

参考已迁移示范文件：
- `application/flowadmin/service/PermissionFieldCatalog.php`
- `application/flowadmin/service/PermissionData.php`
- `application/flowvip/service/FlowVipAccess.php`
- `application/flowvip/service/FlowVipLossWarningService.php`
- `application/flowvip/service/FlowVipExportAudit.php`

迁移检查清单：
1. **数据库连接**：不再硬编码 `use think\Db; Db::connect(...)`，改为构造函数支持注入 `ConnectionInterface` 或优先调用 `HostRuntime::db($conn)`，仅在无 resolver 时平滑回退 `\think\Db::connect($conn)`。
2. **配置与路径**：使用 `HostRuntime::config($key, $default)` 与 `HostRuntime::runtimePath()` 替代全局 `config()` 与 `RUNTIME_PATH`/`APP_PATH`/`ROOT_PATH`。
3. **当前登录身份**：引用 `Plinth\DeckCore\Core\Auth\CurrentSubject`（兼容 TP5 别名）。
4. **查询结果规范化**：用 `is_object($rows) && is_callable([$rows, 'toArray'])` 替代 `$rows instanceof \think\Collection`。
5. **PHP 7.2 ~ 8.5 兼容**：
   - 可空参数必须显式声明 `?Type $arg = null`（避免 PHP 8.4/8.5 弃用警告）。
   - 反射 `setAccessible(true)` 用 `if (PHP_VERSION_ID < 80100)` 保护。
   - `fputcsv()` 显式传 `',', '"', '\\'` 五参形式。

---

## 4. 15 分钟一键启动 Starter 与多库能力矩阵（MySQL / PostgreSQL / SQLite）

StarterKit 默认挂载 Auth、Access、UserAdmin、Audit、Federation 与 BI。`mountUserAdminApi => false`
可单独关闭账号管理 API；`userAdminAuthorizer` 可覆盖其管理授权，必须严格返回 `true`。
挂载对应 API 时自动注册独立能力组：`access:view|manage`、`users:manage`、`audit:view|export|purge`、
`federation:manage`、`bi:view|query|manage|share`（竖线表示同前缀的不同能力）。
这些分组通过 `/access/catalog` 和 `inspectSubject()` 展示，不创建导航页。
`bootstrapAdmin()` 创建或修复角色、用户、管理员绑定时记录 `auth/bootstrap_admin`；幂等调用不重复写日志。
分阶段安装尚无审计表时，初始化审计允许失败，常规 API 审计仍传播存储异常。

### 4.1 数据库能力探测、特性覆写与多库方言

```php
use Plinth\DeckCore\Core\Database\DatabaseCapabilities;
use Plinth\DeckCore\Core\Database\DeckCoreMigrator;
use Plinth\DeckCore\Core\Database\SqlDialect;

// 1) 自动探测 + 显式版本/特性覆写
$caps = DatabaseCapabilities::detect($conn, [
    // 可选：显式指定版本或覆写单个能力（无需改源码）
    'overrides' => ['json_column' => false],
]);

// 2) 为未来新版本数据库动态注册规则
DatabaseCapabilities::registerRule('mysql', '9.0.0', [
    'vector_column' => true,
]);

// 3) 多库方言与一键幂等建表（自动适配 MySQL 5.6+ / MariaDB / PostgreSQL / SQLite）
$dialect = new SqlDialect($caps);
$migrator = new DeckCoreMigrator($conn, $caps);
$report = $migrator->migrate(); // 自动执行 001_auth_users ~ 008_tenant_isolation
```

### 4.2 Laravel 10 / 11 / 12 一键启动

```php
use Plinth\DeckCore\Laravel\DeckCoreStarter;

$starter = DeckCoreStarter::create([
    'autoMigrate' => true, // 首次启动自动幂等建表（生产建议改在部署命令中显式调用 $starter->migrate()）
]);
$starter->bootstrapAdmin('admin', 'ChangeMe#2026'); // 幂等创建 super_admin 角色与初始超管账号
$starter->registerRoutes(); // 自动挂载 /flowdesk 与 /api/flowdesk 路由（含 Auth + RBAC）
```

### 4.3 ThinkPHP 8 一键启动

```php
use Plinth\DeckCore\ThinkPHP8\DeckCoreStarter;

$starter = DeckCoreStarter::create([
    'autoMigrate' => true,
]);
$starter->bootstrapAdmin('admin', 'ChangeMe#2026');
$starter->registerRoutes(); // 自动向 \think\facade\Route 注册 flowdesk 与 api/flowdesk 路由
```

---

## 5. 四版本契约自检

所有改动提交前必须通过四版本（PHP 7.2 / 8.1 / 8.4 / 8.5）统一契约自检：

```bash
FLOWDESK_REQUIRE_REAL_MYSQL=1 /usr/local/opt/php@7.2/bin/php application/flowdesk/scripts/verify-framework-contract.php
```


## 6. C1：OIDC / 飞书 SSO

以下示例均在宿主完成 Composer 自动加载后运行；`$conn` 为 `ConnectionInterface`，
凭据和公钥由宿主配置注入。首次接入先显式执行迁移，再装配服务。

```php
use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Auth\DatabaseUserRepository;
use Plinth\DeckCore\Core\Auth\OidcAuthAdapter;
use Plinth\DeckCore\Core\Auth\PhpSessionStore;

$session = new PhpSessionStore();
$users = new DatabaseUserRepository($conn);
$adapter = new OidcAuthAdapter([
    'clientId' => $oidcClientId,
    'clientSecret' => $oidcClientSecret,
    'authorizationEndpoint' => $authorizationEndpoint,
    'tokenEndpoint' => $tokenEndpoint,
    'userinfoEndpoint' => $userinfoEndpoint,
    'issuer' => $issuer,
    'jwsPublicKey' => $providerPublicKey,
    'redirectUri' => $callbackUrl,
], $session, $users);
AuthManager::setAdapter($adapter);
$challenge = AuthManager::challenge('/flowdesk'); // 宿主重定向到 $challenge['loginUrl']
// 独立回调请求中重新装配同一 adapter/session，再执行：
// $result = AuthManager::complete($callbackParams); // code/state 等来自回调参数
```

飞书使用同一个适配器的预设工厂替换上面的 `$adapter`，其端点与字段映射由工厂提供：

```php
$adapter = OidcAuthAdapter::feishu([
    'clientId' => $feishuAppId,
    'clientSecret' => $feishuAppSecret,
    'redirectUri' => $callbackUrl,
], $session, $users);
AuthManager::setAdapter($adapter);
```

StarterKit 支持 `authAdapter` 实例或工厂，适配通用 OIDC、飞书或自定义 SSO：

```php
$kit = new \Plinth\DeckCore\Core\Host\DeckCoreStarterKit($conn, [
    'sessionStore' => $session,
    'authAdapter' => function ($users, $sessionStore, callable $routeAuthorizer) use ($oidcConfig) {
        return new OidcAuthAdapter($oidcConfig, $sessionStore, $users, $routeAuthorizer);
        // 飞书可改为 OidcAuthAdapter::feishu($feishuConfig, $sessionStore, $users, $routeAuthorizer)。
    },
]);
```

工厂接收 `DatabaseUserRepository`、可空 `SessionStoreInterface` 与路由授权器，返回 `AuthAdapterInterface`。
`handle()` 在请求期间使用该适配器，并恢复调用前的全局适配器。
未显式提供 `standardHostOptions['auth']` 时，StarterKit 为 `AuthHandler` 注入与认证适配器相同的
`sessionStore`，确保凭据 GET→POST 的 CSRF 状态和 OIDC 登录→回调状态跨请求保留。
`AuthHandler` 可挂载登录、回调、登出与状态接口；宿主需维持同一 Session，配置可信回调地址。
适配器负责 state、nonce、PKCE 和已返回 ID token 的签名/声明校验；
SSO 身份认证完成后，业务权限由 C2 决策。可注入 HTTP client 与 Session store 适配宿主设施。


四模式共用一个 StarterKit，由请求的 `Host` 决定可用登录方式：

1. 外接跳转登录：`auc-admin.example.com/login` 仅允许 `external`，跳到 AUC 等宿主 IdP。
2. 内网自带登录：`internal-admin.example.com/login` 允许 `['local', 'feishu']`，显示密码表单和飞书按钮。
3. 外部自带登录：`external-admin.example.com/login` 仅允许 `['local']`；隐藏飞书按钮和 app ID，
   服务端拒绝直接飞书登录与 JSAPI 换会话，即使 UA 是 Lark/Feishu 也不自动跳转。
4. 飞书客户端免登：内网域名遇到 Lark/Feishu UA 时，`/login` 自动跳到本地飞书登录路由，
   再跳飞书 authorize；容器也可通过 JSAPI 获取 `code` 后 POST 到 in-app 接口建立同一会话。

下面直接复用已有 `$conn`（`ConnectionInterface`）和宿主提供的 `$aucAdapter`（`AuthAdapterInterface`）；
环境变量提供飞书凭据、当前 Spoke 节点密钥和已存在且仅服务账号可写的 nonce 目录：

```php
use Plinth\DeckCore\Core\Auth\PhpSessionStore;
use Plinth\DeckCore\Core\Federation\FederationSpokeClient;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;

$session = new PhpSessionStore();
$nodeKey = 'orders-admin';
$kit = new DeckCoreStarterKit($conn, [
    'nodeKey' => $nodeKey,
    'sessionStore' => $session,
    'authProviders' => [
        'local' => true,
        'feishu' => [
            'clientId' => getenv('FEISHU_APP_ID'),
            'clientSecret' => getenv('FEISHU_APP_SECRET'),
        ],
        'external' => $aucAdapter,
    ],
    'defaultProvider' => 'local',
    'loginPolicy' => [
        'defaultMethods' => ['local'],
        'hostPolicies' => [
            'auc-admin.example.com' => ['methods' => ['external']],
            'internal-admin.example.com' => [
                'methods' => ['local', 'feishu'],
                'feishuInAppAuto' => true,
            ],
            'external-admin.example.com' => ['methods' => ['local']],
        ],
    ],
    'authHandlerOptions' => [
        'loginPath' => '/login',
        'feishuAppId' => getenv('FEISHU_APP_ID'),
    ],
    'federationSpoke' => [
        'nodeKey' => $nodeKey,
        'sharedSecret' => getenv('FLOWDESK_NODE_SECRET'),
        'nonceConsumer' => FederationSpokeClient::fileNonceConsumer(getenv('FLOWDESK_NONCE_DIR')),
    ],
]);
// 每次请求重新装配，继续使用宿主同一 Session；由宿主 HTTP adapter 输出 ResponseSpec。
$response = $kit->handle(\Plinth\DeckCore\Core\Http\RequestContext::fromGlobals());
```

`loginPolicy` 也可传 `AuthLoginPolicyResolver` 实例，`$kit->loginPolicy()` 返回同一解析器。
`authProviders` 非空且未传 `authAdapter` 时自动组装 `CompositeAuthAdapter`；支持 `local` 实例、
`feishu` / `oidc` 配置数组或 `OidcAuthAdapter` 实例，以及 `external` 适配器实例。
显式 `authAdapter` 实例/工厂优先；不传新选项时保持原有账号登录行为。
`federationSpoke` 快捷项覆盖 `authHandlerOptions['federationSpoke']`。
宿主应校验 Host 白名单；解析器不信任转发头，代理信任由宿主配置。

飞书 JSAPI 回调拿到 `code` 后，在内网域名以同源请求换会话：

```js
await fetch('/api/flowdesk/auth/feishu/in-app', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ code }),
});
```

Hub → Spoke：Hub 上已登记相同 `nodeKey`、共享密钥并授予用户目标节点权限后签发短时令牌：

```php
$token = $hubKit->federationHub()->issueSpokeToken($subjectKey, 'orders-admin', 60, ['orders:view']);
```

宿主将令牌安全交给目标 Spoke 的浏览器请求，随后在 Spoke 同源执行：

```js
await fetch('/api/flowdesk/auth/federation/exchange', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
});
```

成功后当前会话的 `provider` 为 `federation`；同一令牌重放兑换返回 `401`（`AUTH_REJECTED`）。
不要通过 URL 查询串传递 token；服务端默认强制要求配置 `nonceConsumer`
（如 `FederationSpokeClient::fileNonceConsumer(...)`）或 `spokeClient`，
未配置时 fail-closed 返回 `503`。多机器需注入共享存储的
`nonceConsumer($nonce, $claims)`，仅首次消费返回严格 `true`。
身份交换与路由授权独立：未传 `federationAuthorizer` 时联邦路由授权默认拒绝。
宿主可提供 `federationAuthorizer($user, $path, $method, $scope, $nodeKey)`，
同时校验目标节点、令牌 scope 和本地最新权限，只有严格返回 `true` 才放行。

| 核心 API | 用途 / 返回 |
| :--- | :--- |
| `OidcAuthAdapter::__construct($config, $session, $users, $authorizer, $httpClient, $clock)` | 通用 OIDC 装配；后五参可省略 |
| `OidcAuthAdapter::feishu($config, $session, $users, $authorizer, $httpClient)` | 飞书预设；后四参可省略 |
| `AuthLoginPolicyResolver::__construct($config)` / `resolve($request)` | 按 Host、UA 解析四模式登录策略 |
| `CompositeAuthAdapter` | 聚合认证源、会话选择及联邦身份 |
| `DeckCoreStarterKit::loginPolicy()` | 返回可空的统一登录策略解析器 |
| `GET /api/flowdesk/auth/methods` | 当前域名可用登录方式；仅允许飞书时公开 feishuAppId |
| `GET /login` / `POST /login` | 配置 loginPath 后挂载；策略入口 / 带 CSRF 的账号登录 |
| `POST /api/flowdesk/auth/feishu/in-app` | JSON code、可选 redirectUri；JSAPI 授权码换会话 |
| `POST /api/flowdesk/auth/federation/exchange` | JSON token 或 Bearer token；验证 Hub HMAC、节点及 nonce 后建会话 |
| `AuthManager::setAdapter($adapter)` | 注册当前认证适配器 |
| `AuthManager::challenge($returnUrl)` / `complete($callback)` | 发起登录 / 完成回调 |
| `AuthManager::status()` / `logout()` | 查询当前身份 / 结束会话 |

## 7. C2：独立 RBAC 与权限审计

角色按节点隔离，显式 deny 优先于 grant 和通配符；`legacy_auc` 仅在配置回退授权器时委托旧系统。
以下为独立模式最小示例：

```php
use Plinth\DeckCore\Core\Access\AccessCatalog;
use Plinth\DeckCore\Core\Access\AccessDecisionService;
use Plinth\DeckCore\Core\Access\DatabaseAccessPolicyRepository;
use Plinth\DeckCore\Core\Access\PermissionInspectorService;

$catalog = new AccessCatalog();
$catalog->addPage([
    'pageKey' => 'orders',
    'title' => '订单',
    'path' => '/flowdesk/orders',
    'apiPrefix' => '/api/flowdesk/orders',
    'capabilities' => ['view', 'write', 'export'],
]);
$policies = new DatabaseAccessPolicyRepository($conn);
$policies->saveRole([
    'role_key' => 'order_reader',
    'permissions' => ['orders:view'],
], 'default');
$policies->saveSubjectAccess('user:42', [
    'auth_mode' => 'flowdesk',
    'roles' => ['order_reader'],
    'extra_denies' => ['orders:export'],
], 'default');
$decision = new AccessDecisionService($policies, $catalog);
$allowed = $decision->can('user:42', 'orders:view', 'default');
$inspector = new PermissionInspectorService($policies, $catalog, $decision);
$explanation = $inspector->inspectSubject('user:42', 'default');
```

业务写入入口必须主动执行 `can()` / `authorizeRoute()` 并处理拒绝结果，菜单过滤只控制可见性。
使用 `AccessHandler` 提供管理接口时，注入宿主的管理授权回调；未配置回调默认拒绝管理。

| 核心 API | 用途 / 返回 |
| :--- | :--- |
| `saveRole($role, $nodeKey)` / `saveSubjectAccess($subjectKey, $policy, $nodeKey)` | 保存角色 / 账号策略；可带版本前置条件 |
| `AccessDecisionService::evaluate($subjectKey, $nodeKey)` | 有效授权、拒绝、数据范围与命中来源 |
| `can($subjectKey, $capability, $nodeKey)` / `authorizeRoute($subjectKey, $path, $method, $nodeKey)` | 能力 / 路由授权判定 |
| `filterMenuTree($subjectKey, $menus, $nodeKey)` / `dataScope($subjectKey, $nodeKey)` | 菜单过滤 / 数据范围 |
| `PermissionInspectorService::inspectSubject($subjectKey, $nodeKey)` | 正向审计：账号可访问范围与原因 |
| `findSubjectsWithCapability($capability, $nodeKey)` / `findSubjectsWithScopeValue($dimension, $value, $nodeKey)` | 反向审计：能力 / 数据维度授权账号 |
| `findLegacyDelegatedSubjectsForCapability($capability, $nodeKey)` | 单独列出仍依赖旧授权器的账号 |

`UserAdminHandler` 默认由 StarterKit 挂载，管理操作要求当前节点 `users:manage`，自助改密只要求有效本地身份。
账号删除采用 `/status` 停用；重置密码或自助改密后，旧的本地登录会话在下次校验时失效。
所有账号变更写入脱敏审计，密码与 hash 不进入响应或日志。

| 账号 API（前缀 `/api/flowdesk/users`） | 契约 |
| :--- | :--- |
| `GET /list` | 分页列出账号 |
| `POST /create` | username、password 与可选资料 |
| `POST /update` | user_id、nickname / email / roles / meta |
| `POST /status` | user_id、status（0 / 1） |
| `POST /reset-password` | user_id、new_password；管理重置 |
| `POST /change-password` | current_password、new_password；只修改当前身份，忽略调用者传入的 user_id |

Access API 共 11 个端点；`GET /api/flowdesk/access/subjects?role_key=...` 支持按角色、keyword 和分页查绑定。
StarterKit 将非默认 `nodeKey` 与 `AuditLogger` 传入 AccessHandler，角色和绑定变更记录 before/after 差异。

## 8. C5：全局审计中心

审计日志按节点存储，`AuditLogger` 自动捕获当前操作者、脱敏敏感字段并计算 before/after 差异。
下面沿用 C2 的 `$decision`；`$kernel` 为已经建立的 `DeckCoreKernel`。

```php
use Plinth\DeckCore\Core\Audit\AuditLogger;
use Plinth\DeckCore\Core\Audit\DatabaseAuditRepository;
use Plinth\DeckCore\Core\Http\AuditHandler;

$auditRepo = new DatabaseAuditRepository($conn);
$audit = new AuditLogger($auditRepo);
$auditRecord = $audit->recordSuccess('orders', 'update', [
    'node_key' => 'default',
    'target_type' => 'order',
    'target_id' => '42',
    'before' => ['status' => 'pending'],
    'after' => ['status' => 'paid'],
]);
$page = $auditRepo->search(['category' => 'orders', 'page' => 1, 'pageSize' => 20], 'default');
$kernel->mount(new AuditHandler($auditRepo, $decision));
```

日志写入与业务事务的关系由宿主明确决定；`AuditLogger` 默认抛出存储失败，
仅在明确接受丢失审计日志时通过构造参数 `failSilently` 开启静默模式。

| 核心 API | 用途 / 返回 |
| :--- | :--- |
| `AuditLogger::record($event, $request)` | 写入结构化事件；可带 `RequestContext` |
| `recordSuccess()` / `recordDenied()` / `recordFailure()` | 固定结果类别的便捷写入，参数为 category、action、extra、request |
| `DatabaseAuditRepository::findById($id, $nodeKey)` | 查询单条记录 |
| `search($filters, $nodeKey)` | 返回 items、total、page、pageSize |
| `exportRows($filters, $nodeKey, $maxRows)` / `purgeBefore($cutoffDatetime, $nodeKey)` | 有界导出 / 保留期清理 |
| `AuditHandler::registerRoutes($dispatcher, $prefix)` | 挂载列表、详情、CSV 导出和清理，共 4 个端点；要求对应审计权限 |

`GET /api/flowdesk/audit/logs` 和导出支持 `keyword` 过滤。
`POST /api/flowdesk/audit/logs/purge` 接收 `before`（`Y-m-d H:i:s`），仅删除目标节点早于截止时间的记录；
必须单独授予 `audit:purge`，`audit:view` 与 `audit:export` 不包含清理权限。

## 9. C6：Hub-Spoke 多后台联邦

Hub 沿用 C2 的 `$decision`，按目标节点的策略计算权限；节点共享密钥只在服务端使用。
管理员先保存节点；Spoke 提交签名目录与心跳后，Hub 才能聚合其已授权菜单。

```php
use Plinth\DeckCore\Core\Federation\DatabaseFederationNodeRepository;
use Plinth\DeckCore\Core\Federation\FederationHubService;
use Plinth\DeckCore\Core\Federation\FederationSpokeClient;
use Plinth\DeckCore\Core\Http\FederationHandler;

$nodes = new DatabaseFederationNodeRepository($conn);
$nodes->saveNode([
    'node_key' => 'spoke-a',
    'base_url' => 'https://spoke-a.example.com',
    'shared_secret' => $sharedSecret,
]);
$hub = new FederationHubService($nodes, $decision);
$kernel->mount(new FederationHandler($nodes, $hub, $decision, null, 'default'));

// Spoke 侧：$spokeCatalog 为该节点实际资源目录；宿主自行选择 HTTP client。
$spoke = new FederationSpokeClient(null, $atomicNonceConsumer);
$packet = $spoke->buildSignedHeartbeat($spokeCatalog, 'spoke-a', $sharedSecret);
// POST Hub /api/flowdesk/federation/heartbeat：body 必须原样使用 $packet['rawBody']，
// X-DeckCore-Timestamp = $packet['timestamp']，X-DeckCore-Signature = $packet['signature']。

// 在 spoke-a 的节点策略中授予 user:42 orders:view 后，由 Hub 签发：
$token = $hub->issueSpokeToken('user:42', 'spoke-a', 120, ['orders:view']);
$claims = $spoke->verifyHubToken($token, 'spoke-a', $sharedSecret);
```

`$atomicNonceConsumer` 为宿主提供的 `function ($nonce, array $claims)`：
以节点 + nonce 为键，原子存储至 `exp + 30`，首次消费严格返回 `true`。
多进程部署必须使用共享存储；省略 consumer 时仅提供进程内防重放。
可用 `FederationSpokeClient::fileNonceConsumer($sharedDirectory)` 创建文件锁与原子消费器；
所有进程必须使用同一个可写共享目录，多机部署也必须共享该存储。
验证后的 subject/scope 如何建立本地会话由宿主决定。管理接口要求当前节点 `federation:manage`，
菜单和令牌接口要求登录；心跳使用签名原文认证。令牌 TTL 为 1～600 秒，时钟容差为 30 秒。

| 核心 API | 用途 / 返回 |
| :--- | :--- |
| `listNodes($includeDisabled)` / `findNode($nodeKey, $includeSecret)` | 公共记录默认不含 shared_secret |
| `saveNode($node)` / `deleteNode($nodeKey)` | 注册、更新、删除；更新可传 expected_revision |
| `FederationHubService::aggregatedMenuTree($subjectKey)` | 按节点分组的可见菜单 |
| `issueSpokeToken($subjectKey, $targetNodeKey, $ttlSeconds, $scope)` | 签发不超过有效权限的短期令牌 |
| `acceptSpokeHeartbeat($nodeKey, $timestamp, $signature, $rawBody, $payload)` | 核验签名和原文一致性后写入心跳 |
| `FederationSpokeClient::buildSignedHeartbeat($catalog, $nodeKey, $sharedSecret)` | 返回 rawBody、timestamp、signature |
| `verifyHubToken($token, $expectedNodeKey, $sharedSecret, $nonceChecker)` | 验证目标节点、签名、时效与 nonce |
| `FederationHandler::registerRoutes($dispatcher, $prefix)` | 注册七个联邦端点，见下文 |

联邦端点：GET nodes、GET nodes/detail、POST nodes/save、POST nodes/delete、
GET menus、POST token、POST heartbeat。

`GET /api/flowdesk/federation/nodes/detail?node_key=...` 返回脱敏详情。
节点记录包含 `heartbeat_age_seconds`、`stale` 和 `effective_health_status`；超过默认 300 秒的心跳标记过期，
不会继续显示历史 healthy 为有效健康状态。启用节点必须配置 `shared_secret`；无密钥草稿须设 `status => 0`。
StarterKit 默认关联联邦审计，节点保存、删除与令牌签发记录操作者和目标，不记录共享密钥或令牌。

## 10. 代码风格、可读性与 Review 规范

- **PSR-12 舒展排版**：多参数构造函数逐参换行；长数组与复杂条件分行，单行尽量不超过 120 字符。
  方法职责单一，依次呈现输入校验、业务决策、持久化与输出，避免压缩成难以审阅的表达式。
- **文档覆盖**：100% 类与接口有 Docblock，说明职责、边界、不变量；所有 private/protected 属性有 `@var`。
  public 方法 PHPDoc 覆盖率至少 90%，新增与本轮整理的方法全部补齐；包含 `@param`、`@return`、关键 `@throws`
  以及数组结构、回调参数和副作用说明。
- **公共校验复用**：通用节点、可选字符串、正整数、JSON 与重复键判断复用 `Core\Support\InputGuard`。
  不同模块的历史异常文案、空白处理、数值上限与重试范围通过小型边界适配保留，禁止复制整套校验实现。
- **兼容性与边界**：Core 零框架耦合；兼容 PHP 7.2～8.5，禁止使用 PHP 7.4+/8.x 专属语法，
  可空类型显式使用 `?Type $arg = null`。Warning / Deprecated 按异常检查。
- **迁移不可变**：001～008 的 SQL 字节、执行顺序与 SHA-256 checksum 不得修改。
  SQL 定义集中于 `BuiltinMigrations::registerAll()`，新需求注册新迁移；重构前记录 `plan()`，
  重构后通过 PHP 严格断言逐条 SQL 与 checksum 一致，至少覆盖 MySQL 5.6 / 8.0 / PostgreSQL / SQLite。
- **Review 与验证**：复核真实类/方法签名、异常类型/文案、边界值、JSON 失败、并发版本和拒绝授权分支。
  仅写可重复运行的行为/契约测试，禁止源码文本或正则断言。运行第 5 节四版本 4 Gate；
  离线检查省略 `FLOWDESK_REQUIRE_REAL_MYSQL=1`，不替代实际改动迁移时的 MySQL 5.6.43 双跑验证。
  评审发现按严重程度排序，附文件路径与行号，未覆盖的验证明确标记“待验证”。


## 11. C7：AI 取数 2.5 与轻量嵌入式 BI 看板

语义目录限定数据集、维度、指标和返回列；结构化 DSL 使用绑定参数，自动推断图表并返回数值汇总。
以下沿用 `$conn`、C2 的 `$decision`、C5 的 `$audit` 与 `$kernel`；`$readOnlyConn` 为宿主配置的只读查询连接，
`$llmProvider` 接收一个 payload 数组，返回 SQL/DSL 计划数组或 JSON；省略时仍可执行 DSL。

```php
use Plinth\DeckCore\Core\Analytics\SemanticCatalog;
use Plinth\DeckCore\Core\Analytics\AiQueryPlanner;
use Plinth\DeckCore\Core\Analytics\BiQueryExecutor;
use Plinth\DeckCore\Core\Analytics\DatabaseBiDashboardRepository;
use Plinth\DeckCore\Core\Http\BiDashboardHandler;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;

$catalog = new SemanticCatalog([[
    'dataset_key' => 'sales',
    'source' => 'sales_daily',
    'time_column' => 'day',
    'dimensions' => [['key' => 'day', 'column' => 'day', 'type' => 'date']],
    'metrics' => [['key' => 'revenue', 'expression' => 'SUM(amount)']],
    'scope_dimensions' => ['orgs' => 'org_id'],
    'allowed_columns' => ['day'],
]]);
$planner = new AiQueryPlanner($catalog, $llmProvider, ['maxRepairAttempts' => 1]);
$executor = new BiQueryExecutor($readOnlyConn, $catalog, $planner, ['maxLimit' => 1000]);
$repo = new DatabaseBiDashboardRepository($conn);
$kernel->mount(new BiDashboardHandler($repo, $catalog, $executor, $decision, $audit));
$result = $executor->execute([
    'dataset_key' => 'sales',
    'dimensions' => ['day'],
    'metrics' => ['revenue'],
], ['orgs' => ['org-a']]); // scope 必须来自服务端可信权限。

// 或使用 StarterKit 自动接线（与上面的手动挂载二选一）：
$kit = new DeckCoreStarterKit($conn, [
    'biCatalog' => $catalog,
    // 显式 biLlmProvider（含 null）优先；省略时可自动创建 OpenAiCompatibleLlmProvider：
    'biLlmConfig' => [
        'base_url' => $modelBaseUrl, // 例如带 /v1 的服务根地址，自动追加 /chat/completions
        'api_key' => $modelApiKey,
        'model' => $modelName,
    ],
    'biQueryConnection' => $readOnlyConn,
    'biPlannerOptions' => ['maxRepairAttempts' => 1],
    'biExecutorOptions' => ['maxLimit' => 1000],
    'mountBiApi' => true, // 默认挂载十四个端点；显式 false 关闭，getter 仍可使用。
]);
```

默认 RBAC **fail closed**：登录且具备当前节点 `bi:view` / `bi:query` / `bi:manage` / `bi:share` 才能访问对应接口。
`biAuthorizer` 可替换能力判断，必须严格返回 `true`，宿主同时承担身份与节点授权校验。
`ReadOnlySqlGuard` 拒绝多语句、写操作、系统表、未授权来源，并限制外层 LIMIT；原始 SQL 默认关闭。
`/query` 从 C2 注入 `dataScope`，DSL 将其编译成绑定条件，显式空列表生成 `1 = 0`。
当 `dataScope` 命中数据集的 `scope_dimensions`（包括显式空列表）时，AI 规划及修复提示携带
`require_dsl: true`，模型必须返回结构化 `dsl`；原始 AI SQL 一律 fail closed，不能通过 WHERE 列名或 UNION 绕过。
未指定 `dataset_key` 时检查整个目录；直接原始 SQL 即使启用 `allowRawSql`，只要目录中存在匹配的行权限维度也会拒绝。
未激活匹配行权限时，模型原始 SQL 继续通过 guard，执行失败最多自动修复一轮，修复结果再次校验。
SQL guard 不替代数据库授权；列白名单仅裁剪输出，不替代列访问授权。
`private` 看板仅所有者或具备当前节点 `bi:manage` 的操作员可见，历史空所有者记录保持可见；
列表在 SQL 层过滤以保证 total 与分页准确，详情和创建分享也执行相同的所有权检查，`bi:share` 不能绕过。

分享创建仅返回一次明文 token，数据库只存 SHA-256；查询检查到期与撤销状态。
匿名 `/shared/view` 仅执行已保存的结构化 widget，强制叠加已存 `allowed_params`，忽略 URL 中 SQL、question 和覆盖约束的输入；
分享结果隐藏 SQL 与查询定义。创建时把签发者可信 C2 `dataScope` 固化为 `allowed_params['_scope']` 上限，
与请求约束取交集；省略限制或提交更宽值不能扩大分享范围，显式空交集禁止返回数据。
分享执行使用创建时固化的上限，不继承浏览者的 C2 scope。
DSL 支持 `time_grain=day|week|month` 与可选 `time_field`，周以周一开始；StarterKit 自动传入查询连接的数据库能力。
`POST /dashboards/run` 要求 `bi:view` 和 `bi:query`，将保存的全局 filters 与调用者覆盖项合并，
再与 widget 条件及可信 scope 以 AND 组合；每个 widget 明确返回 `status=ok|error`，错误不暴露 SQL。
显式 filters 非空时，AI 规划与修复必须返回 DSL，即使没有行级 scope 也不能回退原始 SQL。

手动挂载可选传入 `AuditLogger`，记录查询、保存、删除、分享和撤销的标识，不写 token、SQL 或结果行；StarterKit 默认关联 C5 审计，并将主数据库作为 `txDb`，让 BI 变更和审计写入共同提交或回滚。
手动装配也可在 `BiDashboardHandler` 第 9 个参数传入与仓库、审计共用的事务连接。

| API（前缀 `/api/flowdesk/bi`） | 权限 / 契约 |
| :--- | :--- |
| `GET /semantic` | `bi:view`；合并代码目录与当前节点启用的数据集，输出公共字典 |
| `GET /datasets` | `bi:manage`；当前节点可编辑数据集（含禁用） |
| `POST /datasets/save` / `POST /datasets/delete` | `bi:manage`；保存前校验语义 schema，删除按 dataset_key |
| `POST /dashboards/run` | `bi:view` + `bi:query`；dashboard_key、可选 filters；逐 widget 返回结果或错误 |
| `GET /dashboards/shares` | `bi:share`；按 dashboard_key 列出分享元数据，不返回 bearer token |
| `POST /query` | `bi:query`；DSL / 自然语言查询，注入 C2 scope；返回 rows、chart、summary |
| `GET /dashboards` / `GET /dashboards/detail` | `bi:view`；分页列表 / 按 dashboard_key 取详情 |
| `POST /dashboards/save` / `POST /dashboards/delete` | `bi:manage`；保存可传 expected_revision，冲突 409；删除撤销分享 |
| `POST /dashboards/share` | `bi:share`；dashboard_key、allowed_params、ttl_seconds（60～7776000，默认 604800） |
| `POST /dashboards/share/revoke` | `bi:share`；按 share_id 立即撤销 |
| `GET /shared/view` | 有效 share_token 或 X-DeckCore-Share-Token；无需登录；到期或撤销返回 403 |
| `biCatalog()` / `biPlanner()` / `biExecutor()` / `biRepository()` | StarterKit 服务 getter；仓库使用主连接和 tablePrefix，查询可使用独立连接 |


## 12. C8：多租户隔离（tenant_id 一等公民与策略隔离）

`008_tenant_isolation` 创建租户目录与成员表；业务表由宿主自行增加 `tenant_id` 列并规划索引。
StarterKit 默认创建 `DatabaseTenantRepository`、`TenantResolver`，挂载 `TenantHandler` 的八个端点，
注册 `tenant` capability 分组（完整权限名为 `tenant:manage`）。仓库使用主连接及 `tablePrefix`；
`tenantRepository()` / `tenantResolver()` 返回同一组服务。最小配置如下（`$db` 为 `ConnectionInterface`）：

```php
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\ResponseSpec;
use Plinth\DeckCore\Core\Tenant\TenantContext;
use Plinth\DeckCore\Core\Tenant\TenantScopedQuery;

$kit = new DeckCoreStarterKit($db, [
    'nodeKey' => 'platform',
    'tenantResolverOptions' => [
        'baseDomain' => 'example.com',          // acme.example.com => acme
        'hostMap' => ['portal.example.net' => 'acme'],
        'allowHeader' => true,                 // X-DeckCore-Tenant: acme
        'allowQuery' => false,
    ],
    'tenantAuthorizer' => null,                // 默认由 C2 检查平台节点 tenant:manage
    'mountTenantApi' => true,                  // 仅显式 false 关闭路由及分组，保留 getter
]);
$kit->migrate();
$repo = $kit->tenantRepository();               // DatabaseTenantRepository
// 可信管理/初始化流程执行，禁止直接接受未授权客户端配置。
$repo->saveTenant([
    'tenant_id' => 'acme',
    'name' => 'Acme',
    'domains' => ['acme.example.net'],
    'quotas' => ['items' => 1000],
]);
$repo->assignMember('acme', 'alice', 'admin');

// 后台任务使用有界上下文；业务表 items 须已存在且包含 tenant_id。
TenantContext::runWith('acme', function () use ($db, $repo) {
    $node = TenantContext::scopedNodeKey(TenantContext::requireTenantId(), 'platform');
    // C2 的角色、账号绑定、决策调用须统一使用 $node；平台管理仍使用可信 platform 节点。
    $query = TenantScopedQuery::apply($db->table('items'));
    $tenant = $repo->findTenant(TenantContext::requireTenantId());
    TenantScopedQuery::checkQuota($tenant, 'items', (clone $query)->count());
    $db->table('items')->insert(TenantScopedQuery::stampInsert(['title' => 'Example']));
});

// 专用租户业务 dispatcher：在宿主完成身份认证后执行 before hook。
$business = new HttpDispatcher();
$business->before($kit->tenantResolver()->middleware());
$business->get('/api/items', function () use ($db) {
    return ResponseSpec::success(['items' => TenantScopedQuery::apply($db->table('items'))->select()]);
});
try {
    $response = $business->dispatch($request);  // $request 为宿主创建的 RequestContext
} finally {
    TenantContext::clear();                    // 长驻 worker 每个请求都必须执行
}
```

选择器优先级为 header → 显式启用的 query → hostMap → 仓库域名 → 单级子域名 → 配置的 defaultTenant。
`Host` 必须由宿主代理边界校验，resolver 不信任 forwarded host。middleware 会先清除旧上下文，
再核验租户及当前成员；它是 before hook，请求完成后的清理由宿主 `finally` 保证。
只在租户业务路由安装该 hook，登录、平台租户管理等入口按各自认证授权流程处理；
StarterKit 挂载管理 API 不会自动给所有业务查询加过滤，也不会自动安装租户 middleware。

安全不变量：

- 默认 `allowQuery=false`，仅带 `?tenant_id=...` 不会安装上下文；没有其他选择器时，需租户操作返回 400。
- 已暂停租户返回 403，平台成员检查 bypass 也不能绕过停用；非成员访问租户业务返回 403。
  middleware 的成员验证依赖已认证的 `CurrentSubject`；宿主须先拒绝匿名请求。
- `apply()` 约束查询，`stampInsert()` 拒绝跨租户伪造，`assertRecordBelongs()` 对缺失、无效、异租户记录返回 403。
  所有读写路径都须使用隔离约束；配额达到正整数上限返回 429，硬并发配额还需宿主事务/锁保证。
- 跨租户重复占用域名返回 409，停用租户的域名仍不可被抢占；`expected_revision` 乐观锁冲突返回 409。
- 空租户及 `default` 保持历史 nodeKey；其他租户使用 `t:<id>:<node>`，总长超过 64 字符直接拒绝。
- `tenant:manage` 绑定构造时可信 authority node，客户端 `node_key` 不改变平台权限或审计归属。
  `tenantAuthorizer($subject, $capability, $authorityNode, $request)` 只有严格返回 `true` 才允许平台管理；
  `null` 使用 C2。租户 `admin` 仅管理本租户成员，普通 `member` 仅查看本租户详情。
  `/current` 供已认证调用者发现当前选择及自身活跃租户，不替代业务路由的成员验证。

API 前缀：`/api/flowdesk/tenants`；写操作记录租户审计，成功响应使用标准 `content` 信封。

| 方法与路径 | 权限与行为 |
| --- | --- |
| `GET /current` | 已认证；返回当前解析结果及调用者的活跃成员租户 |
| `GET /` | 平台 `tenant:manage`；租户分页列表 |
| `GET /detail` | 平台或本租户活跃成员；`tenant_id` 必填 |
| `POST /save` | 平台；创建/更新，支持 `expected_revision` |
| `POST /status` | 平台；`tenant_id`、`status`（1 启用 / 0 停用） |
| `GET /members` | 平台或本租户 `admin`；成员列表 |
| `POST /members/save` | 平台或本租户 `admin`；`tenant_id`、`subject_key`、可选 `role_key` |
| `POST /members/remove` | 平台或本租户 `admin`；按 `tenant_id`、`subject_key` 移除 |

## 13. C9：独立 Composer 发包规范与自动化 CI 门禁

本目录可以作为 `plinth-lab/deckcore` 独立 Git 仓库的根目录；`composer.json`、`src/`、`bin/`、
`.github/workflows/flowdesk-ci.yml`、README 和 CHANGELOG 一起维护。独立门禁不读取宿主工程、
宿主 `vendor/` 或兼容层 bootstrap，不依赖框架安装，也不发起外部 HTTP 请求。

### 13.1 本地门禁与包清单

在独立包根目录执行（需 PHP CLI、JSON、PDO 和 `pdo_sqlite`）：

```bash
composer validate --strict --no-check-publish
php bin/verify-package-release.php
php bin/verify-package-release.php --json
composer ci:package
composer ci:lint
```

四项门禁依次核对 Composer 清单与真实 `DeckCoreMigrator::plan()` 的八项迁移、PSR-4 映射和
Core 宿主引用边界、`src/` 与 `bin/` 的 PHP 编译、真实内存 SQLite 冒烟链路。边界扫描采用
PHP token，排除注释及字符串，并检查隐式 nullable 参数。语法门禁优先在独立进程中批量
OPcache 编译；无 OPcache 时回退到当前 `PHP_BINARY -l`，PHP 8.3+ 批量传入文件路径，
更早的 PHP 逐文件回退，耗时取决于文件数。

冒烟测试在 `E_ALL` 且 Warning 转异常下，执行两遍迁移、StarterKit 管理员初始化、本地登录、
四模式登录策略、RBAC/能力组、审计关键词检索、联邦签名心跳与令牌交换、BI DSL/时间粒度，
以及租户生命周期、成员撤销和数据隔离。`--lint-only` 与 `--skip-smoke` 均只跳过运行态冒烟，
仍执行清单、边界和语法门禁；失败退出码为 1。低 bcrypt cost 仅用于测试适配器夹具，
管理员初始化仍走生产仓储默认密码哈希逻辑。

`extra.flowdesk.releaseVersion` 是包的发布版本；`migrations` 与真实内置迁移键有序一致，
`modules` 列出 auth/access/audit/federation/analytics/tenant/starter。`ext-curl` 和 `ext-openssl`
为可选建议，分别用于 OIDC/飞书/LLM HTTP 传输和 RS256 ID-token 验签。
Composer archive 排除 Demo、Examples、`.github`、根 `.DS_Store` 和日志；CI 工作流仍保留在 Git 仓库。

### 13.2 私有 Satis / Packagist 发布步骤

1. 将本目录提取为独立 Git 仓库，在仓库根目录启用此 GitHub Actions 工作流；配置私有仓库访问权限，
   不把凭证写入 `composer.json`。宿主仓库中嵌套的工作流不会自动作为独立包工作流运行。
2. 更新 `extra.flowdesk.releaseVersion` 和 CHANGELOG，运行上述 Composer 校验及完整包门禁，
   确认 CI 四版本全部通过；迁移变更还需遵循各数据库的兼容性验收规则。
3. 在独立仓库创建并推送与清单严格对应的版本标签，例如清单版本 `1.0.0` 对应 `v1.0.0`。
   发布标签须为 `vX.Y.Z`；独立 tag-release job 拒绝格式错误或与清单不一致的标签。
4. Satis：在受控 Satis 配置中登记独立包的 VCS 地址和所需版本范围，使用现有 Satis 构建流程
   更新私有索引；Private Packagist：登记该独立仓库并配置同步/Webhook，等待标签版本被索引。
5. 消费项目通过其 `repositories` 指向私有索引，通过 Composer `auth.json` 或 CI secret 提供凭证，
   执行 `composer require plinth-lab/deckcore:^1.0`，核对锁定版本、迁移状态和可选传输扩展。

CI 使用 PHP **7.2 / 8.1 / 8.4 / 8.5** 矩阵，提供 `pdo_sqlite`、`json`、`curl`、`openssl`，
每个版本运行严格 Composer 校验与完整独立门禁。标签校验是单独 job；工作流只读仓库内容，
不会自动上传制品或向私有包仓库发布版本。


## 完整资产校验与并发租户作用域

`DeckCoreInstaller::inspectAssetManifest($dir, $options)` 递归检查入口、CSS、静态 imports、
动态 dynamicImports 和 assets，兼容 Vite 键值清单与嵌套 entry/moduleEntry。
每个引用必须是目录内非空文件，拒绝路径穿越及符号链接；循环依赖只遍历一次。
`version.json` 的 version 必须与清单 version（若声明）一致，支持 checksums 路径到 SHA-256 的映射。
options 可传 expectedVersion 和 checksums；doctor 的 assetOptions 使用同一格式。
缺失文件、版本或哈希不符会返回 ok=false、missing、error、remediation。

```sh
php bin/deckcore publish-assets \
  --assets-src /absolute/path/to/deckcore/packages/vue-runtime/dist-runtime \
  --assets-dest /absolute/path/to/host/public/static/deckcore \
  --expected-version 1.2.3 --checksums /absolute/checksums.json --overwrite
```

发布先验证完整源目录与全部复制文件，再暂存并验证新目录，切换失败恢复旧目录。
源校验失败不会创建或修改目标目录。覆盖已有目录采用加锁的两次 rename，存在短暂切换窗口；
零停机部署需由宿主在上层切换版本目录。返回 manifest_verified、verified_files 与 version，
doctor 也会报告缺失 CSS 或 chunk，并给出重新构建和发布命令。

`TenantScopedResourceFactory::runInTenant()` 在 finally 中恢复当前执行上下文的完整身份和 metadata。
PHP 8.1+ Fiber 使用弱引用键自动回收作用域；Swoole/OpenSwoole 使用协程专属上下文，
同步 PHP 7.2+ 保持原有行为。宿主仍需授权租户成员关系，并隔离数据库事务和 session。
