package scrywatch_test

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"sync"
	"testing"
	"time"

	scrywatch "github.com/sniderwebdev/scrywatch-sdk/packages/go"
)

// recordingServer collects the batches it receives.
type recordingServer struct {
	*httptest.Server
	mu      sync.Mutex
	batches [][]scrywatch.LogEvent
}

func newRecordingServer(t *testing.T) *recordingServer {
	t.Helper()
	s := &recordingServer{}
	s.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Events []scrywatch.LogEvent `json:"events"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		s.mu.Lock()
		s.batches = append(s.batches, body.Events)
		s.mu.Unlock()
		w.WriteHeader(202)
	}))
	t.Cleanup(s.Close)
	return s
}

func TestClient_Send_splitsBatchesAndFillsDefaults(t *testing.T) {
	srv := newRecordingServer(t)
	client := scrywatch.NewClient(srv.URL, "k", scrywatch.WithService("api"), scrywatch.WithEnvironment("prod"))
	events := make([]scrywatch.LogEvent, 120)
	events[0].Service = "own"
	if err := client.Send(context.Background(), events); err != nil {
		t.Fatal(err)
	}
	if len(srv.batches) != 3 || len(srv.batches[0]) != 50 || len(srv.batches[2]) != 20 {
		t.Fatalf("unexpected batches: %d", len(srv.batches))
	}
	if srv.batches[0][0].Service != "own" || srv.batches[0][1].Service != "api" || srv.batches[0][1].Environment != "prod" {
		t.Error("client defaults should fill only empty fields")
	}
	if events[1].Service != "" {
		t.Error("the caller's events were changed")
	}
}

func TestClient_Send_retries429(t *testing.T) {
	calls := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		if calls == 1 {
			w.WriteHeader(429)
			return
		}
		w.WriteHeader(202)
	}))
	defer srv.Close()
	if err := scrywatch.NewClient(srv.URL, "k").Info(context.Background(), "x", nil); err != nil {
		t.Fatal(err)
	}
	if calls != 2 {
		t.Fatalf("expected 2 calls, got %d", calls)
	}
}

func TestAsyncSender_deliversOnCloseEvenIfRequestWasCancelled(t *testing.T) {
	srv := newRecordingServer(t)
	sender := scrywatch.NewAsyncSender(scrywatch.NewClient(srv.URL, "k"))
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	for i := 0; i < 75; i++ {
		if err := sender.Send(ctx, []scrywatch.LogEvent{{Message: "m"}}); err != nil {
			t.Fatal(err)
		}
	}
	if err := sender.Close(context.Background()); err != nil {
		t.Fatal(err)
	}
	total := 0
	for _, b := range srv.batches {
		total += len(b)
	}
	if total != 75 {
		t.Fatalf("expected 75 events, got %d", total)
	}
	if err := sender.Send(ctx, []scrywatch.LogEvent{{}}); !errors.Is(err, scrywatch.ErrClosed) {
		t.Fatalf("expected ErrClosed, got %v", err)
	}
}

func TestAsyncSender_neverBlocksWhenServerHangs(t *testing.T) {
	release := make(chan struct{})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { <-release }))
	defer srv.Close()
	defer close(release)

	sender := scrywatch.NewAsyncSender(scrywatch.NewClient(srv.URL, "k"))
	start := time.Now()
	var err error
	for i := 0; i < 2000 && err == nil; i++ {
		err = sender.Send(context.Background(), []scrywatch.LogEvent{{}})
	}
	if !errors.Is(err, scrywatch.ErrQueueFull) {
		t.Fatalf("expected ErrQueueFull, got %v", err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 50*time.Millisecond)
	defer cancel()
	if err := sender.Close(ctx); !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("expected a deadline error, got %v", err)
	}
	if time.Since(start) > 2*time.Second {
		t.Fatal("sending or closing blocked on the server")
	}
}
