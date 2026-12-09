# Plinth DeckCore Community Edition（磐台开源社区版）

**简体中文** | [English](./README.en.md)

> **开箱即用的企业级运营中后台底座（MIT License · 免费商用）**
>
> 不用养专职前端，也不用从零搭权限和报表。连上现有数据库即可上线——后端写配置直接生成完整运营后台，开箱自带账号权限、10 万行类 Excel 表格、在线加字段、10 万项虚拟筛选与多主题工作台，兼容全部 PHP 7.2 ~ 8.5 新老项目。

[![License: MIT](https://img.shields.io/badge/License-MIT-amber.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.2%20~%208.5-777bb4.svg)](https://www.php.net/)
[![Vue 3](https://img.shields.io/badge/Vue-3.5%2B-42b883.svg)](https://vuejs.org/)

- **官网与在线文档**：https://plinth-lab.com/
- **直接体验在线后台（Demo）**：https://demo.plinth-lab.com/
- **开箱行业沙盒**：[总控中心 Hub](https://hub.plinth-lab.com/) · [海外买量发行后台](https://ua.plinth-lab.com/) · [游戏 GM 运营后台](https://game.plinth-lab.com/)
- **开源全家桶（MIT）**：
  - [plinth-lab/deckcore-community](https://github.com/plinth-lab/deckcore-community) — 开箱即用全栈中后台开源社区版（本仓库）
  - [plinth-lab/deckcore-ui](https://github.com/plinth-lab/deckcore-ui) — `@plinth-lab/deckcore-ui` Vue 3 企业组件库与 `WeakMap` 多容器主题引擎
  - [plinth-lab/deckcore-grid](https://github.com/plinth-lab/deckcore-grid) — `@plinth-lab/deckcore-grid` 10 万行类 Excel 虚拟网格与多列排序引擎
  - [plinth-lab/taskd](https://github.com/plinth-lab/taskd) — 零 Swoole 单二进制 Go 异步队列与 Cron 调度引擎
  - [plinth-lab/deckcore-mcp](https://github.com/plinth-lab/deckcore-mcp) — `@plinth-lab/deckcore-mcp` AI-Ready 本地 MCP Server & CLI
- **技术交流 QQ 群**：`1134554599` · **商务邮箱**：`contact@plinth-lab.com`

---

## 开箱即用：社区版直接自带什么？

| 业务模块 | 社区版开箱即得（MIT 免费商用） |
|---|---|
| **1. 零前端运营后台** | 后端声明 PHP Schema 即自动生成列表页、高级筛选、弹窗/抽屉表单、批量操作与明细子表，无需手写 Vue 页面 |
| **2. 在线加字段免发版** | 业务表留一个 JSON 容器即可在后台在线增删扩展字段、调整分组排序与选项联动 |
| **3. 10 万行类 Excel 报表** | 多维度聚合、日/周/月粒度联动、多列排序、框选实时求和、10 万项虚拟下拉/树选、14 套亮/暗主题 |
| **4. 权限安全与全版本兼容** | 内置认证、拒绝优先 RBAC、`WriteOriginGuard` CSRF 防线；原生支持 **PHP 7.2 ~ 8.5**（Laravel 11 / ThinkPHP 5 & 8 / PSR-7）与 **MySQL 5.6+ / PostgreSQL 11+ / SQLite 3** |

---

## 版本对比（Community 免费开源 vs Pro / Enterprise）

| 能力模块 | Community（MIT 开源） | Pro（永久买断） | Enterprise（企业全权） |
|---|---|---|---|
| 开箱即用 PHP 7.2~8.5 后台内核、RBAC、多库迁移、Laravel/TP 适配 | ✅ | ✅ | ✅ |
| Vue 3 工作台、14 套主题、10 万行类 Excel 网格与十万级虚拟下拉 | ✅ | ✅ | ✅ |
| 在线动态 JSON 扩展字段、选项联动与结构化明细子表 | ✅ | ✅ | ✅ |
| AI 报表副驾驶（异常波动诊断）与受控嵌入式 BI | — | ✅ | ✅ |
| 类飞书内嵌知识文档中心（目录树、富文本与历史版本对比） | — | ✅ | ✅ |
| AI 对话式自助导数工作台与可视化 `taskd` 任务中心 UI | — | ✅ | ✅ |
| 多后台 Hub-Spoke SSO 联邦（飞书/钉钉/企微/OIDC）与多租户隔离 | — | — | ✅ |
| 政企防篡改审计（最小留存/法律保全/SIEM 导出）与 Ed25519 离线授权 | — | — | ✅ |

详细报价与商业套件见官网：https://plinth-lab.com/pricing

---

## 30 秒本地跑起来

```bash
# 零依赖 SQLite 一键启动本地后台体验
php -S 127.0.0.1:8088 examples/sqlite-quickstart/index.php
```

```bash
# 如需自行二次开发 Vue 3 前端运行时
cd packages/vue-runtime
npm install && npm run typecheck && npm run build
```

## License

[MIT](./LICENSE) © 2026 Plinth Lab (磐石工坊)
