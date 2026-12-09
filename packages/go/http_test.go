package deckcore

import (
	"bytes"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"
)

type stubOrderController struct {
	rows map[string]map[string]any
}

func (s *stubOrderController) Schema() *PageSchema {
	return NewPage("demo.orders", "订单管理").
		ListAPI("/api/orders/data").
		SaveAPI("/api/orders/save").
		RecordAPI("/api/orders/record").
		AddFilter(FilterSpec{Key: "order_no", Hint: "订单号", Type: "text", Width: 180}).
		Table("id",
			ColumnSpec{Key: "order_no", Label: "订单号", Width: 180},
			ColumnSpec{Key: "amount", Label: "金额", Width: 120, Sortable: true},
			ColumnSpec{Key: "actions", Label: "操作", Actions: []string{"editOrder"}, Fixed: "right"},
		).
		PageSize(50).
		AddForm(FormSpec{
			Key:          "orderForm",
			Title:        "订单信息",
			Presentation: "drawer",
			Width:        720,
			Edit:         &FormEditPolicy{DiffConfirm: true},
			Sections: []FormSectionSpec{
				{
					Key:   "base",
					Title: "基础信息",
					Fields: []FieldSpec{
						{Key: "order_no", Label: "订单号", Type: "text", Required: true},
						{Key: "amount", Label: "金额", Type: "number", DefaultValue: 0},
						{
							Key:   "items",
							Label: "明细行",
							Type:  "structuredRows",
							StructuredRows: &StructuredRowsSpec{
								Storage:   "rows",
								EmptyRows: 3,
								Fields: []StructuredRowFieldSpec{
									{Key: "sku", Label: "SKU", Type: "text", Required: true},
									{Key: "qty", Label: "数量", Type: "number", DefaultValue: 1},
								},
							},
						},
					},
				},
			},
		}).
		AddAction(ActionSpec{Key: "createOrder", Label: "新增", Scope: "toolbar", Form: "orderForm"}).
		AddAction(ActionSpec{Key: "editOrder", Label: "编辑", Scope: "row", Form: "orderForm"})
}

func (s *stubOrderController) List(_ *http.Request, q ListQuery) (any, int, error) {
	out := make([]map[string]any, 0, len(s.rows))
	for _, row := range s.rows {
		if q.Filters["order_no"] != "" && row["order_no"] != q.Filters["order_no"] {
			continue
		}
		out = append(out, row)
	}
	return out, len(out), nil
}

func (s *stubOrderController) Record(_ *http.Request, id string) (any, error) {
	row, ok := s.rows[id]
	if !ok {
		return nil, errors.New("record not found")
	}
	return row, nil
}

func (s *stubOrderController) Save(_ *http.Request, payload map[string]any) (any, any, map[string]string, error) {
	orderNo, _ := payload["order_no"].(string)
	if orderNo == "" {
		return nil, nil, map[string]string{"order_no": "订单号不能为空"}, nil
	}
	payload["id"] = "101"
	s.rows["101"] = payload
	return "101", payload, nil, nil
}

func TestResourceHandlerEndToEnd(t *testing.T) {
	ctrl := &stubOrderController{rows: map[string]map[string]any{}}
	handler := ResourceHandler(ctrl)

	// 1. /schema contract check
	rec := httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/schema", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("GET /schema status=%d", rec.Code)
	}
	var env struct {
		Ret     int            `json:"ret"`
		Content map[string]any `json:"content"`
	}
	if err := json.Unmarshal(rec.Body.Bytes(), &env); err != nil {
		t.Fatalf("decode schema: %v", err)
	}
	schema := env.Content["schema"].(map[string]any)
	if env.Ret != 1 || schema["schemaVersion"] != SchemaVersion {
		t.Fatalf("unexpected schema envelope: %+v", env)
	}

	// 2. /save validation error check
	badBody, _ := json.Marshal(map[string]any{"amount": 99})
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/save", bytes.NewReader(badBody)))
	if err := json.Unmarshal(rec.Body.Bytes(), &env); err != nil {
		t.Fatalf("decode validation response: %v", err)
	}
	if env.Content["saved"] != false {
		t.Fatalf("expected saved=false for missing order_no, got %+v", env.Content)
	}

	// 3. /save valid record -> /record -> /data filter
	goodBody, _ := json.Marshal(map[string]any{"order_no": "ORD-2026-001", "amount": 199})
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/save", bytes.NewReader(goodBody)))
	if err := json.Unmarshal(rec.Body.Bytes(), &env); err != nil || env.Content["saved"] != true {
		t.Fatalf("expected saved=true, got err=%v content=%+v", err, env.Content)
	}

	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/record?id=101", nil))
	if err := json.Unmarshal(rec.Body.Bytes(), &env); err != nil || env.Content["row"].(map[string]any)["order_no"] != "ORD-2026-001" {
		t.Fatalf("unexpected /record response: %+v", env)
	}

	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/data?page=1&pageSize=20&order_no=ORD-2026-001", nil))
	if err := json.Unmarshal(rec.Body.Bytes(), &env); err != nil || int(env.Content["total"].(float64)) != 1 {
		t.Fatalf("unexpected /data response: %+v", env)
	}
}
