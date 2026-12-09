package deckcore

import (
	"bytes"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

type stubProposalBackend struct {
	fields map[string]map[string]any
}

func (b *stubProposalBackend) Context(_ *http.Request) (map[string]any, error) {
	return map[string]any{
		"resource_key": "demo.orders",
		"json_fields":  []string{"ext_config"},
		"groups":       []string{"基础配置"},
	}, nil
}

func (b *stubProposalBackend) FindExisting(_ *http.Request, fieldCode string) (map[string]any, error) {
	if row, ok := b.fields[fieldCode]; ok {
		cp := map[string]any{}
		for k, v := range row {
			cp[k] = v
		}
		return cp, nil
	}
	return nil, nil
}

func (b *stubProposalBackend) ValidateDraft(_ *http.Request, draft map[string]any) (map[string]any, map[string]string, error) {
	code, _ := draft["field_code"].(string)
	label, _ := draft["field_label"].(string)
	if strings.TrimSpace(code) == "" || strings.TrimSpace(label) == "" {
		return nil, map[string]string{"field_code": "required"}, nil
	}
	return draft, nil, nil
}

func (b *stubProposalBackend) ApplyDraft(_ *http.Request, draft map[string]any, _ ApproverContext) (any, error) {
	code := draft["field_code"].(string)
	b.fields[code] = draft
	return code, nil
}

func TestProposalWorkflowHumanApprovalAndDriftGuard(t *testing.T) {
	backend := &stubProposalBackend{fields: map[string]map[string]any{}}
	handler := ProposalHandler(ProposalHandlerConfig{
		ResourceKey:     "demo.orders",
		ApprovalBaseURL: "https://admin.example.com/approvals",
		Backend:         backend,
		ResolveHumanApprover: func(r *http.Request) (ApproverContext, error) {
			if r.Header.Get("X-Human-Admin") != "" {
				return ApproverContext{Actor: r.Header.Get("X-Human-Admin"), IsHumanSession: true}, nil
			}
			return ApproverContext{}, errors.New("human session required")
		},
	})

	// 1. Propose creates pending proposal without writing live config
	propBody, _ := json.Marshal(map[string]any{
		"draft":  map[string]any{"field_code": "channel_tier", "field_label": "渠道分级", "component": "select"},
		"reason": "AI drafted from user request",
	})
	rec := httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/propose", bytes.NewReader(propBody)))
	if rec.Code != http.StatusOK {
		t.Fatalf("POST /propose status=%d", rec.Code)
	}
	var env struct {
		Content map[string]any `json:"content"`
	}
	_ = json.Unmarshal(rec.Body.Bytes(), &env)
	prop := env.Content["proposal"].(map[string]any)
	propID := prop["id"].(string)
	if len(backend.fields) != 0 {
		t.Fatalf("propose must NOT write live fields, got %d", len(backend.fields))
	}

	// 2. Non-human (MCP) approval must be rejected with 403
	approveBody, _ := json.Marshal(map[string]any{"id": propID})
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/approve", bytes.NewReader(approveBody)))
	if rec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 for non-human approval, got %d", rec.Code)
	}

	// 3. Human approval succeeds and applies draft
	req := httptest.NewRequest(http.MethodPost, "/approve", bytes.NewReader(approveBody))
	req.Header.Set("X-Human-Admin", "alice@company.com")
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, req)
	if rec.Code != http.StatusOK {
		t.Fatalf("human approve status=%d body=%s", rec.Code, rec.Body.String())
	}
	if backend.fields["channel_tier"] == nil {
		t.Fatalf("expected channel_tier to be persisted after human approval")
	}

	// 4. Drift guard: create update proposal, mutate underlying field before approval -> drift_detected
	updBody, _ := json.Marshal(map[string]any{
		"draft": map[string]any{"field_code": "channel_tier", "field_label": "渠道等级V2", "component": "select"},
	})
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/propose", bytes.NewReader(updBody)))
	_ = json.Unmarshal(rec.Body.Bytes(), &env)
	prop2ID := env.Content["proposal"].(map[string]any)["id"].(string)

	// Simulate manual edit during approval window
	backend.fields["channel_tier"]["field_label"] = "人工紧急修改"

	approve2Body, _ := json.Marshal(map[string]any{"id": prop2ID})
	req = httptest.NewRequest(http.MethodPost, "/approve", bytes.NewReader(approve2Body))
	req.Header.Set("X-Human-Admin", "alice@company.com")
	rec = httptest.NewRecorder()
	handler.ServeHTTP(rec, req)
	_ = json.Unmarshal(rec.Body.Bytes(), &env)
	if env.Content["drift_detected"] != true || env.Content["approved"] != false {
		t.Fatalf("expected drift_detected=true, got %+v", env.Content)
	}
}
