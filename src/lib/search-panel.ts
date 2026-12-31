import { buildIndex, findMatches, matchPosition, normalize, parseCues, stepFrom, type Cue, type SearchIndex } from './search';
import { getJson, LoadError, type GetJsonOptions } from './load';
import { sameHost } from './same-host';

/** The search panel's config, from SearchView.php. */
export interface SearchConfig {
  /** Root-relative REST base, ending in "/": the reference is appended. */
  endpoint: string;
  ref: string;
  /** Members only: a visitor sends none (a stale one would be refused). */
  nonce: string;
  min: number;
  limit: number;
  i18n: Record<string, string>;
}

/** Decision 42: at least 2 characters, at most 500 markers. */
const MIN = 2;
const LIMIT = 500;

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const whole = (v: unknown): v is number => typeof v === 'number' && Number.isInteger(v);

/** The longest minimum query a config may ask for. */
const MAX_MIN = 50;

/**
 * The config, or null when it can't be used: then the element hides its toggle rather than offer
 * a search that can't work. The endpoint must stay on this page's host: root-relative, with no
 * backslash or control character anywhere (the URL parser drops tabs and newlines and reads `\`
 * as `/`, so `/\t/evil.example/` is `//evil.example/`), and, in a browser, resolving to this
 * page's origin. The string is kept as it was sent.
 */
export function parseSearchConfig(text: string | null | undefined): SearchConfig | null {
  let raw: unknown;
  try { raw = JSON.parse(text ?? ''); } catch { return null; }
  if (!isRecord(raw)) return null;
  const { endpoint, ref, nonce, min, limit, i18n } = raw;
  if (typeof endpoint !== 'string' || !sameHost(endpoint)) return null;
  if (typeof ref !== 'string' || ref === '') return null;
  const strings: Record<string, string> = {};
  if (isRecord(i18n)) for (const [k, v] of Object.entries(i18n)) if (typeof v === 'string') strings[k] = v;
  return {
    endpoint,
    ref,
    nonce: typeof nonce === 'string' ? nonce : '',
    min: whole(min) ? Math.min(MAX_MIN, Math.max(1, min)) : MIN,
    limit: whole(limit) && limit > 0 ? Math.min(limit, LIMIT) : LIMIT,
    i18n: strings,
  };
}

/**
 * Fills a translated template as PHP's sprintf does for the forms our strings use: `%d` and `%s`
 * in order, `%1$d` / `%2$s` by position, and `%%` as a literal percent sign. A placeholder with
 * no value stays as it is.
 */
export function fill(template: string, ...values: (number | string)[]): string {
  let next = 0;
  return template.replace(/%%|%(?:(\d+)\$)?[ds]/g, (match, pos?: string) => {
    if (match === '%%') return '%';
    const v = values[pos ? Number(pos) - 1 : next++];
    return v === undefined ? match : String(v);
  });
}

/** "No matches", "1 match", "12 matches" or "More than 500 matches" (decision 46: singular and plural templates). */
export function countMessage(i18n: Record<string, string>, count: number, more: boolean, limit: number): string {
  if (more) return fill(i18n.more ?? '%d+', limit);
  if (count === 0) return i18n.none ?? '0';
  return fill((count === 1 ? i18n.one : undefined) ?? i18n.many ?? '%d', count);
}

/** The visible counter: "3/12", "0/12" before the first match, "7/500+" when there are more. */
export const visibleCount = (position: number, count: number, more: boolean): string => `${position}/${count}${more ? '+' : ''}`;

/** `findMatches()` was asked for `limit + 1`: keep `limit`, and say whether there were more. */
export function limitMatches(hits: readonly number[], limit: number): { matches: number[]; more: boolean } {
  return { matches: hits.slice(0, limit), more: hits.length > limit };
}

/** What to tell the reader about a failed load: never nothing, except for our own abort. */
export function failureMessage(i18n: Record<string, string>, error: unknown): string | null {
  const kind = error instanceof LoadError ? error.kind : 'unavailable';
  if (kind === 'aborted') return null;
  return i18n[kind] ?? i18n.unavailable ?? 'Search isn’t available for this video.';
}

/** Markers closer than this share of the slider are drawn as one. */
const MERGE_SHARE = 1 / 400;

/**
 * The marker track's cues for these matches: one range per match, at least 0.5 s long (decision
 * 43), clamped to the duration, with matches past it dropped. Nothing until the duration is known.
 * Matches that start together, or so close that their markers would touch, become one range, so
 * even 500 matches draw at most a few hundred elements (markers are decoration: the count and the
 * announcements carry the meaning).
 */
export function markerRanges(cues: readonly Cue[], hits: readonly number[], duration: number): { startTime: number; endTime: number }[] {
  if (!Number.isFinite(duration) || duration <= 0) return [];
  const gap = duration * MERGE_SHARE;
  const ranges = hits
    .map((i) => cues[i])
    .filter((c): c is Cue => !!c && c.start < duration)
    .map((c) => ({ startTime: c.start, endTime: Math.min(duration, Math.max(c.end, c.start + 0.5)) }))
    .sort((a, b) => a.startTime - b.startTime);
  const out: { startTime: number; endTime: number }[] = [];
  for (const r of ranges) {
    const last = out[out.length - 1];
    if (last && r.startTime <= last.endTime + gap) last.endTime = Math.max(last.endTime, r.endTime);
    else out.push({ ...r });
  }
  return out;
}

export type IndexResult =
  | { ok: true; index: SearchIndex; source: string }
  /** `message` is null for an abort: nothing to announce. */
  | { ok: false; message: string | null };

const warned = new Set<string>();

/**
 * Loads a player's search index from /cueflag/v1/cues/{ref}: lazily, once (concurrent calls share
 * one request), and again after a failure. `abort()` (the element disconnecting) cuts off the
 * request silently and retires the loader. A network failure (which includes a timeout, and a
 * /wp-json/ that redirects) logs its URL once per page, so an admin can spot it.
 */
export class IndexLoader {
  readonly #config: SearchConfig;
  readonly #options: Pick<GetJsonOptions, 'fetcher' | 'timeoutMs'>;
  readonly #abort = new AbortController();
  #pending: Promise<IndexResult> | null = null;
  #done: IndexResult | null = null;

  constructor(config: SearchConfig, options: Pick<GetJsonOptions, 'fetcher' | 'timeoutMs'> = {}) {
    this.#config = config;
    this.#options = options;
  }

  get url(): string { return this.#config.endpoint + encodeURIComponent(this.#config.ref); }

  /** The index, if it has loaded. */
  get index(): SearchIndex | null { return this.#done?.ok ? this.#done.index : null; }

  load(): Promise<IndexResult> {
    if (this.#done) return Promise.resolve(this.#done);
    if (this.#abort.signal.aborted) return Promise.resolve({ ok: false, message: null });
    this.#pending ??= this.#fetch().then((result) => {
      this.#pending = null;
      if (result.ok) this.#done = result; // failures aren't kept: the next call tries again
      return result;
    });
    return this.#pending;
  }

  abort(): void { this.#abort.abort(); }

  async #fetch(): Promise<IndexResult> {
    const url = this.url;
    try {
      const payload = await getJson(url, this.#config.nonce, { ...this.#options, signal: this.#abort.signal });
      const cues = parseCues(payload);
      if (!cues.length) return { ok: false, message: failureMessage(this.#config.i18n, new LoadError('unavailable')) };
      const source = (payload as { source?: unknown }).source;
      return { ok: true, index: buildIndex(cues), source: typeof source === 'string' ? source : 'none' };
    } catch (e: unknown) {
      if (this.#abort.signal.aborted) return { ok: false, message: null };
      if (e instanceof LoadError && e.kind === 'network' && !warned.has(url)) {
        warned.add(url);
        console.warn('Cueflag: search could not load', url);
      }
      return { ok: false, message: failureMessage(this.#config.i18n, e) };
    }
  }
}

/** Quiet time before a query runs, and before its count is announced (R8: never per keystroke). */
export const RUN_DELAY = 250;
export const SAY_DELAY = 700;
/** Steps closer together than this go on from the last step's match, not the playhead. */
export const CHAIN_WINDOW = 1000;

export interface SessionHooks {
  /** The matches changed: redraw the markers and the counter. */
  changed(): void;
  /** Put this in the status region. */
  say(text: string): void;
  /** Seek there and play, in this task (the caller's user gesture). */
  seek(time: number): void;
}

/**
 * The search panel's state, without the DOM: the query, its matches, and when to announce what.
 * Typing runs the query after 250 ms quiet and announces the count once after 700 ms quiet. A
 * query typed before the index arrives runs when it does. Stepping (Enter, Previous, Next) runs a
 * pending query at once, seeks, and announces the position instead of the count.
 */
export class SearchSession {
  readonly #config: SearchConfig;
  readonly #hooks: SessionHooks;
  #index: SearchIndex | null = null;
  #query = '';
  #ran: string | null = null;
  #matches: number[] = [];
  #starts: number[] = [];
  #more = false;
  #current = -1;
  #runTimer: ReturnType<typeof setTimeout> | undefined;
  #sayTimer: ReturnType<typeof setTimeout> | undefined;
  /** The count is due to be announced as soon as the query has run. */
  #sayDue = false;
  /** The query whose count (or a position in it) was last announced. */
  #answered: string | null = null;
  /** When the last step was taken (Date.now()), and the playhead it saw, to chain steps from it. */
  #steppedAt = -Infinity;
  #steppedFrom = NaN;

  constructor(config: SearchConfig, hooks: SessionHooks) {
    this.#config = config;
    this.#hooks = hooks;
  }

  get query(): string { return this.#query; }
  get matches(): readonly number[] { return this.#matches; }
  /** Each match's start time, ascending. */
  get starts(): readonly number[] { return this.#starts; }
  get more(): boolean { return this.#more; }
  get index(): SearchIndex | null { return this.#index; }

  setIndex(index: SearchIndex): void {
    this.#index = index;
    if (this.#query !== this.#ran && this.#runTimer === undefined) this.#run();
  }

  input(query: string): void {
    this.#query = query;
    clearTimeout(this.#runTimer);
    clearTimeout(this.#sayTimer);
    this.#sayDue = false;
    this.#runTimer = setTimeout(() => { this.#runTimer = undefined; this.#run(); }, RUN_DELAY);
    this.#sayTimer = setTimeout(() => {
      this.#sayTimer = undefined;
      if (this.#ran === this.#query) this.#sayCount();
      else this.#sayDue = true; // still waiting for the index
    }, SAY_DELAY);
  }

  /**
   * Go to the next (1) or previous (-1) match from the playhead. Pass -Infinity (or 0) before the
   * first play. Returns false when there's none, after announcing the count.
   *
   * A step within a second of the last one, or with the playhead where the last step saw it, goes
   * on from the match it went to: until our seek lands the playhead hasn't moved (on a player
   * that hasn't loaded yet it stays 0 until the metadata arrives, which can take more than a
   * second), so quick Enters would otherwise all go to the same match. Any other seek (the
   * viewer's own, even one still in progress) moves the playhead, and the step goes from there.
   */
  step(dir: 1 | -1, time: number): boolean {
    if (this.#runTimer !== undefined) {
      clearTimeout(this.#runTimer);
      this.#runTimer = undefined;
      this.#run();
    }
    clearTimeout(this.#sayTimer);
    this.#sayTimer = undefined;
    this.#sayDue = false;
    if (!this.#starts.length) {
      // Enter on a query with no matches still answers: "No matches" (once the query has run).
      if (this.#ran === this.#query) this.#sayCount();
      return false;
    }
    // At the start (or before the first play), from before everything: stepFrom()'s 0.25 s
    // look-ahead would otherwise skip a first match that starts right at the playhead.
    const n = this.#starts.length;
    const from = time > 0 && Number.isFinite(time) ? time : -Infinity;
    const chained = this.#current >= 0 && this.#current < n &&
      (from === this.#steppedFrom || Date.now() - this.#steppedAt < CHAIN_WINDOW);
    this.#current = chained ? (this.#current + dir + n) % n : stepFrom(this.#starts, this.#current, from, dir);
    this.#steppedAt = Date.now();
    this.#steppedFrom = from;
    this.#answered = this.#query;
    this.#hooks.seek(this.#starts[this.#current]);
    this.#hooks.say(fill(this.#config.i18n.position ?? '%1$d / %2$d', this.#current + 1, this.#starts.length));
    return true;
  }

  /** The visible counter for this playhead: "3/12". Empty when there's nothing to count. */
  counter(time: number): string {
    if (this.#ran === null || normalize(this.#ran).length < this.#config.min) return '';
    return visibleCount(matchPosition(this.#starts, Number.isFinite(time) ? time : 0), this.#starts.length, this.#more);
  }

  /** Forget the query and its matches (closing the panel). */
  clear(): void {
    clearTimeout(this.#runTimer);
    clearTimeout(this.#sayTimer);
    this.#runTimer = this.#sayTimer = undefined;
    this.#sayDue = false;
    this.#query = '';
    this.#answered = null;
    this.#steppedAt = -Infinity;
    this.#steppedFrom = NaN;
    this.#set(null, [], false);
  }

  /**
   * Pick up after dispose() (the element reconnected): run the query if it was still waiting to,
   * and announce its count if that was still due. A query that had run and been announced is left
   * alone: a DOM move mustn't repeat "62 matches", or lose the current match.
   */
  resume(): void {
    if (this.#runTimer !== undefined || this.#sayTimer !== undefined) return; // not disposed
    if (this.#ran !== this.#query) {
      this.input(this.#query);
    } else if (this.#answered !== this.#query) {
      this.#sayTimer = setTimeout(() => { this.#sayTimer = undefined; this.#sayCount(); }, SAY_DELAY);
    }
  }

  /** Stop the timers (disconnecting). */
  dispose(): void {
    clearTimeout(this.#runTimer);
    clearTimeout(this.#sayTimer);
    this.#runTimer = this.#sayTimer = undefined;
  }

  #run(): void {
    const index = this.#index;
    if (!index) return; // runs when the index arrives
    const { min, limit } = this.#config;
    const { matches, more } = limitMatches(findMatches(index, this.#query, { min, limit: limit + 1 }), limit);
    this.#set(this.#query, matches, more);
    if (this.#sayDue) {
      this.#sayDue = false;
      this.#sayCount();
    }
  }

  #set(ran: string | null, matches: number[], more: boolean): void {
    this.#ran = ran;
    this.#matches = matches;
    this.#starts = matches.map((i) => this.#index?.cues[i]?.start ?? 0);
    this.#more = more;
    this.#current = -1;
    this.#hooks.changed();
  }

  #sayCount(): void {
    this.#answered = this.#query;
    if (normalize(this.#query).length < this.#config.min) return; // too short to have searched
    this.#hooks.say(countMessage(this.#config.i18n, this.#matches.length, this.#more, this.#config.limit));
  }
}
