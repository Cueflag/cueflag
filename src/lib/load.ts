export type LoadFailure = 'login' | 'reload' | 'denied' | 'unavailable' | 'busy' | 'network' | 'aborted';

export class LoadError extends Error {
  /** `code`: the REST error code, when the route answered with one (rest_cookie_invalid_nonce, say). */
  constructor(readonly kind: LoadFailure, readonly code?: string) { super(kind); }
}

/** What a failed REST answer means to the reader (Access and Rest error codes). */
export function classify(status: number, code?: string): LoadFailure {
  if (status === 401) return 'login';
  if (status === 410 || code === 'rest_cookie_invalid_nonce' || code === 'cueflag_wrong_user') return 'reload';
  if (status === 403) return 'denied';
  if (status === 404 || status === 400) return 'unavailable';
  if (status === 503 || status === 429) return 'busy';
  return 'network';
}

export interface GetJsonOptions { fetcher?: typeof fetch; signal?: AbortSignal; timeoutMs?: number }

/**
 * GET JSON from a Cueflag route. A busy answer is retried once, after Retry-After (at most 10 s).
 * The caller's `signal` cancels it ('aborted', also during the wait); `timeoutMs` bounds the whole
 * call ('network'). Redirects are never followed.
 */
export async function getJson(url: string, nonce: string, { fetcher = fetch, signal, timeoutMs = 20_000 }: GetJsonOptions = {}): Promise<unknown> {
  // setTimeout takes a signed 32-bit delay; anything else would fire at once.
  const limit = Number.isFinite(timeoutMs) && timeoutMs > 0 ? Math.min(timeoutMs, 2 ** 31 - 1) : 20_000;
  // Not AbortSignal.any (Safari 17.4): our own controller, fed by the caller's signal and a timer.
  const controller = new AbortController();
  const onAbort = () => controller.abort();
  const timer = setTimeout(() => controller.abort(), limit);
  signal?.addEventListener('abort', onAbort);
  if (signal?.aborted) controller.abort();
  const fail = (): LoadError => new LoadError(signal?.aborted ? 'aborted' : 'network');
  try {
    for (let attempt = 0; ; attempt++) {
      if (controller.signal.aborted) throw fail();
      let response: Response;
      try {
        response = await fetcher(url, {
          credentials: 'same-origin',
          redirect: 'error', // never follow a redirect, least of all to another origin
          signal: controller.signal,
          headers: nonce ? { Accept: 'application/json', 'X-WP-Nonce': nonce } : { Accept: 'application/json' },
        });
      } catch {
        throw fail();
      }
      if (response.ok) {
        try { return await response.json(); } catch { throw fail(); }
      }
      const body = await response.json().catch(() => null) as { code?: unknown } | null;
      if (controller.signal.aborted) throw fail(); // the abort may have ended the body read
      const code = typeof body?.code === 'string' ? body.code : undefined;
      const kind = classify(response.status, code);
      if (kind !== 'busy' || attempt > 0) throw new LoadError(kind, code);
      const wait = Math.min(10, Math.max(1, Number(response.headers.get('Retry-After')) || 5));
      await new Promise<void>((resolve) => {
        if (controller.signal.aborted) return resolve();
        const done = () => { clearTimeout(waiting); controller.signal.removeEventListener('abort', done); resolve(); };
        const waiting = setTimeout(done, wait * 1000);
        controller.signal.addEventListener('abort', done);
      });
    }
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener('abort', onAbort);
  }
}
