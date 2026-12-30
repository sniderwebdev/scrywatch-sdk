// Package scrywatchhttp provides a net/http middleware that logs request
// details to ScryWatch via a LogSender (satisfied by *scrywatch.Client).
package scrywatchhttp

import (
	"bufio"
	"context"
	"fmt"
	"net"
	"net/http"
	"time"

	scrywatch "github.com/sniderwebdev/scrywatch-sdk/packages/go"
)

// LogSender is satisfied by *scrywatch.Client and *scrywatch.AsyncSender.
// Defined over scrywatch.LogEvent so the interface is compatible without adapters.
type LogSender interface {
	Send(ctx context.Context, events []scrywatch.LogEvent) error
}

// Middleware returns an http.Handler middleware that logs each incoming
// request to ScryWatch as an api_call event.
//
// Level mapping: >=500 -> error, >=400 -> warn, else info.
//
// Usage:
//
//	mux := http.NewServeMux()
//	client := scrywatch.NewClient(endpoint, apiKey)
//	http.ListenAndServe(":8080", scrywatchhttp.Middleware(client)(mux))
//
// A *scrywatch.Client is wrapped in a scrywatch.AsyncSender, so requests never
// wait for ScryWatch. To deliver the last events on shutdown, create the
// AsyncSender yourself, pass it here, and Close it after the server stops.
// Any other LogSender is called before the handler returns.
func Middleware(logger LogSender) func(http.Handler) http.Handler {
	if client, ok := logger.(*scrywatch.Client); ok {
		logger = scrywatch.NewAsyncSender(client)
	}
	return func(next http.Handler) http.Handler {
		return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			start := time.Now()
			rw := &responseWriter{ResponseWriter: w, statusCode: http.StatusOK}

			record := func(status int) {
				_ = logger.Send(r.Context(), []scrywatch.LogEvent{{
					Level:     levelFromStatus(status),
					Type:      "api_call",
					Message:   fmt.Sprintf("%s %s %d", r.Method, r.URL.Path, status),
					Timestamp: time.Now().UnixMilli(),
					Metadata: map[string]any{
						"method":      r.Method,
						"path":        r.URL.Path,
						"status_code": status,
						"duration_ms": time.Since(start).Milliseconds(),
					},
				}})
			}

			defer func() {
				if p := recover(); p != nil {
					record(http.StatusInternalServerError)
					panic(p) // net/http, or a recovery middleware, still has to see it
				}
				record(rw.statusCode)
			}()

			next.ServeHTTP(rw, r)
		})
	}
}

func levelFromStatus(status int) string {
	switch {
	case status >= 500:
		return "error"
	case status >= 400:
		return "warn"
	default:
		return "info"
	}
}

// responseWriter wraps http.ResponseWriter to capture the written status code.
type responseWriter struct {
	http.ResponseWriter
	statusCode  int
	wroteHeader bool
}

func (rw *responseWriter) WriteHeader(code int) {
	// 1xx responses are informational: the real status is still to come.
	if !rw.wroteHeader && (code >= 200 || code == http.StatusSwitchingProtocols) {
		rw.statusCode = code
		rw.wroteHeader = true
	}
	rw.ResponseWriter.WriteHeader(code)
}

func (rw *responseWriter) Write(b []byte) (int, error) {
	rw.wroteHeader = true
	return rw.ResponseWriter.Write(b)
}

// Unwrap lets http.ResponseController reach the original writer.
func (rw *responseWriter) Unwrap() http.ResponseWriter { return rw.ResponseWriter }

// Flush supports streaming responses such as server-sent events.
func (rw *responseWriter) Flush() {
	rw.wroteHeader = true
	_ = http.NewResponseController(rw.ResponseWriter).Flush()
}

// Hijack supports WebSocket upgrades.
func (rw *responseWriter) Hijack() (net.Conn, *bufio.ReadWriter, error) {
	return http.NewResponseController(rw.ResponseWriter).Hijack()
}
