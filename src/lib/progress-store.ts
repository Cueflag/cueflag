/**
 * The browser's own progress (design §6 "Progress", R5): one localStorage value per site and
 * account, `{ entries: { [mediaKey]: Entry } }`, so a visitor's progress and each member's never mix
 * (the visitor's key ends in "v"; a member's in their opaque account hash). A visitor's entries are
 * never uploaded or moved when they log in (plan Q6): the keys differ, so a login finds nothing.
 *
 * Every storage call is inside a try: blocked, full or throwing storage falls back to a map in
 * memory for the page, and playback carries on. Position, duration and ranges are deciseconds.
 */
import { MAX_DS, bound, union, type Range } from './progress';

export interface Entry {
  /** Where to resume, ds (0 after the end). */
  pos: number;
  /** The video's duration as last known, ds; 0 for unknown. */
  dur: number;
  /** What was watched, ds: this browser's and the server's, joined and bounded. */
  ranges: Range[];
  /** The server's version this entry was last synced at, or null for never. */
  base: number | null;
  /** Something here the server doesn't have yet. */
  dirty: boolean;
  /** The browser's clock when this was written: only for evicting the oldest, never sent or compared with the server. */
  at: number;
}

/** At most this many entries per key; the oldest `at` is evicted first. */
export const MAX_ENTRIES = 200;

export const storageKey = (site: string, account: string): string => `cueflag:progress:${site}:${account === '' ? 'v' : account}`;

type Entries = Record<string, Entry>;

/** What the page holds when storage failed: the whole value for each key, shared by every store on the page. */
const memory = new Map<string, Entries>();

/** For tests: forget what a failed storage left in memory. */
export const resetMemory = (): void => memory.clear();

const own = (o: object, k: string): boolean => Object.prototype.hasOwnProperty.call(o, k);
const natural = (v: unknown, max = MAX_DS): v is number => typeof v === 'number' && Number.isInteger(v) && v >= 0 && v <= max;

/** One stored entry, or null when it isn't one: numbers and ranges checked, ranges bounded. */
function sanitize(raw: unknown): Entry | null {
  if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) return null;
  const e = raw as Record<string, unknown>;
  if (!natural(e.pos) || !natural(e.dur)) return null;
  const ranges = bound(union(Array.isArray(e.ranges) ? (e.ranges as Range[]) : []));
  return {
    pos: e.pos,
    dur: e.dur,
    ranges,
    base: natural(e.base, Number.MAX_SAFE_INTEGER) ? e.base : null,
    dirty: e.dirty === true,
    at: typeof e.at === 'number' && Number.isFinite(e.at) ? e.at : 0,
  };
}

function parse(text: string | null): Entries {
  const out: Entries = Object.create(null) as Entries;
  if (!text) return out;
  let value: unknown;
  try { value = JSON.parse(text); } catch { return out; }
  const entries = typeof value === 'object' && value !== null ? (value as { entries?: unknown }).entries : null;
  if (typeof entries !== 'object' || entries === null || Array.isArray(entries)) return out;
  for (const key of Object.keys(entries)) {
    const entry = sanitize((entries as Record<string, unknown>)[key]);
    if (entry) out[key] = entry;
  }
  return out;
}

export interface ProgressStoreOptions {
  site: string;
  /** The member's account hash, '' for a visitor. */
  account: string;
  /** localStorage, or null; may throw (blocked storage throws on access). */
  storage?: () => Storage | null;
  now?: () => number;
}

const defaultStorage = (): Storage | null => globalThis.localStorage ?? null;

export class ProgressStore {
  readonly key: string;
  readonly #storage: () => Storage | null;
  readonly #now: () => number;

  constructor({ site, account, storage = defaultStorage, now = Date.now }: ProgressStoreOptions) {
    this.key = storageKey(site, account);
    this.#storage = storage;
    this.#now = now;
  }

  /** What the page saved for this video, or null. */
  get(media: string): Entry | null {
    const entries = this.#read();
    return own(entries, media) ? { ...entries[media]!, ranges: [...entries[media]!.ranges] } : null;
  }

  /** Saves `entry` for this video, stamped now, evicting the oldest entries past MAX_ENTRIES. */
  set(media: string, entry: Entry): void {
    const entries = this.#read();
    entries[media] = { ...entry, ranges: bound(union(entry.ranges)), at: this.#now() };
    const keys = Object.keys(entries);
    if (keys.length > MAX_ENTRIES) {
      keys.sort((a, b) => entries[a]!.at - entries[b]!.at);
      for (const key of keys.slice(0, keys.length - MAX_ENTRIES)) delete entries[key];
    }
    this.#write(entries);
  }

  remove(media: string): void {
    const entries = this.#read();
    delete entries[media];
    this.#write(entries);
  }

  #read(): Entries {
    const kept = memory.get(this.key);
    if (kept) return kept; // storage failed once: this page's truth is in memory
    try {
      return parse(this.#storage()?.getItem(this.key) ?? null);
    } catch {
      return this.#fallback(Object.create(null) as Entries);
    }
  }

  #write(entries: Entries): void {
    if (memory.has(this.key)) { memory.set(this.key, entries); return; }
    try {
      const storage = this.#storage();
      if (!storage) throw new Error('no storage');
      storage.setItem(this.key, JSON.stringify({ entries }));
    } catch {
      this.#fallback(entries);
    }
  }

  #fallback(entries: Entries): Entries {
    memory.set(this.key, entries);
    return entries;
  }
}
