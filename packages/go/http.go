package deckcore

import (
	"encoding/json"
	"net/http"
	"strconv"
	"strings"
)

// ListQuery holds normalized pagination, sort, and filter parameters parsed from an HTTP request.
type ListQuery struct {
	Page     int
	PageSize int
	SortBy   string
	SortDir  string
	Filters  map[string]string
}

// ParseListQuery extracts pagination, sort, and filter parameters from a standard HTTP request.
func ParseListQuery(r *http.Request, defaultPageSize int) ListQuery {
	if defaultPageSize <= 0 {
		defaultPageSize = 50
	}
	q := r.URL.Query()
	page, err := strconv.Atoi(q.Get("page"))
	if err != nil || page < 1 {
		page = 1
	}
	pageSize, err := strconv.Atoi(q.Get("pageSize"))
	if err != nil || pageSize < 1 {
		pageSize = defaultPageSize
	}
	if pageSize > 5000 {
		pageSize = 5000
	}
	sortDir := strings.ToLower(strings.TrimSpace(q.Get("sortDir")))
	if sortDir != "asc" && sortDir != "desc" {
		sortDir = ""
	}
	filters := map[string]string{}
	for k, vals := range q {
		switch k {
		case "page", "pageSize", "sortBy", "sortDir", "__fd_filters", "__fd_request_id":
			continue
		}
		if len(vals) > 0 && strings.TrimSpace(vals[0]) != "" {
			filters[k] = strings.TrimSpace(vals[0])
		}
	}
	return ListQuery{
		Page:     page,
		PageSize: pageSize,
		SortBy:   strings.TrimSpace(q.Get("sortBy")),
		SortDir:  sortDir,
		Filters:  filters,
	}
}

// WriteEnvelope writes the standard DeckCore JSON envelope (`{ret, msg, content}`).
func WriteEnvelope(w http.ResponseWriter, statusCode int, ret int, msg string, content any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(statusCode)
	_ = json.NewEncoder(w).Encode(map[string]any{
		"ret":     ret,
		"msg":     msg,
		"content": content,
	})
}

// WriteSchema writes a compiled PageSchema response.
func WriteSchema(w http.ResponseWriter, schema *PageSchema) {
	WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
		"schema": schema.Compile(),
	})
}

// WriteList writes a paginated list response (`rows`, `total`, `pagination`).
func WriteList(w http.ResponseWriter, rows any, total int, page int, pageSize int) {
	if rows == nil {
		rows = []any{}
	}
	WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
		"rows":  rows,
		"total": total,
		"pagination": map[string]int{
			"page":     page,
			"pageSize": pageSize,
			"total":    total,
		},
	})
}

// WriteRecord writes a single-record detail response (`row`).
func WriteRecord(w http.ResponseWriter, row any) {
	WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
		"row": row,
	})
}

// WriteSaved writes a successful create/update response.
func WriteSaved(w http.ResponseWriter, id any, row any, message string) {
	if message == "" {
		message = "保存成功"
	}
	content := map[string]any{
		"saved":   true,
		"id":      id,
		"message": message,
	}
	if row != nil {
		content["row"] = row
	}
	WriteEnvelope(w, http.StatusOK, 1, "ok", content)
}

// WriteValidationErrors writes field-level validation errors in DeckCore format.
func WriteValidationErrors(w http.ResponseWriter, fieldErrors map[string]string) {
	WriteEnvelope(w, http.StatusOK, 1, "ok", map[string]any{
		"saved":  false,
		"errors": fieldErrors,
	})
}

// WriteError writes an error envelope with HTTP status code.
func WriteError(w http.ResponseWriter, statusCode int, message string) {
	WriteEnvelope(w, statusCode, 0, message, map[string]any{})
}

// DecodeBody decodes a JSON request body into dst (capped at 4 MiB).
func DecodeBody(r *http.Request, dst any) error {
	defer r.Body.Close()
	return json.NewDecoder(http.MaxBytesReader(nil, r.Body, 4<<20)).Decode(dst)
}

// ResourceController defines the minimal CRUD callbacks mounted by ResourceHandler.
type ResourceController interface {
	Schema() *PageSchema
	List(r *http.Request, q ListQuery) (rows any, total int, err error)
	Record(r *http.Request, id string) (any, error)
	Save(r *http.Request, payload map[string]any) (id any, row any, validationErrors map[string]string, err error)
}

// ResourceHandler returns an http.Handler serving `/schema`, `/data`, `/record`, and `/save`
// under a resource prefix (e.g. `http.StripPrefix("/api/orders", deckcore.ResourceHandler(ctrl))`).
func ResourceHandler(ctrl ResourceController) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/schema", func(w http.ResponseWriter, r *http.Request) {
		WriteSchema(w, ctrl.Schema())
	})
	mux.HandleFunc("/data", func(w http.ResponseWriter, r *http.Request) {
		q := ParseListQuery(r, 50)
		rows, total, err := ctrl.List(r, q)
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		WriteList(w, rows, total, q.Page, q.PageSize)
	})
	mux.HandleFunc("/record", func(w http.ResponseWriter, r *http.Request) {
		id := strings.TrimSpace(r.URL.Query().Get("id"))
		if id == "" {
			WriteError(w, http.StatusBadRequest, "missing id")
			return
		}
		row, err := ctrl.Record(r, id)
		if err != nil {
			WriteError(w, http.StatusNotFound, err.Error())
			return
		}
		WriteRecord(w, row)
	})
	mux.HandleFunc("/save", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			WriteError(w, http.StatusMethodNotAllowed, "method not allowed")
			return
		}
		var payload map[string]any
		if err := DecodeBody(r, &payload); err != nil {
			WriteError(w, http.StatusBadRequest, "invalid json payload")
			return
		}
		id, row, fieldErrors, err := ctrl.Save(r, payload)
		if len(fieldErrors) > 0 {
			WriteValidationErrors(w, fieldErrors)
			return
		}
		if err != nil {
			WriteError(w, http.StatusInternalServerError, err.Error())
			return
		}
		WriteSaved(w, id, row, "保存成功")
	})
	return mux
}
