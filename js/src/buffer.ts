import type { LogEvent } from './types.js';

/** The ingest API rejects requests with more events than this. */
const MAX_BATCH = 50;
/** Oldest events are dropped beyond this, so an outage can't exhaust the app's memory. */
const MAX_BUFFERED = 1000;
/** Browsers refuse keepalive requests whose bodies total more than 64 KB. */
const MAX_KEEPALIVE_BYTES = 60_000;
const RETRY_BASE_MS = 500;

type SendResult = 'sent' | 'retry' | 'rejected';

function serialize(events: LogEvent[], deviceId: string): string {
  try {
    return JSON.stringify({ events, device_id: deviceId });
  } catch {
    // Circular or BigInt metadata: keep the event, lose only the metadata that can't be sent.
    const safe = events.map((event) => {
      try {
        JSON.stringify(event);
        return event;
      } catch {
        return { ...event, metadata: { scrywatch_error: 'metadata could not be serialized' } };
      }
    });
    return JSON.stringify({ events: safe, device_id: deviceId });
  }
}

export class EventBuffer {
  private buffer: LogEvent[] = [];
  private timer: ReturnType<typeof setInterval> | null = null;
  private flushing: Promise<void> | null = null;
  private endpoint: string;

  constructor(
    endpoint: string,
    private apiKey: string,
    private bufferSize: number,
    private flushInterval: number,
    private maxRetries: number,
    private deviceId: string,
  ) {
    this.endpoint = endpoint.replace(/\/+$/, '');
    this.startTimer();
  }

  add(event: LogEvent): void {
    this.buffer.push(event);
    this.trim();
    if (this.buffer.length >= this.bufferSize) void this.flush();
  }

  /** Sends everything buffered. Never rejects. A call during a flush waits for that flush. */
  flush(): Promise<void> {
    this.flushing ??= this.drain().finally(() => { this.flushing = null; });
    return this.flushing;
  }

  /**
   * Sends what is buffered while the page is being hidden or closed. The requests outlive the
   * page, but there is no time to retry, so anything that fails goes back in the buffer in
   * case the page comes back.
   */
  async flushOnHide(): Promise<void> {
    const events = this.buffer.splice(0);
    const batches: LogEvent[][] = [];
    while (events.length > 0) batches.push(events.splice(0, MAX_BATCH));
    const results = await Promise.all(batches.map((batch) => this.post(batch, true)));
    const failed = batches.filter((_, i) => results[i] === 'retry').flat();
    this.buffer.unshift(...failed);
    this.trim();
  }

  private async drain(): Promise<void> {
    while (this.buffer.length > 0) {
      const batch = this.buffer.splice(0, MAX_BATCH);
      const result = await this.sendWithRetry(batch);
      if (result === 'retry') {
        // The server is unreachable: keep the events for the next flush.
        this.buffer.unshift(...batch);
        this.trim();
        console.warn('[ScryWatch] Could not send events, will try again later');
        return;
      }
      if (result === 'rejected') console.warn('[ScryWatch] The server rejected a batch of events');
    }
  }

  private async sendWithRetry(batch: LogEvent[]): Promise<SendResult> {
    for (let attempt = 0; ; attempt++) {
      const result = await this.post(batch, false);
      if (result !== 'retry' || attempt >= this.maxRetries) return result;
      await new Promise((resolve) => setTimeout(resolve, RETRY_BASE_MS * 2 ** attempt * (0.5 + Math.random() / 2)));
    }
  }

  private async post(batch: LogEvent[], pageHiding: boolean): Promise<SendResult> {
    try {
      const body = serialize(batch, this.deviceId);
      const res = await fetch(`${this.endpoint}/api/ingest`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${this.apiKey}`,
        },
        body,
        ...(pageHiding && new TextEncoder().encode(body).length <= MAX_KEEPALIVE_BYTES ? { keepalive: true } : {}),
      });
      if (res.ok) return 'sent';
      // A bad key or payload fails the same way every time, so only retry what can recover.
      return res.status >= 500 || res.status === 429 || res.status === 408 ? 'retry' : 'rejected';
    } catch {
      return 'retry';
    }
  }

  private trim(): void {
    if (this.buffer.length > MAX_BUFFERED) this.buffer.splice(0, this.buffer.length - MAX_BUFFERED);
  }

  /**
   * Upserts the user's identity + traits server-side. Fire-and-forget from
   * the caller's perspective: network/HTTP failures are swallowed so a bad
   * connection never surfaces an error to the host app.
   */
  async identify(userId: string, traits?: Record<string, unknown>): Promise<void> {
    try {
      const res = await fetch(`${this.endpoint}/api/identify`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${this.apiKey}`,
        },
        body: JSON.stringify({ user_id: userId, traits }),
      });
      if (!res.ok) console.warn(`[ScryWatch] Failed to identify user: HTTP ${res.status}`);
    } catch {
      console.warn('[ScryWatch] Failed to identify user: network error');
    }
  }

  private startTimer(): void {
    this.timer = setInterval(() => void this.flush(), this.flushInterval);
    // In Node, don't keep a finished process alive just to flush logs.
    (this.timer as { unref?: () => void }).unref?.();
  }

  dispose(): Promise<void> {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
    return this.flush();
  }
}
