import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  countMessage, failureMessage, fill, IndexLoader, limitMatches, markerRanges, parseSearchConfig, SearchSession, visibleCount,
  CHAIN_WINDOW, RUN_DELAY, SAY_DELAY, type SearchConfig,
} from '../../src/lib/search-panel';
import { buildIndex } from '../../src/lib/search';
import { LoadError } from '../../src/lib/load';

afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); });

const I18N = {
  loading: 'Loading search…', none: 'No matches', one: '%d match', many: '%d matches', more: 'More than %d matches',
  position: 'Match %1$d of %2$d', unavailable: 'Unavailable', login: 'Log in', denied: 'Denied', reload: 'Reload',
};
const CONFIG = { endpoint: '/wp-json/cueflag/v1/cues/', ref: 'abc_DEF-123', nonce: 'n', min: 2, limit: 500, i18n: I18N };

describe('parseSearchConfig', () => {
  it('reads the server config', () => {
    expect(parseSearchConfig(JSON.stringify(CONFIG))).toEqual(CONFIG);
  });

  it('a visitor has no nonce', () => {
    const { nonce: _, ...visitor } = CONFIG;
    expect(parseSearchConfig(JSON.stringify(visitor))?.nonce).toBe('');
  });

  it.each([
    ['not JSON', '{'],
    ['an array', '[]'],
    ['no ref', JSON.stringify({ ...CONFIG, ref: '' })],
    ['a ref that is not a string', JSON.stringify({ ...CONFIG, ref: 5 })],
    ['an absolute endpoint', JSON.stringify({ ...CONFIG, endpoint: 'https://evil.example/cues/' })],
    ['a protocol-relative endpoint', JSON.stringify({ ...CONFIG, endpoint: '//evil.example/cues/' })],
    ['a backslash endpoint', JSON.stringify({ ...CONFIG, endpoint: '/\\evil.example/cues/' })],
    ['no endpoint', JSON.stringify({ ...CONFIG, endpoint: undefined })],
    ['a tab after the slash', JSON.stringify({ ...CONFIG, endpoint: '/\t/evil.example/x' })],
    ['a newline after the slash', JSON.stringify({ ...CONFIG, endpoint: '/\n/evil.example/x' })],
    ['a carriage return and a backslash', JSON.stringify({ ...CONFIG, endpoint: '/\r\\evil.example/x' })],
    ['a backslash anywhere', JSON.stringify({ ...CONFIG, endpoint: '/wp-json\\cueflag/' })],
    ['a control character anywhere', JSON.stringify({ ...CONFIG, endpoint: '/wp-json/\u0000cueflag/' })],
  ])('fails closed on %s', (_, text) => expect(parseSearchConfig(text)).toBeNull());

  it('falls back to the design limits, and keeps only string messages', () => {
    const cfg = parseSearchConfig(JSON.stringify({ ...CONFIG, min: 'x', limit: -1, i18n: { none: 'Nothing', one: 7 } }));
    expect(cfg?.min).toBe(2);
    expect(cfg?.limit).toBe(500);
    expect(cfg?.i18n).toEqual({ none: 'Nothing' });
  });

  it('caps the limit at 500 markers and the minimum between 1 and 50', () => {
    const cfg = parseSearchConfig(JSON.stringify({ ...CONFIG, min: 0, limit: 10_000 }));
    expect(cfg?.min).toBe(1);
    expect(cfg?.limit).toBe(500);
    expect(parseSearchConfig(JSON.stringify({ ...CONFIG, min: 51 }))?.min).toBe(50);
    expect(parseSearchConfig(JSON.stringify({ ...CONFIG, min: 50 }))?.min).toBe(50);
  });

  describe('in a browser', () => {
    afterEach(() => vi.unstubAllGlobals());
    const at = (href: string) => vi.stubGlobal('location', new URL(href));

    it('keeps an endpoint on this origin, as sent', () => {
      at('https://mytestsite.lcl/some/page/');
      expect(parseSearchConfig(JSON.stringify(CONFIG))?.endpoint).toBe('/wp-json/cueflag/v1/cues/');
    });

    it.each(['/\t/evil.example/x', '/\n/evil.example/x', '/\r\\evil.example/x'])('the URL parser would send %j elsewhere: refused', (endpoint) => {
      at('https://mytestsite.lcl/some/page/');
      expect(new URL(endpoint, location.href).origin).not.toBe(location.origin); // why it matters
      expect(parseSearchConfig(JSON.stringify({ ...CONFIG, endpoint }))).toBeNull();
    });
  });
});

describe('fill', () => {
  it('fills %d in order and %N$d by position', () => {
    expect(fill('%d matches', 12)).toBe('12 matches');
    expect(fill('Match %1$d of %2$d', 3, 12)).toBe('Match 3 of 12');
    expect(fill('%2$d: %1$d', 3, 12)).toBe('12: 3');
  });

  it('leaves a placeholder without a number', () => expect(fill('%d of %d', 1)).toBe('1 of %d'));

  it('fills %s and %N$s, and reads %% as a percent sign', () => {
    expect(fill('%s matches', 12)).toBe('12 matches');
    expect(fill('%2$s, then %1$s', 'a', 'b')).toBe('b, then a');
    expect(fill('100%% of %d', 3)).toBe('100% of 3');
    expect(fill('%%d stays literal', 3)).toBe('%d stays literal');
  });
});

describe('countMessage', () => {
  it.each([
    [0, false, 'No matches'], [1, false, '1 match'], [12, false, '12 matches'], [500, false, '500 matches'], [500, true, 'More than 500 matches'],
  ])('%d (more: %s) → %s', (n, more, text) => expect(countMessage(I18N, n, more, 500)).toBe(text));

  it('falls back to "many" when "one" is missing', () => expect(countMessage({ many: '%d hits' }, 1, false, 500)).toBe('1 hits'));
});

describe('visibleCount', () => {
  it('is position/count, with a plus when there are more', () => {
    expect(visibleCount(3, 12, false)).toBe('3/12');
    expect(visibleCount(0, 12, false)).toBe('0/12');
    expect(visibleCount(7, 500, true)).toBe('7/500+');
    expect(visibleCount(0, 0, false)).toBe('0/0');
  });
});

describe('limitMatches', () => {
  it('tells exactly the limit from more than it', () => {
    expect(limitMatches([1, 2, 3], 3)).toEqual({ matches: [1, 2, 3], more: false });
    expect(limitMatches([1, 2, 3, 4], 3)).toEqual({ matches: [1, 2, 3], more: true });
  });
});

describe('failureMessage', () => {
  it.each([
    ['login', 'Log in'], ['reload', 'Reload'], ['denied', 'Denied'], ['unavailable', 'Unavailable'],
    ['network', 'Unavailable'], ['busy', 'Unavailable'],
  ] as const)('%s → %s', (kind, text) => expect(failureMessage(I18N, new LoadError(kind))).toBe(text));

  it('a caller abort is silent', () => expect(failureMessage(I18N, new LoadError('aborted'))).toBeNull());
  it('anything else is unavailable', () => expect(failureMessage(I18N, new Error('x'))).toBe('Unavailable'));
  it('never empty: a missing unavailable text still says something', () => expect(failureMessage({}, new LoadError('busy'))).not.toBe(''));
});

describe('markerRanges', () => {
  const cues = [
    { start: 10, end: 12, text: 'a' }, { start: 10, end: 12, text: 'a again' }, { start: 30, end: 30.1, text: 'b' },
    { start: 95, end: 120, text: 'c' }, { start: 200, end: 201, text: 'past the end' },
  ];

  it('waits for the duration', () => {
    expect(markerRanges(cues, [0, 2], 0)).toEqual([]);
    expect(markerRanges(cues, [0, 2], NaN)).toEqual([]);
    expect(markerRanges(cues, [0, 2], Infinity)).toEqual([]);
  });

  it('draws ranges at least 0.5 s long, clamped to the duration, dropping cues past it', () => {
    expect(markerRanges(cues, [0, 2, 3, 4], 100)).toEqual([
      { startTime: 10, endTime: 12 }, { startTime: 30, endTime: 30.5 }, { startTime: 95, endTime: 100 },
    ]);
  });

  it('draws one marker for matches that start together', () => {
    expect(markerRanges(cues, [0, 1], 100)).toEqual([{ startTime: 10, endTime: 12 }]);
  });

  it('merges markers too close to tell apart, so 500 matches stay a few hundred divs at most', () => {
    const many = Array.from({ length: 500 }, (_, i) => ({ start: i * 2, end: i * 2 + 1, text: 'x' }));
    const ranges = markerRanges(many, many.map((_, i) => i), 1000);
    expect(ranges.length).toBeLessThanOrEqual(400);
    expect(ranges[0].startTime).toBe(0);
    expect(ranges[ranges.length - 1].endTime).toBe(999);
    for (let i = 1; i < ranges.length; i++) expect(ranges[i].startTime).toBeGreaterThan(ranges[i - 1].endTime);
  });

  it('ignores indexes that name no cue', () => expect(markerRanges(cues, [-1, 99, 2], 100)).toEqual([{ startTime: 30, endTime: 30.5 }]));
});

describe('IndexLoader', () => {
  const payload = { source: 'captions', cues: [[1, 2, 'Back up your work'], [3, 4, 'every day']] };
  const ok = () => new Response(JSON.stringify(payload), { status: 200 });
  const cfg = (over: Partial<SearchConfig> = {}): SearchConfig => ({ ...CONFIG, ...over });

  it('loads once: concurrent and later calls share one request', async () => {
    const fetcher = vi.fn().mockImplementation(async () => ok());
    const loader = new IndexLoader(cfg(), { fetcher });
    const [a, b] = await Promise.all([loader.load(), loader.load()]);
    expect(a).toBe(b);
    expect(await loader.load()).toBe(a);
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(fetcher.mock.calls[0][0]).toBe('/wp-json/cueflag/v1/cues/abc_DEF-123');
    expect(a.ok && a.source).toBe('captions');
    expect(a.ok && a.index.cues.length).toBe(2);
  });

  it('a failure is reported, and the next call tries again', async () => {
    const fetcher = vi.fn()
      .mockResolvedValueOnce(new Response('{"code":"cueflag_denied"}', { status: 403 }))
      .mockImplementationOnce(async () => ok());
    const loader = new IndexLoader(cfg(), { fetcher });
    const first = await loader.load();
    expect(first).toMatchObject({ ok: false, message: 'Denied' });
    expect((await loader.load()).ok).toBe(true);
    expect(fetcher).toHaveBeenCalledTimes(2);
  });

  it.each([
    [401, '{"code":"cueflag_login"}', 'Log in'],
    [410, '{"code":"cueflag_expired"}', 'Reload'],
    [403, '{"code":"rest_cookie_invalid_nonce"}', 'Reload'],
    [404, '{"code":"cueflag_no_cues"}', 'Unavailable'],
  ])('%d %s → %s', async (status, body, message) => {
    const loader = new IndexLoader(cfg(), { fetcher: async () => new Response(body, { status }) });
    expect(await loader.load()).toMatchObject({ ok: false, message });
  });

  it('a network failure warns with the URL once', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const fetcher = vi.fn().mockRejectedValue(new TypeError('Failed to fetch'));
    const loader = new IndexLoader(cfg({ ref: 'warn-once' }), { fetcher });
    expect(await loader.load()).toMatchObject({ ok: false, message: 'Unavailable' });
    await loader.load();
    expect(warn).toHaveBeenCalledTimes(1);
    expect(String(warn.mock.calls[0][1] ?? warn.mock.calls[0][0])).toContain('/wp-json/cueflag/v1/cues/warn-once');
  });

  it('an abort is silent, and cuts off the request', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    let seen: AbortSignal | undefined;
    const fetcher = vi.fn().mockImplementation((_url: string, init: RequestInit) => new Promise((_, reject) => {
      seen = init.signal ?? undefined;
      seen?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    const loader = new IndexLoader(cfg(), { fetcher });
    const p = loader.load();
    loader.abort();
    expect(await p).toEqual({ ok: false, message: null });
    expect(seen?.aborted).toBe(true);
    expect(warn).not.toHaveBeenCalled();
  });

  it('after an abort, nothing loads again', async () => {
    const fetcher = vi.fn().mockImplementation(async () => ok());
    const loader = new IndexLoader(cfg(), { fetcher });
    loader.abort();
    expect(await loader.load()).toEqual({ ok: false, message: null });
    expect(fetcher).not.toHaveBeenCalled();
  });

  it('an empty cue list is "unavailable", not zero matches', async () => {
    const loader = new IndexLoader(cfg(), { fetcher: async () => new Response('{"source":"captions","cues":[]}', { status: 200 }) });
    expect(await loader.load()).toMatchObject({ ok: false, message: 'Unavailable' });
  });

  it('times out as a network failure', async () => {
    vi.useFakeTimers();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    const fetcher = vi.fn().mockImplementation((_url: string, init: RequestInit) => new Promise((_, reject) => {
      init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    const loader = new IndexLoader(cfg({ ref: 'slow' }), { fetcher, timeoutMs: 1000 });
    const p = loader.load();
    await vi.advanceTimersByTimeAsync(1000);
    expect(await p).toMatchObject({ ok: false, message: 'Unavailable' });
  });
});

describe('SearchSession', () => {
  const index = buildIndex([
    { start: 5, end: 7, text: 'Back up your work.' }, { start: 20, end: 22, text: 'A backup a day' },
    { start: 40, end: 42, text: 'keeps the doctor away' }, { start: 60, end: 62, text: 'Backups, again.' },
  ]);
  const make = (over: Partial<SearchConfig> = {}) => {
    const said: string[] = [];
    const seeks: number[] = [];
    const changed = vi.fn();
    const session = new SearchSession({ ...CONFIG, ...over }, { changed, say: (t) => said.push(t), seek: (t) => seeks.push(t) });
    return { session, said, seeks, changed };
  };

  it('runs after 250 ms quiet, and announces the count once after 700 ms quiet', () => {
    vi.useFakeTimers();
    const { session, said, changed } = make();
    session.setIndex(index);
    changed.mockClear();
    for (const q of ['b', 'ba', 'bac', 'back']) { session.input(q); vi.advanceTimersByTime(100); }
    expect(changed).not.toHaveBeenCalled();
    vi.advanceTimersByTime(RUN_DELAY - 100);
    expect(changed).toHaveBeenCalledTimes(1);
    expect(session.matches).toEqual([0, 1, 3]);
    expect(said).toEqual([]);
    vi.advanceTimersByTime(SAY_DELAY - RUN_DELAY);
    expect(said).toEqual(['3 matches']);
    vi.advanceTimersByTime(5000);
    expect(said).toEqual(['3 matches']);
  });

  it('announces "No matches", but nothing for a query too short to search', () => {
    vi.useFakeTimers();
    const { session, said } = make();
    session.setIndex(index);
    session.input('b');
    vi.advanceTimersByTime(SAY_DELAY);
    expect(said).toEqual([]);
    expect(session.counter(0)).toBe('');
    session.input('zzqx');
    vi.advanceTimersByTime(SAY_DELAY);
    expect(said).toEqual(['No matches']);
    expect(session.counter(0)).toBe('0/0');
  });

  it('says "More than 500 matches" past the limit, and keeps only the limit', () => {
    vi.useFakeTimers();
    const big = buildIndex(Array.from({ length: 12 }, (_, i) => ({ start: i * 10, end: i * 10 + 1, text: 'backup' })));
    const { session, said } = make({ limit: 10 });
    session.setIndex(big);
    session.input('backup');
    vi.advanceTimersByTime(SAY_DELAY);
    expect(session.matches.length).toBe(10);
    expect(said).toEqual(['More than 10 matches']);
    expect(session.counter(0)).toBe('1/10+');
  });

  it('says exactly the limit as a number', () => {
    vi.useFakeTimers();
    const ten = buildIndex(Array.from({ length: 10 }, (_, i) => ({ start: i * 10, end: i * 10 + 1, text: 'backup' })));
    const { session, said } = make({ limit: 10 });
    session.setIndex(ten);
    session.input('backup');
    vi.advanceTimersByTime(SAY_DELAY);
    expect(said).toEqual(['10 matches']);
  });

  it('a query typed while the index loads runs, and is announced, when it arrives', () => {
    vi.useFakeTimers();
    const { session, said } = make();
    session.input('backup');
    vi.advanceTimersByTime(SAY_DELAY + 1000);
    expect(said).toEqual([]);
    session.setIndex(index);
    expect(session.matches).toEqual([1, 3]);
    expect(said).toEqual(['2 matches']);
  });

  it('an index arriving between the run and the announcement is announced on time', () => {
    vi.useFakeTimers();
    const { session, said } = make();
    session.input('backup');
    vi.advanceTimersByTime(RUN_DELAY + 10);
    session.setIndex(index);
    expect(said).toEqual([]);
    vi.advanceTimersByTime(SAY_DELAY);
    expect(said).toEqual(['2 matches']);
  });

  it('steps from the playhead, seeks, and announces the position instead of the count', () => {
    vi.useFakeTimers();
    const { session, said, seeks } = make();
    session.setIndex(index);
    session.input('back'); // not yet run: stepping runs it at once
    expect(session.step(1, 10)).toBe(true);
    expect(seeks).toEqual([20]);
    expect(said).toEqual(['Match 2 of 3']);
    expect(session.step(1, 20)).toBe(true); // still on match 2: from it
    expect(seeks).toEqual([20, 60]);
    expect(session.step(1, 60)).toBe(true); // wraps
    expect(seeks).toEqual([20, 60, 5]);
    expect(session.step(-1, 5)).toBe(true);
    expect(seeks).toEqual([20, 60, 5, 60]);
    vi.advanceTimersByTime(SAY_DELAY * 2);
    expect(said).toEqual(['Match 2 of 3', 'Match 3 of 3', 'Match 1 of 3', 'Match 3 of 3']);
  });

  it('steps more than a second apart go from the playhead', () => {
    vi.useFakeTimers();
    const { session, seeks } = make();
    session.setIndex(index);
    session.input('back');
    session.step(1, 10);
    vi.advanceTimersByTime(CHAIN_WINDOW + 1);
    session.step(1, 61); // the viewer moved on to 61 s meanwhile: from there, wrapping to the first
    vi.advanceTimersByTime(CHAIN_WINDOW + 1);
    session.step(-1, 25); // and back to 25 s: the one before it
    expect(seeks).toEqual([20, 5, 20]);
  });

  it('quick steps go on from the last match before the seek lands', () => {
    vi.useFakeTimers();
    const { session, seeks, said } = make();
    session.setIndex(index);
    session.input('back');
    for (let i = 0; i < 3; i++) { session.step(1, 0); vi.advanceTimersByTime(300); } // the playhead is still 0
    expect(seeks).toEqual([5, 20, 60]);
    expect(said).toEqual(['Match 1 of 3', 'Match 2 of 3', 'Match 3 of 3']);
  });

  it('a step with the playhead where the last step saw it chains, however long after (slow metadata)', () => {
    vi.useFakeTimers();
    const { session, seeks } = make();
    session.setIndex(index);
    session.input('back');
    session.step(1, 0);
    vi.advanceTimersByTime(CHAIN_WINDOW * 3);
    session.step(1, 0); // still 0: the first seek hasn't landed
    vi.advanceTimersByTime(CHAIN_WINDOW * 3);
    session.step(-1, 0);
    expect(seeks).toEqual([5, 20, 5]);
  });

  it('after the viewer seeks far away, the next step goes from there, even while that seek is landing', () => {
    vi.useFakeTimers();
    const { session, seeks } = make();
    session.setIndex(index);
    session.input('back');
    session.step(1, 0); // match 1, at 5 s
    vi.advanceTimersByTime(5000);
    session.step(1, 50); // the viewer seeked to 50 s: the first match after it
    expect(seeks).toEqual([5, 60]);
  });

  it('a new query starts from the playhead, not from the last query\'s match', () => {
    vi.useFakeTimers();
    const { session, seeks } = make();
    session.setIndex(index);
    session.input('back');
    session.step(1, 0);
    session.step(1, 0);
    session.input('backup');
    session.step(1, 0);
    expect(seeks).toEqual([5, 20, 20]); // "backup" matches 20 s and 60 s: its first
  });

  describe('resume', () => {
    it('after a DOM move, an announced query is left alone: no repeat, and the current match stays', () => {
      vi.useFakeTimers();
      const { session, said, seeks, changed } = make();
      session.setIndex(index);
      session.input('back');
      vi.advanceTimersByTime(SAY_DELAY);
      session.step(1, 0);
      session.dispose();
      changed.mockClear();
      session.resume();
      vi.advanceTimersByTime(SAY_DELAY * 2);
      expect(said).toEqual(['3 matches', 'Match 1 of 3']);
      expect(changed).not.toHaveBeenCalled();
      session.step(1, 5); // the seek landed at match 1: on from it
      expect(seeks).toEqual([5, 20]);
    });

    it('runs and announces a query that was still waiting to run', () => {
      vi.useFakeTimers();
      const { session, said } = make();
      session.setIndex(index);
      session.input('backup');
      vi.advanceTimersByTime(100);
      session.dispose();
      vi.advanceTimersByTime(SAY_DELAY * 2);
      expect(session.matches).toEqual([]);
      session.resume();
      vi.advanceTimersByTime(SAY_DELAY);
      expect(session.matches).toEqual([1, 3]);
      expect(said).toEqual(['2 matches']);
    });

    it('announces a count that had run but not yet been announced', () => {
      vi.useFakeTimers();
      const { session, said, changed } = make();
      session.setIndex(index);
      session.input('backup');
      vi.advanceTimersByTime(RUN_DELAY + 50);
      session.dispose();
      changed.mockClear();
      session.resume();
      vi.advanceTimersByTime(SAY_DELAY);
      expect(said).toEqual(['2 matches']);
      expect(changed).not.toHaveBeenCalled(); // not run again
    });

    it('does nothing when nothing was disposed', () => {
      vi.useFakeTimers();
      const { session, said } = make();
      session.setIndex(index);
      session.input('backup');
      session.resume();
      vi.advanceTimersByTime(SAY_DELAY * 2);
      expect(said).toEqual(['2 matches']);
    });
  });

  it('the counter follows the playhead', () => {
    vi.useFakeTimers();
    const { session } = make();
    session.setIndex(index);
    session.input('back');
    vi.advanceTimersByTime(RUN_DELAY);
    expect(session.counter(0)).toBe('0/3');
    expect(session.counter(25)).toBe('2/3');
    expect(session.counter(NaN)).toBe('0/3');
  });

  it('stepping with no matches announces "No matches", once the query has run', () => {
    vi.useFakeTimers();
    const { session, seeks, said } = make();
    session.setIndex(index);
    session.input('zzqx'); // not yet run: stepping runs it
    expect(session.step(1, 10)).toBe(false);
    expect(said).toEqual(['No matches']);
    expect(session.step(-1, 10)).toBe(false);
    expect(said).toEqual(['No matches', 'No matches']);
    vi.advanceTimersByTime(SAY_DELAY * 2);
    expect(said).toEqual(['No matches', 'No matches']); // the pending count was replaced, not repeated
    session.input('z'); // too short to search: nothing to say
    expect(session.step(1, 10)).toBe(false);
    expect(said).toHaveLength(2);
    expect(seeks).toEqual([]);
  });

  it('at the start, the first step goes to the first match even when it starts right there', () => {
    const atZero = buildIndex([{ start: 0.1, end: 2, text: 'backup' }, { start: 30, end: 32, text: 'backup' }]);
    for (const t of [0, -Infinity, NaN]) {
      const { session, seeks, said } = make();
      session.setIndex(atZero);
      session.input('backup');
      session.step(1, t);
      expect(seeks).toEqual([0.1]);
      expect(said).toEqual(['Match 1 of 2']);
    }
    const { session, seeks } = make();
    session.setIndex(atZero);
    session.input('backup');
    session.step(-1, -Infinity); // previous from the start wraps to the last
    expect(seeks).toEqual([30]);
  });

  it('no matches, no step', () => {
    const { session, seeks, said } = make();
    expect(session.step(1, 0)).toBe(false);
    session.setIndex(index);
    session.input('zzqx');
    expect(session.step(1, 0)).toBe(false);
    expect(seeks).toEqual([]);
    expect(said).toEqual(['No matches']); // the step before the index said nothing
  });

  it('clearing forgets the query, the matches and anything pending', () => {
    vi.useFakeTimers();
    const { session, said, changed } = make();
    session.setIndex(index);
    session.input('back');
    vi.advanceTimersByTime(RUN_DELAY);
    changed.mockClear();
    session.input('backup');
    session.clear();
    expect(changed).toHaveBeenCalledTimes(1);
    expect(session.matches).toEqual([]);
    expect(session.counter(0)).toBe('');
    vi.advanceTimersByTime(SAY_DELAY * 2);
    expect(said).toEqual([]);
  });
});
