import { lastAtOrBefore } from './chapters';

export interface Cue { start: number; end: number; text: string }
export interface SearchIndex { readonly cues: readonly Cue[]; readonly haystack: string; readonly offsets: readonly number[] }

/** Lower case, no diacritics, compatibility forms folded, straight quotes and hyphens, single spaces. */
export function normalize(text: string): string {
  return text
    .normalize('NFKD')
    .replace(/[\p{M}\p{Cf}]+/gu, '')
    .toLowerCase()
    .replace(/ς/g, 'σ')
    .replace(/[‘’‛′]/g, "'")
    .replace(/[“”‟″]/g, '"')
    .replace(/[‐-―−]/g, '-')
    .replace(/\s+/gu, ' ')
    .trim();
}

/**
 * Each cue's normalized text, as parseCues() computed it while checking the cue, so buildIndex()
 * doesn't normalize it again. Keyed by the cue object, so the cues themselves stay plain.
 */
const normalized = new WeakMap<Cue, { source: string; text: string }>();

/** All cues' normalized text in one string, so a phrase can match across a cue boundary. */
export function buildIndex(cues: readonly Cue[]): SearchIndex {
  const offsets: number[] = [];
  let haystack = '';
  for (const cue of cues) {
    if (offsets.length) haystack += ' ';
    offsets.push(haystack.length);
    const known = normalized.get(cue);
    normalized.delete(cue); // read once: the index's haystack holds it from here on
    haystack += known !== undefined && known.source === cue.text ? known.text : normalize(cue.text);
  }
  return { cues, haystack, offsets };
}

/**
 * Indexes of the cues where the query starts, in order, each once, at most `limit`. To tell
 * "exactly `limit` matches" from "more", pass `limit + 1` and compare the count with `limit`.
 */
export function findMatches(index: SearchIndex, query: string, { min = 2, limit = 500 } = {}): number[] {
  const q = normalize(query);
  const hits: number[] = [];
  if (q.length < min) return hits;
  for (let at = index.haystack.indexOf(q); at !== -1 && hits.length < limit; at = index.haystack.indexOf(q, at + q.length)) {
    const i = lastAtOrBefore(index.offsets, at); // the last cue starting at or before `at`
    if (hits[hits.length - 1] !== i) hits.push(i);
  }
  return hits;
}

/**
 * The match to go to. From the current match while the playhead is still within 3 s of its start;
 * otherwise from the playhead: next starts after it, previous starts more than 1 s before it.
 * Wraps around. -1 with no matches.
 */
export function stepFrom(starts: readonly number[], current: number, time: number, dir: 1 | -1): number {
  const n = starts.length;
  if (!n) return -1;
  if (current >= 0 && current < n && Math.abs(time - starts[current]) < 3) return (current + dir + n) % n;
  if (dir === 1) {
    const i = starts.findIndex((s) => s > time + 0.25);
    return i === -1 ? 0 : i;
  }
  for (let i = n - 1; i >= 0; i--) if (starts[i] < time - 1) return i;
  return n - 1;
}

/** "3 of 12": the match at or before the playhead, 1-based; 0 before the first. */
export const matchPosition = (starts: readonly number[], time: number): number => lastAtOrBefore(starts, time + 0.25) + 1;

/** The /cues payload's rows, checked: [start, end, text], end never before start. */
export function parseCues(payload: unknown): Cue[] {
  const rows = (payload as { cues?: unknown })?.cues;
  if (!Array.isArray(rows)) return [];
  const out: Cue[] = [];
  // Cues of nothing but marks or format characters would put a double space between neighbours.
  for (const row of rows.slice(0, 50_000)) {
    if (!Array.isArray(row)) continue;
    const [start, end, text] = row as unknown[];
    if (typeof start !== 'number' || typeof end !== 'number' || !Number.isFinite(start) || !Number.isFinite(end) || start < 0) continue;
    if (typeof text !== 'string') continue;
    const norm = normalize(text);
    if (norm === '') continue;
    const cue = { start, end: Math.max(start, end), text };
    normalized.set(cue, { source: text, text: norm });
    out.push(cue);
  }
  // Stable (Array.prototype.sort is, in ES2019+), so equal starts keep their order.
  return out.sort((a, b) => a.start - b.start);
}
