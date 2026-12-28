import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { EventBuffer } from '../src/buffer';
import type { LogEvent } from '../src/types';

function makeEvent(): LogEvent {
  return { timestamp: Date.now(), level: 'info', type: 'custom', message: 'hi' };
}

describe('EventBuffer', () => {
  let fetchMock: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    fetchMock = vi.fn().mockResolvedValue({ ok: true });
    (globalThis as { fetch?: typeof fetch }).fetch = fetchMock as unknown as typeof fetch;
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('includes device_id as a top-level field on the ingest payload (not per-event)', async () => {
    const buffer = new EventBuffer('https://api.example.com', 'key123', 50, 999999, 3, 'device-abc');
    buffer.add(makeEvent());
    await buffer.flush();
    buffer.dispose();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0];
    expect(url).toBe('https://api.example.com/api/ingest');

    const body = JSON.parse(init.body);
    expect(body.device_id).toBe('device-abc');
    expect(body.events).toHaveLength(1);
    expect(body.events[0].device_id).toBeUndefined();
  });

  it('identify() posts to /api/identify with the Bearer auth header and { user_id, traits } body', async () => {
    const buffer = new EventBuffer('https://api.example.com', 'key123', 50, 999999, 3, 'device-abc');
    await buffer.identify('user-1', { email: 'a@b.com' });
    buffer.dispose();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0];
    expect(url).toBe('https://api.example.com/api/identify');
    expect(init.method).toBe('POST');
    expect(init.headers.Authorization).toBe('Bearer key123');
    expect(init.headers['Content-Type']).toBe('application/json');
    expect(JSON.parse(init.body)).toEqual({ user_id: 'user-1', traits: { email: 'a@b.com' } });
  });

  it('identify() swallows network errors instead of throwing/rejecting', async () => {
    fetchMock.mockRejectedValue(new Error('network down'));
    const buffer = new EventBuffer('https://api.example.com', 'key123', 50, 999999, 3, 'device-abc');

    await expect(buffer.identify('user-1')).resolves.toBeUndefined();
    buffer.dispose();
  });

  const many = (n: number) => Array.from({ length: n }, (_, i) => ({ ...makeEvent(), message: String(i) }));
  const sent = () => fetchMock.mock.calls.map(([, init]) => JSON.parse(init.body).events.map((e: LogEvent) => e.message));

  it('never puts more than 50 events in a request', async () => {
    const buffer = new EventBuffer('https://api.example.com/', 'k', 1000, 999999, 0, 'd');
    many(120).forEach((e) => buffer.add(e));
    await buffer.dispose();
    expect(sent().map((b) => b.length)).toEqual([50, 50, 20]);
    expect(fetchMock.mock.calls[0][0]).toBe('https://api.example.com/api/ingest');
  });

  it('does not retry a rejected request', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    fetchMock.mockResolvedValue({ ok: false, status: 401 });
    const buffer = new EventBuffer('https://api.example.com', 'k', 50, 999999, 3, 'd');
    buffer.add(makeEvent());
    await buffer.dispose();
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('waits between retries', async () => {
    vi.useFakeTimers();
    try {
      fetchMock.mockResolvedValueOnce({ ok: false, status: 503 }).mockResolvedValueOnce({ ok: false, status: 429 });
      const buffer = new EventBuffer('https://api.example.com', 'k', 50, 999999, 3, 'd');
      buffer.add(makeEvent());
      const done = buffer.dispose();
      await vi.advanceTimersByTimeAsync(100);
      expect(fetchMock).toHaveBeenCalledTimes(1);
      await vi.advanceTimersByTimeAsync(5000);
      await done;
      expect(fetchMock).toHaveBeenCalledTimes(3);
    } finally {
      vi.useRealTimers();
    }
  });

  it('keeps events, in order, for the next flush when the server is unreachable', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    fetchMock.mockRejectedValueOnce(new Error('offline'));
    const buffer = new EventBuffer('https://api.example.com', 'k', 50, 999999, 0, 'd');
    many(2).forEach((e) => buffer.add(e));
    await buffer.flush();
    buffer.add({ ...makeEvent(), message: 'later' });
    await buffer.dispose();
    expect(sent()[1]).toEqual(['0', '1', 'later']);
  });

  it('uses keepalive when the page is hidden and keeps what fails', async () => {
    fetchMock.mockRejectedValueOnce(new Error('offline'));
    const buffer = new EventBuffer('https://api.example.com', 'k', 50, 999999, 0, 'd');
    buffer.add(makeEvent());
    await buffer.flushOnHide();
    expect(fetchMock.mock.calls[0][1].keepalive).toBe(true);
    await buffer.dispose();
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('sends an event whose metadata cannot be serialized', async () => {
    const circular: Record<string, unknown> = {};
    circular.self = circular;
    const buffer = new EventBuffer('https://api.example.com', 'k', 50, 999999, 0, 'd');
    buffer.add({ ...makeEvent(), message: 'bad', metadata: circular });
    buffer.add({ ...makeEvent(), message: 'good', metadata: { a: 1 } });
    await buffer.dispose();
    const events = JSON.parse(fetchMock.mock.calls[0][1].body).events;
    expect(events.map((e: LogEvent) => e.message)).toEqual(['bad', 'good']);
    expect(events[1].metadata).toEqual({ a: 1 });
  });
});
