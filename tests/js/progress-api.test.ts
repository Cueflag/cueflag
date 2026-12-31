import { describe, expect, it, vi } from 'vitest';
import { beaconPayload, classifyFailure, parseReply, progressUrl, request, sendBeacon } from '../../src/lib/progress-api';
import type { ReportBody } from '../../src/lib/progress';

const reply = { version: 3, position: 12.3, duration: 600, watched: 45.6, completed: false, ranges: [[0, 45.6]] };
const body: ReportBody = { base: 3, position: 12.3, duration: 600, ranges: [[0, 5]], ended: false };
const json = (data: unknown, status = 200, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json', ...headers } });

describe('parseReply', () => {
  it('reads the route’s answer as deciseconds', () => {
    expect(parseReply(reply)).toEqual({ version: 3, position: 123, duration: 6000, watched: 456, completed: false, ranges: [[0, 456]] });
  });
  it.each([null, 'x', [], {}, { ...reply, version: 1.5 }, { ...reply, version: -1 }, { ...reply, version: '3' }, { ...reply, position: 'x' }, { ...reply, ranges: 'x' }])(
    'refuses %j', (raw) => { expect(parseReply(raw)).toBeNull(); },
  );
  it('skips malformed ranges and keeps the rest', () => {
    expect(parseReply({ ...reply, ranges: [[1, 2], [5, 4], 'x', [3, 6]] })?.ranges).toEqual([[10, 20], [30, 60]]);
  });
});

describe('classifyFailure', () => {
  it.each([[401, 'cueflag_login'], [403, 'rest_forbidden'], [410, 'cueflag_expired'], [503, 'cueflag_progress_off']])('%d %s stops writes for the page', (status, code) => {
    expect(classifyFailure(status, code, null).kind).toBe('stop');
  });
  it('watch history turned off is its own kind: nothing more is noted', () => {
    expect(classifyFailure(403, 'cueflag_history_off', null).kind).toBe('off');
  });
  it('a refused nonce is its own kind, for the one retry', () => {
    expect(classifyFailure(403, 'rest_cookie_invalid_nonce', null).kind).toBe('nonce');
    expect(classifyFailure(401, 'rest_cookie_invalid_nonce', null).kind).toBe('nonce');
  });
  it.each([400, 404])('%d drops the server part of the entry', (status) => {
    expect(classifyFailure(status, 'cueflag_bad_progress', null).kind).toBe('drop');
  });
  it('503 busy, 500 and anything else retry, after Retry-After when given (at most 300 s)', () => {
    expect(classifyFailure(503, 'cueflag_busy', '12')).toEqual({ kind: 'retry', status: 503, retryAfter: 12 });
    expect(classifyFailure(503, 'cueflag_busy', '99999')).toMatchObject({ kind: 'retry', retryAfter: 300 });
    expect(classifyFailure(503, 'cueflag_busy', null)).toMatchObject({ kind: 'retry', retryAfter: 5 });
    expect(classifyFailure(503, 'cueflag_busy', 'soon')).toMatchObject({ retryAfter: 5 });
    expect(classifyFailure(500, 'cueflag_progress_error', null)).toMatchObject({ kind: 'retry' });
    expect(classifyFailure(502, undefined, null)).toMatchObject({ kind: 'retry' });
    expect(classifyFailure(429, undefined, '3')).toMatchObject({ kind: 'retry', retryAfter: 3 });
  });
});

describe('request', () => {
  it('GETs with the nonce and the same-origin credentials, following no redirect', async () => {
    const fetcher = vi.fn(async () => json(reply));
    const out = await request('/wp-json/cueflag/v1/progress/REF', 'n0nce', null, { fetcher });
    expect(out).toEqual({ ok: true, reply: parseReply(reply) });
    const [url, init] = fetcher.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/wp-json/cueflag/v1/progress/REF');
    expect(init).toMatchObject({ method: 'GET', credentials: 'same-origin', redirect: 'error', keepalive: false });
    expect(init.headers).toEqual({ Accept: 'application/json', 'X-WP-Nonce': 'n0nce' });
    expect(init.body).toBeUndefined();
  });

  it('POSTs the report as JSON, with keepalive when asked', async () => {
    const fetcher = vi.fn(async () => json(reply));
    await request('/p/REF', 'n0nce', body, { fetcher, keepalive: true });
    const [, init] = fetcher.mock.calls[0] as unknown as [string, RequestInit];
    expect(init).toMatchObject({ method: 'POST', keepalive: true });
    expect(init.headers).toEqual({ Accept: 'application/json', 'X-WP-Nonce': 'n0nce', 'Content-Type': 'application/json' });
    expect(JSON.parse(init.body as string)).toEqual(body);
  });

  it('sends no nonce header without a nonce', async () => {
    const fetcher = vi.fn(async () => json(reply));
    await request('/p/REF', '', null, { fetcher });
    expect((fetcher.mock.calls[0] as unknown as [string, RequestInit])[1].headers).toEqual({ Accept: 'application/json' });
  });

  it('classifies a refusal by status and code', async () => {
    const out = await request('/p/REF', 'n', body, { fetcher: async () => json({ code: 'cueflag_busy' }, 503, { 'Retry-After': '7' }) });
    expect(out).toEqual({ ok: false, failure: { kind: 'retry', status: 503, retryAfter: 7 } });
    const login = await request('/p/REF', 'n', body, { fetcher: async () => json({ code: 'cueflag_login' }, 401) });
    expect(login).toMatchObject({ ok: false, failure: { kind: 'stop', status: 401, code: 'cueflag_login' } });
  });

  it('a network failure, an unreadable answer or a 2xx that isn’t a reply is a retry', async () => {
    for (const fetcher of [
      async () => { throw new TypeError('offline'); },
      async () => new Response('<html>', { status: 200 }),
      async () => json({ nope: true }),
    ]) {
      expect(await request('/p/REF', 'n', body, { fetcher })).toMatchObject({ ok: false, failure: { kind: 'retry' } });
    }
  });

  it('gives up on a request that never answers', async () => {
    vi.useFakeTimers();
    const fetcher = (_url: string, init: RequestInit) => new Promise<Response>((_res, rej) => init.signal?.addEventListener('abort', () => rej(new DOMException('x', 'AbortError'))));
    const pending = request('/p/REF', 'n', null, { fetcher: fetcher as unknown as typeof fetch, timeoutMs: 5000 });
    await vi.advanceTimersByTimeAsync(5001);
    expect(await pending).toMatchObject({ ok: false, failure: { kind: 'retry' } });
    vi.useRealTimers();
  });
});

describe('the beacon', () => {
  it('is form-encoded: _wpnonce and data (the JSON), nothing else, never FormData', () => {
    const payload = beaconPayload('n0nce', body);
    expect(payload).toBeInstanceOf(URLSearchParams);
    expect([...payload.keys()]).toEqual(['_wpnonce', 'data']);
    expect(payload.get('_wpnonce')).toBe('n0nce');
    expect(JSON.parse(payload.get('data') ?? '')).toEqual(body);
    expect(payload.toString()).toMatch(/^_wpnonce=n0nce&data=%7B/);
  });

  it('is sent to the endpoint and reference, and reports whether it was queued', () => {
    const beacon = vi.fn((_url: string, _data: BodyInit) => true);
    expect(sendBeacon('/p/REF', 'n0nce', body, beacon)).toBe(true);
    expect(beacon.mock.calls[0]![0]).toBe('/p/REF');
    expect(beacon.mock.calls[0]![1]).toBeInstanceOf(URLSearchParams);
    expect(sendBeacon('/p/REF', 'n', body, () => false)).toBe(false);
    expect(sendBeacon('/p/REF', 'n', body, () => { throw new Error('x'); })).toBe(false);
  });

  it('builds the URL from the endpoint and the reference', () => {
    expect(progressUrl('/wp-json/cueflag/v1/progress/', 'AbC-_9')).toBe('/wp-json/cueflag/v1/progress/AbC-_9');
  });
});
