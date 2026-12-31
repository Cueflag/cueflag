import storePhp from '../../cueflag/includes/Progress/Store.php?raw';
import videoSourcePhp from '../../cueflag/includes/VideoSource.php?raw';
import { describe, expect, it, vi } from 'vitest';
import { initial, next, MEDIA_KEY, parseMarker, report, type Effect, type LessonEvent, type LessonState, type Marker } from '../../src/fc/lesson';
import { readConfig } from '../../src/fc/config';

const marker: Marker = { lesson: 21, course: 7, media: 'mux:abc', done: false, auto: true };
const fresh = (m: Partial<Marker> = {}) => initial({ ...marker, ...m });

function run(state: LessonState, ...events: LessonEvent[]) {
  let s = state;
  const all: Effect[] = [];
  for (const e of events) { const r = next(s, e); s = r.state; all.push(...r.effects); }
  return { state: s, effects: all };
}
const posting = () => run(fresh().state, { type: 'ended', media: 'mux:abc' }).state;

describe('parseMarker', () => {
  it('reads the server shape', () => {
    expect(parseMarker(JSON.stringify(marker))).toEqual(marker);
  });
  it.each([
    ['empty', ''],
    ['not json', '{'],
    ['an array', '[]'],
    ['a string lesson', JSON.stringify({ ...marker, lesson: '21' })],
    ['a zero course', JSON.stringify({ ...marker, course: 0 })],
    ['a fractional lesson', JSON.stringify({ ...marker, lesson: 1.5 })],
    ['a non-mux media', JSON.stringify({ ...marker, media: 'x:abc' })],
    ['a missing media', JSON.stringify({ ...marker, media: undefined })],
    ['a non-boolean done', JSON.stringify({ ...marker, done: 'no' })],
    ['a missing auto', JSON.stringify({ ...marker, auto: undefined })],
    ['a media id over 128 characters', JSON.stringify({ ...marker, media: 'mux:' + 'a'.repeat(129) })],
    ['an empty media id', JSON.stringify({ ...marker, media: 'mux:' })],
  ])('is null for %s', (_n, text) => expect(parseMarker(text)).toBeNull());
  it('is null for no text', () => expect(parseMarker(null)).toBeNull());
  it('reads relock: true is kept, false is the same as none, anything else refuses the marker', () => {
    expect(parseMarker(JSON.stringify({ ...marker, relock: true }))).toEqual({ ...marker, relock: true });
    expect(parseMarker(JSON.stringify({ ...marker, relock: false }))).toEqual(marker);
    expect(parseMarker(JSON.stringify({ ...marker, relock: 'yes' }))).toBeNull();
  });
  it('takes a media id of 128 characters, as FluentCommunity::MEDIA_KEY does', () => {
    const long = { ...marker, media: 'mux:' + 'a'.repeat(128) };
    expect(parseMarker(JSON.stringify(long))).toEqual(long);
  });
  it('takes the keys of videos that are not on Mux, with the pattern PHP has', () => {
    const video = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
    for (const media of [`file:${'0f'.repeat(16)}`, `bunny:vz-0a1b2c3d-4e5/${video}`]) {
      expect(parseMarker(JSON.stringify({ ...marker, media }))).toEqual({ ...marker, media });
    }
    for (const media of [`file:${'0f'.repeat(15)}`, `file:${'0F'.repeat(16)}`, `bunny:${video}`, `bunny:a.b/${video}`, `bunny:vz-1/${video}x`, `bunny:vz-1/${video.toUpperCase()}`]) {
      expect(parseMarker(JSON.stringify({ ...marker, media })), media).toBeNull();
    }
    const php = (source: string, name: string) => new RegExp(`const ${name}\\s*=\\s*(.+);`).exec(source)![1];
    const uuid = /'(.+)'/.exec(php(videoSourcePhp, 'UUID'))![1];
    const key = php(videoSourcePhp, 'KEY').replace("' . self::UUID . '", uuid).slice(1, -1);
    const all = php(storePhp, 'KEY').replace("' . VideoSource::KEY . '", key);
    expect(`~${MEDIA_KEY.source.replaceAll('\\/', '/')}~D`).toBe(all.slice(1, -1));
  });
});

describe('initial', () => {
  it('shows the pending notice', () => {
    const r = fresh();
    expect(r.state.phase).toBe('idle');
    expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }]);
  });
  it('shows no notice when already done', () => {
    const r = fresh({ done: true });
    expect(r.state.phase).toBe('done');
    expect(r.effects).toEqual([]);
  });
});

describe('next: the report', () => {
  it('posts when the required video ends', () => {
    const r = run(fresh().state, { type: 'ended', media: 'mux:abc' });
    expect(r.state.phase).toBe('posting');
    expect(r.effects).toEqual([{ type: 'post', token: 1 }]);
  });
  it('ignores an ended event for another media key', () => {
    const s = fresh().state;
    const r = next(s, { type: 'ended', media: 'mux:other' });
    expect(r.state).toBe(s);
    expect(r.effects).toEqual([]);
  });
  it('ignores an ended event when already done', () => {
    const r = next(fresh({ done: true }).state, { type: 'ended', media: 'mux:abc' });
    expect(r.effects).toEqual([]);
  });
  it('ignores a duplicate ended while posting or waiting', () => {
    const p = posting();
    expect(next(p, { type: 'ended', media: 'mux:abc' }).effects).toEqual([]);
    const w = run(p, { type: 'error', token: 1, status: 0, code: '' }).state;
    expect(w.phase).toBe('waiting');
    expect(next(w, { type: 'ended', media: 'mux:abc' }).effects).toEqual([]);
  });
  it('auto: notice, watched, then fully watched, with numeric ids', () => {
    const r = run(posting(), { type: 'success', token: 1, auto: true });
    expect(r.state.phase).toBe('done');
    expect(r.state.marker.done).toBe(true);
    const detail = { lessonId: 21, courseId: 7 };
    expect(r.effects).toEqual([
      { type: 'notice', key: 'completing' },
      { type: 'dispatch', name: 'FComLessonVideoWatched', detail },
      { type: 'dispatch', name: 'FComLessonVideoFullyWatched', detail },
    ]);
  });
  it('manual: only watched', () => {
    const r = run(posting(), { type: 'success', token: 1, auto: false });
    expect(r.effects.map((e) => e.type === 'dispatch' ? e.name : e.type === 'notice' ? e.key : e.type)).toEqual(['done', 'FComLessonVideoWatched']);
  });
  it('records but does not unlock while FC\'s own video gate is unsatisfied', () => {
    const r = run(posting(), { type: 'success', token: 1, auto: true, watched: false });
    expect(r.state.phase).toBe('done');
    expect(r.effects).toEqual([{ type: 'notice', key: 'none' }]);
  });
  it('ignores a success that is not for the request in flight', () => {
    expect(next(posting(), { type: 'success', token: 9, auto: true }).effects).toEqual([]);
    expect(next(fresh().state, { type: 'success', token: 0, auto: true }).effects).toEqual([]);
  });
});

describe('next: errors', () => {
  it('renews the nonce once and retries after 3 s', () => {
    const r = run(posting(), { type: 'error', token: 1, status: 403, code: 'rest_cookie_invalid_nonce' });
    expect(r.state.phase).toBe('waiting');
    expect(r.effects).toEqual([{ type: 'renew' }, { type: 'wait', ms: 3000, token: 1 }]);
    const again = run(r.state, { type: 'timer', token: 1 });
    expect(again.state.phase).toBe('posting');
    expect(again.effects).toEqual([{ type: 'post', token: 1 }]);
    const second = run(again.state, { type: 'error', token: 1, status: 403, code: 'rest_cookie_invalid_nonce' });
    expect(second.state.phase).toBe('failed');
    expect(second.effects).toEqual([{ type: 'notice', key: 'failed' }]);
  });
  it.each([[401, ''], [403, 'cueflag_fc_not_enrolled'], [403, 'cueflag_fc_locked'], [404, 'cueflag_fc_not_found'], [404, 'cueflag_fc_not_counted'], [400, 'rest_invalid_param']])(
    'stops on a %s %s',
    (status, code) => {
      const r = run(posting(), { type: 'error', token: 1, status, code });
      expect(r.state.phase).toBe('failed');
      expect(r.effects).toEqual([{ type: 'notice', key: 'failed' }]);
    },
  );
  it('backs off 2, 4, 8, 16 s on network errors and 5xx, then fails after 5 attempts', () => {
    let s = posting();
    const waits: number[] = [];
    for (const status of [0, 500, 502, 0]) {
      const r = next(s, { type: 'error', token: 1, status, code: '' });
      expect(r.effects[0]).toEqual({ type: 'notice', key: 'retrying' });
      waits.push((r.effects[1] as { ms: number }).ms);
      s = next(r.state, { type: 'timer', token: 1 }).state;
      expect(s.phase).toBe('posting');
    }
    expect(waits).toEqual([2000, 4000, 8000, 16000]);
    const last = next(s, { type: 'error', token: 1, status: 0, code: '' });
    expect(last.state.phase).toBe('failed');
    expect(last.effects).toEqual([{ type: 'notice', key: 'failed' }]);
  });
  it.each([408, 429])('retries on a %i', (status) => {
    const r = run(posting(), { type: 'error', token: 1, status, code: '' });
    expect(r.state.phase).toBe('waiting');
    expect(r.effects[0]).toEqual({ type: 'notice', key: 'retrying' });
  });
  it('a later video end retries after a failure', () => {
    const failed = run(posting(), { type: 'error', token: 1, status: 404, code: 'cueflag_fc_not_counted' }).state;
    const r = next(failed, { type: 'ended', media: 'mux:abc' });
    expect(r.state.phase).toBe('posting');
    expect(r.effects).toEqual([{ type: 'post', token: 2 }]);
  });
  it('ignores errors and timers from a stale token', () => {
    expect(next(posting(), { type: 'error', token: 0, status: 0, code: '' }).effects).toEqual([]);
    expect(next(posting(), { type: 'timer', token: 1 }).effects).toEqual([]);
  });
});

describe('next: unwatched (owner, plan Q5: un-completing keeps the pass, by hand from then on)', () => {
  // Replaces Phase 3's "clears done and shows pending again": the server kept the record and set the
  // manual flag; FC's SPA has just set video_watched = false, so the button is unlocked again.
  const detail = { lessonId: 21, courseId: 7 };
  it('stays done, turns auto off, removes the notice and tells FC the video is watched', () => {
    const r = next(fresh({ done: true }).state, { type: 'unwatched' });
    expect(r.state.phase).toBe('done');
    expect(r.state.marker).toMatchObject({ done: true, auto: false });
    expect(r.effects).toEqual([{ type: 'notice', key: 'none' }, { type: 'dispatch', name: 'FComLessonVideoWatched', detail }]);
  });
  it('never dispatches FC\'s "fully watched" (auto-complete) again, even when the video ends again', () => {
    const r = run(fresh({ done: true }).state, { type: 'unwatched' }, { type: 'ended', media: 'mux:abc' });
    expect(r.effects.some((e) => e.type === 'dispatch' && e.name === 'FComLessonVideoFullyWatched')).toBe(false);
    expect(r.effects.some((e) => e.type === 'post')).toBe(false);
  });
  it('in seconds mode too', () => {
    const r = next(initial({ ...marker, seconds: { threshold: 70, needed: 378, watched: 100, duration: 540 } }).state, { type: 'unwatched' });
    expect(r.state.phase).toBe('done');
    expect(r.effects).toEqual([{ type: 'notice', key: 'none' }, { type: 'dispatch', name: 'FComLessonVideoWatched', detail }]);
  });
  it('relock (FC\'s own gate, or a replaced video): locked again, pending, and FC is told nothing', () => {
    for (const m of [{ ...marker, relock: true as const }, { ...marker, relock: true as const, seconds: { threshold: 70, needed: 378, watched: 100, duration: 540 } }]) {
      const r = next(initial({ ...m, done: true }).state, { type: 'unwatched' });
      expect(r.state.phase).toBe('idle');
      expect(r.state.marker).toMatchObject({ done: false, auto: false });
      expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }]);
    }
  });
  it('relock, playhead mode: watching to the end again reports it, and FC is told only after the server agrees', () => {
    const r = run(initial({ ...marker, relock: true, done: true }).state, { type: 'unwatched' }, { type: 'ended', media: 'mux:abc' });
    expect(r.effects.at(-1)).toEqual({ type: 'post', token: 2 });
    const s = next(r.state, { type: 'success', token: 2, auto: false, watched: true });
    expect(s.effects).toEqual([{ type: 'notice', key: 'done' }, { type: 'dispatch', name: 'FComLessonVideoWatched', detail }]);
  });
  it('makes an in-flight request and a scheduled retry stale', () => {
    const p = posting();
    const u = next(p, { type: 'unwatched' }).state;
    expect(next(u, { type: 'success', token: 1, auto: true }).effects).toEqual([]);
    const w = run(p, { type: 'error', token: 1, status: 0, code: '' }).state;
    const u2 = next(w, { type: 'unwatched' }).state;
    expect(next(u2, { type: 'timer', token: 1 }).effects).toEqual([]);
  });
});

describe('seconds mode (Phase 2, Task 6)', () => {
  const seconds = { threshold: 70, needed: 378, watched: 180, duration: 540 };
  const serverMarker = { ...marker, mode: 'seconds', threshold: 70, needed: 378, watched: 180, duration: 540 };
  const start = (s: Partial<typeof seconds> = {}) => initial({ ...marker, seconds: { ...seconds, ...s } }).state;
  const progress = (watched: number, duration = 540, media = 'mux:abc'): LessonEvent => ({ type: 'progress', media, watched, duration });

  describe('parseMarker', () => {
    it('reads the seconds fields into `seconds`', () => {
      expect(parseMarker(JSON.stringify(serverMarker))).toEqual({ ...marker, seconds });
    });
    it('a playhead marker, said or not, has no `seconds`', () => {
      expect(parseMarker(JSON.stringify({ ...marker, mode: 'playhead' }))).toEqual(marker);
    });
    it.each([
      ['an unknown mode', { mode: 'minutes' }],
      ['a threshold of 0', { threshold: 0 }],
      ['a threshold over 100', { threshold: 101 }],
      ['a fractional threshold', { threshold: 7.5 }],
      ['a negative needed', { needed: -1 }],
      ['a fractional needed', { needed: 1.5 }],
      ['a string watched', { watched: '3' }],
      ['a negative duration', { duration: -2 }],
      ['a missing duration', { duration: undefined }],
    ])('is null for %s', (_n, over) => expect(parseMarker(JSON.stringify({ ...serverMarker, ...over }))).toBeNull());
  });

  it('starts pending, with the marker\'s numbers', () => {
    const r = initial({ ...marker, seconds });
    expect(r.state.phase).toBe('idle');
    expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }]);
  });

  it('ignores the video ending: only the seconds count', () => {
    const s = start();
    expect(next(s, { type: 'ended', media: 'mux:abc' })).toEqual({ state: s, effects: [] });
  });

  it('a progress event updates the numbers, needed worked out like the server (whole seconds, rounded up)', () => {
    const r = next(start(), progress(200, 555.5));
    expect(r.state.phase).toBe('idle');
    expect(r.state.marker.seconds).toEqual({ threshold: 70, needed: 389, watched: 200, duration: 555.5 });
    expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }]);
  });

  it('posts once watched reaches needed, through the same report machinery', () => {
    const below = next(start(), progress(377));
    expect(below.effects.some((e) => e.type === 'post')).toBe(false);
    const r = next(below.state, progress(378));
    expect(r.state.phase).toBe('posting');
    expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }, { type: 'post', token: 1 }]);
    const done = next(r.state, { type: 'success', token: 1, auto: true });
    expect(done.state.phase).toBe('done');
    expect(done.effects.map((e) => e.type === 'dispatch' ? e.name : e.type === 'notice' ? e.key : e.type)).toEqual(['completing', 'FComLessonVideoWatched', 'FComLessonVideoFullyWatched']);
  });

  it('a threshold of 100 % needs the whole duration; an exact multiple needs no rounding', () => {
    const s = start({ threshold: 100 });
    expect(next(s, progress(539.9)).state.phase).toBe('idle');
    expect(next(s, progress(540)).state.phase).toBe('posting');
    expect(next(start({ threshold: 50 }), progress(270, 540)).state.marker.seconds?.needed).toBe(270);
  });

  it('never posts while the duration is unknown', () => {
    const r = next(start({ needed: 0, duration: 0, watched: 0 }), progress(30, 0));
    expect(r.state.phase).toBe('idle');
    expect(r.state.marker.seconds).toMatchObject({ needed: 0, watched: 30, duration: 0 });
  });

  it('ignores progress for another video, numbers that aren\'t, and events while posting, waiting or done', () => {
    const s = start();
    expect(next(s, progress(400, 540, 'mux:other')).state).toBe(s);
    expect(next(s, progress(Number.NaN)).state).toBe(s);
    expect(next(s, progress(-1)).state).toBe(s);
    expect(next(s, progress(400, Number.POSITIVE_INFINITY)).state).toBe(s);
    const p = next(s, progress(400)).state;
    expect(next(p, progress(500)).effects).toEqual([]);
    const done = initial({ ...marker, done: true, seconds }).state;
    expect(next(done, progress(500)).effects).toEqual([]);
  });

  it('a progress event in playhead mode does nothing', () => {
    const s = fresh().state;
    expect(next(s, progress(9999))).toEqual({ state: s, effects: [] });
  });

  it('409 cueflag_fc_not_enough: back to idle with the server\'s numbers, never failed, no retry', () => {
    const p = next(start(), progress(400)).state;
    const r = next(p, { type: 'error', token: 1, status: 409, code: 'cueflag_fc_not_enough', watched: 350, needed: 378 });
    expect(r.state.phase).toBe('idle');
    expect(r.state.failures).toBe(0);
    expect(r.state.marker.seconds).toMatchObject({ watched: 350, needed: 378 });
    expect(r.effects).toEqual([{ type: 'notice', key: 'pending' }]);
    // The next answer that reaches the server's needed posts again.
    expect(next(r.state, progress(378)).effects).toContainEqual({ type: 'post', token: 2 });
  });

  it('a 409 without numbers keeps the client\'s and still goes idle', () => {
    const p = next(start(), progress(400)).state;
    const r = next(p, { type: 'error', token: 1, status: 409, code: 'cueflag_fc_not_enough' });
    expect(r.state.phase).toBe('idle');
    expect(r.state.marker.seconds).toMatchObject({ watched: 400, needed: 378 });
  });

  it('a later reach retries after a failure', () => {
    const p = next(start(), progress(400)).state;
    const failed = next(p, { type: 'error', token: 1, status: 404, code: 'cueflag_fc_not_counted' }).state;
    expect(failed.phase).toBe('failed');
    expect(next(failed, progress(390)).effects).toContainEqual({ type: 'post', token: 2 });
    expect(next({ ...failed, marker: { ...failed.marker, seconds: { ...seconds } } }, progress(100)).effects).toEqual([]);
  });

  it('a sync failure shows the unsaved notice while pending; the next answer brings the numbers back', () => {
    const s = start();
    const u = next(s, { type: 'unsaved', media: 'mux:abc' });
    expect(u.effects).toEqual([{ type: 'notice', key: 'unsaved' }]);
    expect(next(u.state, progress(200)).effects).toEqual([{ type: 'notice', key: 'pending' }]);
    expect(next(s, { type: 'unsaved', media: 'mux:other' }).effects).toEqual([]);
    expect(next(fresh().state, { type: 'unsaved', media: 'mux:abc' }).effects).toEqual([]); // playhead mode
    expect(next(initial({ ...marker, done: true, seconds }).state, { type: 'unsaved', media: 'mux:abc' }).effects).toEqual([]);
  });

  it('a final sync failure (the tracker stopped for this page) asks for a reload instead', () => {
    const s = start({ watched: 100 });
    expect(next(s, { type: 'unsaved', media: 'mux:abc', final: true }).effects).toEqual([{ type: 'notice', key: 'stopped' }]);
    expect(next(s, { type: 'unsaved', media: 'mux:abc', final: false }).effects).toEqual([{ type: 'notice', key: 'unsaved' }]);
  });
});

describe('report', () => {
  const json = (status: number, body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status }));
  it('posts the three ids with the nonce and strict options', async () => {
    const f = json(200, { watched: true, auto: true });
    const r = await report(f as unknown as typeof fetch, 'https://x.test/r', 'n1', marker);
    expect(r).toEqual({ type: 'success', auto: true, watched: true });
    const [url, init] = f.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://x.test/r');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    expect(init.redirect).toBe('error');
    expect((init.headers as Record<string, string>)['X-WP-Nonce']).toBe('n1');
    expect(JSON.parse(init.body as string)).toEqual({ course: 7, lesson: 21, media: 'mux:abc' });
  });
  it('reports the status and code of a WP error', async () => {
    expect(await report(json(403, { code: 'cueflag_fc_locked' }) as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'error', status: 403, code: 'cueflag_fc_locked' });
  });
  it('reads the server\'s numbers from a 409', async () => {
    const f = json(409, { code: 'cueflag_fc_not_enough', message: 'x', data: { status: 409, watched: 30.5, needed: 70 } });
    expect(await report(f as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'error', status: 409, code: 'cueflag_fc_not_enough', watched: 30.5, needed: 70 });
    const bad = json(409, { code: 'cueflag_fc_not_enough', data: { watched: 'x', needed: -1 } });
    expect(await report(bad as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'error', status: 409, code: 'cueflag_fc_not_enough' });
  });
  it('reports watched:false as a success that does not unlock', async () => {
    expect(await report(json(200, { watched: false, auto: true }) as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'success', auto: true, watched: false });
  });
  it('treats a 200 without a boolean watched as a transient error', async () => {
    expect(await report(json(200, { auto: true }) as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'error', status: 0, code: '' });
  });
  it('treats a network error as status 0', async () => {
    const f = vi.fn(async () => { throw new TypeError('down'); });
    expect(await report(f as unknown as typeof fetch, 'u', 'n', marker)).toEqual({ type: 'error', status: 0, code: '' });
  });
  it('aborts after the timeout', async () => {
    const f = vi.fn((_u: string, init: RequestInit) => new Promise<Response>((_res, rej) => init.signal!.addEventListener('abort', () => rej(new Error('aborted')))));
    expect(await report(f as unknown as typeof fetch, 'u', 'n', marker, 10)).toEqual({ type: 'error', status: 0, code: '' });
  });
  it('sends no nonce header when there is none', async () => {
    const f = json(401, { code: 'rest_not_logged_in' });
    await report(f as unknown as typeof fetch, 'u', '', marker);
    expect((f.mock.calls[0] as unknown as [string, RequestInit])[1].headers).not.toHaveProperty('X-WP-Nonce');
  });
});

describe('readConfig i18n', () => {
  const good = { js: '/a.js', css: '/a.css', rest: '/r', i18n: { pending: 'Watch' } };
  it('refuses a non-string i18n value', () => {
    expect(readConfig(JSON.stringify({ ...good, i18n: { pending: 5 } }), 'https://x.test')).toBeNull();
    expect(readConfig(JSON.stringify({ ...good, i18n: { pending: 'a', done: null } }), 'https://x.test')).toBeNull();
  });
  it('accepts strings', () => {
    expect(readConfig(JSON.stringify(good), 'https://x.test')?.i18n).toEqual({ pending: 'Watch' });
  });
});
