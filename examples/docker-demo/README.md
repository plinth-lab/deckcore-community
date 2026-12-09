# DeckCore 一键 Docker 体验 / Turnkey Docker Demo

一条命令在本地拉起 **DeckCore Go 业务后端（`:8088`）+ `taskd` 异步任务与监控面板（`:8090`）**：

```bash
docker compose up --build -d
```

启动后可直接验证：
- **业务页面 Schema**：`curl http://127.0.0.1:8088/api/orders/schema`
- **业务列表数据**：`curl http://127.0.0.1:8088/api/orders/data`
- **`taskd` 运维面板**：打开浏览器访问 `http://127.0.0.1:8090/`
- **Prometheus 监控指标**：`curl http://127.0.0.1:8090/metrics`

停止并清理：

```bash
docker compose down -v
```
