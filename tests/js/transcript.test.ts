import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  byTime, cleanElement, FOLLOW_KEY, HIGHLIGHT_KEY, parseTranscriptConfig, readChoice, seconds, TranscriptLoader, transcriptFailure,
  writeChoice, type TranscriptConfig,
} from '../../src/lib/transcript';
import { LoadError } from '../../src/lib/load';

afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

// The keys Render::transcript_for() sends.
const I18N = {
  loaded: 'Transcript loaded.', failed: 'The transcript couldn’t be loaded.', retry: 'Try again', login: 'Log in again',
  reload: 'Reload', denied: 'No access', busy: 'Still preparing', none: 'This video has no transcript.',
};
const CONFIG = { endpoint: '/wp-json/cueflag/v1/transcript/', ref: 'abc_DEF-123', nonce: 'n', heading: 'h3' as const, i18n: I18N };

describe('parseTranscriptConfig', () => {
  it('reads the server config', () => {
    expect(parseTranscriptConfig(JSON.stringify(CONFIG), 'open')).toEqual(CONFIG);
  });

  it('a visitor has no nonce', () => {
    const { nonce: _, ...visitor } = CONFIG;
    expect(parseTranscriptConfig(JSON.stringify(visitor), 'visible')?.nonce).toBe('');
  });

  it('a heading other than h2, h3 or h4 is h3', () => {
    expect(parseTranscriptConfig(JSON.stringify({ ...CONFIG, heading: 'h1' }), 'open')?.heading).toBe('h3');
    expect(parseTranscriptConfig(JSON.stringify({ ...CONFIG, heading: 'H2' }), 'open')?.heading).toBe('h2');
    expect(parseTranscriptConfig(JSON.stringify({ ...CONFIG, heading: 7 }), 'open')?.heading).toBe('h3');
  });

  it('keeps string i18n values only', () => {
    expect(parseTranscriptConfig(JSON.stringify({ ...CONFIG, i18n: { loaded: 'ok', n: 3, o: {} } }), 'open')?.i18n).toEqual({ loaded: 'ok' });
  });

  it.each([
    ['not JSON', '{'],
    ['an array', '[]'],
    ['no ref', JSON.stringify({ ...CONFIG, ref: '' })],
    ['a ref that is not a string', JSON.stringify({ ...CONFIG, ref: 5 })],
    ['an absolute endpoint', JSON.stringify({ ...CONFIG, endpoint: 'https://evil.example/wp-json/' })],
    ['a protocol-relative endpoint', JSON.stringify({ ...CONFIG, endpoint: '//evil.example/wp-json/' })],
    ['a backslash endpoint', JSON.stringify({ ...CONFIG, endpoint: '/\\evil.example/' })],
    ['a tab in the endpoint', JSON.stringify({ ...CONFIG, endpoint: '/\t/evil.example/' })],
  ])('a loading transcript refuses %s', (_name, text) => {
    expect(parseTranscriptConfig(text, 'open')).toBeNull();
  });

  it('in a browser, the endpoint must resolve to this origin', () => {
    vi.stubGlobal('location', new URL('https://mytestsite.lcl/page/'));
    expect(parseTranscriptConfig(JSON.stringify(CONFIG), 'open')).not.toBeNull();
  });

  it('eager needs no endpoint or ref: its words are in the page', () => {
    expect(parseTranscriptConfig(JSON.stringify({ heading: 'h4', i18n: I18N }), 'eager')).toEqual({ endpoint: '', ref: '', nonce: '', heading: 'h4', i18n: I18N });
  });

  it('eager with a broken config still works, with no strings', () => {
    expect(parseTranscriptConfig('nope', 'eager')).toEqual({ endpoint: '', ref: '', nonce: '', heading: 'h3', i18n: {} });
  });

  it('eager drops an endpoint that leaves this host (never used, but never kept)', () => {
    expect(parseTranscriptConfig(JSON.stringify({ ...CONFIG, endpoint: '//evil.example/' }), 'eager')?.endpoint).toBe('');
  });
});

describe('transcriptFailure', () => {
  it('our own abort says nothing', () => {
    expect(transcriptFailure(I18N, new LoadError('aborted'))).toBeNull();
  });

  it.each([
    ['login', 'Log in again', false, false],
    ['reload', 'Reload', false, false],
    ['denied', 'No access', false, false],
    ['busy', 'Still preparing', true, false],
    ['network', 'The transcript couldn’t be loaded.', true, false],
    ['unavailable', 'This video has no transcript.', false, true],
  ] as const)('%s', (kind, message, retry, none) => {
    expect(transcriptFailure(I18N, new LoadError(kind))).toEqual({ kind, message, retry, none });
  });

  it('a string the config lacks falls back to unavailable, then failed', () => {
    expect(transcriptFailure({ unavailable: 'U' }, new LoadError('denied'))?.message).toBe('U');
    expect(transcriptFailure({ failed: 'F' }, new LoadError('login'))?.message).toBe('F');
  });

  it('no strings at all: an English sentence, never nothing', () => {
    expect(transcriptFailure({}, new LoadError('network'))?.message).toMatch(/transcript/i);
    expect(transcriptFailure({}, new LoadError('unavailable'))?.message).toMatch(/transcript/i);
  });

  it('anything that is not a LoadError is unavailable', () => {
    expect(transcriptFailure(I18N, new Error('x'))?.kind).toBe('unavailable');
  });
});

describe('Auto-scroll choice', () => {
  const store = (init: Record<string, string> = {}) => {
    const m = new Map(Object.entries(init));
    return { getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v), map: m };
  };

  it('is on by default', () => {
    expect(readChoice(store(), FOLLOW_KEY)).toBe(true);
    expect(readChoice(null, FOLLOW_KEY)).toBe(true);
  });

  it('remembers off and on', () => {
    const s = store();
    writeChoice(s, FOLLOW_KEY, false);
    expect(s.map.get(FOLLOW_KEY)).toBe('0');
    expect(readChoice(s, FOLLOW_KEY)).toBe(false);
    writeChoice(s, FOLLOW_KEY, true);
    expect(readChoice(s, FOLLOW_KEY)).toBe(true);
  });

  it('"Highlight words" is remembered on its own', () => {
    const s = store();
    writeChoice(s, HIGHLIGHT_KEY, false);
    expect(readChoice(s, HIGHLIGHT_KEY)).toBe(false);
    expect(readChoice(s, FOLLOW_KEY)).toBe(true);
  });

  it('storage that throws (private mode, blocked site data) reads as on and writes nothing', () => {
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };
    expect(readChoice(broken, FOLLOW_KEY)).toBe(true);
    expect(() => writeChoice(broken, FOLLOW_KEY, false)).not.toThrow();
  });

  it('only "0" is off', () => {
    expect(readChoice(store({ [FOLLOW_KEY]: 'junk' }), FOLLOW_KEY)).toBe(true);
  });
});

describe('seconds', () => {
  it.each([['0', 0], ['4.767', 4.767], ['221', 221]])('%s', (text, n) => {
    expect(seconds(text)).toBe(n);
  });

  it.each([[null], [''], ['-1'], ['abc'], ['Infinity'], ['1e400'], [' 3']])('%s is not a time', (text) => {
    expect(seconds(text)).toBeNull();
  });
});

describe('byTime', () => {
  it('sorts by time, stable, and drops what has none', () => {
    const items = [{ id: 'a', t: '5' }, { id: 'b', t: '1' }, { id: 'c', t: null }, { id: 'd', t: '5' }, { id: 'e', t: '0' }];
    const out = byTime(items, (i) => seconds(i.t));
    expect(out.items.map((i) => i.id)).toEqual(['e', 'b', 'a', 'd']);
    expect(out.starts).toEqual([0, 1, 5, 5]);
  });
});

describe('cleanElement (the REST body, rebuilt from an allow-list)', () => {
  it('a paragraph with its time', () => {
    expect(cleanElement('root', 'p', { class: 'cueflag-transcript-para', 'data-t': '4.5', onclick: 'x' }, 'h3'))
      .toEqual({ kind: 'para', tag: 'p', attrs: { class: 'cueflag-transcript-para', 'data-t': '4.5' } });
  });

  it('a chapter heading takes the configured level', () => {
    expect(cleanElement('root', 'h3', { class: 'cueflag-transcript-chapter' }, 'h2'))
      .toEqual({ kind: 'text', tag: 'h2', attrs: { class: 'cueflag-transcript-chapter' } });
  });

  it('a speaker line', () => {
    expect(cleanElement('root', 'p', { class: 'cueflag-transcript-speaker', style: 'x' }, 'h3'))
      .toEqual({ kind: 'text', tag: 'p', attrs: { class: 'cueflag-transcript-speaker' } });
  });

  it('a stamp: always a plain button, out of the tab order until it roves', () => {
    expect(cleanElement('para', 'button', { class: 'cueflag-transcript-stamp', 'data-t': '4.5', 'aria-label': 'Play from 0:04', type: 'submit', tabindex: '0', form: 'f' }, 'h3'))
      .toEqual({ kind: 'text', tag: 'button', attrs: { type: 'button', class: 'cueflag-transcript-stamp', 'data-t': '4.5', tabindex: '-1', 'aria-label': 'Play from 0:04' } });
  });

  it('a timed piece', () => {
    expect(cleanElement('para', 'span', { class: 'cueflag-seg', 'data-t': '7' }, 'h3'))
      .toEqual({ kind: 'text', tag: 'span', attrs: { class: 'cueflag-seg', 'data-t': '7' } });
  });

  it.each([
    ['a script', 'root', 'script', {}],
    ['an image', 'para', 'img', { src: 'x', onerror: 'alert(1)' }],
    ['a link', 'para', 'a', { href: 'javascript:alert(1)' }],
    ['a paragraph without its class', 'root', 'p', {}],
    ['a paragraph with a bad time', 'root', 'p', { class: 'cueflag-transcript-para', 'data-t': '1;x' }],
    ['a stamp outside a paragraph', 'root', 'button', { class: 'cueflag-transcript-stamp', 'data-t': '1' }],
    ['a piece inside a piece', 'text', 'span', { class: 'cueflag-seg', 'data-t': '1' }],
    ['a paragraph inside a paragraph', 'para', 'p', { class: 'cueflag-transcript-para', 'data-t': '1' }],
    ['an h1 chapter', 'root', 'h1', { class: 'cueflag-transcript-chapter' }],
    ['a segment with an extra class', 'para', 'span', { class: 'cueflag-seg evil', 'data-t': '1' }],
  ] as const)('drops %s', (_name, parent, tag, attrs) => {
    expect(cleanElement(parent, tag, attrs, 'h3')).toBeNull();
  });
});

describe('TranscriptLoader', () => {
  const cfg = (over: Partial<TranscriptConfig> = {}): TranscriptConfig => ({ ...CONFIG, ...over });
  const ok = (body: unknown) => async () => new Response(JSON.stringify(body), { status: 200 });

  it('loads the body from the reference, with the nonce', async () => {
    const fetcher = vi.fn(async (_u: RequestInfo | URL, _i?: RequestInit) => ok({ source: 'json', paragraphs: 2, html: '<p class="cueflag-transcript-para" data-t="0">Hi</p>' })());
    const loader = new TranscriptLoader(cfg(), { fetcher });
    expect(loader.url).toBe('/wp-json/cueflag/v1/transcript/abc_DEF-123');
    const result = await loader.load();
    expect(result).toEqual({ ok: true, html: '<p class="cueflag-transcript-para" data-t="0">Hi</p>', source: 'json' });
    expect(fetcher.mock.calls[0][1]?.headers).toMatchObject({ 'X-WP-Nonce': 'n' });
  });

  it('the reference is encoded into the path', () => {
    expect(new TranscriptLoader(cfg({ ref: 'a/b?c' })).url).toBe('/wp-json/cueflag/v1/transcript/a%2Fb%3Fc');
  });

  it('is single-flight, and keeps a success', async () => {
    const fetcher = vi.fn(ok({ source: 'vtt', html: '<p class="cueflag-transcript-para" data-t="0">x</p>' }));
    const loader = new TranscriptLoader(cfg(), { fetcher });
    const [a, b] = await Promise.all([loader.load(), loader.load()]);
    expect(a).toBe(b);
    await loader.load();
    expect(fetcher).toHaveBeenCalledTimes(1);
  });

  it('tries again after a failure', async () => {
    let n = 0;
    const fetcher = vi.fn(async () => (n++ ? new Response('{"source":"json","html":"<p></p>"}') : new Response('{}', { status: 404 })));
    const loader = new TranscriptLoader(cfg(), { fetcher });
    expect((await loader.load()).ok).toBe(false);
    expect((await loader.load()).ok).toBe(true);
    expect(fetcher).toHaveBeenCalledTimes(2);
  });

  it.each([
    [401, '{}', 'login'], [410, '{}', 'reload'], [403, '{"code":"rest_cookie_invalid_nonce"}', 'reload'],
    [403, '{}', 'denied'], [404, '{}', 'unavailable'], [400, '{}', 'unavailable'], [500, '{}', 'network'],
  ])('HTTP %i %s is %s', async (status, body, kind) => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    const loader = new TranscriptLoader(cfg({ ref: `s${status}${kind}` }), { fetcher: async () => new Response(body, { status }) });
    const result = await loader.load();
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.failure?.kind).toBe(kind);
  });

  it.each([
    ['no html', { source: 'json' }],
    ['html that is not a string', { source: 'json', html: 5 }],
    ['empty html', { source: 'json', html: '  ' }],
    ['not an object', [1, 2]],
  ])('a payload with %s is unavailable', async (_name, body) => {
    const result = await new TranscriptLoader(cfg(), { fetcher: ok(body) }).load();
    expect(result).toEqual({ ok: false, failure: transcriptFailure(I18N, new LoadError('unavailable')) });
  });

  it('a source name it does not know is kept only as a plain word', async () => {
    const html = '<p class="cueflag-transcript-para" data-t="0">x</p>';
    expect(await new TranscriptLoader(cfg(), { fetcher: ok({ source: 'captions', html }) }).load()).toMatchObject({ source: 'captions' });
    expect(await new TranscriptLoader(cfg(), { fetcher: ok({ source: '"><x', html }) }).load()).toMatchObject({ source: 'unknown' });
    expect(await new TranscriptLoader(cfg(), { fetcher: ok({ html }) }).load()).toMatchObject({ source: 'unknown' });
  });

  it('a network failure logs the URL once per page', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const fetcher = async () => { throw new TypeError('offline'); };
    const loader = new TranscriptLoader(cfg({ ref: 'warn-once' }), { fetcher });
    const result = await loader.load();
    await loader.load();
    await new TranscriptLoader(cfg({ ref: 'warn-once' }), { fetcher }).load();
    expect(result).toEqual({ ok: false, failure: { kind: 'network', message: I18N.failed, retry: true, none: false } });
    expect(warn).toHaveBeenCalledTimes(1);
    expect(warn.mock.calls[0].join(' ')).toContain('/wp-json/cueflag/v1/transcript/warn-once');
  });

  it('abort() is silent, and retires the loader', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const fetcher = vi.fn((_u: RequestInfo | URL, init?: RequestInit) => new Promise<Response>((_r, reject) => {
      init?.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    }));
    const loader = new TranscriptLoader(cfg({ ref: 'aborted' }), { fetcher });
    const pending = loader.load();
    loader.abort();
    expect(await pending).toEqual({ ok: false, failure: null });
    expect(await loader.load()).toEqual({ ok: false, failure: null });
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(warn).not.toHaveBeenCalled();
  });

  it('a timeout is a network failure, so it offers Try again', async () => {
    vi.useFakeTimers();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    const fetcher = (_u: RequestInfo | URL, init?: RequestInit) => new Promise<Response>((_r, reject) => {
      init?.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    });
    const loader = new TranscriptLoader(cfg({ ref: 'slow' }), { fetcher, timeoutMs: 1000 });
    const pending = loader.load();
    await vi.advanceTimersByTimeAsync(1000);
    expect(await pending).toMatchObject({ ok: false, failure: { kind: 'network', retry: true } });
  });

  it('uses getJson’s default timeout when none is given', async () => {
    vi.useFakeTimers();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    let signal: AbortSignal | undefined;
    const fetcher = (_u: RequestInfo | URL, init?: RequestInit) => new Promise<Response>((_r, reject) => {
      signal = init?.signal ?? undefined;
      signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    });
    const pending = new TranscriptLoader(cfg({ ref: 'default-timeout' }), { fetcher }).load();
    await vi.advanceTimersByTimeAsync(19_999);
    expect(signal?.aborted).toBe(false);
    await vi.advanceTimersByTimeAsync(1);
    expect(signal?.aborted).toBe(true);
    expect(await pending).toMatchObject({ ok: false, failure: { kind: 'network' } });
  });
});
