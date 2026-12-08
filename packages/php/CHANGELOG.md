# Changelog

All notable changes to `plinth-lab/deckcore` are documented here.
The format follows Keep a Changelog, and releases use Semantic Versioning.

## [1.0.0]

### Added

- **B1–B7: framework-independent foundation.** Schema-driven resources, CRUD/report handlers,
  field configuration, data scopes, HTTP request/response contracts and modular host integration.
  ThinkPHP 5 compatibility, ThinkPHP 8, Laravel and PSR-7 adapters support gradual host migration.
- **C1: standalone identity.** Local accounts, OIDC with PKCE, RS256 ID-token verification,
  Feishu SSO and shared-session login providers. Host policies cover external login, local/Feishu
  selection, local-only access and automatic Feishu in-app login.
- **C2: access control.** Persistent RBAC, capability groups, explicit grants/denies,
  policy inspection and node-scoped permission decisions.
- **C3–C4: portable startup and storage.** StarterKit, administrator bootstrap, database capability
  detection and checksummed, idempotent migration plans for MySQL, PostgreSQL and SQLite.
- **C5: audit center.** Structured success/denied/failure events, keyword search, safe CSV export
  and configurable retention through framework-independent repositories and HTTP handlers.
- **C6: Hub–Spoke federation.** Node management, signed catalog heartbeats, freshness reporting,
  scoped short-lived tokens, session exchange and replay protection.
- **C7: analytics and embedded BI.** Semantic datasets, guarded read-only SQL and DSL planning,
  day/week/month grouping, OpenAI-compatible query planning, dashboards and scoped share links.
- **C8: tenant isolation.** Tenant lifecycle, membership, domain resolution, quotas, request context
  and explicit tenant-scoped query/read/write helpers.
- **C9: standalone Composer release specification.** Explicit migration/module metadata, archive
  exclusions, transport extension suggestions and reusable package/lint Composer scripts.
- **C9: automated CI gates.** PHP 7.2/8.1/8.4/8.5 manifest, boundary, syntax and real in-memory
  SQLite smoke checks, plus a release-tag/manifest version match in GitHub Actions.
