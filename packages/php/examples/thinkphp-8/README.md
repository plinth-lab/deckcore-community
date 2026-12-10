# ThinkPHP 8：完整接入、租户订单 CRUD 与收入报表

示例文件：[DeckCoreProvider.php](DeckCoreProvider.php)。
使用现有 ThinkPHP 8 工程及其支持的 PHP 运行时，安装所需 PDO 驱动。

## 复制与安装

1. 在宿主工程运行 `composer require plinth-lab/deckcore`；私有包/path 仓库方式见主 README。
2. 将 `DeckCoreProvider.php` 复制到 `app/DeckCoreProvider.php`。
3. 在 `app/service.php` 返回数组中加入 `app\DeckCoreProvider::class`。
4. 使用 ThinkPHP 原有数据库配置，默认连接通过 `Db::connect()->connect()` 交给 DeckCore。
5. 可选创建 `config/flowdesk.php`（四模式配置如下，默认 local 可省略）。
6. 准备同版本前端完整构建目录，执行：

```sh
read -s FLOWDESK_ADMIN_PASS
export FLOWDESK_ADMIN_PASS
export FLOWDESK_ADMIN_USER=admin
export FLOWDESK_ASSETS_SRC=/absolute/path/to/flowdesk-dist
php think flowdesk:install
unset FLOWDESK_ADMIN_PASS
php think run --host=127.0.0.1 --port=8000
```

访问 `http://127.0.0.1:8000/flowdesk/auth/login?mode=page`。
命令完成全量迁移、自定义订单迁移、两个节点的管理员绑定、成员分配、资源发布与 doctor。
服务注册路径包含 `/flowdesk`、`/flowdesk/*`、`/api/flowdesk/*`、`/flowdesk-example/*`；
不要用其他兜底路由覆盖它们。该 provider 同文件携带安装 Command，服务加载后注册命令。

示例使用 `PhpSessionStore`，不要为这些路由再挂另一套 session 或表单 token 中间件。
保留宿主其他路由原有安全策略；DeckCore 登录 nonce、业务 session token 和 Origin 检查均启用。
如果已有全局 session/CSRF 中间件，需按宿主策略为这些独立路由划定边界，或实现
`SessionStoreInterface` 统一 session，不能全局禁用其他业务的 CSRF。

## 四模式登录（运行时与 doctor 使用同一份配置）

默认无需配置，直接使用 `local` 账号密码。以下为互斥选择的配置示例，
写入宿主的配置文件；生产密钥从环境读取，不提交到 Git。

```php
// 模式一：独立本地账号（默认）。
return [
    'authProviders' => ['local' => true],
    'loginPolicy' => ['defaultMethods' => ['local']],
];
```

```php
// 模式二：企业 OIDC；替换为你已注册的 IdP 信息。
return [
    'authProviders' => ['oidc' => [
        'clientId' => getenv('OIDC_CLIENT_ID'),
        'clientSecret' => getenv('OIDC_CLIENT_SECRET'),
        'authorizationEndpoint' => getenv('OIDC_AUTHORIZATION_ENDPOINT'),
        'tokenEndpoint' => getenv('OIDC_TOKEN_ENDPOINT'),
        'userinfoEndpoint' => getenv('OIDC_USERINFO_ENDPOINT'),
        'issuer' => getenv('OIDC_ISSUER'),
        'jwsPublicKey' => getenv('OIDC_PUBLIC_KEY'),
        'redirectUri' => getenv('OIDC_REDIRECT_URI'),
    ]],
    'loginPolicy' => ['defaultMethods' => ['oidc']],
];
```

```php
// 模式三：飞书浏览器/端内自动登录，保留本地应急入口。
return [
    'authProviders' => [
        'local' => true,
        'feishu' => [
            'clientId' => getenv('FEISHU_APP_ID'),
            'clientSecret' => getenv('FEISHU_APP_SECRET'),
            'redirectUri' => getenv('FEISHU_REDIRECT_URI'),
        ],
    ],
    'loginPolicy' => [
        'defaultMethods' => ['local', 'feishu', 'feishu_in_app'],
        'hostPolicies' => [
            'admin.example.com' => [
                'methods' => ['local', 'feishu', 'feishu_in_app'],
                'feishuInAppAuto' => true,
            ],
        ],
    ],
];
```

```php
// 模式四：宿主已有 SSO，注入实现 AuthAdapterInterface 的真实 adapter。
// status() 返回 authenticated/provider/user，user.username 必须与成员和 RBAC 主体一致。
// challenge($returnUrl) 返回真实 SSO 登录 URL；complete($callback) 验证回调。
// authorize($path, $method) 默认拒绝未授权路径，不能固定返回 true。
return [
    'authProviders' => ['external' => $yourHostAuthAdapter],
    'loginPolicy' => ['defaultMethods' => ['external']],
];
```

`$yourHostAuthAdapter` 是宿主必须提供的身份实现，不能用演示用 `LocalAuthAdapter` 替代。
第三方 SSO 的注册、回调白名单、TLS、密钥和真实登录验收由宿主配置；doctor 仅检查
注册对象/配置与策略的一致性，不会访问 IdP。OIDC/飞书新用户仍须显式分配 workspace
成员和 scoped RBAC 权限，登录成功不代表拥有业务数据访问权。

## 多租户 CRUD 与报表验证

安装器创建 `example_orders`、`demo` 租户、初始管理员的成员关系，并分别在
`default` 与 `t:demo:default` 节点绑定 `super_admin`。实际业务示例入口：

- `/flowdesk/auth/login?mode=page`：账号密码登录页。
- `/flowdesk-example/demo/items`：新建、分页列表、编辑、删除订单，金额用整数分。
- `/flowdesk-example/demo/revenue`：租户订单数与收入报表；从 CRUD 页面直接进入。
- `/flowdesk`：已有 DeckCore 运行时外壳，需发布配套前端资源。

两张业务页面是 provider 中自包含的 HTML 页面，无需额外 Vue 编译即可照抄运行。
所有表名/字段由代码固定，参数值绑定，HTML 输出转义，写请求必须验证 session CSRF token。
空态、保存反馈、分页和返回入口均已包含。报表使用工厂分页读取后汇总，适合演示量级；
真实业务后台场景下，并发更新时报表并非一致性快照；大型数据应在同一 tenant 边界实现数据库侧聚合。

验证顺序：登录 → 新建两笔订单 → 编辑一笔 → 打开报表核对笔数和分金额 → 删除一笔
→ 再核对报表。创建另一个租户并分配另一账号后，替换 URL 中的租户应该返回 403；
不应仅根据 URL/header 中的 tenant_id 直接授权。跨租户主键的读取、更新和删除均返回 403，
不存在的主键返回 404。

`TenantScopedResourceFactory` 的默认设置为 `requireContext=true`、
`allowDefaultTenant=false`。先验证活跃成员，再 `runInTenant()`，再使用
`scopedNodeKey('default')` 进行业务能力检查。常驻进程顺序请求/嵌套调用会在 `finally`
中清理并恢复先前上下文。PHP 8.1+ Fiber 使用 WeakMap 隔离身份与 metadata，
Swoole/OpenSwoole 使用协程 getContext() 独立存储，支持交错挂起和恢复；新执行上下文不继承父租户。
数据库连接、事务与 session 仍须由宿主按并发运行时隔离，避免跨协程共享事务。

## 验收与部署

本示例源码兼容 PHP 7.2 的语法，但宿主框架须满足其自身 PHP 要求。
生产禁用开发服务器，配置 HTTPS、安全 session cookie 和正确的可信代理/Host 规则。
安装命令是部署操作，不在每次 HTTP 请求上自动迁移或建账号。

重复执行安装命令保留已有管理员密码。已有账号/角色/权限冲突会拒绝初始化，
仅在审核后通过 `DeckCoreInstaller::bootstrapAdmin(..., ['repairExisting' => true])` 显式修复。
静态资源发布使用完整版本目录，不能只复制入口 JS，需保留 chunks、vendor 和 CSS。
不需要修改 DeckCore 包源码或 ThinkPHP 5 线上宿主。示例目录随包版本维护，生成的资源和
宿主凭据不属于示例源码。


## 完整资产校验与并发租户作用域

`DeckCoreInstaller::inspectAssetManifest($dir, $options)` 递归检查入口、CSS、静态 imports、
动态 dynamicImports 和 assets，兼容 Vite 键值清单与嵌套 entry/moduleEntry。
每个引用必须是目录内非空文件，拒绝路径穿越及符号链接；循环依赖只遍历一次。
`version.json` 的 version 必须与清单 version（若声明）一致，支持 checksums 路径到 SHA-256 的映射。
options 可传 expectedVersion 和 checksums；doctor 的 assetOptions 使用同一格式。
缺失文件、版本或哈希不符会返回 ok=false、missing、error、remediation。

```sh
php bin/deckcore publish-assets --assets-src /absolute/dist --assets-dest /absolute/public/flowdesk \
  --expected-version 1.2.3 --checksums /absolute/checksums.json --overwrite
```

发布先验证完整源目录与全部复制文件，再暂存并验证新目录，切换失败恢复旧目录。
源校验失败不会创建或修改目标目录。覆盖已有目录采用加锁的两次 rename，存在短暂切换窗口；
零停机部署需由宿主在上层切换版本目录。返回 manifest_verified、verified_files 与 version，
doctor 也会报告缺失 CSS 或 chunk，并给出重新构建和发布命令。

`TenantScopedResourceFactory::runInTenant()` 在 finally 中恢复当前执行上下文的完整身份和 metadata。
PHP 8.1+ Fiber 使用弱引用键自动回收作用域；Swoole/OpenSwoole 使用协程专属上下文，
同步 PHP 7.2+ 保持原有行为。宿主仍需授权租户成员关系，并隔离数据库事务和 session。
