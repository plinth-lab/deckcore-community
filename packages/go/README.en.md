# DeckCore Go SDK (`github.com/plinth-lab/deckcore-go`)

> English | [中文](./README.md)

Official zero-dependency Go backend protocol SDK for **Plinth DeckCore**. Built on Go's standard `net/http`, it plugs cleanly into **Gin, Echo, Chi, Fiber, or stdlib `net/http`**, compiling type-safe `PageSchema` definitions into the exact `flowdesk.page.v1` JSON contract used by the DeckCore frontend runtime.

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
- **Async Jobs & Cron**: Pair with `github.com/plinth-lab/taskd/sdk/go` for background exports and scheduled pipelines.
