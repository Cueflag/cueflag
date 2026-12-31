import { describe, expect, it } from 'vitest';
import { ERROR_FETCH_GAP, MAX_SKEW, MIN_TICK, SWAP_MARGIN, initial, next, type SignedEffect, type SignedEvent, type SignedState } from '../../src/lib/signed';
import type { Tokens } from '../../src/lib/tokens';

// Minted at T0 for 4 hours: the refresh is due at T0 + 14400 - 600.
const T0 = 1_800_000_000;
const TTL = 14_400;
const REFRESH = T0 + TTL - 600;
const EXP = T0 + TTL;
const jwt = (tag: string) => `eyJhbGciOiJSUzI1NiJ9.${tag}.c2ln`;
const tokens = (tag: string, minted = T0, ttl = TTL): Tokens => ({ video: jwt(`v${tag}`), thumbnail: jwt(`t${tag}`), storyboard: jwt(`s${tag}`), exp: minted + ttl, ttl });
const first = tokens('1');

function run(state: SignedState, ...events: SignedEvent[]) {
  let s = state;
  const effects: SignedEffect[] = [];
  for (const e of events) {
    const r = next(s, e);
    s = r.state;
    effects.push(...r.effects);
  }
  return { state: s, effects };
}
const types = (effects: SignedEffect[]) => effects.map((e) => e.type);
/** connect, tick or play at `now`, paused for the first two. */
const at = (type: 'connect' | 'tick' | 'play', now: number): SignedEvent => (type === 'play' ? { type, now } : { type, now, playing: false });
/** A state with a refresh in flight, as a stale tick leaves it. */
const fetching = (s: SignedState = initial(first, true), now = REFRESH) => {
  const r = next(s, { type: 'tick', now, playing: false });
  expect(types(r.effects)).toEqual(['fetch']);
  return r.state;
};

describe('initial', () => {
  it('holds the tokens the page came with, applied as the media\'s source', () => {
    expect(initial(first, true)).toEqual({
      tokens: first, applied: first.video, appliedExp: first.exp, live: false, canRefresh: true, inFlight: false, attempt: 0,
      stop: null, notice: null, errorSwapped: false, errorFetched: false, lastErrorFetch: 0, skew: 0, resume: false,
    });
    expect(initial(first, false).canRefresh).toBe(false);
    expect(initial(first, true, true).live).toBe(true);
  });
});

describe('connect, tick and play (rule 1)', () => {
  it.each(['connect', 'tick', 'play'] as const)('%s with fresh tokens schedules the refresh', (type) => {
    const r = next(initial(first, true), at(type, T0 + 5));
    expect(r.effects).toEqual([{ type: 'schedule', at: REFRESH }]);
    expect(r.state.inFlight).toBe(false);
  });

  it.each(['connect', 'tick', 'play'] as const)('%s with stale tokens fetches, once', (type) => {
    const r = next(initial(first, true), at(type, REFRESH));
    expect(r.effects).toEqual([{ type: 'fetch' }]);
    expect(r.state.inFlight).toBe(true);
    // Never two fetches in flight (rule 6), and no schedule that would fire at once and spin.
    for (const again of ['connect', 'tick', 'play'] as const) {
      expect(next(r.state, at(again, REFRESH + 1)).effects).toEqual([]);
    }
  });

  it('a cached page that delivered stale tokens refreshes at once on connect (Q4)', () => {
    expect(next(initial(first, true), { type: 'connect', now: EXP - 1, playing: false }).effects).toEqual([{ type: 'fetch' }]);
  });

  it('stale with no way to refresh plays on to exp, then pauses and says so, once', () => {
    const s = initial(first, false);
    expect(next(s, { type: 'tick', now: REFRESH, playing: false }).effects).toEqual([{ type: 'schedule', at: EXP }]);
    const r = next(s, { type: 'tick', now: EXP, playing: false });
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    expect(r.state.notice).toBe('expired');
    expect(next(r.state, { type: 'tick', now: EXP + 60, playing: false }).effects).toEqual([]);
    expect(next(r.state, { type: 'connect', now: EXP + 60, playing: false }).effects).toEqual([]);
    // Play can't work on an expired token: it's paused again, without a second notice.
    expect(next(r.state, { type: 'play', now: EXP + 60 }).effects).toEqual([{ type: 'pause' }]);
  });

  it('expired, with a refresh that could still work and hasn\'t failed: pauses and fetches, no notice yet', () => {
    const r = next(initial(first, true), { type: 'connect', now: EXP + 3600, playing: false }); // a tab back after hours
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'fetch' }]);
    expect(r.state.notice).toBeNull();
    // While it runs, a play is paused and remembered, so the swap resumes it.
    const p = next(r.state, { type: 'play', now: EXP + 3601 });
    expect(p.effects).toEqual([{ type: 'pause' }]);
    expect(p.state.resume).toBe(true);
    const done = next(p.state, { type: 'refreshed', tokens: tokens('2', EXP + 3601), now: EXP + 3602, playing: false });
    expect(done.effects).toContainEqual({ type: 'swap', tokens: tokens('2', EXP + 3601), resume: true });
    expect(done.state.resume).toBe(false);
  });

  it('play while expired after a failed refresh: pause, the notice, and another fetch', () => {
    let s = fetching();
    s = next(s, { type: 'failed', kind: 'network', now: REFRESH + 1 }).state;
    const r = next(s, { type: 'play', now: EXP });
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }, { type: 'fetch' }]);
    expect(r.state).toMatchObject({ notice: 'expired', inFlight: true, resume: true });
  });

  it('a tick before a retry is due fetches when the tokens are stale (the tab came back, the network did)', () => {
    let s = fetching();
    s = next(s, { type: 'failed', kind: 'network', now: REFRESH + 1 }).state;
    expect(next(s, { type: 'tick', now: REFRESH + 2, playing: false }).effects).toEqual([{ type: 'fetch' }]);
  });
});

describe('refreshed (rule 2)', () => {
  const second = tokens('2', REFRESH + 1);

  it('while playing on demand: holds the new token and updates the images; the swap waits, at the latest for the margin', () => {
    const r = next(fetching(), { type: 'refreshed', tokens: second, now: REFRESH + 1, playing: true });
    expect(r.effects).toEqual([
      { type: 'hold', token: second.video },
      { type: 'images', tokens: second },
      { type: 'schedule', at: EXP - SWAP_MARGIN },
    ]);
    expect(r.state).toMatchObject({ tokens: second, applied: first.video, appliedExp: EXP, inFlight: false, attempt: 0, stop: null, notice: null });
  });

  it('paused or not started: swaps the source too, without resuming', () => {
    const r = next(fetching(), { type: 'refreshed', tokens: second, now: REFRESH + 1, playing: false });
    expect(r.effects).toEqual([
      { type: 'hold', token: second.video },
      { type: 'images', tokens: second },
      { type: 'swap', tokens: second, resume: false },
      { type: 'schedule', at: REFRESH + 1 + TTL - 600 },
    ]);
    expect(r.state.applied).toBe(second.video); // rule 5
  });

  it('clears the failures, the stop and the notice; a showing notice goes and the source is swapped', () => {
    let s = initial(first, true);
    s = run(s, { type: 'tick', now: REFRESH, playing: false }, { type: 'failed', kind: 'busy', now: REFRESH }, { type: 'tick', now: EXP, playing: false }).state;
    expect(s).toMatchObject({ notice: 'expired', attempt: 1, inFlight: true });
    const third = tokens('3', EXP + 1);
    const r = next(s, { type: 'refreshed', tokens: third, now: EXP + 1, playing: true });
    expect(r.effects).toEqual([
      { type: 'hold', token: third.video },
      { type: 'images', tokens: third },
      { type: 'clearNotice' },
      { type: 'swap', tokens: third, resume: false }, // the viewer presses play
      { type: 'schedule', at: EXP + 1 + TTL - 600 },
    ]);
    expect(r.state).toMatchObject({ notice: null, attempt: 0, stop: null, applied: third.video });
  });

  it('schedules from the server\'s clock, so a client clock that is off can\'t make it spin', () => {
    // The client's clock runs nearly 4 hours ahead: the first tokens look stale at once.
    const ahead = 14_000;
    let s = fetching(initial(first, true), T0 + ahead);
    const minted = T0 + 1; // the server's time when it minted the second set
    const fresh = tokens('2', minted);
    const r = next(s, { type: 'refreshed', tokens: fresh, now: minted + ahead, playing: false });
    expect(r.effects.at(-1)).toEqual({ type: 'schedule', at: minted + ahead + TTL - 600 });
    expect(r.state.skew).toBe(ahead);
    s = r.state;
    // Fresh by the server's clock: ticks only reschedule, until the refresh is due.
    expect(next(s, { type: 'tick', now: minted + ahead + 60, playing: false }).effects).toEqual([{ type: 'schedule', at: minted + ahead + TTL - 600 }]);
    expect(next(s, { type: 'tick', now: minted + ahead + TTL - 600, playing: false }).effects).toEqual([{ type: 'fetch' }]);
    // A client clock behind the server's is corrected the same way.
    const behind = next(fetching(), { type: 'refreshed', tokens: tokens('3', REFRESH), now: REFRESH - 3000, playing: false });
    expect(behind.state.skew).toBe(-3000);
    expect(next(behind.state, { type: 'tick', now: REFRESH - 3000 + TTL - 600, playing: false }).effects).toEqual([{ type: 'fetch' }]);
  });

  it('is ignored when no refresh is in flight', () => {
    const s = initial(first, true);
    expect(next(s, { type: 'refreshed', tokens: tokens('2'), now: T0, playing: false })).toEqual({ state: s, effects: [] });
  });
});

describe('failed (rule 3)', () => {
  it.each(['denied', 'login', 'reload'] as const)('%s is not retried: it plays on to exp, then the notice', (kind) => {
    const r = next(fetching(), { type: 'failed', kind, now: REFRESH + 2 });
    expect(r.effects).toEqual([{ type: 'schedule', at: EXP }]);
    expect(r.state).toMatchObject({ stop: kind, inFlight: false, attempt: 0 });
    expect(next(r.state, { type: 'tick', now: REFRESH + 100, playing: false }).effects).toEqual([{ type: 'schedule', at: EXP }]);
    expect(next(r.state, { type: 'play', now: REFRESH + 100 }).effects).toEqual([{ type: 'schedule', at: EXP }]);
    const end = next(r.state, { type: 'tick', now: EXP, playing: false });
    expect(end.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: kind === 'reload' ? 'expired' : kind }]);
  });

  it('a stop that arrives after exp shows its notice at once', () => {
    const s = next(initial(first, true), { type: 'connect', now: EXP + 10, playing: false }).state;
    expect(next(s, { type: 'failed', kind: 'login', now: EXP + 11 }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'login' }]);
  });

  it.each(['network', 'busy', 'unavailable'] as const)('%s is retried with backoff, never past exp', (kind) => {
    let s = fetching();
    let r = next(s, { type: 'failed', kind, now: REFRESH });
    expect(r.effects).toEqual([{ type: 'schedule', at: REFRESH + 5 }]);
    expect(r.state).toMatchObject({ attempt: 1, inFlight: false, stop: null });
    s = r.state;
    const delays: number[] = [];
    let now = REFRESH + 5;
    for (let i = 0; i < 6; i++) {
      s = next(s, { type: 'tick', now, playing: false }).state;
      r = next(s, { type: 'failed', kind, now });
      const at = (r.effects[0] as { at: number }).at;
      delays.push(at - now);
      s = r.state;
      now = at;
    }
    expect(delays).toEqual([10, 20, 40, 60, 60, 60]);
    // Near the end, the retry is cut to exp, where the notice comes.
    s = next(s, { type: 'tick', now: EXP - 3, playing: false }).state;
    expect(next(s, { type: 'failed', kind, now: EXP - 3 }).effects).toEqual([{ type: 'schedule', at: EXP }]);
  });

  it('after exp, a failed refresh shows the notice and stops retrying on a timer', () => {
    const s = next(initial(first, true), { type: 'connect', now: EXP + 10, playing: false }).state;
    const r = next(s, { type: 'failed', kind: 'network', now: EXP + 11 });
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    // The tab coming back, pageshow or online try again; the notice isn't repeated.
    const again = next(r.state, { type: 'tick', now: EXP + 600, playing: false });
    expect(again.effects).toEqual([{ type: 'fetch' }]);
    expect(next(again.state, { type: 'failed', kind: 'network', now: EXP + 601 }).effects).toEqual([]);
  });

  it('aborted (the element left the page) only ends the request, and re-checks when it is next due', () => {
    const r = next(fetching(), { type: 'failed', kind: 'aborted', now: REFRESH + 1 });
    expect(r.effects).toEqual([{ type: 'schedule', at: REFRESH + 1 }]);
    expect(r.state).toMatchObject({ inFlight: false, attempt: 0, stop: null });
    expect(next(r.state, { type: 'tick', now: REFRESH + 1, playing: false }).effects).toEqual([{ type: 'fetch' }]);
  });

  it('is ignored when no refresh is in flight', () => {
    const s = initial(first, true);
    expect(next(s, { type: 'failed', kind: 'denied', now: T0 })).toEqual({ state: s, effects: [] });
  });
});

describe('mediaError (rule 4)', () => {
  const second = tokens('2', REFRESH);
  const held = () => next(fetching(), { type: 'refreshed', tokens: second, now: REFRESH, playing: true }).state;

  it('with a newer token than the source carries: one controlled reload, resuming if it was playing', () => {
    const r = next(held(), { type: 'mediaError', now: REFRESH + 100, playing: true });
    expect(r.effects).toEqual([{ type: 'swap', tokens: second, resume: true }]);
    expect(r.state).toMatchObject({ applied: second.video, appliedExp: second.exp, errorSwapped: true });
    expect(next(held(), { type: 'mediaError', now: REFRESH + 100, playing: false }).effects).toEqual([{ type: 'swap', tokens: second, resume: false }]);
  });

  it('once until playback progresses: the recovery, one more refresh, then the notice', () => {
    const s = next(held(), { type: 'mediaError', now: REFRESH + 100, playing: true }).state;
    const r = next(s, { type: 'mediaError', now: REFRESH + 200, playing: true });
    expect(r.effects).toEqual([{ type: 'fetch' }]);
    expect(r.state).toMatchObject({ inFlight: true, errorFetched: true, lastErrorFetch: REFRESH + 200 });
    expect(next(r.state, { type: 'mediaError', now: REFRESH + 200, playing: false }).effects).toEqual([]); // its answer comes first
    const failed = next(r.state, { type: 'failed', kind: 'network', now: REFRESH + 201 }).state;
    const spent = next(failed, { type: 'mediaError', now: REFRESH + 300, playing: true });
    expect(spent.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    expect(next(spent.state, { type: 'mediaError', now: REFRESH + 400, playing: true }).effects).toEqual([]);
    // Even if something put the old token back in the source: no second recovery swap.
    expect(next({ ...failed, applied: first.video }, { type: 'mediaError', now: REFRESH + 300, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
  });

  it('with no newer token and unexpired: one refresh (a replayed stale answer, say); the same token back is no reload', () => {
    const r = next(initial(first, true), { type: 'mediaError', now: T0 + 10, playing: true });
    expect(r.effects).toEqual([{ type: 'fetch' }]);
    // Its answer is the same token again: no reload, and the budget is spent.
    const replay = next(r.state, { type: 'refreshed', tokens: first, now: T0 + 11, playing: false });
    expect(types(replay.effects)).not.toContain('swap'); // the source has that token already
    const again = replay.state;
    expect(next(again, { type: 'mediaError', now: T0 + 20, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    // Playback that progressed since renews it: a new token is worth one more.
    expect(again.skew).toBe(11);
    const third = run(again, { type: 'tick', now: REFRESH + 11, playing: false }, { type: 'refreshed', tokens: tokens('3', REFRESH), now: REFRESH + 11, playing: false }, { type: 'progress', now: REFRESH + 12 }).state;
    expect(third.tokens.video).toBe(tokens('3').video);
    expect(next(third, { type: 'mediaError', now: REFRESH + 15, playing: false }).effects).toEqual([{ type: 'fetch' }]);
    // Nothing to refresh with, or a refresh already running: nothing.
    expect(next(initial(first, false), { type: 'mediaError', now: T0 + 10, playing: true })).toEqual({ state: initial(first, false), effects: [] });
    expect(next(r.state, { type: 'mediaError', now: T0 + 12, playing: true }).effects).toEqual([]);
  });

  it('a persistent error unrelated to the token, with a server that mints new tokens on every call: bounded', () => {
    let s = held(); // a newer token held, so the first error swaps
    let n = 0;
    const counts = { fetch: 0, swap: 0, notice: 0 };
    let now = REFRESH + 100;
    for (let i = 0; i < 50; i++, now += 120) { // errors far enough apart that the refresh gap never stops them
      let r = next(s, { type: 'mediaError', now, playing: i === 0 });
      for (;;) {
        s = r.state;
        for (const e of r.effects) if (e.type in counts) counts[e.type as keyof typeof counts]++;
        if (!r.effects.some((e) => e.type === 'fetch')) break;
        r = next(s, { type: 'refreshed', tokens: tokens(`m${++n}`, now), now: now + 1, playing: false }); // the media is stopped
      }
    }
    expect(counts).toEqual({ fetch: 1, swap: 2, notice: 1 }); // the recovery swap, one refresh and its swap, then the notice
  });

  it('progress renews the budget, but never more than one error-driven refresh a minute', () => {
    expect(ERROR_FETCH_GAP).toBe(60);
    let s = next(initial(first, true), { type: 'mediaError', now: T0 + 10, playing: true }).state;
    s = next(s, { type: 'refreshed', tokens: tokens('2', T0 + 10), now: T0 + 11, playing: false }).state;
    s = next(s, { type: 'progress', now: T0 + 12 }).state;
    expect(s).toMatchObject({ errorFetched: false, errorSwapped: false });
    expect(next(s, { type: 'mediaError', now: T0 + 69, playing: true }).effects).toEqual([]); // within the minute
    expect(next(s, { type: 'mediaError', now: T0 + 70, playing: true }).effects).toEqual([{ type: 'fetch' }]);
    // Progress with nothing spent changes nothing.
    const fresh = initial(first, true);
    expect(next(fresh, { type: 'progress', now: T0 })).toEqual({ state: fresh, effects: [] });
  });

  it('progress renews the recovery swap too', () => {
    const due = second.exp - 600;
    const third = tokens('3', due);
    let s = next(held(), { type: 'mediaError', now: REFRESH + 100, playing: true }).state; // swaps to 2
    expect(next(s, { type: 'tick', now: due, playing: true }).effects).toEqual([{ type: 'fetch' }]);
    s = next(s, { type: 'progress', now: REFRESH + 110 }).state;
    s = run(s, { type: 'tick', now: due, playing: true }, { type: 'refreshed', tokens: third, now: due, playing: true }).state;
    expect(s.applied).toBe(second.video); // playing: the swap is planned
    expect(next(s, { type: 'mediaError', now: due + 100, playing: true }).effects).toEqual([{ type: 'swap', tokens: third, resume: true }]);
  });

  it('expired: pause and the notice when refreshing can\'t help, else a refresh first', () => {
    expect(next(initial(first, false), { type: 'mediaError', now: EXP, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    const denied = next(fetching(), { type: 'failed', kind: 'denied', now: REFRESH }).state;
    expect(next(denied, { type: 'mediaError', now: EXP + 1, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'denied' }]);
    expect(next(initial(first, true), { type: 'mediaError', now: EXP, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'fetch' }]);
  });

  it('a newest token that has itself expired is no use: the expiry rule applies', () => {
    const s = held();
    const r = next({ ...s, canRefresh: false }, { type: 'mediaError', now: second.exp + 1, playing: true });
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
  });
});

describe('planned swaps: the source is swapped before its own token expires', () => {
  const second = tokens('2', REFRESH);
  const planned = () => next(fetching(), { type: 'refreshed', tokens: second, now: REFRESH, playing: true }).state;

  it('a refresh during play swaps at the next pause, once', () => {
    const r = next(planned(), { type: 'paused', now: REFRESH + 100 });
    expect(r.effects).toEqual([{ type: 'swap', tokens: second, resume: false }, { type: 'schedule', at: second.exp - 600 }]);
    expect(r.state).toMatchObject({ applied: second.video, appliedExp: second.exp });
    expect(next(r.state, { type: 'paused', now: REFRESH + 200 }).effects).toEqual([]); // no double swap
    expect(next(r.state, { type: 'play', now: REFRESH + 201 }).effects).toEqual([{ type: 'schedule', at: second.exp - 600 }]);
  });

  it('the pause that comes with the end swaps nothing: the swap would reset `ended` before its event (the next play swaps)', () => {
    const s = planned();
    expect(next(s, { type: 'paused', now: REFRESH + 100, ended: true })).toEqual({ state: s, effects: [] });
    expect(next(s, { type: 'play', now: REFRESH + 101 }).effects[0]).toEqual({ type: 'swap', tokens: second, resume: true });
  });

  it('a pause with nothing newer, or a newer token that has expired, swaps nothing', () => {
    expect(next(initial(first, true), { type: 'paused', now: T0 + 1 }).effects).toEqual([]);
    expect(next(planned(), { type: 'paused', now: second.exp }).effects).toEqual([]);
  });

  it('still playing near the applied token\'s expiry: the swap comes SWAP_MARGIN seconds before it, resuming', () => {
    const s = planned();
    expect(SWAP_MARGIN).toBe(45);
    expect(next(s, { type: 'tick', now: EXP - SWAP_MARGIN - 1, playing: true }).effects).toEqual([{ type: 'schedule', at: EXP - SWAP_MARGIN }]);
    const r = next(s, { type: 'tick', now: EXP - SWAP_MARGIN, playing: true });
    expect(r.effects).toEqual([{ type: 'swap', tokens: second, resume: true }, { type: 'schedule', at: second.exp - 600 }]);
    expect(next(r.state, { type: 'tick', now: EXP - SWAP_MARGIN + 1, playing: true }).effects).toEqual([{ type: 'schedule', at: second.exp - 600 }]);
    // And no error recovery with that token afterwards: it's the source's already.
    expect(next(r.state, { type: 'mediaError', now: EXP - 10, playing: true }).effects).toEqual([{ type: 'fetch' }]);
  });

  it('a tick past the applied token\'s expiry (a throttled timer) swaps rather than ending the session', () => {
    const r = next(planned(), { type: 'tick', now: EXP + 30, playing: true });
    expect(r.effects).toEqual([{ type: 'swap', tokens: second, resume: true }, { type: 'schedule', at: second.exp - 600 }]);
  });

  it('a tick while paused, or a play starting, swaps at once', () => {
    expect(next(planned(), { type: 'tick', now: REFRESH + 10, playing: false }).effects[0]).toEqual({ type: 'swap', tokens: second, resume: false });
    expect(next(planned(), { type: 'play', now: REFRESH + 10 }).effects[0]).toEqual({ type: 'swap', tokens: second, resume: true });
  });

  it('a refresh that arrives after the margin (late, after retries) swaps at once, resuming', () => {
    const late = tokens('2', EXP - 20);
    const r = next(fetching(initial(first, true), EXP - 30), { type: 'refreshed', tokens: late, now: EXP - 20, playing: true });
    expect(r.effects).toEqual([
      { type: 'hold', token: late.video },
      { type: 'images', tokens: late },
      { type: 'swap', tokens: late, resume: true },
      { type: 'schedule', at: late.exp - 600 },
    ]);
  });

  it('live swaps as soon as the refresh arrives, playing on', () => {
    const s = fetching(initial(first, true, true));
    const r = next(s, { type: 'refreshed', tokens: second, now: REFRESH, playing: true });
    expect(r.effects).toEqual([
      { type: 'hold', token: second.video },
      { type: 'images', tokens: second },
      { type: 'swap', tokens: second, resume: true },
      { type: 'schedule', at: second.exp - 600 },
    ]);
    expect(next(r.state, { type: 'paused', now: REFRESH + 1 }).effects).toEqual([]);
  });

  it('expiry is the applied token\'s: a newer one that could not be swapped in time doesn\'t keep the source alive', () => {
    // Paused as the margin passed would have swapped; this is a stop with nothing newer to swap to.
    const s = next(fetching(), { type: 'failed', kind: 'denied', now: REFRESH }).state;
    expect(next(s, { type: 'tick', now: EXP, playing: true }).effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'denied' }]);
  });
});

describe('refreshes never come in a burst', () => {
  it('schedules the next tick at least MIN_TICK seconds after a refresh, even for an answer replayed from long ago', () => {
    expect(MIN_TICK).toBe(30);
    const now = T0 + 3 * MAX_SKEW; // the answer was minted three days before this client's now
    const started = next(initial(first, true), { type: 'connect', now, playing: false });
    expect(started.effects).toEqual([{ type: 'pause' }, { type: 'fetch' }]);
    const r = next(started.state, { type: 'refreshed', tokens: first, now, playing: false });
    expect(r.state.skew).toBe(MAX_SKEW); // believed only so far
    const schedule = r.effects.find((e) => e.type === 'schedule') as { at: number };
    expect(schedule.at).toBeGreaterThanOrEqual(now + MIN_TICK);
    expect(next(r.state, { type: 'refreshed', tokens: first, now: now + 1, playing: false }).effects).toEqual([]); // nothing in flight
  });
  it('learns a clock behind the server\'s only so far, too', () => {
    const r = next(fetching(initial(first, true), REFRESH), { type: 'refreshed', tokens: tokens('2', REFRESH + 5 * MAX_SKEW), now: REFRESH, playing: false });
    expect(r.state.skew).toBe(-MAX_SKEW);
  });
});

describe('a play pressed while waiting', () => {
  it('is forgotten when the refresh fails and the notice shows: a refresh much later doesn\'t start the video', () => {
    let s = next(initial(first, true), { type: 'connect', now: EXP + 10, playing: false }).state;
    s = next(s, { type: 'play', now: EXP + 11 }).state;
    expect(s.resume).toBe(true);
    const failed = next(s, { type: 'failed', kind: 'network', now: EXP + 12 });
    expect(failed.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'expired' }]);
    expect(failed.state.resume).toBe(false);
    const later = run(failed.state, { type: 'tick', now: EXP + 7200, playing: false }, { type: 'refreshed', tokens: tokens('2', EXP + 7200), now: EXP + 7200, playing: false });
    expect(later.effects).toContainEqual({ type: 'swap', tokens: tokens('2', EXP + 7200), resume: false });
  });
  it('is forgotten on a stop too', () => {
    let s = next(initial(first, true), { type: 'connect', now: EXP + 10, playing: false }).state;
    s = next(s, { type: 'play', now: EXP + 11 }).state;
    expect(next(s, { type: 'failed', kind: 'denied', now: EXP + 12 }).state.resume).toBe(false);
  });
});

describe('a full run', () => {
  it('connect fresh, refresh while playing, swap at the margin, then a denied refresh ends at exp', () => {
    let s = initial(first, true);
    let r = next(s, { type: 'connect', now: T0 + 1, playing: false });
    expect(r.effects).toEqual([{ type: 'schedule', at: REFRESH }]);
    s = r.state;

    r = next(s, { type: 'tick', now: REFRESH, playing: true });
    expect(r.effects).toEqual([{ type: 'fetch' }]);
    s = r.state;

    const second = tokens('2', REFRESH);
    r = next(s, { type: 'refreshed', tokens: second, now: REFRESH, playing: true });
    expect(r.effects).toEqual([{ type: 'hold', token: second.video }, { type: 'images', tokens: second }, { type: 'schedule', at: EXP - SWAP_MARGIN }]);
    s = r.state;

    r = next(s, { type: 'tick', now: EXP - SWAP_MARGIN, playing: true });
    expect(r.effects).toEqual([{ type: 'swap', tokens: second, resume: true }, { type: 'schedule', at: second.exp - 600 }]);
    s = r.state;

    const due = second.exp - 600;
    r = run(s, { type: 'tick', now: due, playing: true }, { type: 'failed', kind: 'denied', now: due + 1 });
    expect(r.effects).toEqual([{ type: 'fetch' }, { type: 'schedule', at: second.exp }]);
    s = r.state;

    r = next(s, { type: 'tick', now: second.exp, playing: true });
    expect(r.effects).toEqual([{ type: 'pause' }, { type: 'notice', kind: 'denied' }]);
    expect(next(r.state, { type: 'tick', now: second.exp + 30, playing: false }).effects).toEqual([]);
  });
});
