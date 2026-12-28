import type { LogMonitorConfig, LogLevel, LogType, LogEvent } from './types.js';
import { EventBuffer } from './buffer.js';
import { detectDeviceType, generateUuid, getOrCreateDeviceId } from './device.js';

export type { LogMonitorConfig, LogLevel, LogType, LogEvent };

export class LogMonitor {
  private buffer: EventBuffer;
  private sessionId: string | null = null;
  private userId: string | null = null;
  private service: string | undefined;
  private environment: string | undefined;
  private deviceType: string;
  private deviceId: string;

  constructor(config: LogMonitorConfig) {
    this.service = config.service;
    this.environment = config.environment;
    this.deviceType = detectDeviceType();
    this.deviceId = getOrCreateDeviceId();

    this.buffer = new EventBuffer(
      config.endpoint,
      config.apiKey,
      config.bufferSize ?? 50,
      config.flushInterval ?? 10000,
      config.maxRetries ?? 3,
      this.deviceId,
    );

    // Send what is left when the page is hidden or closed (browser)
    if (typeof document !== 'undefined') {
      document.addEventListener('visibilitychange', this.onVisibilityChange);
      window.addEventListener('pagehide', this.onPageHide);
    }
  }

  private onPageHide = (): void => { void this.buffer.flushOnHide(); };
  private onVisibilityChange = (): void => {
    if (document.visibilityState === 'hidden') this.onPageHide();
  };

  startSession(): void { this.sessionId = generateUuid(); }
  endSession(): void { void this.buffer.flush(); this.sessionId = null; }
  setUserId(userId: string): void { this.userId = userId; }

  /** The persisted anonymous device id sent with every ingest request. */
  getDeviceId(): string { return this.deviceId; }

  /**
   * Identifies the current user: tags subsequent events with `userId` and
   * upserts `traits` (e.g. email/name) server-side via `/api/identify`.
   * Fire-and-forget — network/HTTP failures are swallowed and never thrown
   * to the caller.
   */
  identify(userId: string, traits?: Record<string, unknown>): void {
    this.userId = userId;
    void this.buffer.identify(userId, traits);
  }

  private log(level: LogLevel, type: LogType, message: string, metadata?: Record<string, unknown>): void {
    const event: LogEvent = {
      timestamp: Date.now(),
      level,
      type,
      message,
      session_id: this.sessionId ?? undefined,
      user_id: this.userId ?? undefined,
      service: this.service,
      environment: this.environment,
      device_type: this.deviceType,
      metadata,
    };
    this.buffer.add(event);
  }

  info(message: string, metadata?: Record<string, unknown>): void { this.log('info', 'custom', message, metadata); }
  warn(message: string, metadata?: Record<string, unknown>): void { this.log('warn', 'custom', message, metadata); }
  error(message: string, metadata?: Record<string, unknown>): void { this.log('error', 'custom', message, metadata); }
  debug(message: string, metadata?: Record<string, unknown>): void { this.log('debug', 'custom', message, metadata); }

  logNavigation(route: string): void { this.log('info', 'navigation', `Navigated to ${route}`); }

  logApiCall(method: string, url: string, status: number, durationMs: number): void {
    const level: LogLevel = status >= 500 ? 'error' : status >= 400 ? 'warn' : 'info';
    this.log(level, 'api_call', `${method} ${url} returned ${status} (${durationMs}ms)`, { method, url, status, duration_ms: durationMs });
  }

  logError(error: Error, metadata?: Record<string, unknown>): void {
    this.log('error', 'crash', error.message, { ...metadata, stack: error.stack, name: error.name });
  }

  async flush(): Promise<void> { await this.buffer.flush(); }

  /** Stops the timer and page listeners. Resolves once the remaining events have been sent. */
  dispose(): Promise<void> {
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', this.onVisibilityChange);
      window.removeEventListener('pagehide', this.onPageHide);
    }
    return this.buffer.dispose();
  }
}
