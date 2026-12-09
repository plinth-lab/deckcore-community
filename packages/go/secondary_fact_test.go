package deckcore

import (
	"context"
	"errors"
	"fmt"
	"testing"
	"time"
)

func TestRunSecondaryFactsConcurrentLeftMergeAndConflicts(t *testing.T) {
	started := make(chan struct{}, 3)
	release := make(chan struct{})
	query := func(rows []ReportRow) SecondaryFactQuery {
		return func(ctx context.Context) ([]ReportRow, error) {
			started <- struct{}{}
			select {
			case <-release:
				return rows, nil
			case <-ctx.Done():
				return nil, ctx.Err()
			}
		}
	}

	primary := []ReportRow{
		{"day": "2026-01-01", "channel": "a", "revenue": 100.0, "cost": 5.0, "note": "main"},
		{"day": "2026-01-02", "channel": "b", "revenue": 80.0},
	}
	facts := []SecondaryFactSpec{
		{
			Name: "cost",
			Query: query([]ReportRow{
				{"day": "2026-01-01", "channel": "a", "cost": 20.0},
				{"day": "2026-01-03", "channel": "a", "cost": 99.0},
			}),
			JoinKeys: []string{"day", "channel"},
			Conflict: SecondaryFactConflictSum,
			Fields:   []string{"cost"},
			Defaults: map[string]any{"cost": 0.0},
		},
		{
			Name:     "keep",
			Query:    query([]ReportRow{{"day": "2026-01-01", "channel": "a", "revenue": 999.0, "note": "fact"}}),
			JoinKeys: []string{"day", "channel"},
			Conflict: SecondaryFactConflictKeepMain,
			Fields:   []string{"revenue", "note"},
		},
		{
			Name:     "status",
			Query:    query([]ReportRow{{"day": "2026-01-01", "channel": "a", "status": "closed", "cost": 999.0}}),
			JoinKeys: []string{"day", "channel"},
			Conflict: SecondaryFactConflictOverwrite,
			Fields:   []string{"status"},
		},
	}

	type runResult struct {
		rows []ReportRow
		err  error
	}
	done := make(chan runResult, 1)
	go func() {
		rows, err := RunSecondaryFacts(context.Background(), primary, facts...)
		done <- runResult{rows: rows, err: err}
	}()

	timer := time.NewTimer(2 * time.Second)
	defer timer.Stop()
	for range facts {
		select {
		case <-started:
		case <-timer.C:
			close(release)
			t.Fatal("fact queries did not start concurrently")
		}
	}
	close(release)

	result := <-done
	if result.err != nil {
		t.Fatalf("RunSecondaryFacts returned error: %v", result.err)
	}
	if len(result.rows) != 2 {
		t.Fatalf("left join row count = %d, want 2", len(result.rows))
	}

	first := reportRowByValue(t, result.rows, "day", "2026-01-01")
	if cost, ok := secondaryFactNumber(first["cost"]); !ok || cost != 25 {
		t.Fatalf("sum conflict cost = %#v, want 25", first["cost"])
	}
	if first["revenue"] != 100.0 || first["note"] != "main" {
		t.Fatalf("keep_main overwrote primary fields: %#v", first)
	}
	if first["status"] != "closed" {
		t.Fatalf("overwrite conflict status = %#v, want closed", first["status"])
	}

	second := reportRowByValue(t, result.rows, "day", "2026-01-02")
	if cost, ok := secondaryFactNumber(second["cost"]); !ok || cost != 0 {
		t.Fatalf("unmatched default cost = %#v, want 0", second["cost"])
	}
	if primary[0]["cost"] != 5.0 || primary[0]["note"] != "main" {
		t.Fatalf("RunSecondaryFacts mutated primary input: %#v", primary[0])
	}
}

func TestRunSecondaryFactsOuterJoinAppendsUnmatchedFactRows(t *testing.T) {
	primary := []ReportRow{{"day": "2026-01-01", "channel": "a", "revenue": 100.0}}
	facts := []SecondaryFactSpec{{
		Name:     "cost",
		JoinKeys: []string{"day", "channel"},
		JoinMode: SecondaryFactJoinOuter,
		Conflict: SecondaryFactConflictOverwrite,
		Fields:   []string{"cost", "note"},
		Query: func(context.Context) ([]ReportRow, error) {
			return []ReportRow{
				{"day": "2026-01-01", "channel": "a", "cost": 3.0},
				{"day": "2026-01-02", "channel": "b", "cost": 4.0, "note": "orphan"},
			}, nil
		},
	}}

	rows, err := RunSecondaryFacts(context.Background(), primary, facts...)
	if err != nil {
		t.Fatalf("RunSecondaryFacts returned error: %v", err)
	}
	if len(rows) != 2 {
		t.Fatalf("outer join row count = %d, want 2", len(rows))
	}
	orphan := reportRowByValue(t, rows, "day", "2026-01-02")
	if orphan["channel"] != "b" || orphan["note"] != "orphan" {
		t.Fatalf("unexpected outer row: %#v", orphan)
	}
	if cost, ok := secondaryFactNumber(orphan["cost"]); !ok || cost != 4 {
		t.Fatalf("outer fact cost = %#v, want 4", orphan["cost"])
	}
}

func TestRunSecondaryFactsContextCancellation(t *testing.T) {
	t.Run("pre-cancelled", func(t *testing.T) {
		ctx, cancel := context.WithCancel(context.Background())
		cancel()
		called := false
		_, err := RunSecondaryFacts(ctx, nil, SecondaryFactSpec{
			Name:     "cost",
			JoinKeys: []string{"day"},
			Query: func(context.Context) ([]ReportRow, error) {
				called = true
				return nil, nil
			},
		})
		if !errors.Is(err, context.Canceled) {
			t.Fatalf("error = %v, want context.Canceled", err)
		}
		if called {
			t.Fatal("query ran after the context was already canceled")
		}
	})

	t.Run("in-flight", func(t *testing.T) {
		ctx, cancel := context.WithCancel(context.Background())
		queryStarted := make(chan struct{})
		done := make(chan error, 1)
		go func() {
			_, err := RunSecondaryFacts(ctx, nil, SecondaryFactSpec{
				Name:     "cost",
				JoinKeys: []string{"day"},
				Query: func(runCtx context.Context) ([]ReportRow, error) {
					close(queryStarted)
					<-runCtx.Done()
					return nil, runCtx.Err()
				},
			})
			done <- err
		}()

		<-queryStarted
		cancel()
		if err := <-done; !errors.Is(err, context.Canceled) {
			t.Fatalf("error = %v, want context.Canceled", err)
		}
	})
}

func TestRunSecondaryFactsPropagatesErrorAndCancelsSiblings(t *testing.T) {
	sentinel := errors.New("fact database unavailable")
	siblingCancelled := make(chan struct{})
	facts := []SecondaryFactSpec{
		{
			Name:     "broken",
			JoinKeys: []string{"day"},
			Query: func(context.Context) ([]ReportRow, error) {
				return nil, sentinel
			},
		},
		{
			Name:     "waiting",
			JoinKeys: []string{"day"},
			Query: func(ctx context.Context) ([]ReportRow, error) {
				<-ctx.Done()
				close(siblingCancelled)
				return nil, ctx.Err()
			},
		},
	}

	_, err := RunSecondaryFacts(context.Background(), nil, facts...)
	if !errors.Is(err, sentinel) {
		t.Fatalf("error = %v, want wrapped sentinel", err)
	}
	select {
	case <-siblingCancelled:
	case <-time.After(time.Second):
		t.Fatal("sibling query was not canceled after the first error")
	}
}

func TestReportQueryCacheHitExpiryBypassAndInvalidate(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	cache := NewReportQueryCache(time.Minute, 8)
	cache.now = func() time.Time { return now }

	key := ReportQueryCacheKey{
		SQL:      "SELECT day, SUM(amount) FROM sales GROUP BY day",
		Bindings: []any{"2026-01-01", "2026-01-31"},
		Scope:    map[string]any{"tenant": "tenant-a", "role": "analyst"},
	}
	loads := 0
	loader := func(context.Context) (any, error) {
		loads++
		return fmt.Sprintf("value-%d", loads), nil
	}

	value, hit, err := cache.Load(context.Background(), key, loader, false)
	if err != nil || hit || value != "value-1" {
		t.Fatalf("first load = (%v, %t, %v), want value-1 miss", value, hit, err)
	}
	equivalentKey := ReportQueryCacheKey{
		SQL:      key.SQL,
		Bindings: []any{"2026-01-01", "2026-01-31"},
		Scope:    map[string]any{"role": "analyst", "tenant": "tenant-a"},
	}
	value, hit, err = cache.Load(context.Background(), equivalentKey, loader, false)
	if err != nil || !hit || value != "value-1" || loads != 1 {
		t.Fatalf("equivalent key = (%v, %t, %v), loads=%d", value, hit, err, loads)
	}

	otherBindings := key
	otherBindings.Bindings = []any{"2026-02-01", "2026-02-28"}
	_, hit, err = cache.Load(context.Background(), otherBindings, loader, false)
	if err != nil || hit || loads != 2 {
		t.Fatalf("binding separation: hit=%t loads=%d err=%v", hit, loads, err)
	}
	otherScope := key
	otherScope.Scope = map[string]any{"tenant": "tenant-b", "role": "analyst"}
	_, hit, err = cache.Load(context.Background(), otherScope, loader, false)
	if err != nil || hit || loads != 3 {
		t.Fatalf("scope separation: hit=%t loads=%d err=%v", hit, loads, err)
	}

	value, hit, err = cache.Load(context.Background(), key, loader, true)
	if err != nil || hit || value != "value-4" || loads != 4 {
		t.Fatalf("bypass load = (%v, %t, %v), loads=%d", value, hit, err, loads)
	}
	value, hit, err = cache.Load(context.Background(), key, loader, false)
	if err != nil || !hit || value != "value-4" || loads != 4 {
		t.Fatalf("refreshed cache = (%v, %t, %v), loads=%d", value, hit, err, loads)
	}

	now = now.Add(61 * time.Second)
	value, hit, err = cache.Load(context.Background(), key, loader, false)
	if err != nil || hit || value != "value-5" || loads != 5 {
		t.Fatalf("expired load = (%v, %t, %v), loads=%d", value, hit, err, loads)
	}
	if err := cache.Invalidate(key); err != nil {
		t.Fatalf("Invalidate returned error: %v", err)
	}
	if value, hit, err := cache.Get(key); err != nil || hit || value != nil {
		t.Fatalf("Get after Invalidate = (%v, %t, %v), want miss", value, hit, err)
	}
}

func TestReportQueryCacheEvictsToMaxEntries(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	cache := NewReportQueryCache(time.Hour, 2)
	cache.now = func() time.Time { return now }
	keys := []ReportQueryCacheKey{
		{SQL: "SELECT 1", Bindings: nil, Scope: "tenant-a"},
		{SQL: "SELECT 2", Bindings: nil, Scope: "tenant-a"},
		{SQL: "SELECT 3", Bindings: nil, Scope: "tenant-a"},
	}
	for index, key := range keys {
		now = now.Add(time.Second)
		if err := cache.SetWithTTL(key, index, time.Hour); err != nil {
			t.Fatalf("SetWithTTL(%d) returned error: %v", index, err)
		}
	}
	if _, hit, err := cache.Get(keys[0]); err != nil || hit {
		t.Fatalf("oldest entry still cached: hit=%t err=%v", hit, err)
	}
	for _, key := range keys[1:] {
		if value, hit, err := cache.Get(key); err != nil || !hit || value == nil {
			t.Fatalf("retained entry missing: value=%v hit=%t err=%v", value, hit, err)
		}
	}
}

func reportRowByValue(t *testing.T, rows []ReportRow, field string, value any) ReportRow {
	t.Helper()
	for _, row := range rows {
		if row[field] == value {
			return row
		}
	}
	t.Fatalf("row with %s=%v not found in %#v", field, value, rows)
	return nil
}
