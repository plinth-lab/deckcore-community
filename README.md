# Plinth DeckCore Community Edition（磐台开源社区版）

**简体中文** | [English](./README.en.md)

> **零前端代码的 PHP 7.2 ~ 8.5 + Vue 3 Schema 驱动企业级中后台与报表底座（MIT License）**
>
> Zero-Frontend-Code Enterprise Admin & Reporting Kernel for PHP 7.2 ~ 8.5 + Vue 3 — declare Filters, Tables, Forms, Actions & Multi-Metric Reports in pure PHP.

[![License: MIT](https://img.shields.io/badge/License-MIT-amber.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.2%20~%208.5-777bb4.svg)](https://www.php.net/)
[![Vue 3](https://img.shields.io/badge/Vue-3.5%2B-42b883.svg)](https://vuejs.org/)

- **官网与在线文档**：https://plinth-lab.com/
- **全栈实机后台演示**：https://demo.plinth-lab.com/
- **开箱行业后台沙盒**：[总控中心 Hub](https://hub.plinth-lab.com/) · [海外买量发行后台](https://ua.plinth-lab.com/) · [游戏 GM 与研发运营后台](https://game.plinth-lab.com/)
- **配套开源仓库**：
  - [plinth-lab/deckcore-ui](https://github.com/plinth-lab/deckcore-ui) — `@plinth-lab/deckcore-ui` Vue 3 企业组件库与 `WeakMap` 多容器主题引擎（MIT）
  - [plinth-lab/deckcore-grid](https://github.com/plinth-lab/deckcore-grid) — `@plinth-lab/deckcore-grid` 类 Excel 十万行虚拟网格与十万级虚拟选择器（MIT）
  - [plinth-lab/taskd](https://github.com/plinth-lab/taskd) — 零 Swoole 单二进制 Go 异步队列与 Cron 调度引擎（MIT）
- **技术交流 QQ 群**：`1134554599` · **商务邮箱**：`contact@plinth-lab.com`

---

## 社区版核心能力（MIT 开源免费商用）

- **零框架 PHP 7.2 ~ 8.5 核心内核（`packages/php/`）**：
  - 流式 Schema DSL（`DeckCore::page()`、`PageFilterBuilder`、`PageTableBuilder`、`PageFormBuilder`、`PageActionBuilder`）
  - 多数据库迁移引擎（**MySQL 5.6+ / PostgreSQL 11+ / SQLite 3**），支持自定义表前缀 `tablePrefix`
  - 拒绝优先 RBAC 权限决策引擎（`AccessDecisionService`）+ 内置认证 + `WriteOriginGuard` 统一 CSRF/同源写防线
  - 原生报表引擎：多维度自由聚合、日/周/月粒度联动切换、多行指标单元格、服务端加权汇总行、列式 NDJSON + 增量流式 Gzip 推送
  - 原生适配 **Laravel 11+**、**ThinkPHP 8**、**PSR-7** 与原生 PHP SAPI
- **高密度 Vue 3 运行时（`packages/vue-runtime/`）**：
  - Schema 驱动页面引擎、KeepAlive 多标签隔离、权限思维导图、主题工坊、Schema 在线演练场
  - `ExcelPreviewGrid`、`FdDataGrid`、`FdVirtualSelect`（10 万项虚拟下拉）、`FdDatePicker`（日/ISO 周/月）、14 套亮/暗预设主题

## 版本能力对比（Community vs Pro / Enterprise）

| 能力模块 | Community（MIT 开源） | Pro（永久买断） | Enterprise（企业全权） |
|---|---|---|---|
| PHP 7.2~8.5 Schema 内核、RBAC、多库迁移、Laravel/TP8 适配 | ✅ | ✅ | ✅ |
| Vue 3 运行时、14 套主题、类 Excel 虚拟网格与十万级下拉 | ✅ | ✅ | ✅ |
| 零代码在线动态 JSON 扩展字段与结构化明细子表 | ✅ | ✅ | ✅ |
| AI 页面副驾驶（异常波动诊断）与受控嵌入式 BI | — | ✅ | ✅ |
| 类飞书内嵌知识文档中心（历史快照 Diff 与一键回滚） | — | ✅ | ✅ |
| AI 自助导数工作台与可视化 `taskd` 任务中心 UI | — | ✅ | ✅ |
| 多后台 Hub-Spoke SSO 联邦与 Fiber/Swoole 协程多租户隔离 | — | — | ✅ |
| 政企合规审计（最小留存/法律保全/SIEM NDJSON 导出）与 Ed25519 离线授权 | — | — | ✅ |

详细定价与商业套件见官网：https://plinth-lab.com/pricing

---

## 快速体验

```bash
# 运行零依赖 SQLite 快速启动冒烟测试
php examples/sqlite-quickstart/index.php

# 或启动本地 HTTP 服务
php -S 127.0.0.1:8088 examples/sqlite-quickstart/index.php
```

```bash
# 构建 Vue 3 前端运行时
cd packages/vue-runtime
npm install
npm run typecheck && npm run build
```

## License

[MIT](./LICENSE) © 2026 Plinth Lab (磐石工坊)
