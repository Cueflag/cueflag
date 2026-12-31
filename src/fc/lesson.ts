/**
 * The lesson-completion state machine (Phase 3, playhead mode; Phase 2, seconds mode). Pure: next()
 * takes the state and an event and returns the new state plus effects for notice.ts and portal.ts
 * to apply.
 *
 * Playhead mode reports the required video's end. Seconds mode ignores the end: the player's
 * progress tracker says what the server has credited after each of its answers (`progress`), and
 * once that reaches the share needed the same report is posted; the server checks its own row and
 * answers 409 with its numbers if it disagrees. Un-completing a lesson keeps the pass in both
 * (owner, plan Q5): the student completes it by hand from then on.
 */

/**
 * Seconds mode: the share to watch (percent), the seconds that means (0 while the duration isn't
 * known), what the server has credited, and the duration, in seconds.
 */
export interface Seconds { threshold: number; needed: number; watched: number; duration: number }

/**
 * What the server put in front of the lesson body (FluentCommunity::mark()). `seconds` only in
 * seconds mode. `relock` (only when true): un-completing would leave the lesson locked on the
 * server (FC's own video gate, or a replaced video), so FC's button must not be unlocked then.
 */
export interface Marker { lesson: number; course: number; media: string; done: boolean; auto: boolean; relock?: true; seconds?: Seconds }

/**
 * 'none' removes the notice. 'unsaved': seconds mode, pending, and the last progress report
 * failed (it will be tried again). 'stopped': likewise, but the player stopped reporting for this
 * page: a reload is needed.
 */
export type NoticeKey = 'none' | 'pending' | 'done' | 'completing' | 'retrying' | 'failed' | 'unsaved' | 'stopped';
/** idle: waiting for the video to end; posting: a request is in flight; waiting: a retry is scheduled. */
export type Phase = 'idle' | 'posting' | 'waiting' | 'done' | 'failed';

export interface LessonState {
  marker: Marker;
  phase: Phase;
  /** Failed network/server attempts so far. */
  failures: number;
  /** The nonce has been renewed once for this report. */
  renewed: boolean;
  /** Bumped whenever a request or timer becomes stale (a reset, a new report). */
  token: number;
}

export type LessonEvent =
  | { type: 'ended'; media: string }
  | { type: 'success'; token: number; auto: boolean; watched?: boolean }
  | { type: 'error'; token: number; status: number; code: string; watched?: number; needed?: number }
  | { type: 'timer'; token: number }
  | { type: 'unwatched' }
  /** Seconds mode: the server's credited seconds and duration for this video (a cueflag:progress event). */
  | { type: 'progress'; media: string; watched: number; duration: number }
  /** Seconds mode: a progress report couldn't be saved (cueflag:progress with ok: false); `final`: no more this page. */
  | { type: 'unsaved'; media: string; final?: boolean };

export type Effect =
  | { type: 'post'; token: number }
  | { type: 'wait'; ms: number; token: number }
  | { type: 'renew' }
  | { type: 'notice'; key: NoticeKey }
  | { type: 'dispatch'; name: string; detail: { lessonId: number; courseId: number } };

export const MAX_ATTEMPTS = 5;
export const BACKOFF_MS = [2000, 4000, 8000, 16000];
export const NONCE_RETRY_MS = 3000;
export const TIMEOUT_MS = 15000;
export const NONCE_CODE = 'rest_cookie_invalid_nonce';
/** The server's answer while it hasn't credited enough of the video (seconds mode). */
export const NOT_ENOUGH = 'cueflag_fc_not_enough';

const positive = (v: unknown): v is number => typeof v === 'number' && Number.isSafeInteger(v) && v > 0;
const seconds = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v) && v >= 0;

/**
 * Seconds needed for `threshold` % of `duration` seconds: FluentCommunity::needed()'s rule, on whole
 * deciseconds (the route's precision), rounded up to a whole second; 0 while the duration is unknown.
 */
export function neededFor(threshold: number, duration: number): number {
  const ds = Math.round(duration * 10);
  return ds > 0 ? Math.ceil((threshold * ds) / 1000) : 0;
}

/** Seconds mode's fields from the marker; null when any is off, undefined for playhead mode. */
function parseSeconds(data: Record<string, unknown>): Seconds | null | undefined {
  const { mode, threshold, needed, watched, duration } = data;
  if (mode === undefined || mode === 'playhead') return undefined;
  if (mode !== 'seconds') return null;
  if (!positive(threshold) || threshold > 100) return null;
  if (typeof needed !== 'number' || !Number.isSafeInteger(needed) || needed < 0) return null;
  if (!seconds(watched) || !seconds(duration)) return null;
  return { threshold, needed, watched, duration };
}

/** FluentCommunity::MEDIA_KEY (Progress\Store::KEY), the route's and required()'s pattern: keep the two identical. */
export const MEDIA_KEY = /^(?:mux:[A-Za-z0-9]{1,128}|(?:file:[0-9a-f]{32}|bunny:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|youtube:[A-Za-z0-9_-]{11}|vimeo:[0-9]{1,12}))$/;

/** The marker from its attribute's JSON; null unless every field has the expected type. */
export function parseMarker(text: string | null | undefined): Marker | null {
  if (!text) return null;
  let data: unknown;
  try { data = JSON.parse(text); } catch { return null; }
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
  const { lesson, course, media, done, auto, relock } = data as Record<string, unknown>;
  if (!positive(lesson) || !positive(course)) return null;
  if (typeof media !== 'string' || !MEDIA_KEY.test(media)) return null;
  if (typeof done !== 'boolean' || typeof auto !== 'boolean') return null;
  if (relock !== undefined && typeof relock !== 'boolean') return null;
  const mode = parseSeconds(data as Record<string, unknown>);
  if (mode === null) return null;
  const base: Marker = relock === true ? { lesson, course, media, done, auto, relock: true } : { lesson, course, media, done, auto };
  return mode ? { ...base, seconds: mode } : base;
}

export function initial(marker: Marker): { state: LessonState; effects: Effect[] } {
  const state: LessonState = { marker, phase: marker.done ? 'done' : 'idle', failures: 0, renewed: false, token: 0 };
  return { state, effects: marker.done ? [] : [{ type: 'notice', key: 'pending' }] };
}

const stay = (state: LessonState) => ({ state, effects: [] as Effect[] });

export function next(state: LessonState, event: LessonEvent): { state: LessonState; effects: Effect[] } {
  const { marker } = state;
  switch (event.type) {
    case 'ended': {
      if (marker.seconds) return stay(state); // seconds mode: reaching the end proves nothing
      if (event.media !== marker.media) return stay(state);
      if (state.phase !== 'idle' && state.phase !== 'failed') return stay(state); // done, posting or waiting
      const token = state.token + 1;
      return { state: { ...state, phase: 'posting', failures: 0, renewed: false, token }, effects: [{ type: 'post', token }] };
    }
    case 'timer': {
      if (state.phase !== 'waiting' || event.token !== state.token) return stay(state);
      return { state: { ...state, phase: 'posting' }, effects: [{ type: 'post', token: state.token }] };
    }
    case 'success': {
      if (state.phase !== 'posting' || event.token !== state.token) return stay(state);
      const done = { ...state, phase: 'done' as const, marker: { ...marker, done: true } };
      // FC's own video gate is still unsatisfied: recorded, but nothing to unlock yet.
      if (event.watched === false) return { state: done, effects: [{ type: 'notice', key: 'none' }] };
      const detail = { lessonId: marker.lesson, courseId: marker.course };
      const effects: Effect[] = [
        { type: 'notice', key: event.auto ? 'completing' : 'done' },
        { type: 'dispatch', name: 'FComLessonVideoWatched', detail },
      ];
      if (event.auto) effects.push({ type: 'dispatch', name: 'FComLessonVideoFullyWatched', detail });
      return { state: done, effects };
    }
    case 'error': {
      if (state.phase !== 'posting' || event.token !== state.token) return stay(state);
      if (marker.seconds && event.status === 409 && event.code === NOT_ENOUGH) {
        // The server hasn't credited enough yet: its numbers, and wait for more. Never a failure.
        const watched = seconds(event.watched) ? event.watched : marker.seconds.watched;
        const needed = typeof event.needed === 'number' && Number.isSafeInteger(event.needed) && event.needed >= 0 ? event.needed : marker.seconds.needed;
        return {
          state: { ...state, phase: 'idle', failures: 0, renewed: false, marker: { ...marker, seconds: { ...marker.seconds, watched, needed } } },
          effects: [{ type: 'notice', key: 'pending' }],
        };
      }
      if (event.status === 403 && event.code === NONCE_CODE && !state.renewed) {
        return { state: { ...state, phase: 'waiting', renewed: true }, effects: [{ type: 'renew' }, { type: 'wait', ms: NONCE_RETRY_MS, token: state.token }] };
      }
      const transient = event.status === 0 || event.status === 408 || event.status === 429 || event.status >= 500;
      const failures = state.failures + 1;
      if (!transient || failures >= MAX_ATTEMPTS) {
        return { state: { ...state, phase: 'failed', failures }, effects: [{ type: 'notice', key: 'failed' }] };
      }
      return {
        state: { ...state, phase: 'waiting', failures },
        effects: [{ type: 'notice', key: 'retrying' }, { type: 'wait', ms: BACKOFF_MS[failures - 1] ?? BACKOFF_MS[BACKOFF_MS.length - 1], token: state.token }],
      };
    }
    case 'unwatched': {
      // FC's SPA un-completed the lesson and set its video_watched to false. The server kept the
      // pass and turned auto-complete off (owner, plan Q5): unlock the button again, by hand only.
      const token = state.token + 1;
      if (marker.relock) {
        // The server would refuse (FC's own gate wants its video again, or the video was
        // replaced): locked again, and watched again, as before Phase 2. Still by hand.
        return {
          state: { ...state, phase: 'idle', failures: 0, renewed: false, token, marker: { ...marker, done: false, auto: false } },
          effects: [{ type: 'notice', key: 'pending' }],
        };
      }
      return {
        state: { ...state, phase: 'done', failures: 0, renewed: false, token, marker: { ...marker, done: true, auto: false } },
        effects: [
          { type: 'notice', key: 'none' },
          { type: 'dispatch', name: 'FComLessonVideoWatched', detail: { lessonId: marker.lesson, courseId: marker.course } },
        ],
      };
    }
    case 'progress': {
      const current = marker.seconds;
      if (!current || event.media !== marker.media || !seconds(event.watched) || !seconds(event.duration)) return stay(state);
      if (state.phase !== 'idle' && state.phase !== 'failed') return stay(state); // posting, waiting or done
      const counted: Seconds = { ...current, watched: event.watched, duration: event.duration, needed: neededFor(current.threshold, event.duration) };
      const updated = { ...state, marker: { ...marker, seconds: counted } };
      if (counted.needed > 0 && counted.watched >= counted.needed) {
        const token = state.token + 1;
        return {
          state: { ...updated, phase: 'posting', failures: 0, renewed: false, token },
          effects: [{ type: 'notice', key: 'pending' }, { type: 'post', token }],
        };
      }
      // A failed report keeps its message until a reach tries again.
      return { state: updated, effects: state.phase === 'idle' ? [{ type: 'notice', key: 'pending' }] : [] };
    }
    case 'unsaved': {
      if (!marker.seconds || event.media !== marker.media || state.phase !== 'idle') return stay(state);
      return { state, effects: [{ type: 'notice', key: event.final ? 'stopped' : 'unsaved' }] };
    }
  }
}

/**
 * The result of one report: a success, or an error whose status is 0 for a network failure or
 * timeout. A 409 cueflag_fc_not_enough carries the server's `watched` and `needed` seconds.
 */
export type Result =
  | { type: 'success'; auto: boolean; watched: boolean }
  | { type: 'error'; status: number; code: string; watched?: number; needed?: number };

/** POST the report once. Never throws. */
export async function report(
  doFetch: typeof fetch,
  rest: string,
  nonce: string,
  marker: Marker,
  timeoutMs: number = TIMEOUT_MS,
): Promise<Result> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const headers: Record<string, string> = { 'Content-Type': 'application/json' };
    if (nonce) headers['X-WP-Nonce'] = nonce;
    const response = await doFetch(rest, {
      method: 'POST',
      credentials: 'same-origin',
      redirect: 'error',
      headers,
      body: JSON.stringify({ course: marker.course, lesson: marker.lesson, media: marker.media }),
      signal: controller.signal,
    });
    let body: unknown = null;
    try { body = await response.json(); } catch { /* not JSON */ }
    const data = body && typeof body === 'object' ? (body as Record<string, unknown>) : {};
    if (response.ok) {
      // watched:false is a success too: the record is saved, but FC's own video gate isn't satisfied.
      return typeof data.watched === 'boolean' ? { type: 'success', auto: data.auto === true, watched: data.watched } : { type: 'error', status: 0, code: '' };
    }
    const code = typeof data.code === 'string' ? data.code : '';
    const extra = data.data && typeof data.data === 'object' ? (data.data as Record<string, unknown>) : {};
    const counts = response.status === 409 && code === NOT_ENOUGH && seconds(extra.watched) && typeof extra.needed === 'number' && Number.isSafeInteger(extra.needed) && extra.needed >= 0
      ? { watched: extra.watched, needed: extra.needed }
      : {};
    return { type: 'error', status: response.status, code, ...counts };
  } catch {
    return { type: 'error', status: 0, code: '' };
  } finally {
    clearTimeout(timer);
  }
}
