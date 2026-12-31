import { getJson, LoadError, type GetJsonOptions, type LoadFailure } from './load';
import { sameHost } from './same-host';

/** How a transcript loads (Render::transcript_load()). */
export type LoadMode = 'open' | 'visible' | 'eager';

/** The transcript's config, from TranscriptView::shell(). */
export interface TranscriptConfig {
  /** Root-relative REST base, ending in "/": the reference is appended. '' for eager. */
  endpoint: string;
  /** '' for eager: its words are already in the page. */
  ref: string;
  /** Members only: a visitor sends none (a stale one would be refused). */
  nonce: string;
  /** The chapter headings' level: the REST body comes as h3. */
  heading: 'h2' | 'h3' | 'h4';
  i18n: Record<string, string>;
}

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

function heading(v: unknown): TranscriptConfig['heading'] {
  const h = typeof v === 'string' ? v.trim().toLowerCase() : '';
  return h === 'h2' || h === 'h4' ? h : 'h3';
}

/**
 * The config, or null when a transcript that has to load can't: then the element hides itself
 * rather than offer a toggle that can't work. The endpoint must stay on this host (sameHost()).
 * An eager transcript's words are already in the page, so it needs neither endpoint nor reference,
 * and a broken config only costs it its strings.
 */
export function parseTranscriptConfig(text: string | null | undefined, load: LoadMode): TranscriptConfig | null {
  let raw: unknown;
  try { raw = JSON.parse(text ?? ''); } catch { raw = null; }
  const eager = load === 'eager';
  if (!isRecord(raw)) return eager ? { endpoint: '', ref: '', nonce: '', heading: 'h3', i18n: {} } : null;
  const { endpoint, ref, nonce, i18n } = raw;
  const strings: Record<string, string> = {};
  if (isRecord(i18n)) for (const [k, v] of Object.entries(i18n)) if (typeof v === 'string') strings[k] = v;
  const okEndpoint = typeof endpoint === 'string' && sameHost(endpoint) ? endpoint : '';
  const okRef = typeof ref === 'string' ? ref : '';
  if (!eager && (okEndpoint === '' || okRef === '')) return null;
  return {
    endpoint: okEndpoint,
    ref: okRef,
    nonce: typeof nonce === 'string' ? nonce : '',
    heading: heading(raw.heading),
    i18n: strings,
  };
}

export interface Failure {
  kind: Exclude<LoadFailure, 'aborted'>;
  /** What the status region says. */
  message: string;
  /** Show "Try again": the failure may pass (a timeout, the network, a busy server). */
  retry: boolean;
  /** There's no transcript (404/400): say so and hide the toggle (decision 47). */
  none: boolean;
}

const FAILED = 'The transcript couldn’t be loaded.';
const NONE = 'This video has no transcript.';

/**
 * What to tell the reader about a failed load; null for our own abort, which says nothing.
 * Render sends `none` for "no transcript" and `failed` for the rest, so `unavailable` reads
 * `none`, and a kind with no string of its own falls back to `unavailable`, then `failed`.
 */
export function transcriptFailure(i18n: Record<string, string>, error: unknown): Failure | null {
  const kind = error instanceof LoadError ? error.kind : 'unavailable';
  if (kind === 'aborted') return null;
  let message: string;
  if (kind === 'unavailable') message = i18n.unavailable ?? i18n.none ?? NONE;
  else if (kind === 'network') message = i18n.network ?? i18n.failed ?? FAILED;
  else message = i18n[kind] ?? i18n.unavailable ?? i18n.failed ?? FAILED;
  return { kind, message, retry: kind === 'network' || kind === 'busy', none: kind === 'unavailable' };
}

/** localStorage key for the Auto-scroll checkbox (decision 52): per viewer, per browser. */
export const FOLLOW_KEY = 'cueflag-follow';

interface KeyValue { getItem(key: string): string | null; setItem(key: string, value: string): void }

/** The same for the "Highlight words" checkbox. */
export const HIGHLIGHT_KEY = 'cueflag-highlight';

export type Choice = typeof FOLLOW_KEY | typeof HIGHLIGHT_KEY;

/** On unless this browser remembered "off". Storage that throws or isn't there reads as on. */
export function readChoice(storage: KeyValue | null | undefined, key: Choice): boolean {
  try { return storage?.getItem(key) !== '0'; } catch { return true; }
}

export function writeChoice(storage: KeyValue | null | undefined, key: Choice, on: boolean): void {
  try { storage?.setItem(key, on ? '1' : '0'); } catch { /* private mode: not remembered */ }
}

/** A data-t: plain non-negative seconds, as TranscriptView::t() prints them; else null. */
export function seconds(text: string | null | undefined): number | null {
  if (typeof text !== 'string' || !/^\d+(?:\.\d+)?$/.test(text)) return null;
  const n = Number(text);
  return Number.isFinite(n) ? n : null;
}

/** The items with a time, in time order (stable), and their times. */
export function byTime<T>(items: readonly T[], timeOf: (item: T) => number | null): { items: T[]; starts: number[] } {
  const timed = items
    .map((item, i) => ({ item, i, t: timeOf(item) }))
    .filter((x): x is { item: T; i: number; t: number } => x.t !== null)
    .sort((a, b) => a.t - b.t || a.i - b.i);
  return { items: timed.map((x) => x.item), starts: timed.map((x) => x.t) };
}

/** Where an element sits in the body: what it may hold. */
export type Slot = 'root' | 'para' | 'text';

export interface Clean { kind: Slot; tag: string; attrs: Record<string, string> }

/**
 * The REST body rebuilt from an allow-list of exactly what TranscriptView::body() prints. The
 * server escapes every word (decision 39); this is the second line: anything else, or anything in
 * the wrong place, is dropped with what it holds, and only these attributes are copied. Text is
 * always text. Chapter headings take the configured level.
 */
export function cleanElement(parent: Slot, tag: string, attrs: Readonly<Record<string, string>>, level: TranscriptConfig['heading']): Clean | null {
  const cls = attrs.class ?? '';
  const t = seconds(attrs['data-t']);
  if (parent === 'root') {
    if ((tag === 'h2' || tag === 'h3' || tag === 'h4') && cls === 'cueflag-transcript-chapter') return { kind: 'text', tag: level, attrs: { class: cls } };
    if (tag === 'p' && cls === 'cueflag-transcript-speaker') return { kind: 'text', tag: 'p', attrs: { class: cls } };
    if (tag === 'p' && cls === 'cueflag-transcript-para' && t !== null) return { kind: 'para', tag: 'p', attrs: { class: cls, 'data-t': attrs['data-t'] } };
    return null;
  }
  if (parent === 'para') {
    if (tag === 'span' && cls === 'cueflag-seg' && t !== null) return { kind: 'text', tag: 'span', attrs: { class: cls, 'data-t': attrs['data-t'] } };
    if (tag === 'button' && cls === 'cueflag-transcript-stamp' && t !== null) {
      return {
        kind: 'text', tag: 'button',
        attrs: { type: 'button', class: cls, 'data-t': attrs['data-t'], tabindex: '-1', 'aria-label': attrs['aria-label'] ?? '' },
      };
    }
  }
  return null;
}

export type TranscriptResult =
  | { ok: true; html: string; source: string }
  /** `failure` is null for an abort: nothing to say. */
  | { ok: false; failure: Failure | null };

const warned = new Set<string>();

/**
 * Loads a transcript's body from /cueflag/v1/transcript/{ref}: once (concurrent calls share one
 * request), and again after a failure. `abort()` (the element disconnecting) cuts it off silently
 * and retires the loader. A network failure (a timeout, the network, a /wp-json/ that redirects)
 * logs its URL once per page, so an admin can spot it. getJson's own timeout applies.
 */
export class TranscriptLoader {
  readonly #config: TranscriptConfig;
  readonly #options: Pick<GetJsonOptions, 'fetcher' | 'timeoutMs'>;
  readonly #abort = new AbortController();
  #pending: Promise<TranscriptResult> | null = null;
  #done: TranscriptResult | null = null;

  constructor(config: TranscriptConfig, options: Pick<GetJsonOptions, 'fetcher' | 'timeoutMs'> = {}) {
    this.#config = config;
    this.#options = options;
  }

  get url(): string { return this.#config.endpoint + encodeURIComponent(this.#config.ref); }

  get pending(): boolean { return this.#pending !== null; }

  load(): Promise<TranscriptResult> {
    if (this.#done) return Promise.resolve(this.#done);
    if (this.#abort.signal.aborted) return Promise.resolve({ ok: false, failure: null });
    this.#pending ??= this.#fetch().then((result) => {
      this.#pending = null;
      if (result.ok) this.#done = result; // failures aren't kept: the next call tries again
      return result;
    });
    return this.#pending;
  }

  abort(): void { this.#abort.abort(); }

  async #fetch(): Promise<TranscriptResult> {
    const url = this.url;
    const i18n = this.#config.i18n;
    try {
      const payload = await getJson(url, this.#config.nonce, { ...this.#options, signal: this.#abort.signal });
      if (this.#abort.signal.aborted) return { ok: false, failure: null };
      const html = isRecord(payload) ? payload.html : undefined;
      if (typeof html !== 'string' || html.trim() === '') return { ok: false, failure: transcriptFailure(i18n, new LoadError('unavailable')) };
      const source = isRecord(payload) && typeof payload.source === 'string' && /^[a-z]{1,16}$/.test(payload.source) ? payload.source : 'unknown';
      return { ok: true, html, source };
    } catch (e: unknown) {
      if (this.#abort.signal.aborted) return { ok: false, failure: null };
      if (e instanceof LoadError && e.kind === 'network' && !warned.has(url)) {
        warned.add(url);
        console.warn('Cueflag: the transcript could not load', url);
      }
      return { ok: false, failure: transcriptFailure(i18n, e) };
    }
  }
}
