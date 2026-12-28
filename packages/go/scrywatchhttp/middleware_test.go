package scrywatchhttp_test

import (
	"context"
	"net/http"
	"net/http/httptest"
	"sync"
	"testing"
	"time"

	scrywatch "github.com/sniderwebdev/scrywatch-sdk/packages/go"
	scrywatchhttp "github.com/sniderwebdev/scrywatch-sdk/packages/go/scrywatchhttp"
)

// mockLogger captures events sent to it.
type mockLogger struct {
	mu     sync.Mutex
	events []scrywatch.LogEvent
}

func (m *mockLogger) Send(_ context.Context, events []scrywatch.LogEvent) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.events = append(m.events, events...)
	return nil
}

func TestMiddleware_logsRequest(t *testing.T) {
	logger := &mockLogger{}

	handler := scrywatchhttp.Middleware(logger)(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(200)
	}))

	req := httptest.NewRequest(http.MethodGet, "/api/users", nil)
	rr := httptest.NewRecorder()
	handler.ServeHTTP(rr, req)

	if len(logger.events) != 1 {
		t.Fatalf("expected 1 event, got %d", len(logger.events))
	}

	e := logger.events[0]
	if e.Type != "api_call" {
		t.Errorf("expected type=api_call, got %s", e.Type)
	}
	if e.Level != "info" {
		t.Errorf("expected level=info for 200, got %s", e.Level)
	}
	if e.Metadata["method"] != "GET" {
		t.Errorf("expected method=GET, got %v", e.Metadata["method"])
	}
	if e.Metadata["path"] != "/api/users" {
		t.Errorf("expected path=/api/users, got %v", e.Metadata["path"])
	}
	if e.Metadata["status_code"] != 200 {
		t.Errorf("expected status_code=200, got %v", e.Metadata["status_code"])
	}
}

func TestMiddleware_levelFromStatus(t *testing.T) {
	cases := []struct {
		status int
		level  string
	}{
		{200, "info"},
		{201, "info"},
		{301, "info"},
		{400, "warn"},
		{404, "warn"},
		{500, "error"},
		{503, "error"},
	}

	for _, tc := range cases {
		logger := &mockLogger{}
		handler := scrywatchhttp.Middleware(logger)(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			w.WriteHeader(tc.status)
		}))
		req := httptest.NewRequest(http.MethodGet, "/", nil)
		rr := httptest.NewRecorder()
		handler.ServeHTTP(rr, req)

		if got := logger.events[0].Level; got != tc.level {
			t.Errorf("status %d: expected level=%s, got %s", tc.status, tc.level, got)
		}
	}
}

func TestMiddleware_keepsStreamingAndHijacking(t *testing.T) {
	logger := &mockLogger{}
	srv := httptest.NewServer(scrywatchhttp.Middleware(logger)(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/stream" {
			w.(http.Flusher).Flush()
			return
		}
		conn, _, err := w.(http.Hijacker).Hijack()
		if err != nil {
			t.Errorf("hijack: %v", err)
			return
		}
		_, _ = conn.Write([]byte("HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n"))
		conn.Close()
	})))
	defer srv.Close()

	for path, want := range map[string]int{"/stream": 200, "/hijack": 204} {
		resp, err := http.Get(srv.URL + path)
		if err != nil {
			t.Fatal(err)
		}
		resp.Body.Close()
		if resp.StatusCode != want {
			t.Errorf("%s: got %d", path, resp.StatusCode)
		}
	}
}

func TestMiddleware_logsPanicsAndPassesThemOn(t *testing.T) {
	logger := &mockLogger{}
	handler := scrywatchhttp.Middleware(logger)(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { panic("boom") }))
	defer func() {
		if recover() != "boom" {
			t.Error("the panic was swallowed")
		}
		if len(logger.events) != 1 || logger.events[0].Level != "error" {
			t.Errorf("expected one error event, got %v", logger.events)
		}
	}()
	handler.ServeHTTP(httptest.NewRecorder(), httptest.NewRequest(http.MethodGet, "/", nil))
}

func TestMiddleware_doesNotWaitForScryWatch(t *testing.T) {
	release := make(chan struct{})
	slow := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { <-release }))
	defer slow.Close()
	defer close(release)

	handler := scrywatchhttp.Middleware(scrywatch.NewClient(slow.URL, "k"))(http.NotFoundHandler())
	start := time.Now()
	handler.ServeHTTP(httptest.NewRecorder(), httptest.NewRequest(http.MethodGet, "/", nil))
	if time.Since(start) > time.Second {
		t.Error("the request waited for ScryWatch")
	}
}
