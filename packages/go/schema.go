// Package deckcore provides a zero-dependency Go backend protocol SDK for Plinth DeckCore.
//
// It compiles type-safe PageSchema definitions into the exact `flowdesk.page.v1` JSON
// contract consumed by @plinth-lab/deckcore-ui, @plinth-lab/deckcore-grid, and the
// DeckCore Vue runtime, and provides standard net/http CRUD/list/save helpers that
// plug directly into net/http, Gin, Echo, Chi, or Fiber.
package deckcore

// SchemaVersion is the wire schema version expected by the DeckCore frontend runtime.
const SchemaVersion = "flowdesk.page.v1"

// Option represents a label/value option item for selects, radios, checkboxes, or tags.
type Option struct {
	Label string `json:"label"`
	Value any    `json:"value"`
	Group string `json:"group,omitempty"`
}

// OptionsSpec wraps static option items and/or remote option API metadata.
type OptionsSpec struct {
	Items     []Option `json:"items,omitempty"`
	API       string   `json:"api,omitempty"`
	DependsOn []string `json:"dependsOn,omitempty"`
}

// FilterSpec describes one search bar filter control.
type FilterSpec struct {
	Key          string       `json:"key"`
	Label        string       `json:"label,omitempty"`
	Hint         string       `json:"hint,omitempty"`
	Type         string       `json:"type"`
	Width        int          `json:"width,omitempty"`
	DefaultValue any          `json:"defaultValue,omitempty"`
	Options      *OptionsSpec `json:"options,omitempty"`
	OptionsAPI   string       `json:"optionsApi,omitempty"`
}

// ColumnSpec describes one table column.
type ColumnSpec struct {
	Key      string         `json:"key"`
	Label    string         `json:"label"`
	Type     string         `json:"type,omitempty"`
	Width    int            `json:"width,omitempty"`
	Fixed    string         `json:"fixed,omitempty"`
	Sortable bool           `json:"sortable,omitempty"`
	Align    string         `json:"align,omitempty"`
	Actions  []string       `json:"actions,omitempty"`
	Extra    map[string]any `json:"extra,omitempty"`
}

// StructuredRowFieldSpec describes a column inside a structuredRows grid field.
type StructuredRowFieldSpec struct {
	Key          string         `json:"key"`
	Label        string         `json:"label"`
	Type         string         `json:"type,omitempty"`
	Required     bool           `json:"required,omitempty"`
	DefaultValue any            `json:"defaultValue,omitempty"`
	Width        int            `json:"width,omitempty"`
	Options      []Option       `json:"options,omitempty"`
	OptionsAPI   string         `json:"optionsApi,omitempty"`
	DependsOn    []string       `json:"dependsOn,omitempty"`
	VisibleWhen  map[string]any `json:"visibleWhen,omitempty"`
}

// StructuredRowsSpec configures an inline spreadsheet-style structuredRows field.
type StructuredRowsSpec struct {
	Storage      string                   `json:"storage,omitempty"`
	Format       string                   `json:"format,omitempty"`
	DefaultMode  string                   `json:"defaultMode,omitempty"`
	Presentation string                   `json:"presentation,omitempty"`
	EmptyRows    int                      `json:"emptyRows,omitempty"`
	ConfigFields []StructuredRowFieldSpec `json:"configFields,omitempty"`
	Fields       []StructuredRowFieldSpec `json:"fields"`
}

// FieldSpec describes one form field inside a FormSection.
type FieldSpec struct {
	Key            string              `json:"key"`
	Label          string              `json:"label"`
	Type           string              `json:"type"`
	Required       bool                `json:"required,omitempty"`
	DefaultValue   any                 `json:"defaultValue,omitempty"`
	Note           string              `json:"note,omitempty"`
	Width          int                 `json:"width,omitempty"`
	Disabled       bool                `json:"disabled,omitempty"`
	Readonly       bool                `json:"readonly,omitempty"`
	Multiple       bool                `json:"multiple,omitempty"`
	Options        *OptionsSpec        `json:"options,omitempty"`
	OptionsAPI     string              `json:"optionsApi,omitempty"`
	DependsOn      []string            `json:"dependsOn,omitempty"`
	StructuredRows *StructuredRowsSpec `json:"structuredRows,omitempty"`
}

// FormSectionSpec groups related fields inside a FormSpec.
type FormSectionSpec struct {
	Key    string      `json:"key"`
	Title  string      `json:"title"`
	Fields []FieldSpec `json:"fields"`
}

// FormEditPolicy controls edit-mode confirmation behavior.
type FormEditPolicy struct {
	DiffConfirm bool `json:"diffConfirm"`
}

// FormSpec describes a drawer/modal form definition.
type FormSpec struct {
	Key          string            `json:"key"`
	Title        string            `json:"title"`
	Presentation string            `json:"presentation,omitempty"`
	Width        int               `json:"width,omitempty"`
	Edit         *FormEditPolicy   `json:"edit,omitempty"`
	Sections     []FormSectionSpec `json:"sections"`
}

// ActionSpec describes a toolbar or row action.
type ActionSpec struct {
	Key     string `json:"key"`
	Label   string `json:"label"`
	Scope   string `json:"scope"` // "toolbar" | "row"
	Type    string `json:"type,omitempty"`
	Form    string `json:"form,omitempty"`
	API     string `json:"api,omitempty"`
	Reload  bool   `json:"reload,omitempty"`
	Confirm *struct {
		Title   string `json:"title"`
		Message string `json:"message"`
	} `json:"confirm,omitempty"`
}

// PageSchema is the fluent builder root matching PHP's PageSchema::make().
type PageSchema struct {
	page        map[string]any
	api         map[string]string
	filters     []FilterSpec
	table       map[string]any
	forms       map[string]FormSpec
	actions     []ActionSpec
	permissions map[string]bool
	features    map[string]any
}

// NewPage creates a new PageSchema builder with default compact density.
func NewPage(key, title string) *PageSchema {
	return &PageSchema{
		page: map[string]any{
			"key":     key,
			"title":   title,
			"density": "compact",
		},
		api:         map[string]string{},
		filters:     []FilterSpec{},
		table:       map[string]any{"rowKey": "id", "kind": "functional", "columns": []ColumnSpec{}},
		forms:       map[string]FormSpec{},
		actions:     []ActionSpec{},
		permissions: map[string]bool{},
		features:    map[string]any{},
	}
}

// Description sets the subtitle/help description of the page.
func (p *PageSchema) Description(desc string) *PageSchema {
	p.page["description"] = desc
	return p
}

// ListAPI registers the list endpoint URL.
func (p *PageSchema) ListAPI(url string) *PageSchema {
	p.api["list"] = url
	return p
}

// SaveAPI registers the create/update endpoint URL.
func (p *PageSchema) SaveAPI(url string) *PageSchema {
	p.api["save"] = url
	return p
}

// RecordAPI registers the single-record detail endpoint URL.
func (p *PageSchema) RecordAPI(url string) *PageSchema {
	p.api["record"] = url
	return p
}

// ExportAPI registers the export endpoint URL.
func (p *PageSchema) ExportAPI(url string) *PageSchema {
	p.api["export"] = url
	return p
}

// AddFilter appends a search filter.
func (p *PageSchema) AddFilter(f FilterSpec) *PageSchema {
	p.filters = append(p.filters, f)
	return p
}

// Table configures the primary row key, table kind, and columns.
func (p *PageSchema) Table(rowKey string, columns ...ColumnSpec) *PageSchema {
	if rowKey == "" {
		rowKey = "id"
	}
	p.table["rowKey"] = rowKey
	p.table["columns"] = columns
	return p
}

// PageSize sets the default page size for the table.
func (p *PageSchema) PageSize(size int) *PageSchema {
	if size > 0 {
		p.table["pageSize"] = size
	}
	return p
}

// AddForm registers a form definition by its key.
func (p *PageSchema) AddForm(form FormSpec) *PageSchema {
	if form.Presentation == "" {
		form.Presentation = "drawer"
	}
	if form.Width <= 0 {
		form.Width = 760
	}
	p.forms[form.Key] = form
	return p
}

// AddAction appends a toolbar or row action and grants permission by default.
func (p *PageSchema) AddAction(action ActionSpec) *PageSchema {
	p.actions = append(p.actions, action)
	if _, exists := p.permissions[action.Key]; !exists {
		p.permissions[action.Key] = true
	}
	return p
}

// Permission explicitly sets whether an action key is permitted.
func (p *PageSchema) Permission(actionKey string, allowed bool) *PageSchema {
	p.permissions[actionKey] = allowed
	return p
}

// Feature sets a page feature flag (e.g. initialQuery, columnPrefs).
func (p *PageSchema) Feature(key string, value any) *PageSchema {
	p.features[key] = value
	return p
}

// Compile produces the final wire-compatible map matching PHP PageSchema::toArray().
func (p *PageSchema) Compile() map[string]any {
	return map[string]any{
		"schemaVersion": SchemaVersion,
		"page":          p.page,
		"api":           p.api,
		"filters":       p.filters,
		"table":         p.table,
		"forms":         p.forms,
		"actions":       p.actions,
		"permissions":   p.permissions,
		"preferences":   map[string]any{},
		"features":      p.features,
		"watermark":     map[string]any{},
		"ui":            map[string]any{},
	}
}
