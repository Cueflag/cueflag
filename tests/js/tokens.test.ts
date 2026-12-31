import { describe, expect, it, vi } from 'vitest';
import { MIN_TTL, NONCE_RETRY_MS, bunnyUrl, isExpired, isStale, leadSeconds, parseTokens, refreshAt, refreshTokens, requestTokens, retryDelay, withBunnyToken, withToken, type Tokens } from '../../src/lib/tokens';
import { LoadError } from '../../src/lib/load';
import signedSource from '../../src/lib/signed.ts?raw';
import tokensSource from '../../src/lib/tokens.ts?raw';

const jwt = (n = 1) => `eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJhYmMiLCJuIjo${n}fQ.c2lnbmF0dXJl-_${n}`;
const good = { video: jwt(1), thumbnail: jwt(2), storyboard: jwt(3), exp: 1_000_000 + 14_400, ttl: 14_400 };

describe('parseTokens', () => {
  it('reads the server shape, and only its fields', () => {
    expect(parseTokens({ ...good, extra: 'x' })).toEqual(good);
  });
  it('accepts an empty storyboard (live), and only the storyboard empty', () => {
    expect(parseTokens({ ...good, storyboard: '' })).toEqual({ ...good, storyboard: '' });
    expect(parseTokens({ ...good, video: '' })).toBeNull();
    expect(parseTokens({ ...good, thumbnail: '' })).toBeNull();
  });
  it.each([
    ['null', null], ['a string', 'x'], ['an array', [good]], ['a number', 1],
    ['no video', { ...good, video: undefined }],
    ['no thumbnail', { ...good, thumbnail: undefined }],
    ['no storyboard', { ...good, storyboard: undefined }],
    ['no exp', { ...good, exp: undefined }],
    ['no ttl', { ...good, ttl: undefined }],
    ['a video that is not a JWT', { ...good, video: 'abc' }],
    ['a JWT with four parts', { ...good, video: `${jwt()}.x` }],
    ['a JWT with a query in it', { ...good, video: `${jwt()}&x=1` }],
    ['a JWT with padding', { ...good, video: `${jwt()}=` }],
    ['a JWT with a newline', { ...good, video: `${jwt()}\n` }],
    ['a JWT that is far too long', { ...good, video: `${'a'.repeat(8193)}.b.c` }],
    ['a numeric token', { ...good, video: 5 }],
    ['a string exp', { ...good, exp: String(good.exp) }],
    ['a fractional exp', { ...good, exp: 1.5 }],
    ['a zero ttl', { ...good, ttl: 0 }],
    ['a negative ttl', { ...good, ttl: -300 }],
    ['an unsafe exp', { ...good, exp: 2 ** 60 }],
    ['an exp not after its ttl', { ...good, exp: 300, ttl: 300 }],
  ])('refuses %s', (_name, raw) => expect(parseTokens(raw)).toBeNull());
  it('refuses a lifetime shorter than the server\'s shortest (Tokens::MIN_TTL, 5 minutes)', () => {
    expect(MIN_TTL).toBe(300);
    for (const ttl of [1, 30, 31, 299]) expect(parseTokens({ ...good, ttl }), String(ttl)).toBeNull();
    expect(parseTokens({ ...good, ttl: 300 })).toEqual({ ...good, ttl: 300 });
  });
});

describe('lead, refresh and expiry', () => {
  it('leads by a fifth of the lifetime, between 30 s and 10 min', () => {
    expect(leadSeconds(300)).toBe(60);
    expect(leadSeconds(14_400)).toBe(600);
    expect(leadSeconds(21_600)).toBe(600);
    expect(leadSeconds(100)).toBe(30);
    expect(leadSeconds(1_001)).toBe(200);
  });
  it('refreshes at exp minus the lead', () => {
    expect(refreshAt(good)).toBe(good.exp - 600);
  });
  it('is stale from the refresh time, and expired from exp', () => {
    const at = refreshAt(good);
    expect(isStale(good, at - 1)).toBe(false);
    expect(isStale(good, at)).toBe(true);
    expect(isExpired(good, good.exp - 1)).toBe(false);
    expect(isExpired(good, good.exp)).toBe(true);
    expect(isStale(good, good.exp + 1)).toBe(true);
  });
});

describe('withToken', () => {
  const old = jwt(1);
  const next = jwt(9);
  it('replaces the token on the master playlist URL, the one hls.js request that carries one', () => {
    expect(withToken(`https://stream.mux.com/abc.m3u8?token=${old}`, next)).toBe(`https://stream.mux.com/abc.m3u8?token=${next}`);
  });
  it('keeps every other byte of the URL as it was', () => {
    const url = `https://stream.mux.com/abc.m3u8?redundant_streams=a,b&x=d%2Ce~f*g&token=${old}&y=a%20b+c#frag`;
    expect(withToken(url, next)).toBe(url.replace(old, next));
  });
  it('replaces every token parameter, however it was spelled', () => {
    expect(withToken(`https://stream.mux.com/a.m3u8?token=${old}&%74oken=x&token`, next))
      .toBe(`https://stream.mux.com/a.m3u8?token=${next}&token=${next}&token=${next}`);
  });
  it.each([
    ['a host that is not Mux', `https://stream.example.com/abc.m3u8?token=${old}`],
    ['a host that only ends in mux.com', `https://evilmux.com/abc.m3u8?token=${old}`],
    ['another Mux host (images go through source, not hls.js)', `https://image.mux.com/abc/storyboard.vtt?token=${old}`],
    ['the bare mux.com', `https://mux.com/x?token=${old}`],
    ['a Mux-signed rendition', `https://manifest-gcp-us-east1-vop1.fastly.mux.com/abc/rendition.m3u8?cdn=fastly&expires=1&skid=k&signature=s&token=${old}`],
    ['a stream host one level down', `https://x.stream.mux.com/abc.m3u8?token=${old}`],
    ['the stream host with a port', `https://stream.mux.com:8443/abc.m3u8?token=${old}`],
    ['the stream host with credentials', `https://u:p@stream.mux.com/abc.m3u8?token=${old}`],
    ['a Mux name under another host', `https://stream.mux.com.example.com/abc.m3u8?token=${old}`],
    ['http', `http://stream.mux.com/abc.m3u8?token=${old}`],
    ['no token', 'https://stream.mux.com/abc.m3u8'],
    ['another parameter only', 'https://chunk.mux.com/x.ts?skid=1&tokens=2&xtoken=3'],
    ['the same token', `https://stream.mux.com/abc.m3u8?token=${next}`],
    ['an unparseable URL', 'not a url'],
    ['a relative URL', `/abc.m3u8?token=${old}`],
  ])('leaves alone %s', (_name, url) => expect(withToken(url, next)).toBe(url));
  it('never puts a token that is not a JWT into a URL', () => {
    const url = `https://stream.mux.com/abc.m3u8?token=${old}`;
    expect(withToken(url, '')).toBe(url);
    expect(withToken(url, 'a&b=c')).toBe(url);
    expect(withToken(url, `${next}#x`)).toBe(url);
  });
});

describe('retryDelay', () => {
  it('backs off 5, 10, 20, 40, then 60 s', () => {
    expect([0, 1, 2, 3, 4, 5, 30].map(retryDelay)).toEqual([5, 10, 20, 40, 60, 60, 60]);
    expect(retryDelay(-1)).toBe(5);
  });
});

describe('Bunny tokens', () => {
  const uuid = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
  const id = `vz-1/${uuid}`;
  const token = (c: string, exp = 1_000_000 + 14_400, video = uuid) => `bcdn_token=HS256-${c.repeat(43)}&token_path=%2F${video}%2F&expires=${exp}`;
  const old = token('a');
  const next = token('b');
  const at = (t: string, path = 'playlist.m3u8') => `https://vz-1.b-cdn.net/${t}/${uuid}/${path}`;

  it('parse only as Bunny\'s, whole, ending when the token says', () => {
    const raw = { video: old, thumbnail: '', storyboard: '', exp: 1_014_400, ttl: 14_400 };
    expect(parseTokens(raw, 'bunny')).toEqual(raw);
    expect(parseTokens(raw)).toBeNull();
    expect(parseTokens(good, 'bunny')).toBeNull();
    expect(parseTokens({ ...raw, exp: 1_014_401 }, 'bunny')).toBeNull();
    expect(parseTokens({ ...raw, thumbnail: old }, 'bunny')).toBeNull();
    expect(parseTokens({ ...raw, video: `${old}/../x` }, 'bunny')).toBeNull();
  });
  it('make the playlist\'s address, for their own video only', () => {
    expect(bunnyUrl(id, old)).toBe(at(old));
    expect(bunnyUrl(id, token('a', 1_014_400, uuid.replace('eb1c', 'eb1d')))).toBe('');
    expect(bunnyUrl(uuid, old)).toBe('');
    expect(bunnyUrl(id, '')).toBe('');
  });
  it('move every request of the video to the newest token', () => {
    for (const path of ['playlist.m3u8', '720p/video.m3u8', '720p/video12.ts', '720p/video12.ts?x=1']) {
      expect(withBunnyToken(at(old, path), id, next)).toBe(at(next, path));
    }
  });
  it.each([
    ['another host', at(old).replace('vz-1.', 'vz-2.')],
    ['a host that only starts the same', at(old).replace('.net/', '.net.evil.example/')],
    ['an address without a token', `https://vz-1.b-cdn.net/${uuid}/playlist.m3u8`],
    ['another video', at(old).replace(`/${uuid}/`, '/00000000-0000-0000-0000-000000000000/')],
    ['nothing but a host', 'https://vz-1.b-cdn.net/'],
  ])('leave alone %s', (_name, url) => expect(withBunnyToken(url, id, next)).toBe(url));
  it('leave the request alone when the new token is not one', () => {
    expect(withBunnyToken(at(old), id, 'x')).toBe(at(old));
  });
  it('are asked for as Bunny\'s', async () => {
    const answer = { video: old, thumbnail: '', storyboard: '', exp: 1_014_400, ttl: 14_400 };
    const fetcher = vi.fn(async () => new Response(JSON.stringify(answer), { headers: { 'content-type': 'application/json' } }));
    await expect(requestTokens('/t/', 'abc', '', { fetcher, provider: 'bunny' })).resolves.toEqual(answer);
    await expect(requestTokens('/t/', 'abc', '', { fetcher })).rejects.toMatchObject({ kind: 'unavailable' });
  });
});

describe('requestTokens', () => {
  const ref = 'R'.repeat(60);
  const ok = (body: unknown) => new Response(JSON.stringify(body), { status: 200 });

  it('GETs the same-origin route with the reference in its path, the nonce, and no redirects', async () => {
    const fetcher = vi.fn().mockImplementation(async () => ok(good));
    await expect(requestTokens('/wp-json/cueflag/v1/token/', 'a/b?c', 'n0nce', { fetcher })).resolves.toEqual(good);
    const [url, init] = fetcher.mock.calls[0];
    expect(url).toBe('/wp-json/cueflag/v1/token/a%2Fb%3Fc');
    expect(init).toMatchObject({ credentials: 'same-origin', redirect: 'error', headers: { 'X-WP-Nonce': 'n0nce' } });
  });
  it('refuses an endpoint off this host before sending anything', async () => {
    for (const endpoint of ['https://evil.example/t/', '//evil.example/t/', '/\t/evil.example/', '', 'relative/']) {
      const fetcher = vi.fn();
      await expect(requestTokens(endpoint, ref, 'n0nce', { fetcher })).rejects.toMatchObject({ kind: 'unavailable' });
      expect(fetcher).not.toHaveBeenCalled();
    }
    const fetcher = vi.fn();
    await expect(requestTokens('/t/', '', 'n0nce', { fetcher })).rejects.toMatchObject({ kind: 'unavailable' });
    expect(fetcher).not.toHaveBeenCalled();
  });
  it('reports the route\'s failures as getJson classifies them', async () => {
    const cases: Array<[number, string, string]> = [
      [401, 'cueflag_login', 'login'], [403, 'cueflag_denied', 'denied'], [410, 'cueflag_bad_ref', 'reload'],
      [403, 'rest_cookie_invalid_nonce', 'reload'], [404, 'cueflag_not_signed', 'unavailable'], [500, 'cueflag_no_signer', 'network'],
    ];
    for (const [status, code, kind] of cases) {
      const fetcher = vi.fn().mockImplementation(async () => new Response(JSON.stringify({ code }), { status }));
      await expect(requestTokens('/t/', ref, '', { fetcher })).rejects.toMatchObject({ kind });
    }
  });
  it('treats an answer that is not tokens as unavailable', async () => {
    const fetcher = vi.fn().mockImplementation(async () => ok({ ...good, video: 'nope' }));
    await expect(requestTokens('/t/', ref, '', { fetcher })).rejects.toMatchObject({ kind: 'unavailable' });
  });
});

describe('refreshTokens', () => {
  const ref = 'R'.repeat(60);
  const ok = () => new Response(JSON.stringify(good), { status: 200 });
  const badNonce = () => new Response(JSON.stringify({ code: 'rest_cookie_invalid_nonce' }), { status: 403 });
  const nonceOf = (fetcher: ReturnType<typeof vi.fn>, call: number) => (fetcher.mock.calls[call][1] as RequestInit & { headers: Record<string, string> }).headers['X-WP-Nonce'];

  it('uses the page\'s nonce off FluentCommunity, and reports a refused one as reload with no retry', async () => {
    const fetcher = vi.fn().mockImplementation(async () => badNonce());
    await expect(refreshTokens('/t/', ref, 'page', { fetcher })).rejects.toMatchObject({ kind: 'reload', code: 'rest_cookie_invalid_nonce' });
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(nonceOf(fetcher, 0)).toBe('page');
  });
  it('prefers FluentCommunity\'s live nonce, and after a refused one asks FC to renew, waits, and tries once more', async () => {
    let live = 'old';
    const renew = vi.fn(() => { live = 'new'; });
    const wait = vi.fn().mockResolvedValue(undefined);
    const fetcher = vi.fn().mockImplementationOnce(async () => badNonce()).mockImplementation(async () => ok());
    await expect(refreshTokens('/t/', ref, 'page', { fetcher, liveNonce: () => live, renew, wait })).resolves.toEqual(good);
    expect(renew).toHaveBeenCalledTimes(1);
    expect(wait.mock.calls[0][0]).toBe(NONCE_RETRY_MS);
    expect([nonceOf(fetcher, 0), nonceOf(fetcher, 1)]).toEqual(['old', 'new']);
  });
  it('retries only once, and only for a refused nonce', async () => {
    let live = 'a';
    const renew = vi.fn(() => { live += 'a'; });
    const wait = vi.fn().mockResolvedValue(undefined);
    const twice = vi.fn().mockImplementation(async () => badNonce());
    await expect(refreshTokens('/t/', ref, 'page', { fetcher: twice, liveNonce: () => live, renew, wait })).rejects.toMatchObject({ kind: 'reload' });
    expect(twice).toHaveBeenCalledTimes(2);
    expect(renew).toHaveBeenCalledTimes(1);
    const gone = vi.fn().mockImplementation(async () => new Response(JSON.stringify({ code: 'cueflag_bad_ref' }), { status: 410 }));
    await expect(refreshTokens('/t/', ref, 'page', { fetcher: gone, liveNonce: () => 'n', renew, wait })).rejects.toMatchObject({ kind: 'reload' });
    expect(gone).toHaveBeenCalledTimes(1);
    expect(renew).toHaveBeenCalledTimes(1);
  });
  it('does not retry with the nonce that was just refused: FC renewed nothing', async () => {
    const wait = vi.fn().mockResolvedValue(undefined);
    const fetcher = vi.fn().mockImplementation(async () => badNonce());
    await expect(refreshTokens('/t/', ref, 'page', { fetcher, liveNonce: () => 'same', renew: () => {}, wait })).rejects.toMatchObject({ kind: 'reload' });
    expect(fetcher).toHaveBeenCalledTimes(1);
    // The page's nonce was refused while FC had none; FC then has one, the same string: still not retried.
    const fallback = vi.fn().mockImplementation(async () => badNonce());
    let live = '';
    await expect(refreshTokens('/t/', ref, 'page', { fetcher: fallback, liveNonce: () => live, renew: () => { live = 'page'; }, wait })).rejects.toMatchObject({ kind: 'reload' });
    expect(fallback).toHaveBeenCalledTimes(1);
  });
  it('falls back to the page\'s nonce while FC has none, and gives up when it still has none after renewing', async () => {
    const fetcher = vi.fn().mockImplementation(async () => badNonce());
    const wait = vi.fn().mockResolvedValue(undefined);
    await expect(refreshTokens('/t/', ref, 'page', { fetcher, liveNonce: () => '', renew: () => {}, wait })).rejects.toBeInstanceOf(LoadError);
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(nonceOf(fetcher, 0)).toBe('page');
  });
  it('waits with the caller\'s signal: an abort during the wait is aborted', async () => {
    const controller = new AbortController();
    const fetcher = vi.fn().mockImplementation(async () => badNonce());
    const pending = refreshTokens('/t/', ref, '', { fetcher, signal: controller.signal, liveNonce: () => 'n', renew: () => controller.abort() });
    await expect(pending).rejects.toMatchObject({ kind: 'aborted' });
    expect(fetcher).toHaveBeenCalledTimes(1);
  });
});

describe('with a real RS256 JWT (WebCrypto, a throwaway key made here)', () => {
  const b64url = (bytes: ArrayBuffer | Uint8Array) =>
    btoa(String.fromCharCode(...(bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  async function sign(payload: object): Promise<string> {
    const { privateKey } = await crypto.subtle.generateKey(
      { name: 'RSASSA-PKCS1-v1_5', modulusLength: 2048, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-256' },
      false,
      ['sign', 'verify'],
    );
    const head = b64url(new TextEncoder().encode(JSON.stringify({ alg: 'RS256', typ: 'JWT', kid: 'throwaway' })));
    const body = b64url(new TextEncoder().encode(JSON.stringify(payload)));
    const signature = await crypto.subtle.sign('RSASSA-PKCS1-v1_5', privateKey, new TextEncoder().encode(`${head}.${body}`));
    return `${head}.${body}.${b64url(signature)}`;
  }

  it('accepts it, and times come from the server\'s exp and ttl, never from inside the token', async () => {
    // The token says it expires in 1970: the helpers must not read it.
    const video = await sign({ sub: 'abc', aud: 'v', exp: 1 });
    const thumbnail = await sign({ sub: 'abc', aud: 't', exp: 1 });
    const t = parseTokens({ video, thumbnail, storyboard: '', exp: 2_000_000_000, ttl: 21_600 }) as Tokens;
    expect(t).not.toBeNull();
    expect(t.video).toBe(video);
    expect(refreshAt(t)).toBe(2_000_000_000 - 600);
    expect(isExpired(t, 1_999_999_999)).toBe(false);
    expect(withToken(`https://stream.mux.com/abc.m3u8?token=${thumbnail}`, video)).toBe(`https://stream.mux.com/abc.m3u8?token=${video}`);
  });
});

describe('the signed-playback sources', () => {
  it('never log or print anything (tokens must not reach a console)', () => {
    for (const [file, source] of [['tokens.ts', tokensSource], ['signed.ts', signedSource]]) {
      expect(source.length, file).toBeGreaterThan(1000);
      expect(source, file).not.toMatch(/\bconsole\.|\balert\(|\bdocument\b|setAttribute|innerHTML/);
    }
  });
});
