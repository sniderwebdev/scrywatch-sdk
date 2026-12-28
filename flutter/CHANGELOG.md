# Changelog

## 1.1.1

### Fixed

- Works on Flutter web, where the previous version failed because it used `dart:io`. The device type there is `web`.
- Flushes send at most 50 events per request, which is the most the API accepts. Events that built up while offline used to be rejected together and lost.
- Events are kept while the device is offline (up to 1000) and sent in order when it reconnects.
- Requests the server rejects are not retried, and sends time out after 10 seconds.
- Metadata that can't be converted to JSON no longer blocks other events.

## 1.1.0

### Added

- Anonymous `device_id`: a persistent random UUID generated on first use, stored via `shared_preferences` under `scrywatch_device_id` (falls back to an in-memory id if `shared_preferences` is unavailable — never throws). Sent as a top-level `device_id` field on every `/api/ingest` request body, alongside `events`.
- `getDeviceId()` — `Future<String>` that resolves to the current device id once loaded/generated.
- `identify(String userId, {Map<String, dynamic>? traits})` — tags subsequent events with `userId` (same mechanism as `setUserId`) and upserts `{ user_id, traits }` to `POST {endpoint}/api/identify` with the `Authorization: Bearer <apiKey>` header. Never throws — network/HTTP failures are caught internally.
- `LogClient` now accepts an optional `httpClient` (`http.Client`) constructor parameter for dependency injection in tests.

## 1.0.0

Initial release.

- `LogClient` — buffered log ingestion to ScryWatch (`POST /api/ingest`) with an automatic periodic flush.
- Session tracking via `startSession()` / `endSession()`.
- Log levels (`error`, `warn`, `info`, `debug`) and event types, with optional structured `metadata`.
- Manual `flush()` and `dispose()` for controlled shutdown.
