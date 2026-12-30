# github.com/sniderwebdev/scrywatch-sdk/packages/go/scrywatchhttp

`net/http` middleware for [ScryWatch](https://scrywatch.com) that logs each incoming request as an `api_call` event.

## Requirements

- Go 1.21+

## Installation

```bash
go get github.com/sniderwebdev/scrywatch-sdk/packages/go
```

The middleware is a package inside the client module, so there is nothing else to install.

## Usage

```go
import (
    scrywatch    "github.com/sniderwebdev/scrywatch-sdk/packages/go"
    scrywatchhttp "github.com/sniderwebdev/scrywatch-sdk/packages/go/scrywatchhttp"
)

client := scrywatch.NewClient(
    "https://api.scrywatch.com",
    os.Getenv("SCRYWATCH_API_KEY"),
    scrywatch.WithService("api"),
)

mux := http.NewServeMux()
mux.HandleFunc("/", yourHandler)

http.ListenAndServe(":8080", scrywatchhttp.Middleware(client)(mux))
```

## Level mapping

| HTTP status range | ScryWatch level |
|-------------------|----------------|
| < 400             | `info`         |
| 400–499           | `warn`         |
| ≥ 500             | `error`        |

## Metadata logged per request

| Key | Type | Description |
|-----|------|-------------|
| `method` | string | HTTP method (GET, POST, …) |
| `path` | string | Request path |
| `status_code` | int | HTTP response status code |
| `duration_ms` | int64 | Request duration in milliseconds |

## Custom logger

`Middleware` accepts any type satisfying `LogSender`:

```go
type LogSender interface {
    Send(ctx context.Context, events []scrywatch.LogEvent) error
}
```

`*scrywatch.Client` and `*scrywatch.AsyncSender` both satisfy it.

## Delivery and shutdown

Requests never wait for ScryWatch. Given a `*scrywatch.Client`, the middleware queues events and sends them in the background. If ScryWatch is unreachable and 1,000 events are already queued, new ones are dropped.

To send what is still queued when your server stops, create the sender yourself:

```go
sender := scrywatch.NewAsyncSender(client)
srv := &http.Server{Addr: ":8080", Handler: scrywatchhttp.Middleware(sender)(mux)}
// ... after srv.Shutdown(ctx):
sender.Close(ctx)
```

Streaming (`http.Flusher`) and WebSocket upgrades (`http.Hijacker`) work through the middleware. A handler that panics is logged as a 500 and the panic continues.
