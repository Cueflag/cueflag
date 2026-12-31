/**
 * Watched ranges and the sampler behind them (design §6 "Progress"). Pure: no DOM, no storage.
 *
 * Ranges are `[start, end)` pairs of integer deciseconds (ds), the unit the server keeps. union,
 * clip, length, added, take, bound, toDs, resumePosition and reached mirror Cueflag\Progress\Ranges
 * and Policy, and tests/fixtures/progress-parity.json holds both sides to the same cases. `parse`
 * and `merge` are the server's alone.
 *
 * Every step errs toward crediting less: a gap, even of 1 ds, is never filled, bound() only drops,
 * and anything malformed is skipped.
 */

export type Range = readonly [number, number];

/** At most this many ranges are kept or sent (after union). */
export const MAX_RANGES = 100;
/** The longest video the server credits: 12 h in ds. Larger numbers are refused as noise. */
export const MAX_DS = 432_000;
/** 2^53 - 1: the largest integer both PHP floats and JavaScript numbers hold exactly. */
const MAX_SAFE = Number.MAX_SAFE_INTEGER;
/** The saved position becomes 0 at this percentage of the duration (Policy::COMPLETE_PERCENT). */
export const COMPLETE_PERCENT = 95;
/** A sample may step this many seconds, times the playback rate, and still be playing, not a seek. */
export const MAX_STEP_S = 1.5;

/**
 * Seconds → ds: round half up of seconds × 10 (JavaScript's Math.round and PHP's round() agree for
 * non-negative numbers). Only a finite, non-negative number; never a string or a boolean. Null
 * otherwise, or past 2^53 - 1.
 */
export function toDs(seconds: unknown): number | null {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) return null;
  const ds = Math.round(seconds * 10);
  return ds <= MAX_SAFE ? ds : null;
}

const isRange = (r: unknown): r is Range =>
  Array.isArray(r) && r.length === 2 && Number.isInteger(r[0]) && Number.isInteger(r[1]);

const valid = (ranges: readonly unknown[]): Range[] => ranges.filter(isRange).map((r) => [r[0], r[1]] as const);

const compare = (a: Range, b: Range): number => a[0] - b[0] || a[1] - b[1];

/** Sorted and merged: only ranges that overlap or touch join. Starts below 0 are raised to 0; empties are dropped. */
export function union(...lists: readonly (readonly Range[])[]): Range[] {
  const all = valid(lists.flat()).map(([s, e]) => [Math.max(0, s), e] as const).filter(([s, e]) => s < e).sort(compare);
  const out: [number, number][] = [];
  for (const [start, end] of all) {
    const last = out[out.length - 1];
    if (last && start <= last[1]) last[1] = Math.max(last[1], end);
    else out.push([start, end]);
  }
  return out;
}

/** Each range cut to [0, limit]; ranges left empty are dropped. The order is kept. */
export function clip(ranges: readonly Range[], limit: number): Range[] {
  const out: Range[] = [];
  for (const [s, e] of valid(ranges)) {
    const start = Math.max(0, s);
    const end = Math.min(limit, e);
    if (start < end) out.push([start, end]);
  }
  return out;
}

/** The ds a set of ranges covers: the sum of its lengths. */
export function length(ranges: readonly Range[]): number {
  return valid(ranges).reduce((total, [s, e]) => total + Math.max(0, e - s), 0);
}

/** `next` minus `old`: the ds `next` adds, sorted; overlaps within `next` count once. */
export function added(old: readonly Range[], next: readonly Range[]): Range[] {
  const have = union(old);
  const out: Range[] = [];
  let i = 0;
  for (const [from, end] of union(next)) {
    let start = from;
    while (i < have.length && have[i]![1] <= start) i++;
    let j = i;
    while (start < end && j < have.length && have[j]![0] < end) {
      if (have[j]![0] > start) out.push([start, have[j]![0]]);
      start = Math.max(start, have[j]![1]);
      j++;
    }
    if (start < end) out.push([start, end]);
  }
  return out;
}

/** The first `budget` ds of `ranges` in time order. Overlaps count once. */
export function take(ranges: readonly Range[], budget: number): Range[] {
  const out: Range[] = [];
  let left = budget;
  for (const [start, end] of union(ranges)) {
    if (left <= 0) break;
    const stop = Math.min(end, start + left);
    left -= stop - start;
    out.push([start, stop]);
  }
  return out;
}

/**
 * At most MAX_RANGES: the shortest go first and, of equal lengths, the later-starting one. Only
 * drops: what stays is never merged, so the length can't rise. The rest stay in time order.
 */
export function bound(ranges: readonly Range[]): Range[] {
  const all = valid(ranges);
  const excess = all.length - MAX_RANGES;
  if (excess <= 0) return all.sort(compare);
  const order = all.map((_, i) => i).sort((a, b) => (all[a]![1] - all[a]![0]) - (all[b]![1] - all[b]![0]) || all[b]![0] - all[a]![0]);
  const drop = new Set(order.slice(0, excess));
  return all.filter((_, i) => !drop.has(i)).sort(compare);
}

/** The position to save: 0 at 95 % of a known duration or more, never below 0. A duration of 0 is unknown: kept. */
export function resumePosition(position: number, duration: number): number {
  if (position <= 0) return 0;
  if (duration > 0 && position * 100 >= COMPLETE_PERCENT * duration) return 0;
  return position;
}

/** watched ≥ threshold % of the duration, the threshold held to 1–100. False without a duration. */
export function reached(watched: number, duration: number, threshold: number): boolean {
  if (duration <= 0) return false;
  return watched * 100 >= Math.max(1, Math.min(100, threshold)) * duration;
}

/** ds ranges as the route takes them: seconds, one decimal. */
export const rangesToSeconds = (ranges: readonly Range[]): [number, number][] => valid(ranges).map(([s, e]) => [s / 10, e / 10]);

/** Seconds ranges from the route (anything it wouldn't send is dropped) as ds. */
export function rangesFromSeconds(raw: unknown): Range[] {
  if (!Array.isArray(raw)) return [];
  const out: Range[] = [];
  for (const pair of raw) {
    if (!Array.isArray(pair) || pair.length !== 2) continue;
    const start = toDs(pair[0]);
    const end = toDs(pair[1]);
    if (start !== null && end !== null && start < end) out.push([start, end]);
  }
  return out;
}

/** The report the route takes (`POST`), in seconds. */
export interface ReportBody {
  base: number;
  position: number;
  duration: number | null;
  ranges: [number, number][];
  ended: boolean;
}

/** A report in the route's terms. `base` is the server's version or null for none yet (a new row is version 0); ds in, seconds out. */
export function reportBody(report: { base: number | null; position: number; duration: number; ranges: readonly Range[]; ended: boolean }): ReportBody {
  return {
    base: report.base ?? 0,
    position: Math.max(0, report.position) / 10,
    duration: report.duration > 0 ? report.duration / 10 : null,
    ranges: rangesToSeconds(bound(union(report.ranges))),
    ended: report.ended,
  };
}

/** 754 → "12:34", 3725 → "1:02:05". */
export function formatClock(seconds: number): string {
  const total = Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0;
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  const pad = (n: number) => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${m}:${pad(s)}`;
}

/**
 * What the sampler knows between samples: closed ranges (ds), the open one (seconds, as played),
 * and the last time sampled, or null when the next sample must only set the position (after a
 * seek, or at the start).
 */
export interface SampleState {
  readonly closed: readonly Range[];
  readonly open: readonly [number, number] | null;
  readonly last: number | null;
}

export const initialSample = (): SampleState => ({ closed: [], open: null, last: null });

/** The open range, in ds, joined into the closed ones. */
function close(state: SampleState, last: number | null): SampleState {
  const open = state.open;
  if (!open) return state.last === last ? state : { closed: state.closed, open: null, last };
  const start = Math.round(open[0] * 10);
  const end = Math.round(open[1] * 10);
  const closed = start < end ? bound(union(state.closed, [[start, end]])) : state.closed;
  return { closed, open: null, last };
}

/**
 * Takes one look at the player. While it is playing and not seeking, the open range grows from the
 * last sample to this one when the step is at most 1.5 s × the playback rate; a bigger step, or any
 * step backwards, is a seek and starts a new range, so what was skipped is never credited. While
 * seeking nothing is credited and the next sample only sets the position; while paused the position
 * follows (a paused seek) and nothing is credited. Returns a new state; the old one is unchanged.
 */
export function sample(state: SampleState, time: number, playing: boolean, seeking: boolean, rate = 1): SampleState {
  if (!Number.isFinite(time) || time < 0) return state;
  if (seeking) return close(state, null);
  if (!playing) return close(state, time);
  if (state.last === null) return close(state, time);
  const step = time - state.last;
  const maxStep = MAX_STEP_S * (Number.isFinite(rate) && rate > 0 ? rate : 1);
  if (step < 0 || step > maxStep) return close(state, time);
  if (step === 0) return state;
  return { closed: state.closed, open: [state.open?.[0] ?? state.last, time], last: time };
}

/** Everything watched so far, closed and open, as ds ranges (bounded, joined where they touch). */
export function sampled(state: SampleState): Range[] {
  return bound(union(state.closed, close(state, state.last).closed));
}
