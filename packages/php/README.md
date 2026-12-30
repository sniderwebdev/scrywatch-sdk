# scrywatch/php

Lightweight PHP client for [ScryWatch](https://scrywatch.com) structured log ingest.

## Requirements

- PHP 8.1+
- `curl` extension (only if not providing a PSR-18 HTTP client)

## Installation

```bash
composer require scrywatch/php
```

To use your own HTTP client (Guzzle, Symfony HttpClient, etc.) also require a PSR-18-compatible package:

```bash
composer require guzzlehttp/guzzle
```

## Quickstart

```php
use ScryWatch\ScryWatchClient;

$client = new ScryWatchClient(
    endpoint:    'https://api.scrywatch.com',
    apiKey:      getenv('SCRYWATCH_API_KEY'),
    service:     'api',
    environment: 'production',
);

$client->info('User signed in', ['user_id' => 'u_123']);
$client->warn('Slow query', ['duration_ms' => 1450]);
$client->error('Payment failed', ['order_id' => 'ord_456', 'reason' => 'insufficient_funds']);
```

## With a PSR-18 HTTP client

```php
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use ScryWatch\ScryWatchClient;

$factory = new HttpFactory();
$client  = new ScryWatchClient(
    endpoint:       'https://api.scrywatch.com',
    apiKey:         getenv('SCRYWATCH_API_KEY'),
    httpClient:     new GuzzleClient(),
    requestFactory: $factory,
    streamFactory:  $factory,
);
```

## API

| Method | Description |
|--------|-------------|
| `info(message, metadata?)` | Send an info-level log |
| `warn(message, metadata?)` | Send a warn-level log |
| `error(message, metadata?)` | Send an error-level log |
| `debug(message, metadata?)` | Send a debug-level log |
| `log(level, type, message, metadata?, traceId?, spanId?)` | Send with explicit level and type, optionally linked to a trace |
| `flush()` | Send the queued events now |
| `send(events[])` | Send `LogEvent` objects or raw arrays immediately; throws on failure |
| `setUserId(id)` | Attach a user ID to all subsequent events |

### Valid event types

`crash` `session` `navigation` `api_call` `custom` `cron`

> **Note:** `cron` is accepted by the ScryWatch backend but not yet exposed in the JS or Flutter SDKs.

## Delivery

`info()`, `warn()`, `error()`, `debug()` and `log()` queue the event and return. They never throw: a failed delivery is written to the PHP error log and those events are dropped. The queue is sent when it holds 50 events, when you log and the oldest event has waited 5 seconds, and when the script ends.

In a long-running worker, call `$client->flush()` after each job so events don't wait for the next log call.

`send()` posts immediately and throws `ScryWatchException` if delivery fails.

## Retry behaviour

Retries up to `maxRetries` times (default 1) on network errors, 429 or 5xx responses, waiting 200 ms × attempt number.
Other 4xx responses are not retried. With the built-in curl client, each attempt takes at most 3 seconds.
