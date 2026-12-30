# ScryWatch + OpenTelemetry (Go)

Use [`go.opentelemetry.io/otel`](https://opentelemetry.io/docs/languages/go/) for **traces** and `github.com/sniderwebdev/scrywatch-sdk/packages/go` for **logs**.

## Install

```bash
go get github.com/sniderwebdev/scrywatch-sdk/packages/go
go get go.opentelemetry.io/otel
go get go.opentelemetry.io/otel/exporters/otlp/otlptrace/otlptracehttp
```

## Usage

```go
import (
    "context"
    "go.opentelemetry.io/otel/trace"
    scrywatch "github.com/sniderwebdev/scrywatch-sdk/packages/go"
)

func handleRequest(ctx context.Context, client *scrywatch.Client) {
    // Extract correlation IDs from active OTel span
    span := trace.SpanFromContext(ctx)
    sc := span.SpanContext()

    _ = client.Send(ctx, []scrywatch.LogEvent{{
        Level:   "info",
        Type:    "api_call",
        Message: "request processed",
        TraceID: sc.TraceID().String(),
        SpanID:  sc.SpanID().String(),
        Metadata: map[string]any{"endpoint": "/users"},
    }})
}
```

## Architecture

```
Your Go app
  ├─ go.opentelemetry.io/otel → OTLP exporter → ScryWatch /api/traces/otlp  (traces)
  └─ github.com/sniderwebdev/scrywatch-sdk/packages/go              → ScryWatch /api/ingest        (logs)
```

> **Note:** OTLP log ingest is not yet supported. Use the ScryWatch client directly for logs.
