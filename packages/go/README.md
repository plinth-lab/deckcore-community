# DeckCore Go SDK (`github.com/plinth-lab/deckcore-go`)

> [English](./README.en.md) | 中文

**Plinth DeckCore（磐台）官方 Go 后端协议 SDK**——零第三方依赖，纯标准库 `net/http`，可直接接入 **Gin / Echo / Chi / Fiber / 标准 `net/http`**，输出与 PHP 版完全一致的 `flowdesk.page.v1` Schema 与 CRUD 接口契约，直接驱动 `@plinth-lab/deckcore-ui`、`@plinth-lab/deckcore-grid` 与 DeckCore Vue Runtime。

## 安装

```bash
go get github.com/plinth-lab/deckcore-go
```

## 30 秒上手：挂出完整后台 CRUD 接口

```go
package main

import (
    "net/http"

    deckcore "github.com/plinth-lab/deckcore-go"
)

func main() {
    mux := http.NewServeMux()
    // 自动暴露 /schema、/data、/record、/save 四个标准 DeckCore 接口
    mux.Handle("/api/orders/", http.StripPrefix("/api/orders", deckcore.ResourceHandler(&OrderController{})))
    _ = http.ListenAndServe(":8080", mux)
}
```

### 在 Gin 中使用

```go
r := gin.Default()
r.Any("/api/orders/*path", gin.WrapH(http.StripPrefix("/api/orders", deckcore.ResourceHandler(&OrderController{}))))
```

## 核心能力
- **类型安全 `PageSchema` Builder**：`NewPage` / `AddFilter` / `Table` / `AddForm` / `StructuredRowsSpec`（含 `EmptyRows`、`ConfigFields`）/ `AddAction` / `Permission`。
- **标准 HTTP 协议封装**：`ParseListQuery`、`WriteSchema`、`WriteList`、`WriteRecord`、`WriteSaved`、`WriteValidationErrors`、`ResourceHandler`。
- **配合 `taskd` Go SDK**：异步导出与定时任务直接使用 `github.com/plinth-lab/taskd/sdk/go`。
