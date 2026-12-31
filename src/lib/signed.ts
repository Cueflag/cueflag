/**
 * The signed-playback refresh state machine (Phase 4 plan, Q3, Q4 and Q6; design §6 "Tokens", §7).
 * Pure, like src/fc/lesson.ts: next() takes the state and an event and returns the new state plus
 * the effects the controller applies. It never sees the DOM, the network or a clock: `now` comes
 * with each event, in the client's Unix seconds.
 *
 * What a new token can and can't do (checked against a real signed playback ID): Mux signs the
 * rendition and subtitle playlist URLs in the master itself, with an expiry equal to the playback
 * token's `exp`. Past it those playlists answer 403, whatever token the client holds; only the
 * master carries `token`. So playback on a source lasts until that source's token expires
 * (`appliedExp`), and a newer token only helps once the source is swapped: at once when paused or
 * not started, live, or a play starting; while on-demand media plays, at the next pause or
 * SWAP_MARGIN seconds before `appliedExp`, whichever comes first; and, as a fallback, on a media
 * error.
 *
 * A media error may have nothing to do with the token (a 404, a codec, the network), and each
 * refresh mints a new token, so error-driven recovery has a budget: one swap and one refresh, renewed
 * only by real playback progress (`progress`), and never more than one error-driven refresh per
 * ERROR_FETCH_GAP seconds. When an error finds the budget spent, the player pauses and says so.
 *
 * Times in the tokens are the server's. The difference between the two clocks is learned from each
 * refresh (the server mints at exp − ttl, within MAX_SKEW), so a client clock that is off neither
 * refreshes in a loop nor too late; until the first refresh it is taken as 0.
 */
import { type Tokens, isExpired, isStale, refreshAt, retryDelay } from './tokens';
import type { LoadFailure } from './load';

/** Seconds before the applied token's expiry at which a playing source is swapped anyway. */
export const SWAP_MARGIN = 45;
/** The soonest a tick is scheduled after a refresh, in seconds. */
export const MIN_TICK = 30;
/** The largest clock difference believed, in seconds (the longest token lifetime). */
export const MAX_SKEW = 86_400;
/** The fewest seconds between two refreshes a media error asks for, progress or not. */
export const ERROR_FETCH_GAP = 60;

/** Which notice, if any. */
export type Ended = 'expired' | 'denied' | 'login' | null;

export interface SignedState {
  /** The newest tokens the client holds. */
  tokens: Tokens;
  /** The playback token the media's source carries. */
  applied: string;
  /** When that token expires (server seconds): the source plays until then, and no longer. */
  appliedExp: number;
  /** A live stream: a new token is applied as soon as it arrives. */
  live: boolean;
  /** A reference and an endpoint exist. */
  canRefresh: boolean;
  inFlight: boolean;
  /** Failed refreshes in a row. */
  attempt: number;
  /** A failure not worth retrying (denied, login, reload). */
  stop: LoadFailure | null;
  /** The notice showing, if any. */
  notice: Ended;
  /** A media error has swapped the source since playback last progressed. */
  errorSwapped: boolean;
  /** A media error has asked for a refresh since playback last progressed. */
  errorFetched: boolean;
  /** When a media error last asked for a refresh (client seconds; 0 = never). */
  lastErrorFetch: number;
  /** The client's clock minus the server's, in seconds, as of the last refresh. */
  skew: number;
  /** The viewer pressed play while the tokens were expired: play after the swap. */
  resume: boolean;
}

export type SignedEvent =
  | { type: 'connect'; now: number; playing: boolean }
  | { type: 'tick'; now: number; playing: boolean } // a timer fired, the tab came back, pageshow, online
  | { type: 'play'; now: number }
  | { type: 'paused'; now: number; ended?: boolean } // ended: the pause that comes with the end of the media
  | { type: 'progress'; now: number } // the media really plays: currentTime advancing by itself (not a seek)
  | { type: 'refreshed'; tokens: Tokens; now: number; playing: boolean }
  | { type: 'failed'; kind: LoadFailure; now: number }
  | { type: 'mediaError'; now: number; playing: boolean };

export type SignedEffect =
  | { type: 'fetch' }
  | { type: 'schedule'; at: number } // client Unix seconds; replaces any earlier schedule
  | { type: 'swap'; tokens: Tokens; resume: boolean } // reload with these tokens, restore the position, play if resume
  | { type: 'images'; tokens: Tokens } // poster and storyboard only: no reload
  | { type: 'hold'; token: string } // the xhrSetup holder
  | { type: 'pause' }
  | { type: 'notice'; kind: Exclude<Ended, null> }
  | { type: 'clearNotice' };

type Result = { state: SignedState; effects: SignedEffect[] };

export function initial(tokens: Tokens, canRefresh: boolean, live = false): SignedState {
  return {
    tokens, applied: tokens.video, appliedExp: tokens.exp, live, canRefresh, inFlight: false, attempt: 0, stop: null,
    notice: null, errorSwapped: false, errorFetched: false, lastErrorFetch: 0, skew: 0, resume: false,
  };
}

const STOPS: ReadonlySet<LoadFailure> = new Set(['denied', 'login', 'reload']);

/** A refresh may start now. */
const canFetch = (s: SignedState): boolean => s.canRefresh && !s.inFlight && s.stop === null;
/** The notice for an expiry: the stop's, or plain "Session expired" (a reload is offered either way). */
const noticeKind = (s: SignedState): Exclude<Ended, null> => (s.stop === 'denied' ? 'denied' : s.stop === 'login' ? 'login' : 'expired');
const server = (s: SignedState, now: number): number => now - s.skew;
const client = (s: SignedState, at: number): number => at + s.skew;
/** The client holds a newer token than the source carries, and it still works at server time t. */
const swappable = (s: SignedState, t: number): boolean => s.tokens.video !== s.applied && !isExpired(s.tokens, t);
/** When a planned swap is due at the latest (server seconds). */
const swapDue = (s: SignedState): number => s.appliedExp - SWAP_MARGIN;
/** The source's token has expired at server time t, and no newer one can replace it. */
const mediaExpired = (s: SignedState, t: number): boolean => t >= s.appliedExp && !swappable(s, t);

function swap(s: SignedState, resume: boolean): Result {
  return {
    state: { ...s, applied: s.tokens.video, appliedExp: s.tokens.exp },
    effects: [{ type: 'swap', tokens: s.tokens, resume }],
  };
}

/** The latest a tick must come without a refresh to run (server seconds): a planned swap, else expiry. */
const deadline = (s: SignedState): number => (s.tokens.video !== s.applied ? Math.min(swapDue(s), s.tokens.exp) : s.tokens.exp);
/** When the next tick is needed (server seconds). */
const nextAt = (s: SignedState): number => Math.min(deadline(s), s.canRefresh && s.stop === null ? refreshAt(s.tokens) : Infinity);

/**
 * The source's token has expired: the media can't load anything more, so pause. Fetch if a refresh
 * can still run. Say so (once) when no refresh can help, or one has already failed; a first refresh
 * that might still work (a cached page, a tab back after hours) goes without the notice.
 */
function expired(s: SignedState, play: boolean): Result {
  const effects: SignedEffect[] = [];
  const fetching = canFetch(s);
  const pending = fetching || s.inFlight;
  const state: SignedState = { ...s };
  if (play || s.notice === null) effects.push({ type: 'pause' });
  if (s.notice === null && (!pending || s.attempt > 0)) {
    state.notice = noticeKind(s);
    effects.push({ type: 'notice', kind: state.notice });
  }
  if (fetching) {
    state.inFlight = true;
    effects.push({ type: 'fetch' });
  }
  if (play && pending) state.resume = true;
  return { state, effects };
}

/** connect, tick and play: rule 1, after any planned swap that is due. */
function check(state: SignedState, now: number, playing: boolean, play: boolean): Result {
  const t = server(state, now);
  let s = state;
  const effects: SignedEffect[] = [];
  if (swappable(s, t) && (s.live || play || !playing || t >= swapDue(s))) {
    const r = swap(s, playing);
    s = r.state;
    effects.push(...r.effects);
  }
  if (mediaExpired(s, t)) {
    const r = expired(s, play);
    return { state: r.state, effects: [...effects, ...r.effects] };
  }
  if (s.inFlight) return { state: s, effects }; // its answer schedules what comes next
  if (isStale(s.tokens, t) && canFetch(s)) return { state: { ...s, inFlight: true }, effects: [...effects, { type: 'fetch' }] };
  return { state: s, effects: [...effects, { type: 'schedule', at: client(s, nextAt(s)) }] };
}

export function next(state: SignedState, event: SignedEvent): Result {
  switch (event.type) {
    case 'connect':
    case 'tick':
      return check(state, event.now, event.playing, false);
    case 'play':
      return check(state, event.now, true, true);

    case 'paused': {
      // The cheapest moment for a planned swap: nothing is playing to interrupt. Except the pause
      // that comes with the end: the browser fires `pause` then `ended` in one task, and a swap
      // in between resets the media's `ended`, so the end would go unseen (cueflag:ended, a
      // lesson's completion). The next play swaps anyway.
      const t = server(state, event.now);
      if (event.ended === true || !swappable(state, t)) return { state, effects: [] };
      const r = swap(state, false);
      return { state: r.state, effects: [...r.effects, { type: 'schedule', at: Math.max(event.now, client(r.state, nextAt(r.state))) }] };
    }

    case 'refreshed': {
      if (!state.inFlight) return { state, effects: [] };
      const { tokens, now, playing } = event;
      const minted = now - (tokens.exp - tokens.ttl); // the server minted these just now
      let s: SignedState = {
        ...state, tokens, inFlight: false, attempt: 0, stop: null, notice: null, resume: false,
        skew: Math.max(-MAX_SKEW, Math.min(MAX_SKEW, minted)),
      };
      const effects: SignedEffect[] = [{ type: 'hold', token: tokens.video }, { type: 'images', tokens }];
      if (state.notice !== null) effects.push({ type: 'clearNotice' });
      // Playing on demand with time left on the source: the swap waits for a pause or the margin.
      // The same token again (a replayed answer) needs no reload.
      const due = !playing || state.notice !== null || state.resume || s.live || server(s, now) >= swapDue(s);
      if (due && tokens.video !== state.applied) {
        const r = swap(s, state.notice !== null ? state.resume : state.resume || playing);
        s = r.state;
        effects.push(...r.effects);
      }
      effects.push({ type: 'schedule', at: Math.max(now + MIN_TICK, client(s, nextAt(s))) });
      return { state: s, effects };
    }

    case 'failed': {
      if (!state.inFlight) return { state, effects: [] };
      const { kind, now } = event;
      const s: SignedState = { ...state, inFlight: false };
      if (kind === 'aborted') {
        // The element left the page mid-request: look again when the tokens are next due.
        return { state: s, effects: [{ type: 'schedule', at: Math.max(now, client(s, nextAt(s))) }] };
      }
      if (STOPS.has(kind)) s.stop = kind;
      else s.attempt = state.attempt + 1;
      if (mediaExpired(s, server(s, now))) {
        // Nothing more on a timer: the tab coming back, pageshow, online or play try again. A play
        // pressed while it waited is forgotten: a refresh much later must not start the video.
        const effects: SignedEffect[] = [];
        s.resume = false;
        if (s.notice === null) {
          s.notice = noticeKind(s);
          effects.push({ type: 'pause' }, { type: 'notice', kind: s.notice });
        }
        return { state: s, effects };
      }
      const end = client(s, deadline(s));
      // A stop plays on to the deadline (§7); a transient failure is retried, never past it.
      const at = s.stop !== null ? end : Math.min(end, now + retryDelay(s.attempt - 1));
      return { state: s, effects: [{ type: 'schedule', at: Math.max(now, at) }] };
    }

    case 'progress':
      // Playback works: a later error may try recovering again (the refresh gap still holds).
      if (!state.errorSwapped && !state.errorFetched) return { state, effects: [] };
      return { state: { ...state, errorSwapped: false, errorFetched: false }, effects: [] };

    case 'mediaError': {
      const { now, playing } = event;
      const t = server(state, now);
      if (swappable(state, t) && !state.errorSwapped) {
        // The source still carries an older token: one controlled reload with the newest.
        return swap({ ...state, errorSwapped: true }, playing);
      }
      if (mediaExpired(state, t)) return expired(state, false);
      if (state.inFlight) return { state, effects: [] }; // its answer swaps, if it can
      if (canFetch(state) && !state.errorFetched) {
        if (state.lastErrorFetch !== 0 && now - state.lastErrorFetch < ERROR_FETCH_GAP) return { state, effects: [] };
        // Perhaps the newest token is no good (a stale answer replayed): ask once more.
        return { state: { ...state, inFlight: true, errorFetched: true, lastErrorFetch: now }, effects: [{ type: 'fetch' }] };
      }
      if ((state.errorSwapped || state.errorFetched) && state.notice === null) {
        // Recovery was tried and the media still fails: stop, and offer a reload.
        const s: SignedState = { ...state, notice: 'expired' };
        return { state: s, effects: [{ type: 'pause' }, { type: 'notice', kind: 'expired' }] };
      }
      return { state, effects: [] }; // nothing tried, nothing to try: Video.js's error dialog handles it
    }
  }
}
