# Plinth DeckCore Community Edition

[简体中文](./README.md) | **English**

> **Battle-Tested Turnkey Enterprise Admin (MIT License · Free for Commercial Use)**
>
> Built from years of real high-concurrency production operations — simply configure your own database and business fields to go live without a dedicated frontend team. Ships out of the box with RBAC, 100k-row Excel-grade grids, online custom fields (zero redeploy), 100k-option virtual selectors, and 14 light/dark themes across **PHP 7.2 ~ 8.5**.

[![License: MIT](https://img.shields.io/badge/License-MIT-amber.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.2%20~%208.5-777bb4.svg)](https://www.php.net/)
[![Vue 3](https://img.shields.io/badge/Vue-3.5%2B-42b883.svg)](https://vuejs.org/)

- **Website & Docs**: https://plinth-lab.com/
- **Live Full-Stack Demo**: https://demo.plinth-lab.com/
- **Turnkey Industry Sandboxes**: [Control Hub](https://hub.plinth-lab.com/) · [UA Publishing Console](https://ua.plinth-lab.com/) · [Game LiveOps Console](https://game.plinth-lab.com/)
- **MIT Open-Source Ecosystem**:
  - [plinth-lab/deckcore-community](https://github.com/plinth-lab/deckcore-community) — Turnkey PHP + Vue 3 Admin Kernel (this repo)
  - [plinth-lab/deckcore-ui](https://github.com/plinth-lab/deckcore-ui) — `@plinth-lab/deckcore-ui` Vue 3 UI Primitives & `WeakMap` Multi-Container Theme Engine
  - [plinth-lab/deckcore-grid](https://github.com/plinth-lab/deckcore-grid) — `@plinth-lab/deckcore-grid` 100k-Row Excel-Grade Virtual Grid & TypedArray Sorter
  - [plinth-lab/taskd](https://github.com/plinth-lab/taskd) — Zero-Swoole Single-Binary Go Async Job Queue & Cron Scheduler
  - [plinth-lab/deckcore-mcp](https://github.com/plinth-lab/deckcore-mcp) — `@plinth-lab/deckcore-mcp` AI-Ready Local MCP Server & CLI

---

## What Comes Out of the Box (MIT)

| Module | Included Ready-to-Use |
|---|---|
| **1. Zero-Frontend Operations Admin** | Declare Filters, Tables, Forms, Actions & Detail Sub-tables in pure PHP — full Vue 3 pages render automatically |
| **2. Online Custom Fields (No Redeploy)** | Add/reorder custom JSON fields, form groups, and cascading option rules directly inside the admin UI |
| **3. 100k-Row Excel-Grade Reporting** | Multi-column sorting, drag-range sum/avg/chart, 100k-item virtual selects/trees, ISO week picker, 14 themes |
| **4. Auth, RBAC & Broad Compatibility** | Deny-first RBAC, `WriteOriginGuard` CSRF defense; supports **PHP 7.2 ~ 8.5** (Laravel 11 / ThinkPHP 5 & 8 / PSR-7) & **MySQL 5.6+ / PostgreSQL 11+ / SQLite 3** |

---

## Edition Comparison (Community vs Pro / Enterprise)

| Capability | Community (MIT) | Pro (Perpetual) | Enterprise |
|---|---|---|---|
| PHP 7.2~8.5 Schema Kernel, RBAC, Multi-DB Migrations, Laravel/TP Adapters | ✅ | ✅ | ✅ |
| Vue 3 Workbench, 14 Themes, 100k-Row Excel Grid & 100k Virtual Selectors | ✅ | ✅ | ✅ |
| Online Dynamic JSON Fields, Cascading Rules & Structured Sub-tables | ✅ | ✅ | ✅ |
| AI Page Copilot (Anomaly Diagnosis) & Governed Embedded BI | — | ✅ | ✅ |
| Built-in Knowledge Doc Center (Tree, Rich Text & Version Diff) | — | ✅ | ✅ |
| AI Self-Service Data Export Workbench & Visual `taskd` Task Center UI | — | ✅ | ✅ |
| Multi-Admin Hub-Spoke SSO Federation & Multi-Tenant Coroutine Isolation | — | — | ✅ |
| Tamper-Evident Compliance Audit (Retention / Legal Hold / SIEM) & Offline Ed25519 Licensing | — | — | ✅ |

Pricing & commercial licensing: https://plinth-lab.com/pricing

---

## 30-Second Local Quickstart

```bash
# Zero-dependency SQLite quickstart
php -S 127.0.0.1:8088 examples/sqlite-quickstart/index.php
```

```bash
# Optional: customize and rebuild Vue 3 runtime
cd packages/vue-runtime
npm install && npm run typecheck && npm run build
```

## License

[MIT](./LICENSE) © 2026 Plinth Lab
