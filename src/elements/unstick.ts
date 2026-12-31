/**
 * Frees a video that says it is playing, has the video loaded, and doesn't move.
 *
 * Seen in WebKit with streams that start a moment after 0 (hls.js jumps the gap as playback begins):
 * the playhead then stays where it landed for good, with no error and no `waiting`. Setting the time to
 * what it already is frees it. That is all this does: nothing is paused, and no place is lost.
 *
 * It looks only after something that starts playback (a play, a seek), and stops looking once the
 * playhead has moved. A video that is really loading is left alone: it has nothing ahead of the playhead.
 */

/** The media element as this uses it (a fake in the tests). */
export interface StickableMedia extends EventTarget {
  currentTime: number;
  readonly paused: boolean;
  readonly ended: boolean;
  readonly seeking: boolean;
  readonly readyState: number;
  readonly buffered: Pick<TimeRanges, 'length' | 'start' | 'end'>;
}

/** How long it may stand still before each try, in ms. After the last it is left alone until it has moved. */
export const WAITS = [1000, 2000, 4000] as const;
/** Seconds that must be loaded ahead of the playhead. */
const AHEAD = 1;
/** HTMLMediaElement.HAVE_FUTURE_DATA: the browser itself says it can go on. */
const CAN_PLAY = 3;
/** The playhead has moved when it is this far, in seconds, from where it stood. */
const MOVED = 0.01;
/** Less than this, in seconds, in a whole wait isn't playing yet. */
const BARELY = 0.3;
const STARTS = ['play', 'playing', 'seeked', 'canplay'] as const;

export class Unstick {
  readonly #media: StickableMedia;
  readonly #hidden: () => boolean;
  #undo: AbortController | null = null;
  #timer: ReturnType<typeof setTimeout> | undefined;
  #at = NaN;
  #tries = 0;

  constructor(media: StickableMedia, hidden: () => boolean = () => globalThis.document?.hidden === true) {
    this.#media = media;
    this.#hidden = hidden;
  }

  start(): void {
    this.stop();
    const { signal } = this.#undo = new AbortController();
    for (const type of STARTS) this.#media.addEventListener(type, () => this.#look(), { signal });
    for (const type of ['pause', 'ended', 'emptied']) this.#media.addEventListener(type, () => this.#rest(), { signal });
    this.#look(); // already playing: the player was moved in the page
  }

  stop(): void {
    this.#undo?.abort();
    this.#undo = null;
    this.#rest();
  }

  /** Nothing to watch for; the next start has all its tries. */
  #rest(): void {
    clearTimeout(this.#timer);
    this.#timer = undefined;
    this.#tries = 0;
    this.#at = NaN;
  }

  #look(): void {
    const media = this.#media;
    if (media.paused !== false || media.ended) return;
    const moved = Math.abs(media.currentTime - this.#at);
    if (moved <= MOVED && this.#timer !== undefined) return; // looking already
    if (!(moved < BARELY)) this.#rest(); // somewhere else, or the first look
    // Given up. Being set may itself shift it a little: that gives no new tries.
    if (this.#tries >= WAITS.length) return;
    clearTimeout(this.#timer);
    this.#at = media.currentTime;
    this.#timer = setTimeout(() => this.#check(), WAITS[this.#tries]);
  }

  #check(): void {
    this.#timer = undefined;
    const media = this.#media;
    const time = media.currentTime;
    if (media.paused !== false || media.ended) return this.#rest();
    if (!(Math.abs(time - this.#at) <= MOVED)) {
      return Math.abs(time - this.#at) < BARELY ? this.#look() : this.#rest(); // barely: it may have stopped again since
    }
    // Held back by the browser, or still loading: no event need follow, so look again. It costs no try.
    if (this.#hidden() || !this.#loaded(time)) return this.#look();
    this.#tries++;
    // A seek under way says it has no data yet, though it may be about to land: only the second look calls that stuck.
    if (this.#tries > 1 || (!media.seeking && media.readyState >= CAN_PLAY)) media.currentTime = time;
    this.#look();
  }

  #loaded(time: number): boolean {
    const { buffered } = this.#media;
    for (let i = 0; i < buffered.length; i++) {
      if (buffered.start(i) <= time && buffered.end(i) >= time + AHEAD) return true;
    }
    return false;
  }
}
