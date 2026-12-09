# Plinth DeckCore Community Edition

[简体中文](./README.md) | **English**

> **Zero-Frontend-Code Enterprise Admin & Reporting Kernel for PHP 7.2 ~ 8.5 + Vue 3 (MIT License)**
>
> Declare Filters, Tables, Forms, Actions, and Multi-Metric Reports in pure PHP—get a full high-density Vue 3 admin console with RBAC deny-first permissions, multi-DB migrations, Excel-grade virtual grid, and 14-theme `WeakMap` multi-container isolation.

[![License: MIT](https://img.shields.io/badge/License-MIT-amber.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.2%20~%208.5-777bb4.svg)](https://www.php.net/)
[![Vue 3](https://img.shields.io/badge/Vue-3.5%2B-42b883.svg)](https://vuejs.org/)

- **Official Website & Docs**: https://plinth-lab.com/
- **Full-Stack Live Demo**: https://demo.plinth-lab.com/
- **Industry Live Sandboxes**: [Control Hub](https://hub.plinth-lab.com/) · [Global UA & Publishing](https://ua.plinth-lab.com/) · [Game LiveOps](https://game.plinth-lab.com/)
- **Companion Open-Source Repos**:
  - [plinth-lab/deckcore-ui](https://github.com/plinth-lab/deckcore-ui) — `@plinth-lab/deckcore-ui` Vue 3 UI Primitives & `WeakMap` Theme Engine (MIT)
  - [plinth-lab/deckcore-grid](https://github.com/plinth-lab/deckcore-grid) — `@plinth-lab/deckcore-grid` 100k-Row Excel Virtual Grid & 100k-Option Virtual Selectors (MIT)
  - [plinth-lab/taskd](https://github.com/plinth-lab/taskd) — Zero-Swoole Single-Binary Go Async Job & Cron Engine (MIT)
- **Community QQ Group**: `1134554599` · **Contact**: `contact@plinth-lab.com`

---

## Included in Community Edition (MIT)

- **PHP 7.2 ~ 8.5 Zero-Framework Core (`packages/php/`)**:
  - Fluent Schema DSL (`DeckCore::page()`, `PageFilterBuilder`, `PageTableBuilder`, `PageFormBuilder`, `PageActionBuilder`)
  - Multi-DB Migration Engine (`MySQL 5.6+` / `PostgreSQL 11+` / `SQLite 3`) with custom `tablePrefix`
  - Deny-First RBAC (`AccessDecisionService`) + Built-in Auth & `WriteOriginGuard` CSRF/Same-Origin protection
  - Native Report Engine (dynamic grouping, day/week/month granularity, multiline metric cells, weighted summary rows, streaming columnar NDJSON + incremental gzip)
  - Drop-in adapters for **Laravel 11+**, **ThinkPHP 8**, **PSR-7**, and plain PHP SAPI
- **Vue 3 High-Density Runtime (`packages/vue-runtime/`)**:
  - Schema Page Engine + KeepAlive tab isolation + Permission MindMap + Theme Workshop + Schema Playground
  - `ExcelPreviewGrid`, `FdDataGrid`, `FdVirtualSelect` (100k virtual options), `FdDatePicker` (day/ISO week/month), 14 built-in light/dark themes

## Community vs Pro / Enterprise

| Capability | Community (MIT) | Pro (Permanent Buyout) | Enterprise |
|---|---|---|---|
| PHP 7.2~8.5 Schema Kernel, RBAC, Multi-DB Migrations, Laravel/TP8 | ✅ | ✅ | ✅ |
| Vue 3 Schema Runtime, 14 Themes, Excel Virtual Grid & 100k Selectors | ✅ | ✅ | ✅ |
| Dynamic Zero-Code JSON Extension Fields & Subtables | ✅ | ✅ | ✅ |
| AI Page Copilot (Anomaly Diagnosis) & Controlled Embedded BI | — | ✅ | ✅ |
| Feishu-Style Embedded Docs Center (Snapshots & Diff Rollback) | — | ✅ | ✅ |
| Self-Service Data Export Workbench & Visual Task Center UI | — | ✅ | ✅ |
| Multi-Admin Hub-Spoke SSO Federation & Fiber/Swoole Tenant Isolation | — | — | ✅ |
| Enterprise Compliance Audit (Legal Hold + SIEM NDJSON Export) & Offline Ed25519 License | — | — | ✅ |

See full details & permanent buyout pricing at https://plinth-lab.com/pricing.

---

## Quick Start

```bash
# Run the zero-dependency SQLite quickstart smoke check
php examples/sqlite-quickstart/index.php

# Or start local server
php -S 127.0.0.1:8088 examples/sqlite-quickstart/index.php
```

```bash
# Build Vue 3 runtime
cd packages/vue-runtime
npm install
npm run typecheck && npm run build
```

## License

[MIT](./LICENSE) © 2026 Plinth Lab (磐石工坊)
