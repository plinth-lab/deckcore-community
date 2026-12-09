# DeckCore Go SDK (`github.com/plinth-lab/deckcore-go`)

> [English](./README.en.md) | 中文

**Plinth DeckCore（磐台）官方 Go 后端协议 SDK**——零第三方依赖，纯标准库 `net/http`，可直接接入 **Gin / Echo / Chi / Fiber / 标准 `net/http`**，输出与 PHP 版一致的页面 Schema 和 CRUD 接口契约，直接驱动 `@plinth-lab/deckcore-ui`、`@plinth-lab/deckcore-grid` 与 DeckCore Vue Runtime。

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
- **声明式多事实表**：`RunSecondaryFacts` 并发执行多个只读事实查询，按复合维度键完成 `left` / `outer` 合并，并支持 `overwrite` / `keep_main` / `sum` 冲突策略、字段白名单与未命中默认值。
- **只读报表查询缓存**：`ReportQueryCache` 以 SQL、绑定参数与权限 scope 生成稳定键，支持 TTL、Bypass、Invalidate 和最大条目数保护。
- **业务化报表与运营能力**：兼容纵表 `metricCompiler`、声明式 `secondaryFact`，覆盖定时报表与异常预警、企业飞书/企微/钉钉免密与多级审批、字段级脱敏与导出水印、环境配置快照发布、可控 AI 网关。
- **异步任务**：配合 `github.com/plinth-lab/taskd/sdk/go` 直接运行后台导出与定时流水线。

> 基于真实业务打造：连上自有数据库，配置字段与业务口径即可上线；支持一次性买断与私有化自托管。
