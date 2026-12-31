import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import type { MuxSource } from '@videojs/mux-video';
import { LoadError } from '../../src/lib/load';
import type { Tokens } from '../../src/lib/tokens';
import {
  MAX_DELAY_MS, SignedPlayback, delayMs, firstSource, isRecoverableError, withTokens,
  type SignedDeps, type SignedMedia,
} from '../../src/elements/signed-playback';
import playbackSource from '../../src/elements/signed-playback.ts?raw';
import noticeSource from '../../src/elements/signed-notice.ts?raw';

const jwt = (n: number) => `eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJhYmMiLCJuIjo${n}fQ.c2lnbmF0dXJl-_${n}`;
const T0 = 1_000_000; // the client's clock at the start, in seconds
const ID = 'abc123';

/** Tokens minted at `minted` for `ttl` seconds; `n` tells them apart. */
const tokens = (n: number, minted = T0, ttl = 14_400, storyboard = true): Tokens => ({
  video: jwt(n * 10 + 1), thumbnail: jwt(n * 10 + 2), storyboard: storyboard ? jwt(n * 10 + 3) : '', exp: minted + ttl, ttl,
});

class FakeMedia extends EventTarget implements SignedMedia {
  readonly assigned: Array<MuxSource | null> = [];
  #source: MuxSource | null = null;
  currentTime = 0;
  preload = 'none';
  paused = true;
  ended = false;
  seeking = false;
  error: unknown = null;
  pause = vi.fn(() => { this.paused = true; });
  play = vi.fn(() => { this.paused = false; return Promise.resolve(); });
  get source(): MuxSource | null { return this.#source; }
  set source(value: MuxSource | null) { this.#source = value; this.assigned.push(value); }
  fire(type: string, extra: object = {}): void { this.dispatchEvent(Object.assign(new Event(type), extra)); }
}

let clock = T0;
let media: FakeMedia;
let notice: { show: Mock<(kind: string) => void>; clear: Mock<() => void> };
let fetchTokens: Mock<(signal: AbortSignal) => Promise<Tokens>>;
let wake: (() => void) | null;
let unwatch: Mock<() => void>;

function make(initial: Tokens, { canRefresh = true, live = false } = {}): SignedPlayback {
  const deps: SignedDeps = {
    fetchTokens,
    notice,
    now: () => clock,
    watchPage: (w) => { wake = w; return unwatch; },
  };
  return new SignedPlayback(media, ID, initial, canRefresh, live, deps);
}

const settle = () => vi.advanceTimersByTimeAsync(0);
const playbackToken = () => media.source?.playback?.token;

beforeEach(() => {
  vi.useFakeTimers();
  clock = T0;
  media = new FakeMedia();
  notice = { show: vi.fn<(kind: string) => void>(), clear: vi.fn<() => void>() };
  fetchTokens = vi.fn<(signal: AbortSignal) => Promise<Tokens>>();
  wake = null;
  unwatch = vi.fn<() => void>();
});
afterEach(() => vi.useRealTimers());

describe('delayMs', () => {
  it('rounds up, so a timer never fires before its time', () => {
    expect(delayMs(T0 + 1.0001, T0)).toBe(1001);
    expect(delayMs(T0 + 10, T0)).toBe(10_000);
  });
  it('is never negative, never past setTimeout\'s limit, and 0 for nonsense', () => {
    expect(delayMs(T0 - 5, T0)).toBe(0);
    expect(delayMs(T0 + 90 * 86_400, T0)).toBe(MAX_DELAY_MS);
    expect(delayMs(Number.NaN, T0)).toBe(0);
    expect(delayMs(Infinity, T0)).toBe(MAX_DELAY_MS);
  });
});

describe('isRecoverableError', () => {
  it('takes network errors only: hls.js\'s fatal network errors (code 2) and the browser\'s', () => {
    expect(isRecoverableError({ code: 2, fatal: true, data: { fatal: true, type: 'networkError', details: 'levelLoadError' } })).toBe(true);
    expect(isRecoverableError({ code: 2, fatal: true, data: { fatal: true, type: 'networkError', details: 'manifestLoadError' } })).toBe(true);
    expect(isRecoverableError({ code: 2 })).toBe(true); // a native MediaError
  });
  it('leaves fatal hls.js media, mux, key-system and other errors to Video.js\'s own error dialog', () => {
    for (const e of [
      { code: 3, fatal: true, data: { fatal: true, type: 'mediaError', details: 'bufferAppendError' } },
      { code: 3, fatal: true, data: { fatal: true, type: 'mediaError', details: 'fragParsingError' } },
      { code: 3, fatal: true, data: { fatal: true, type: 'muxError', details: 'fragParsingError' } },
      { code: 5, fatal: true, data: { fatal: true, type: 'keySystemError', details: 'keySystemNoKeys' } },
      { code: 100, fatal: true, data: { fatal: true, type: 'otherError', details: 'internalException' } },
    ]) {
      expect(isRecoverableError(e), e.data.details).toBe(false);
    }
  });
  it('leaves decode, format, abort and anything that isn\'t an error', () => {
    for (const e of [{ code: 3 }, { code: 4 }, { code: 1 }, { code: 2.5 }, { code: '2' }, null, undefined, 'x', 2]) {
      expect(isRecoverableError(e)).toBe(false);
    }
  });
});

describe('withTokens', () => {
  const hook = () => {};
  const base = firstSource(ID, tokens(1), hook);

  it('changes only the images unless the playback token is asked for, and keeps the engine object', () => {
    const next = withTokens(base, tokens(2), false);
    expect(next.playback?.token).toBe(tokens(1).video);
    expect(next.poster?.token).toBe(tokens(2).thumbnail);
    expect(next.storyboard?.token).toBe(tokens(2).storyboard);
    expect(next.engine).toBe(base.engine);
    expect(withTokens(base, tokens(2), true).playback?.token).toBe(tokens(2).video);
  });
  it('drops the storyboard for live tokens', () => {
    expect(withTokens(base, tokens(2, T0, 14_400, false), true)).not.toHaveProperty('storyboard');
  });
});

describe('SignedPlayback with a private Bunny video', () => {
  const uuid = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
  const bunny = (c: string, minted = T0): Tokens => ({
    video: `bcdn_token=HS256-${c.repeat(43)}&token_path=%2F${uuid}%2F&expires=${minted + 14_400}`,
    thumbnail: '', storyboard: '', exp: minted + 14_400, ttl: 14_400,
  });
  const at = (t: Tokens, path = 'playlist.m3u8') => `https://vz-1.b-cdn.net/${t.video}/${uuid}/${path}`;
  const start = (t: Tokens) => new SignedPlayback(media, `vz-1/${uuid}`, t, true, false, {
    fetchTokens, notice, now: () => clock, watchPage: () => unwatch,
  }, 'bunny').start();

  it('plays the address with its token, and nothing of Mux\'s', () => {
    start(bunny('a'));
    expect(media.assigned).toHaveLength(1);
    expect(Object.keys(media.source ?? {}).sort()).toEqual(['engine', 'src']);
    expect((media.source as { src?: string }).src).toBe(at(bunny('a')));
  });
  it('while playing, keeps the source and moves segment requests to the new token', async () => {
    media.paused = false;
    fetchTokens.mockResolvedValue(bunny('b'));
    start(bunny('a', T0 - 14_000));
    await settle();
    expect(media.assigned).toHaveLength(1); // no reload, and nothing reassigned
    const xhrSetup = media.source?.engine?.hlsJs?.xhrSetup as unknown as (xhr: unknown, url: string) => void;
    const xhr = { open: vi.fn() };
    xhrSetup(xhr, at(bunny('a', T0 - 14_000), '720p/video3.ts'));
    expect(xhr.open).toHaveBeenCalledWith('GET', at(bunny('b'), '720p/video3.ts'), true);
  });
  it('while paused, swaps the address and restores the position', async () => {
    media.currentTime = 125.5;
    fetchTokens.mockResolvedValue(bunny('b'));
    start(bunny('a', T0 - 14_000));
    const engine = media.source?.engine;
    await settle();
    expect((media.source as { src?: string }).src).toBe(at(bunny('b')));
    expect(media.source?.engine).toBe(engine);
    media.currentTime = 0;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(125.5);
  });
});

describe('SignedPlayback', () => {
  it('assigns the whole first source exactly once: the three tokens and the hls.js hook', () => {
    const t = tokens(1);
    const playback = make(t);
    playback.start();
    expect(media.assigned).toHaveLength(1);
    expect(media.source).toMatchObject({
      playbackId: ID,
      playback: { token: t.video },
      poster: { token: t.thumbnail },
      storyboard: { token: t.storyboard },
    });
    expect(typeof media.source?.engine?.hlsJs?.xhrSetup).toBe('function');
    expect(media.source).not.toHaveProperty('src');
  });

  it('gives a live source no storyboard', () => {
    make(tokens(1, T0, 21_600, false), { live: true });
    expect(media.source).not.toHaveProperty('storyboard');
  });

  it('connects fresh tokens with a timer at the refresh time, then fetches when it fires', async () => {
    fetchTokens.mockReturnValue(new Promise(() => {}));
    make(tokens(1)).start();
    expect(fetchTokens).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(1);
    clock = T0 + 14_400 - 600;
    await vi.advanceTimersByTimeAsync((14_400 - 600) * 1000);
    expect(fetchTokens).toHaveBeenCalledTimes(1);
  });

  it('fetches at once when the page arrived with stale tokens (a cached page)', () => {
    fetchTokens.mockReturnValue(new Promise(() => {}));
    make(tokens(1, T0 - 14_000)).start();
    expect(fetchTokens).toHaveBeenCalledTimes(1);
    expect(fetchTokens.mock.calls[0][0]).toBeInstanceOf(AbortSignal);
  });

  it('reopens a master playlist request with the newest token, and leaves every other request alone', async () => {
    media.paused = false; // playing: a refresh is held, not swapped in
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(playbackToken()).toBe(tokens(1).video); // no reload while playing
    const xhrSetup = media.source?.engine?.hlsJs?.xhrSetup as (xhr: XMLHttpRequest, url: string) => void;
    const xhr = () => ({ readyState: 0, open: vi.fn() });

    const master = xhr();
    xhrSetup(master as unknown as XMLHttpRequest, `https://stream.mux.com/${ID}.m3u8?token=${tokens(1).video}`);
    expect(master.open).toHaveBeenCalledWith('GET', `https://stream.mux.com/${ID}.m3u8?token=${tokens(2).video}`, true);

    for (const url of [
      `https://manifest-gcp-us-east1-vop1.fastly.mux.com/x/rendition.m3u8?expires=1&signature=s`,
      'https://chunk-gcp-us-east1-vop1.fastly.mux.com/v1/chunk/0.ts?expires=1&signature=s',
      `https://stream.mux.com/${ID}.m3u8?token=${tokens(2).video}`,
      'https://example.com/a.m3u8?token=x.y.z',
    ]) {
      const other = xhr();
      xhrSetup(other as unknown as XMLHttpRequest, url);
      expect(other.open, url).not.toHaveBeenCalled();
    }
  });

  it('updates the images at once on a refresh, without touching the playback token', async () => {
    media.paused = false;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    const engine = media.source?.engine;
    await settle();
    expect(media.assigned).toHaveLength(2);
    expect(media.source).toMatchObject({ playback: { token: tokens(1).video }, poster: { token: tokens(2).thumbnail }, storyboard: { token: tokens(2).storyboard } });
    expect(media.source?.engine).toBe(engine);
  });

  it('swaps a paused source, raises preload to show the position, and restores it once the metadata is in', async () => {
    media.currentTime = 125.5;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(playbackToken()).toBe(tokens(2).video);
    expect(media.preload).toBe('metadata');
    media.currentTime = 0; // the reload starts from nothing
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(125.5);
    expect(media.play).not.toHaveBeenCalled();
  });

  it('leaves the position alone when the reload kept it, or there was none', async () => {
    media.currentTime = 0.4;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(media.preload).toBe('none'); // nothing to show: no load until play
    media.currentTime = 0;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(0);
  });

  it('recovers from a media error with one swap that resumes, at the same position', async () => {
    media.paused = false;
    media.currentTime = 300;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(playbackToken()).toBe(tokens(1).video);
    media.fire('error', { error: { code: 2 } });
    expect(playbackToken()).toBe(tokens(2).video);
    expect(media.preload).toBe('auto');
    media.paused = true; // the reload
    media.currentTime = 0;
    media.fire('pause'); // a swap's pause isn't the viewer's: no second swap, nothing else
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(300);
    expect(media.play).toHaveBeenCalledTimes(1);
  });

  /** Playing, a held newer token, two media errors: one swap, then one refresh (the error budget spent). */
  async function spendErrorBudget(): Promise<void> {
    media.paused = false;
    fetchTokens.mockResolvedValueOnce(tokens(2, T0)).mockResolvedValueOnce(tokens(3, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    media.fire('error', { error: { code: 2 } }); // swaps in token 2
    expect(playbackToken()).toBe(tokens(2).video);
    media.fire('error', { error: { code: 2 } }); // asks for token 3: held, not swapped while playing
    await settle();
    expect(fetchTokens).toHaveBeenCalledTimes(2);
    expect(playbackToken()).toBe(tokens(2).video);
  }

  it('does not count the media\'s playing event as progress: the budget stays spent', async () => {
    await spendErrorBudget();
    media.fire('playing');
    media.fire('error', { error: { code: 2 } });
    expect(playbackToken()).toBe(tokens(2).video); // no third reload
    expect(notice.show).toHaveBeenCalledWith('expired');
  });

  it('counts the playhead moving on as progress, renewing the budget', async () => {
    await spendErrorBudget();
    media.currentTime = 0.25;
    media.fire('timeupdate');
    media.fire('error', { error: { code: 2 } });
    expect(playbackToken()).toBe(tokens(3).video);
    expect(notice.show).not.toHaveBeenCalled();
  });

  it('does not count a seek, or time moving while paused, as progress', async () => {
    await spendErrorBudget();
    media.currentTime = 30; // a jump
    media.fire('timeupdate');
    media.seeking = true;
    media.currentTime = 30.25;
    media.fire('timeupdate');
    media.seeking = false;
    media.paused = true;
    media.currentTime = 30.5;
    media.fire('timeupdate');
    media.paused = false;
    media.fire('error', { error: { code: 2 } });
    expect(playbackToken()).toBe(tokens(2).video);
    expect(notice.show).toHaveBeenCalledWith('expired');
  });

  it('ignores media errors a reload can\'t fix', async () => {
    media.paused = false;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    media.error = { code: 3 };
    media.fire('error');
    expect(playbackToken()).toBe(tokens(1).video);
  });

  it('rejoins a live stream at the edge: a new token goes in at once, and no seek', async () => {
    media.paused = false;
    media.currentTime = 5000;
    fetchTokens.mockResolvedValue(tokens(2, T0, 21_600, false));
    make(tokens(1, T0 - 21_000, 21_600, false), { live: true }).start();
    await settle();
    expect(playbackToken()).toBe(tokens(2).video);
    media.currentTime = 0;
    media.fire('loadedmetadata');
    expect(media.currentTime).toBe(0);
    expect(media.play).toHaveBeenCalledTimes(1);
  });

  it('swaps a held token in when the viewer pauses, and not for its own pauses', async () => {
    media.paused = false;
    media.currentTime = 60;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(playbackToken()).toBe(tokens(1).video);
    media.paused = true;
    media.fire('pause');
    expect(playbackToken()).toBe(tokens(2).video);
  });

  it('leaves the source alone at the end: the pause before `ended` must not swap (and reset `ended`)', async () => {
    media.paused = false;
    media.currentTime = 60;
    fetchTokens.mockResolvedValue(tokens(2, T0));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    // The browser fires pause, then ended, in one task, with `ended` already true.
    media.paused = true;
    media.ended = true;
    media.fire('pause');
    expect(playbackToken()).toBe(tokens(1).video);
    media.fire('ended');
    expect(playbackToken()).toBe(tokens(1).video);
    // Play again (from the start): that swaps.
    media.ended = false;
    media.paused = false;
    media.fire('play');
    expect(playbackToken()).toBe(tokens(2).video);
  });

  it('plays to expiry after a refused refresh, then pauses and shows that notice once', async () => {
    media.paused = false;
    fetchTokens.mockRejectedValue(new LoadError('denied'));
    make(tokens(1, T0 - 14_000)).start(); // expires at T0 + 400
    await settle();
    expect(notice.show).not.toHaveBeenCalled();
    expect(media.pause).not.toHaveBeenCalled();
    clock = T0 + 400;
    await vi.advanceTimersByTimeAsync(400_000);
    expect(media.pause).toHaveBeenCalledTimes(1);
    expect(notice.show).toHaveBeenCalledTimes(1);
    expect(notice.show).toHaveBeenCalledWith('denied');
    media.fire('pause'); // its own pause: not the viewer's
    wake?.();
    expect(notice.show).toHaveBeenCalledTimes(1);
  });

  it('clears the notice when a later refresh works, and swaps the new source in', async () => {
    fetchTokens.mockRejectedValueOnce(new LoadError('network'));
    make(tokens(1, T0 - 14_500)).start(); // expired on arrival: tried once, then the notice
    await settle();
    expect(notice.show).toHaveBeenCalledWith('expired');
    fetchTokens.mockResolvedValue(tokens(2, T0));
    media.fire('play');
    await settle();
    expect(notice.clear).toHaveBeenCalledTimes(1);
    expect(playbackToken()).toBe(tokens(2).video);
  });

  it('counts a failure that isn\'t a LoadError as a network failure, and retries', async () => {
    fetchTokens.mockRejectedValueOnce(new TypeError('boom')).mockReturnValue(new Promise(() => {}));
    make(tokens(1, T0 - 14_000)).start();
    await settle();
    expect(fetchTokens).toHaveBeenCalledTimes(1);
    clock += 5;
    await vi.advanceTimersByTimeAsync(5000);
    expect(fetchTokens).toHaveBeenCalledTimes(2);
  });

  it('checks again when the page wakes (visible, pageshow, online)', () => {
    fetchTokens.mockReturnValue(new Promise(() => {}));
    make(tokens(1)).start();
    expect(fetchTokens).not.toHaveBeenCalled();
    clock = T0 + 14_000; // slept past the refresh time
    wake?.();
    expect(fetchTokens).toHaveBeenCalledTimes(1);
  });

  it('on stop: no timer, no listener, the refresh aborted and its answer ignored; start carries on', async () => {
    let resolve: (t: Tokens) => void = () => {};
    fetchTokens.mockReturnValueOnce(new Promise<Tokens>((r) => { resolve = r; }));
    const playback = make(tokens(1, T0 - 14_000));
    playback.start();
    const signal = fetchTokens.mock.calls[0][0] as AbortSignal;
    playback.stop();
    expect(signal.aborted).toBe(true);
    expect(vi.getTimerCount()).toBe(0);
    expect(unwatch).toHaveBeenCalledTimes(1);
    resolve(tokens(2, T0));
    await settle();
    expect(media.assigned).toHaveLength(1); // the late answer changed nothing
    media.fire('play');
    media.fire('error', { error: { code: 2 } });
    expect(fetchTokens).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(0);

    fetchTokens.mockResolvedValue(tokens(3, T0));
    playback.start(); // reconnected: the same source, checked again
    await settle();
    expect(fetchTokens).toHaveBeenCalledTimes(2);
    expect(media.assigned[0]).toMatchObject({ playback: { token: tokens(1).video } });
    expect(playbackToken()).toBe(tokens(3).video);
  });

  it('applies nothing while stopped', async () => {
    fetchTokens.mockReturnValue(new Promise(() => {}));
    const playback = make(tokens(1));
    playback.start();
    playback.stop();
    clock = T0 + 20_000;
    await vi.advanceTimersByTimeAsync(20_000_000);
    expect(fetchTokens).not.toHaveBeenCalled();
    expect(notice.show).not.toHaveBeenCalled();
    expect(media.pause).not.toHaveBeenCalled();
  });

  it('starts once: a second start adds no listeners', () => {
    fetchTokens.mockReturnValue(new Promise(() => {}));
    const playback = make(tokens(1));
    playback.start();
    playback.start();
    expect(vi.getTimerCount()).toBe(1);
  });
});

describe('the signed-playback DOM glue', () => {
  it('never logs, stores or writes markup (tokens must not reach a console, storage or the DOM)', () => {
    for (const [file, source] of [['signed-playback.ts', playbackSource], ['signed-notice.ts', noticeSource]]) {
      expect(source.length, file).toBeGreaterThan(1000);
      expect(source, file).not.toMatch(/\bconsole\.|\balert\(|innerHTML|insertAdjacentHTML|localStorage|sessionStorage|\.dataset\b/);
    }
    expect(playbackSource).not.toMatch(/setAttribute|\bdocument\b/);
    expect(noticeSource).toMatch(/textContent = message/);
    expect(noticeSource).toMatch(/'role', 'status'/);
  });
});
