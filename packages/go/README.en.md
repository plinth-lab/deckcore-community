# DeckCore Go SDK (`github.com/plinth-lab/deckcore-go`)

> English | [中文](./README.md)

Official zero-dependency Go backend protocol SDK for **Plinth DeckCore**. Built on Go's standard `net/http`, it plugs cleanly into **Gin, Echo, Chi, Fiber, or stdlib `net/http`**, compiling type-safe `PageSchema` definitions into the same page schema and CRUD contract used by the PHP runtime and the DeckCore frontend packages.

## Install

```bash
go get github.com/plinth-lab/deckcore-go
```

## Quick Start

```go
mux := http.NewServeMux()
// Mounts /schema, /data, /record, and /save automatically
mux.Handle("/api/orders/", http.StripPrefix("/api/orders", deckcore.ResourceHandler(&OrderController{})))
```

With **Gin**:

```go
r.Any("/api/orders/*path", gin.WrapH(http.StripPrefix("/api/orders", deckcore.ResourceHandler(&OrderController{}))))
```

## What's Included

- **Type-Safe `PageSchema` Builder**: `NewPage`, `AddFilter`, `Table`, `AddForm`, `StructuredRowsSpec` (`EmptyRows`, `ConfigFields`), `AddAction`, `Permission`.
- **Standard Protocol Helpers**: `ParseListQuery`, `WriteSchema`, `WriteList`, `WriteRecord`, `WriteSaved`, `WriteValidationErrors`, `ResourceHandler`.
- **Declarative Multi-Fact Reports**: `RunSecondaryFacts` executes read-only fact queries concurrently, then merges them by composite dimension key with `left` / `outer` joins and `overwrite` / `keep_main` / `sum` conflict policies, field allowlists, and defaults.
- **Read-Only Report Cache**: `ReportQueryCache` builds stable keys from SQL, bindings, and permission scope, with TTL, bypass, invalidation, and bounded entry eviction.
- **Business Reporting & Operations**: Vertical-table `metricCompiler`, declarative `secondaryFact`, scheduled reports and anomaly alerts, passwordless SSO for Feishu / WeCom / DingTalk with multi-level approvals, field-level masking and export watermarks, environment configuration snapshot releases, and a controlled AI gateway.
- **Async Jobs**: Pair with `github.com/plinth-lab/taskd/sdk/go` for background exports and scheduled pipelines.

> Built from real business workflows: connect your own database, configure fields and metric definitions, and go live. One-time purchase and private self-hosting are supported.
