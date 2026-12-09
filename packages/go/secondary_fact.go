package deckcore

// Concurrent secondary-fact execution, composite-key merging, and a bounded
// in-process cache for immutable read-only report query results.

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"strconv"
	"strings"
	"sync"
	"time"
)

// ReportRow is one normalized report result row shared by primary and secondary facts.
type ReportRow = map[string]any

// SecondaryFactQuery loads one read-only fact table and must honor ctx.
type SecondaryFactQuery func(ctx context.Context) ([]ReportRow, error)

// SecondaryFactJoinMode controls how unmatched fact rows are handled.
type SecondaryFactJoinMode string

const (
	SecondaryFactJoinLeft  SecondaryFactJoinMode = "left"
	SecondaryFactJoinOuter SecondaryFactJoinMode = "outer"
)

// SecondaryFactConflict controls how a fact field competes with an existing primary field.
type SecondaryFactConflict string

const (
	SecondaryFactConflictOverwrite SecondaryFactConflict = "overwrite"
	SecondaryFactConflictKeepMain  SecondaryFactConflict = "keep_main"
	SecondaryFactConflictSum       SecondaryFactConflict = "sum"
)

// DefaultSecondaryFactMaxConcurrency bounds how many fact queries may run at once.
const DefaultSecondaryFactMaxConcurrency = 8

// SecondaryFactSpec declares one concurrent fact-table query and its merge policy.
type SecondaryFactSpec struct {
	Name     string
	Query    SecondaryFactQuery
	JoinKeys []string
	JoinMode SecondaryFactJoinMode // Empty defaults to left.
	Conflict SecondaryFactConflict // Empty defaults to overwrite.
	Fields   []string              // Empty merges every non-key fact field.
	Defaults map[string]any        // Applied only to unmatched primary rows.
}

// RunSecondaryFacts executes all queries concurrently, then merges results into a
// copied primary row set in declaration order. The first failure cancels the shared
// query context and is returned after every started query exits.
func RunSecondaryFacts(ctx context.Context, primaryRows []ReportRow, facts ...SecondaryFactSpec) ([]ReportRow, error) {
	if ctx == nil {
		ctx = context.Background()
	}
	if err := ctx.Err(); err != nil {
		return nil, err
	}

	normalized := make([]SecondaryFactSpec, len(facts))
	for index, fact := range facts {
		next, err := normalizeSecondaryFact(fact, index)
		if err != nil {
			return nil, fmt.Errorf("secondary fact %q: %w", secondaryFactLabel(index, fact.Name), err)
		}
		normalized[index] = next
	}
	rows := cloneReportRows(primaryRows)
	if len(normalized) == 0 {
		return rows, nil
	}

	results := make([][]ReportRow, len(normalized))
	runCtx, cancel := context.WithCancel(ctx)
	defer cancel()
	var wg sync.WaitGroup
	var firstErr error
	var firstErrOnce sync.Once
	semaphore := make(chan struct{}, DefaultSecondaryFactMaxConcurrency)
launchQueries:
	for index := range normalized {
		select {
		case semaphore <- struct{}{}:
		case <-runCtx.Done():
			break launchQueries
		}
		fact := normalized[index]
		wg.Add(1)
		go func(resultIndex int, spec SecondaryFactSpec) {
			defer wg.Done()
			defer func() {
				<-semaphore
			}()
			factRows, err := spec.Query(runCtx)
			if err != nil {
				wrapped := fmt.Errorf("secondary fact %q: %w", spec.Name, err)
				firstErrOnce.Do(func() {
					firstErr = wrapped
					cancel()
				})
				return
			}
			results[resultIndex] = factRows
		}(index, fact)
	}
	wg.Wait()
	if firstErr != nil {
		return nil, firstErr
	}
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	for index, fact := range normalized {
		merged, err := mergeSecondaryFactRows(rows, results[index], fact)
		if err != nil {
			return nil, fmt.Errorf("secondary fact %q: %w", fact.Name, err)
		}
		rows = merged
	}
	return rows, nil
}

func normalizeSecondaryFact(fact SecondaryFactSpec, index int) (SecondaryFactSpec, error) {
	if fact.Query == nil {
		return fact, errors.New("query function must not be nil")
	}
	fact.Name = secondaryFactLabel(index, fact.Name)
	seen := make(map[string]struct{}, len(fact.JoinKeys))
	joinKeys := make([]string, 0, len(fact.JoinKeys))
	for _, key := range fact.JoinKeys {
		key = strings.TrimSpace(key)
		if key == "" {
			continue
		}
		if _, exists := seen[key]; exists {
			continue
		}
		seen[key] = struct{}{}
		joinKeys = append(joinKeys, key)
	}
	fact.JoinKeys = joinKeys
	if len(fact.JoinKeys) == 0 {
		return fact, errors.New("join keys must contain at least one non-empty field")
	}

	joinMode := SecondaryFactJoinMode(strings.ToLower(strings.TrimSpace(string(fact.JoinMode))))
	if joinMode == "" {
		joinMode = SecondaryFactJoinLeft
	}
	if joinMode != SecondaryFactJoinLeft && joinMode != SecondaryFactJoinOuter {
		return fact, fmt.Errorf("unsupported join mode %q", fact.JoinMode)
	}
	fact.JoinMode = joinMode

	conflict := SecondaryFactConflict(strings.ToLower(strings.TrimSpace(string(fact.Conflict))))
	if conflict == "" {
		conflict = SecondaryFactConflictOverwrite
	}
	switch conflict {
	case SecondaryFactConflictOverwrite, SecondaryFactConflictKeepMain, SecondaryFactConflictSum:
	default:
		return fact, fmt.Errorf("unsupported conflict mode %q", fact.Conflict)
	}
	fact.Conflict = conflict
	fact.Fields = append([]string(nil), fact.Fields...)
	fact.Defaults = maps.Clone(fact.Defaults)
	return fact, nil
}

func secondaryFactLabel(index int, name string) string {
	name = strings.TrimSpace(name)
	if name == "" {
		return fmt.Sprintf("#%d", index+1)
	}
	return name
}

func mergeSecondaryFactRows(primaryRows, factRows []ReportRow, fact SecondaryFactSpec) ([]ReportRow, error) {
	joinKeySet := make(map[string]struct{}, len(fact.JoinKeys))
	for _, key := range fact.JoinKeys {
		joinKeySet[key] = struct{}{}
	}
	factIndex := make(map[string]ReportRow, len(factRows))
	factOrder := make([]string, 0, len(factRows))
	for _, factRow := range factRows {
		if factRow == nil {
			continue
		}
		key, err := secondaryFactCompositeKey(factRow, fact.JoinKeys)
		if err != nil {
			return nil, fmt.Errorf("build fact composite key: %w", err)
		}
		if _, exists := factIndex[key]; !exists {
			factOrder = append(factOrder, key)
		}
		factIndex[key] = factRow // Last duplicate wins.
	}

	allowedFields := make(map[string]struct{}, len(fact.Fields))
	for _, field := range fact.Fields {
		if field = strings.TrimSpace(field); field != "" {
			allowedFields[field] = struct{}{}
		}
	}
	allowAll := len(fact.Fields) == 0
	matchedKeys := make(map[string]struct{}, len(factIndex))
	merged := make([]ReportRow, 0, len(primaryRows)+len(factOrder))
	for _, primaryRow := range primaryRows {
		row := cloneReportRow(primaryRow)
		key, err := secondaryFactCompositeKey(row, fact.JoinKeys)
		if err != nil {
			return nil, fmt.Errorf("build primary composite key: %w", err)
		}
		factRow, matched := factIndex[key]
		if !matched {
			for field, value := range fact.Defaults {
				if _, exists := row[field]; !exists {
					row[field] = value
				}
			}
			merged = append(merged, row)
			continue
		}
		matchedKeys[key] = struct{}{}
		copySecondaryFactFields(row, factRow, joinKeySet, allowedFields, allowAll, fact.Conflict)
		merged = append(merged, row)
	}

	if fact.JoinMode == SecondaryFactJoinOuter {
		for _, key := range factOrder {
			if _, matched := matchedKeys[key]; matched {
				continue
			}
			factRow := factIndex[key]
			row := make(ReportRow, len(factRow))
			for _, joinKey := range fact.JoinKeys {
				row[joinKey] = factRow[joinKey]
			}
			copySecondaryFactFields(row, factRow, joinKeySet, allowedFields, allowAll, fact.Conflict)
			merged = append(merged, row)
		}
	}
	return merged, nil
}

func copySecondaryFactFields(
	row ReportRow,
	factRow ReportRow,
	joinKeys map[string]struct{},
	allowed map[string]struct{},
	allowAll bool,
	conflict SecondaryFactConflict,
) {
	for field, value := range factRow {
		if _, isJoinKey := joinKeys[field]; isJoinKey {
			continue
		}
		if !allowAll {
			if _, ok := allowed[field]; !ok {
				continue
			}
		}
		existing, exists := row[field]
		if conflict == SecondaryFactConflictKeepMain && exists && existing != nil && existing != "" {
			continue
		}
		if conflict == SecondaryFactConflictSum {
			left, leftOK := secondaryFactNumber(existing)
			right, rightOK := secondaryFactNumber(value)
			if leftOK && rightOK {
				row[field] = left + right
				continue
			}
		}
		row[field] = value
	}
}

func secondaryFactCompositeKey(row ReportRow, joinKeys []string) (string, error) {
	parts := make([]any, len(joinKeys))
	for index, key := range joinKeys {
		parts[index] = row[key]
	}
	encoded, err := json.Marshal(parts)
	if err != nil {
		return "", err
	}
	return string(encoded), nil
}

func secondaryFactNumber(value any) (float64, bool) {
	switch number := value.(type) {
	case json.Number:
		parsed, err := number.Float64()
		return parsed, err == nil
	case string:
		parsed, err := strconv.ParseFloat(strings.TrimSpace(number), 64)
		return parsed, err == nil
	case []byte:
		parsed, err := strconv.ParseFloat(strings.TrimSpace(string(number)), 64)
		return parsed, err == nil
	}
	reflected := reflect.ValueOf(value)
	switch reflected.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return float64(reflected.Int()), true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return float64(reflected.Uint()), true
	case reflect.Float32, reflect.Float64:
		return reflected.Float(), true
	default:
		return 0, false
	}
}

func cloneReportRows(rows []ReportRow) []ReportRow {
	if rows == nil {
		return nil
	}
	cloned := make([]ReportRow, len(rows))
	for index, row := range rows {
		cloned[index] = cloneReportRow(row)
	}
	return cloned
}

func cloneReportRow(row ReportRow) ReportRow {
	if row == nil {
		return ReportRow{}
	}
	return maps.Clone(row)
}

// cloneReportQueryCacheValue isolates cache storage and reads from caller mutations.
func cloneReportQueryCacheValue(value any) any {
	if value == nil {
		return nil
	}
	cloned := cloneReportQueryReflectValue(reflect.ValueOf(value))
	if !cloned.IsValid() {
		return nil
	}
	return cloned.Interface()
}

func cloneReportQueryReflectValue(value reflect.Value) reflect.Value {
	if !value.IsValid() {
		return value
	}
	switch value.Kind() {
	case reflect.Interface:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		cloned := cloneReportQueryReflectValue(value.Elem())
		result := reflect.New(value.Type()).Elem()
		result.Set(cloned)
		return result
	case reflect.Map:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		result := reflect.MakeMapWithSize(value.Type(), value.Len())
		iter := value.MapRange()
		for iter.Next() {
			result.SetMapIndex(
				cloneReportQueryReflectValue(iter.Key()),
				cloneReportQueryReflectValue(iter.Value()),
			)
		}
		return result
	case reflect.Slice:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		result := reflect.MakeSlice(value.Type(), value.Len(), value.Len())
		for index := 0; index < value.Len(); index++ {
			result.Index(index).Set(cloneReportQueryReflectValue(value.Index(index)))
		}
		return result
	case reflect.Array:
		result := reflect.New(value.Type()).Elem()
		for index := 0; index < value.Len(); index++ {
			result.Index(index).Set(cloneReportQueryReflectValue(value.Index(index)))
		}
		return result
	case reflect.Pointer:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		result := reflect.New(value.Type().Elem())
		result.Elem().Set(cloneReportQueryReflectValue(value.Elem()))
		return result
	default:
		return value
	}
}

// ReportQueryCacheKey identifies one read-only report query. Bindings and Scope are
// JSON-canonicalized, so map ordering produces stable keys.
type ReportQueryCacheKey struct {
	SQL      string
	Bindings any
	Scope    any
}

// ReportQueryLoader loads an uncached report result.
type ReportQueryLoader func(ctx context.Context) (any, error)

// DefaultReportQueryCacheMaxEntries limits the default in-process cache footprint.
const DefaultReportQueryCacheMaxEntries = 512

type reportQueryCacheEntry struct {
	value     any
	expiresAt time.Time
	sequence  uint64
}

// ReportQueryCache is a concurrency-safe cache for immutable report results.
type ReportQueryCache struct {
	mu         sync.Mutex
	defaultTTL time.Duration
	maxEntries int
	entries    map[string]reportQueryCacheEntry
	nextSeq    uint64
	now        func() time.Time
}

// NewReportQueryCache creates a bounded cache. A non-positive TTL disables storage;
// a non-positive maxEntries value uses DefaultReportQueryCacheMaxEntries.
func NewReportQueryCache(defaultTTL time.Duration, maxEntries int) *ReportQueryCache {
	if maxEntries <= 0 {
		maxEntries = DefaultReportQueryCacheMaxEntries
	}
	return &ReportQueryCache{
		defaultTTL: defaultTTL,
		maxEntries: maxEntries,
		entries:    make(map[string]reportQueryCacheEntry),
		now:        time.Now,
	}
}

// Get returns a cached value and whether it is still valid.
func (c *ReportQueryCache) Get(key ReportQueryCacheKey) (any, bool, error) {
	id, err := reportQueryCacheID(key)
	if err != nil {
		return nil, false, err
	}
	value, hit := c.getByID(id)
	return value, hit, nil
}

// Set stores a value using the cache default TTL.
func (c *ReportQueryCache) Set(key ReportQueryCacheKey, value any) error {
	id, err := reportQueryCacheID(key)
	if err != nil {
		return err
	}
	c.setByID(id, value, c.defaultTTL)
	return nil
}

// SetWithTTL stores a value with an explicit TTL. Non-positive TTLs skip storage.
func (c *ReportQueryCache) SetWithTTL(key ReportQueryCacheKey, value any, ttl time.Duration) error {
	id, err := reportQueryCacheID(key)
	if err != nil {
		return err
	}
	c.setByID(id, value, ttl)
	return nil
}

// Load returns a hit when available. On a miss it calls loader and refreshes the
// cache. Bypass skips the read but still stores the fresh result.
func (c *ReportQueryCache) Load(
	ctx context.Context,
	key ReportQueryCacheKey,
	loader ReportQueryLoader,
	bypass bool,
) (any, bool, error) {
	if ctx == nil {
		ctx = context.Background()
	}
	if err := ctx.Err(); err != nil {
		return nil, false, err
	}
	if loader == nil {
		return nil, false, errors.New("report query loader must not be nil")
	}
	id, err := reportQueryCacheID(key)
	if err != nil {
		return nil, false, err
	}
	if !bypass {
		if value, hit := c.getByID(id); hit {
			return value, true, nil
		}
	}
	value, err := loader(ctx)
	if err != nil {
		return nil, false, err
	}
	if err := ctx.Err(); err != nil {
		return nil, false, err
	}
	c.setByID(id, value, c.defaultTTL)
	return value, false, nil
}

// Invalidate removes one cache entry.
func (c *ReportQueryCache) Invalidate(key ReportQueryCacheKey) error {
	id, err := reportQueryCacheID(key)
	if err != nil {
		return err
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	delete(c.entries, id)
	return nil
}

func (c *ReportQueryCache) getByID(id string) (any, bool) {
	c.mu.Lock()
	now := c.now()
	entry, exists := c.entries[id]
	if !exists {
		c.mu.Unlock()
		return nil, false
	}
	if !entry.expiresAt.After(now) {
		delete(c.entries, id)
		c.mu.Unlock()
		return nil, false
	}
	c.mu.Unlock()
	return cloneReportQueryCacheValue(entry.value), true
}

func (c *ReportQueryCache) setByID(id string, value any, ttl time.Duration) {
	if ttl <= 0 {
		return
	}
	value = cloneReportQueryCacheValue(value)
	c.mu.Lock()
	defer c.mu.Unlock()
	now := c.now()
	c.pruneExpiredLocked(now)
	delete(c.entries, id)
	c.evictToLimitLocked()
	c.nextSeq++
	c.entries[id] = reportQueryCacheEntry{
		value:     value,
		expiresAt: now.Add(ttl),
		sequence:  c.nextSeq,
	}
}

func (c *ReportQueryCache) pruneExpiredLocked(now time.Time) {
	for id, entry := range c.entries {
		if !entry.expiresAt.After(now) {
			delete(c.entries, id)
		}
	}
}

func (c *ReportQueryCache) evictToLimitLocked() {
	for len(c.entries) >= c.maxEntries {
		var oldestID string
		var oldestSequence uint64
		for id, entry := range c.entries {
			if oldestID == "" || entry.sequence < oldestSequence {
				oldestID = id
				oldestSequence = entry.sequence
			}
		}
		delete(c.entries, oldestID)
	}
}

func reportQueryCacheID(key ReportQueryCacheKey) (string, error) {
	if strings.TrimSpace(key.SQL) == "" {
		return "", errors.New("report query cache SQL must not be empty")
	}
	canonical, err := json.Marshal([]any{key.SQL, key.Bindings, key.Scope})
	if err != nil {
		return "", fmt.Errorf("encode report query cache key: %w", err)
	}
	sum := sha256.Sum256(canonical)
	return fmt.Sprintf("%x", sum), nil
}
