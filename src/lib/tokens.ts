import { getJson, LoadError, type GetJsonOptions } from './load';
import { sameHost } from './same-host';

/**
 * Signed-playback tokens as the server issues them (Tokens::issue(), the token route, and the
 * player's `signed` config). Times are Unix seconds on the server's clock: `exp` is when all three
 * stop working, `ttl` how long they were issued for, so `exp - ttl` is when they were minted.
 *
 * Tokens are secrets with a short life. Nothing here logs them, puts them in the DOM, or sends them
 * anywhere but a stream.mux.com URL that already carries one (withToken()), or, for Bunny, an address
 * in the video's own folder on its own pull zone (bunnyUrl(), withBunnyToken()).
 *
 * Mux has a token per audience. Bunny has one, which opens the video's whole folder: it is `video`,
 * and the other two are ''.
 */
export type SignedProvider = 'mux' | 'bunny';
export interface Tokens { video: string; thumbnail: string; storyboard: string; exp: number; ttl: number }

/** A compact JWS: three base64url parts, nothing else (no padding, query or whitespace), of a sane length. */
const JWT = /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/;
const MAX_JWT = 8192;
const isJwt = (v: unknown): v is string => typeof v === 'string' && v.length <= MAX_JWT && JWT.test(v);
/** Bunny's directory token as the path segment that goes before the video's folder (Bunny\Signer::token()). */
const UUID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
const BUNNY_TOKEN = new RegExp(`^bcdn_token=HS256-[A-Za-z0-9_-]{43}&token_path=%2F(${UUID})%2F&expires=([1-9][0-9]{0,15})$`);
/** A Bunny video as Media names it: its pull zone and its ID. */
export const BUNNY_ID = new RegExp(`^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)/(${UUID})$`);
const positiveInt = (v: unknown): v is number => typeof v === 'number' && Number.isSafeInteger(v) && v > 0;
/** The shortest lifetime the server issues (Tokens::MIN_TTL): anything shorter isn't its answer. */
export const MIN_TTL = 300;

/**
 * The route's or the config's tokens, or null for anything else. Only the storyboard may be ''
 * (live), and the lifetime is at least MIN_TTL, so a refresh is never due within seconds of the last.
 */
export function parseTokens(raw: unknown, provider: SignedProvider = 'mux'): Tokens | null {
  if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) return null;
  const { video, thumbnail, storyboard, exp, ttl } = raw as Record<string, unknown>;
  if (!positiveInt(exp) || !positiveInt(ttl) || ttl < MIN_TTL || exp <= ttl) return null;
  if (provider === 'bunny') {
    // The token says itself when it ends: a lifetime that isn't its own would refresh too late.
    const bunny = typeof video === 'string' ? BUNNY_TOKEN.exec(video) : null;
    return bunny && Number(bunny[2]) === exp && thumbnail === '' && storyboard === '' ? { video: video as string, thumbnail, storyboard, exp, ttl } : null;
  }
  if (!isJwt(video) || !isJwt(thumbnail) || !(storyboard === '' || isJwt(storyboard))) return null;
  return { video, thumbnail, storyboard: storyboard as string, exp, ttl };
}

/** How long before expiry to refresh: a fifth of the lifetime, between 30 s and 10 min (Phase 4 plan, Q3). */
export const leadSeconds = (ttl: number): number => Math.min(600, Math.max(30, Math.floor(ttl / 5)));
/** When to fetch new tokens, in server seconds. */
export const refreshAt = (t: Tokens): number => t.exp - leadSeconds(t.ttl);
export const isStale = (t: Tokens, nowSec: number): boolean => nowSec >= refreshAt(t);
export const isExpired = (t: Tokens, nowSec: number): boolean => nowSec >= t.exp;

/** The one host whose hls.js requests carry a `token`: the master playlist's. */
const STREAM_HOST = 'stream.mux.com';

function paramName(pair: string): string {
  const raw = pair.split('=', 1)[0].replace(/\+/g, ' ');
  try { return decodeURIComponent(raw); } catch { return raw; }
}

/**
 * `url` with its `token` query parameter set to `token`, for a request hls.js is about to make
 * (Phase 4 plan, Q6). Best effort, and only ever the master playlist: Mux signs the rendition and
 * subtitle playlist URLs in it itself (no `token`; they stop working at the token's `exp`), and its
 * segments carry their own signatures. So this can't keep playback going past the applied token's
 * expiry: the state machine swaps the source before then (signed.ts). It only makes a master
 * playlist request hls.js repeats on its own (a retry after an error) use the newest token.
 *
 * Only HTTPS on exactly stream.mux.com (no port, no credentials), only when the URL already
 * carries a token, and only with a token that is a JWT. Every other byte of the URL is kept as it
 * was. Anything else comes back unchanged, the same string.
 */
export function withToken(url: string, token: string): string {
  if (!isJwt(token)) return url;
  let u: URL;
  try { u = new URL(url); } catch { return url; }
  if (u.protocol !== 'https:' || u.hostname !== STREAM_HOST || u.port !== '' || u.username !== '' || u.password !== '') return url;
  if (!u.searchParams.has('token')) return url;
  const q = url.indexOf('?');
  const hash = url.indexOf('#', q);
  const end = hash === -1 ? url.length : hash;
  const pairs = url.slice(q + 1, end).split('&');
  const replaced = pairs.map((pair) => (paramName(pair) === 'token' ? `token=${token}` : pair));
  if (replaced.every((pair, i) => pair === pairs[i])) return url;
  return `${url.slice(0, q + 1)}${replaced.join('&')}${url.slice(end)}`;
}

/**
 * The playlist of a private Bunny video ("<zone>/<video>") behind its token, or '' when the token is
 * another video's: never an address without a token.
 */
export function bunnyUrl(id: string, token: string): string {
  const video = BUNNY_ID.exec(id);
  const signed = BUNNY_TOKEN.exec(token);
  return video && signed && signed[1] === video[2] ? `https://${video[1]}.b-cdn.net/${token}/${video[2]}/playlist.m3u8` : '';
}

/**
 * `url` with its Bunny token replaced by `token`, for a request hls.js is about to make. The token is
 * in the path, so every playlist and segment of the video carries the one its playlist was loaded
 * with; this moves them all to the newest. Only an address in that video's own folder that already
 * carries a token; anything else comes back unchanged, the same string.
 */
export function withBunnyToken(url: string, id: string, token: string): string {
  const master = bunnyUrl(id, token);
  const video = BUNNY_ID.exec(id);
  if (!master || !video) return url;
  const origin = `https://${video[1]}.b-cdn.net/`;
  if (!url.startsWith(origin)) return url;
  const rest = url.slice(origin.length);
  const slash = rest.indexOf('/');
  if (slash === -1 || BUNNY_TOKEN.exec(rest.slice(0, slash))?.[1] !== video[2] || !rest.startsWith(`${video[2]}/`, slash + 1)) return url;
  return origin + token + rest.slice(slash);
}

/** Seconds to wait before retry `n` (0-based) of a failed refresh: 5, 10, 20, 40, then 60. */
export const retryDelay = (n: number): number => Math.min(60, 5 * 2 ** Math.max(0, n));

/**
 * New tokens from the token route (`GET <endpoint><ref>`), through getJson(): same-origin
 * credentials, the nonce for members, no redirects, a busy answer retried once. The endpoint is
 * checked again here (sameHost()): the reference and nonce never leave this site. Rejects with a
 * LoadError: the route's own failures as classify() reads them, and 'unavailable' for a missing
 * endpoint or reference, or an answer that isn't tokens.
 */
export async function requestTokens(endpoint: string, ref: string, nonce: string, options: GetJsonOptions & { provider?: SignedProvider } = {}): Promise<Tokens> {
  const { provider, ...request } = options;
  if (!endpoint || !ref || !sameHost(endpoint)) throw new LoadError('unavailable');
  const tokens = parseTokens(await getJson(endpoint + encodeURIComponent(ref), nonce, request), provider);
  if (!tokens) throw new LoadError('unavailable');
  return tokens;
}

/** WordPress refused the X-WP-Nonce: an old one, or a session that has changed since. */
export const NONCE_CODE = 'rest_cookie_invalid_nonce';
/** How long FluentCommunity gets to renew its REST nonce before the one retry (as src/fc/lesson.ts). */
export const NONCE_RETRY_MS = 3000;

export interface RefreshOptions extends GetJsonOptions {
  /** Whose tokens the answer must hold (default Mux). */
  provider?: SignedProvider;
  /**
   * FluentCommunity's live REST nonce, '' for none. Given only on an FC portal page: FC renews its
   * nonce in its SPA, so the newest is read for each request and the page's own is the fallback.
   */
  liveNonce?: () => string;
  /** Asks FluentCommunity for a new nonce (its fcom_renew_rest_nonce event). */
  renew?: () => void;
  /** Waits `ms`, rejecting with LoadError('aborted') when `signal` aborts. */
  wait?: (ms: number, signal?: AbortSignal) => Promise<void>;
}

function delay(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) return reject(new LoadError('aborted'));
    const done = () => { signal?.removeEventListener('abort', stop); resolve(); };
    const timer = setTimeout(done, ms);
    const stop = () => { clearTimeout(timer); reject(new LoadError('aborted')); };
    signal?.addEventListener('abort', stop, { once: true });
  });
}

/**
 * New tokens for a signed player: requestTokens() with the newest nonce. On a FluentCommunity page
 * a refused nonce is retried once, as Phase 3's lesson completion does: FC is asked to renew its
 * nonce, and after NONCE_RETRY_MS the request goes again with FC's new one, if it has one. Anywhere
 * else, or when the retry fails too, the failure is the caller's ('reload' for a refused nonce).
 */
export async function refreshTokens(endpoint: string, ref: string, nonce: string, options: RefreshOptions = {}): Promise<Tokens> {
  const { liveNonce, renew, wait = delay, ...request } = options;
  const first = liveNonce?.() || nonce;
  try {
    return await requestTokens(endpoint, ref, first, request);
  } catch (error) {
    if (!(error instanceof LoadError) || error.code !== NONCE_CODE || !liveNonce || !renew) throw error;
    renew();
    await wait(NONCE_RETRY_MS, request.signal);
    const renewed = liveNonce();
    if (!renewed || renewed === first) throw error; // FC renewed nothing: the same nonce fails the same way
    return requestTokens(endpoint, ref, renewed, request);
  }
}
