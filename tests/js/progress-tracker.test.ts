import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import type { ProgressConfig } from '../../src/lib/config';
import { ProgressStore, resetMemory, storageKey, type Entry } from '../../src/lib/progress-store';
import { ProgressTracker, SAVE_MS, SYNC_MS, trackerFor, type TrackedMedia } from '../../src/elements/progress';
import trackerSource from '../../src/elements/progress.ts?raw';
import controllerSource from '../../src/elements/cueflag-controller.ts?raw';
import chaptersSource from '../../src/elements/cueflag-chapters.ts?raw';
import pairSource from '../../src/elements/pair.ts?raw';

const KEY = 'mux:SiHX00Vwg02X';
const SITE = 'a1b2c3d4';
const ACCOUNT = '0123456789abcdef';
const ENDPOINT = '/wp-json/cueflag/v1/progress/';
const REF = 'R'.repeat(60);
const I18N = { resumed: 'Resumed at %s', startOver: 'Start over' };
const MEMBER: ProgressConfig = { account: ACCOUNT, site: SITE, endpoint: ENDPOINT, ref: REF, nonce: 'n0nce', i18n: I18N };
const VISITOR: ProgressConfig = { account: '', site: SITE, endpoint: '', ref: '', nonce: '', i18n: I18N };
const LOCAL_MEMBER: ProgressConfig = { ...MEMBER, endpoint: '', ref: '', nonce: '' };

class FakeStorage {
  readonly data = new Map<string, string>();
  sets = 0;
  getItem(key: string): string | null { return this.data.get(key) ?? null; }
  setItem(key: string, value: string): void { this.sets++; this.data.set(key, value); }
  removeItem(key: string): void { this.data.delete(key); }
}

class FakeMedia extends EventTarget implements TrackedMedia {
  currentTime = 0;
  duration = 600;
  paused = true;
  ended = false;
  seeking = false;
  playbackRate = 1;
  readyState = 4;
  localName = 'video';
  play = vi.fn(() => { this.paused = false; return Promise.resolve(); });
  fire(type: string): void { this.dispatchEvent(new Event(type)); }
}

interface Call { method: string; url: string; body: Record<string, unknown> | null; keepalive: boolean; nonce: string | undefined }

/** A server that remembers: POSTs merge into it (naively, in seconds), GETs read it. */
const srv = { version: 0, position: 0, ranges: [] as [number, number][] };
const merge = (a: [number, number][], b: [number, number][]): [number, number][] => {
  const all = [...a, ...b].sort((x, y) => x[0] - y[0] || x[1] - y[1]);
  const out: [number, number][] = [];
  for (const [s, e] of all) {
    const last = out[out.length - 1];
    if (last && s <= last[1]) last[1] = Math.max(last[1], e); else out.push([s, e]);
  }
  return out;
};
const row = () => ({ version: srv.version, position: srv.position, duration: 600, watched: 0, completed: false, ranges: srv.ranges });
const reply = (over: Record<string, unknown> = {}) => ({ version: 1, position: 0, duration: 600, watched: 0, completed: false, ranges: [], ...over });
const json = (data: unknown, status = 200, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json', ...headers } });

let storage: FakeStorage;
let media: FakeMedia;
let answers: Array<Response | Error | Promise<Response> | (() => Response | Promise<Response>)>;
let calls: Call[];
let fetcher: ReturnType<typeof vi.fn>;
let beacon: ReturnType<typeof vi.fn<(url: string, data: BodyInit) => boolean>>;
let chip: { visible: boolean; show: Mock<(time: string, onStartOver: () => void) => void>; hide: Mock<() => void>; startOver: (() => void) | null };
let near: (() => void) | null;
let leave: { hidden: () => void; pagehide: () => void } | null;
let log: Mock<(message: string) => void>;
let live: { value: string; renewed: string };
let renew: Mock<() => void>;

const store = (account = ACCOUNT) => new ProgressStore({ site: SITE, account, storage: () => storage as unknown as Storage });
const saved = (account = ACCOUNT) => store(account).get(KEY);
const seed = (entry: Partial<Entry>, account = ACCOUNT) => store(account).set(KEY, { pos: 0, dur: 6000, ranges: [], base: null, dirty: false, at: 0, ...entry });

function make(config: ProgressConfig = MEMBER, extra: { fc?: boolean; chip?: boolean; preview?: boolean } = {}): ProgressTracker {
  const tracker = new ProgressTracker({
    media,
    mediaKey: KEY,
    config,
    preview: extra.preview,
    store: store(config.account),
    chip: extra.chip === false ? null : chip,
    observe: (cb) => { near = cb; return () => { near = null; }; },
    listen: (handlers) => { leave = handlers; return () => { leave = null; }; },
    fetcher: fetcher as unknown as typeof fetch,
    beacon,
    nonce: extra.fc ? { liveNonce: () => live.value, renew } : undefined,
    wait: async () => { live.value = live.renewed; },
    log,
  });
  tracker.start();
  return tracker;
}

const userPlay = () => { media.paused = false; media.fire('play'); };
const userPause = () => { media.paused = true; media.fire('pause'); };
const settle = () => vi.advanceTimersByTimeAsync(0);

/** Plays `seconds` of video in half-second steps, the clock moving with it. */
async function playFor(seconds: number, step = 0.5): Promise<void> {
  for (let done = 0; done < seconds - 1e-9; done += step) {
    await vi.advanceTimersByTimeAsync(step * 1000);
    media.currentTime += step * media.playbackRate;
    media.fire('timeupdate');
  }
}

beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(1_700_000_000_000);
  resetMemory();
  Object.assign(srv, { version: 0, position: 0, ranges: [] });
  storage = new FakeStorage();
  media = new FakeMedia();
  answers = [];
  calls = [];
  fetcher = vi.fn(async (url: string, init: RequestInit) => {
    const headers = init.headers as Record<string, string>;
    calls.push({ method: init.method ?? 'GET', url, body: typeof init.body === 'string' ? JSON.parse(init.body) : null, keepalive: init.keepalive === true, nonce: headers['X-WP-Nonce'] });
    const next = answers.shift();
    if (next instanceof Error) throw next;
    if (typeof next === 'function') return next();
    if (next) return next;
    if (init.method === 'POST' && typeof init.body === 'string') {
      const body = JSON.parse(init.body) as { position: number; ranges: [number, number][]; ended: boolean };
      srv.version++;
      srv.position = body.ended ? 0 : body.position;
      srv.ranges = merge(srv.ranges, body.ranges);
    }
    return json(row());
  });
  beacon = vi.fn(() => true);
  chip = {
    visible: false, startOver: null,
    show: vi.fn((_time: string, cb: () => void) => { chip.visible = true; chip.startOver = cb; }),
    hide: vi.fn(() => { chip.visible = false; }),
  };
  near = null;
  leave = null;
  log = vi.fn<(message: string) => void>();
  live = { value: 'live-old', renewed: 'live-new' };
  renew = vi.fn<() => void>();
});
afterEach(() => { vi.useRealTimers(); });

describe('sampling', () => {
  it('credits what is played and never a seek', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    media.currentTime = 10;
    media.fire('timeupdate'); // sets the position
    await playFor(3);
    media.currentTime = 100; // a seek the player reports as seeking…
    media.seeking = true;
    media.fire('seeking');
    media.seeking = false;
    media.fire('seeked');
    await playFor(2);
    userPause();
    expect(saved()?.ranges).toEqual([[100, 130], [1000, 1020]]);
  });

  it('a jump the media never calls a seek is one anyway (more than 1.5 s at rate 1)', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    media.fire('timeupdate');
    await playFor(2);
    media.currentTime = 300;
    media.fire('timeupdate');
    await playFor(2);
    userPause();
    expect(saved()?.ranges).toEqual([[0, 20], [3000, 3020]]);
  });

  it('accepts the 3x speed from the menu: 2.5 s steps at rate 3', async () => {
    make(LOCAL_MEMBER);
    media.playbackRate = 3;
    userPlay();
    media.fire('timeupdate');
    for (let i = 0; i < 4; i++) { await vi.advanceTimersByTimeAsync(1000); media.currentTime += 3; media.fire('timeupdate'); }
    userPause();
    expect(saved()?.ranges).toEqual([[0, 120]]);
  });

  it('a signed player’s source swap and its restoring seek never credit', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    media.currentTime = 100;
    media.fire('timeupdate');
    await playFor(3);
    // The swap: the media empties, reads 0 with no metadata, and SignedPlayback restores the position at loadedmetadata.
    media.readyState = 0;
    media.currentTime = 0;
    media.fire('emptied');
    media.fire('timeupdate');
    media.fire('timeupdate');
    media.readyState = 1;
    media.currentTime = 103.5;
    media.seeking = true;
    media.fire('seeking');
    media.seeking = false;
    media.readyState = 4;
    media.fire('seeked');
    await playFor(2);
    userPause();
    expect(saved()?.ranges).toEqual([[1000, 1030], [1035, 1055]]);
    expect(saved()?.pos).toBe(1055);
  });

  it('the swap’s reset to 0 never becomes the saved position', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    media.currentTime = 100;
    media.fire('timeupdate');
    await playFor(2);
    media.readyState = 0;
    media.currentTime = 0;
    media.fire('emptied');
    media.fire('timeupdate');
    userPause(); // the page is left mid-swap
    expect(saved()?.pos).toBe(1020);
  });

  it('keeps at most 100 ranges however much the viewer jumps around', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    for (let i = 0; i < 150; i++) {
      media.currentTime = i * 20;
      media.seeking = true; media.fire('seeking'); media.seeking = false; media.fire('seeked');
      await playFor(1);
    }
    userPause();
    expect(saved()?.ranges.length).toBeLessThanOrEqual(100);
  });
});

describe('the local store', () => {
  it('saves at most every 5 s while playing, and at once on pause', async () => {
    make(VISITOR);
    userPlay();
    media.fire('timeupdate');
    const afterFirst = storage.sets;
    expect(afterFirst).toBe(1);
    await playFor(4);
    expect(storage.sets).toBe(afterFirst);
    await playFor(2);
    expect(storage.sets).toBe(afterFirst + 1);
    await playFor(2);
    expect(storage.sets).toBe(afterFirst + 1);
    userPause();
    expect(storage.sets).toBe(afterFirst + 2);
    expect(SAVE_MS).toBe(5000);
    expect(saved('')?.pos).toBe(80);
  });

  it('keys a visitor’s progress apart from a member’s: they never mix', async () => {
    make(VISITOR);
    userPlay();
    media.fire('timeupdate');
    await playFor(3);
    userPause();
    expect([...storage.data.keys()]).toEqual([storageKey(SITE, '')]);
    expect(saved(ACCOUNT)).toBeNull();
    const member = new FakeMedia();
    const second = new ProgressTracker({ media: member, mediaKey: KEY, config: LOCAL_MEMBER, store: store(ACCOUNT), chip: null, fetcher: fetcher as unknown as typeof fetch });
    second.start();
    member.paused = false;
    member.fire('play'); // a member who just logged in starts from their own: nothing to resume from the visitor's
    expect(member.currentTime).toBe(0);
  });

  it('carries on when storage throws: progress stays in memory for the page', async () => {
    const broken = new ProgressStore({ site: SITE, account: '', storage: () => { throw new DOMException('denied', 'SecurityError'); } });
    const first = new ProgressTracker({ media, mediaKey: KEY, config: VISITOR, store: broken, chip: null });
    first.start();
    userPlay();
    media.fire('timeupdate');
    await playFor(20);
    userPause();
    first.stop();
    const again = new FakeMedia();
    const second = new ProgressTracker({ media: again, mediaKey: KEY, config: VISITOR, store: new ProgressStore({ site: SITE, account: '', storage: () => null }), chip });
    second.start();
    again.paused = false;
    again.fire('play');
    expect(again.currentTime).toBe(20);
  });

  it('bounds what it saves: no entry past the cap of 100 ranges (eviction is the store’s test)', async () => {
    seed({ ranges: Array.from({ length: 150 }, (_, i) => [i * 10, i * 10 + 5] as [number, number]) });
    make(LOCAL_MEMBER);
    userPlay();
    userPause();
    expect(saved()?.ranges.length).toBeLessThanOrEqual(100);
  });
});

describe('resume', () => {
  const resumeFrom = (pos: number, dur = 12_000) => { media.duration = dur / 10; seed({ pos, dur }); };

  it('on the first play seeks to the saved position in the same task, and shows the chip', () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    expect(media.currentTime).toBe(754); // set synchronously by the play event
    expect(chip.show).toHaveBeenCalledWith('12:34', expect.any(Function));
  });

  it('only past 5 s and before 95 %', () => {
    for (const [pos, expected] of [[0, false], [50, false], [51, true], [3000, true], [5699, true], [5700, false], [6000, false]] as const) {
      media = new FakeMedia();
      chip.show.mockClear();
      resumeFrom(pos, 6000);
      const tracker = make(LOCAL_MEMBER);
      media.paused = false; media.fire('play');
      expect(chip.show.mock.calls.length > 0, `pos ${pos}`).toBe(expected);
      expect(media.currentTime, `pos ${pos}`).toBe(expected ? pos / 10 : 0);
      tracker.stop();
    }
  });

  it('resumes when the duration is not known yet', () => {
    resumeFrom(7540, 0);
    media.duration = Number.NaN;
    make(LOCAL_MEMBER);
    userPlay();
    expect(media.currentTime).toBe(754);
  });

  it('only on the first play of the page', () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    userPause();
    media.currentTime = 0;
    userPlay();
    expect(media.currentTime).toBe(0);
    expect(chip.show).toHaveBeenCalledOnce();
  });

  it('not when the playhead was already moved (a transcript or search link seeked, then played)', () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    media.currentTime = 42;
    userPlay();
    expect(media.currentTime).toBe(42);
    expect(chip.show).not.toHaveBeenCalled();
  });

  it('not when the player is already playing as the tracker starts (autoplay)', () => {
    resumeFrom(7540);
    media.paused = false;
    make(LOCAL_MEMBER);
    media.fire('play');
    expect(media.currentTime).toBe(0);
  });

  it('the jump to the resume point is not credited', async () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    media.fire('timeupdate');
    await playFor(2);
    userPause();
    expect(saved()?.ranges).toEqual([[7540, 7560]]);
  });

  it('works without a chip (a player with nowhere to put one)', () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER, { chip: false });
    userPlay();
    expect(media.currentTime).toBe(754);
  });

  it('"Start over" seeks to 0 and plays', () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    media.play.mockClear();
    chip.startOver?.();
    expect(media.currentTime).toBe(0);
    expect(media.play).toHaveBeenCalled();
  });

  it('the chip goes on a viewer’s seek, not on the resume’s own, nor a nudge under a second', async () => {
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    media.seeking = true;
    media.fire('seeking'); // the resume's own seek arrives as an event
    media.seeking = false;
    media.fire('seeked');
    expect(chip.hide).not.toHaveBeenCalled();
    media.currentTime = 754.5;
    media.seeking = true; media.fire('seeking'); media.seeking = false;
    expect(chip.hide).not.toHaveBeenCalled();
    media.currentTime = 100;
    media.seeking = true; media.fire('seeking'); media.seeking = false;
    expect(chip.hide).toHaveBeenCalledOnce();
  });

  it('a stop hides the chip', () => {
    resumeFrom(7540);
    const tracker = make(LOCAL_MEMBER);
    userPlay();
    tracker.stop();
    expect(chip.hide).toHaveBeenCalled();
  });
});

describe('ended', () => {
  it('saves position 0 and posts it with ended: true', async () => {
    seed({ pos: 5000, ranges: [[0, 5000]], base: 3 });
    make();
    userPlay();
    near?.();
    await settle();
    calls.length = 0;
    media.currentTime = 599.5;
    media.fire('timeupdate');
    await playFor(0.5);
    media.paused = true;
    media.ended = true;
    media.fire('pause'); // browsers fire pause, then ended
    media.fire('ended');
    await settle();
    expect(saved()?.pos).toBe(0);
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ method: 'POST', keepalive: true });
    expect(calls[0]!.body).toMatchObject({ position: 0, ended: true });
  });

  it('a replay is not "ended" any more', async () => {
    make();
    userPlay();
    media.currentTime = 600;
    media.paused = true; media.ended = true; media.fire('ended');
    await settle();
    media.ended = false; media.currentTime = 0;
    userPlay();
    await playFor(2);
    userPause();
    await settle();
    expect(calls.at(-1)!.body).toMatchObject({ ended: false });
    expect(saved()?.pos).toBeGreaterThan(0);
  });
});

describe('server sync: when', () => {
  it('a clean entry is fetched when the player comes within 200 px, once', async () => {
    make();
    expect(calls).toHaveLength(0);
    near?.();
    await settle();
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ method: 'GET', url: ENDPOINT + REF, keepalive: false, nonce: 'n0nce', body: null });
    userPlay(); // the first play has nothing left to trigger
    await settle();
    expect(calls).toHaveLength(1);
  });

  it('or on first play, whichever comes first: then the observer does nothing', async () => {
    make();
    userPlay();
    await settle();
    expect(calls).toHaveLength(1);
    expect(near).toBeNull(); // stopped observing
  });

  it('works without an IntersectionObserver: the first play syncs', async () => {
    const tracker = new ProgressTracker({ media, mediaKey: KEY, config: MEMBER, store: store(), chip: null, fetcher: fetcher as unknown as typeof fetch });
    tracker.start();
    userPlay();
    await settle();
    expect(calls).toHaveLength(1);
  });

  it('a dirty entry is POSTed first, with its base, and never fetched', async () => {
    seed({ pos: 1230, dur: 6000, ranges: [[0, 100]], base: 4, dirty: true });
    make();
    near?.();
    await settle();
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ method: 'POST', keepalive: false });
    expect(calls[0]!.body).toEqual({ base: 4, position: 123, duration: 600, ranges: [[0, 10]], ended: false });
  });

  it('adopts the answer: base = version, ranges = server ∪ local, the server’s position unless played', async () => {
    seed({ pos: 100, dur: 6000, ranges: [[500, 800]], base: 2 });
    answers.push(json(reply({ version: 7, position: 300, duration: 600, ranges: [[40, 120]] })));
    make();
    near?.();
    await settle();
    expect(saved()).toMatchObject({ base: 7, pos: 3000, dur: 6000, ranges: [[400, 1200]], dirty: false });
  });

  it('keeps what only this browser watched, and stays dirty until the server has it', async () => {
    seed({ pos: 100, dur: 6000, ranges: [[0, 100]], base: 2 });
    answers.push(json(reply({ version: 7, ranges: [[40, 120]] })));
    make();
    near?.();
    await settle();
    expect(saved()).toMatchObject({ base: 7, ranges: [[0, 100], [400, 1200]], dirty: true });
  });

  it('keeps the viewer’s own position when they played before the answer came', async () => {
    seed({ pos: 100, dur: 6000, base: 2 });
    let release: (r: Response) => void = () => {};
    answers.push(() => new Promise<Response>((resolve) => { release = resolve; }));
    make();
    near?.();
    await settle();
    media.currentTime = 100; // (the resume put it there)
    userPlay();
    await playFor(3);
    release(json(reply({ version: 9, position: 5000, ranges: [[0, 20]] })));
    await settle();
    expect(saved()?.pos).toBe(1030);
    expect(saved()?.base).toBe(9);
    expect(saved()?.ranges).toEqual([[0, 200], [1005, 1030]]);
  });

  it('a GET the viewer’s play outran is followed by a POST of what they watched', async () => {
    let release: (r: Response) => void = () => {};
    answers.push(() => new Promise<Response>((resolve) => { release = resolve; }));
    make();
    near?.();
    await settle();
    userPlay();
    await playFor(3);
    userPause(); // coalesced: the GET is still in flight
    release(json(reply({ version: 1 })));
    await settle();
    expect(calls.map((c) => c.method)).toEqual(['GET', 'POST']);
    expect(calls[1]!.body).toMatchObject({ base: 1, ranges: [[0.5, 3]] });
  });

  it('a visitor never talks to the server: no fetch, no beacon, whatever happens', async () => {
    const tracker = make(VISITOR);
    near?.();
    userPlay();
    await playFor(65);
    userPause();
    leave?.hidden();
    leave?.pagehide();
    tracker.stop();
    await settle();
    expect(fetcher).not.toHaveBeenCalled();
    expect(beacon).not.toHaveBeenCalled();
    expect(near).toBeNull(); // not even watching for the viewport
  });

  it('a member without a reference is a local-only member', async () => {
    make(LOCAL_MEMBER);
    near?.();
    userPlay();
    await playFor(65);
    userPause();
    await settle();
    expect(fetcher).not.toHaveBeenCalled();
    expect(saved()?.dirty).toBe(false);
  });
});

describe('server sync: writes', () => {
  it('while playing, one POST a minute and only when the ranges grew', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    await settle();
    calls.length = 0;
    await playFor(59);
    expect(calls).toHaveLength(0);
    await playFor(2);
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ method: 'POST', keepalive: false });
    expect(calls[0]!.body!.ranges).toEqual([[0, 59.5]]);
    expect(SYNC_MS).toBe(60_000);
    await playFor(60);
    expect(calls).toHaveLength(2);
  });

  it('a stalled player (playing, but time not moving) sends nothing more', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    await playFor(5);
    await vi.advanceTimersByTimeAsync(60_000); // the timer: this POST carries the 5 s
    await settle();
    calls.length = 0;
    await vi.advanceTimersByTimeAsync(180_000); // buffering: no timeupdate moves
    expect(calls).toHaveLength(0);
  });

  it('has no timer at all while paused', async () => {
    make();
    userPlay();
    await playFor(3);
    userPause();
    await settle();
    expect(vi.getTimerCount()).toBe(0);
  });

  it('pause, ended and hidden POST with keepalive', async () => {
    make();
    userPlay();
    await playFor(3);
    userPause();
    await settle();
    expect(calls.at(-1)).toMatchObject({ method: 'POST', keepalive: true });
    userPlay();
    await playFor(3);
    leave?.hidden();
    await settle();
    expect(calls.at(-1)).toMatchObject({ method: 'POST', keepalive: true });
    expect(calls.at(-1)!.body!.ranges).toBeDefined();
  });

  it('pagehide sends the beacon: form-encoded _wpnonce and data, to the endpoint and reference', async () => {
    make();
    userPlay();
    near?.();
    await settle();
    await playFor(4);
    calls.length = 0;
    leave?.pagehide();
    expect(beacon).toHaveBeenCalledOnce();
    const [url, data] = beacon.mock.calls[0]!;
    expect(url).toBe(ENDPOINT + REF);
    expect(data).toBeInstanceOf(URLSearchParams);
    const params = data as URLSearchParams;
    expect([...params.keys()]).toEqual(['_wpnonce', 'data']);
    expect(params.get('_wpnonce')).toBe('n0nce');
    expect(JSON.parse(params.get('data') ?? '')).toMatchObject({ base: 0, position: 4, duration: 600, ended: false });
    expect(calls).toHaveLength(0);
    expect(saved()?.dirty).toBe(true); // not acknowledged: the next load sends it again if the beacon was lost
  });

  it('pagehide sends nothing when there is nothing to send, or a request already carries it', async () => {
    make();
    near?.();
    await settle();
    leave?.pagehide();
    expect(beacon).not.toHaveBeenCalled();
    userPlay();
    await playFor(3);
    let release: (r: Response) => void = () => {};
    answers.push(() => new Promise<Response>((resolve) => { release = resolve; }));
    leave?.hidden(); // a keepalive POST, in flight
    await settle();
    leave?.pagehide();
    expect(beacon).not.toHaveBeenCalled();
    release(json(reply()));
  });

  it('a disconnect saves locally and posts with keepalive', async () => {
    const tracker = make();
    userPlay();
    near?.();
    await settle();
    await playFor(4);
    calls.length = 0;
    tracker.stop();
    expect(saved()?.pos).toBe(40);
    await settle();
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ method: 'POST', keepalive: true });
    tracker.stop(); // twice is fine
    media.currentTime += 1;
    media.fire('timeupdate');
    leave?.hidden();
    await settle();
    expect(calls).toHaveLength(1);
    expect(near).toBeNull();
  });

  it('one request at a time: triggers while one is out are coalesced into one follow-up', async () => {
    let release: (r: Response) => void = () => {};
    answers.push(() => new Promise<Response>((resolve) => { release = resolve; }));
    make();
    userPlay();
    await settle();
    expect(calls).toHaveLength(1); // the GET, in flight
    await playFor(2);
    userPause();
    leave?.hidden();
    userPlay();
    userPause();
    await settle();
    expect(calls).toHaveLength(1);
    release(json(reply()));
    await settle();
    expect(calls).toHaveLength(2);
    expect(calls[1]).toMatchObject({ method: 'POST', keepalive: true });
  });

  it('what the server left out stays dirty and goes again', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    near?.();
    await settle();
    await playFor(10);
    answers.push(json(reply({ version: 2, ranges: [[0, 3]] }))); // over its credit budget: only 3 s kept
    userPause();
    await settle();
    expect(calls.at(-1)!.body!.ranges).toEqual([[0, 10]]);
    expect(saved()).toMatchObject({ base: 2, dirty: true, ranges: [[0, 100]] });
    userPlay();
    await playFor(2);
    userPause();
    await settle();
    expect(calls.at(-1)!.body!.ranges).toEqual([[3, 12]]);
  });

  it('is clean once the server’s ranges cover the local ones', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    near?.();
    await settle();
    await playFor(10);
    answers.push(json(reply({ version: 2, ranges: [[0, 10]] })));
    userPause();
    await settle();
    expect(saved()).toMatchObject({ base: 2, dirty: false });
  });
});

describe('server sync: failures', () => {
  const stopsAfter = async (status: number, code: string) => {
    answers.push(json({ code }, status));
    make();
    userPlay();
    near?.();
    await settle();
    await playFor(3);
    userPause();
    await settle();
    const count = calls.length;
    userPlay();
    await playFor(125);
    leave?.hidden();
    leave?.pagehide();
    userPause();
    await settle();
    expect(calls).toHaveLength(count);
    expect(beacon).not.toHaveBeenCalled();
    return saved();
  };

  it.each([[401, 'cueflag_login'], [403, 'rest_forbidden'], [410, 'cueflag_expired']])('%d stops server writes for this page and keeps the entry dirty', async (status, code) => {
    const entry = await stopsAfter(status, code);
    expect(entry?.dirty).toBe(true);
    expect(entry?.ranges.length).toBeGreaterThan(0);
    expect(calls).toHaveLength(1); // only the one that was refused
  });

  it('watch history turned off meanwhile: forgets the entry and notes nothing more, so nothing is sent when it is on again', async () => {
    expect(await stopsAfter(403, 'cueflag_history_off')).toBeNull();
    expect(calls).toHaveLength(1);
    // The same when what was watched is in the browser already, and it is the report that is refused.
    seed({ pos: 100, ranges: [[0, 100]], base: 4, dirty: true });
    expect(await stopsAfter(403, 'cueflag_history_off')).toBeNull();
  });

  it('and when the player left the page before the answer came', async () => {
    const tracker = make();
    near?.();
    await settle();
    userPlay();
    await playFor(5);
    answers.push(json({ code: 'cueflag_history_off' }, 403));
    tracker.stop();
    expect(saved()?.dirty).toBe(true);
    await settle();
    expect(saved()).toBeNull();
  });

  it('keeps a dirty entry dirty when its own POST is refused', async () => {
    seed({ pos: 100, ranges: [[0, 100]], base: 4, dirty: true });
    answers.push(json({ code: 'cueflag_login' }, 401));
    make();
    near?.();
    await settle();
    userPlay();
    await playFor(2);
    userPause();
    expect(saved()?.dirty).toBe(true);
  });

  it('503 honours Retry-After: nothing before it, the next trigger after', async () => {
    make();
    userPlay();
    near?.();
    await settle();
    await playFor(3);
    answers.push(json({ code: 'cueflag_busy' }, 503, { 'Retry-After': '30' }));
    userPause();
    await settle();
    const count = calls.length;
    userPlay();
    await playFor(2);
    userPause();
    await settle();
    expect(calls).toHaveLength(count); // inside the 30 s
    userPlay();
    await playFor(30);
    userPause();
    await settle();
    expect(calls.length).toBeGreaterThan(count);
    expect(calls.at(-1)).toMatchObject({ method: 'POST' });
  });

  it('a network failure is retried at the next trigger, with everything still unsent', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    near?.();
    await settle();
    await playFor(4);
    answers.push(new TypeError('offline'));
    userPause();
    await settle();
    userPlay();
    await playFor(2);
    userPause();
    await settle();
    expect(calls.at(-1)!.body!.ranges).toEqual([[0, 6]]);
    expect(saved()?.dirty).toBe(false);
  });

  it('a failed first GET is tried again by the next trigger', async () => {
    answers.push(new TypeError('offline'));
    make();
    near?.();
    await settle();
    expect(calls).toHaveLength(1);
    userPlay();
    await playFor(61);
    expect(calls.some((c, i) => i > 0 && c.method === 'POST')).toBe(true);
  });

  it('400 drops the server part of the entry and logs once', async () => {
    seed({ pos: 100, ranges: [[0, 100]], base: 4, dirty: true });
    answers.push(json({ code: 'cueflag_bad_progress' }, 400));
    make();
    near?.();
    await settle();
    expect(saved()).toMatchObject({ base: null, dirty: false, ranges: [[0, 100]] });
    expect(log).toHaveBeenCalledOnce();
    userPlay();
    await playFor(3);
    userPause();
    await settle();
    expect(calls).toHaveLength(1);
    expect(log).toHaveBeenCalledOnce();
  });

  it('a refused nonce on FluentCommunity is renewed and retried once, with FC’s new one', async () => {
    answers.push(json({ code: 'rest_cookie_invalid_nonce' }, 403));
    answers.push(json(reply({ version: 5 })));
    make(MEMBER, { fc: true });
    near?.();
    await settle();
    expect(renew).toHaveBeenCalledOnce();
    expect(calls.map((c) => c.nonce)).toEqual(['live-old', 'live-new']);
    expect(saved()?.base).toBe(5);
  });

  it('the live nonce wins over the one printed in the page, only on FluentCommunity', async () => {
    make(MEMBER, { fc: true });
    near?.();
    await settle();
    expect(calls[0]!.nonce).toBe('live-old');
  });

  it('elsewhere the page’s own nonce is used', async () => {
    make();
    near?.();
    await settle();
    expect(calls[0]!.nonce).toBe('n0nce');
  });

  it('a nonce FC does not renew stops after one retry, and writes stop', async () => {
    live.renewed = 'live-old';
    answers.push(json({ code: 'rest_cookie_invalid_nonce' }, 403));
    make(MEMBER, { fc: true });
    near?.();
    await settle();
    expect(calls).toHaveLength(1);
    userPlay();
    await playFor(3);
    userPause();
    await settle();
    expect(calls).toHaveLength(1);
  });

  it('off FluentCommunity a refused nonce is simply a stop', async () => {
    answers.push(json({ code: 'rest_cookie_invalid_nonce' }, 403));
    make();
    near?.();
    await settle();
    expect(renew).not.toHaveBeenCalled();
    expect(calls).toHaveLength(1);
  });
});

describe('what the tracker does not do', () => {
  it('has no polling timer: the minute is a timeout armed while playing, and Retry-After is a comparison', () => {
    expect(trackerSource).not.toMatch(/setInterval/);
  });

  it('sends nothing the route does not take: no user, media or completion in the body', async () => {
    seed({ pos: 100, ranges: [[0, 100]], base: 4, dirty: true });
    make();
    near?.();
    await settle();
    expect(Object.keys(calls[0]!.body!).sort()).toEqual(['base', 'duration', 'ended', 'position', 'ranges']);
  });

  it('a stored visitor entry is untouched by a member’s login', async () => {
    seed({ pos: 700, ranges: [[0, 700]], dirty: false }, '');
    make();
    near?.();
    userPlay();
    await settle();
    expect(media.currentTime).toBe(0);
    expect(calls.every((c) => c.body === null || (c.body.ranges as unknown[]).length === 0)).toBe(true);
    expect(saved('')?.pos).toBe(700);
  });
});

describe('review fixes', () => {
  const resumeFrom = (pos: number, dur = 12_000) => { media.duration = dur / 10; seed({ pos, dur }); };

  it('C1: a timeupdate at 0 before the viewer has played leaves the saved position, and the first play resumes', async () => {
    resumeFrom(3000);
    make(LOCAL_MEMBER);
    media.currentTime = 0;
    media.fire('timeupdate');
    media.fire('seeked');
    expect(saved()?.pos).toBe(3000);
    userPlay();
    expect(media.currentTime).toBe(300);
    expect(chip.show).toHaveBeenCalledOnce();
  });

  it('C1: nothing is reported to the server for a pre-play timeupdate at 0, after a GET adopted a position', async () => {
    answers.push(json(reply({ version: 3, position: 300, duration: 1200 })));
    make();
    near?.();
    await settle();
    media.fire('timeupdate');
    leave?.pagehide();
    leave?.hidden();
    await settle();
    expect(calls).toHaveLength(1);
    expect(beacon).not.toHaveBeenCalled();
    expect(saved()?.pos).toBe(3000);
    userPlay();
    expect(media.currentTime).toBe(300);
  });

  it('I1: skipResume (a chapter at 0:00 on a loaded player) cancels the resume', () => {
    resumeFrom(3000);
    const tracker = make(LOCAL_MEMBER);
    tracker.skipResume();
    media.currentTime = 0;
    userPlay();
    expect(media.currentTime).toBe(0);
    expect(chip.show).not.toHaveBeenCalled();
  });

  it('I1: a link to 2:00 on a player with no metadata: play arrives at 0, no chip, and the link’s seek stands', () => {
    resumeFrom(3000);
    media.readyState = 0;
    const tracker = make(LOCAL_MEMBER);
    tracker.skipResume();
    userPlay(); // store.seek is waiting for loadedmetadata: the playhead is still 0
    expect(media.currentTime).toBe(0);
    expect(chip.show).not.toHaveBeenCalled();
    media.readyState = 1;
    media.currentTime = 120; // the store's seek, now
    media.seeking = true; media.fire('seeking'); media.seeking = false;
    media.fire('loadedmetadata');
    media.fire('canplay');
    expect(media.currentTime).toBe(120);
    expect(chip.visible).toBe(false);
  });

  it('I1: a seek made before the first play (a slider) cancels the resume', () => {
    resumeFrom(3000);
    make(LOCAL_MEMBER);
    media.currentTime = 0.4;
    media.seeking = true; media.fire('seeking'); media.seeking = false;
    userPlay();
    expect(media.currentTime).toBe(0.4);
    expect(chip.show).not.toHaveBeenCalled();
  });

  it('I2: a resume made before the metadata that the browser dropped is set again once, at loadedmetadata', () => {
    resumeFrom(7540);
    media.readyState = 0;
    make(LOCAL_MEMBER);
    userPlay();
    expect(media.currentTime).toBe(754);
    expect(media.play).not.toHaveBeenCalled(); // the play is the viewer's, already under way
    media.currentTime = 0; // hls.js / native HLS dropped it
    media.readyState = 1;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(754);
    media.readyState = 4;
    media.fire('canplay');
    media.currentTime = 760; // playing on from there: left alone
    media.fire('canplay');
    expect(media.currentTime).toBe(760);
  });

  it('I2: not set again when the viewer has seeked away, nor when the metadata was already in', () => {
    resumeFrom(7540);
    media.readyState = 0;
    make(LOCAL_MEMBER);
    userPlay();
    media.currentTime = 100;
    media.seeking = true; media.fire('seeking'); media.seeking = false;
    media.readyState = 1;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(100);

    media = new FakeMedia();
    resumeFrom(7540);
    make(LOCAL_MEMBER);
    userPlay();
    media.currentTime = 0;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(0);
  });

  it('M1: a save keeps the ranges already stored, even another player’s', async () => {
    make(LOCAL_MEMBER);
    userPlay();
    media.fire('timeupdate');
    await playFor(2);
    seed({ ranges: [[5000, 5100]] });
    userPause();
    expect(saved()?.ranges).toEqual([[0, 20], [5000, 5100]]);
  });

  it('a player of the same video that was never played does not write its position over the one that was', () => {
    seed({ pos: 1290, dur: 6000, ranges: [[1200, 1290]] });
    const idle = make(LOCAL_MEMBER); // nobody plays this one
    vi.advanceTimersByTime(5);
    seed({ pos: 5000, dur: 6000, ranges: [[1200, 1290]] }); // the player that was played saves
    const other = saved();
    idle.stop(); // the idle one saves on the way out
    expect(saved()).toEqual(other);
  });

  it('M2: once stopped, an answer adopts nothing and no follow-up request goes out', async () => {
    let release: (r: Response) => void = () => {};
    answers.push(() => new Promise<Response>((resolve) => { release = resolve; }));
    const tracker = make();
    userPlay();
    await settle();
    await playFor(2);
    tracker.stop(); // coalesced behind the GET in flight
    const before = saved();
    release(json(reply({ version: 9, ranges: [[0, 500]] })));
    await settle();
    expect(calls).toHaveLength(1);
    expect(saved()).toEqual(before);
  });

  it('M3: pagehide still sends when the request in flight is a GET, or a POST with an older position', async () => {
    make();
    userPlay();
    await settle();
    await playFor(2);
    answers.push(() => new Promise<Response>(() => {}));
    userPause(); // a POST that never answers
    await settle();
    userPlay();
    await playFor(3); // the position moved on by seconds
    leave?.pagehide();
    expect(beacon).toHaveBeenCalledOnce();
  });

  it('M4: a refused nonce on a pause POST is renewed on FluentCommunity, and is a retry, not a stop, elsewhere', async () => {
    answers.push(json(reply()));
    answers.push(json({ code: 'rest_cookie_invalid_nonce' }, 403));
    answers.push(json(reply({ version: 2 })));
    make(MEMBER, { fc: true });
    userPlay();
    await settle();
    await playFor(2);
    userPause();
    await settle();
    expect(renew).toHaveBeenCalledOnce();
    expect(calls.map((c) => c.nonce)).toEqual(['live-old', 'live-old', 'live-new']);
    expect(calls[2]).toMatchObject({ method: 'POST', keepalive: true });
  });

  it('M4: an unrenewed nonce on a leaving POST does not stop the page’s writes', async () => {
    answers.push(json(reply()));
    answers.push(json({ code: 'rest_cookie_invalid_nonce' }, 403));
    make();
    userPlay();
    await settle();
    await playFor(2);
    userPause();
    await settle();
    const count = calls.length;
    userPlay();
    await playFor(2);
    userPause();
    await settle();
    expect(calls.length).toBeGreaterThan(count);
  });

  it('M5: ranges are clipped to the duration the server gave, so the entry can be clean', async () => {
    seed({ pos: 0, dur: 6000, ranges: [[0, 7000]], base: 1, dirty: true });
    answers.push(json(reply({ version: 4, duration: 600, ranges: [[0, 600]] })));
    make();
    near?.();
    await settle();
    expect(saved()).toMatchObject({ ranges: [[0, 6000]], dirty: false });
  });

  it('M6: only a media that says paused === false is already playing', () => {
    resumeFrom(7540);
    (media as unknown as { paused: unknown }).paused = undefined;
    make(LOCAL_MEMBER);
    media.fire('play');
    expect(media.currentTime).toBe(754);
  });

  it('M9: stop then start (a reconnect) carries on: one tracker, listeners again, and no second resume', () => {
    resumeFrom(7540);
    const tracker = make(LOCAL_MEMBER);
    userPlay();
    expect(chip.show).toHaveBeenCalledOnce();
    tracker.stop();
    expect(leave).toBeNull();
    tracker.start();
    media.currentTime = 0;
    userPause();
    userPlay();
    expect(media.currentTime).toBe(0);
    expect(chip.show).toHaveBeenCalledOnce();
    const before = storage.sets;
    media.fire('pause');
    expect(storage.sets).toBeGreaterThan(before); // its listeners are back
  });

  it('M9: trackerFor makes one tracker per media element', () => {
    const map = new WeakMap<object, ProgressTracker>();
    const create = vi.fn(() => make(LOCAL_MEMBER));
    const key = {};
    expect(trackerFor(map, key, create)).toBe(trackerFor(map, key, create));
    expect(create).toHaveBeenCalledOnce();
    expect(trackerFor(map, {}, create)).not.toBe(trackerFor(map, key, create));
  });
});

describe('wiring (the elements need a browser: checked in the source)', () => {
  it('every programmatic seek cancels the resume first: seekTo (search, transcript, stamps), chapters, and pair’s media fallback', () => {
    expect(controllerSource).toMatch(/seekTo\(time: number\): boolean \{\s*this\.skipResume\(\);/);
    expect(controllerSource).toMatch(/skipResume\(\): void \{\s*this\.#autoplay\?\.engage\('seek'\);\s*this\.#progress\?\.skipResume\(\);/);
    expect(chaptersSource).toMatch(/skipResume\?\.\(\)[\s\S]*store\.seek\(time\)/);
    expect(pairSource).toMatch(/skipResume\?\.\(\)[^\n]*\n\s*return seekMedia/);
  });

  it('the controller keeps one tracker per media element, starts it on connect and stops it on disconnect', () => {
    expect(controllerSource).toMatch(/trackerFor\(trackers, media,/);
    expect(controllerSource).toMatch(/this\.#progress\?\.stop\(\);\s*this\.#progress = null;/);
    expect(controllerSource).toMatch(/this\.#progress = tracker;\s*tracker\.start\(\);/);
  });
});

describe('two players of one video', () => {
  const second = () => {
    const other = new FakeMedia();
    const tracker = new ProgressTracker({
      media: other, mediaKey: KEY, config: LOCAL_MEMBER, store: store(), chip, fetcher: fetcher as unknown as typeof fetch,
    });
    tracker.start();
    return { other, tracker };
  };

  it('an idle tracker played later resumes from where the other player left off', async () => {
    const { other } = second(); // built while nothing was saved
    vi.advanceTimersByTime(5);
    make(LOCAL_MEMBER); // A
    media.duration = 1200;
    userPlay();
    media.currentTime = 300;
    media.fire('timeupdate');
    await playFor(2);
    userPause();
    other.duration = 1200;
    other.paused = false;
    other.fire('play');
    expect(other.currentTime).toBe(302);
    expect(chip.show).toHaveBeenCalledWith('5:02', expect.any(Function));
  });

  it('adopts a newer stored base, and keeps it when it saves', async () => {
    const { other } = second();
    vi.advanceTimersByTime(5);
    seed({ pos: 100, dur: 6000, base: 7 });
    other.paused = false;
    other.fire('play');
    other.paused = true;
    other.fire('pause');
    expect(saved()?.base).toBe(7);
  });

  it('adopts a dirty stored entry, and it stays dirty and is sent with its ranges and base', async () => {
    const tracker = make();
    vi.advanceTimersByTime(5);
    seed({ pos: 100, dur: 6000, ranges: [[5000, 5100]], base: 7, dirty: true });
    near?.();
    await settle();
    expect(calls[0]).toMatchObject({ method: 'POST' });
    expect(calls[0]!.body).toMatchObject({ base: 7, ranges: [[500, 510]] });
    expect(tracker).toBeDefined();
  });

  it('a played tracker never clears another player’s dirty flag while the server lacks its ranges', async () => {
    make();
    userPlay();
    media.fire('timeupdate');
    await settle();
    vi.advanceTimersByTime(5);
    seed({ pos: 100, dur: 6000, ranges: [[5000, 5100]], base: 1, dirty: true }); // the other player's unsent ranges
    await playFor(2);
    answers.push(json(reply({ version: 2, ranges: [[0, 3]] }))); // the server keeps only part
    userPause();
    await settle();
    expect(saved()).toMatchObject({ dirty: true });
    expect(saved()?.ranges).toContainEqual([5000, 5100]);
  });
});

describe('resume off, tracked for an integration (Task 6)', () => {
  const TRACK_ONLY: ProgressConfig = { ...MEMBER, resume: false };

  it('never seeks or shows the chip, but syncs with the server as with resume on', async () => {
    media.duration = 600;
    seed({ pos: 3000, dur: 6000, ranges: [[0, 100]], base: 2, dirty: true });
    make(TRACK_ONLY);
    userPlay();
    expect(media.currentTime).toBe(0);
    expect(chip.show).not.toHaveBeenCalled();
    await settle();
    expect(calls[0]).toMatchObject({ method: 'POST' });
    media.fire('timeupdate');
    await playFor(4);
    userPause();
    await settle();
    expect(calls.at(-1)).toMatchObject({ method: 'POST' });
    expect(srv.ranges).toEqual([[0, 10]]); // the seeded 0–10 s and the 4 s just played
  });

  it('a server position is kept but never played from', async () => {
    answers.push(json(reply({ version: 3, position: 300 })));
    make(TRACK_ONLY);
    near?.();
    await settle();
    userPlay();
    expect(media.currentTime).toBe(0);
    expect(chip.show).not.toHaveBeenCalled();
  });
});

describe('the cueflag:progress event (Task 6)', () => {
  const events = () => {
    const seen: Array<{ detail: Record<string, unknown>; bubbles: boolean; composed: boolean }> = [];
    media.addEventListener('cueflag:progress', (e) => {
      const ev = e as CustomEvent<Record<string, unknown>>;
      seen.push({ detail: ev.detail, bubbles: ev.bubbles, composed: ev.composed });
    });
    return seen;
  };

  it('after each server answer: the media key, and the server’s watched and duration in seconds, bubbling out of the player', async () => {
    const seen = events();
    answers.push(json(reply({ version: 3, watched: 12.5, duration: 600 })));
    make();
    near?.();
    await settle();
    expect(seen).toEqual([{ detail: { media: KEY, ok: true, watched: 12.5, duration: 600 }, bubbles: true, composed: true }]);
    userPlay();
    media.fire('timeupdate');
    await playFor(3);
    answers.push(json(reply({ version: 4, watched: 15.5, duration: 600 })));
    userPause();
    await settle();
    expect(seen.at(-1)?.detail).toEqual({ media: KEY, ok: true, watched: 15.5, duration: 600 });
  });

  it('ok: false when a report couldn’t be saved and will be tried again (503, network)', async () => {
    const seen = events();
    make();
    userPlay();
    near?.();
    await settle();
    await playFor(3);
    answers.push(json({ code: 'cueflag_busy' }, 503));
    userPause();
    await settle();
    expect(seen.at(-1)?.detail).toEqual({ media: KEY, ok: false });
    answers.push(new TypeError('offline'));
    userPlay();
    await playFor(10);
    userPause();
    await settle();
    expect(seen.at(-1)?.detail).toEqual({ media: KEY, ok: false });
    userPlay();
    await playFor(10);
    userPause();
    await settle();
    expect(seen.at(-1)?.detail).toMatchObject({ media: KEY, ok: true });
  });

  it.each([[410, 'cueflag_expired'], [401, 'rest_not_logged_in'], [403, 'rest_forbidden'], [403, 'cueflag_history_off']] as const)('ok: false, final: true when the server stops taking reports this page (%i; the next load sends them)', async (status, code) => {
    const seen = events();
    answers.push(json({ code }, status));
    make();
    near?.();
    await settle();
    expect(seen).toEqual([{ detail: { media: KEY, ok: false, final: true }, bubbles: true, composed: true }]);
  });

  it('nothing for a report the server can never take (400): there is no retry to promise', async () => {
    const seen = events();
    answers.push(json({ code: 'cueflag_bad_progress' }, 400));
    make();
    near?.();
    await settle();
    expect(seen).toEqual([]);
  });

  it('nothing from a visitor or a local-only member: no server, no answers', async () => {
    const seen = events();
    make(LOCAL_MEMBER);
    userPlay();
    await playFor(3);
    userPause();
    await settle();
    expect(seen).toEqual([]);
  });
});

describe('a muted autoplay nobody asked for', () => {
  it('records nothing and sends nothing, however long it plays, loops, ends or is left', async () => {
    seed({ pos: 3000, ranges: [[0, 3000]] });
    const tracker = make(MEMBER, { preview: true });
    userPlay();
    await playFor(70);
    media.currentTime = 0;
    media.fire('seeking'); // a native loop
    media.fire('seeked');
    media.fire('ended');
    leave!.hidden();
    leave!.pagehide();
    tracker.stop();
    await settle();
    expect(calls.filter((c) => c.method === 'POST')).toEqual([]);
    expect(beacon).not.toHaveBeenCalled();
    expect(saved()).toMatchObject({ pos: 3000, ranges: [[0, 3000]] });
    expect(chip.show).not.toHaveBeenCalled();
  });

  it('taken over while it plays, it resumes where the viewer left off and counts from there', async () => {
    seed({ pos: 3000, ranges: [[0, 3000]] }, '');
    const tracker = make(VISITOR, { preview: true });
    userPlay();
    await playFor(8);
    tracker.engaged();
    expect(media.currentTime).toBe(300);
    expect(chip.show).toHaveBeenCalledTimes(1);
    await playFor(10);
    userPause();
    expect(saved('')!.ranges).toEqual([[0, 3000], [3005, 3100]]); // any play counts from its first timeupdate; not the eight seconds of preview as well
    tracker.engaged(); // once
    expect(chip.show).toHaveBeenCalledTimes(1);
  });

  it('taken over by choosing a place, it stays there', async () => {
    seed({ pos: 3000 }, '');
    const tracker = make(VISITOR, { preview: true });
    userPlay();
    await playFor(8);
    tracker.skipResume();
    tracker.engaged();
    expect(media.currentTime).toBe(8);
    expect(chip.show).not.toHaveBeenCalled();
  });

  it('taken over while paused, the next play is the first', async () => {
    seed({ pos: 3000 }, '');
    const tracker = make(VISITOR, { preview: true });
    userPlay();
    await playFor(8);
    userPause();
    tracker.engaged();
    expect(media.currentTime).toBe(8);
    userPlay();
    expect(media.currentTime).toBe(300);
  });

  it('taken over at its end, the return to 0 is no choice: it resumes', async () => {
    seed({ pos: 3000 }, '');
    const tracker = make(VISITOR, { preview: true });
    userPlay();
    await playFor(8);
    media.paused = media.ended = true;
    media.fire('ended');
    tracker.engaged();
    media.currentTime = 0;
    media.ended = false;
    media.fire('seeking');
    userPlay();
    expect(media.currentTime).toBe(300);
  });

  it('taken over by a pause, then dragged to the start: it plays from the start', async () => {
    seed({ pos: 3000 }, '');
    const tracker = make(VISITOR, { preview: true });
    userPlay();
    await playFor(8);
    userPause();
    tracker.engaged();
    media.currentTime = 0;
    media.fire('seeking');
    userPlay();
    expect(media.currentTime).toBe(0);
  });
});

it('a loop tells the server of its end once, not every pass', async () => {
  media.duration = 6;
  make();
  near!();
  await settle();
  userPlay();
  for (let pass = 0; pass < 5; pass++) {
    await playFor(6);
    media.paused = media.ended = true;
    media.fire('ended');
    await settle();
    media.currentTime = 0;
    media.ended = false;
    media.fire('seeking');
    userPlay();
    media.fire('seeked');
  }
  const posts = calls.filter((c) => c.method === 'POST');
  expect(posts.some((c) => c.body!.ended === true)).toBe(true);
  expect(posts.length).toBeLessThanOrEqual(2); // the first start is uncounted, so the second pass adds it
});

it('a loop keeps telling the server while it lacks seconds that were watched', async () => {
  media.duration = 50;
  make();
  near!();
  await settle();
  userPlay();
  answers = [json(reply({ version: 2, duration: 50, ranges: [[0, 30]] })), json(reply({ version: 3, duration: 50, ranges: [[0, 50]] }))]; // 30 s at first, then the rest
  const posts = () => calls.filter((c) => c.method === 'POST').length;
  const seen: number[] = [];
  for (let pass = 0; pass < 4; pass++) {
    await playFor(50);
    media.paused = media.ended = true;
    media.fire('ended');
    await settle();
    seen.push(posts());
    media.currentTime = 0;
    media.ended = false;
    media.fire('seeking');
    userPlay();
    media.fire('seeked');
  }
  expect(seen[1]).toBeGreaterThan(seen[0]);
  expect(seen[3]).toBe(seen[2]);
});
