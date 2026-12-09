package deckcore

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"sort"
	"strings"
	"sync"
	"time"
)

// ProposalStatus represents the lifecycle state of an AI/MCP change proposal.
type ProposalStatus string

const (
	ProposalPending  ProposalStatus = "pending_approval"
	ProposalApproved ProposalStatus = "approved"
	ProposalRejected ProposalStatus = "rejected"
)

// ProposalDiffItem captures a single field change between before and after snapshots.
type ProposalDiffItem struct {
	Field  string `json:"field"`
	Before any    `json:"before"`
	After  any    `json:"after"`
}

// Proposal represents a human-reviewable field or parameter change drafted by AI/MCP.
type Proposal struct {
	ID           string             `json:"id"`
	Status       ProposalStatus     `json:"status"`
	ResourceKey  string             `json:"resource_key"`
	Action       string             `json:"action"` // "create" | "update"
	FieldCode    string             `json:"field_code"`
	Draft        map[string]any     `json:"draft"`
	Before       map[string]any     `json:"before"`
	After        map[string]any     `json:"after"`
	Diff         []ProposalDiffItem `json:"diff"`
	BaseHash     string             `json:"base_hash"`
	PreviewToken string             `json:"preview_token"`
	Proposer     string             `json:"proposer"`
	Source       string             `json:"source"`
	Reason       string             `json:"reason,omitempty"`
	ApprovalURL  string             `json:"approval_url,omitempty"`
	ApprovedBy   string             `json:"approved_by,omitempty"`
	ApprovedAt   string             `json:"approved_at,omitempty"`
	RejectedBy   string             `json:"rejected_by,omitempty"`
	RejectedAt   string             `json:"rejected_at,omitempty"`
	RejectReason string             `json:"reject_reason,omitempty"`
	CreatedAt    string             `json:"created_at"`
	UpdatedAt    string             `json:"updated_at"`
}

// ApproverContext identifies the human administrator approving or rejecting a proposal.
type ApproverContext struct {
	Actor          string
	IsHumanSession bool
}

// ProposalBackend supplies resource-specific read/validate/apply callbacks.
type ProposalBackend interface {
	Context(r *http.Request) (map[string]any, error)
	FindExisting(r *http.Request, fieldCode string) (map[string]any, error)
	ValidateDraft(r *http.Request, draft map[string]any) (map[string]any, map[string]string, error)
	ApplyDraft(r *http.Request, draft map[string]any, approver ApproverContext) (any, error)
}

// ProposalStore persists proposals in memory (or a host-supplied database store).
type ProposalStore struct {
	mu    sync.RWMutex
	items map[string]Proposal
}

// NewProposalStore creates a concurrency-safe in-memory ProposalStore.
func NewProposalStore() *ProposalStore {
	return &ProposalStore{items: map[string]Proposal{}}
}

func (s *ProposalStore) Put(p Proposal) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.items[p.ID] = p
}

func (s *ProposalStore) Get(id string) (Proposal, bool) {
	s.mu.RLock()
	defer s.mu.RUnlock()
	p, ok := s.items[id]
	return p, ok
}

func (s *ProposalStore) List(status ProposalStatus) []Proposal {
	s.mu.RLock()
	defer s.mu.RUnlock()
	out := make([]Proposal, 0, len(s.items))
	for _, p := range s.items {
		if status != "" && p.Status != status {
			continue
		}
		out = append(out, p)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].CreatedAt > out[j].CreatedAt })
	return out
}

// ProposalHandlerConfig wires authentication boundaries for AI proposals vs human approvals.
type ProposalHandlerConfig struct {
	ResourceKey     string
	ApprovalBaseURL string
	Store           *ProposalStore
	Backend         ProposalBackend
	// ResolveHumanApprover MUST verify the real human admin session (never accept MCP tokens).
	ResolveHumanApprover func(r *http.Request) (ApproverContext, error)
}

// ProposalHandler mounts controlled AI proposal endpoints:
//   - GET  /context   (read-only metadata for AI)
//   - POST /preview   (dry-run validation + diff, zero writes)
//   - POST /propose   (create pending_approval proposal, zero writes to live config)
//   - GET  /proposals (list or get ?id=... proposal status)
//   - POST /approve   (human-only approval with base_hash drift protection)
//   - POST /reject    (human-only rejection)
func ProposalHandler(cfg ProposalHandlerConfig) http.Handler {
	if cfg.Store == nil {
		cfg.Store = NewProposalStore()
	}
	mux := http.NewServeMux()

	mux.HandleFunc("/context", func(w http.ResponseWriter, r *http.Request) {
		ctx, err := cfg.Backend.Context(r)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		WriteEnvelope(w, http.StatusOK, 1, "ok", ctx)
	})

	mux.HandleFunc("/preview", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			WriteError(w, http.StatusMethodNotAllowed, "method not allowed")
			return
		}
		var req struct {
			Draft map[string]any `json:"draft"`
		}
		if err := DecodeBody(r, &req); err != nil || req.Draft == nil {
			WriteError(w, http.StatusBadRequest, "invalid draft payload")
			return
		}
		res, fieldErrors, err := buildPreview(r, cfg, req.Draft)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if len(fieldErrors) > 0 {
			WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"valid": false, "errors": fieldErrors})
			return
		}
		WriteEnvelope(w, http.StatusOK, 1, "ok", res)
	})

	mux.HandleFunc("/propose", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			WriteError(w, http.StatusMethodNotAllowed, "method not allowed")
			return
		}
		var req struct {
			Draft    map[string]any `json:"draft"`
			Proposer string         `json:"proposer"`
			Source   string         `json:"source"`
			Reason   string         `json:"reason"`
		}
		if err := DecodeBody(r, &req); err != nil || req.Draft == nil {
			WriteError(w, http.StatusBadRequest, "invalid proposal payload")
			return
		}
		prev, fieldErrors, err := buildPreview(r, cfg, req.Draft)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if len(fieldErrors) > 0 {
			WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"created": false, "errors": fieldErrors})
			return
		}
		now := time.Now().UTC().Format(time.RFC3339)
		id := newProposalID()
		proposer := strings.TrimSpace(req.Proposer)
		if proposer == "" {
			proposer = "ai_mcp"
		}
		source := strings.TrimSpace(req.Source)
		if source == "" {
			source = "mcp"
		}
		approvalURL := ""
		if cfg.ApprovalBaseURL != "" {
			approvalURL = strings.TrimRight(cfg.ApprovalBaseURL, "/") + "/" + id
		}
		prop := Proposal{
			ID:           id,
			Status:       ProposalPending,
			ResourceKey:  cfg.ResourceKey,
			Action:       prev["action"].(string),
			FieldCode:    prev["field_code"].(string),
			Draft:        prev["after"].(map[string]any),
			Before:       toMapOrNil(prev["before"]),
			After:        prev["after"].(map[string]any),
			Diff:         prev["diff"].([]ProposalDiffItem),
			BaseHash:     prev["base_hash"].(string),
			PreviewToken: prev["preview_token"].(string),
			Proposer:     proposer,
			Source:       source,
			Reason:       strings.TrimSpace(req.Reason),
			ApprovalURL:  approvalURL,
			CreatedAt:    now,
			UpdatedAt:    now,
		}
		cfg.Store.Put(prop)
		WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"created": true, "proposal": prop})
	})

	mux.HandleFunc("/proposals", func(w http.ResponseWriter, r *http.Request) {
		if id := strings.TrimSpace(r.URL.Query().Get("id")); id != "" {
			p, ok := cfg.Store.Get(id)
			if !ok {
				WriteError(w, http.StatusNotFound, "proposal not found")
				return
			}
			WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"proposal": p})
			return
		}
		status := ProposalStatus(strings.TrimSpace(r.URL.Query().Get("status")))
		WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"proposals": cfg.Store.List(status)})
	})

	mux.HandleFunc("/approve", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			WriteError(w, http.StatusMethodNotAllowed, "method not allowed")
			return
		}
		approver, err := requireHumanApprover(r, cfg.ResolveHumanApprover)
		if err != nil {
			WriteError(w, http.StatusForbidden, err.Error())
			return
		}
		var req struct {
			ID string `json:"id"`
		}
		if err := DecodeBody(r, &req); err != nil || strings.TrimSpace(req.ID) == "" {
			WriteError(w, http.StatusBadRequest, "missing proposal id")
			return
		}
		p, ok := cfg.Store.Get(req.ID)
		if !ok {
			WriteError(w, http.StatusNotFound, "proposal not found")
			return
		}
		if p.Status != ProposalPending {
			WriteError(w, http.StatusConflict, "proposal is not pending approval")
			return
		}
		currentBefore, err := cfg.Backend.FindExisting(r, p.FieldCode)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if hashSnapshot(currentBefore) != p.BaseHash {
			WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
				"approved":       false,
				"drift_detected": true,
				"error":          "目标字段在审批期间已被修改，请重新生成预览后再审批",
			})
			return
		}
		savedID, err := cfg.Backend.ApplyDraft(r, p.Draft, approver)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		now := time.Now().UTC().Format(time.RFC3339)
		p.Status = ProposalApproved
		p.ApprovedBy = approver.Actor
		p.ApprovedAt = now
		p.UpdatedAt = now
		cfg.Store.Put(p)
		WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
			"approved": true,
			"saved":    true,
			"id":       savedID,
			"proposal": p,
		})
	})

	mux.HandleFunc("/reject", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			WriteError(w, http.StatusMethodNotAllowed, "method not allowed")
			return
		}
		approver, err := requireHumanApprover(r, cfg.ResolveHumanApprover)
		if err != nil {
			WriteError(w, http.StatusForbidden, err.Error())
			return
		}
		var req struct {
			ID     string `json:"id"`
			Reason string `json:"reason"`
		}
		if err := DecodeBody(r, &req); err != nil || strings.TrimSpace(req.ID) == "" {
			WriteError(w, http.StatusBadRequest, "missing proposal id")
			return
		}
		p, ok := cfg.Store.Get(req.ID)
		if !ok {
			WriteError(w, http.StatusNotFound, "proposal not found")
			return
		}
		if p.Status != ProposalPending {
			WriteError(w, http.StatusConflict, "proposal is not pending approval")
			return
		}
		now := time.Now().UTC().Format(time.RFC3339)
		p.Status = ProposalRejected
		p.RejectedBy = approver.Actor
		p.RejectedAt = now
		p.RejectReason = strings.TrimSpace(req.Reason)
		p.UpdatedAt = now
		cfg.Store.Put(p)
		WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{"rejected": true, "proposal": p})
	})

	return mux
}

func requireHumanApprover(r *http.Request, resolver func(r *http.Request) (ApproverContext, error)) (ApproverContext, error) {
	if resolver == nil {
		return ApproverContext{}, errors.New("human approver resolver not configured")
	}
	ctx, err := resolver(r)
	if err != nil {
		return ApproverContext{}, err
	}
	if !ctx.IsHumanSession || strings.TrimSpace(ctx.Actor) == "" {
		return ApproverContext{}, errors.New("only authenticated human sessions may approve or reject proposals")
	}
	return ctx, nil
}

func buildPreview(r *http.Request, cfg ProposalHandlerConfig, draft map[string]any) (map[string]any, map[string]string, error) {
	normalized, fieldErrors, err := cfg.Backend.ValidateDraft(r, draft)
	if err != nil || len(fieldErrors) > 0 {
		return nil, fieldErrors, err
	}
	fieldCode := strings.TrimSpace(fmt.Sprint(normalized["field_code"]))
	before, err := cfg.Backend.FindExisting(r, fieldCode)
	if err != nil {
		return nil, nil, err
	}
	action := "create"
	if before != nil {
		action = "update"
	}
	baseHash := hashSnapshot(before)
	diff := computeProposalDiff(before, normalized)
	tokenBytes := sha256.Sum256([]byte(fmt.Sprintf("%s|%s|%s|%v", cfg.ResourceKey, fieldCode, baseHash, normalized)))
	return map[string]any{
		"valid":         true,
		"resource_key":  cfg.ResourceKey,
		"action":        action,
		"field_code":    fieldCode,
		"before":        before,
		"after":         normalized,
		"diff":          diff,
		"base_hash":     baseHash,
		"preview_token": hex.EncodeToString(tokenBytes[:]),
	}, nil, nil
}

func hashSnapshot(snap map[string]any) string {
	if snap == nil {
		return "none"
	}
	raw, _ := json.Marshal(snap)
	sum := sha256.Sum256(raw)
	return hex.EncodeToString(sum[:])
}

func computeProposalDiff(before, after map[string]any) []ProposalDiffItem {
	keys := make([]string, 0, len(after))
	for k := range after {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	out := make([]ProposalDiffItem, 0)
	for _, k := range keys {
		var prev any
		if before != nil {
			prev = before[k]
		}
		next := after[k]
		pb, _ := json.Marshal(prev)
		nb, _ := json.Marshal(next)
		if string(pb) != string(nb) {
			out = append(out, ProposalDiffItem{Field: k, Before: prev, After: next})
		}
	}
	return out
}

func newProposalID() string {
	var b [4]byte
	_, _ = rand.Read(b[:])
	return fmt.Sprintf("prop_%s_%s", time.Now().UTC().Format("20060102150405"), hex.EncodeToString(b[:]))
}

func toMapOrNil(v any) map[string]any {
	if m, ok := v.(map[string]any); ok {
		return m
	}
	return nil
}
