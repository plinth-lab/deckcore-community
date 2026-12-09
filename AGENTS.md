# Plinth DeckCore Community Edition — Agent Guide

## 1. Repository Role
- **Edition**: Plinth DeckCore Community Edition (MIT License)
- **Scope**: Zero-frontend-code PHP 7.2 ~ 8.5 + Vue 3 schema-driven enterprise admin and reporting kernel (`packages/php/` + `packages/vue-runtime/` + `examples/sqlite-quickstart/`).
- **Commercial Boundary**: Strictly MIT open-source community features only. Do not reference or import Pro/Enterprise-only modules (AI Copilot, Feishu-style Doc Center, Hub-Spoke SSO Federation, Fiber/Swoole multi-tenant isolation, Ed25519 offline licensing, SIEM legal-hold audit).

## 2. Core Capabilities
- **PHP Kernel (`packages/php/`)**:
  - Fluent Schema DSL (`DeckCore::page()`, `PageFilterBuilder`, `PageTableBuilder`, `PageFormBuilder`, `PageActionBuilder`).
  - Multi-DB migrations (**MySQL 5.6+ / PostgreSQL 11+ / SQLite 3**) with configurable `tablePrefix`.
  - Deny-first RBAC (`AccessDecisionService`), built-in auth, and `WriteOriginGuard` CSRF/same-origin write protection.
  - Native reporting engine (multi-dimension aggregation, day/week/month granularity, weighted summary rows, columnar NDJSON streaming).
  - Adapters for **Laravel 11+**, **ThinkPHP 8**, **PSR-7**, and plain PHP SAPI.
- **Vue 3 Runtime (`packages/vue-runtime/`)**:
  - Schema-driven page engine, KeepAlive multi-tab isolation, permission mindmap, theme studio, and Schema playground.
  - Includes `ExcelPreviewGrid`, `FdDataGrid`, `FdVirtualSelect` (100k options), `FdDatePicker` (day/ISO week/month), and 14 light/dark presets.

## 3. Coding Redlines
- **PHP 7.2 ~ 8.5 Compatibility**: Never use PHP 7.4+ typed properties or PHP 8.4+ deprecated implicit nullable parameters (always write `?Type $arg = null`).
- **Database Compatibility**: Respect MySQL 5.6 767-byte index limits and avoid MySQL 5.7+-only JSON column syntax in migrations.
- **Overlay Scope**: Page-level modals/drawers must mount inside the active page container rather than covering the global sidebar/tab shell.

## 4. Verification Commands
```bash
# Zero-dependency SQLite smoke check
php examples/sqlite-quickstart/index.php

# Frontend typecheck & build
cd packages/vue-runtime && npm run typecheck && npm run build
```
