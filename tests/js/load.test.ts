import { afterEach, describe, expect, it, vi } from 'vitest';
import { classify, getJson, LoadError } from '../../src/lib/load';

afterEach(() => vi.useRealTimers());

describe('classify', () => {
  it.each([
    [401, 'cueflag_login', 'login'], [410, 'cueflag_stale', 'reload'], [403, 'rest_cookie_invalid_nonce', 'reload'],
    [410, 'cueflag_bad_ref', 'reload'], [410, 'cueflag_expired', 'reload'], [404, 'cueflag_no_transcript', 'unavailable'],
    [400, 'cueflag_bad_request', 'unavailable'], [429, undefined, 'busy'],
    [403, 'cueflag_wrong_user', 'reload'], [403, 'cueflag_denied', 'denied'], [404, 'cueflag_no_cues', 'unavailable'],
    [503, 'cueflag_busy', 'busy'], [500, undefined, 'network'], [0, undefined, 'network'],
  ])('%s %s → %s', (status, code, kind) => expect(classify(status, code)).toBe(kind));
});

describe('getJson', () => {
  const ok = (body: unknown) => new Response(JSON.stringify(body), { status: 200 });
  const busy = (retryAfter?: string) => new Response('{"code":"cueflag_busy"}', { status: 503, headers: retryAfter === undefined ? {} : { 'Retry-After': retryAfter } });

  it('sends the nonce only when there is one, and same-origin credentials, never following a redirect', async () => {
    const fetcher = vi.fn().mockImplementation(async () => ok({ a: 1 })); // a Response body reads once
    await getJson('/x', 'n0nce', { fetcher });
    await getJson('/y', '', { fetcher });
    expect(fetcher.mock.calls[0][1]).toMatchObject({ credentials: 'same-origin', redirect: 'error', headers: { 'X-WP-Nonce': 'n0nce' } });
    expect(fetcher.mock.calls[1][1].headers).toEqual({ Accept: 'application/json' });
    expect(fetcher.mock.calls[0][1].signal).toBeInstanceOf(AbortSignal);
  });

  it('retries a busy answer once, after Retry-After', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockResolvedValueOnce(busy('2')).mockResolvedValueOnce(ok({ done: true }));
    const p = getJson('/x', '', { fetcher });
    await vi.advanceTimersByTimeAsync(2000);
    await expect(p).resolves.toEqual({ done: true });
  });

  it('retries a 429 too', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockResolvedValueOnce(new Response('{}', { status: 429, headers: { 'Retry-After': '1' } })).mockResolvedValueOnce(ok(1));
    const p = getJson('/x', '', { fetcher });
    await vi.advanceTimersByTimeAsync(1000);
    await expect(p).resolves.toBe(1);
  });

  it('gives up with busy after a second busy answer: two calls', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockImplementation(async () => busy('1'));
    const p = getJson('/x', '', { fetcher });
    const assertion = expect(p).rejects.toMatchObject({ kind: 'busy' });
    await vi.advanceTimersByTimeAsync(1000);
    await assertion;
    expect(fetcher).toHaveBeenCalledTimes(2);
  });

  it('caps Retry-After at 10 s', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockResolvedValueOnce(busy('999')).mockResolvedValueOnce(ok(1));
    const p = getJson('/x', '', { fetcher, timeoutMs: 60_000 });
    await vi.advanceTimersByTimeAsync(9_999);
    expect(fetcher).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(1);
    await expect(p).resolves.toBe(1);
  });

  it('waits 5 s when Retry-After is not a number', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockResolvedValueOnce(busy('soon')).mockResolvedValueOnce(ok(1));
    const p = getJson('/x', '', { fetcher });
    await vi.advanceTimersByTimeAsync(4_999);
    expect(fetcher).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(1);
    await expect(p).resolves.toBe(1);
  });

  it('throws a classified error', async () => {
    const fetcher = vi.fn().mockImplementation(async () => new Response('{"code":"cueflag_login"}', { status: 401 }));
    await expect(getJson('/x', '', { fetcher })).rejects.toMatchObject({ kind: 'login' });
    await expect(getJson('/x', '', { fetcher: vi.fn().mockRejectedValue(new TypeError('offline')) })).rejects.toBeInstanceOf(LoadError);
  });

  it('keeps the REST error code with the failure, when there is one', async () => {
    const nonce = vi.fn().mockImplementation(async () => new Response('{"code":"rest_cookie_invalid_nonce"}', { status: 403 }));
    await expect(getJson('/x', 'n', { fetcher: nonce })).rejects.toMatchObject({ kind: 'reload', code: 'rest_cookie_invalid_nonce' });
    const bare = vi.fn().mockImplementation(async () => new Response('nope', { status: 500 }));
    await expect(getJson('/x', '', { fetcher: bare })).rejects.toMatchObject({ kind: 'network', code: undefined });
  });

  it('treats an unreadable success body as a network failure', async () => {
    await expect(getJson('/x', '', { fetcher: vi.fn().mockResolvedValue(new Response('<html>', { status: 200 })) })).rejects.toMatchObject({ kind: 'network' });
  });

  it.each(['null', '"text"', '5', '[]', '<html>'])('an error body of %s still classifies by status', async (body) => {
    await expect(getJson('/x', '', { fetcher: vi.fn().mockResolvedValue(new Response(body, { status: 500 })) })).rejects.toMatchObject({ kind: 'network' });
    await expect(getJson('/x', '', { fetcher: vi.fn().mockResolvedValue(new Response(body, { status: 404 })) })).rejects.toMatchObject({ kind: 'unavailable' });
  });

  it('times out as a network failure and aborts the request', async () => {
    vi.useFakeTimers();
    let signal: AbortSignal | undefined;
    const fetcher = vi.fn().mockImplementation((_u: string, init: RequestInit) => new Promise((_r, reject) => {
      signal = init.signal as AbortSignal;
      signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    const p = getJson('/x', '', { fetcher, timeoutMs: 1000 });
    const assertion = expect(p).rejects.toMatchObject({ kind: 'network' });
    await vi.advanceTimersByTimeAsync(1000);
    await assertion;
    expect(signal?.aborted).toBe(true);
  });

  it('is aborted, without fetching, when the caller aborted already', async () => {
    const fetcher = vi.fn();
    const controller = new AbortController();
    controller.abort();
    await expect(getJson('/x', '', { fetcher, signal: controller.signal })).rejects.toMatchObject({ kind: 'aborted' });
    expect(fetcher).not.toHaveBeenCalled();
  });

  it('is aborted when the caller aborts mid-request', async () => {
    const controller = new AbortController();
    const fetcher = vi.fn().mockImplementation((_u: string, init: RequestInit) => new Promise((_r, reject) => {
      (init.signal as AbortSignal).addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    const p = getJson('/x', '', { fetcher, signal: controller.signal });
    controller.abort();
    await expect(p).rejects.toMatchObject({ kind: 'aborted' });
  });

  it('stops the busy wait at once on abort: one fetch', async () => {
    vi.useFakeTimers();
    const controller = new AbortController();
    const fetcher = vi.fn().mockImplementation(async () => busy('5'));
    const p = getJson('/x', '', { fetcher, signal: controller.signal });
    const assertion = expect(p).rejects.toMatchObject({ kind: 'aborted' });
    await vi.advanceTimersByTimeAsync(1000);
    controller.abort();
    await assertion;
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(0);
  });

  it('leaves no timer behind after success', async () => {
    vi.useFakeTimers();
    await getJson('/x', '', { fetcher: vi.fn().mockResolvedValue(ok(1)) });
    expect(vi.getTimerCount()).toBe(0);
  });

  // A body that errors when the request is aborted, like a real streaming response.
  const abortableBody = (status: number, signal: AbortSignal, headers: Record<string, string> = {}) => new Response(new ReadableStream({
    start(c) { signal.addEventListener('abort', () => c.error(new DOMException('aborted', 'AbortError'))); },
  }), { status, headers });

  it('a 503 aborted while its body is read throws aborted at once, not after Retry-After', async () => {
    vi.useFakeTimers();
    const controller = new AbortController();
    const fetcher = vi.fn().mockImplementation(async (_u: string, init: RequestInit) => abortableBody(503, init.signal as AbortSignal, { 'Retry-After': '5' }));
    const p = getJson('/x', '', { fetcher, signal: controller.signal });
    const assertion = expect(p).rejects.toMatchObject({ kind: 'aborted' });
    await vi.advanceTimersByTimeAsync(10);
    controller.abort();
    await assertion;
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(0);
  });

  it('a 403 aborted while its body is read throws aborted, not denied', async () => {
    const controller = new AbortController();
    const fetcher = vi.fn().mockImplementation(async (_u: string, init: RequestInit) => abortableBody(403, init.signal as AbortSignal));
    const p = getJson('/x', '', { fetcher, signal: controller.signal });
    const assertion = expect(p).rejects.toMatchObject({ kind: 'aborted' });
    await new Promise((r) => setTimeout(r, 5));
    controller.abort();
    await assertion;
  });

  it.each([[Infinity, 20_000], [NaN, 20_000], [0, 20_000], [-5, 20_000], [1e12, 2 ** 31 - 1], [5000, 5000]])('timeoutMs %s sets the main timer to %s ms', async (timeoutMs, delay) => {
    const spy = vi.spyOn(globalThis, 'setTimeout');
    try {
      await getJson('/x', '', { fetcher: vi.fn().mockImplementation(async () => ok(1)), timeoutMs });
      expect(spy.mock.calls[0][1]).toBe(delay);
    } finally {
      spy.mockRestore();
    }
  });

  it('with timeoutMs 0 the request is not cut off at once, only after the 20 s default', async () => {
    vi.useFakeTimers();
    const fetcher = vi.fn().mockImplementation((_u: string, init: RequestInit) => new Promise((_r, reject) => {
      (init.signal as AbortSignal).addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    let outcome: unknown = 'pending';
    const p = getJson('/x', '', { fetcher, timeoutMs: 0 }).then((v) => { outcome = v; }, (e) => { outcome = e; });
    await vi.advanceTimersByTimeAsync(100);
    expect(outcome).toBe('pending');
    await vi.advanceTimersByTimeAsync(20_000);
    await p;
    expect(outcome).toMatchObject({ kind: 'network' });
  });
});
