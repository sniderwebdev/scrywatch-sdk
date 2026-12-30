# Changelog

## 1.1.1

### Fixed

- The package loads in Node.js. The previous build used import paths that Node can't resolve.
- Flushes send at most 50 events per request, which is the most the API accepts.
- Failed sends wait between retries. Events are kept for the next flush (up to 1000) while the server is unreachable, and requests the server rejects are not retried.
- Events are sent with `keepalive` when a page is hidden, so they survive the page closing.
- The flush timer no longer keeps a Node.js process running.
- Metadata that can't be serialized no longer loses the whole batch.
- `dispose()` removes its page listeners and returns a promise.

## 1.1.0

### Added

- Anonymous `device_id`: a persistent random UUID generated on first use, stored in `localStorage['scrywatch_device_id']` (falls back to an in-memory id when `localStorage` is unavailable/blocked, e.g. SSR or privacy mode — never throws). Sent as a top-level `device_id` field on every `/api/ingest` request body, alongside `events`.
- `getDeviceId()` — returns the current session's device id.
- `identify(userId, traits?)` — tags subsequent events with `userId` (same mechanism as `setUserId`) and upserts `{ user_id, traits }` to `POST {endpoint}/api/identify` with the `Authorization: Bearer <apiKey>` header. Fire-and-forget: network/HTTP failures are caught and logged via `console.warn`, never thrown to the caller.

## 1.0.0

Initial release.
