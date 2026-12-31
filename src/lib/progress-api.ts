/**
 * The progress route from the browser: GET and POST `<endpoint><ref>` (Progress\Routes), and the
 * beacon. One request per call, no retry of its own: the tracker decides what a failure means.
 */
import { rangesFromSeconds, toDs, type Range, type ReportBody } from './progress';

/** The route's answer, seconds turned into deciseconds. */
export interface ProgressReply {
  version: number;
  position: number;
  duration: number;
  watched: number;
  completed: boolean;
  ranges: Range[];
}

export type Failure =
  /** WordPress refused the nonce: on FluentCommunity it may be renewed, once. */
  | { kind: 'nonce'; status: number; code?: string }
  /** 401 (not logged in), 403, 410 (expired reference) or the table switched off: no more writes this page. */
  | { kind: 'stop'; status: number; code?: string }
  /** The member's watch history was turned off since the page loaded: nothing more may be sent or noted. */
  | { kind: 'off'; status: number; code?: string }
  /** 400 or 404: this entry can't be reported as it is. */
  | { kind: 'drop'; status: number; code?: string }
  /** 503 busy, 500, a network failure, an answer that isn't one: try again at the next trigger, not before `retryAfter` seconds. */
  | { kind: 'retry'; status: number; retryAfter: number };

export type Outcome = { ok: true; reply: ProgressReply } | { ok: false; failure: Failure };

const NONCE_CODE = 'rest_cookie_invalid_nonce';
const MAX_RETRY_AFTER_S = 300;
const DEFAULT_RETRY_AFTER_S = 5;

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

/** The route's answer, or null when it isn't one. */
export function parseReply(raw: unknown): ProgressReply | null {
  if (!isRecord(raw)) return null;
  const { version, position, duration, watched, completed, ranges } = raw;
  const p = toDs(position);
  const d = toDs(duration);
  const w = toDs(watched);
  if (typeof version !== 'number' || !Number.isInteger(version) || version < 0 || p === null || d === null || w === null || !Array.isArray(ranges)) return null;
  return { version, position: p, duration: d, watched: w, completed: completed === true, ranges: rangesFromSeconds(ranges) };
}

/** What a refusal means to the tracker. `retryAfter` is the Retry-After header's seconds, held to 1–300. */
export function classifyFailure(status: number, code: string | undefined, retryAfter: string | null): Failure {
  if (code === NONCE_CODE && (status === 401 || status === 403)) return { kind: 'nonce', status, code };
  if (code === 'cueflag_history_off') return { kind: 'off', status, code };
  if (status === 401 || status === 403 || status === 410 || code === 'cueflag_progress_off') return { kind: 'stop', status, code };
  if (status === 400 || status === 404) return { kind: 'drop', status, code };
  const seconds = Number(retryAfter);
  const wait = retryAfter !== null && retryAfter.trim() !== '' && Number.isFinite(seconds) && seconds > 0
    ? Math.min(MAX_RETRY_AFTER_S, Math.max(1, Math.ceil(seconds)))
    : DEFAULT_RETRY_AFTER_S;
  return { kind: 'retry', status, retryAfter: wait };
}

export const progressUrl = (endpoint: string, ref: string): string => endpoint + encodeURIComponent(ref);

export interface RequestOptions {
  fetcher?: typeof fetch;
  /** For a request sent as the page is leaving (pause, hidden, ended, disconnect). */
  keepalive?: boolean;
  timeoutMs?: number;
}

/** A GET (no body) or POST (a report). Never rejects: a failure is an Outcome. Redirects are never followed. */
export async function request(url: string, nonce: string, body: ReportBody | null, { fetcher = fetch, keepalive = false, timeoutMs = 20_000 }: RequestOptions = {}): Promise<Outcome> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), Math.min(2 ** 31 - 1, Math.max(1, timeoutMs)));
  const retry: Outcome = { ok: false, failure: { kind: 'retry', status: 0, retryAfter: 0 } };
  try {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (nonce) headers['X-WP-Nonce'] = nonce;
    if (body) headers['Content-Type'] = 'application/json';
    const response = await fetcher(url, {
      method: body ? 'POST' : 'GET',
      credentials: 'same-origin',
      redirect: 'error',
      keepalive,
      signal: controller.signal,
      headers,
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    if (response.ok) {
      const reply = parseReply(await response.json().catch(() => null));
      return reply ? { ok: true, reply } : retry;
    }
    const answer = await response.json().catch(() => null) as { code?: unknown } | null;
    return { ok: false, failure: classifyFailure(response.status, typeof answer?.code === 'string' ? answer.code : undefined, response.headers.get('Retry-After')) };
  } catch {
    return retry;
  } finally {
    clearTimeout(timer);
  }
}

/**
 * The beacon body: form-encoded `_wpnonce` and `data` (the JSON). FormData would be multipart and
 * text/plain isn't read: the route takes exactly this, and WordPress reads `_wpnonce` from it.
 */
export const beaconPayload = (nonce: string, body: ReportBody): URLSearchParams => new URLSearchParams({ _wpnonce: nonce, data: JSON.stringify(body) });

/** navigator.sendBeacon with that body. False when it wasn't queued, or there is no beacon. */
export function sendBeacon(url: string, nonce: string, body: ReportBody, beacon: (url: string, data: BodyInit) => boolean = (u, d) => navigator.sendBeacon(u, d)): boolean {
  try { return beacon(url, beaconPayload(nonce, body)); } catch { return false; }
}
