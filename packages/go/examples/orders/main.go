package main

import (
	"fmt"
	"log"
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync"

	deckcore "github.com/plinth-lab/deckcore-go"
)

type orderStore struct {
	mu     sync.RWMutex
	nextID int
	rows   map[string]map[string]any
}

func newOrderStore() *orderStore {
	return &orderStore{
		nextID: 3,
		rows: map[string]map[string]any{
			"1": {"id": "1", "order_no": "ORD-2026-0001", "customer": "Acme Corp", "amount": 1280, "status": 1},
			"2": {"id": "2", "order_no": "ORD-2026-0002", "customer": "Plinth Studio", "amount": 4990, "status": 1},
		},
	}
}

func (s *orderStore) Schema() *deckcore.PageSchema {
	return deckcore.NewPage("demo.orders", "订单管理（Go SDK 示例）").
		Description("基于 github.com/plinth-lab/deckcore-go 构建的标准后台资源接口。").
		ListAPI("/api/orders/data").
		SaveAPI("/api/orders/save").
		RecordAPI("/api/orders/record").
		AddFilter(deckcore.FilterSpec{Key: "order_no", Hint: "订单号", Type: "text", Width: 180}).
		AddFilter(deckcore.FilterSpec{Key: "customer", Hint: "客户名称", Type: "text", Width: 180}).
		Table("id",
			deckcore.ColumnSpec{Key: "id", Label: "ID", Width: 80},
			deckcore.ColumnSpec{Key: "order_no", Label: "订单号", Width: 180},
			deckcore.ColumnSpec{Key: "customer", Label: "客户名称", Width: 200},
			deckcore.ColumnSpec{Key: "amount", Label: "金额", Width: 120, Sortable: true},
			deckcore.ColumnSpec{Key: "status", Label: "状态", Width: 100},
			deckcore.ColumnSpec{Key: "actions", Label: "操作", Actions: []string{"editOrder"}, Fixed: "right"},
		).
		PageSize(50).
		AddForm(deckcore.FormSpec{
			Key:          "orderForm",
			Title:        "订单信息",
			Presentation: "drawer",
			Width:        720,
			Edit:         &deckcore.FormEditPolicy{DiffConfirm: true},
			Sections: []deckcore.FormSectionSpec{
				{
					Key:   "base",
					Title: "基础信息",
					Fields: []deckcore.FieldSpec{
						{Key: "id", Label: "ID", Type: "hidden"},
						{Key: "order_no", Label: "订单号", Type: "text", Required: true},
						{Key: "customer", Label: "客户名称", Type: "text", Required: true},
						{Key: "amount", Label: "金额", Type: "number", DefaultValue: 0},
						{
							Key: "status", Label: "状态", Type: "select", DefaultValue: 1, Required: true,
							Options: &deckcore.OptionsSpec{Items: []deckcore.Option{{Label: "正常", Value: 1}, {Label: "停用", Value: 0}}},
						},
					},
				},
			},
		}).
		AddAction(deckcore.ActionSpec{Key: "createOrder", Label: "新增订单", Scope: "toolbar", Form: "orderForm"}).
		AddAction(deckcore.ActionSpec{Key: "editOrder", Label: "编辑", Scope: "row", Form: "orderForm"})
}

func (s *orderStore) List(_ *http.Request, q deckcore.ListQuery) (any, int, error) {
	s.mu.RLock()
	defer s.mu.RUnlock()
	out := make([]map[string]any, 0, len(s.rows))
	for _, row := range s.rows {
		if f := q.Filters["order_no"]; f != "" && !strings.Contains(fmt.Sprint(row["order_no"]), f) {
			continue
		}
		if f := q.Filters["customer"]; f != "" && !strings.Contains(strings.ToLower(fmt.Sprint(row["customer"])), strings.ToLower(f)) {
			continue
		}
		out = append(out, row)
	}
	return out, len(out), nil
}

func (s *orderStore) Record(_ *http.Request, id string) (any, error) {
	s.mu.RLock()
	defer s.mu.RUnlock()
	row, ok := s.rows[id]
	if !ok {
		return nil, fmt.Errorf("order %s not found", id)
	}
	return row, nil
}

func (s *orderStore) Save(_ *http.Request, payload map[string]any) (any, any, map[string]string, error) {
	orderNo := strings.TrimSpace(fmt.Sprint(payload["order_no"]))
	customer := strings.TrimSpace(fmt.Sprint(payload["customer"]))
	errs := map[string]string{}
	if orderNo == "" || orderNo == "<nil>" {
		errs["order_no"] = "订单号不能为空"
	}
	if customer == "" || customer == "<nil>" {
		errs["customer"] = "客户名称不能为空"
	}
	if len(errs) > 0 {
		return nil, nil, errs, nil
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	id := strings.TrimSpace(fmt.Sprint(payload["id"]))
	if id == "" || id == "<nil>" {
		id = strconv.Itoa(s.nextID)
		s.nextID++
	}
	payload["id"] = id
	s.rows[id] = payload
	return id, payload, nil, nil
}

func main() {
	addr := os.Getenv("ADDR")
	if addr == "" {
		addr = ":8088"
	}
	store := newOrderStore()
	mux := http.NewServeMux()
	mux.HandleFunc("/health", func(w http.ResponseWriter, _ *http.Request) {
		deckcore.WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"status": "healthy"})
	})
	mux.Handle("/api/orders/", http.StripPrefix("/api/orders", deckcore.ResourceHandler(store)))
	log.Printf("DeckCore Go example listening on %s (GET /api/orders/schema)", addr)
	log.Fatal(http.ListenAndServe(addr, mux))
}
