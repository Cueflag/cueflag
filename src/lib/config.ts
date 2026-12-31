import { sameHost } from './same-host';
import { bunnyUrl, parseTokens, type SignedProvider, type Tokens } from './tokens';

export interface Chapter { startTime: number; text: string }

/** The notices a signed player can show, localised by PHP. */
export interface SignedStrings { expired: string; denied: string; login: string; reload: string }

/**
 * A signed player's config (Render::signed_config()). `endpoint` and `ref` are both set or both ''
 * (nothing to refresh with: the tokens play until they expire); `nonce` is '' for a visitor.
 */
export interface SignedConfig {
  provider: SignedProvider;
  /** A Mux playback ID, or a Bunny video as "<zone>/<video>". */
  playbackId: string;
  tokens: Tokens;
  endpoint: string;
  ref: string;
  nonce: string;
  i18n: SignedStrings;
}

/** The strings of the resume chip (localised by PHP). `resumed` holds `%s` for the time. */
export interface ProgressStrings { resumed: string; startOver: string }

/**
 * Progress and resume (Render::progress_local() and the server half). `account` and `site` key the
 * browser's store; `endpoint`, `ref` and `nonce` are all set (a member whose reference could be
 * sealed and whose table is ready) or all ''. A visitor has an `account` of '' and never syncs.
 * `resume` is present, and false, only for a player whose resume is off but whose seconds watched an
 * integration needs (FluentCommunity's seconds mode): it syncs, and never seeks or shows the chip.
 */
export interface ProgressConfig {
  account: string;
  site: string;
  endpoint: string;
  ref: string;
  nonce: string;
  i18n: ProgressStrings;
  resume?: false;
}

/** The mini player's title bar text (localised by PHP). */
export interface StickyStrings { back: string; close: string }

/** Present only when the sticky mini player is on for this player. */
export interface StickyConfig { i18n: StickyStrings }

/**
 * Where to get captions for the menu when the stream doesn't bring them (Render::captions_track()).
 * `own`: they are the author's file, always added; else only for a stream that turns out to have none.
 */
export interface CaptionsTrackConfig { endpoint: string; ref: string; nonce: string; label: string; own: boolean }

export interface CueflagConfig {
  chapters: Chapter[];
  captionsDefault: boolean;
  backToStart: boolean;
  pauseOthers: boolean;
  /** The player's accessible name when the title it shows is empty (localised by PHP). */
  label: string;
  /** A live stream (mode="live"). */
  live: boolean;
  /** Signed playback, or null: unsigned, or a signed config that didn't parse (then no source at all). */
  signed: SignedConfig | null;
  /** Starts by itself, muted, once in view (elements/autoplay.ts). */
  autoplay: boolean;
  /** Starts again at its end. Never live. */
  loop: boolean;
  /** Resume and progress, or null: switched off (the setting, or live). */
  progress: ProgressConfig | null;
  /** The sticky mini player, or null: off for this player. */
  sticky: StickyConfig | null;
  /** Start with the speed and captions this viewer chose before (elements/viewer-choices.ts). */
  remember: boolean;
  /** Mux Data waits for consent (R9): inserted only once `Cueflag.analytics(true)` or its equivalents say so. */
  muxDataConsent: boolean;
  /** Captions to load into the menu, or null: the stream has its own, or there are none. */
  captionsTrack: CaptionsTrackConfig | null;
}

export const DEFAULTS: CueflagConfig = Object.freeze({
  chapters: [],
  captionsDefault: true,
  backToStart: true,
  pauseOthers: true,
  label: 'Video',
  live: false,
  autoplay: false,
  loop: false,
  signed: null,
  progress: null,
  sticky: null,
  remember: false,
  muxDataConsent: false,
  captionsTrack: null,
}) as CueflagConfig;

const SIGNED_STRINGS: SignedStrings = Object.freeze({
  expired: 'Session expired. Reload the page to keep watching.',
  denied: 'This video isn’t available to you any more.',
  login: 'Log in again to keep watching.',
  reload: 'Reload',
});
const PROGRESS_STRINGS: ProgressStrings = Object.freeze({ resumed: 'Resumed at %s', startOver: 'Start over' });
const STICKY_STRINGS: StickyStrings = Object.freeze({ back: 'Back to video', close: 'Close mini player' });
const SITE_KEY = /^[0-9a-f]{8}$/;
const ACCOUNT_KEY = /^(?:[0-9a-f]{16})?$/;
/** A Mux playback ID, as Media and the token route accept it. */
const PLAYBACK_ID = /^[A-Za-z0-9]{1,128}$/;
/** A sealed reference: URL-safe base64, unpadded, at most Ref::MAX_LENGTH characters. */
const REF = /^[A-Za-z0-9_-]{40,2048}$/;

const flag = (v: unknown, fallback: boolean) => (typeof v === 'boolean' ? v : fallback);

/** Only a plain JSON object counts: `null`, arrays and scalars fall back to the defaults. */
const isRecord = (v: unknown): v is Record<string, unknown> =>
  typeof v === 'object' && v !== null && !Array.isArray(v);

function parseJson(json: string | null | undefined): Record<string, unknown> {
  if (!json) return {};
  try {
    const value: unknown = JSON.parse(json);
    return isRecord(value) ? value : {};
  } catch {
    return {};
  }
}

const isChapter = (c: unknown): c is Chapter =>
  isRecord(c) &&
  typeof c.startTime === 'number' && Number.isFinite(c.startTime) && c.startTime >= 0 &&
  typeof c.text === 'string' && c.text.trim() !== '';

const text = (v: unknown, fallback: string): string => (typeof v === 'string' && v.trim() !== '' ? v : fallback);

/**
 * The `signed` config, strictly: anything wrong with the playback ID or the tokens gives null, and
 * the player gets no source (Video.js shows its error) rather than an unsigned URL (R2). An endpoint
 * off this host, or a reference that isn't one, drops both: the tokens still play to their expiry.
 */
function parseSigned(raw: unknown): SignedConfig | null {
  if (!isRecord(raw) || !isRecord(raw.tokens)) return null;
  const { playbackId, endpoint, ref, nonce, i18n } = raw;
  const provider = raw.provider ?? 'mux';
  if (provider !== 'mux' && provider !== 'bunny') return null;
  if (typeof playbackId !== 'string' || (provider === 'mux' && !PLAYBACK_ID.test(playbackId))) return null;
  const { video, thumbnail, storyboard } = raw.tokens;
  const tokens = parseTokens({ video, thumbnail, storyboard, exp: raw.exp, ttl: raw.ttl }, provider);
  if (!tokens || (provider === 'bunny' && !bunnyUrl(playbackId, tokens.video))) return null;
  const refreshable = typeof endpoint === 'string' && sameHost(endpoint) && typeof ref === 'string' && REF.test(ref);
  const strings = isRecord(i18n) ? i18n : {};
  return {
    provider,
    playbackId,
    tokens,
    endpoint: refreshable ? endpoint : '',
    ref: refreshable ? ref : '',
    nonce: typeof nonce === 'string' ? nonce : '',
    i18n: {
      expired: text(strings.expired, SIGNED_STRINGS.expired),
      denied: text(strings.denied, SIGNED_STRINGS.denied),
      login: text(strings.login, SIGNED_STRINGS.login),
      reload: text(strings.reload, SIGNED_STRINGS.reload),
    },
  };
}

/**
 * The `progress` config. A site or account that isn't what PHP prints drops progress altogether (a
 * store key must be exactly that). The server half needs a member, an endpoint on this host and a
 * reference; any gap in it leaves progress local, as a visitor's is.
 */
function parseProgress(raw: unknown): ProgressConfig | null {
  if (!isRecord(raw)) return null;
  const { site, account, endpoint, ref, nonce, i18n, resume } = raw;
  if (typeof site !== 'string' || !SITE_KEY.test(site) || typeof account !== 'string' || !ACCOUNT_KEY.test(account)) return null;
  const server = account !== '' && typeof endpoint === 'string' && sameHost(endpoint) && typeof ref === 'string' && REF.test(ref);
  const strings = isRecord(i18n) ? i18n : {};
  return {
    account,
    site,
    endpoint: server ? (endpoint as string) : '',
    ref: server ? (ref as string) : '',
    nonce: server && typeof nonce === 'string' ? nonce : '',
    i18n: {
      resumed: typeof strings.resumed === 'string' && /%(?:1\$)?s/.test(strings.resumed) ? strings.resumed : PROGRESS_STRINGS.resumed,
      startOver: text(strings.startOver, PROGRESS_STRINGS.startOver),
    },
    // Only an explicit false turns resume off: anything else is Phase 2's default, on.
    ...(resume === false ? { resume: false as const } : {}),
  };
}

/** The `captionsTrack` config: null unless its endpoint is on this host and its reference is one. */
function parseCaptionsTrack(raw: unknown): CaptionsTrackConfig | null {
  if (!isRecord(raw)) return null;
  const { endpoint, ref, nonce, label, own } = raw;
  if (typeof endpoint !== 'string' || !sameHost(endpoint) || typeof ref !== 'string' || !REF.test(ref)) return null;
  return { endpoint, ref, nonce: typeof nonce === 'string' ? nonce : '', label: text(label, 'Captions'), own: own === true };
}

/** The `sticky` config: an object (even an empty one) means on; its strings fall back to English. */
function parseSticky(raw: unknown): StickyConfig | null {
  if (!isRecord(raw)) return null;
  const strings = isRecord(raw.i18n) ? raw.i18n : {};
  return { i18n: { back: text(strings.back, STICKY_STRINGS.back), close: text(strings.close, STICKY_STRINGS.close) } };
}

/**
 * Reads the server's JSON config. Always returns a new object with its own
 * `chapters` array, so callers may mutate it without touching `DEFAULTS`.
 */
export function parseConfig(json: string | null | undefined): CueflagConfig {
  const raw = parseJson(json);
  const chapters = (Array.isArray(raw.chapters) ? raw.chapters : [])
    .filter(isChapter)
    .map(({ startTime, text }) => ({ startTime, text }))
    .sort((a, b) => a.startTime - b.startTime);
  return {
    chapters,
    captionsDefault: flag(raw.captionsDefault, DEFAULTS.captionsDefault),
    backToStart: flag(raw.backToStart, DEFAULTS.backToStart),
    pauseOthers: flag(raw.pauseOthers, DEFAULTS.pauseOthers),
    label: text(raw.label, DEFAULTS.label),
    live: flag(raw.live, DEFAULTS.live),
    autoplay: flag(raw.autoplay, DEFAULTS.autoplay),
    loop: flag(raw.loop, DEFAULTS.loop),
    signed: parseSigned(raw.signed),
    progress: parseProgress(raw.progress),
    sticky: parseSticky(raw.sticky),
    remember: flag(raw.remember, DEFAULTS.remember),
    muxDataConsent: flag(raw.muxDataConsent, DEFAULTS.muxDataConsent),
    captionsTrack: parseCaptionsTrack(raw.captionsTrack),
  };
}
