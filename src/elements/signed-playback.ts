/**
 * Applies the signed-playback state machine (src/lib/signed.ts) to one <mux-video> (Phase 4 plan,
 * Task 10), or to one <hlsjs-video> with a private Bunny video (SIGNING). It assigns the media's whole `source` once (playback ID, the three tokens and the hls.js
 * hook), feeds the machine the media's and the page's events, and carries out its effects: fetch new
 * tokens, swap the source and restore the position, update the images, pause, show or clear the
 * notice, and keep one timer.
 *
 * Tokens go to the media's `source` and to hls.js's master playlist request, nowhere else: nothing
 * here logs them or writes them to the DOM. (Video.js itself reflects the derived stream URL to the
 * media's `src` attribute, and the poster and storyboard URLs to their elements: that is how they
 * load.)
 */
import type { MuxSource } from '@videojs/mux-video';
import { LoadError } from '../lib/load';
import { initial, next, type Ended, type SignedEffect, type SignedEvent, type SignedState } from '../lib/signed';
import { bunnyUrl, withBunnyToken, withToken, type SignedProvider, type Tokens } from '../lib/tokens';

/** What both elements' `source` takes: Mux's, or, for Bunny, an address (`src`) and the same `engine`. */
export type SignedSource = MuxSource & { src?: string };

/** The media element as signed playback uses it (a fake in the tests). */
export interface SignedMedia extends EventTarget {
  source: SignedSource | null;
  currentTime: number;
  preload: string;
  readonly paused: boolean;
  readonly ended: boolean;
  readonly seeking: boolean;
  readonly error?: unknown;
  pause(): void;
  play(): Promise<void> | void;
}

export type NoticeKind = Exclude<Ended, null>;

/** The "Session expired" notice over the player (signed-notice.ts). */
export interface SignedNotice {
  show(kind: NoticeKind): void;
  clear(): void;
}

export interface SignedDeps {
  /** New tokens from the token route (refreshTokens()); rejects with a LoadError. */
  fetchTokens(signal: AbortSignal): Promise<Tokens>;
  notice: SignedNotice;
  /** Calls `wake` when the page may have slept (visible again, pageshow, online); returns the unsubscribe. */
  watchPage?(wake: () => void): () => void;
  /** The client's clock in Unix seconds. */
  now?(): number;
}

/** The longest delay setTimeout takes: anything longer fires at once. */
export const MAX_DELAY_MS = 2 ** 31 - 1;

/** Milliseconds from `now` until `at` (both seconds): never early, never negative, never past MAX_DELAY_MS; 0 for NaN. */
export function delayMs(at: number, now: number): number {
  const ms = Math.ceil((at - now) * 1000);
  return Number.isNaN(ms) ? 0 : Math.min(MAX_DELAY_MS, Math.max(0, ms));
}

/**
 * Whether a media error may be the token's doing, so a reload with the newest one could help: a
 * network error only. That is the browser's MediaError code 2, and hls.js's fatal network errors,
 * which Video.js hands over as code 2 with hls.js's own `data` (type 'networkError'). Decode,
 * buffer-append, mux, key-system and other errors aren't: Video.js's own error dialog has them.
 */
export function isRecoverableError(error: unknown): boolean {
  if (typeof error !== 'object' || error === null) return false;
  const { code, data } = error as { code?: unknown; data?: unknown };
  if (code === 2) return true;
  if (typeof data !== 'object' || data === null) return false;
  const { fatal, type } = data as { fatal?: unknown; type?: unknown };
  return fatal === true && type === 'networkError';
}

type XhrSetup = (xhr: XMLHttpRequest, url: string) => void;

/** The first source: everything at once, so hls.js is built once, with the hook (plan Q6). */
export function firstSource(playbackId: string, tokens: Tokens, xhrSetup: XhrSetup): MuxSource {
  return withTokens({ playbackId, engine: { hlsJs: { xhrSetup } } }, tokens, true);
}

/**
 * `source` with these tokens: the images' always, the playback token only when `playback` (that
 * changes the stream URL, so it reloads; the images alone don't). Everything else, the engine object
 * above all (a new one would rebuild hls.js), is kept as it is. A live source has no storyboard.
 */
export function withTokens(source: MuxSource, tokens: Tokens, playback: boolean): MuxSource {
  const next: MuxSource = {
    ...source,
    poster: { ...source.poster, token: tokens.thumbnail },
    ...(playback ? { playback: { ...source.playback, token: tokens.video } } : {}),
  };
  if (tokens.storyboard) next.storyboard = { ...source.storyboard, token: tokens.storyboard };
  else delete next.storyboard;
  return next;
}

/**
 * How a provider's tokens reach the player: the first source, the same source with new ones, and a
 * request with the newest. Mux's go in `playback`, `poster` and `storyboard`; Bunny's is in the
 * address, so new images have nothing to change (the poster is printed, and has loaded).
 */
interface Signing {
  first(playbackId: string, tokens: Tokens, xhrSetup: XhrSetup): SignedSource;
  next(source: SignedSource, playbackId: string, tokens: Tokens, playback: boolean): SignedSource;
  request(url: string, playbackId: string, token: string): string;
}
const SIGNING: Record<SignedProvider, Signing> = {
  mux: {
    first: firstSource,
    next: (source, _id, tokens, playback) => withTokens(source, tokens, playback),
    request: (url, _id, token) => withToken(url, token),
  },
  bunny: {
    first: (id, tokens, xhrSetup) => ({ src: bunnyUrl(id, tokens.video), engine: { hlsJs: { xhrSetup } } }),
    next: (source, id, tokens, playback) => (playback ? { ...source, src: bunnyUrl(id, tokens.video) } : source),
    request: withBunnyToken,
  },
};

/** A position to restore after a swap, and whether to play then. */
interface Restore { time: number | null; resume: boolean }

/** A seek this far from the position, or further, is a seek; less is playback moving on. */
const PLAYBACK_STEP = 2;

export class SignedPlayback {
  readonly #media: SignedMedia;
  readonly #playbackId: string;
  readonly #signing: Signing;
  readonly #live: boolean;
  readonly #deps: SignedDeps;
  #state: SignedState;
  /** The newest playback token, for the hls.js hook. */
  #held: string;
  #connected = false;
  #timer: ReturnType<typeof setTimeout> | null = null;
  #abort: AbortController | null = null;
  /** Bumped on each fetch and on stop(): an answer for an older one is ignored. */
  #fetchId = 0;
  #off: Array<() => void> = [];
  /** Whether the media was playing, as its events last said: what a media error is judged by. */
  #playing = false;
  #lastTime = 0;
  /** A swap waiting for its metadata. */
  #restore: Restore | null = null;
  /** Pauses this object asked for, whose events are not the viewer's. */
  #ownPauses = 0;

  readonly #xhrSetup: XhrSetup = (xhr, url) => {
    const next = this.#signing.request(url, this.#playbackId, this.#held);
    if (next !== url) xhr.open('GET', next, true); // hls.js opens the request itself only if this didn't
  };

  constructor(media: SignedMedia, playbackId: string, tokens: Tokens, canRefresh: boolean, live: boolean, deps: SignedDeps, provider: SignedProvider = 'mux') {
    this.#media = media;
    this.#signing = SIGNING[provider];
    this.#playbackId = playbackId;
    this.#live = live;
    this.#deps = deps;
    this.#state = initial(tokens, canRefresh, live);
    this.#held = tokens.video;
    media.source = this.#signing.first(playbackId, tokens, this.#xhrSetup);
  }

  /** Listens, and checks the tokens (connect). Again after a stop(): the same source carries on. */
  start(): void {
    if (this.#connected) return;
    this.#connected = true;
    const media = this.#media;
    this.#playing = !media.paused;
    this.#lastTime = media.currentTime;
    const on = (type: string, handler: (event: Event) => void) => {
      media.addEventListener(type, handler);
      this.#off.push(() => media.removeEventListener(type, handler));
    };
    on('play', () => {
      this.#playing = true;
      this.#send({ type: 'play', now: this.#now() });
    });
    on('pause', () => {
      this.#playing = false;
      if (this.#ownPauses > 0) {
        this.#ownPauses--;
        return;
      }
      if (this.#restore) return; // a swap's reload, not the viewer
      // `ended` is already true for the pause that comes with the end (the machine leaves it be).
      this.#send({ type: 'paused', now: this.#now(), ended: media.ended });
    });
    on('ended', () => { this.#playing = false; });
    on('playing', () => { this.#playing = true; });
    // Progress is the playhead moving on by itself, not the media saying it plays: after a reload
    // that keeps failing, `playing` can fire with nothing played.
    on('timeupdate', () => {
      const time = media.currentTime;
      const step = time - this.#lastTime;
      this.#lastTime = time;
      if (!media.paused && !media.seeking && step > 0 && step < PLAYBACK_STEP) this.#send({ type: 'progress', now: this.#now() });
    });
    on('loadedmetadata', () => this.#restored());
    on('error', (event) => {
      const error = (event as ErrorEvent).error ?? media.error;
      if (isRecoverableError(error)) this.#send({ type: 'mediaError', now: this.#now(), playing: this.#playing });
    });
    const unwatch = this.#deps.watchPage?.(() => this.#tick());
    if (unwatch) this.#off.push(unwatch);
    this.#send({ type: 'connect', now: this.#now(), playing: this.#isPlaying() });
  }

  /** Stops listening, the timer and any refresh. Nothing is applied until start() again. */
  stop(): void {
    if (!this.#connected) return;
    this.#connected = false;
    for (const off of this.#off.splice(0)) off();
    this.#clearTimer();
    this.#fetchId++;
    this.#abort?.abort();
    this.#abort = null;
    // The refresh's answer is ignored from now on, so tell the machine now: it isn't in flight.
    if (this.#state.inFlight) this.#send({ type: 'failed', kind: 'aborted', now: this.#now() });
  }

  #now(): number {
    return this.#deps.now ? this.#deps.now() : Date.now() / 1000;
  }

  /** Playing, or about to: a swap that resumes is still playing as far as the tokens go. */
  #isPlaying(): boolean {
    return !this.#media.paused || this.#restore?.resume === true;
  }

  #tick(): void {
    this.#send({ type: 'tick', now: this.#now(), playing: this.#isPlaying() });
  }

  #send(event: SignedEvent): void {
    const result = next(this.#state, event);
    this.#state = result.state;
    if (!this.#connected) return; // gone from the page: the state moves on, nothing is applied
    for (const effect of result.effects) this.#apply(effect);
  }

  #apply(effect: SignedEffect): void {
    switch (effect.type) {
      case 'fetch': this.#fetch(); break;
      case 'schedule': this.#schedule(effect.at); break;
      case 'swap': this.#swap(effect.tokens, effect.resume); break;
      case 'images': {
        const source = this.#media.source;
        const next = source && this.#signing.next(source, this.#playbackId, effect.tokens, false);
        if (next !== source) this.#media.source = next;
        break;
      }
      case 'hold': this.#held = effect.token; break;
      case 'pause':
        if (!this.#media.paused) {
          this.#ownPauses++;
          this.#media.pause();
        }
        break;
      case 'notice': this.#deps.notice.show(effect.kind); break;
      case 'clearNotice': this.#deps.notice.clear(); break;
    }
  }

  #fetch(): void {
    const id = ++this.#fetchId;
    this.#abort?.abort();
    const controller = new AbortController();
    this.#abort = controller;
    let request: Promise<Tokens>;
    try {
      request = this.#deps.fetchTokens(controller.signal);
    } catch {
      request = Promise.reject(new LoadError('network'));
    }
    request.then(
      (tokens) => {
        if (id !== this.#fetchId) return;
        this.#abort = null;
        this.#send({ type: 'refreshed', tokens, now: this.#now(), playing: this.#isPlaying() });
      },
      (error: unknown) => {
        if (id !== this.#fetchId) return;
        this.#abort = null;
        this.#send({ type: 'failed', kind: error instanceof LoadError ? error.kind : 'network', now: this.#now() });
      },
    );
  }

  #schedule(at: number): void {
    this.#clearTimer();
    this.#timer = setTimeout(() => {
      this.#timer = null;
      this.#tick();
    }, delayMs(at, this.#now()));
  }

  #clearTimer(): void {
    if (this.#timer !== null) clearTimeout(this.#timer);
    this.#timer = null;
  }

  /**
   * A new stream URL: hls.js loads the manifest again, and the element starts from nothing. So the
   * position (on demand) is restored once the metadata is in, and playback resumes when asked; a live
   * stream rejoins at the live edge. The preload is raised first where it would stop that load:
   * to "auto" to resume, to "metadata" to show the restored position while paused.
   */
  #swap(tokens: Tokens, resume: boolean): void {
    const media = this.#media;
    const time = this.#live || media.ended ? 0 : media.currentTime;
    this.#restore = { time: Number.isFinite(time) && time >= 1 ? time : null, resume };
    if (resume && media.preload !== 'auto') media.preload = 'auto';
    else if (!resume && this.#restore.time !== null && media.preload === 'none') media.preload = 'metadata';
    this.#held = tokens.video;
    const source = media.source ?? this.#signing.first(this.#playbackId, tokens, this.#xhrSetup);
    media.source = this.#signing.next(source, this.#playbackId, tokens, true);
  }

  #restored(): void {
    const restore = this.#restore;
    if (!restore) return;
    this.#restore = null;
    const media = this.#media;
    if (restore.time !== null && Math.abs(media.currentTime - restore.time) > 1) media.currentTime = restore.time;
    this.#lastTime = media.currentTime;
    if (!restore.resume) return;
    try {
      void Promise.resolve(media.play()).catch(() => {}); // refused (autoplay policy): the viewer presses play
    } catch { /* a media that can't play */ }
  }
}
